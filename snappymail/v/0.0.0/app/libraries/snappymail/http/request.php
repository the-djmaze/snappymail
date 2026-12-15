<?php

namespace SnappyMail\HTTP;

abstract class Request
{
	const
		/**
		 * Authentication
		 * These are bitwise options
		 */
		AUTH_BASIC = 1,
		AUTH_DIGEST = 2,
		AUTH_BEARER = 4;

	public int
		$timeout = 5, // timeout in seconds.
		$max_response_kb = 1024,
		$max_redirects = 0;
	public string
		$user_agent;
	public ?string
		// https://www.php.net/manual/en/curl.constants.php#constant.curlopt-proxy
		$proxy = null,
		// https://www.php.net/manual/en/curl.constants.php#constant.curlopt-proxyuserpwd
		$proxy_auth = null;
	public bool
		$verify_peer = true,
		// When true, refuse to fetch URLs whose host resolves to a
		// private, reserved, loopback or link-local IP. Enable for
		// request paths where the URL is attacker-influenced.
		$block_private_ips = true;

	protected
		$auth = [
			'type' => 0,
			'user' => '',
			'pass' => ''
		],
		$stream = null,
		$headers = array(),
		$ca_bundle = null;

	protected static $scheme_ports = array(
		'http'  => 80,
		'https' => 443
	);

	public static function factory(string $type = 'curl', bool $loadConfig = true): self
	{
		$oHTTP = ('curl' === $type && \function_exists('curl_init'))
			? new Request\CURL()
			: new Request\Socket();
		if ($loadConfig) {
			$oHTTP->proxy = \RainLoop\Api::Config()->Get('labs', 'curl_proxy', '');
			$oHTTP->proxy_auth = \RainLoop\Api::Config()->Get('labs', 'curl_proxy_auth', '');
			$oHTTP->verify_peer = \RainLoop\Api::Config()->Get('labs', 'curl_verify_peer', true);
		}
		return $oHTTP;
	}

	function __construct()
	{
		$this->user_agent = 'SnappyMail/' . APP_VERSION;
	}

	public function setAuth(int $type, string $user,
		#[\SensitiveParameter]
		string $pass
	): void
	{
		$this->auth = [
			'type' => $type,
			'user' => $user,
			'pass' => $pass
		];
	}

	public function addHeader($header): self
	{
		$this->headers[] = $header;
		return $this;
	}

	public function streamBodyTo($stream): void
	{
		if (!\is_resource($stream)) {
			throw new \Exception('Invalid body target');
		}
		$this->stream = $stream;
	}

	public function setCABundleFile(?string $file): void
	{
		$this->ca_bundle = $file;
	}

	/**
	 * Return whether a URI can be fetched.  Returns false if the URI scheme is not allowed
	 * or is not supported by this fetcher implementation; returns true otherwise.
	 */
	public function canFetchURI(string $uri): bool
	{
		if ('https:' === \substr($uri, 0, 6) && !$this->supportsSSL()) {
			\trigger_error('HTTPS URI unsupported fetching '.$uri, E_USER_WARNING);
			return false;
		}
		if (!self::URIHasAllowedScheme($uri)) {
			\trigger_error('URI fetching not allowed for '.$uri, E_USER_WARNING);
			return false;
		}
		if ($this->block_private_ips && !\SnappyMail\Host::URIHasPublicHost($uri, $failedIP)) {
			\trigger_error("IP {$failedIP} of {$uri} is not public", E_USER_WARNING);
			return false;
		}
		return true;
	}

	/**
	 * Does this fetcher implementation (and runtime) support fetching HTTPS URIs?
	 * May inspect the runtime environment.
	 *
	 * @return bool $support True if this fetcher supports HTTPS
	 * fetching; false if not.
	 */
	abstract public function supportsSSL(): bool;

	abstract protected function __doRequest(string &$method, string &$request_url, &$body, array $extra_headers): Response;

	public function doRequest(string $method, string $request_url, string|array|null $body = null, array $extra_headers = array()): ?Response
	{
		$method = \strtoupper($method);
		$url    = $request_url;
		$etime  = \time() + $this->timeout;
		$redirects = \max(0, $this->max_redirects);
		if (\is_array($body)) {
			$body = \http_build_query($body, '', '&');
		}
		if ($body && 'GET' === $method) {
			$url .= (\strpos($url, '?') ? '&' : '?') . $body;
			$body = null;
		}
		do
		{
			if (!$this->canFetchURI($url)) {
				throw new \RuntimeException("Can't fetch URL: {$url}");
			}

			if (!self::URIHasAllowedScheme($url)) {
				throw new \RuntimeException("Fetching URL not allowed: {$url}");
			}

			$this->stream && \rewind($this->stream);
			$result = $this->__doRequest($method, $url, $body, \array_merge($this->headers, $extra_headers));

			// http://www.w3.org/Protocols/rfc2616/rfc2616-sec10.html#sec10.3
			// In response to a request other than GET or HEAD, the user agent MUST NOT
			// automatically redirect the request unless it can be confirmed by the user
			if ($redirects-- && \in_array($result->status, array(301, 302, 303, 307)) && \in_array($method, ['GET','HEAD'])) {
				$url = $result->getRedirectLocation();
			} else {
				$result->final_uri = $url;
				$result->request_uri = $request_url;
				return $result;
			}

		} while (($etime - \time()) > 0);

		return null;
	}

	/**
	 * Return whether a URI should be allowed. Override this method to conform to your local policy.
	 * By default, will attempt to fetch any http or https URI.
	 */
	public static function URIHasAllowedScheme(string $uri): bool
	{
		return (bool) \preg_match('#^https?://#i', $uri);
	}

	public static function getSchemePort(string $scheme): int
	{
		return self::$scheme_ports[$scheme] ?? 0;
	}

	/**
	 * Extra headers as the flat list of "Name: value" lines both transports send.
	 *
	 * Callers pass either form: a list of ready lines, or an associative array
	 * such as ['Accept-Encoding' => 'gzip']. The
	 * associative form used to reach CURLOPT_HTTPHEADER as bare values, so the
	 * header was sent as a malformed line and dropped.
	 *
	 * Some callers file a complete line under its own name
	 * (['Authorization' => 'Authorization: Basic ...'] in the socket 401
	 * retry). Such a value is kept as it is, otherwise it would go out
	 * as "Authorization: Authorization: Basic ...".
	 */
	public static function headerLines(array $headers) : array
	{
		$lines = array();
		foreach ($headers as $name => $value) {
			$value = (string) $value;
			$lines[] = (\is_int($name) || 0 === \stripos($value, $name . ':'))
				? $value
				: "{$name}: {$value}";
		}
		return $lines;
	}
}
