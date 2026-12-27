<?php

declare(strict_types=1);

namespace Plugins\AiSuite;

/**
 * Centralized privacy-safe telemetry for API latency, error distributions,
 * per-user token consumption, and non-content quality feedback (Thumbs / Report).
 */
final class Telemetry
{
	private const MAX_LATENCY_SAMPLES = 50;
	private const STORAGE_KEY = 'ai_suite_telemetry';

	private string $sBaseDir;
	private mixed $oStorage;

	public function __construct(?string $sBaseDir = null, mixed $oStorage = null)
	{
		$this->sBaseDir = Cache::resolveWritableDir('telemetry', $sBaseDir);
		$this->oStorage = $oStorage;
	}

	/**
	 * Records an AI operation event without storing email content, PII, or credentials.
	 */
	public function recordEvent(string $sAccountEmail, array $aEvent): void
	{
		$aData = $this->load($sAccountEmail);

		$sFeature = (string) ($aEvent['feature'] ?? 'summary');
		$bCacheHit = !empty($aEvent['cache_hit']);
		$bSuccess = !empty($aEvent['success']);
		$iLatencyMs = \max(0, (int) ($aEvent['latency_ms'] ?? 0));
		$iPromptTokens = \max(0, (int) ($aEvent['prompt_tokens'] ?? 0));
		$iCompletionTokens = \max(0, (int) ($aEvent['completion_tokens'] ?? 0));
		$sErrorType = (string) ($aEvent['error_type'] ?? '');
		$sProvider = (string) ($aEvent['provider'] ?? '');
		$sModel = (string) ($aEvent['model'] ?? '');
		$bSchemaFallback = !empty($aEvent['schema_fallback']);

		$aData['requests_total']++;
		if (isset($aData['by_feature'][$sFeature])) {
			$aData['by_feature'][$sFeature]++;
		}

		if ($bCacheHit) {
			$aData['cache_hits']++;
		} else {
			$aData['cache_misses']++;
		}

		if (!$bSuccess && '' !== $sErrorType) {
			$aData['errors_total']++;
			$sBucket = $this->normalizeErrorBucket($sErrorType);
			$aData['error_distribution'][$sBucket] = ($aData['error_distribution'][$sBucket] ?? 0) + 1;
		}
		if ($bSchemaFallback) {
			$aData['error_distribution']['schema_fallback'] = ($aData['error_distribution']['schema_fallback'] ?? 0) + 1;
		}

		if (!$bCacheHit && $iLatencyMs > 0) {
			$aData['latency']['count']++;
			$aData['latency']['sum_ms'] += $iLatencyMs;
			$aData['latency']['last_ms'] = $iLatencyMs;
			$aData['latency']['max_ms'] = \max((int) $aData['latency']['max_ms'], $iLatencyMs);
			$aSamples = $aData['latency']['samples'] ?? [];
			$aSamples[] = $iLatencyMs;
			if (\count($aSamples) > self::MAX_LATENCY_SAMPLES) {
				$aSamples = \array_slice($aSamples, -self::MAX_LATENCY_SAMPLES);
			}
			$aData['latency']['samples'] = $aSamples;
		}

		if ($iPromptTokens > 0 || $iCompletionTokens > 0) {
			$iTotal = $iPromptTokens + $iCompletionTokens;
			$aData['tokens']['prompt'] += $iPromptTokens;
			$aData['tokens']['completion'] += $iCompletionTokens;
			$aData['tokens']['total'] += $iTotal;

			$sMonth = \gmdate('Y-m');
			if (!isset($aData['tokens']['monthly'][$sMonth])) {
				$aData['tokens']['monthly'][$sMonth] = ['prompt' => 0, 'completion' => 0, 'total' => 0];
			}
			$aData['tokens']['monthly'][$sMonth]['prompt'] += $iPromptTokens;
			$aData['tokens']['monthly'][$sMonth]['completion'] += $iCompletionTokens;
			$aData['tokens']['monthly'][$sMonth]['total'] += $iTotal;
			if (\count($aData['tokens']['monthly']) > 12) {
				\ksort($aData['tokens']['monthly']);
				$aData['tokens']['monthly'] = \array_slice($aData['tokens']['monthly'], -12, null, true);
			}
		}

		$aData['updated_at'] = \time();
		$this->save($sAccountEmail, $aData);

		$this->writeCentralLog(
			$sFeature,
			$bSuccess,
			$sProvider,
			$sModel,
			$iLatencyMs,
			$iPromptTokens,
			$iCompletionTokens,
			$bCacheHit,
			$sErrorType
		);
	}

	/**
	 * Records non-content user quality feedback (Thumbs Up, Thumbs Down, Report).
	 */
	public function recordFeedback(
		string $sAccountEmail,
		string $sFeature,
		string $sRating,
		string $sProvider = '',
		string $sModel = '',
		string $sReason = ''
	): array
	{
		$aData = $this->load($sAccountEmail);
		$sNormFeature = \in_array($sFeature, ['summary', 'draft', 'qa', 'batch'], true) ? $sFeature : 'summary';
		$sNormRating = \in_array($sRating, ['up', 'down', 'report'], true) ? $sRating : 'down';

		$aData['feedback'][$sNormRating] = (int) ($aData['feedback'][$sNormRating] ?? 0) + 1;
		$aData['updated_at'] = \time();
		$this->save($sAccountEmail, $aData);

		$this->writeFeedbackLog($sNormFeature, $sNormRating, $sProvider, $sModel, $sReason);
		return $aData['feedback'];
	}

	public function getSummary(string $sAccountEmail): array
	{
		$aData = $this->load($sAccountEmail);
		$iCount = (int) $aData['latency']['count'];
		$iAvg = $iCount > 0 ? (int) \round($aData['latency']['sum_ms'] / $iCount) : 0;
		$iP95 = $this->percentile($aData['latency']['samples'] ?? [], 95);
		$iReq = (int) $aData['requests_total'];
		$fErrorRate = $iReq > 0 ? \round(((int) $aData['errors_total'] / $iReq) * 100, 1) : 0.0;
		$fCacheHitRate = $iReq > 0 ? \round(((int) $aData['cache_hits'] / $iReq) * 100, 1) : 0.0;
		$sMonth = \gmdate('Y-m');

		return [
			'requests_total' => $iReq,
			'by_feature' => $aData['by_feature'],
			'cache_hits' => (int) $aData['cache_hits'],
			'cache_misses' => (int) $aData['cache_misses'],
			'cache_hit_rate_pct' => $fCacheHitRate,
			'errors_total' => (int) $aData['errors_total'],
			'error_rate_pct' => $fErrorRate,
			'error_distribution' => $aData['error_distribution'],
			'latency' => [
				'avg_ms' => $iAvg,
				'p95_ms' => $iP95,
				'last_ms' => (int) $aData['latency']['last_ms'],
				'max_ms' => (int) $aData['latency']['max_ms'],
			],
			'tokens' => [
				'prompt' => (int) $aData['tokens']['prompt'],
				'completion' => (int) $aData['tokens']['completion'],
				'total' => (int) $aData['tokens']['total'],
				'current_month' => $aData['tokens']['monthly'][$sMonth] ?? ['prompt' => 0, 'completion' => 0, 'total' => 0],
				'month_key' => $sMonth,
			],
			'feedback' => $aData['feedback'],
			'updated_at' => (int) $aData['updated_at'],
		];
	}

	public function purgeAccount(string $sAccountEmail): bool
	{
		$bOk = true;
		if (null !== $this->oStorage && \method_exists($this->oStorage, 'Clear')) {
			try {
				$eType = $this->storageType();
				if (null !== $eType) {
					$bOk = (bool) $this->oStorage->Clear($this->normEmail($sAccountEmail), $eType, self::STORAGE_KEY);
				}
			} catch (\Throwable $e) {
				$bOk = false;
			}
		}
		foreach ([$this->filePath($sAccountEmail), $this->legacyFilePath($sAccountEmail)] as $sPath) {
			if ('' !== $sPath && \is_file($sPath)) {
				$bOk = @\unlink($sPath) && $bOk;
			}
		}
		return $bOk;
	}

	private function load(string $sAccountEmail): array
	{
		$aDefault = [
			'requests_total' => 0,
			'by_feature' => [
				'summary' => 0,
				'draft' => 0,
				'qa' => 0,
				'batch' => 0,
			],
			'cache_hits' => 0,
			'cache_misses' => 0,
			'errors_total' => 0,
			'error_distribution' => [
				'rate_limit_429' => 0,
				'timeout' => 0,
				'auth_error' => 0,
				'schema_fallback' => 0,
				'network_error' => 0,
				'other' => 0,
			],
			'latency' => [
				'count' => 0,
				'sum_ms' => 0,
				'last_ms' => 0,
				'max_ms' => 0,
				'samples' => [],
			],
			'tokens' => [
				'prompt' => 0,
				'completion' => 0,
				'total' => 0,
				'monthly' => [],
			],
			'feedback' => [
				'up' => 0,
				'down' => 0,
				'report' => 0,
			],
			'updated_at' => 0,
		];

		if (null !== $this->oStorage && \method_exists($this->oStorage, 'Get')) {
			try {
				$eType = $this->storageType();
				if (null !== $eType) {
					$mRaw = $this->oStorage->Get($this->normEmail($sAccountEmail), $eType, self::STORAGE_KEY, null);
					if (\is_string($mRaw) && '' !== $mRaw) {
						$aDecoded = \json_decode($mRaw, true);
						if (\is_array($aDecoded)) {
							return \array_replace_recursive($aDefault, $aDecoded);
						}
					}
				}
			} catch (\Throwable $e) {
				// Fall through to local file telemetry store
			}
		}

		foreach ([$this->filePath($sAccountEmail), $this->legacyFilePath($sAccountEmail)] as $sPath) {
			if ('' === $sPath || !\is_file($sPath)) {
				continue;
			}
			$sRaw = @\file_get_contents($sPath);
			$aDecoded = \is_string($sRaw) ? \json_decode($sRaw, true) : null;
			if (\is_array($aDecoded)) {
				return \array_replace_recursive($aDefault, $aDecoded);
			}
		}

		return $aDefault;
	}

	private function save(string $sAccountEmail, array $aData): void
	{
		$sJson = \json_encode($aData, \JSON_UNESCAPED_SLASHES);
		if (false === $sJson) {
			return;
		}
		if (null !== $this->oStorage && \method_exists($this->oStorage, 'Put')) {
			try {
				$eType = $this->storageType();
				if (null !== $eType) {
					$this->oStorage->Put($this->normEmail($sAccountEmail), $eType, self::STORAGE_KEY, $sJson);
				}
			} catch (\Throwable $e) {
				// Fall back to filesystem below
			}
		}
		$sPath = $this->filePath($sAccountEmail);
		if (\is_dir($this->sBaseDir) && \is_writable($this->sBaseDir)) {
			@\file_put_contents($sPath, $sJson, \LOCK_EX);
			@\chmod($sPath, 0600);
		}
	}

	private function normEmail(string $sAccountEmail): string
	{
		return \strtolower(\trim($sAccountEmail));
	}

	private function storageType(): mixed
	{
		if (\class_exists('\\RainLoop\\Providers\\Storage\\Enumerations\\StorageType')) {
			return \RainLoop\Providers\Storage\Enumerations\StorageType::CONFIG;
		}
		return \is_object($this->oStorage) && \method_exists($this->oStorage, 'Put') ? 'config' : null;
	}

	private function filePath(string $sAccountEmail): string
	{
		$sSalt = \defined('APP_SALT') ? (string) \APP_SALT : 'snappymail-ai-suite';
		$sHash = \hash_hmac('sha256', $this->normEmail($sAccountEmail), $sSalt);
		return $this->sBaseDir . '/' . $sHash . '.json';
	}

	private function legacyFilePath(string $sAccountEmail): string
	{
		if (!\defined('APP_PRIVATE_DATA')) {
			return '';
		}
		$sSalt = \defined('APP_SALT') ? (string) \APP_SALT : 'snappymail-ai-suite';
		$sHash = \hash_hmac('sha256', $this->normEmail($sAccountEmail), $sSalt);
		$sLegacy = \rtrim((string) \APP_PRIVATE_DATA, '\\/') . '/plugins/ai-suite/telemetry/' . $sHash . '.json';
		return $sLegacy !== $this->filePath($sAccountEmail) ? $sLegacy : '';
	}

	private function normalizeErrorBucket(string $sErrorType): string
	{
		if ('rate_limit_429' === $sErrorType) {
			return 'rate_limit_429';
		}
		if ('timeout' === $sErrorType) {
			return 'timeout';
		}
		if ('auth_invalid' === $sErrorType) {
			return 'auth_error';
		}
		if (\str_starts_with($sErrorType, 'network') || 'curl_missing' === $sErrorType) {
			return 'network_error';
		}
		return 'other';
	}

	private function percentile(array $aSamples, int $iPercentile): int
	{
		if (empty($aSamples)) {
			return 0;
		}
		$aValues = \array_map('intval', $aSamples);
		\sort($aValues, \SORT_NUMERIC);
		$iIdx = (int) \ceil(($iPercentile / 100) * \count($aValues)) - 1;
		$iIdx = \max(0, \min(\count($aValues) - 1, $iIdx));
		return $aValues[$iIdx];
	}

	private function writeCentralLog(
		string $sFeature,
		bool $bSuccess,
		string $sProvider,
		string $sModel,
		int $iLatencyMs,
		int $iPromptTokens,
		int $iCompletionTokens,
		bool $bCacheHit,
		string $sErrorType
	): void
	{
		if (!\class_exists('\\SnappyMail\\Log')) {
			return;
		}
		$sMsg = \sprintf(
			'feature=%s ok=%d provider=%s model=%s cache=%d latency_ms=%d tokens=%d+%d err=%s',
			$sFeature,
			$bSuccess ? 1 : 0,
			$sProvider,
			$sModel,
			$bCacheHit ? 1 : 0,
			$iLatencyMs,
			$iPromptTokens,
			$iCompletionTokens,
			'' !== $sErrorType ? $sErrorType : 'none'
		);
		if ($bSuccess) {
			\SnappyMail\Log::info('AiSuite', $sMsg);
		} else {
			\SnappyMail\Log::warning('AiSuite', $sMsg);
		}
	}

	private function writeFeedbackLog(
		string $sFeature,
		string $sRating,
		string $sProvider,
		string $sModel,
		string $sReason
	): void
	{
		if (!\class_exists('\\SnappyMail\\Log')) {
			return;
		}
		$sSafeReason = '' !== $sReason ? \substr(\preg_replace('/[\r\n]+/', ' ', $sReason) ?? '', 0, 80) : 'none';
		\SnappyMail\Log::info('AiSuiteFeedback', \sprintf(
			'feature=%s rating=%s provider=%s model=%s reason=%s',
			$sFeature,
			$sRating,
			$sProvider,
			$sModel,
			$sSafeReason
		));
	}
}
