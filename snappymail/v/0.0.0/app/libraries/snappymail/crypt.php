<?php
/**
 * This class encrypts any data into JSON format.
 * Decrypted Objects are returned as Array.
 */

namespace SnappyMail;

abstract class Crypt
{
	protected static $cipher = '';

	public static function listCiphers(): array
	{
		$list = array();
		if (\function_exists('openssl_get_cipher_methods')) {
			$list = \openssl_get_cipher_methods();
			$list = \array_diff($list, \array_map('strtoupper',$list));
			$list = \array_filter($list, function($v){
				// DES/ECB/bf/rc insecure, GCM/CCM not supported
				return !\preg_match('/(^(des|bf|rc))|-(ecb|gcm|ccm|ocb|siv|cts)|wrap/i', $v);
			});
			\natcasesort($list);
		}
		return $list;
	}

	public static function cipherSupported(string $cipher): bool
	{
		if (!\in_array($cipher, static::listCiphers())) {
			return false;
		}
		// openssl_get_cipher_methods() lists ciphers the provider will not
		// actually use. On OpenSSL 3 the aes-*-cbc-hmac-* and *-xts families are
		// listed and then fail at the first call, and aes-256-cbc-hmac-sha1 is
		// the default below, so asking the list is not enough: encrypt a byte.
		$err_level = \error_reporting(0);
		try {
			$iLength = (int) \openssl_cipher_iv_length($cipher);
			return 0 < $iLength
				&& false !== \openssl_encrypt('.', $cipher, 'key', OPENSSL_RAW_DATA, \random_bytes($iLength));
		} catch (\Throwable $e) {
			return false;
		} finally {
			\error_reporting($err_level);
		}
	}

	public static function setCipher(string $cipher): bool
	{
		if (static::cipherSupported($cipher)) {
			static::$cipher = $cipher;
			return true;
		}
		Log::error('Crypt', "OpenSSL no support for cipher '{$cipher}'");
		// Without a cipher that works, Encrypt() falls through to xxtea, which
		// Decrypt() then refuses because openssl_decrypt() exists: the server
		// stops accepting the tokens it just minted and nobody can log in.
		// Keep openssl usable instead, on whatever cipher this build will run.
		foreach (['aes-256-cbc', 'aes-192-cbc', 'aes-128-cbc'] as $sFallback) {
			if ($sFallback !== $cipher && static::cipherSupported($sFallback)) {
				Log::warning('Crypt', "OpenSSL falling back to cipher '{$sFallback}'");
				static::$cipher = $sFallback;
//				\RainLoop\Api::Config()->Set('security', 'encrypt_cipher', $sFallback);
//				\RainLoop\Api::Config()->Save();
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether Encrypt() can really reach openssl, which is not the same question
	 * as whether openssl_decrypt() exists: a build can have the functions and no
	 * cipher this code will run.
	 */
	public static function openSSLUsable(): bool
	{
		return \is_callable('openssl_encrypt') && '' !== static::$cipher;
	}

	/**
	 * When $key is empty, it will use the smctoken.
	 */
	private static function rawKey(
		#[\SensitiveParameter]
		?string $key
	): string
	{
		if (!$key) {
			if (empty($_COOKIE['smctoken'])) {
				\SnappyMail\Cookies::set('smctoken', \base64_encode(\random_bytes(32)), 0, false);
//				throw new \RuntimeException('Missing smctoken');
			}
			$key = $_COOKIE['smctoken'] . APP_VERSION;
		}
		return $key;
	}

	private static function Passphrase(
		#[\SensitiveParameter]
		?string $key,
		string $salt = APP_SALT,
		bool $legacyKdf = false
	): string
	{
		$key = static::rawKey($key);
		if ($legacyKdf) {
			return \sha1($key . $salt, true);
		}
		return \hash_hkdf('sha256', $key, 32, 'snappymail-crypt', $salt);
	}

	public static function Decrypt(array $data,
		#[\SensitiveParameter]
		?string $key = null,
		bool $refuseXXTEA = true,
		?bool &$usedLegacy = null
	): mixed
	{
		$usedLegacy = false;
		if (3 === \count($data) && isset($data[0], $data[1], $data[2]) && \strlen($data[0])) {
			// The algorithm name comes from the token, so it must not be able to
			// pick a weaker one than Encrypt() would have used. Xxtea is only
			// written when neither sodium nor openssl is available; anywhere else
			// an xxtea token was not made by this server, and before the key
			// derivation fix below its 16 byte salt was the entire key, so anyone
			// could mint one.
			$algo = \strtolower($data[0]);
			$fn = "{$algo}Decrypt";
			if ($refuseXXTEA && 'xxtea' === $algo
			 && (\is_callable('sodium_crypto_aead_xchacha20poly1305_ietf_decrypt') || static::openSSLUsable())
			) {
				Log::warning('Crypt', 'xxtea token refused, a stronger algorithm is available');
			} else if (\in_array($algo, ['sodium', 'openssl', 'xxtea'], true) && \method_exists(__CLASS__, $fn)) {
				// Try current 256-bit HKDF + APP_SALT first; fall back hitlessly to
				// pre-upgrade SHA-1 Passphrase and/or APP_SALT_LEGACY for stored blobs.
				$attempts = [
					[$key, APP_SALT, false],
					[$key, APP_SALT, true],
				];
				if (\defined('APP_SALT_LEGACY') && APP_SALT_LEGACY !== APP_SALT) {
					$legacyKey = (APP_SALT === $key) ? APP_SALT_LEGACY : $key;
					$attempts[] = [$legacyKey, APP_SALT_LEGACY, true];
				}
				$lastError = null;
				foreach ($attempts as [$attemptKey, $attemptSalt, $legacyKdf]) {
					try {
						$result = static::{$fn}($data[2], $data[1], $attemptKey, $attemptSalt, $legacyKdf);
						if (\is_string($result)) {
							$decoded = static::jsonDecode($result);
							$usedLegacy = $legacyKdf || ($attemptSalt !== APP_SALT);
							return $decoded;
						}
					} catch (\Throwable $e) {
						$lastError = $e;
					}
				}
				if ($lastError) {
					Log::error('Crypt', "{$fn}(): {$lastError->getMessage()}\n{$lastError->getTraceAsString()}");
				} else {
					Log::error('Crypt', "{$fn}(): invalid \$data or \$key");
				}
			} else {
				Log::warning('Crypt', "{$fn} does not exists");
			}
		} else {
			Log::warning('Crypt', 'Decrypt() invalid $data');
		}
		return null;
	}

	public static function DecryptFromJSON(string $data,
		#[\SensitiveParameter]
		?string $key = null,
		bool $refuseXXTEA = true,
		?bool &$usedLegacy = null
	): mixed
	{
		$data = static::jsonDecode($data);
		if (!\is_array($data)) {
			Log::notice('Crypt', 'DecryptFromJSON() invalid $data');
			return null;
		}
		return static::Decrypt(\array_map('base64_decode', $data), $key, $refuseXXTEA, $usedLegacy);
	}

	public static function DecryptUrlSafe(string $data,
		#[\SensitiveParameter]
		?string $key = null,
		bool $refuseXXTEA = true,
		?bool &$usedLegacy = null
	): mixed
	{
		$data = \explode('.', $data);
		if (!\is_array($data)) {
			Log::notice('Crypt', 'DecryptUrlSafe() invalid $data');
			return null;
		}
		return static::Decrypt(\array_map('MailSo\\Base\\Utils::UrlSafeBase64Decode', $data), $key, $refuseXXTEA, $usedLegacy);
	}

	public static function Encrypt(
		#[\SensitiveParameter]
		$data,
		#[\SensitiveParameter]
		?string $key = null
	): array
	{
		$data = \json_encode($data);

		if (\is_callable('sodium_crypto_aead_xchacha20poly1305_ietf_decrypt')) {
			try {
				$nonce = \random_bytes(\SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
				return ['sodium', $nonce, static::SodiumEncrypt($data, $nonce, $key)];
			} catch (\Throwable $e) {
				Log::error('Crypt', 'Sodium ' . $e->getMessage());
			}
		}

		// Too much OpenSSL v3 issues ?
//		if (\is_callable('openssl_encrypt') && OPENSSL_VERSION_NUMBER < 805306368) {
		if (\is_callable('openssl_encrypt')) {
			try {
				$iv = \random_bytes(\openssl_cipher_iv_length(static::$cipher));
				return ['openssl', $iv, static::OpenSSLEncrypt($data, $iv, $key)];
			} catch (\Throwable $e) {
				Log::error('Crypt', 'OpenSSL ' . $e->getMessage());
			}
		}

		$salt = \random_bytes(16);
		return ['xxtea', $salt, static::XxteaEncrypt($data, $salt, $key)];
/*
		if (static::{"{$result[0]}Decrypt"}($result[2], $result[1], $key) !== $data) {
			throw new \RuntimeException('Encrypt/Decrypt mismatch');
		}
*/
	}

	public static function EncryptToJSON(
		#[\SensitiveParameter]
		$data,
		#[\SensitiveParameter]
		?string $key = null
	): string
	{
		return \json_encode(\array_map('base64_encode', static::Encrypt($data, $key)));
	}

	public static function EncryptUrlSafe(
		#[\SensitiveParameter]
		$data,
		#[\SensitiveParameter]
		?string $key = null
	): string
	{
		return \implode('.', \array_map('MailSo\\Base\\Utils::UrlSafeBase64Encode', static::Encrypt($data, $key)));
	}

	public static function SodiumDecrypt(string $data, string $nonce,
		#[\SensitiveParameter]
		?string $key = null,
		string $salt = APP_SALT,
		bool $legacyKdf = false
	): string|false
	{
		if (!\is_callable('sodium_crypto_aead_xchacha20poly1305_ietf_decrypt')) {
			throw new \Exception('sodium_crypto_aead_xchacha20poly1305_ietf_decrypt not callable');
		}
		$pass = static::Passphrase($key, $salt, $legacyKdf);
		if ($legacyKdf) {
			$pass = \str_pad('', \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES, $pass);
		}
		return \sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
			$data,
			$salt,
			$nonce,
			$pass
		);
	}

	public static function SodiumEncrypt(
		#[\SensitiveParameter]
		string $data,
		string $nonce,
		#[\SensitiveParameter]
		?string $key = null
	): string
	{
		if (!\is_callable('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt')) {
			throw new \Exception('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt not callable');
		}
		$result = \sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
			$data,
			APP_SALT,
			$nonce,
			static::Passphrase($key)
		);
		if (!$result) {
			throw new \RuntimeException('Sodium encryption failed');
		}
		return $result;
	}

	public static function OpenSSLDecrypt(string $data, string $iv,
		#[\SensitiveParameter]
		?string $key = null,
		string $salt = APP_SALT,
		bool $legacyKdf = false
	): string|false
	{
		if (!$data || !$iv) {
			throw new \ValueError('$data or $iv is empty string');
		}
		if (!\is_callable('openssl_decrypt')) {
			throw new \Exception('openssl_decrypt not callable');
		}
		if (!static::$cipher) {
			throw new \RuntimeException('openssl $cipher not set');
		}
		Log::debug('Crypt', 'openssl_decrypt() with cipher ' . static::$cipher);
		return \openssl_decrypt(
			$data,
			static::$cipher,
			static::Passphrase($key, $salt, $legacyKdf),
			OPENSSL_RAW_DATA,
			$iv
		);
	}

	public static function OpenSSLEncrypt(
		#[\SensitiveParameter]
		string $data,
		string $iv,
		#[\SensitiveParameter]
		?string $key = null
	): string
	{
		if (!$data || !$iv) {
			throw new \ValueError('$data or $iv is empty string');
		}
		if (!\is_callable('openssl_encrypt')) {
			throw new \Exception('openssl_encrypt not callable');
		}
		if (!static::$cipher) {
			throw new \RuntimeException('openssl $cipher not set');
		}
		Log::debug('Crypt', 'openssl_encrypt() with cipher ' . static::$cipher);
		$result = \openssl_encrypt(
			$data,
			static::$cipher,
			static::Passphrase($key),
			OPENSSL_RAW_DATA,
			$iv
		);
		if (!$result) {
			throw new \RuntimeException('OpenSSL encryption with ' . static::$cipher . ' failed');
		}
		return $result;
	}

	/**
	 * XXTEA takes a 128 bit key and reads only the first 16 bytes of what it is
	 * given. The key used to be $salt . Passphrase(), and the salt is 16 random
	 * bytes stored in the token, so the server secret never took part: xxtea
	 * tokens could be read and forged by anyone. Hash the two together instead.
	 * Tokens made under the old derivation no longer decrypt; they were never
	 * keyed by this server.
	 */
	private static function XxteaKey(string $salt,
		#[\SensitiveParameter]
		?string $key,
		string $appSalt = APP_SALT,
		bool $legacyKdf = false
	): string
	{
		return \substr(\hash('sha256', $salt . static::Passphrase($key, $appSalt, $legacyKdf), true), 0, 16);
	}

	public static function XxteaDecrypt(string $data, string $salt,
		#[\SensitiveParameter]
		?string $key = null,
		string $appSalt = APP_SALT,
		bool $legacyKdf = false
	): mixed
	{
		if (!$data || !$salt) {
			throw new \ValueError('$data or $salt is empty string');
		}
		$key = static::XxteaKey($salt, $key, $appSalt, $legacyKdf);
		return \is_callable('xxtea_decrypt')
			? \xxtea_decrypt($data, $key)
			: \MailSo\Base\Xxtea::decrypt($data, $key);
	}

	public static function XxteaEncrypt(
		#[\SensitiveParameter]
		string $data,
		string $salt,
		#[\SensitiveParameter]
		?string $key = null
	): string
	{
		if (!$data || !$salt) {
			throw new \ValueError('$data or $salt is empty string');
		}
		$key = static::XxteaKey($salt, $key);
		$result = \is_callable('xxtea_encrypt')
			? \xxtea_encrypt($data, $key)
			: \MailSo\Base\Xxtea::encrypt($data, $key);
		if (!$result) {
			throw new \RuntimeException('Xxtea encryption failed');
		}
		return $result;
	}

	private static function jsonDecode(string $data): mixed
	{
		return \json_decode($data, true, 512, JSON_THROW_ON_ERROR);
	}

}

\SnappyMail\Crypt::setCipher(\RainLoop\Api::Config()->Get('security', 'encrypt_cipher', 'aes-256-cbc'));
