<?php

namespace RainLoop\Model;

use SnappyMail\SensitiveString;

class Identity implements \JsonSerializable
{
	private string $sId;

	private string $sLabel = '';

	private string $sEmail;

	private string $sName = '';

	private string $sReplyTo = '';

	private string $sBcc = '';

	private string $sSignature = '';

	private string $sSentFolder = '';

	private bool $bSignatureInsertBefore = false;

	private bool $pgpEncrypt = false;
	private bool $pgpSign = false;

	public bool $exists = true;

	private ?SensitiveString $smimeKey = null;
	private string $smimeCertificate = '';
	private string $smimeCertificateChain = '';

	/**
	 * Outbound settings of this identity, empty = the SMTP server of the account.
	 * mode: "manual" (host, port, secure, auth, user, pass) or "account" (account email).
	 */
	private array $aSmtp = array();

	function __construct(string $sId = '', string $sEmail = '')
	{
		$this->sId = $sId;
		$this->sEmail = $sEmail;
	}

	function __get(string $name)
	{
		if (!\property_exists($this, $name)) {
			$name = \substr($name, 1);
		}
		if (\property_exists($this, $name)) {
			return $this->$name;
		}
	}

	function toMime(): \MailSo\Mime\Email
	{
		return new \MailSo\Mime\Email($this->sEmail, $this->sName);
	}

	public function Id(bool $bFillOnEmpty = false): string
	{
		return $bFillOnEmpty ? ('' === $this->sId ? '---' : $this->sId) : $this->sId;
	}

	public function Email(): string
	{
		return $this->sEmail;
	}

	public function SetEmail(string $sEmail): self
	{
		$this->sEmail = $sEmail;

		return $this;
	}

	public function Name(): string
	{
		return $this->sName;
	}

	public function SetId(string $sId): Identity
	{
		$this->sId = $sId;
		return $this;
	}

	public function SetName(string $sName): Identity
	{
		$this->sName = $sName;
		return $this;
	}

	public function ReplyTo(): string
	{
		return $this->sReplyTo;
	}

	public function SetBcc(string $sBcc): Identity
	{
		$this->sBcc = $sBcc;
		return $this;
	}

	public function FromJSON(array $aData, bool $bJson = false): bool
	{
		if (!empty($aData['Email'])) {
			$this->sId = !empty($aData['Id']) ? $aData['Id'] : '';
			$this->sLabel = isset($aData['Label']) ? $aData['Label'] : '';
			$this->sEmail = $bJson ? \SnappyMail\IDN::emailToAscii($aData['Email']) : $aData['Email'];
			$this->sName = isset($aData['Name']) ? $aData['Name'] : '';
			$this->sReplyTo = !empty($aData['ReplyTo']) ? $aData['ReplyTo'] : '';
			$this->sBcc = !empty($aData['Bcc']) ? $aData['Bcc'] : '';
			$this->sSignature = !empty($aData['Signature']) ? $aData['Signature'] : '';
			$this->bSignatureInsertBefore = !empty($aData['SignatureInsertBefore']);
			$this->sSentFolder = isset($aData['sentFolder']) ? $aData['sentFolder'] : '';
			$this->pgpEncrypt = !empty($aData['pgpEncrypt']);
			$this->pgpSign = !empty($aData['pgpSign']);
			$this->smimeKey = new SensitiveString(isset($aData['smimeKey']) ? $aData['smimeKey'] : '');
			$this->smimeCertificate = isset($aData['smimeCertificate']) ? $aData['smimeCertificate'] : '';
			$this->smimeCertificateChain = isset($aData['smimeCertificateChain']) ? $aData['smimeCertificateChain'] : '';
			$this->aSmtp = self::sanitizeSmtp($aData['smtp'] ?? array());
			return true;
		}

		return false;
	}

	// Used to store
	public function ToSimpleJSON(): array
	{
		return array(
			'Id' => $this->sId,
			'Label' => $this->sLabel,
			'Email' => $this->sEmail,
			'Name' => $this->sName,
			'ReplyTo' => $this->sReplyTo,
			'Bcc' => $this->sBcc,
			'Signature' => $this->sSignature,
			'SignatureInsertBefore' => $this->bSignatureInsertBefore,
			'sentFolder' => $this->sSentFolder,
			'pgpEncrypt' => $this->pgpEncrypt,
			'pgpSign' => $this->pgpSign,
			'smtp' => $this->aSmtp,
			'smimeKey' => $this->smimeKey?->getValue(),
			'smimeCertificate' => $this->smimeCertificate,
			'smimeCertificateChain' => $this->smimeCertificateChain
		);
	}

//	public function jsonSerialize(): array
	public function jsonSerialize(): mixed
	{
		return array(
			'@Object' => 'Object/Identity',
			'id' => $this->sId,
			'label' => $this->sLabel,
			'email' => \SnappyMail\IDN::emailToUtf8($this->sEmail),
			'name' => $this->sName,
			'replyTo' => $this->sReplyTo,
			'bcc' => $this->sBcc,
			'signature' => $this->sSignature,
			'signatureInsertBefore' => $this->bSignatureInsertBefore,
			'sentFolder' => $this->sSentFolder,
			'pgpEncrypt' => $this->pgpEncrypt,
			'pgpSign' => $this->pgpSign,
			'smtp' => $this->SmtpForClient(),
			'smimeKey' => $this->smimeKey?->getValue(),
			'smimeCertificate' => $this->smimeCertificate,
			'smimeCertificateChain' => $this->smimeCertificateChain,
			'exists' => $this->exists
		);
	}

	/**
	 * Outbound settings of this identity, empty = SMTP server of the account.
	 */
	public function Smtp(): array
	{
		return $this->aSmtp;
	}

	public function SetSmtp(array $aSmtp): self
	{
		$this->aSmtp = self::sanitizeSmtp($aSmtp);
		return $this;
	}

	/**
	 * The stored password never leaves the server: the client gets a dummy and
	 * sends it back unchanged, so the server can keep the stored one.
	 */
	private function SmtpForClient(): array
	{
		if (!$this->aSmtp) {
			return array();
		}
		$aResult = $this->aSmtp;
		if (isset($aResult['pass'])) {
			$aResult['pass'] = empty($aResult['pass']) ? '' : \RainLoop\Actions::APP_DUMMY;
		}
		return $aResult;
	}

	/**
	 * Only "manual" and "account" are valid; an empty host drops the override.
	 */
	public static function sanitizeSmtp($aSmtp): array
	{
		if (!\is_array($aSmtp)) {
			return array();
		}
		$sMode = \strtolower(\trim((string) ($aSmtp['mode'] ?? '')));
		if ('' === $sMode || 'default' === $sMode) {
			return array();
		}
		if ('account' === $sMode) {
			$sAccount = \trim((string) ($aSmtp['account'] ?? ''));
			return $sAccount ? array('mode' => 'account', 'account' => $sAccount) : array();
		}
		$sHost = \trim((string) ($aSmtp['host'] ?? ''));
		if ('' === $sHost) {
			return array();
		}
		$iPort = (int) ($aSmtp['port'] ?? 465);
		$sSecure = \strtolower(\trim((string) ($aSmtp['secure'] ?? 'ssl')));
		if ('tls' === $sSecure) {
			$sSecure = 'starttls';
		}
		return array(
			'mode' => 'manual',
			'host' => $sHost,
			'port' => (0 < $iPort && 65536 > $iPort) ? $iPort : 465,
			'secure' => \in_array($sSecure, array('ssl', 'starttls', 'none', 'detect'), true) ? $sSecure : 'ssl',
			'auth' => \filter_var($aSmtp['auth'] ?? true, \FILTER_VALIDATE_BOOLEAN),
			'user' => \trim((string) ($aSmtp['user'] ?? '')),
			'pass' => (string) ($aSmtp['pass'] ?? '')
		);
	}

	public function Validate(): bool
	{
		return !empty($this->sEmail);
	}

	public function IsAccountIdentities(): bool
	{
		return '' === $this->Id();
	}
}
