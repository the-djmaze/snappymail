<?php

namespace RainLoop;

class Utils
{
	const
		/**
		 * 30 days cookie
		 * Used by: ServiceProxyExternal, compileLogParams, GetCsrfToken
		 */
		CONNECTION_TOKEN = 'smtoken',

		/**
		 * Session cookie
		 * Used by: EncodeKeyValuesQ, DecodeKeyValuesQ
		 */
		SESSION_TOKEN = 'smsession';

	/**
	 * @param mixed $value
	 * @param int $flags Bitmask
	 */
	public static function jsonEncode(mixed $value, int $flags = \JSON_INVALID_UTF8_SUBSTITUTE): string
	{
		try {
			/* Issue with \SnappyMail\HTTP\Stream
			if (Api::Config()->Get('debug', 'enable', false)) {
				$flags |= \JSON_PRETTY_PRINT;
			}
			*/
			return \json_encode($value, $flags | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
		} catch (\Throwable $e) {
			Api::Logger()->WriteException($e, \LOG_ERR, 'JSON');
		}
		return '';
	}

	public static function EncodeKeyValuesQ(array $aValues, string $sCustomKey = ''): string
	{
		return \SnappyMail\Crypt::EncryptUrlSafe(
			$aValues,
			\hash('sha256', APP_SALT.$sCustomKey.'Q'.static::GetSessionToken())
		);
	}

	public static function DecodeKeyValuesQ(string $sEncodedValues, string $sCustomKey = ''): array
	{
		$sSession = static::GetSessionToken(false);
		$aResult = \SnappyMail\Crypt::DecryptUrlSafe(
			$sEncodedValues,
			\hash('sha256', APP_SALT.$sCustomKey.'Q'.$sSession)
		);
		if (\is_array($aResult)) {
			return $aResult;
		}
		// Hitless fallback for tokens issued prior to SHA-256 / APP_SALT upgrade
		$aLegacyKeys = [];
		if ($sSession) {
			$aLegacyKeys[] = \sha1(APP_SALT.$sCustomKey.'Q'.$sSession);
		}
		foreach (static::GetLegacySessionTokenCandidates() as $sLegacySession) {
			$aLegacyKeys[] = \sha1(APP_SALT.$sCustomKey.'Q'.$sLegacySession);
			if (\defined('APP_SALT_LEGACY') && \APP_SALT_LEGACY !== \APP_SALT) {
				$aLegacyKeys[] = \sha1(\APP_SALT_LEGACY.$sCustomKey.'Q'.$sLegacySession);
			}
		}
		foreach (\array_unique($aLegacyKeys) as $sLegacyKey) {
			$aResult = \SnappyMail\Crypt::DecryptUrlSafe($sEncodedValues, $sLegacyKey);
			if (\is_array($aResult)) {
				return $aResult;
			}
		}
		return array();
	}

	public static function GetSessionToken(bool $generate = true): ?string
	{
		$sToken = \SnappyMail\Cookies::get(self::SESSION_TOKEN);
		if (!$sToken) {
			if (!$generate) {
				return null;
			}
			\SnappyMail\Log::debug('TOKENS', 'New SESSION_TOKEN');
			$sToken = \bin2hex(\random_bytes(32));
			\SnappyMail\Cookies::set(self::SESSION_TOKEN, $sToken);
		}
		return \hash('sha256', 'Session'.APP_SALT.$sToken.'Token'.APP_SALT);
	}

	/**
	 * @return string[]
	 */
	public static function GetLegacySessionTokenCandidates(): array
	{
		$sToken = \SnappyMail\Cookies::get(self::SESSION_TOKEN);
		if (!$sToken) {
			return [];
		}
		$aCandidates = [
			\sha1('Session'.APP_SALT.$sToken.'Token'.APP_SALT),
		];
		if (\defined('APP_SALT_LEGACY') && \APP_SALT_LEGACY !== \APP_SALT) {
			$aCandidates[] = \sha1('Session'.\APP_SALT_LEGACY.$sToken.'Token'.\APP_SALT_LEGACY);
		}
		return \array_values(\array_unique($aCandidates));
	}

	public static function GetConnectionToken(): string
	{
		$oActions = \RainLoop\Api::Actions();
		$oAccount = $oActions->getAccountFromToken(false);
//		$oAccount = $oActions->getMainAccountFromToken(false);
		if ($oAccount) {
			if ($oAccount instanceof \RainLoop\Model\AdditionalAccount) {
				return '2-' . \hash('sha256', APP_SALT.$oAccount->Hash());
			}
			return '1-' . \hash('sha256', APP_SALT.$oAccount->Hash());
		}
		$sToken = \SnappyMail\Cookies::get(self::CONNECTION_TOKEN);
		if (!$sToken) {
			$sToken = \bin2hex(\random_bytes(32));
			\SnappyMail\Cookies::set(self::CONNECTION_TOKEN, $sToken, \time() + 3600 * 24 * 30);
		}
		return '0-' . \hash('sha256', 'Connection'.APP_SALT.$sToken.'Token'.APP_SALT);
	}

	public static function GetCsrfToken(): string
	{
		return self::GetConnectionToken();
//		return \sha1('Csrf'.APP_SALT.self::GetConnectionToken().'Token'.APP_SALT);
	}

	public static function UpdateConnectionToken(): void
	{
		$sToken = \SnappyMail\Cookies::get(self::CONNECTION_TOKEN);
		if ($sToken) {
			\SnappyMail\Cookies::set(self::CONNECTION_TOKEN, $sToken, \time() + 3600 * 24 * 30);
		}
	}

	public static function ClearHtmlOutput(string $sHtml): string
	{
//		return $sHtml;
		return \preg_replace('/>\\s+</', '> <', \preg_replace(
			['@\\s*/>@', '/\\s*&nbsp;/i', '/&nbsp;\\s*/i', '/[\\r\\n\\t]+/'],
			['>', "\xC2\xA0", "\xC2\xA0", ' '],
			\trim($sHtml)
		));
	}

	public static function WebPath(): string
	{
		static $sAppPath;
		if (!$sAppPath) {
			$sAppPath = \rtrim(Api::Config()->Get('webmail', 'app_path', '')
				?: \preg_replace('#index\\.php.*$#D', '', $_SERVER['SCRIPT_NAME']),
			'/') . '/';
		}
		return $sAppPath;
	}

	public static function WebVersionPath(): string
	{
		/**
		 * TODO: solve this to support other paths.
		 * https://github.com/the-djmaze/snappymail/issues/685
		 */
		return self::WebPath() . \str_replace('\\', '/', \APP_VERSION_PATH) . '/';
	}

	public static function WebStaticPath(string $path = ''): string
	{
		return self::WebVersionPath() . 'static/' . $path;
	}

	public static function inOpenBasedir(string $name): string
	{
		static $open_basedir;
		if (null === $open_basedir) {
			$open_basedir = \array_filter(\explode(PATH_SEPARATOR, \ini_get('open_basedir')));
		}
		if ($open_basedir) {
			foreach ($open_basedir as $dir) {
				if (\str_starts_with($name, $dir)) {
					return true;
				}
			}
//			\SnappyMail\Log::warning('OpenBasedir', "open_basedir restriction in effect. {$name} is not within the allowed path(s): " . \ini_get('open_basedir'));
			return false;
		}
		return true;
	}

	public static function mkdir(string $directory, bool $throwException = true): bool
	{
		\clearstatcache();
		if (!\is_dir($directory)) {
			if (!\mkdir($directory, 0700, true)) {
				// Another request may create it concurrently, so only fail when it still doesn't exist
				\clearstatcache();
				if (!\is_dir($directory)) {
					if ($throwException) {
						throw new \RuntimeException("Failed to create directory: {$directory}");
					}
					return false;
				}
			} else {
				\clearstatcache();
			}
		}
/*
		if (!\is_writable($directory)) {
			throw new \Exception("Failed to access directory {$directory}");
		}
*/
		return \is_writable($directory);
	}

	public static function saveFile(string $filename, string $data): void
	{
		$dir = \dirname($filename);
		static::mkdir($dir);
		if (false === \file_put_contents($filename, $data, \LOCK_EX)) {
			throw new \RuntimeException('Failed to save file "'.$filename.'"');
		}
		\clearstatcache(true, $filename);
		\chmod($filename, 0600);
/*
		try {
		} catch (\Throwable $oException) {
			throw new \RuntimeException($oException->getMessage() . ': ' . \error_get_last()['message']);
		}
*/
	}
}
