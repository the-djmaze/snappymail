<?php

namespace SnappyMail\Repository;

use SnappyMail\PGP\GnuPG;
use SnappyMail\PGP\Keyservers;

abstract class Signature
{
	const KEY_URL = 'https://snappymail.eu/repository/releases.asc';
	const KEY_SUM = 'cd3f7cb808b95916ca470a3ffb6a98d6f1d7b69c5350869ac131941e78f441de';
	// Long Key ID is the last 16 bytes of the fingerprint
	const KEY_FINGERPRINT = '1016E47079145542F8BA133548208BA13290F3EB';
	// Key is base64_encode(substr(base64_decode(`gpg --export-ssh-key 48208BA13290F3EB!`), -32))
	const KEY_ED25519 = '2S2tvGavChACjtBastsKRThD3rsBW1LUZLmNZbs4uaE=';

	const SSL_URL = 'https://snappymail.eu/repository/releases.pub';
	const SSL_SUM = 'd4723cb2b7e283edd6cdd06ec7ba9f479f311d104fbdbed2bf36d252d58a0fca';

	public static function verifyPGP(string $data, string $signature): void
	{
		if (!\is_readable($data)) {
			throw new \ValueError('$data is not a file');
		}

		$signature = new \SnappyMail\PGP\Signature($signature);
		$info = $signature->info();
		if (static::KEY_FINGERPRINT !== $info['fingerprint']) {
			throw new \RuntimeException("Package PGP signature wrong key: {$info['fingerprint']}");
		}

		// Keep the repository verification keyring in SnappyMail's data directory,
		// rather than relying on the webserver process's HOME.
		$homedir = APP_PRIVATE_DATA . 'gnupg/repository';
		if (!\RainLoop\Utils::mkdir($homedir, false)) {
			throw new \RuntimeException("Could not create GnuPG home '{$homedir}'");
		}
		if ((\fileperms($homedir) & 0777) !== 0700 && !\chmod($homedir, 0700)) {
			throw new \RuntimeException("Could not set permissions on GnuPG home '{$homedir}'");
		}
		if (!\is_writable($homedir)) {
			throw new \RuntimeException("GnuPG home '{$homedir}' is not writable");
		}

		// Like: gpg --no-default-keyring --keyring /path/to/pubkey.gpg --verify /path/to/file.txt.gpg
		$gnupg = GnuPG::getInstance($homedir);
		if (!$gnupg) {
			throw new \RuntimeException('GnuPG is not supported');
		}
		static::importKey($gnupg);
		$result = $gnupg->verifyFile($data, $signature);

		if (!empty($result[0]['keyid'])) {
			// Long Key ID is the last 16 bytes of the fingerprint
			if (\substr(static::KEY_FINGERPRINT, -16) !== $result[0]['keyid']) {
				throw new \RuntimeException("Package PGP signature wrong key: {$result[0]['keyid']}");
			}
		} else if (empty($result[0]['fingerprint'])) {
			throw new \RuntimeException('Package PGP signature invalid');
		} else if (static::KEY_FINGERPRINT !== $result[0]['fingerprint']) {
			throw new \RuntimeException("Package PGP signature wrong key: {$result[0]['fingerprint']}");
		}
	}

	private static function importKey($gnupg): void
	{
		if (!\count($gnupg->keyInfo(static::KEY_FINGERPRINT))) {
			// Try local key
			$file = __DIR__ . '/releases.asc';
			if (\is_readable($file)) {
				if (!\hash_equals(static::KEY_SUM, \hash_file('sha256', $file))) {
					throw new \Exception('Repository invalid PGP public key');
				}
				$gnupg->importFile($file);
			}
			if (!\count($gnupg->keyInfo(static::KEY_FINGERPRINT))) {
				// Try to fetch from WKD server
				// https://snappymail.eu/.well-known/openpgpkey/hu/i4cdqgcarfjdjnba6y4jnf498asg8c6p
				$sKey = Keyservers::wkd('releases@snappymail.eu');
				$sKey && $gnupg->import($sKey);
				// Try to fetch from HKPS server
				if (!\count($gnupg->keyInfo(static::KEY_FINGERPRINT))) {
					$sKey = Keyservers::get(static::KEY_FINGERPRINT);
					$sKey && $gnupg->import($sKey);
					if (!\count($gnupg->keyInfo(static::KEY_FINGERPRINT))) {
						throw new \Exception('Repository PGP public key is missing');
/*
						$aKeys = Keyservers::index('releases@snappymail.eu');
						if ($aKeys) {
							$sKey = Keyservers::get($aKeys[0]['keyid']);
						}
*/
					}
				}
			}
		}
	}

	// Verify SSL signature
	public static function verifySSL(string $data, string $signature): void
	{
		if (!\is_readable($data)) {
			throw new \ValueError('$data is not a file');
		}
		if (512 !== \strlen($signature)) {
			throw new \ValueError('Package SSL signature is missing');
		}

		$pkey = __DIR__ . '/releases.pub';
		if (!\is_readable($pkey) || !\hash_equals(static::SSL_SUM, \hash_file('sha256', $pkey))) {
			throw new \Exception('Repository invalid SSL public key');
		}

		$result = \openssl_verify(
			\file_get_contents($data),
			$signature, // binary data
			\file_get_contents($pkey),
			\OPENSSL_ALGO_SHA256
		);
		if (1 === $result) {
			return;
		}
		if (0 === $result) {
			throw new \RuntimeException('Package SSL signature bad');
		}
		throw new \RuntimeException('Package SSL signature check failed');
	}

	public static function verifySodium(string $data, string $signature): void
	{
		if (!\is_callable('sodium_crypto_sign_verify_detached')) {
			throw new \RuntimeException('sodium_crypto_sign_verify_detached not callable');
		}

		if (!\is_readable($data)) {
			throw new \ValueError('$data is not a file');
		}

		$signature = new \SnappyMail\PGP\Signature($signature);
		$info = $signature->info();

		if ($info['fingerprint'] !== static::KEY_FINGERPRINT) {
			throw new \RuntimeException("Package PGP signature wrong key: {$info['fingerprint']}");
		}

		$rHash = \hash_init($info['hash_algorithm']);
		if (!\hash_update_file($rHash, $data)) {
			throw new \RuntimeException('Failed reading package for verification');
		}
		\hash_update($rHash, $info['hashed'] . "\x04\xFF" . \pack('N', \strlen($info['hashed'])));
		$digest = \hash_final($rHash, true);

		if (\substr($digest, 0, 2) !== $info['hash_head']
		 || !\sodium_crypto_sign_verify_detached($info['rs'], $digest, \base64_decode(static::KEY_ED25519))
		) {
			throw new \RuntimeException('Package signature does not match');
		}
	}

}
