<?php

declare(strict_types=1);

namespace Plugins\AiSuite;

/**
 * Outbound HTTPS client enforcing TLS 1.3, certificate verification, SSRF
 * protection, exponential backoff retry policy on HTTP 429, and SSE/NDJSON
 * streaming for real-time Interactive Q&A.
 */
final class HttpClient
{
	public const MAX_ATTEMPTS = 3;
	public const DEFAULT_TIMEOUT_SEC = 13;

	/** @var callable|null */
	private $fnTransport;
	/** @var callable|null */
	private $fnSleep;

	public function __construct(?callable $fnTransport = null, ?callable $fnSleep = null)
	{
		$this->fnTransport = $fnTransport;
		$this->fnSleep = $fnSleep;
	}

	/**
	 * Performs a JSON POST over HTTPS with TLS 1.3 and automatic 429 backoff.
	 * Only self-hosted local Ollama providers explicitly pass $bAllowLocalEndpoint = true.
	 */
	public function postJson(
		string $sUrl,
		array $aPayload,
		array $aHeaders = [],
		int $iTimeoutSec = self::DEFAULT_TIMEOUT_SEC,
		bool $bAllowLocalEndpoint = false
	): array
	{
		$sValidationError = $this->validateEndpointUrl($sUrl, $bAllowLocalEndpoint, $aResolvedIps);
		if ('' !== $sValidationError) {
			return [
				'ok' => false,
				'status' => 0,
				'body' => '',
				'headers' => [],
				'attempts' => 0,
				'rate_limited_retried' => false,
				'retry_after_sec' => 0,
				'latency_ms' => 0,
				'error_code' => $sValidationError,
				'error_message' => 'URL failed HTTPS / security validation: ' . $sValidationError,
			];
		}

		$sBody = \json_encode($aPayload, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
		if (false === $sBody) {
			return [
				'ok' => false,
				'status' => 0,
				'body' => '',
				'headers' => [],
				'attempts' => 0,
				'rate_limited_retried' => false,
				'retry_after_sec' => 0,
				'latency_ms' => 0,
				'error_code' => 'encode_error',
				'error_message' => 'Failed to JSON-encode request payload',
			];
		}

		$fStart = \microtime(true);
		$iDeadline = \time() + \max(3, $iTimeoutSec);
		$iAttempts = 0;
		$bRateLimitedRetried = false;
		$aLastResponse = null;

		for ($iAttempt = 1; $iAttempt <= self::MAX_ATTEMPTS; $iAttempt++) {
			$iAttempts = $iAttempt;
			$iRemaining = \max(2, $iDeadline - \time());
			$iAttemptTimeout = \min($iTimeoutSec, $iRemaining);

			$aLastResponse = $this->dispatch($sUrl, $sBody, $aHeaders, $iAttemptTimeout, $aResolvedIps, $bAllowLocalEndpoint);
			$iStatus = (int) $aLastResponse['status'];

			if ($iStatus >= 200 && $iStatus < 300) {
				return [
					'ok' => true,
					'status' => $iStatus,
					'body' => (string) $aLastResponse['body'],
					'headers' => $aLastResponse['headers'],
					'attempts' => $iAttempts,
					'rate_limited_retried' => $bRateLimitedRetried,
					'retry_after_sec' => 0,
					'latency_ms' => (int) \round((\microtime(true) - $fStart) * 1000),
					'error_code' => '',
					'error_message' => '',
				];
			}

			if (401 === $iStatus || 403 === $iStatus) {
				return [
					'ok' => false,
					'status' => $iStatus,
					'body' => (string) $aLastResponse['body'],
					'headers' => $aLastResponse['headers'],
					'attempts' => $iAttempts,
					'rate_limited_retried' => $bRateLimitedRetried,
					'retry_after_sec' => 0,
					'latency_ms' => (int) \round((\microtime(true) - $fStart) * 1000),
					'error_code' => 'auth_invalid',
					'error_message' => 'Authentication failed with provider (HTTP ' . $iStatus . ')',
				];
			}

			if (429 === $iStatus && $iAttempt < self::MAX_ATTEMPTS) {
				$bRateLimitedRetried = true;
				$iWaitMs = $this->computeBackoffMs($iAttempt, $aLastResponse['headers']);
				$iBudgetMs = \max(0, ($iDeadline - \time() - 2) * 1000);
				if ($iBudgetMs > 100) {
					$this->sleepMs(\min($iWaitMs, $iBudgetMs));
					continue;
				}
			}

			break;
		}

		$iStatus = (int) ($aLastResponse['status'] ?? 0);
		$aRespHeaders = $aLastResponse['headers'] ?? [];
		$iRetryAfter = 0;
		if (429 === $iStatus) {
			$iRetryAfter = isset($aRespHeaders['retry-after']) && \is_numeric($aRespHeaders['retry-after'])
				? \max(3, \min(120, (int) $aRespHeaders['retry-after']))
				: 15;
		}

		$sErrCode = (string) ($aLastResponse['error_code'] ?? '');
		if ('' === $sErrCode) {
			if (429 === $iStatus) {
				$sErrCode = 'rate_limit_429';
			} elseif (0 === $iStatus) {
				$sErrCode = 'network_error';
			} else {
				$sErrCode = 'provider_http_' . $iStatus;
			}
		}

		return [
			'ok' => false,
			'status' => $iStatus,
			'body' => (string) ($aLastResponse['body'] ?? ''),
			'headers' => $aRespHeaders,
			'attempts' => $iAttempts,
			'rate_limited_retried' => $bRateLimitedRetried,
			'retry_after_sec' => $iRetryAfter,
			'latency_ms' => (int) \round((\microtime(true) - $fStart) * 1000),
			'error_code' => $sErrCode,
			'error_message' => (string) ($aLastResponse['error_message'] ?? ('HTTP ' . $iStatus)),
		];
	}

	/**
	 * Performs a streaming POST (SSE / chunked lines) calling $fnOnChunk($sChunk) as bytes arrive.
	 */
	public function postStream(
		string $sUrl,
		array $aPayload,
		array $aHeaders,
		callable $fnOnChunk,
		int $iTimeoutSec = 30,
		bool $bAllowLocalEndpoint = false
	): array
	{
		$sValidationError = $this->validateEndpointUrl($sUrl, $bAllowLocalEndpoint, $aResolvedIps);
		if ('' !== $sValidationError) {
			return [
				'ok' => false,
				'status' => 0,
				'retry_after_sec' => 0,
				'latency_ms' => 0,
				'error_code' => $sValidationError,
				'error_message' => 'URL failed HTTPS / security validation: ' . $sValidationError,
			];
		}

		$sBody = \json_encode($aPayload, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
		if (false === $sBody) {
			return [
				'ok' => false,
				'status' => 0,
				'retry_after_sec' => 0,
				'latency_ms' => 0,
				'error_code' => 'encode_error',
				'error_message' => 'Failed to encode stream request',
			];
		}

		if (null !== $this->fnTransport) {
			$fStart = \microtime(true);
			$aResp = ($this->fnTransport)($sUrl, $sBody, $aHeaders, $iTimeoutSec);
			$iStatus = (int) ($aResp['status'] ?? 0);
			if ($iStatus >= 200 && $iStatus < 300 && !empty($aResp['body'])) {
				$fnOnChunk((string) $aResp['body']);
				return [
					'ok' => true,
					'status' => $iStatus,
					'retry_after_sec' => 0,
					'latency_ms' => (int) \round((\microtime(true) - $fStart) * 1000),
					'error_code' => '',
					'error_message' => '',
				];
			}
			return [
				'ok' => false,
				'status' => $iStatus,
				'retry_after_sec' => 429 === $iStatus ? 15 : 0,
				'latency_ms' => (int) \round((\microtime(true) - $fStart) * 1000),
				'error_code' => (string) ($aResp['error_code'] ?? (429 === $iStatus ? 'rate_limit_429' : 'network_error')),
				'error_message' => (string) ($aResp['error_message'] ?? 'Stream failed'),
			];
		}

		if (!\function_exists('curl_init') || !\defined('CURL_SSLVERSION_TLSv1_3')) {
			return [
				'ok' => false,
				'status' => 0,
				'retry_after_sec' => 0,
				'latency_ms' => 0,
				'error_code' => 'tls_unsupported',
				'error_message' => 'PHP cURL with TLS 1.3 support is required',
			];
		}

		$fStart = \microtime(true);
		$rCurl = \curl_init();
		if (false === $rCurl) {
			return [
				'ok' => false,
				'status' => 0,
				'retry_after_sec' => 0,
				'latency_ms' => 0,
				'error_code' => 'network_error',
				'error_message' => 'Could not initialize cURL stream session',
			];
		}

		$aRespHeaders = [];
		$sErrorBody = '';
		$iStatusCode = 0;

		$aReqHeaders = \array_merge([
			'Content-Type: application/json',
			'Accept: text/event-stream, application/json',
		], $aHeaders);

		$aOpts = [
			\CURLOPT_URL => $sUrl,
			\CURLOPT_POST => true,
			\CURLOPT_POSTFIELDS => $sBody,
			\CURLOPT_HTTPHEADER => $aReqHeaders,
			\CURLOPT_RETURNTRANSFER => false,
			\CURLOPT_CONNECTTIMEOUT => \min(6, $iTimeoutSec),
			\CURLOPT_TIMEOUT => $iTimeoutSec,
			\CURLOPT_FOLLOWLOCATION => false,
			\CURLOPT_MAXREDIRS => 0,
			\CURLOPT_USERAGENT => 'SnappyMail-AiSuite/2.0',
			\CURLOPT_HEADERFUNCTION => static function ($rCh, string $sHeaderLine) use (&$aRespHeaders, &$iStatusCode): int {
				if (\preg_match('#^HTTP/\S+\s+(\d{3})#i', $sHeaderLine, $aM)) {
					$iStatusCode = (int) $aM[1];
				}
				$aParts = \explode(':', $sHeaderLine, 2);
				if (2 === \count($aParts)) {
					$aRespHeaders[\strtolower(\trim($aParts[0]))] = \trim($aParts[1]);
				}
				return \strlen($sHeaderLine);
			},
			\CURLOPT_WRITEFUNCTION => static function ($rCh, string $sChunk) use ($fnOnChunk, &$sErrorBody, &$iStatusCode): int {
				$iCode = $iStatusCode ?: (int) \curl_getinfo($rCh, \CURLINFO_RESPONSE_CODE);
				if ($iCode >= 400) {
					if (\strlen($sErrorBody) < 4096) {
						$sErrorBody .= $sChunk;
					}
					return \strlen($sChunk);
				}
				$fnOnChunk($sChunk);
				return \strlen($sChunk);
			},
		];

		$this->applySecurityOpts($aOpts, $sUrl, $aResolvedIps, $bAllowLocalEndpoint);
		\curl_setopt_array($rCurl, $aOpts);
		$bOk = \curl_exec($rCurl);
		$iErrNo = \curl_errno($rCurl);
		$sErrStr = \curl_error($rCurl);
		$iStatus = $iStatusCode ?: (int) \curl_getinfo($rCurl, \CURLINFO_RESPONSE_CODE);
		\curl_close($rCurl);

		$iLatencyMs = (int) \round((\microtime(true) - $fStart) * 1000);
		if (!$bOk || 0 !== $iErrNo) {
			return [
				'ok' => false,
				'status' => $iStatus,
				'retry_after_sec' => 0,
				'latency_ms' => $iLatencyMs,
				'error_code' => \in_array($iErrNo, [\CURLE_OPERATION_TIMEDOUT, 28], true) ? 'timeout' : 'network_error',
				'error_message' => $sErrStr ?: ('cURL stream error #' . $iErrNo),
			];
		}

		if ($iStatus >= 400) {
			$sCode = (401 === $iStatus || 403 === $iStatus) ? 'auth_invalid' : (429 === $iStatus ? 'rate_limit_429' : 'provider_http_' . $iStatus);
			return [
				'ok' => false,
				'status' => $iStatus,
				'body' => $sErrorBody,
				'retry_after_sec' => 429 === $iStatus ? 15 : 0,
				'latency_ms' => $iLatencyMs,
				'error_code' => $sCode,
				'error_message' => 'HTTP ' . $iStatus,
			];
		}

		return [
			'ok' => true,
			'status' => $iStatus,
			'retry_after_sec' => 0,
			'latency_ms' => $iLatencyMs,
			'error_code' => '',
			'error_message' => '',
		];
	}

	private function validateEndpointUrl(string $sUrl, bool $bAllowLocalEndpoint, ?array &$aResolvedIps): string
	{
		$aResolvedIps = null;
		$aParts = \parse_url($sUrl);
		if (!\is_array($aParts) || empty($aParts['scheme']) || empty($aParts['host'])) {
			return 'invalid_url';
		}

		$sScheme = \strtolower((string) $aParts['scheme']);
		if ('https' !== $sScheme && !($bAllowLocalEndpoint && 'http' === $sScheme)) {
			return 'tls_required';
		}

		if (!$bAllowLocalEndpoint && \class_exists('\\SnappyMail\\Host') && null === $this->fnTransport) {
			$sFailedIp = '';
			$aIps = \SnappyMail\Host::ResolvePublicIPs($sUrl, $sFailedIp);
			if (!$aIps) {
				return 'ssrf_blocked';
			}
			$aResolvedIps = $aIps;
		}
		return '';
	}

	private function dispatch(
		string $sUrl,
		string $sBody,
		array $aHeaders,
		int $iTimeoutSec,
		?array $aResolvedIps,
		bool $bAllowLocalEndpoint
	): array
	{
		if (null !== $this->fnTransport) {
			return ($this->fnTransport)($sUrl, $sBody, $aHeaders, $iTimeoutSec);
		}

		if (!\function_exists('curl_init')) {
			return [
				'status' => 0,
				'body' => '',
				'headers' => [],
				'error_code' => 'curl_missing',
				'error_message' => 'PHP cURL extension is required for TLS 1.3 requests',
			];
		}

		if (!\defined('CURL_SSLVERSION_TLSv1_3')) {
			return [
				'status' => 0,
				'body' => '',
				'headers' => [],
				'error_code' => 'tls_unsupported',
				'error_message' => 'libcurl / OpenSSL build does not support TLS 1.3 (CURL_SSLVERSION_TLSv1_3)',
			];
		}

		$rCurl = \curl_init();
		if (false === $rCurl) {
			return [
				'status' => 0,
				'body' => '',
				'headers' => [],
				'error_code' => 'network_error',
				'error_message' => 'Could not initialize cURL session',
			];
		}

		$aRespHeaders = [];
		$aReqHeaders = \array_merge([
			'Content-Type: application/json',
			'Accept: application/json',
		], $aHeaders);

		$aOpts = [
			\CURLOPT_URL => $sUrl,
			\CURLOPT_POST => true,
			\CURLOPT_POSTFIELDS => $sBody,
			\CURLOPT_HTTPHEADER => $aReqHeaders,
			\CURLOPT_RETURNTRANSFER => true,
			\CURLOPT_CONNECTTIMEOUT => \min(6, $iTimeoutSec),
			\CURLOPT_TIMEOUT => $iTimeoutSec,
			\CURLOPT_FOLLOWLOCATION => false,
			\CURLOPT_MAXREDIRS => 0,
			\CURLOPT_USERAGENT => 'SnappyMail-AiSuite/2.0',
			\CURLOPT_HEADERFUNCTION => static function ($rCh, string $sHeaderLine) use (&$aRespHeaders): int {
				$iLen = \strlen($sHeaderLine);
				$aParts = \explode(':', $sHeaderLine, 2);
				if (2 === \count($aParts)) {
					$aRespHeaders[\strtolower(\trim($aParts[0]))] = \trim($aParts[1]);
				}
				return $iLen;
			},
		];

		$this->applySecurityOpts($aOpts, $sUrl, $aResolvedIps, $bAllowLocalEndpoint);

		\curl_setopt_array($rCurl, $aOpts);
		$mBody = \curl_exec($rCurl);
		$iErrNo = \curl_errno($rCurl);
		$sErrStr = \curl_error($rCurl);
		$iStatus = (int) \curl_getinfo($rCurl, \CURLINFO_RESPONSE_CODE);
		\curl_close($rCurl);

		if (0 !== $iErrNo || false === $mBody) {
			$bTimeout = \in_array($iErrNo, [\CURLE_OPERATION_TIMEDOUT, 28], true);
			return [
				'status' => 0,
				'body' => '',
				'headers' => $aRespHeaders,
				'error_code' => $bTimeout ? 'timeout' : 'network_error',
				'error_message' => $sErrStr ?: ('cURL error #' . $iErrNo),
			];
		}

		return [
			'status' => $iStatus,
			'body' => (string) $mBody,
			'headers' => $aRespHeaders,
			'error_code' => '',
			'error_message' => '',
		];
	}

	private function applySecurityOpts(array &$aOpts, string $sUrl, ?array $aResolvedIps, bool $bAllowLocalEndpoint): void
	{
		$aParts = \parse_url($sUrl);
		$sScheme = \strtolower((string) ($aParts['scheme'] ?? 'https'));

		if ('https' === $sScheme) {
			$aOpts[\CURLOPT_SSL_VERIFYPEER] = true;
			$aOpts[\CURLOPT_SSL_VERIFYHOST] = 2;
			$aOpts[\CURLOPT_SSLVERSION] = \CURL_SSLVERSION_TLSv1_3;
			if (\defined('CURLOPT_PROTOCOLS') && \defined('CURLPROTO_HTTPS')) {
				$aOpts[\CURLOPT_PROTOCOLS] = \CURLPROTO_HTTPS;
			}
			if (\defined('CURLOPT_REDIR_PROTOCOLS') && \defined('CURLPROTO_HTTPS')) {
				$aOpts[\CURLOPT_REDIR_PROTOCOLS] = \CURLPROTO_HTTPS;
			}
		} elseif ($bAllowLocalEndpoint) {
			if (\defined('CURLOPT_PROTOCOLS') && \defined('CURLPROTO_HTTP') && \defined('CURLPROTO_HTTPS')) {
				$aOpts[\CURLOPT_PROTOCOLS] = \CURLPROTO_HTTP | \CURLPROTO_HTTPS;
			}
		}

		if (\defined('CURLOPT_NOSIGNAL')) {
			$aOpts[\CURLOPT_NOSIGNAL] = true;
		}

		if ($aResolvedIps && \defined('CURLOPT_RESOLVE')) {
			$sHost = $aParts['host'] ?? '';
			$iPort = $aParts['port'] ?? ('https' === $sScheme ? 443 : 80);
			if ($sHost && !\filter_var($sHost, \FILTER_VALIDATE_IP)) {
				$aOpts[\CURLOPT_RESOLVE] = [$sHost . ':' . $iPort . ':' . \implode(',', $aResolvedIps)];
			}
		}

		if (\class_exists('\\RainLoop\\Api')) {
			try {
				$sProxy = (string) \RainLoop\Api::Config()->Get('labs', 'curl_proxy', '');
				if ('' !== $sProxy && !$bAllowLocalEndpoint) {
					$aOpts[\CURLOPT_PROXY] = $sProxy;
					$sProxyAuth = (string) \RainLoop\Api::Config()->Get('labs', 'curl_proxy_auth', '');
					if ('' !== $sProxyAuth) {
						$aOpts[\CURLOPT_PROXYUSERPWD] = $sProxyAuth;
					}
				}
			} catch (\Throwable $e) {
				// Ignore outside SnappyMail runtime
			}
		}
	}

	private function computeBackoffMs(int $iAttempt, array $aHeaders): int
	{
		$iBaseMs = (int) (600 * (2 ** ($iAttempt - 1))) + \random_int(50, 250);
		if (isset($aHeaders['retry-after']) && \is_numeric($aHeaders['retry-after'])) {
			$iRetryAfterMs = ((int) $aHeaders['retry-after']) * 1000;
			if ($iRetryAfterMs > 0) {
				return \min(4000, \max($iBaseMs, $iRetryAfterMs));
			}
		}
		return $iBaseMs;
	}

	private function sleepMs(int $iMs): void
	{
		if ($iMs <= 0) {
			return;
		}
		if (null !== $this->fnSleep) {
			($this->fnSleep)($iMs);
			return;
		}
		\usleep($iMs * 1000);
	}
}
