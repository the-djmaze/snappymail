<?php
/* RFC 9980 - Post-Quantum Cryptography in OpenPGP
 * https://github.com/openpgpjs/openpgpjs/pull/2077
 *
 * Sequoia PGP
 * https://sequoia-pgp.org/
 */

namespace SnappyMail\PGP;

use SnappyMail\SensitiveString;

class Sequoia implements \SnappyMail\PGP\PGPInterface
{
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

	private function exec(string $command, array $arguments, bool $throw = true): array|false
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
		$this->exec('version');
		return [
			'version' => '1.5.0'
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

	public function allKeysInfo(string $pattern): array
	{
		$keys = [
			'public' => [
				// sq cert list
			],
			'private' => [
				// sq key list
			]
		];
		return $keys;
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
}
