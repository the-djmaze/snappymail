<?php

namespace SnappyMail\HTTP\Request;

use SnappyMail\HTTP\Response;

class CURL extends \SnappyMail\HTTP\Request
{
	private array $response_headers = array();
	private string $response_body = '';

	public function supportsSSL(): bool
	{
		$v = \curl_version();
		if (\is_array($v)) {
			return \in_array('https', $v['protocols']);
		}
		return \is_string($v) ? !!\preg_match('/OpenSSL/i', $v) : false;
	}

	protected function __doRequest(string &$method, string &$request_url, &$body, array $extra_headers): Response
	{
		$c = \curl_init();
		if (false === $c) {
			throw new \RuntimeException("Could not initialize CURL for URL '{$request_url}'");
		}

		$cv = \curl_version();
		// php.net/curl_setopt
		\curl_setopt_array($c, array(
			CURLOPT_USERAGENT      => $this->user_agent,
			CURLOPT_CONNECTTIMEOUT => $this->timeout,
			CURLOPT_TIMEOUT        => $this->timeout,
			CURLOPT_URL            => $request_url,
			CURLOPT_HEADERFUNCTION => array($this, 'fetchHeader'),
			CURLOPT_WRITEFUNCTION  => array($this, \is_resource($this->stream) ? 'streamData' : 'fetchData'),
			CURLOPT_SSL_VERIFYPEER => ($this->verify_peer || $this->ca_bundle),
//			CURLOPT_SSL_VERIFYHOST => $this->verify_peer ? 2 : 0,
//			CURLOPT_FOLLOWLOCATION => false,       // follow redirects
//			CURLOPT_MAXREDIRS      => 0,           // stop after 0 redirects
		));
//		\curl_setopt($c, CURLOPT_ENCODING , 'gzip');
		$oConfig = \class_exists('\\RainLoop\\Api', false) ? \RainLoop\Api::Config() : null;
		$bTls13Only = $oConfig ? !!$oConfig->Get('ssl', 'tls13_only', false) : false;
		if ($bTls13Only && \defined('CURL_SSLVERSION_TLSv1_3')) {
			\curl_setopt($c, CURLOPT_SSLVERSION, CURL_SSLVERSION_TLSv1_3);
		} else if (\defined('CURL_SSLVERSION_TLSv1_2')) {
			\curl_setopt($c, CURLOPT_SSLVERSION, CURL_SSLVERSION_TLSv1_2);
		}
		if (\defined('CURLOPT_SSL_EC_CURVES')
		 && \preg_match('/OpenSSL\/(?:3\.(?:[5-9]|\d{2,})|[4-9]\.)/', (string) ($cv['ssl_version'] ?? ''))
		) {
			$sCurves = $oConfig
				? \trim((string) $oConfig->Get('ssl', 'ec_curves', 'X25519MLKEM768:SecP256r1MLKEM768:X25519:prime256v1:secp384r1'))
				: 'X25519MLKEM768:SecP256r1MLKEM768:X25519:prime256v1:secp384r1';
			if ('' !== $sCurves) {
				\curl_setopt($c, CURLOPT_SSL_EC_CURVES, $sCurves);
			}
		}
		if (\defined('CURLOPT_NOSIGNAL')) {
			\curl_setopt($c, CURLOPT_NOSIGNAL, true);
		}
		if ($this->ca_bundle) {
			// Mirror the socket transport, which accepts either: CAINFO wants a
			// file and silently fails on a directory, which is what capath is.
			\curl_setopt($c,
				\is_dir($this->ca_bundle) ? CURLOPT_CAPATH : CURLOPT_CAINFO,
				$this->ca_bundle);
		}
		if ($extra_headers) {
			\curl_setopt($c, CURLOPT_HTTPHEADER, static::headerLines($extra_headers));
		}
		if ($this->auth['user'] && $this->auth['type']) {
			if ($this->auth['type'] & self::AUTH_BEARER ) {
				\curl_setopt($c, CURLOPT_HTTPAUTH, CURLAUTH_BEARER);
				\curl_setopt($c, CURLOPT_XOAUTH2_BEARER, $this->auth['pass']);
			} else {
				$auth = 0;
				if ($this->auth['type'] & self::AUTH_BASIC) {
					$auth |= CURLAUTH_BASIC;
				}
				if ($this->auth['type'] & self::AUTH_DIGEST) {
					$auth |= CURLAUTH_DIGEST;
				}
				\curl_setopt($c, CURLOPT_HTTPAUTH, $auth);
				\curl_setopt($c, CURLOPT_USERPWD,  $this->auth['user'] . ':' . $this->auth['pass']);
			}
		}
		if ($this->proxy) {
			\curl_setopt($c, CURLOPT_PROXY, $this->proxy);
			if ($this->proxy_auth) {
				\curl_setopt($c, CURLOPT_PROXYUSERPWD, $this->proxy_auth);
			}
		}
		if ('HEAD' === $method) {
			\curl_setopt($c, CURLOPT_NOBODY, true);
		} else if ('GET' !== $method) {
			if ('POST' === $method) {
				\curl_setopt($c, CURLOPT_POST, true);
			} else {
				\curl_setopt($c, CURLOPT_CUSTOMREQUEST, $method);
			}
			if (!\is_null($body)) {
				\curl_setopt($c, CURLOPT_POSTFIELDS, $body);
			}
		}

		\curl_exec($c);

		try {
			$code = \curl_getinfo($c, CURLINFO_RESPONSE_CODE);
			if (!$code) {
				throw new \RuntimeException("Error " . \curl_errno($c) . ": " . \curl_error($c) . " for {$request_url}");
			}
			return new Response($request_url, $code, $this->response_headers, $this->response_body);
		} finally {
			$this->response_headers = array();
			$this->response_body = '';
		}
	}

	protected function fetchHeader($ch, string $header): int
	{
		static $headers = [];
		if (!\strlen(\rtrim($header))) {
			$this->response_headers = $headers;
			$headers = [];
		} else {
			$headers[] = \rtrim($header);
		}
		return \strlen($header);
	}

	protected function fetchData($ch, string $data): int
	{
		if ($this->max_response_kb) {
			$data = \substr($data, 0, \min(\strlen($data), ($this->max_response_kb*1024) - \strlen($this->response_body)));
		}
		$this->response_body .= $data;
		return \strlen($data);
	}

	protected function streamData($ch, string $data): int
	{
		return \fwrite($this->stream, $data);
	}

}
