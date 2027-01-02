<?php

declare(strict_types=1);

namespace Plugins\AiSuite;

/**
 * Authenticated encryption at rest using AES-256-GCM JSON envelopes with
 * key_version rotation support and backward compatibility for legacy envelopes.
 */
final class Crypto
{
	public const CIPHER = 'aes-256-gcm';
	public const IV_BYTES = 12;
	public const TAG_BYTES = 16;
	public const CURRENT_KEY_VERSION = 'v1';
	public const LEGACY_PREFIX = 'aes-256-gcm:v1:';

	public static function isSupported(): bool
	{
		return \function_exists('openssl_encrypt')
			&& \function_exists('openssl_decrypt')
			&& \function_exists('openssl_get_cipher_methods')
			&& \in_array(self::CIPHER, \openssl_get_cipher_methods(), true);
	}

	/**
	 * Encrypts plaintext into an authenticated AES-256-GCM JSON envelope:
	 * {"key_version":"v1","iv":"...","ciphertext":"...","tag":"..."}
	 */
	public static function encrypt(
		#[\SensitiveParameter]
		string $sPlaintext,
		string $sContext,
		#[\SensitiveParameter]
		string $sMasterKey = '',
		string $sKeyVersion = self::CURRENT_KEY_VERSION
	): string
	{
		if ('' === $sPlaintext) {
			return '';
		}
		if (!self::isSupported()) {
			throw new \RuntimeException('AES-256-GCM cipher is not available in OpenSSL');
		}

		$sKeyVersion = '' !== \trim($sKeyVersion) ? \trim($sKeyVersion) : self::CURRENT_KEY_VERSION;
		$sKey = self::deriveKey($sContext, $sMasterKey, $sKeyVersion, 'ai-suite');
		$sIv = \random_bytes(self::IV_BYTES);
		$sTag = '';
		$sAad = 'ai-suite:' . $sKeyVersion . ':' . $sContext;

		$sCiphertext = \openssl_encrypt(
			$sPlaintext,
			self::CIPHER,
			$sKey,
			\OPENSSL_RAW_DATA,
			$sIv,
			$sTag,
			$sAad,
			self::TAG_BYTES
		);

		if (false === $sCiphertext || self::TAG_BYTES !== \strlen($sTag)) {
			throw new \RuntimeException('AES-256-GCM encryption failed');
		}

		$sJson = \json_encode([
			'key_version' => $sKeyVersion,
			'iv' => \bin2hex($sIv),
			'ciphertext' => \base64_encode($sCiphertext),
			'tag' => \bin2hex($sTag),
		], \JSON_UNESCAPED_SLASHES);

		if (false === $sJson) {
			throw new \RuntimeException('Failed to encode encrypted credential envelope');
		}

		return $sJson;
	}

	/**
	 * Decrypts either the JSON AES-256-GCM envelope or a legacy colon envelope.
	 * Supports key-ring lookup via an optional associative map ['v1' => $secret, 'v2' => $secret].
	 */
	public static function decrypt(
		string $sEnvelope,
		string $sContext,
		#[\SensitiveParameter]
		string|array $mMasterKey = ''
	): ?string
	{
		if ('' === $sEnvelope) {
			return '';
		}
		if (!self::isSupported()) {
			return null;
		}

		$sTrimmed = \trim($sEnvelope);

		// JSON envelope format (Section 4.1)
		if (\str_starts_with($sTrimmed, '{')) {
			$aDecoded = \json_decode($sTrimmed, true);
			if (!\is_array($aDecoded) || !isset($aDecoded['iv'], $aDecoded['ciphertext'], $aDecoded['tag'])) {
				return null;
			}
			$sKeyVersion = \is_string($aDecoded['key_version'] ?? null) && '' !== $aDecoded['key_version']
				? $aDecoded['key_version']
				: self::CURRENT_KEY_VERSION;

			$sIv = self::decodeBinary((string) $aDecoded['iv'], self::IV_BYTES);
			$sTag = self::decodeBinary((string) $aDecoded['tag'], self::TAG_BYTES);
			$sCiphertext = \base64_decode((string) $aDecoded['ciphertext'], true);

			if (null === $sIv || null === $sTag || false === $sCiphertext || '' === $sCiphertext) {
				return null;
			}

			$sMaster = self::selectMasterForVersion($mMasterKey, $sKeyVersion);
			if (null === $sMaster) {
				return null;
			}

			$sKey = self::deriveKey($sContext, $sMaster, $sKeyVersion, 'ai-suite');
			$sAad = 'ai-suite:' . $sKeyVersion . ':' . $sContext;

			$sPlaintext = \openssl_decrypt(
				$sCiphertext,
				self::CIPHER,
				$sKey,
				\OPENSSL_RAW_DATA,
				$sIv,
				$sTag,
				$sAad
			);

			if (false === $sPlaintext && \defined('APP_SALT_LEGACY') && \APP_SALT_LEGACY !== \APP_SALT) {
				$sLegacyMaster = self::selectLegacySaltMaster($mMasterKey, $sMaster);
				$sLegacyKey = self::deriveKey($sContext, $sLegacyMaster, $sKeyVersion, 'ai-suite', (string) \APP_SALT_LEGACY);
				$sPlaintext = \openssl_decrypt(
					$sCiphertext,
					self::CIPHER,
					$sLegacyKey,
					\OPENSSL_RAW_DATA,
					$sIv,
					$sTag,
					$sAad
				);
			}

			return false === $sPlaintext ? null : $sPlaintext;
		}

		// Legacy colon-delimited envelope (migrated from plugins/ai-summary)
		if (\str_starts_with($sTrimmed, self::LEGACY_PREFIX)) {
			$aParts = \explode(':', \substr($sTrimmed, \strlen(self::LEGACY_PREFIX)));
			if (3 !== \count($aParts)) {
				return null;
			}
			$sIv = \base64_decode($aParts[0], true);
			$sTag = \base64_decode($aParts[1], true);
			$sCiphertext = \base64_decode($aParts[2], true);

			if (false === $sIv || false === $sTag || false === $sCiphertext) {
				return null;
			}
			if (self::IV_BYTES !== \strlen($sIv) || self::TAG_BYTES !== \strlen($sTag) || '' === $sCiphertext) {
				return null;
			}

			$sMaster = \is_array($mMasterKey) ? (string) ($mMasterKey['v1'] ?? \reset($mMasterKey) ?: '') : $mMasterKey;
			$aSaltCandidates = [\defined('APP_SALT') ? (string) \APP_SALT : 'snappymail-ai-suite'];
			if (\defined('APP_SALT_LEGACY') && \APP_SALT_LEGACY !== $aSaltCandidates[0]) {
				$aSaltCandidates[] = (string) \APP_SALT_LEGACY;
			}
			foreach ($aSaltCandidates as $iIdx => $sSaltCandidate) {
				$sCandidateMaster = 0 < $iIdx
					? self::selectLegacySaltMaster($mMasterKey, $sMaster)
					: $sMaster;
				foreach (['ai-summary', 'ai-suite'] as $sDomain) {
					$sKey = self::deriveKey($sContext, $sCandidateMaster, 'v1', $sDomain, $sSaltCandidate);
					$sAad = $sDomain . ':v1:' . $sContext;
					$sPlaintext = \openssl_decrypt(
						$sCiphertext,
						self::CIPHER,
						$sKey,
						\OPENSSL_RAW_DATA,
						$sIv,
						$sTag,
						$sAad
					);
					if (false !== $sPlaintext) {
						return $sPlaintext;
					}
				}
			}
		}

		return null;
	}

	/**
	 * Re-encrypts an existing credential under a rotated key version if needed.
	 */
	public static function rotateEnvelope(
		string $sEnvelope,
		string $sContext,
		#[\SensitiveParameter]
		array $aKeyRing,
		string $sTargetVersion
	): ?string
	{
		$sPlain = self::decrypt($sEnvelope, $sContext, $aKeyRing);
		if (null === $sPlain || '' === $sPlain) {
			return null;
		}
		if (!isset($aKeyRing[$sTargetVersion])) {
			throw new \InvalidArgumentException('Target key_version not present in key ring');
		}
		return self::encrypt($sPlain, $sContext, (string) $aKeyRing[$sTargetVersion], $sTargetVersion);
	}

	public static function isEncryptedEnvelope(string $sValue): bool
	{
		$sTrimmed = \trim($sValue);
		if (\str_starts_with($sTrimmed, self::LEGACY_PREFIX)) {
			return true;
		}
		if (\str_starts_with($sTrimmed, '{')) {
			$aDecoded = \json_decode($sTrimmed, true);
			return \is_array($aDecoded)
				&& isset($aDecoded['key_version'], $aDecoded['iv'], $aDecoded['ciphertext'], $aDecoded['tag']);
		}
		return false;
	}

	public static function maskSecret(
		#[\SensitiveParameter]
		string $sSecret
	): string
	{
		$sTrimmed = \trim($sSecret);
		$iLen = \strlen($sTrimmed);
		if (0 === $iLen) {
			return '';
		}
		if ($iLen <= 8) {
			return \str_repeat('*', $iLen);
		}
		return \substr($sTrimmed, 0, 4) . '...' . \substr($sTrimmed, -4);
	}

	/**
	 * Resolves server-side master secret with environment variable & application.ini
	 * rotation support plus persistent StorageProvider fallback.
	 *
	 * @return array<string, string> Key ring indexed by version ('v1', 'v2', ...)
	 */
	public static function resolveMasterKeyRing(
		?\RainLoop\Providers\Storage $oStorage = null,
		?\RainLoop\Config\Application $oAppConfig = null
	): array
	{
		$aRing = [];
		$sSalt = \defined('APP_SALT') ? (string) \APP_SALT : '';

		// Support SNAPPYMAIL_AI_MASTER_KEYS="v1:secret1,v2:secret2" or single SNAPPYMAIL_AI_MASTER_KEY
		$sEnvRing = (string) (\getenv('SNAPPYMAIL_AI_MASTER_KEYS') ?: '');
		if ('' !== $sEnvRing) {
			foreach (\explode(',', $sEnvRing) as $sEntry) {
				$aPair = \explode(':', \trim($sEntry), 2);
				if (2 === \count($aPair) && '' !== \trim($aPair[0]) && '' !== \trim($aPair[1])) {
					$aRing[\trim($aPair[0])] = $aPair[1];
				}
			}
		}

		$sEnvSingle = (string) (\getenv('SNAPPYMAIL_AI_MASTER_KEY') ?: '');
		$sIniKey = $oAppConfig ? (string) $oAppConfig->Get('security', 'ai_master_key', '') : '';

		$sStored = '';
		if ($oStorage) {
			try {
				$eNobody = \RainLoop\Providers\Storage\Enumerations\StorageType::NOBODY;
				// Check ai-suite key first, then legacy ai-summary key to preserve existing encrypted keys
				$sRaw = (string) $oStorage->Get(null, $eNobody, 'plugins/ai-suite/master.key', '');
				if (\strlen($sRaw) < 32) {
					$sLegacy = (string) $oStorage->Get(null, $eNobody, 'plugins/ai-summary/master.key', '');
					if (\strlen($sLegacy) >= 32) {
						$sRaw = $sLegacy;
						$oStorage->Put(null, $eNobody, 'plugins/ai-suite/master.key', $sLegacy);
					}
				}
				if (\strlen($sRaw) >= 32) {
					$sStored = $sRaw;
				} else {
					$sGenerated = \bin2hex(\random_bytes(32));
					if ($oStorage->Put(null, $eNobody, 'plugins/ai-suite/master.key', $sGenerated)) {
						$sStored = $sGenerated;
					}
				}
			} catch (\Throwable $e) {
				$sStored = '';
			}
		}

		$sDefaultBase = $sIniKey ?: ($sEnvSingle ?: ($sSalt . '|' . $sStored));
		if (!isset($aRing[self::CURRENT_KEY_VERSION])) {
			if ('|' === $sDefaultBase || '' === $sDefaultBase) {
				throw new \RuntimeException('No server salt or master key available for encryption');
			}
			$aRing[self::CURRENT_KEY_VERSION] = $sDefaultBase;
		}
		// Keep legacy salt|stored fallback for migrating ai-summary credentials even if env key was later added
		if (('' !== $sSalt || '' !== $sStored) && $aRing[self::CURRENT_KEY_VERSION] !== ($sSalt . '|' . $sStored)) {
			$aRing['v0_legacy'] = $sSalt . '|' . $sStored;
		}
		if (\defined('APP_SALT_LEGACY') && \APP_SALT_LEGACY !== $sSalt) {
			$aRing['v0_legacy_salt'] = (string) \APP_SALT_LEGACY . '|' . $sStored;
		}

		return $aRing;
	}

	/**
	 * Convenience helper returning the primary active master secret string.
	 */
	public static function resolveMasterSecret(
		?\RainLoop\Providers\Storage $oStorage = null,
		?\RainLoop\Config\Application $oAppConfig = null
	): string
	{
		$aRing = self::resolveMasterKeyRing($oStorage, $oAppConfig);
		return (string) ($aRing[self::CURRENT_KEY_VERSION] ?? \end($aRing) ?: '');
	}

	private static function selectLegacySaltMaster(string|array $mMasterKey, string $sFallbackMaster): string
	{
		if (\is_array($mMasterKey) && isset($mMasterKey['v0_legacy_salt']) && \is_string($mMasterKey['v0_legacy_salt'])) {
			return $mMasterKey['v0_legacy_salt'];
		}
		if (\is_string($mMasterKey) && '' !== $mMasterKey && \defined('APP_SALT') && \defined('APP_SALT_LEGACY')
			&& \str_starts_with($mMasterKey, (string) \APP_SALT . '|')) {
			return (string) \APP_SALT_LEGACY . \substr($mMasterKey, \strlen((string) \APP_SALT));
		}
		return $sFallbackMaster;
	}

	private static function selectMasterForVersion(string|array $mMasterKey, string $sVersion): ?string
	{
		if (\is_string($mMasterKey)) {
			return $mMasterKey;
		}
		if (isset($mMasterKey[$sVersion]) && \is_string($mMasterKey[$sVersion])) {
			return $mMasterKey[$sVersion];
		}
		if (isset($mMasterKey[self::CURRENT_KEY_VERSION]) && \is_string($mMasterKey[self::CURRENT_KEY_VERSION])) {
			return $mMasterKey[self::CURRENT_KEY_VERSION];
		}
		$mFirst = \reset($mMasterKey);
		return \is_string($mFirst) ? $mFirst : null;
	}

	private static function decodeBinary(string $sEncoded, int $iExpectedBytes): ?string
	{
		$sTrimmed = \trim($sEncoded);
		if ('' === $sTrimmed) {
			return null;
		}
		if (\ctype_xdigit($sTrimmed) && \strlen($sTrimmed) === ($iExpectedBytes * 2)) {
			$sBin = @\hex2bin($sTrimmed);
			return false !== $sBin && \strlen($sBin) === $iExpectedBytes ? $sBin : null;
		}
		$sBin = \base64_decode($sTrimmed, true);
		return false !== $sBin && \strlen($sBin) === $iExpectedBytes ? $sBin : null;
	}

	private static function deriveKey(
		string $sContext,
		#[\SensitiveParameter]
		string $sMasterKey = '',
		string $sKeyVersion = self::CURRENT_KEY_VERSION,
		string $sDomain = 'ai-suite',
		?string $sSaltOverride = null
	): string
	{
		$sSalt = $sSaltOverride ?? (\defined('APP_SALT') ? (string) \APP_SALT : 'snappymail-' . $sDomain);
		$sInput = '' !== $sMasterKey ? $sMasterKey : $sSalt;
		if ('' === $sInput) {
			throw new \RuntimeException('Cannot derive AES-256-GCM key without master secret');
		}
		if ('ai-summary' === $sDomain) {
			return \hash_hkdf('sha256', $sInput, 32, 'snappymail-ai-summary:aes-256-gcm:' . $sContext, $sSalt);
		}
		return \hash_hkdf('sha256', $sInput, 32, 'snappymail-ai-suite:aes-256-gcm:' . $sKeyVersion . ':' . $sContext, $sSalt);
	}
}
