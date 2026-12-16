<?php
/* RFC 9980 - Post-Quantum Cryptography in OpenPGP
 *
 * Sequoia PGP
 * https://sequoia-pgp.org/
 */

namespace SnappyMail\PGP;

use SnappyMail\GPG\ProcPipes;
use SnappyMail\SensitiveString;

class Sequoia implements \SnappyMail\PGP\PGPInterface
{
	const
		// @see https://pear.php.net/bugs/bug.php?id=21077
		CHUNK_SIZE = 65536,

		// This is used to pass data to the process.
		FD_INPUT = 0,

		// This is used to receive normal output from the process.
		FD_OUTPUT = 1,

		// This is used to receive error output from the process.
		FD_ERROR = 2;

/*
A command-line frontend for Sequoia, an implementation of OpenPGP

Usage: sq [OPTIONS] <COMMAND>

Commands:
  sign      Sign messages or data files
  verify    Verify signed messages or detached signatures
  download  Download and authenticate the data
  inspect   Inspect data, like file(1)
  cert      Manage certificates
  key       Manage keys
  pki       Authenticate certs using the Web of Trust
  network   Retrieve and publish certificates over the network
  keyring   Manage collections of keys or certs
  packet    Low-level packet manipulation
  config    Query, inspect, and create the configuration file
  toc       Recursively list all commands
*/
	public bool $v6 = false; // rfc9580
	protected ?string $binary;
	protected array $options = [
//			'cli-version' => '',    // Select a CLI version
			'overwrite' => false,   // Overwrite existing files
			'home' => '',           // Set the home directory [env: SEQUOIA_HOME=]
			'key-store' => '',      // Override the key store server and its data [env: SEQUOIA_KEY_STORE=]
			'cert-store' => '',     // Specify the location of the certificate store [env: SEQUOIA_CERT_STORE=]
			'keyring' => '',        // Specify the location of a keyring to use
			'known-notation' => '', // Add NOTATION to the list of known notations
			'time' => '',           // Set the reference time as an ISO 8601 formatted timestamp
			'policy-as-of' => '',   // Select the cryptographic policy as of the specified time
			'trust-root' => '',     // Consider the specified certificate to be a trust root
			'password-file' => '',  // Seed the password cache with the specified password
			'verbose' => false,     // Be more verbose
			'quiet' => false,       // Be more quiet
			'batch' => false        // Prevents any kind of prompting
		];

	protected
		$_input,
		$_output,
		$proc_resource;
	protected ?ProcPipes $_openPipes;

	function __construct(string $homedir)
	{
		$this->binary = static::findBinary('sq');
		$homedir = \rtrim($homedir, '/\\');
		$this->options['home'] = $homedir;
//		\putenv("SEQUOIA_HOME={$homedir}");
//		$this->options['key-store'] = "{$homedir}/sequoia/keystore";
//		\putenv("SEQUOIA_KEY_STORE={$this->options['key-store']}");
//		$this->options['cert-store'] = "{$homedir}/sequoia/certstore";
//		\putenv("SEQUOIA_CERT_STORE={$this->options['cert-store']}");
//		$this->options['keyring'] = "{$homedir}/sequoia/keyring";
/*
		$config_dir = "{$homedir}/config/sq";
		\mkdir($config_dir, 0700, true);
		shell_exec("{$this->binary} config template --output {$config_dir}/config.toml")
*/
	}

	public static function isSupported(): bool
	{
		return \is_callable('shell_exec') && \is_callable('proc_open') && static::findBinary('sq');
	}

	public function addDecryptKey(string $fingerprint, SensitiveString $passphrase): bool
	{
		return false;
	}

	public function addEncryptKey(string $fingerprint): bool
	{
		return false;
	}

	public function addSignKey(string $fingerprint, SensitiveString $passphrase): bool
	{
		return false;
	}

	public function clearDecryptKeys(): bool
	{
		return false;
	}

	public function clearEncryptKeys(): bool
	{
		return false;
	}

	public function clearSignKeys(): bool
	{
		return false;
	}

	public function decrypt(string $text): string|false
	{
		$arguments = [
/*
			--output <FILE>
				Write to FILE or stdout if omitted

				[default: -]

			--signatures <N>
				Set the threshold of valid signatures to N

				The message will only be considered verified if this threshold is reached. [default: 1 if
				at least one signer cert file is given, 0 otherwise]

			--signer <FINGERPRINT|KEYID>
				Require a signature from a certificate with the specified fingerprint or key ID

			--signer-userid <USERID>
				Require a signature from a certificate with the specified user ID

			--signer-email <EMAIL>
				Require a signature from a certificate where a user ID includes the specified email
				address

			--signer-domain <DOMAIN>
				Require a signature from a certificate where a user ID includes an email address for the
				specified domain

			--signer-file <PATH>
				Require a signature from a certificate read from PATH

			--recipient-file <KEY_FILE>
				Decrypt the message using the key in KEY_FILE

			--dump-session-key
				Print the session key to stderr

			--session-key <SESSION-KEY>
				Decrypt an encrypted message using SESSION-KEY
*/
		];

//		$tmp_file = new \SnappyMail\File\Temporary('sm-sequoia');
//		$tmp_file->putContents($plaintext);
//		$arguments[] = $tmp_file->filename();
		$arguments[] = '-'; // stdin

		$this->exec('decrypt', $arguments);
		return false;
	}

	public function decryptFile(string $filename): string|false
	{
		return false;
	}

	public function decryptStream(/*resource*/ $fp, /*string|resource*/ $output = null): string|false
	{
		return false;
	}

	public function decryptVerify(string $text, string &$plaintext): array|false
	{
		return false;
	}

	public function decryptVerifyFile(string $filename, string &$plaintext): array|false
	{
		return false;
	}

	public function deleteKey(string $keyId, bool $private): bool
	{
		return false;
	}

	public function encrypt(string $plaintext): string|false
	{
		$arguments = [
/*
			--output <FILE>
				Write to FILE or stdout if omitted

			--binary
				Emit binary data

			--for <FINGERPRINT|KEYID>
				Use certificates with the specified fingerprint or key ID

			--for-userid <USERID>
				Use certificates with the specified user ID

			--for-email <EMAIL>
				Use certificates where a user ID includes the specified email address

			--for-file <PATH>
				Read certificates from PATH

			--for-self
				Encrypt the message for yourself

				This adds the certificates listed in the configuration file under `encrypt.for-self` to
				the list of recipients.  This can be used to make sure that you yourself can decrypt the
				message.

			--signer <FINGERPRINT|KEYID>
				Sign the message using the key with the specified fingerprint or key ID

			--signer-userid <USERID>
				Sign the message using the key with the specified user ID

			--signer-email <EMAIL>
				Sign the message using the key where a user ID includes the specified email address

			--signer-file <PATH>
				Sign the message using the key read from PATH

			--signer-self
				Sign using your default signer keys

				This adds the certificates listed in the configuration file under `sign.signer-self` to
				the list of signer keys.

				Currently, the list of keys to be added is empty.

			--without-signature
				Do not sign the message

			--encrypt-for <PURPOSE>
				Select what kind of keys are considered for encryption

				Possible values:
				- transport: Selects subkeys marked as suitable for transport encryption
				- storage:   Selects those for encrypting data at rest
				- universal: Selects all encryption-capable subkeys

				[default: universal]

			--compression <KIND>
				Select compression scheme to use

				[default: pad]
				[possible values: none, pad, zip, zlib, bzip2]

			--use-expired-subkey
				Fall back to expired encryption subkeys

				If a certificate has only expired encryption-capable subkeys, fall back to using the one
				that expired last
*/
		];

		$arguments[] = '--profile ' . ($this->v6 ? 'rfc9580' : 'rfc4880');

//		$tmp_file = new \SnappyMail\File\Temporary('sm-sequoia');
//		$tmp_file->putContents($plaintext);
//		$arguments[] = $tmp_file->filename();
		$arguments[] = '-'; // stdin

		$this->exec('encrypt', $arguments);
		return false;
	}

	public function encryptFile(string $filename): string|false
	{
		return false;
	}

	public function encryptStream(/*resource*/ $fp, /*string|resource*/ $output = null): string|false
	{
		return false;
	}

	public function export(string $fingerprint, ?SensitiveString $passphrase = null): string|false
	{
		return false;
	}

	public function getEngineInfo(): array
	{
		return [
			'version' => \implode(' ', $this->exec('version')['info'])
		];
	}

	public function getError(): string|false
	{
		return false;
	}

	public function getErrorInfo(): array
	{
		return [];
	}

	public function getProtocol(): int
	{
		return 0;
	}

	public function generateKey(string $uid, SensitiveString $passphrase): string|false
	{
/*
		sq key generate \
		  --own-key \
		  --name "You" \
		  --email you@example.com \
		  --without-password \
		  --profile rfc9580 \
		  --cipher-suite mldsa65-ed25519 \
		  --output key.pgp \
		  --rev-cert key.rev
*/
		return false;
	}

	public function import(string $keydata): array|false
	{
		return false;
	}

	public function importFile(string $filename): array|false
	{
		return false;
	}

	private static function parseKeysInfo(string $data): array
	{
		$keys = [];
		foreach (\explode("\n -", $data) as $i => $key) {
			if (!$key) {
				continue;
			}
			$fingerprint = \trim(\explode("\n", $key)[0]);
			if (!\preg_match('/^[A-Z0-p]+/', $fingerprint)) {
				continue;
			}
			$subkeys = \explode("\n\n   -", $key);
			$key = \array_shift($subkeys);
			if (\preg_match_all('#\n   - (user ID:|created|usable for|@gpg-agent/default:) (.+)#', $key, $matches)) {
				$matches = \array_combine($matches[1], $matches[2]);
			}
			foreach ($subkeys as $si => $key) {
				$sk_fingerprint = \trim(\explode("\n", $key)[0]);
				if (\preg_match_all('#- (created|usable for|@gpg-agent/default:) (.+)#', $key, $smatches)) {
					$smatches = \array_combine($smatches[1], $smatches[2]);
				}
				$subkeys[$si] = [
					'fingerprint' => $sk_fingerprint,
					'created' => $smatches['created'] ?? '',
					'usage' => $smatches['usable for'] ?? '',
					'agent' => $smatches['@gpg-agent/default:'] ?? ''
				];
			}

			$keys[] = [
				'fingerprint' => $fingerprint,
				'user' => $matches['user ID:'] ?? '',
				'created' => $matches['created'] ?? '',
				'usage' => $matches['usable for'] ?? '',
				'agent' => $matches['@gpg-agent/default:'] ?? '',
				'subkeys' => $subkeys,
			];
		}
		return $keys;
	}

	public function allKeysInfo(string $pattern): array
	{
		return [
			'public' => static::parseKeysInfo($this->exec('cert list')['data']),
			'private' => static::parseKeysInfo($this->exec('key list')['data'])
		];
	}

	public function setArmor(bool $armor = true): bool
	{
		return false;
	}

	public function setErrorMode(int $errormode): void
	{
	}

	public function setSignMode(int $signmode): bool
	{
		return false;
	}

	public function sign(string $plaintext): string|false
	{
		# Sign
		//sq sign --signer-file key.pgp --signature-file doc.sig document.txt
		return false;
	}

	public function signFile(string $filename): string|false
	{
		return false;
	}

	public function signStream($fp, /*string|resource*/ $output = null): string|false
	{
		return false;
	}

	public function verify(string $signed_text, string $signature, ?string &$plaintext = null): array|false
	{
		# Verify
		//sq verify --signer-file key.pub.pgp --signature-file doc.sig document.txt
		return false;
	}

	public function verifyFile(string $filename, string $signature, ?string &$plaintext = null): array|false
	{
		return false;
	}

	public function verifyStream(/*resource*/ $fp, string $signature, ?string &$plaintext = null): array|false
	{
		return false;
	}

	protected function _debug(string $msg): void
	{
//		\SnappyMail\Log::debug('Sequoia', $msg);
//		\error_log('Sequoia ' . $msg);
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
//			'C:\\Program Files (x86)\\GnuPG\\bin\\'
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
			self::FD_INPUT   => array('pipe', 'rb'), // stdin
			self::FD_OUTPUT  => array('pipe', 'wb'), // stdout
			self::FD_ERROR   => array('pipe', 'wb'), // stderr
		];

		$this->_debug('OPENING SUBPROCESS WITH THE FOLLOWING COMMAND:');
		$this->_debug($commandLine);

		// Don't localize results.
		$env = $_ENV;
		$env['LC_ALL'] = 'C';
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
			throw new \Exception('Unable to open process.');
		}

		$this->_openPipes = new ProcPipes($proc_pipes);

		$this->_debug('BEGIN PROCESSING');

		$inputBuffer     = '';    // buffers input to Sequoia
		$outputBuffer    = '';    // buffers output from Sequoia
		$inputComplete   = false; // input stream is completely buffered

		if (\is_string($this->_input)) {
			$inputBuffer   = $this->_input;
			$inputComplete = true;
		}

		$errors = [];

		// convenience variables
		$fdInput   = $proc_pipes[self::FD_INPUT];
		$fdOutput  = $proc_pipes[self::FD_OUTPUT];
		$fdError   = $proc_pipes[self::FD_ERROR];

		// select loop delay in milliseconds
		$delay         = 0;
		$inputPosition = 0;

		$start = \microtime(1);

		while (true) {
			// Timeout after 5 seconds
			if (5 < \microtime(1) - $start) {
				$errors[] = 'timeout';
				throw new \RuntimeException(\implode("\n", $errors));
			}

			$inputStreams     = [];
			$outputStreams    = [];
			$exceptionStreams = [];

			// set up input streams
			if (!$inputComplete && \is_resource($this->_input)) {
				if (\feof($this->_input)) {
					$inputComplete = true;
				} else {
					$inputStreams[] = $this->_input;
				}
			}

			// close input pipe if there is no more data
			if ('' == $inputBuffer && $inputComplete) {
				$this->_debug('=> closing input pipe');
				$this->_openPipes->close(self::FD_INPUT);
			}

			if (!\feof($fdOutput)) {
				$inputStreams[] = $fdOutput;
			}

			if (!\feof($fdError)) {
				$inputStreams[] = $fdError;
			}

			// set up output streams
			if ('' != $outputBuffer && $this->_output) {
				$outputStreams[] = $this->_output;
			}

			if ($inputBuffer != '' && \is_resource($fdInput)) {
				$outputStreams[] = $fdInput;
			}

			// no streams left to read or write, we're all done
			if (!\count($inputStreams) && !\count($outputStreams)) {
				break;
			}

			$this->_debug('selecting streams');

			$ready = \stream_select(
				$inputStreams,
				$outputStreams,
				$exceptionStreams,
				5
			);

			$this->_debug('=> got ' . $ready);

			if ($ready === false) {
				throw new \Exception(
					'Error selecting stream for communication with Sequoia subprocess'
				);
			}

			if ($ready === 0) {
				throw new \Exception(
					'stream_select() returned 0. This can not happen!'
				);
			}

			// write input
			if (\in_array($fdInput, $outputStreams, true)) {
				$this->_debug('ready for input');
				$chunk  = \substr($inputBuffer, $inputPosition, self::CHUNK_SIZE);
				$length = \strlen($chunk);
				$this->_debug('=> about to write ' . $length . ' bytes to input');
				$length = $this->_openPipes->writePipe(self::FD_INPUT, $chunk, $length);
				if ($length) {
					$this->_debug('=> wrote ' . $length . ' bytes');
					// Move the position pointer, don't modify $inputBuffer (#21081)
					if (\is_string($this->_input)) {
						$inputPosition += $length;
					} else {
						$inputPosition = 0;
						$inputBuffer   = \substr($inputBuffer, $length);
					}
				} else {
					$this->_debug('=> pipe broken and closed');
				}
			}

			// read input (from PHP stream)
			// If the buffer is too big wait until it's smaller, we don't want
			// to use too much memory
			if (\in_array($this->_input, $inputStreams, true) && \strlen($inputBuffer) < self::CHUNK_SIZE) {
				$this->_debug('input stream is ready for reading');
				$chunk        = \fread($this->_input, self::CHUNK_SIZE);
				$length       = \strlen($chunk);
				$inputBuffer .= $chunk;
				$this->_debug('=> read ' . $length . ' bytes');
			}

			// read output (from Sequoia)
			if (\in_array($fdOutput, $inputStreams, true)) {
				$this->_debug('output stream ready for reading');
				$chunk         = \fread($fdOutput, self::CHUNK_SIZE);
				$length        = \strlen($chunk);
				$outputBuffer .= $chunk;
				$this->_debug('=> read ' . $length . ' bytes');
			}

			// write output (to PHP stream)
			if (\in_array($this->_output, $outputStreams, true)) {
				$this->_debug('output stream is ready for data');
				$chunk  = \substr($outputBuffer, 0, self::CHUNK_SIZE);
				$length = \strlen($chunk);
				$this->_debug('=> about to write ' . $length . ' bytes to output stream');
				$length = \fwrite($this->_output, $chunk, $length);
				if (!$length) {
					$this->_debug('=> broken pipe on output stream');
					$this->_debug('=> closing pipe output stream');
					$this->_openPipes->close(self::FD_OUTPUT);
				} else {
					$this->_debug('=> wrote ' . $length . ' bytes');
					$outputBuffer = \substr($outputBuffer, $length);
				}
			}

			// read error (from Sequoia)
			if (\in_array($fdError, $inputStreams, true)) {
				$this->_debug('error stream ready for reading');
				foreach ($this->_openPipes->readPipeLines(self::FD_ERROR) as $line) {
					$this->_debug("\t{$line}");
					$errors[] = \preg_replace('/^gpg: /', '', $line);
					if ($throw && (\str_contains($line, 'error') || \str_contains($line, 'failed'))) {
						break 2;
					}
				}
			}

			if (\count($outputStreams) === 0 || \count($inputStreams) === 0) {
				// we have an I/O imbalance, increase the select loop delay
				// to smooth things out
				$delay += 10;
			} else {
				// things are running smoothly, decrease the delay
				$delay -= 8;
				$delay = \max(0, $delay);
			}

			if ($delay > 0) {
				\usleep($delay);
			}

		} // end loop while streams are open

		$this->_debug('END PROCESSING');

		$exitCode = $this->proc_close();

		$this->_input   = null;
		$this->_output  = null;

		if ($throw && $exitCode && $errors) {
			throw new \RuntimeException(\implode(".\n", $errors), $exitCode);
		}

		return [
			'data' => $outputBuffer,
			'info' => $errors
		];
	}

	protected function proc_close(): int
	{
		$exitCode = 0;

		if (\is_resource($this->proc_resource)) {
			$this->_debug('CLOSING SUBPROCESS');

			// close remaining open pipes
			$this->_openPipes->closeAll();

			$status   = \proc_get_status($this->proc_resource);
			$exitCode = \proc_close($this->proc_resource);
			$this->proc_resource = null;

			// proc_close() can return -1 in some cases,
			// get the real exit code from the process status
			if ($exitCode < 0 && $status && !$status['running']) {
				$exitCode = $status['exitcode'];
			}

			if ($exitCode > 0) {
				$this->_debug('=> subprocess returned an unexpected exit code: ' . $exitCode);
			}
		}

		return $exitCode;
	}
}
