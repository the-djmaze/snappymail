<?php

// Run with: php test/pqc-step1-upgrade.php

$_ENV['SNAPPYMAIL_INCLUDE_AS_API'] = true;
require __DIR__ . '/../index.php';

function check(bool $condition, string $message): void
{
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

// 1. APP_SALT is 256-bit (64 hex chars) while APP_SALT_LEGACY preserves the 128-bit MD5 salt
check(64 === strlen(APP_SALT), 'APP_SALT is not 256-bit hex');
check(defined('APP_SALT_LEGACY') && 32 === strlen(APP_SALT_LEGACY), 'APP_SALT_LEGACY is missing or not 128-bit hex');

// 2. Crypt uses full 256-bit keys and hitlessly decrypts legacy SHA-1 / APP_SALT_LEGACY tokens
$_COOKIE['smctoken'] = base64_encode(random_bytes(32));
$payload = ['user' => 'alice@example.com', 'secret' => 's3cr3t'];

$usedLegacy = null;
$jsonCipher = \SnappyMail\Crypt::EncryptToJSON($payload, 'passphrase');
check($payload === \SnappyMail\Crypt::DecryptFromJSON($jsonCipher, 'passphrase', true, $usedLegacy), 'v2 JSON round trip failed');
check(false === $usedLegacy, 'v2 token flagged as legacy');

// Simulate pre-upgrade token encrypted with APP_SALT_LEGACY + SHA-1 Passphrase
$nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
$legacyKey = str_pad('', SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES, sha1('passphrase' . APP_SALT_LEGACY, true));
$legacyCipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(json_encode($payload), APP_SALT_LEGACY, $nonce, $legacyKey);
$legacyJson = json_encode(array_map('base64_encode', ['sodium', $nonce, $legacyCipher]));
check($payload === \SnappyMail\Crypt::DecryptFromJSON($legacyJson, 'passphrase', true, $usedLegacy), 'legacy token failed to decrypt');
check(true === $usedLegacy, 'legacy token not flagged as legacy');

// Simulate AbstractConfig::getDecrypted() passing APP_SALT when stored blob used APP_SALT_LEGACY
$legacySaltKey = str_pad('', SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES, sha1(APP_SALT_LEGACY . APP_SALT_LEGACY, true));
$legacySaltCipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(json_encode($payload), APP_SALT_LEGACY, $nonce, $legacySaltKey);
$legacySaltJson = json_encode(array_map('base64_encode', ['sodium', $nonce, $legacySaltCipher]));
$usedLegacy = false;
check($payload === \SnappyMail\Crypt::DecryptFromJSON($legacySaltJson, APP_SALT, true, $usedLegacy), 'APP_SALT config legacy token failed to decrypt');
check(true === $usedLegacy, 'APP_SALT config legacy token not flagged as legacy');

// Wrong key still fails cleanly
check(null === \SnappyMail\Crypt::DecryptFromJSON($legacyJson, 'wrong-passphrase'), 'wrong passphrase decrypted legacy token');

// 3. SSLContext, Application, and default.json defaults
$sslRef = new ReflectionClass(\MailSo\Net\SSLContext::class);
check(2 === $sslRef->getProperty('security_level')->getDefaultValue(), 'SSLContext default property security_level not 2');

$defaultJson = json_decode(file_get_contents(__DIR__ . '/../snappymail/v/0.0.0/app/domains/default.json'), true);
check(2 === $defaultJson['IMAP']['ssl']['security_level'], 'default.json IMAP security_level not 2');
check(2 === $defaultJson['SMTP']['ssl']['security_level'], 'default.json SMTP security_level not 2');
check(2 === $defaultJson['Sieve']['ssl']['security_level'], 'default.json Sieve security_level not 2');

$appConfig = new \RainLoop\Config\Application();
check('aes-256-cbc' === $appConfig->Get('security', 'encrypt_cipher'), 'Application default encrypt_cipher not aes-256-cbc');
check(2 === (int) $appConfig->Get('ssl', 'security_level'), 'Application default security_level not 2');

// 4. S/MIME defaults
$cert = new \SnappyMail\SMime\Certificate();
check('sha384' === $cert->digest, 'SMime Certificate digest not sha384');
$smimeRef = new ReflectionClass(\SnappyMail\SMime\OpenSSL::class);
$cipherProp = $smimeRef->getProperty('cipher_algo');
$cipherProp->setAccessible(true);
$smime = new \SnappyMail\SMime\OpenSSL(sys_get_temp_dir());
check(OPENSSL_CIPHER_AES_256_CBC === $cipherProp->getValue($smime), 'SMime OpenSSL default cipher not AES-256-CBC');

// 5. Repository key SHA-256 pins match bundled keys
$repoDir = __DIR__ . '/../snappymail/v/0.0.0/app/libraries/snappymail/repository';
check(hash_equals(\SnappyMail\Repository\Signature::KEY_SUM, hash_file('sha256', $repoDir . '/releases.asc')), 'Repository KEY_SUM SHA-256 mismatch');
check(hash_equals(\SnappyMail\Repository\Signature::SSL_SUM, hash_file('sha256', $repoDir . '/releases.pub')), 'Repository SSL_SUM SHA-256 mismatch');

// 6. Account Hash vs LegacyHash + MainAccount CryptKey hitless upgrade
$oDomain = \RainLoop\Api::Actions()->DomainProvider()->Load('example.com', true)
	?: \RainLoop\Model\Domain::NewInstanceFromDomainConfigArray('example.com', $defaultJson);
$oMain = new \RainLoop\Model\MainAccount();
$oMain->setCredentials($oDomain, 'pqc-test@example.com', 'pqc-test@example.com', new \SnappyMail\SensitiveString('mail-pass'));
check(64 === strlen($oMain->Hash()), 'Account::Hash() is not SHA-256 hex');
check(40 === strlen($oMain->LegacyHash()), 'Account::LegacyHash() is not SHA-1 hex');
check($oMain->Hash() !== $oMain->LegacyHash(), 'Account Hash and LegacyHash should differ');

// Pre-seed a legacy .cryptkey encrypted with APP_SALT_LEGACY + SHA-1 Passphrase
$oStorage = \RainLoop\Api::Actions()->StorageProvider();
$legacyHexKey = sha1('mail-pass' . APP_SALT_LEGACY);
$legacyCryptKeyJson = json_encode(array_map('base64_encode', [
	'sodium',
	$nonce,
	sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
		json_encode($legacyHexKey),
		APP_SALT_LEGACY,
		$nonce,
		str_pad('', SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES, sha1('mail-pass' . APP_SALT_LEGACY, true))
	)
]));
$oStorage->Put($oMain, \RainLoop\Providers\Storage\Enumerations\StorageType::ROOT, '.cryptkey', $legacyCryptKeyJson);
$rawKey = $oMain->CryptKey();
check(hex2bin($legacyHexKey) === $rawKey, 'MainAccount::CryptKey() did not preserve unwrapped key on legacy migration');
$resealed = $oStorage->Get($oMain, \RainLoop\Providers\Storage\Enumerations\StorageType::ROOT, '.cryptkey');
check($resealed !== $legacyCryptKeyJson, 'MainAccount::CryptKey() did not re-seal legacy .cryptkey');
$usedLegacy = null;
check($legacyHexKey === \SnappyMail\Crypt::DecryptFromJSON($resealed, 'mail-pass', true, $usedLegacy), 'Re-sealed .cryptkey failed to decrypt');
check(false === $usedLegacy, 'Re-sealed .cryptkey still marked as legacy');

// Clean up and verify fresh .cryptkey is 256-bit (32 bytes)
$oStorage->Clear($oMain, \RainLoop\Providers\Storage\Enumerations\StorageType::ROOT, '.cryptkey');
$oFreshMain = new \RainLoop\Model\MainAccount();
$oFreshMain->setCredentials($oDomain, 'pqc-test@example.com', 'pqc-test@example.com', new \SnappyMail\SensitiveString('mail-pass'));
check(32 === strlen($oFreshMain->CryptKey()), 'Fresh MainAccount::CryptKey() is not 256 bits');
$oStorage->DeleteStorage('pqc-test@example.com');
@rmdir(APP_PRIVATE_DATA . 'storage/example.com');

// 7. EncodeKeyValuesQ / DecodeKeyValuesQ hitless fallback
$_COOKIE[\RainLoop\Utils::SESSION_TOKEN] = bin2hex(random_bytes(16));
$qData = ['token', 'abc123'];
$qNew = \RainLoop\Utils::EncodeKeyValuesQ($qData, 'custom');
check($qData === \RainLoop\Utils::DecodeKeyValuesQ($qNew, 'custom'), 'EncodeKeyValuesQ/DecodeKeyValuesQ round trip failed');

// Simulate pre-upgrade Q token
$rawSess = $_COOKIE[\RainLoop\Utils::SESSION_TOKEN];
$oldSess = sha1('Session' . APP_SALT_LEGACY . $rawSess . 'Token' . APP_SALT_LEGACY);
$oldQKey = sha1(APP_SALT_LEGACY . 'customQ' . $oldSess);
$oldQEnc = implode('.', array_map(
	'MailSo\\Base\\Utils::UrlSafeBase64Encode',
	[
		'sodium',
		$nonce,
		sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
			json_encode($qData),
			APP_SALT_LEGACY,
			$nonce,
			str_pad('', SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES, sha1($oldQKey . APP_SALT_LEGACY, true))
		)
	]
));
check($qData === \RainLoop\Utils::DecodeKeyValuesQ($oldQEnc, 'custom'), 'DecodeKeyValuesQ legacy fallback failed');

// 8. Optional plugin check when ai-suite is present
if (is_file(__DIR__ . '/../plugins/ai-suite/lib/Crypto.php')) {
	require_once __DIR__ . '/../plugins/ai-suite/lib/Crypto.php';
	$iv = random_bytes(12);
	$tag = '';
	$legacyAiKey = hash_hkdf('sha256', APP_SALT_LEGACY . '|stored-key-0123456789abcdef0123456789abcdef', 32, 'snappymail-ai-suite:aes-256-gcm:v1:ctx', APP_SALT_LEGACY);
	$ct = openssl_encrypt('sk-legacy-api-key', 'aes-256-gcm', $legacyAiKey, OPENSSL_RAW_DATA, $iv, $tag, 'ai-suite:v1:ctx', 16);
	$aiEnv = json_encode(['key_version' => 'v1', 'iv' => bin2hex($iv), 'ciphertext' => base64_encode($ct), 'tag' => bin2hex($tag)]);
	$ring = [
		'v1' => APP_SALT . '|stored-key-0123456789abcdef0123456789abcdef',
		'v0_legacy_salt' => APP_SALT_LEGACY . '|stored-key-0123456789abcdef0123456789abcdef',
	];
	check('sk-legacy-api-key' === \Plugins\AiSuite\Crypto::decrypt($aiEnv, 'ctx', $ring), 'AiSuite Crypto legacy APP_SALT_LEGACY fallback failed');
}

echo "pqc-step1-upgrade: ok\n";
