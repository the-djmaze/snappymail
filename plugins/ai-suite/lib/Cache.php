<?php

declare(strict_types=1);

namespace Plugins\AiSuite;

/**
 * Isolated per-account caching layer governed by strict TTL policies, supporting
 * both SnappyMail's CacheClient (Filesystem/Redis/Memcached) and local TTL storage.
 */
final class Cache
{
	public const DEFAULT_TTL = 86400; // 24 hours
	public const MIN_TTL = 300;       // 5 minutes
	public const MAX_TTL = 604800;    // 7 days
	public const PROMPT_VERSION = 'suite-v2';

	private string $sBaseDir;
	private mixed $oExternalCacher;

	public function __construct(?string $sBaseDir = null, mixed $oExternalCacher = null)
	{
		$this->sBaseDir = self::resolveWritableDir('cache', $sBaseDir);
		$this->oExternalCacher = $oExternalCacher;
		$this->ensureBaseDir();
	}

	/**
	 * Resolves a guaranteed-writable runtime directory, falling back outside
	 * plugins/ai-suite when the plugin directory is read-only or a PHAR bundle.
	 */
	public static function resolveWritableDir(string $sSubDir, ?string $sExplicitDir = null): string
	{
		$sSubDir = \trim($sSubDir, '\\/');
		if (null !== $sExplicitDir && '' !== $sExplicitDir) {
			$sDir = \rtrim($sExplicitDir, '\\/');
			if (!\is_dir($sDir)) {
				@\mkdir($sDir, 0700, true);
			}
			return $sDir;
		}

		$aCandidates = [];
		if (\defined('APP_PRIVATE_DATA')) {
			$sPrivate = \rtrim((string) \APP_PRIVATE_DATA, '\\/');
			$aCandidates[] = $sPrivate . '/plugins/ai-suite/' . $sSubDir;
			$aCandidates[] = $sPrivate . '/ai-suite/' . $sSubDir;
			$aCandidates[] = $sPrivate . '/cache/ai-suite-' . $sSubDir;
		}
		$aCandidates[] = \rtrim(\sys_get_temp_dir(), '\\/') . '/snappymail-ai-suite-' . $sSubDir;

		foreach ($aCandidates as $sDir) {
			if (!\is_dir($sDir)) {
				@\mkdir($sDir, 0700, true);
			}
			if (\is_dir($sDir) && \is_writable($sDir)) {
				return $sDir;
			}
		}

		return \end($aCandidates);
	}

	public static function clampTtl(int $iTtl): int
	{
		return \max(self::MIN_TTL, \min(self::MAX_TTL, $iTtl));
	}

	/**
	 * Deterministic cache key formula (Section 4.1):
	 * sha256(user_id + ":" + account + ":" + message_uid + ":" + thread_message_count + ":" + provider_model + ":" + prompt_version)
	 */
	public static function buildSuiteKey(
		string $sUserId,
		string $sAccount,
		string $sMessageUid,
		int $iThreadMessageCount,
		string $sProviderModel,
		string $sPromptVersion = self::PROMPT_VERSION
	): string
	{
		return \hash('sha256', \implode(':', [
			\strtolower(\trim($sUserId)),
			\strtolower(\trim($sAccount)),
			\trim($sMessageUid),
			(string) \max(1, $iThreadMessageCount),
			\trim($sProviderModel),
			$sPromptVersion,
		]));
	}

	/**
	 * Generic key builder for batch/legacy callers.
	 */
	public static function buildKey(
		string $sScope,
		string $sIdentifier,
		string $sProvider,
		string $sModel,
		string $sContentHash
	): string
	{
		return self::buildSuiteKey(
			$sScope,
			$sIdentifier,
			$sContentHash,
			1,
			$sProvider . '/' . $sModel,
			self::PROMPT_VERSION
		);
	}

	public function get(string $sAccountEmail, string $sCacheKey, ?int $iNow = null): ?array
	{
		$iNow = $iNow ?? \time();

		if ($this->oExternalCacher && \method_exists($this->oExternalCacher, 'Get')) {
			try {
				$sRawExt = $this->oExternalCacher->Get($this->externalKey($sAccountEmail, $sCacheKey));
				if (\is_string($sRawExt) && '' !== $sRawExt) {
					$aDecoded = \json_decode($sRawExt, true);
					if (\is_array($aDecoded) && isset($aDecoded['expires_at'], $aDecoded['payload']) && $iNow < (int) $aDecoded['expires_at']) {
						return [
							'payload' => $aDecoded['payload'],
							'created_at' => (int) ($aDecoded['created_at'] ?? $iNow),
							'expires_at' => (int) $aDecoded['expires_at'],
							'ttl' => (int) ($aDecoded['ttl'] ?? 0),
						];
					}
				}
			} catch (\Throwable $e) {
				// Fallback to filesystem store
			}
		}

		$sPath = $this->entryPath($sAccountEmail, $sCacheKey, false);
		if (!\is_file($sPath)) {
			return null;
		}

		$sRaw = @\file_get_contents($sPath);
		if (!\is_string($sRaw) || '' === $sRaw) {
			@\unlink($sPath);
			return null;
		}

		$aEntry = \json_decode($sRaw, true);
		if (!\is_array($aEntry) || !isset($aEntry['expires_at'], $aEntry['payload']) || !\is_array($aEntry['payload'])) {
			@\unlink($sPath);
			return null;
		}

		if ($iNow >= (int) $aEntry['expires_at']) {
			@\unlink($sPath);
			return null;
		}

		return [
			'payload' => $aEntry['payload'],
			'created_at' => (int) ($aEntry['created_at'] ?? $iNow),
			'expires_at' => (int) $aEntry['expires_at'],
			'ttl' => (int) ($aEntry['ttl'] ?? 0),
		];
	}

	public function set(
		string $sAccountEmail,
		string $sCacheKey,
		array $aPayload,
		int $iTtlSeconds = self::DEFAULT_TTL,
		?int $iNow = null
	): bool
	{
		$iNow = $iNow ?? \time();
		$iTtl = self::clampTtl($iTtlSeconds);
		$aEntry = [
			'version' => 2,
			'created_at' => $iNow,
			'expires_at' => $iNow + $iTtl,
			'ttl' => $iTtl,
			'payload' => $aPayload,
		];

		$sJson = \json_encode($aEntry, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
		if (false === $sJson) {
			return false;
		}

		if ($this->oExternalCacher && \method_exists($this->oExternalCacher, 'Set')) {
			try {
				$this->oExternalCacher->Set($this->externalKey($sAccountEmail, $sCacheKey), $sJson);
			} catch (\Throwable $e) {
				// Proceed with local isolated store
			}
		}

		$sPath = $this->entryPath($sAccountEmail, $sCacheKey, true);
		$sDir = \dirname($sPath);

		if (!\is_dir($sDir) && !@\mkdir($sDir, 0700, true) && !\is_dir($sDir)) {
			return false;
		}

		$sTmp = @\tempnam($sDir, 'aisuite_');
		if (false === $sTmp) {
			return false !== @\file_put_contents($sPath, $sJson, \LOCK_EX);
		}

		if (false === @\file_put_contents($sTmp, $sJson) || !@\rename($sTmp, $sPath)) {
			@\is_file($sTmp) && @\unlink($sTmp);
			return false;
		}
		@\chmod($sPath, 0600);

		if (1 === \random_int(1, 20)) {
			$this->purgeExpired($sAccountEmail, $iNow);
		}

		return true;
	}

	public function delete(string $sAccountEmail, string $sCacheKey): bool
	{
		if ($this->oExternalCacher && \method_exists($this->oExternalCacher, 'Delete')) {
			try {
				$this->oExternalCacher->Delete($this->externalKey($sAccountEmail, $sCacheKey));
			} catch (\Throwable $e) {
				// Ignore
			}
		}
		$sPath = $this->entryPath($sAccountEmail, $sCacheKey, false);
		return \is_file($sPath) ? @\unlink($sPath) : true;
	}

	public function purgeExpired(string $sAccountEmail = '', ?int $iNow = null): int
	{
		$iNow = $iNow ?? \time();
		$sTargetDir = '' !== $sAccountEmail ? $this->accountDir($sAccountEmail) : $this->sBaseDir;
		if (!\is_dir($sTargetDir)) {
			return 0;
		}

		$iPurged = 0;
		$oIterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($sTargetDir, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ($oIterator as $oFile) {
			if (!$oFile->isFile()) {
				continue;
			}
			$sName = $oFile->getFilename();
			if ('CACHEDIR.TAG' === $sName || '.htaccess' === $sName || !\str_ends_with($sName, '.json')) {
				continue;
			}
			$sRaw = @\file_get_contents($oFile->getPathname());
			$aEntry = \is_string($sRaw) ? \json_decode($sRaw, true) : null;
			if (!\is_array($aEntry) || !isset($aEntry['expires_at']) || $iNow >= (int) $aEntry['expires_at']) {
				if (@\unlink($oFile->getPathname())) {
					$iPurged++;
				}
			}
		}

		return $iPurged;
	}

	public function purgeAccount(string $sAccountEmail): int
	{
		$sDir = $this->accountDir($sAccountEmail);
		if (!\is_dir($sDir)) {
			return 0;
		}

		$iDeleted = 0;
		$oIterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($sDir, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ($oIterator as $oItem) {
			if ($oItem->isDir()) {
				@\rmdir($oItem->getPathname());
			} elseif (@\unlink($oItem->getPathname())) {
				$iDeleted++;
			}
		}
		@\rmdir($sDir);

		return $iDeleted;
	}

	public function getAccountStats(string $sAccountEmail): array
	{
		$sDir = $this->accountDir($sAccountEmail);
		$iCount = 0;
		if (\is_dir($sDir)) {
			$oIterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator($sDir, \FilesystemIterator::SKIP_DOTS)
			);
			foreach ($oIterator as $oFile) {
				if ($oFile->isFile() && \str_ends_with($oFile->getFilename(), '.json')) {
					$iCount++;
				}
			}
		}
		return ['cached_entries' => $iCount];
	}

	private function externalKey(string $sAccountEmail, string $sCacheKey): string
	{
		return 'AiSuite/' . $this->accountHash($sAccountEmail) . '/' . $sCacheKey;
	}

	private function accountHash(string $sAccountEmail): string
	{
		$sSalt = \defined('APP_SALT') ? (string) \APP_SALT : 'snappymail-ai-suite';
		return \hash_hmac('sha256', \strtolower(\trim($sAccountEmail)), $sSalt);
	}

	private function accountDir(string $sAccountEmail): string
	{
		return $this->sBaseDir . '/' . $this->accountHash($sAccountEmail);
	}

	private function entryPath(string $sAccountEmail, string $sCacheKey, bool $bCreateDir): string
	{
		$sSafeKey = \preg_replace('/[^a-f0-9]/i', '', $sCacheKey) ?: \sha1($sCacheKey);
		$sSub = \substr($sSafeKey, 0, 2);
		$sDir = $this->accountDir($sAccountEmail) . '/' . $sSub;
		if ($bCreateDir && !\is_dir($sDir)) {
			@\mkdir($sDir, 0700, true);
		}
		return $sDir . '/' . $sSafeKey . '.json';
	}

	private function ensureBaseDir(): void
	{
		if (!\is_dir($this->sBaseDir)) {
			@\mkdir($this->sBaseDir, 0700, true);
		}
		$sTag = $this->sBaseDir . '/CACHEDIR.TAG';
		if (!\is_file($sTag)) {
			@\file_put_contents($sTag, 'Signature: 8a477f597d28d172789f06886806bc55');
		}
		$sHtaccess = $this->sBaseDir . '/.htaccess';
		if (!\is_file($sHtaccess)) {
			@\file_put_contents($sHtaccess, "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
		}
	}
}
