<?php
/* RFC 9580 / PQC OpenPGP support via Sequoia PGP (`sq`)
 * https://sequoia-pgp.org/
 */

namespace SnappyMail\PGP;

use SnappyMail\File\Temporary;
use SnappyMail\GPG\ProcPipes;
use SnappyMail\SensitiveString;

class Sequoia implements \SnappyMail\PGP\PGPInterface
{
	const
		CHUNK_SIZE = 65536,
		FD_INPUT = 0,
		FD_OUTPUT = 1,
		FD_ERROR = 2;

	public bool $v6 = true; // RFC 9580 when supported by installed `sq`

	protected ?string $binary;
	protected string $version = '';
	protected bool $armor = true;
	protected int $signmode = 2; // 0 = normal, 1 = detach, 2 = clear
	protected string $lastError = '';
	protected array $lastErrorInfo = [];

	protected array $decryptKeys = [];
	protected array $encryptKeys = [];
	protected array $signKeys = [];

	protected array $options = [
		'home' => '',
		'batch' => true,
	];

	protected
		$_input,
		$_output,
		$proc_resource;
	protected ?ProcPipes $_openPipes = null;

	private ?bool $supportsRfc9580 = null;
	private ?string $supportedPqcSuite = null;

	function __construct(string $homedir)
	{
		$this->binary = static::findBinary('sq');
		$homedir = \rtrim($homedir, '/\\');
		$this->options['home'] = $homedir;
		if ($this->binary && \is_callable('shell_exec')) {
			$out = (string) \shell_exec(\escapeshellarg($this->binary) . ' --version 2>&1');
			if (\preg_match('/([0-9]+\.[0-9]+\.[0-9]+)/', $out, $m)) {
				$this->version = $m[1];
			}
		}
	}

	public static function isSupported(): bool
	{
		return \is_callable('shell_exec') && \is_callable('proc_open') && static::findBinary('sq');
	}

	private function hasRfc9580(): bool
	{
		if (null === $this->supportsRfc9580) {
			$this->supportsRfc9580 = false;
			if ($this->binary && \is_callable('shell_exec')) {
				$help = (string) \shell_exec(\escapeshellarg($this->binary) . ' key generate --help 2>&1');
				$this->supportsRfc9580 = \str_contains($help, 'rfc9580');
				if (\preg_match('/\b(mldsa87-ed448|mldsa65-ed25519|mlkem1024-x448|mlkem768-x25519)\b/i', $help, $m)) {
					$this->supportedPqcSuite = \strtolower($m[1]);
				}
			}
		}
		return $this->v6 && $this->supportsRfc9580;
	}

	public function addDecryptKey(string $fingerprint, SensitiveString $passphrase): bool
	{
		$this->decryptKeys[$fingerprint] = $passphrase;
		return true;
	}

	public function addEncryptKey(string $fingerprint): bool
	{
		$this->encryptKeys[$fingerprint] = 1;
		return true;
	}

	public function addSignKey(string $fingerprint, SensitiveString $passphrase): bool
	{
		$this->signKeys[$fingerprint] = $passphrase;
		return true;
	}

	public function clearDecryptKeys(): bool
	{
		$this->decryptKeys = [];
		return true;
	}

	public function clearEncryptKeys(): bool
	{
		$this->encryptKeys = [];
		return true;
	}

	public function clearSignKeys(): bool
	{
		$this->signKeys = [];
		return true;
	}

	protected function createPasswordFile(array $keys): ?Temporary
	{
		$passwords = [];
		foreach ($keys as $pass) {
			if ($pass instanceof SensitiveString && $pass->length()) {
				$passwords[] = $pass->getValue();
			}
		}
		if (!$passwords) {
			return null;
		}
		$tmp = new Temporary('sq-pw-');
		@\chmod($tmp->filename(), 0600);
		$tmp->putContents(\implode("\n", \array_unique($passwords)) . "\n");
		return $tmp;
	}

	protected function setInput(&$input): void
	{
		if (\is_resource($input)) {
			$meta = \stream_get_meta_data($input);
			if (!\in_array($meta['stream_type'], ['STDIO', 'TEMP'], true)) {
				$input = \stream_get_contents($input);
			}
		}
		$this->_input =& $input;
	}

	protected function setOutput($output)
	{
		$fclose = false;
		if ($output && !\is_resource($output)) {
			$output = \fopen($output, 'wb');
			if (!$output) {
				throw new \Exception('Could not open output file');
			}
			$fclose = $output;
		}
		$this->_output = $output;
		return $fclose;
	}

	protected function _decrypt($input, $output = null, int $signatures = 0): string|false
	{
		$this->setInput($input);
		$fclose = $this->setOutput($output);

		$pwFile = $this->createPasswordFile($this->decryptKeys);
		$arguments = ['--signatures', (string) $signatures];
		if ($pwFile) {
			$arguments[] = '--password-file';
			$arguments[] = \escapeshellarg($pwFile->filename());
		}
		$arguments[] = '-';

		try {
			$result = $this->exec('decrypt', $arguments);
		} finally {
			$fclose && \fclose($fclose);
		}

		return $output ? (false !== $result) : ($result ? $result['data'] : false);
	}

	public function decrypt(string $text): string|false
	{
		return $this->_decrypt($text);
	}

	public function decryptFile(string $filename): string|false
	{
		$fp = \fopen($filename, 'rb');
		try {
			if (!$fp) {
				throw new \Exception("Could not open file '{$filename}'");
			}
			return $this->_decrypt($fp);
		} finally {
			$fp && \fclose($fp);
		}
	}

	public function decryptStream(/*resource*/ $fp, /*string|resource*/ $output = null): string|false
	{
		if (!$fp || !\is_resource($fp)) {
			throw new \Exception('Invalid stream resource');
		}
		return $this->_decrypt($fp, $output);
	}

	public function decryptVerify(string $text, string &$plaintext): array|false
	{
		$out = $this->_decrypt($text, null, 1);
		if (false === $out) {
			return false;
		}
		$plaintext = $out;
		return [
			[
				'fingerprint' => '',
				'validity' => 1,
				'status' => 0,
				'summary' => 0,
				'valid' => true,
			]
		];
	}

	public function decryptVerifyFile(string $filename, string &$plaintext): array|false
	{
		$data = \file_get_contents($filename);
		if (false === $data) {
			throw new \Exception("Could not open file '{$filename}'");
		}
		return $this->decryptVerify($data, $plaintext);
	}

	public function deleteKey(string $keyId, bool $private): bool
	{
		if (!\preg_match('/^[0-9A-Fa-f]+$/D', $keyId)) {
			throw new \ValueError("Invalid key identifier: {$keyId}");
		}
		$cmd = $private ? 'key delete' : 'cert delete';
		$result = $this->exec($cmd, ['--cert', \escapeshellarg($keyId)], false);
		return false !== $result && empty($result['exitCode']);
	}

	protected function _encrypt($input, $output = null): string|false
	{
		if (!$this->encryptKeys) {
			throw new \Exception('No encryption keys specified.');
		}

		$this->setInput($input);
		$fclose = $this->setOutput($output);

		$arguments = [];
		if ($this->hasRfc9580()) {
			$arguments[] = '--profile';
			$arguments[] = 'rfc9580';
		}
		if (!$this->armor) {
			$arguments[] = '--binary';
		}
		foreach ($this->encryptKeys as $fingerprint => $dummy) {
			$arguments[] = '--for';
			$arguments[] = \escapeshellarg($fingerprint);
		}
		$arguments[] = '-';

		try {
			$result = $this->exec('encrypt', $arguments);
		} finally {
			$fclose && \fclose($fclose);
		}

		return $output ? (false !== $result) : ($result ? $result['data'] : false);
	}

	public function encrypt(string $plaintext): string|false
	{
		return $this->_encrypt($plaintext);
	}

	public function encryptFile(string $filename): string|false
	{
		$fp = \fopen($filename, 'rb');
		try {
			if (!$fp) {
				throw new \Exception("Could not open file '{$filename}'");
			}
			return $this->_encrypt($fp);
		} finally {
			$fp && \fclose($fp);
		}
	}

	public function encryptStream(/*resource*/ $fp, /*string|resource*/ $output = null): string|false
	{
		if (!$fp || !\is_resource($fp)) {
			throw new \Exception('Invalid stream resource');
		}
		\rewind($fp);
		return $this->_encrypt($fp, $output);
	}

	public function export(string $fingerprint, ?SensitiveString $passphrase = null): string|false
	{
		if (!\preg_match('/^[0-9A-Fa-f]+$/D', $fingerprint)) {
			throw new \ValueError("Invalid fingerprint: {$fingerprint}");
		}
		if (null !== $passphrase) {
			$pwFile = $this->createPasswordFile([$passphrase]);
			$args = ['--cert', \escapeshellarg($fingerprint)];
			if ($pwFile) {
				$args[] = '--password-file';
				$args[] = \escapeshellarg($pwFile->filename());
			}
			$result = $this->exec('key export', $args, false);
		} else {
			$result = $this->exec('cert export', ['--cert', \escapeshellarg($fingerprint)], false);
		}
		return ($result && empty($result['exitCode'])) ? $result['data'] : false;
	}

	public function getEngineInfo(): array
	{
		return [
			'protocol' => $this->getProtocol(),
			'file_name' => $this->binary,
			'home_dir' => $this->options['home'],
			'version' => $this->version ?: \trim((string) ($this->exec('version', [], false)['data'] ?? '')),
		];
	}

	public function getError(): string|false
	{
		return $this->lastError ?: false;
	}

	public function getErrorInfo(): array
	{
		return $this->lastErrorInfo;
	}

	public function getProtocol(): int
	{
		return 0;
	}

	public function generateKey(string $uid, SensitiveString $passphrase, string $cipherSuite = ''): string|false
	{
		$name = '';
		$email = \trim($uid);
		if (\preg_match('/^(.*?)<([^>]+)>$/', $email, $m)) {
			$name = \trim($m[1]);
			$email = \trim($m[2]);
		}

		$arguments = ['--own-key'];
		if ($name) {
			$arguments[] = '--name';
			$arguments[] = \escapeshellarg($name);
		}
		if ($email) {
			$arguments[] = '--email';
			$arguments[] = \escapeshellarg($email);
		}
		$pwFile = $this->createPasswordFile([$passphrase]);
		if ($pwFile) {
			$arguments[] = '--new-password-file';
			$arguments[] = \escapeshellarg($pwFile->filename());
		} else {
			$arguments[] = '--without-password';
		}

		if ($this->hasRfc9580()) {
			$arguments[] = '--profile';
			$arguments[] = 'rfc9580';
		}
		if ($cipherSuite) {
			$arguments[] = '--cipher-suite';
			$arguments[] = \escapeshellarg($cipherSuite);
		} else if ($this->supportedPqcSuite) {
			$arguments[] = '--cipher-suite';
			$arguments[] = \escapeshellarg($this->supportedPqcSuite);
		}

		$result = $this->exec('key generate', $arguments);
		$text = ($result['data'] ?? '') . "\n" . \implode("\n", $result['info'] ?? []);
		if (\preg_match('/([0-9A-F]{40,64})/i', $text, $m)) {
			return \strtoupper($m[1]);
		}
		return false;
	}

	protected function _importKey(string $keydata): array|false
	{
		$tmp = new Temporary('sq-imp-');
		$tmp->putContents($keydata);
		$isSecret = \str_contains($keydata, 'PGP PRIVATE KEY');
		$cmd = $isSecret ? 'key import' : 'cert import';
		$result = $this->exec($cmd, [\escapeshellarg($tmp->filename())], false);
		if (!$result || !empty($result['exitCode'])) {
			if ($isSecret) {
				return false;
			}
			$result = $this->exec('key import', [\escapeshellarg($tmp->filename())], false);
			if (!$result || !empty($result['exitCode'])) {
				return false;
			}
		}

		$infoText = ($result['data'] ?? '') . "\n" . \implode("\n", $result['info'] ?? []);
		$imported = 0;
		$unchanged = 0;
		if (\preg_match('/(\d+)\s+imported/i', $infoText, $m)) {
			$imported = (int) $m[1];
		}
		if (\preg_match('/(\d+)\s+unchanged/i', $infoText, $m)) {
			$unchanged = (int) $m[1];
		}
		$fingerprint = '';
		if (\preg_match('/([0-9A-F]{40,64})/i', $infoText, $m)) {
			$fingerprint = \strtoupper($m[1]);
		}

		return [
			'imported' => $imported ?: ($unchanged ? 0 : 1),
			'unchanged' => $unchanged,
			'secretimported' => $isSecret ? ($imported ?: 1) : 0,
			'fingerprint' => $fingerprint,
		];
	}

	public function import(string $keydata): array|false
	{
		if (!$keydata) {
			throw new \Exception('No valid input data found.');
		}
		return $this->_importKey($keydata);
	}

	public function importFile(string $filename): array|false
	{
		$data = \file_get_contents($filename);
		if (false === $data) {
			throw new \Exception("Could not open file '{$filename}'");
		}
		return $this->import($data);
	}

	private static function parseUid(string $uidStr): array
	{
		$string = \trim($uidStr);
		$name = '';
		$email = '';
		$comment = '';
		if (\preg_match('/^(.*?)<([^>]+)>$/', $string, $m)) {
			$string = \trim($m[1]);
			$email = \trim($m[2]);
		}
		if (\preg_match('/^(.+?)\s*\(([^\)]+)\)$/', $string, $m)) {
			$string = \trim($m[1]);
			$comment = \trim($m[2]);
		}
		if (!$email && \preg_match('/^\S+@\S+$/', $string)) {
			$email = $string;
		} else {
			$name = $string;
		}
		return [
			'name' => $name,
			'comment' => $comment,
			'email' => $email,
			'uid' => $uidStr,
			'revoked' => false,
			'invalid' => false,
		];
	}

	private static function parseKeysInfo(string $data, bool $isSecret = false): array
	{
		$keys = [];
		foreach (\explode("\n -", "\n" . \ltrim($data)) as $entry) {
			$entry = \trim($entry);
			if (!$entry) {
				continue;
			}
			$lines = \explode("\n", $entry);
			$fingerprint = \trim(\ltrim($lines[0], "- \t"));
			if (!\preg_match('/^[0-9A-Fa-f]{16,64}$/', $fingerprint)) {
				continue;
			}
			$fingerprint = \strtoupper($fingerprint);
			$uids = [];
			$canSign = false;
			$canEncrypt = false;
			$subkeys = [
				[
					'fingerprint' => $fingerprint,
					'keyid' => \substr($fingerprint, -16),
					'timestamp' => 0,
					'expires' => 0,
					'is_secret' => $isSecret,
					'invalid' => false,
					'can_encrypt' => false,
					'can_sign' => false,
					'can_certify' => true,
					'can_authenticate' => false,
					'disabled' => false,
					'expired' => false,
					'revoked' => false,
					'length' => '',
					'algorithm' => '',
				]
			];

			foreach ($lines as $line) {
				if (\preg_match('/user ID:\s*(.+)$/i', $line, $m)) {
					$uids[] = static::parseUid($m[1]);
				} else if (\preg_match('/usable for:\s*(.+)$/i', $line, $m)) {
					$usage = \strtolower($m[1]);
					if (\str_contains($usage, 'signing')) {
						$canSign = true;
						$subkeys[0]['can_sign'] = true;
					}
					if (\str_contains($usage, 'encryption')) {
						$canEncrypt = true;
						$subkeys[0]['can_encrypt'] = true;
					}
				}
			}

			$key = [
				'disabled' => false,
				'expired' => false,
				'revoked' => false,
				'is_secret' => $isSecret,
				'uids' => $uids,
				'subkeys' => $subkeys,
			];
			if ($isSecret) {
				$key['can_sign'] = $canSign;
				$key['can_decrypt'] = $canEncrypt;
			} else {
				$key['can_verify'] = $canSign;
				$key['can_encrypt'] = $canEncrypt;
			}
			$keys[] = $key;
		}
		return $keys;
	}

	public function allKeysInfo(string $pattern): array
	{
		$args = $pattern ? [\escapeshellarg($pattern)] : [];
		$pubRes = $this->exec('cert list', $args, false);
		$secRes = $this->exec('key list', $args, false);
		return [
			'public' => static::parseKeysInfo($pubRes['data'] ?? '', false),
			'private' => static::parseKeysInfo($secRes['data'] ?? '', true),
		];
	}

	public function setArmor(bool $armor = true): bool
	{
		$this->armor = $armor;
		return true;
	}

	public function setErrorMode(int $errormode): void
	{
	}

	public function setSignMode(int $signmode): bool
	{
		$this->signmode = $signmode;
		return true;
	}

	protected function _sign($input, $output = null): string|false
	{
		if (empty($this->signKeys)) {
			throw new \Exception('No signing keys specified.');
		}

		$this->setInput($input);
		$fclose = $this->setOutput($output);

		$pwFile = $this->createPasswordFile($this->signKeys);
		$arguments = [];
		foreach ($this->signKeys as $fingerprint => $dummy) {
			$arguments[] = '--signer';
			$arguments[] = \escapeshellarg($fingerprint);
		}
		if ($pwFile) {
			$arguments[] = '--password-file';
			$arguments[] = \escapeshellarg($pwFile->filename());
		}

		switch ($this->signmode) {
			case 0: // GNUPG_SIG_MODE_NORMAL
				if (!$this->armor) {
					$arguments[] = '--binary';
				}
				break;
			case 1: // GNUPG_SIG_MODE_DETACH
				$arguments[] = '--signature-file';
				$arguments[] = '-';
				if (!$this->armor) {
					$arguments[] = '--binary';
				}
				break;
			case 2: // GNUPG_SIG_MODE_CLEAR
			default:
				$arguments[] = '--cleartext';
				break;
		}
		$arguments[] = '-';

		try {
			$result = $this->exec('sign', $arguments);
		} finally {
			$fclose && \fclose($fclose);
		}

		return $output ? (false !== $result) : ($result ? $result['data'] : false);
	}

	public function sign(string $plaintext): string|false
	{
		return $this->_sign($plaintext);
	}

	public function signFile(string $filename): string|false
	{
		$fp = \fopen($filename, 'rb');
		try {
			if (!$fp) {
				throw new \Exception("Could not open file '{$filename}'");
			}
			return $this->_sign($fp);
		} finally {
			$fp && \fclose($fp);
		}
	}

	public function signStream($fp, /*string|resource*/ $output = null): string|false
	{
		if (!$fp || !\is_resource($fp)) {
			throw new \Exception('Invalid stream resource');
		}
		\rewind($fp);
		return $this->_sign($fp, $output);
	}

	protected function _verify($input, string $signature, ?string &$plaintext = null): array|false
	{
		$this->setInput($input);
		$arguments = [];
		$sigFile = null;
		if ($signature) {
			$sigFile = new Temporary('sq-sig-');
			$sigFile->putContents($signature);
			$arguments[] = '--signature-file';
			$arguments[] = \escapeshellarg($sigFile->filename());
		}
		$arguments[] = '-';

		$result = $this->exec('verify', $arguments, false);
		if (!$result) {
			return false;
		}

		if (null !== $plaintext && !$signature) {
			$plaintext = $result['data'];
		}

		$ok = empty($result['exitCode']);
		$infoText = \implode("\n", $result['info'] ?? []);
		$fingerprint = '';
		if (\preg_match('/([0-9A-F]{40,64})/i', $infoText, $m)) {
			$fingerprint = \strtoupper($m[1]);
		}

		return [
			[
				'fingerprint' => $fingerprint,
				'keyid' => $fingerprint ? \substr($fingerprint, -16) : '',
				'validity' => $ok ? 1 : 0,
				'timestamp' => 0,
				'status' => $ok ? 0 : 1,
				'summary' => $ok ? 0 : 4,
				'uid' => '',
				'valid' => $ok ? 0 : false,
			]
		];
	}

	public function verify(string $signed_text, string $signature, ?string &$plaintext = null): array|false
	{
		return $this->_verify($signed_text, $signature, $plaintext);
	}

	public function verifyFile(string $filename, string $signature, ?string &$plaintext = null): array|false
	{
		$fp = \fopen($filename, 'rb');
		try {
			if (!$fp) {
				throw new \Exception("Could not open file '{$filename}'");
			}
			return $this->_verify($fp, $signature, $plaintext);
		} finally {
			$fp && \fclose($fp);
		}
	}

	public function verifyStream(/*resource*/ $fp, string $signature, ?string &$plaintext = null): array|false
	{
		if (!$fp || !\is_resource($fp)) {
			throw new \Exception('Invalid stream resource');
		}
		return $this->_verify($fp, $signature, $plaintext);
	}

	public function getEncryptedMessageKeys(/*string|resource*/ $data): array
	{
		$this->setInput($data);
		$result = $this->exec('inspect', ['-'], false);
		$keys = [];
		if ($result) {
			$text = ($result['data'] ?? '') . "\n" . \implode("\n", $result['info'] ?? []);
			if (\preg_match_all('/Recipient:\s*([0-9A-F]{16,64})/i', $text, $m)) {
				foreach ($m[1] as $id) {
					$keys[] = \strtoupper($id);
				}
			}
		}
		return \array_values(\array_unique($keys));
	}

	protected function _debug(string $msg): void
	{
		\SnappyMail\Log::debug('Sequoia', $msg);
	}

	protected static function findBinary($name): ?string
	{
		$which = (\strtoupper(\substr(\PHP_OS, 0, 3)) === 'WIN') ? 'where.exe ' : 'which ';
		$binary = \function_exists('shell_exec') ? \trim((string) \shell_exec($which . \escapeshellarg($name))) : '';
		if ($binary && \RainLoop\Utils::inOpenBasedir($binary) && \is_executable($binary)) {
			return $binary;
		}
		$locations = \array_filter([
			'/bin/',
			'/sw/bin/',
			'/usr/bin/',
			'/usr/local/bin/',
			'/opt/local/bin/',
			'/run/current-system/sw/bin/',
		], '\RainLoop\Utils::inOpenBasedir');
		foreach ($locations as $location) {
			if (\is_executable($location . $name)) {
				return $location . $name;
			}
		}
		return null;
	}

	protected function exec(string $command, array $arguments = [], bool $throw = true): array|false
	{
		$defaultArguments = [];
		foreach ($this->options as $option => $value) {
			if (\is_string($value)) {
				if (\strlen($value)) {
					$defaultArguments[] = "--{$option} " . \escapeshellarg($value);
				}
			} else if (true === $value) {
				$defaultArguments[] = "--{$option}";
			}
		}

		$commandLine = "{$this->binary} {$command} " . \implode(' ', \array_merge($defaultArguments, $arguments));

		$descriptorSpec = [
			self::FD_INPUT => ['pipe', 'rb'],
			self::FD_OUTPUT => ['pipe', 'wb'],
			self::FD_ERROR => ['pipe', 'wb'],
		];

		$this->_debug('OPENING SUBPROCESS: ' . $commandLine);

		$env = $_ENV;
		$env['LC_ALL'] = 'C';
		$env['SEQUOIA_HOME'] = $this->options['home'];
		$env = \array_filter($env, fn($var) => \is_scalar($var));

		$proc_pipes = [];
		$this->proc_resource = \proc_open(
			$commandLine,
			$descriptorSpec,
			$proc_pipes,
			null,
			$env,
			['binary_pipes' => true]
		);

		if (!\is_resource($this->proc_resource)) {
			throw new \Exception('Unable to open Sequoia process.');
		}

		$this->_openPipes = new ProcPipes($proc_pipes);

		$inputBuffer = '';
		$outputBuffer = '';
		$inputComplete = false;

		if (\is_string($this->_input)) {
			$inputBuffer = $this->_input;
			$inputComplete = true;
		} else if (null === $this->_input) {
			$inputComplete = true;
		}

		$errors = [];
		$fdInput = $proc_pipes[self::FD_INPUT];
		$fdOutput = $proc_pipes[self::FD_OUTPUT];
		$fdError = $proc_pipes[self::FD_ERROR];
		$inputPosition = 0;
		$start = \microtime(true);

		while (true) {
			if (10 < \microtime(true) - $start) {
				$this->proc_close();
				throw new \RuntimeException('Sequoia subprocess timed out');
			}

			$inputStreams = [];
			$outputStreams = [];
			$exceptionStreams = [];

			if (!$inputComplete && \is_resource($this->_input)) {
				if (\feof($this->_input)) {
					$inputComplete = true;
				} else {
					$inputStreams[] = $this->_input;
				}
			}

			$hasPendingInput = \is_string($this->_input)
				? ($inputPosition < \strlen($inputBuffer))
				: ('' !== $inputBuffer);

			if (!$hasPendingInput && $inputComplete) {
				$this->_openPipes->close(self::FD_INPUT);
			}

			if (!\feof($fdOutput)) {
				$inputStreams[] = $fdOutput;
			}
			if (!\feof($fdError)) {
				$inputStreams[] = $fdError;
			}
			if ('' !== $outputBuffer && $this->_output) {
				$outputStreams[] = $this->_output;
			}
			if ($hasPendingInput && \is_resource($fdInput)) {
				$outputStreams[] = $fdInput;
			}

			if (!\count($inputStreams) && !\count($outputStreams)) {
				break;
			}

			$ready = \stream_select($inputStreams, $outputStreams, $exceptionStreams, 5);
			if (false === $ready) {
				throw new \Exception('Error selecting stream for communication with Sequoia subprocess');
			}

			if (\in_array($fdInput, $outputStreams, true)) {
				$chunk = \is_string($this->_input)
					? \substr($inputBuffer, $inputPosition, self::CHUNK_SIZE)
					: \substr($inputBuffer, 0, self::CHUNK_SIZE);
				$length = \strlen($chunk);
				$written = $this->_openPipes->writePipe(self::FD_INPUT, $chunk, $length);
				if ($written) {
					if (\is_string($this->_input)) {
						$inputPosition += $written;
					} else {
						$inputBuffer = \substr($inputBuffer, $written);
					}
				} else {
					$inputPosition = \strlen($inputBuffer);
					$inputBuffer = '';
					$inputComplete = true;
				}
			}

			if (\is_resource($this->_input) && \in_array($this->_input, $inputStreams, true) && \strlen($inputBuffer) < self::CHUNK_SIZE) {
				$chunk = \fread($this->_input, self::CHUNK_SIZE);
				if (false !== $chunk) {
					$inputBuffer .= $chunk;
				}
			}

			if (\in_array($fdOutput, $inputStreams, true)) {
				$chunk = \fread($fdOutput, self::CHUNK_SIZE);
				if (false !== $chunk) {
					$outputBuffer .= $chunk;
				}
			}

			if (\in_array($this->_output, $outputStreams, true)) {
				$chunk = \substr($outputBuffer, 0, self::CHUNK_SIZE);
				$written = \fwrite($this->_output, $chunk, \strlen($chunk));
				if (!$written) {
					$this->_openPipes->close(self::FD_OUTPUT);
				} else {
					$outputBuffer = \substr($outputBuffer, $written);
				}
			}

			if (\in_array($fdError, $inputStreams, true)) {
				foreach ($this->_openPipes->readPipeLines(self::FD_ERROR) as $line) {
					$this->_debug("\t{$line}");
					$errors[] = $line;
				}
			}
		}

		$exitCode = $this->proc_close();
		$this->_input = null;
		$this->_output = null;

		if ($exitCode) {
			$this->lastError = \implode("\n", $errors);
			$this->lastErrorInfo = ['code' => $exitCode, 'errors' => $errors];
			if ($throw) {
				throw new \RuntimeException($this->lastError ?: "Sequoia exited with code {$exitCode}", $exitCode);
			}
		} else {
			$this->lastError = '';
			$this->lastErrorInfo = [];
		}

		return [
			'data' => $outputBuffer,
			'info' => $errors,
			'exitCode' => $exitCode,
		];
	}

	protected function proc_close(): int
	{
		$exitCode = 0;
		if (\is_resource($this->proc_resource)) {
			$this->_openPipes?->closeAll();
			$status = \proc_get_status($this->proc_resource);
			$exitCode = \proc_close($this->proc_resource);
			$this->proc_resource = null;
			if ($exitCode < 0 && $status && !$status['running']) {
				$exitCode = $status['exitcode'];
			}
		}
		return $exitCode;
	}
}
