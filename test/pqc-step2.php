<?php

// Run with: php test/pqc-step2.php

$_ENV['SNAPPYMAIL_INCLUDE_AS_API'] = true;
require __DIR__ . '/../index.php';

function check(bool $condition, string $message): void
{
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

$tmpDir = sys_get_temp_dir() . '/pqc-step2-test-' . getmypid();
mkdir($tmpDir, 0700, true);

try {
	// 1. Application defaults & SSLContext serialization
	$appConfig = new \RainLoop\Config\Application();
	check('auto' === $appConfig->Get('security', 'pgp_engine'), 'Default pgp_engine not auto');
	check(false === (bool) $appConfig->Get('ssl', 'tls13_only'), 'Default tls13_only not false');
	check(str_contains((string) $appConfig->Get('ssl', 'ec_curves'), 'X25519MLKEM768'), 'Default ec_curves missing X25519MLKEM768');

	$sslCtx = new \MailSo\Net\SSLContext();
	$sslArr = $sslCtx->jsonSerialize();
	check(!array_key_exists('tls13_only', $sslArr), 'SSLContext jsonSerialize leaked tls13_only');

	// 2. OpenSSL 3.5+ ML-DSA-65 S/MIME certificate generation, signing, and verification
	if (\SnappyMail\SMime\OpenSSL::supportsCMS()) {
		$cert = new \SnappyMail\SMime\Certificate();
		$cert->keyAlgorithm = 'ML-DSA-65';
		$cert->distinguishedName = [
			'commonName' => 'Alice PQC',
			'emailAddress' => 'alice@example.com',
		];
		$pass = new \SnappyMail\SensitiveString('pqc-pass-123');
		$pair = $cert->createSelfSigned($pass);
		check(!empty($pair['pkey']) && !empty($pair['x509']), 'ML-DSA-65 cert generation failed');
		check(str_contains($pair['x509'], 'BEGIN CERTIFICATE'), 'ML-DSA-65 cert PEM missing');

		$smime = new \SnappyMail\SMime\OpenSSL($tmpDir);
		$smime->setCertificate($pair['x509']);
		$smime->setPrivateKey($pair['pkey'], $pass);

		$mimeBody = "Content-Type: text/plain\r\n\r\nTransfer 500 EUR to account A.\r\n";

		// Detached ML-DSA-65 CMS signature
		$detachedSig = $smime->sign($mimeBody, true);
		check(!empty($detachedSig), 'ML-DSA-65 detached sign failed');
		check('sha-512' === $smime->getMicAlg(), 'ML-DSA-65 micalg not sha-512');

		$boundary = '----testboundary' . bin2hex(random_bytes(4));
		$detachedEml = "MIME-Version: 1.0\r\n"
			. "Content-Type: multipart/signed; protocol=\"application/pkcs7-signature\"; micalg=\"sha-512\"; boundary=\"{$boundary}\"\r\n\r\n"
			. "--{$boundary}\r\n"
			. $mimeBody . "\r\n"
			. "--{$boundary}\r\n"
			. "Content-Type: application/pkcs7-signature; name=\"smime.p7s\"\r\n"
			. "Content-Transfer-Encoding: base64\r\n\r\n"
			. $detachedSig . "\r\n"
			. "--{$boundary}--\r\n";

		$res = $smime->verify($detachedEml, null, false);
		check(true === ($res['success'] ?? false), 'ML-DSA-65 detached verify failed');

		$tamperedDetached = str_replace('account A', 'account B', $detachedEml);
		$resTampered = $smime->verify($tamperedDetached, null, false);
		check(false === ($resTampered['success'] ?? true), 'ML-DSA-65 detached accepted tampered content');

		// Opaque ML-DSA-65 CMS signature
		$opaqueSig = $smime->sign($mimeBody, false);
		check(!empty($opaqueSig), 'ML-DSA-65 opaque sign failed');
		$opaqueEml = "MIME-Version: 1.0\r\n"
			. "Content-Type: application/pkcs7-mime; smime-type=signed-data; name=\"smime.p7m\"\r\n"
			. "Content-Transfer-Encoding: base64\r\n\r\n"
			. $opaqueSig;

		$resOpaque = $smime->verify($opaqueEml, null, true);
		check(true === ($resOpaque['success'] ?? false), 'ML-DSA-65 opaque verify failed');
		check(str_contains((string) ($resOpaque['body'] ?? ''), 'account A'), 'ML-DSA-65 opaque body missing');

		$der = base64_decode($opaqueSig);
		$pos = strpos($der, 'account A');
		check(false !== $pos, 'Could not locate payload in opaque DER');
		$der[$pos + 8] = 'B';
		$tamperedOpaque = "MIME-Version: 1.0\r\n"
			. "Content-Type: application/pkcs7-mime; smime-type=signed-data; name=\"smime.p7m\"\r\n"
			. "Content-Transfer-Encoding: base64\r\n\r\n"
			. chunk_split(base64_encode($der), 64, "\r\n");
		$resOpaqueTampered = $smime->verify($tamperedOpaque, null, true);
		check(false === ($resOpaqueTampered['success'] ?? true), 'ML-DSA-65 opaque accepted tampered content');
		check(str_contains((string) ($resOpaqueTampered['body'] ?? ''), 'account B'), 'ML-DSA-65 opaque tampered body not extracted');

		// 3. CMS AES-256-GCM AuthEnvelopedData round-trip (classical RSA key)
		$rsaKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$rsaCert = openssl_csr_sign(openssl_csr_new(['commonName' => 'bob@example.com'], $rsaKey), null, $rsaKey, 1);
		openssl_x509_export($rsaCert, $rsaCertPem);
		openssl_pkey_export($rsaKey, $rsaKeyPem);

		$smimeCms = new \SnappyMail\SMime\OpenSSL($tmpDir);
		$smimeCms->useCMS = true;
		$smimeCms->setCertificate($rsaCertPem);
		$smimeCms->setPrivateKey($rsaKeyPem);
		$encB64 = $smimeCms->encrypt($mimeBody, [$rsaCertPem]);
		check(!empty($encB64), 'CMS AES-256-GCM encrypt failed');
		$encEml = "MIME-Version: 1.0\r\n"
			. "Content-Type: application/pkcs7-mime; smime-type=enveloped-data; name=\"smime.p7m\"\r\n"
			. "Content-Transfer-Encoding: base64\r\n\r\n"
			. $encB64;
		$dec = $smimeCms->decrypt($encEml);
		check(str_contains((string) $dec, 'Transfer 500 EUR to account A.'), 'CMS AES-256-GCM decrypt mismatch');
	}

	// 4. Sequoia key list parser & interface behavior
	$sqParse = new ReflectionMethod(\SnappyMail\PGP\Sequoia::class, 'parseKeysInfo');
	$sqParse->setAccessible(true);
	$sampleSqOut = <<<TXT
 - 0123456789ABCDEF0123456789ABCDEF01234567
   - user ID: Alice PQC <alice@example.com>
   - usable for: signing, encryption
TXT;
	$parsed = $sqParse->invoke(null, $sampleSqOut, false);
	check(1 === count($parsed), 'Sequoia parseKeysInfo count mismatch');
	check('0123456789ABCDEF0123456789ABCDEF01234567' === $parsed[0]['subkeys'][0]['fingerprint'], 'Sequoia fingerprint parse failed');
	check('alice@example.com' === $parsed[0]['uids'][0]['email'], 'Sequoia email parse failed');
	check(true === $parsed[0]['can_verify'] && true === $parsed[0]['can_encrypt'], 'Sequoia usage flags parse failed');

	// 5. CURL hybrid PQ TLS 1.3 handshake against openssl s_server -groups X25519MLKEM768
	if (function_exists('proc_open') && \SnappyMail\SMime\OpenSSL::supportsCMS()) {
		$rsaKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$rsaCert = openssl_csr_sign(openssl_csr_new(['commonName' => 'localhost'], $rsaKey), null, $rsaKey, 1);
		openssl_x509_export_to_file($rsaCert, "{$tmpDir}/tls.crt");
		openssl_pkey_export_to_file($rsaKey, "{$tmpDir}/tls.key");

		$port = 18500 + (getmypid() % 1000);
		$cmd = sprintf(
			'openssl s_server -accept %d -cert %s -key %s -groups X25519MLKEM768 -tls1_3 -www',
			$port,
			escapeshellarg("{$tmpDir}/tls.crt"),
			escapeshellarg("{$tmpDir}/tls.key")
		);
		$pipes = [];
		$srv = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $tmpDir);
		if (is_resource($srv)) {
			usleep(400000);
			try {
				$http = \SnappyMail\HTTP\Request::factory('curl');
				$http->verify_peer = false;
				$http->block_private_ips = false;
				$http->timeout = 3;
				$resp = $http->doRequest('GET', "https://localhost:{$port}/");
				check(200 === $resp->status && str_contains($resp->body, 'TLSv1.3'), 'CURL X25519MLKEM768 TLS 1.3 request failed');
			} finally {
				proc_terminate($srv);
				foreach ($pipes as $p) {
					is_resource($p) && fclose($p);
				}
				proc_close($srv);
			}
		}
	}

	echo "pqc-step2: ok\n";
} finally {
	array_map('unlink', glob("{$tmpDir}/*") ?: []);
	@rmdir($tmpDir);
}
