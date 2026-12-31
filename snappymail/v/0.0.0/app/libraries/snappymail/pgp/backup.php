<?php
/**
 * This class is inspired by PEAR Crypt_GPG and PECL gnupg
 * It does not support gpg v1 because that is missing ECDH, ECDSA, EDDSA
 * It does not support gpg < v2.2.5 as they are from before 2018
 */

namespace SnappyMail\PGP;

use RainLoop\Providers\Storage\Enumerations\StorageType;

class Backup
{
	public static function PGPKey(string $key, string $keyId = '', $doDelete = false): bool
	{
		$oActions = \RainLoop\Api::Actions();
		$oAccount = $oActions->getMainAccountFromToken();
		if ($oAccount) {
			$keyId = $keyId ? "0x{$keyId}" : \hash('sha256', $key);
			$dir = $oActions->StorageProvider()->GenerateFilePath(
				$oAccount,
				StorageType::PGP,
				true
			);
			if (\str_contains($key, 'PGP PRIVATE KEY')) {
				$fileName = "{$dir}{$keyId}.key";
				if ($doDelete) {
					return !\file_exists($fileName) || \unlink($fileName);
				}
				$hash = $oAccount->CryptKey();
				$key = \SnappyMail\Crypt::Encrypt($key, $hash);
				$key[1] = \base64_encode($key[1]);
				$key[2] = \base64_encode($key[2]);
				$key[3] = \hash_hmac('sha256', $key[2], $hash);
				return !!\file_put_contents($fileName, \json_encode($key));
			}
			if (\str_contains($key, 'PGP PUBLIC KEY')) {
				$fileName = "{$dir}{$keyId}_public.asc";
				if ($doDelete) {
					return !\file_exists($fileName) || \unlink($fileName);
				}
				return !!\file_put_contents($fileName, $key);
			}
		}
		return false;
	}

	public static function getKeys(): array
	{
		$result = [
			'public' => [],
			'private' => []
		];
		$oActions = \RainLoop\Api::Actions();
		$oAccount = $oActions->getMainAccountFromToken();
		if ($oAccount) {
			$dir = $oActions->StorageProvider()->GenerateFilePath(
				$oAccount,
				StorageType::PGP,
				true
			);
			foreach (\glob("{$dir}*") as $file) {
				if (\is_file($file)) {
					if ('_public.asc' === \substr($file, -11)) {
						$result['public'][] = [
							'id' => \basename($file),
							'value' => \file_get_contents($file),
						];
					} else if ('.key' === \substr($file, -4)) {
						$key = \json_decode(\file_get_contents($file));
						if (\is_array($key) && 4 === \count($key)) {
							$mac = \array_pop($key);
							$hash = $oAccount->CryptKey();
							$bValidMac = !empty($key[2]) && \is_string($mac) && (
								(64 === \strlen($mac) && \hash_equals(\hash_hmac('sha256', $key[2], $hash), $mac))
								|| (40 === \strlen($mac) && \hash_equals(\hash_hmac('sha1', $key[2], $hash), $mac))
							);
							if ($bValidMac) {
								$key[1] = \base64_decode($key[1]);
								$key[2] = \base64_decode($key[2]);
								$usedLegacy = false;
								$sPlainKey = \SnappyMail\Crypt::Decrypt($key, $hash, true, $usedLegacy);
								if (\is_string($sPlainKey)) {
									if ($usedLegacy || 40 === \strlen($mac)) {
										// Hitlessly upgrade stored PGP private key backup to v2 Crypt + HMAC-SHA256
										$newKey = \SnappyMail\Crypt::Encrypt($sPlainKey, $hash);
										$newKey[1] = \base64_encode($newKey[1]);
										$newKey[2] = \base64_encode($newKey[2]);
										$newKey[3] = \hash_hmac('sha256', $newKey[2], $hash);
										@\file_put_contents($file, \json_encode($newKey));
									}
									$result['private'][] = [
										'id' => \basename($file),
										'value' => $sPlainKey,
									];
								}
							}
						}
					}
				}
			}
		}
		return $result;
	}
}
