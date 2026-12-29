<?php

namespace SnappyMail\SMime;

class Certificate
{
	public
		$x509 = null,
		$pkey = null,

		$digest = 'sha384',
		$cipher = \OPENSSL_CIPHER_AES_256_CBC,
		$keyBits = 4096,
		$keyType = \OPENSSL_KEYTYPE_RSA,
		$keyAlgorithm = '', // e.g. 'ML-DSA-65', 'ML-DSA-87', 'SLH-DSA-SHA2-128s' for OpenSSL 3.5+
		$days    = 1185, // EV = 1185, DV/OV = 825
		$distinguishedName = array(
			'commonName'   => '', // max 64 bytes
			'emailAddress' => ''  // max 64 bytes
		),
		$challengePassphrase; // min 4, max 20 bytes

	// add_entry_by_NID
	private $NID = [
		13 => 'commonName',
		14 => 'countryName',
		15 => 'localityName',
		16 => 'stateOrProvinceName',
		17 => 'organizationName',
		18 => 'organizationalUnitName',
		48 => 'emailAddress',
	];

	/**
	 * A string having the format file://path/to/cert.pem; the named file must contain a PEM encoded certificate
	 * A string containing the content of a certificate, PEM encoded, may start with -----BEGIN CERTIFICATE-----
	 */
	function __construct(\OpenSSLCertificate|string $x509cert = null,
		#[\SensitiveParameter]
		\OpenSSLAsymmetricKey|\OpenSSLCertificate|array|string $privateKey = null)
	{
		if ($x509cert) {
			$x509cert = \openssl_x509_read($x509cert);
			if (!$x509cert) {
				throw new \RuntimeException('OpenSSL x509: ' . \openssl_error_string());
			}
			$this->x509 = $x509cert;
			if ($privateKey && \openssl_x509_check_private_key($this->x509, $privateKey)) {
				$this->pkey = $privateKey;
			}
		}
	}

	function __destruct()
	{
	}

	/**
	 * Verifies if a certificate can be used for a particular purpose
	 */
	public function checkPurpose(int $purpose, array $cainfo = array(), ?string $untrustedfile = null): bool|int
	{
		if ($this->x509) {
			return \openssl_x509_checkpurpose($this->x509, $purpose, $cainfo, $untrustedfile);
		}
		return false;
	}

	public function canSign(): bool
	{
		return $this->x509
			? true === \openssl_x509_checkpurpose($this->x509, \X509_PURPOSE_SMIME_SIGN)
			: false;
	}

	public function canEncrypt(): bool
	{
		return $this->x509
			? true === \openssl_x509_checkpurpose($this->x509, \X509_PURPOSE_SMIME_ENCRYPT)
			: false;
	}

	/**
	 * Returns the certificate in a PEM encoded format string
	 */
	public function export(bool $notext = true): ?string
	{
		if ($this->x509) {
			$output = '';
			if (\openssl_x509_export($this->x509, $output, $notext)) {
				return $output;
			}
		}
		return null;
	}

	/**
	 * Returns the fingerprint or digest of the certificate
	 */
	public function fingerprint(string $hash_algorithm = 'sha256', bool $raw_output = false): string|bool
	{
		return $this->x509 ? \openssl_x509_fingerprint($this->x509, $hash_algorithm, $raw_output) : false;
	}

	/**
	 * Returns the certificate information as an array
	 */
	public function info(bool $shortnames = true): array|bool
	{
		return $this->x509 ? \openssl_x509_parse($this->x509, $shortnames) : false;
	}

	public static function getCipherMethods(bool $aliases = false): array
	{
		return \openssl_get_cipher_methods($aliases);
	}

	public function createSelfSigned(\SnappyMail\SensitiveString $passphrase, ?string $privateKey = null): array
	{
		if ($this->keyAlgorithm) {
			return $this->createSelfSignedWithAlgorithm($passphrase, $privateKey);
		}
		$options = array(
			'config'             => __DIR__ . '/openssl.cnf',
			'digest_alg'         => $this->digest,
			'private_key_bits'   => $this->keyBits,
			'private_key_type'   => $this->keyType,
			'encrypt_key'        => true,
			'encrypt_key_cipher' => $this->cipher,
			// v3_ca    = Extensions to use when signing a CA
			// usr_cert = Extensions for when we sign normal certs (specified as default)
			'x509_extensions'    => 'snappymail_ca', // v3_ca | usr_cert
			// Extensions to add to a certificate request
			'req_extensions'     => 'snappymail_req', // v3_req
		);

		$dn = $this->distinguishedName;
		if (empty($dn['organizationalUnitName'])) {
			unset($dn['organizationalUnitName']);
		}

		$pkey = null; // openssl_pkey_new($options);
		if ($privateKey) {
			$pkey = \openssl_pkey_get_private($privateKey, $passphrase->getValue());
			if (!$pkey) {
				throw new \RuntimeException('OpenSSL pkey: ' . \openssl_error_string());
			}
		}
		$csr = \openssl_csr_new($dn, $pkey, $options);
		if ($csr) {
			$this->x509 = \openssl_csr_sign(
				$csr,
				\file_get_contents(__DIR__ . '/snappymail.crt'),
				\file_get_contents(__DIR__ . '/snappymail.key'),
				$this->days,
				$options
			);
			if ($this->x509/* && $this->canSign() && $this->canEncrypt()*/) {
				$this->pkey = $pkey;
				$privateKey || \openssl_pkey_export($pkey, $privateKey, $passphrase->getValue());
				$certificate = '';
				\openssl_x509_export($this->x509, $certificate);
				return array(
					'pkey' => $privateKey,
					'x509' => $certificate,
//					'pkcs12' => $this->asPKCS12($pkey, $passphrase->getValue()/*, array $args = array()*/)
//					'canSign' => $this->canSign(),
//					'canEncrypt' => $this->canEncrypt()
				);
			} else {
				throw new \RuntimeException('OpenSSL sign: ' . \openssl_error_string());
			}
		} else {
			throw new \RuntimeException('OpenSSL csr: ' . \openssl_error_string());
		}
		return [];
	}

	private function createSelfSignedWithAlgorithm(\SnappyMail\SensitiveString $passphrase, ?string $privateKey = null): array
	{
		$bin = null;
		foreach (['/usr/bin/openssl', '/usr/local/bin/openssl', '/opt/homebrew/bin/openssl', '/bin/openssl'] as $candidate) {
			if (\is_executable($candidate)) {
				$bin = $candidate;
				break;
			}
		}
		if (!$bin && \is_callable('shell_exec')) {
			$found = \trim((string) \shell_exec('which openssl'));
			if ($found && \is_executable($found)) {
				$bin = $found;
			}
		}
		if (!$bin) {
			throw new \RuntimeException('OpenSSL CLI binary not found for algorithm ' . $this->keyAlgorithm);
		}

		$keyTmp = new \SnappyMail\File\Temporary('smimekey-');
		@\chmod($keyTmp->filename(), 0600);
		$certTmp = new \SnappyMail\File\Temporary('smimecert-');

		$env = $_ENV;
		$env['LC_ALL'] = 'C';
		$hasPass = $passphrase->length() > 0;
		if ($hasPass) {
			$env['SNAPPYMAIL_OPENSSL_PASS'] = $passphrase->getValue();
		}
		$env = \array_filter($env, fn($v) => \is_scalar($v));

		$run = static function (array $args) use ($bin, $env): void {
			$cmd = \escapeshellarg($bin) . ' ' . \implode(' ', \array_map(
				fn($a) => \str_starts_with($a, '-') ? $a : \escapeshellarg($a),
				$args
			));
			$pipes = [];
			$proc = \proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
			if (!\is_resource($proc)) {
				throw new \RuntimeException('Unable to execute OpenSSL CLI');
			}
			\fclose($pipes[0]);
			\stream_get_contents($pipes[1]);
			$err = (string) \stream_get_contents($pipes[2]);
			\fclose($pipes[1]);
			\fclose($pipes[2]);
			if (0 !== \proc_close($proc)) {
				throw new \RuntimeException('OpenSSL CLI failed: ' . $err);
			}
		};

		if ($privateKey) {
			$keyTmp->putContents($privateKey);
		} else {
			$genArgs = ['genpkey', '-algorithm', $this->keyAlgorithm, '-out', $keyTmp->filename()];
			if ($hasPass) {
				$genArgs[] = '-aes256';
				$genArgs[] = '-pass';
				$genArgs[] = 'env:SNAPPYMAIL_OPENSSL_PASS';
			}
			$run($genArgs);
		}

		$dnParts = [];
		foreach ($this->distinguishedName as $k => $v) {
			if ('' !== (string) $v) {
				$dnParts[] = $k . '=' . \str_replace(['/', ','], ['\/', '\,'], (string) $v);
			}
		}
		$subj = '/' . \implode('/', $dnParts);

		$reqArgs = [
			'req', '-x509', '-new',
			'-key', $keyTmp->filename(),
			'-subj', $subj,
			'-days', (string) $this->days,
			'-addext', 'keyUsage=nonRepudiation,digitalSignature',
			'-addext', 'extendedKeyUsage=clientAuth,emailProtection',
			'-out', $certTmp->filename(),
		];
		if ($hasPass) {
			$reqArgs[] = '-passin';
			$reqArgs[] = 'env:SNAPPYMAIL_OPENSSL_PASS';
		}
		$run($reqArgs);

		$certPem = (string) $certTmp->getContents();
		$keyPem = (string) $keyTmp->getContents();
		$this->x509 = \openssl_x509_read($certPem) ?: null;
		$this->pkey = \openssl_pkey_get_private($keyPem, $hasPass ? $passphrase->getValue() : '') ?: null;
		return [
			'pkey' => $keyPem,
			'x509' => $certPem,
		];
	}

	// returns binary data
	public function asPKCS12(
		#[\SensitiveParameter]
		string $pass = '',
		array $args = array()
	): string
	{
		$out = '';
    	\openssl_pkcs12_export($this->x509, $out, $this->pkey, $pass, $args);
    	return $out;
	}
}
