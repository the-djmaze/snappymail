<?php

namespace SnappyMail\HTTP;

class Response
{
	public string
		$request_uri;       # The URI that was passed to the fetcher
	public ?string
		$final_uri;         # The result of following redirects from the request_uri
	public int
		$status;            # The HTTP status code returned from the final_uri
	protected array
		$headers = array(); # The headers returned from the final_uri
	protected string
		$body;              # The body returned from the final_uri

	function __construct(string $request_uri, int $status = 0, ?array $headers = null, string $body = '')
	{
		if ($headers) {
			$name = null;
			foreach ($headers as $header) {
				if (\strpos($header, ':')) {
					list($name, $value) = \explode(':', $header, 2);
					$name = \strtolower(\trim($name));
					$value = \trim($value);
					if (isset($this->headers[$name])) {
						if (\is_array($this->headers[$name])) {
							$this->headers[$name][] = $value;
						} else {
							$this->headers[$name] = array($this->headers[$name], $value);
						}
					} else {
						$this->headers[$name] = $value;
					}
				} else if ($name) {
//					$this->headers[$name] .= \trim($header);
				}
			}
		}
		$this->request_uri = $request_uri;
		$this->final_uri   = $request_uri;
		$this->status      = $status;
		$this->body = $body;
	}

	function __get($k)
	{
		return \property_exists($this, $k) ? $this->$k : null;
	}

	public function decoded(): string|false
	{
		$body = $this->body;
		if (\function_exists('gzinflate') && isset($this->headers['content-encoding'])
		 && (false !== \stripos($this->headers['content-encoding'], 'gzip'))) {
			$body = \gzinflate(\substr($body, 10, -4));
			if (false === $body) {
				$err = \error_get_last() ?: ['message' => 'gzinflate failed'];
				throw new \RuntimeException("{$err['message']} for {$request_uri}");
			}
		}
		return $body;
	}

	public function getHeader(mixed $names): string|array|null
	{
		$names = \is_array($names) ? $names : array($names);
		foreach ($names as $n) {
			$n = \strtolower($n);
			if (isset($this->headers[$n])) {
				return $this->headers[$n];
			}
		}
		return null;
	}

	public function getHeaders(): array
	{
		return $this->headers;
	}

	public function getRedirectLocation(): ?string
	{
		if ($location = $this->getHeader('location')) {
			$uri = \is_array($location) ? $location[0] : $location;
			if ('' !== $uri && !\preg_match('#^([a-z][a-z0-9\\+\\.\\-]+:)?//[^/]+#i', $uri)) {
				// no host
				if (\preg_match('#^((?:[a-z][a-z0-9\\+\\.\\-]+:)?//[^/\\?\\#]+)(/[^\\?\\#]*)?#i', $this->final_uri, $match)) {
					$basePath = $match[2] ?? '/';
					if ('/' === $uri[0]) {
						// absolute path
						$uri = $match[1] . $uri;
					} else {
						// relative path
						$rpos = \strrpos($basePath, '/');
						$uri  = $match[1] . \substr($basePath, 0, $rpos + 1) . $uri;
					}
				}
			}
			if ('//' === \substr($uri, 0, 2)) {
				$uri = \explode(':', $this->request_uri)[0] . ':' . $uri;
			}
			return $uri;
		}
		return null;
	}

}
