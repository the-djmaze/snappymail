<?php

namespace SnappyMail\SMime;

use SnappyMail\File\Temporary;

/**
 * PHP 8.3.0 PKCS7_NOOLDMIMETYPE
 */

class OpenSSL
{
	private string $homedir;
	private array $headers = [];
	private int $flags = 0;
	private int $cipher_algo = \OPENSSL_CIPHER_AES_256_CBC;
	private string $micalg = 'sha-256';
	public bool $useCMS = false;

	// Used for sign and decrypt
	private $certificate; // OpenSSLCertificate|array|string
	private $privateKey; // OpenSSLAsymmetricKey|OpenSSLCertificate|array|string
	private ?string $certificatePem = null;
	private ?string $privateKeyPem = null;
	private ?\SnappyMail\SensitiveString $privateKeyPassphrase = null;
	private ?string $certificateChain = null;

	function __construct(string $homedir)
	{
		$this->homedir = $homedir;
	}

	public function getCertificate(string $filename): string|false
	{
		return \file_get_contents("{$this->homedir}/{$filename}");
	}

	public function storeCertificate(string $certificate): bool
	{
		$data = \openssl_x509_parse(\openssl_x509_read($certificate));
		if (!$data) {
			\SnappyMail\Log::error('OpenSSL', "parse: " . \openssl_error_string());
			return false;
		}
		$key = \str_replace(':', '', $data['extensions']['subjectKeyIdentifier'] ?? $data['hash']);
		$filename = "{$this->homedir}/{$key}.crt";
		if (\file_exists($filename)) {
			\SnappyMail\Log::debug('OpenSSL', "certificate {$key} already imported");
		} else {
			\RainLoop\Utils::saveFile("{$this->homedir}/{$key}.crt", $certificate);
//			\unlink("{$this->homedir}/certificates.json");
			$this->certificates(true);
			\SnappyMail\Log::debug('OpenSSL', "certificate {$key} imported");
		}
		return true;
	}

	public function certificates(bool $force = false): array
	{
		$cacheFile = "{$this->homedir}/certificates.json";
		$result = (!$force && \file_exists($cacheFile))
			? \json_decode(\file_get_contents($cacheFile), true)
			: null;
		if (!\is_array($result)) {
			$keys = [];
			foreach (\glob("{$this->homedir}/*.key") as $file) {
				$data = \file_get_contents($file);
				// Can't check ENCRYPTED PRIVATE KEY
				if (\str_contains($data, '-----BEGIN PRIVATE KEY-----')) {
					$keys[] = [\basename($file), $data];
				}
			}
			$result = [];
			foreach (\glob("{$this->homedir}/*.crt") as $file) {
				$filename = \basename($file);
				$certificate = \file_get_contents($file);
				$data = \openssl_x509_parse($certificate);
				if ($data) {
					$key = \str_replace(':', '', $data['extensions']['subjectKeyIdentifier'] ?? $data['hash']);
					if ("{$key}.crt" != $filename && \rename("{$this->homedir}/{$filename}", "{$this->homedir}/{$key}.crt")) {
						$filename = "{$key}.crt";
					}
//					Use $data['extensions']['authorityKeyIdentifier'] to bundle parent certificate
					$short = [
						'file' => $filename,
						'id' => $key,
						'CN' => $data['subject']['CN'],
						'emailAddress' => $data['subject']['emailAddress'],
//						'validTo' => \gmdate('Y-m-d\\TH:i:s\\Z', $data['validTo_time_t']),
						'validTo_time_t' => $data['validTo_time_t'],
						'smimesign' => false,
						'smimeencrypt' => false,
						'privateKey' => null // not found or encrypted
					];
					foreach ($data['purposes'] as $purpose) {
						if ('smimesign' === $purpose[2] || 'smimeencrypt' === $purpose[2]) {
							// [general availability, tested purpose]
							$short[$purpose[2]] = $purpose[0] || $purpose[1];
						}
					}
					foreach ($keys as $key) {
						if (\openssl_x509_check_private_key($certificate, $key[1])) {
							$short['privateKey'] = $key[0];
							break;
						}
					}
					$result[] = $short;
				} else {
					\SnappyMail\Log::error('OpenSSL', "parse({$file}): " . \openssl_error_string());
				}
			}
			\RainLoop\Utils::saveFile($cacheFile, \json_encode($result));
		}

		return $result;
	}

	public function privateKeys(): array
	{
//		\glob("{$this->homedir}/*.key");
	}

	public static function isSupported(): bool
	{
		return \defined('PKCS7_DETACHED');
	}

	public static function supportsCMS(): bool
	{
		return \is_callable('proc_open') && null !== static::findOpenSSLBinary();
	}

	public function getMicAlg(): string
	{
		return $this->micalg;
	}

	protected static function findOpenSSLBinary(): ?string
	{
		static $binary = false;
		if (false !== $binary) {
			return $binary ?: null;
		}
		$found = '';
		if (\is_callable('shell_exec')) {
			$which = (\strtoupper(\substr(\PHP_OS, 0, 3)) === 'WIN') ? 'where.exe ' : 'which ';
			$found = \trim((string) \shell_exec($which . 'openssl'));
		}
		if (!$found || !\is_executable($found)) {
			foreach (['/usr/bin/openssl', '/usr/local/bin/openssl', '/opt/homebrew/bin/openssl', '/bin/openssl'] as $candidate) {
				if (\is_executable($candidate)) {
					$found = $candidate;
					break;
				}
			}
		}
		$binary = ($found && \is_executable($found)) ? $found : '';
		return $binary ?: null;
	}

	protected static function isPqcCertOrKey($resource, ?string $pem = null): bool
	{
		if ($pem && \preg_match('/ML-DSA|SLH-DSA|ML-KEM|MLDSA|SLHDSA|MLKEM/i', $pem)) {
			return true;
		}
		if ($resource instanceof \OpenSSLCertificate) {
			$parsed = \openssl_x509_parse($resource);
			$sigAlg = (string) ($parsed['signatureTypeSN'] ?? $parsed['signatureTypeLN'] ?? '');
			if ($sigAlg && \preg_match('/ML-DSA|SLH-DSA|ML-KEM|MLDSA|SLHDSA|MLKEM/i', $sigAlg)) {
				return true;
			}
			$pub = \openssl_pkey_get_public($resource);
			if ($pub) {
				$details = \openssl_pkey_get_details($pub);
				if (!$details || -1 === ($details['type'] ?? -1)) {
					return true;
				}
			}
		} else if ($resource instanceof \OpenSSLAsymmetricKey) {
			$details = \openssl_pkey_get_details($resource);
			if (!$details || -1 === ($details['type'] ?? -1)) {
				return true;
			}
		}
		return false;
	}

	protected static function runOpenSSL(array $args, ?\SnappyMail\SensitiveString $passphrase = null): array
	{
		$bin = static::findOpenSSLBinary();
		if (!$bin) {
			throw new \RuntimeException('OpenSSL CLI binary not found');
		}
		$cmd = \escapeshellarg($bin) . ' ' . \implode(' ', \array_map(
			fn($a) => \str_starts_with($a, '-') ? $a : \escapeshellarg($a),
			$args
		));
		$env = $_ENV;
		$env['LC_ALL'] = 'C';
		if ($passphrase && $passphrase->length()) {
			$env['SNAPPYMAIL_OPENSSL_PASS'] = $passphrase->getValue();
		}
		$env = \array_filter($env, fn($v) => \is_scalar($v));
		$pipes = [];
		$proc = \proc_open(
			$cmd,
			[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
			null,
			$env
		);
		if (!\is_resource($proc)) {
			throw new \RuntimeException('Unable to start OpenSSL CLI process');
		}
		\fclose($pipes[0]);
		$stdout = \stream_get_contents($pipes[1]);
		$stderr = \stream_get_contents($pipes[2]);
		\fclose($pipes[1]);
		\fclose($pipes[2]);
		$exitCode = \proc_close($proc);
		return ['exitCode' => $exitCode, 'stdout' => (string) $stdout, 'stderr' => (string) $stderr];
	}

	public function setCertificate(\OpenSSLCertificate|string $certificate): void
	{
		$this->certificate = \openssl_x509_read($certificate);
		if (!$this->certificate) {
			throw new \RuntimeException('OpenSSL x509: ' . \openssl_error_string());
		}
		$exported = '';
		$this->certificatePem = \is_string($certificate)
			? $certificate
			: (\openssl_x509_export($this->certificate, $exported) ? $exported : null);
		if ($this->privateKey && !\openssl_x509_check_private_key($this->certificate, $this->privateKey)) {
			throw new \RuntimeException('OpenSSL x509: ' . \openssl_error_string());
		}
	}

	public function setCertificateChain(?string $certificateChain): void
	{
		$this->certificateChain = $certificateChain ?: null;
	}

	public function setPrivateKey(\OpenSSLAsymmetricKey|string $privateKey,
		?\SnappyMail\SensitiveString $passphrase = null
	): void
	{
		$this->privateKeyPassphrase = $passphrase;
		$this->privateKey = \openssl_pkey_get_private($privateKey, $passphrase ? $passphrase->getValue() : '');
		if (!$this->privateKey) {
			throw new \RuntimeException('OpenSSL setPrivateKey: ' . \openssl_error_string());
		}
		$exported = '';
		$this->privateKeyPem = \is_string($privateKey)
			? $privateKey
			: (\openssl_pkey_export($this->privateKey, $exported, $passphrase ? $passphrase->getValue() : null) ? $exported : null);
		if ($this->certificate && !\openssl_x509_check_private_key($this->certificate, $this->privateKey)) {
			throw new \RuntimeException('OpenSSL setPrivateKey: ' . \openssl_error_string());
		}
	}

	public function exportPrivateKey(?\SnappyMail\SensitiveString $passphrase = null): string
	{
		if (!$this->privateKey) {
			throw new \RuntimeException('OpenSSL exportPrivateKey: key not loaded');
		}
		$options = [
			'encrypt_key' => true,
			'encrypt_key_cipher' => \OPENSSL_CIPHER_AES_256_CBC
		];
		$output = '';
		if (!\openssl_pkey_export($this->privateKey, $output, $passphrase->getValue()/*, $options*/)) {
			throw new \RuntimeException('OpenSSL exportPrivateKey: ' . \openssl_error_string());
		}
		return $output;
	}

/*
	public function asn1parse(string|Temporary $input): ?string
	{
		if (\is_string($input)) {
			$tmp = new Temporary('smimein-');
			if (!$tmp->putContents($input)) {
				return null;
			}
			$input = $tmp;
		}
		\shell_exec('openssl asn1parse -in $input->filename()');
	}
*/
	public function decrypt(string|Temporary $input): ?string
	{
		if (\is_string($input)) {
			$tmp = new Temporary('smimein-');
			if (!$tmp->putContents($input)) {
				return null;
			}
			$input = $tmp;
		}
		$output = new Temporary('smimeout-');
		if (!@\openssl_pkcs7_decrypt(
			$input->filename(),
			$output->filename(),
			$this->certificate,
			$this->privateKey
		)) {
			$pkcs7Err = \openssl_error_string();
			if (static::supportsCMS() && $this->certificatePem && $this->privateKeyPem) {
				$certTmp = new Temporary('cmscert-');
				$certTmp->putContents($this->certificatePem);
				$keyTmp = new Temporary('cmskey-');
				@\chmod($keyTmp->filename(), 0600);
				$keyTmp->putContents($this->privateKeyPem);
				$args = ['cms', '-decrypt', '-in', $input->filename(), '-recip', $certTmp->filename(), '-inkey', $keyTmp->filename(), '-out', $output->filename()];
				if ($this->privateKeyPassphrase && $this->privateKeyPassphrase->length()) {
					$args[] = '-passin';
					$args[] = 'env:SNAPPYMAIL_OPENSSL_PASS';
				}
				$res = static::runOpenSSL($args, $this->privateKeyPassphrase);
				if (0 === $res['exitCode']) {
					return $output->getContents();
				}
				throw new \RuntimeException('OpenSSL CMS decrypt: ' . ($res['stderr'] ?: $pkcs7Err));
			}
			throw new \RuntimeException('OpenSSL decrypt: ' . $pkcs7Err);
		}
		return $output->getContents();
	}

	public function encrypt(string|Temporary $input, array $certificates): ?string
	{
		if (\is_string($input)) {
			$tmp = new Temporary('smimein-');
			if (!$tmp->putContents($input)) {
				return null;
			}
			$input = $tmp;
		}
		$output = new Temporary('smimeout-');
		$hasPqc = false;
		foreach ($certificates as $cert) {
			if (static::isPqcCertOrKey($cert instanceof \OpenSSLCertificate ? $cert : \openssl_x509_read($cert), \is_string($cert) ? $cert : null)) {
				$hasPqc = true;
				break;
			}
		}

		$flags = \defined('PKCS7_NOOLDMIMETYPE') ? \PKCS7_NOOLDMIMETYPE : 0;
		$usedPkcs7 = !$this->useCMS && !$hasPqc && @\openssl_pkcs7_encrypt(
			$input->filename(),
			$output->filename(),
			$certificates,
			$this->headers,
			$flags,
			$this->cipher_algo
		);

		if (!$usedPkcs7) {
			$pkcs7Err = \openssl_error_string();
			if (static::supportsCMS()) {
				$cipherFlag = (\OPENSSL_CIPHER_AES_256_CBC === $this->cipher_algo && !$this->useCMS)
					? '-aes256'
					: '-aes-256-gcm';
				$certFiles = [];
				$args = ['cms', '-encrypt', $cipherFlag, '-in', $input->filename(), '-out', $output->filename()];
				foreach ($certificates as $cert) {
					$pem = '';
					if ($cert instanceof \OpenSSLCertificate) {
						\openssl_x509_export($cert, $pem);
					} else {
						$pem = (string) $cert;
					}
					$tmpCert = new Temporary('cmsrecip-');
					$tmpCert->putContents($pem);
					$certFiles[] = $tmpCert;
					$args[] = $tmpCert->filename();
				}
				$res = static::runOpenSSL($args);
				if (0 !== $res['exitCode']) {
					throw new \RuntimeException('OpenSSL CMS encrypt: ' . ($res['stderr'] ?: $pkcs7Err));
				}
			} else {
				throw new \RuntimeException('OpenSSL encrypt: ' . $pkcs7Err);
			}
		}

		return static::fetchBody($output->fopen());
	}

	public function sign(string|Temporary $input, bool $detached = true): ?string
	{
		if (\is_string($input)) {
			$tmp = new Temporary('smimein-');
			if (!$tmp->putContents($input)) {
				return null;
			}
			$input = $tmp;
		}
		$certificateChain = null;
		if (\is_string($this->certificateChain)) {
			$tmp = new Temporary('smimechain-');
			if (!$tmp->putContents($this->certificateChain)) {
				return null;
			}
			$certificateChain = $tmp;
		}
		$output = new Temporary('smimeout-');
		$isPqc = static::isPqcCertOrKey($this->certificate, $this->certificatePem)
			|| static::isPqcCertOrKey($this->privateKey, $this->privateKeyPem);

		$this->micalg = 'sha-256';
		$usedPkcs7 = !$this->useCMS && !$isPqc && @\openssl_pkcs7_sign(
			$input->filename(),
			$output->filename(),
			$this->certificate,
			$this->privateKey,
			$this->headers,
			$detached ? \PKCS7_DETACHED | \PKCS7_BINARY : 0, // | PKCS7_NOCERTS | PKCS7_NOATTR
			$certificateChain ? $certificateChain->filename() : null
		);

		if (!$usedPkcs7) {
			$pkcs7Err = \openssl_error_string();
			if (static::supportsCMS() && $this->certificatePem && $this->privateKeyPem) {
				$certTmp = new Temporary('cmscert-');
				$certTmp->putContents($this->certificatePem);
				$keyTmp = new Temporary('cmskey-');
				@\chmod($keyTmp->filename(), 0600);
				$keyTmp->putContents($this->privateKeyPem);
				$md = $isPqc ? 'sha512' : 'sha256';
				$this->micalg = $isPqc ? 'sha-512' : 'sha-256';
				$args = ['cms', '-sign', '-md', $md, '-in', $input->filename(), '-signer', $certTmp->filename(), '-inkey', $keyTmp->filename(), '-out', $output->filename()];
				if ($detached) {
					$args[] = '-binary';
				} else {
					$args[] = '-nodetach';
				}
				if ($certificateChain) {
					$args[] = '-certfile';
					$args[] = $certificateChain->filename();
				}
				if ($this->privateKeyPassphrase && $this->privateKeyPassphrase->length()) {
					$args[] = '-passin';
					$args[] = 'env:SNAPPYMAIL_OPENSSL_PASS';
				}
				$res = static::runOpenSSL($args, $this->privateKeyPassphrase);
				if (0 !== $res['exitCode']) {
					throw new \RuntimeException('OpenSSL CMS sign: ' . ($res['stderr'] ?: $pkcs7Err));
				}
			} else {
				throw new \RuntimeException('OpenSSL sign: ' . $pkcs7Err);
			}
		}

		$fp = $output->fopen();
		while (!\feof($fp)) {
			$line = \fgets($fp);
			if (false === $line) {
				break;
			}
			if (\preg_match('/^Content-Type:\s*application\/(?:x-)?pkcs7-(signature|mime)/i', $line, $m)) {
				$kind = \strtolower($m[1]);
				if (($detached && 'signature' === $kind) || (!$detached && 'mime' === $kind)) {
					return static::fetchBody($fp);
				}
			}
		}

		throw new \RuntimeException('OpenSSL sign: failed to find p7s');
	}

	/**
	 * $opaque = true, when the message is not detached
	 */
	public function verify(string|Temporary $input, ?string $signers_certificates_filename = null, bool $opaque = false): ?array
	{
		if (\is_string($input)) {
			$tmp = new Temporary('smimein-');
			if (!$tmp->putContents($input)) {
				return null;
			}
			$opaque |= \str_contains($input, 'application/pkcs7-mime') || \str_contains($input, 'application/x-pkcs7-mime');
			$input = $tmp;
		}
		$certificateChain = null;
		if (\is_string($this->certificateChain)) {
			$tmp = new Temporary('smimechain-');
			if (!$tmp->putContents($this->certificateChain)) {
				return null;
			}
			$certificateChain = $tmp;
		}
		$chainPath = $certificateChain ? $certificateChain->filename() : null;
		// First pass extracts the content and nothing else: PKCS7_NOSIGS skips the
		// signature check, so a message with a broken signature can still be read.
		$output = $opaque ? new Temporary('smimeout-') : null;
		$pass1 = @\openssl_pkcs7_verify(
			$input->filename(),
			\PKCS7_NOVERIFY | \PKCS7_NOCHAIN | \PKCS7_NOSIGS,
			$signers_certificates_filename ?: null,
			[],
			$chainPath,
			$output ? $output->filename() : null,
			null
		);
		if (true !== $pass1) {
			$pkcs7Err = \openssl_error_string();
			if (static::supportsCMS()) {
				return $this->verifyCMS($input, $signers_certificates_filename, $chainPath, $opaque, $output);
			}
			throw new \RuntimeException('OpenSSL verify: ' . $pkcs7Err);
		}
		// Second pass is the verdict. It used to be the first pass returning true,
		// which with PKCS7_NOSIGS it does for any well-formed message, so altered
		// or forged content was reported as validly signed. This checks the
		// signature against the signer certificate in the message. PKCS7_NOVERIFY
		// stays: the signer's chain is not checked against any CA, so 'success'
		// means the content is what the certificate holder signed, not that the
		// certificate itself is trusted.
		$verified = @\openssl_pkcs7_verify(
			$input->filename(),
			\PKCS7_NOVERIFY,
			null,
			[],
			$chainPath
		);
		if (true !== $verified && static::supportsCMS()) {
			return $this->verifyCMS($input, $signers_certificates_filename, $chainPath, $opaque, $output);
		}
		return [
			'body' => $output ? $output->getContents() : null,
			'success' => true === $verified
		];
	}

	private function verifyCMS(
		Temporary $input,
		?string $signers_certificates_filename,
		?string $chainPath,
		bool $opaque,
		?Temporary $output
	): array
	{
		if ($opaque && $output) {
			$extractArgs = ['cms', '-verify', '-in', $input->filename(), '-noverify', '-nosigs', '-out', $output->filename()];
			if ($chainPath) {
				$extractArgs[] = '-certfile';
				$extractArgs[] = $chainPath;
			}
			if ($signers_certificates_filename) {
				$extractArgs[] = '-signer';
				$extractArgs[] = $signers_certificates_filename;
			}
			$extractRes = static::runOpenSSL($extractArgs);
			if (0 !== $extractRes['exitCode']) {
				throw new \RuntimeException('OpenSSL CMS verify: ' . $extractRes['stderr']);
			}
		}

		$verifyOut = new Temporary('cmsver-');
		$verifyArgs = ['cms', '-verify', '-in', $input->filename(), '-noverify', '-out', $verifyOut->filename()];
		if ($chainPath) {
			$verifyArgs[] = '-certfile';
			$verifyArgs[] = $chainPath;
		}
		$verifyRes = static::runOpenSSL($verifyArgs);
		return [
			'body' => $output ? $output->getContents() : null,
			'success' => 0 === $verifyRes['exitCode']
		];
	}

	private static function fetchBody($fp): ?string
	{
		// Skip headers
		while (\trim(\fgets($fp)));
		// Fetch the body
		$result = '';
		do {
			$line = \fgets($fp);
//			if (!\trim($line)) {
			if (false === $line) {
				return $result;
			}
			$result .= $line;
//		} while (true);
		} while (!feof($fp));
		return null;
	}
}
