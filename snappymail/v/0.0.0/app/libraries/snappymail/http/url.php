<?php

namespace SnappyMail\HTTP;

abstract class URL
{
	/**
	 * Can be used to trace Proxy URL and URL shorteners
	 * Idea fetched from Tachyon by @kimusan
	 * https://github.com/kimusan/Tachyon/blob/771f91dca0153d8b4d91c8a5e7190800c2d79fbb/plugins/phishing-guard/index.php#L81
	 */
	public static function traceRedirects(string $sUrl, int $maxRedirects = 5): array
	{
		$sUrl = \trim($sUrl);
		$aHops = array();
		$sFinal = '';
		$sContentType = '';
		$iStatus = 0;
		try {
			$oHTTP = Request::factory();
			$oHTTP->timeout = 5;
			$oHTTP->max_redirects = 0;
			$oHTTP->max_response_kb = 64;
			$oHTTP->block_private_ips = true;
			for ($i = 0; $i < $maxRedirects; ++$i) {
				$oResponse = $oHTTP->doRequest('HEAD', $sUrl);
				if ($oResponse && \in_array($oResponse->status, array(403, 405, 501))) {
					// Some refuse HEAD
					$oResponse = $oHTTP->doRequest('GET', $sUrl);
				}
				if (!$oResponse) {
					break;
				}
				$iStatus = $oResponse->status;
				$sNext = \in_array($oResponse->status, array(301, 302, 303, 307, 308))
					? $oResponse->getRedirectLocation()
					: null;
				if (!$sNext || !\preg_match('#^https?://#i', $sNext)) {
					$sFinal = $sUrl;
					$sContentType = $oResponse->getHeader('content-type');
					break;
				}
				$aHops[] = $sNext;
				$sUrl = $sNext;
			}
		} catch (\Throwable $e) {
			\SnappyMail\Log::info('URL::trace', $e->getMessage());
		}
		return [
			'url' => $sFinal,
			'status' => $iStatus,
			'content-type' => $sContentType,
			'trace' => $aHops
		];
	}
}
