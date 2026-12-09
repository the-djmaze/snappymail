<?php

use MailSo\Net\Enumerations\ConnectionSecurityType;

require_once __DIR__ . '/SmtpPerIdentity.php';

/**
 * Sends each message through the SMTP server configured for its From address,
 * instead of the SMTP server of the login domain.
 *
 * SnappyMail configures SMTP per domain (or per additional account), never per
 * identity: \RainLoop\Model\Identity has no SMTP fields. Each user configures
 * the rules for their own identities under Settings -> SMTP per Identity.
 */
class SmtpPerIdentityPlugin extends \RainLoop\Plugins\AbstractPlugin
{
	const
		NAME = 'SMTP per Identity',
		AUTHOR = 'viperdriver2000',
		URL = 'https://github.com/viperdriver2000',
		VERSION = '1.0',
		RELEASE = '2026-12-09',
		REQUIRED = '2.38.0',
		CATEGORY = 'Filters',
		LICENSE = 'AGPL v3',
		DESCRIPTION = 'Send each identity through its own SMTP server.';

	/** From address of the message being sent */
	private static string $sFrom = '';

	/** Rule matched in smtp.before-connect, consumed in smtp.before-login */
	private array $aRules = array();

	public function Init(): void
	{
		$this->UseLangs(true);
		$this->addJs('js/SmtpPerIdentitySettings.js');
		$this->addTemplate('templates/SmtpPerIdentitySettings.html');
		$this->addJsonHook('JsonLoadRules', 'JsonLoadRules');
		$this->addJsonHook('JsonSaveRules', 'JsonSaveRules');

		$this->addHook('filter.smtp-from', 'FilterSmtpFrom');
		$this->addHook('smtp.before-connect', 'SmtpBeforeConnect');
		$this->addHook('smtp.before-login', 'SmtpBeforeLogin');
	}

	/** The user's identities with their stored rules; passwords stay masked. */
	public function JsonLoadRules()
	{
		$oActions = $this->Manager()->Actions();
		$oAccount = $oActions->getAccountFromToken(false);
		if (!$oAccount) {
			return $this->jsonResponse(__FUNCTION__, array());
		}

		$aRules = $this->storedRules();
		$aResult = array();
		foreach ($oActions->IdentitiesProvider()->GetIdentities($oAccount, true) as $oIdentity) {
			$sEmail = $oIdentity->Email();
			$aRule = $aRules[\strtolower($sEmail)] ?? array();
			$aResult[] = array(
				'email' => $sEmail,
				'name' => $oIdentity->Name(),
				'host' => $aRule['host'] ?? '',
				'port' => (int) ($aRule['port'] ?? 465),
				'secure' => $aRule['secure'] ?? 'ssl',
				'user' => $aRule['user'] ?? '',
				'hasPass' => !empty($aRule['pass'])
			);
		}

		return $this->jsonResponse(__FUNCTION__, $aResult);
	}

	/** Saves the rules of the user's identities; empty host drops a rule. */
	public function JsonSaveRules()
	{
		$aOld = $this->storedRules();
		$aNew = \SmtpPerIdentity::sanitize(
			\json_decode((string) $this->jsonParam('rules', ''), true), $aOld);
		$this->saveUserSettings(array('Rules' => $aNew));
		return $this->jsonResponse(__FUNCTION__, true);
	}

	/**
	 * @param \RainLoop\Model\Account $oAccount
	 * @param \MailSo\Mime\Message $oMessage
	 */
	public function FilterSmtpFrom(\RainLoop\Model\Account $oAccount, \MailSo\Mime\Message $oMessage, string &$sFrom): void
	{
		self::$sFrom = \strtolower(\trim($sFrom));
	}

	/**
	 * @param \RainLoop\Model\Account $oAccount
	 * @param \MailSo\Smtp\SmtpClient $oSmtpClient
	 * @param \MailSo\Smtp\Settings $oSettings
	 */
	public function SmtpBeforeConnect(\RainLoop\Model\Account $oAccount, \MailSo\Smtp\SmtpClient $oSmtpClient, \MailSo\Smtp\Settings $oSettings): void
	{
		$sFrom = self::$sFrom ?: \strtolower(\trim($oAccount->Email()));
		self::$sFrom = '';

		$aRule = \SmtpPerIdentity::match($this->storedRules(), $sFrom);
		if (!$aRule) {
			return;
		}
		$this->aRules[$oAccount->Email()] = $aRule;

		$oSettings->usePhpMail = false;
		$oSettings->host = $aRule['host'];
		$oSettings->port = $aRule['port'];
		$oSettings->type = match ($aRule['secure']) {
			'none' => ConnectionSecurityType::NONE,
			'starttls' => ConnectionSecurityType::STARTTLS,
			'detect' => ConnectionSecurityType::AUTO_DETECT,
			default => ConnectionSecurityType::SSL
		};
		$oSettings->useAuth = $aRule['auth'];
		if ($aRule['auth']) {
			$oSettings->username = $aRule['user'];
		}

		\SnappyMail\LOG::debug(get_class($this),
			"{$oAccount->Email()} sends as {$aRule['from']} via {$aRule['host']}:{$aRule['port']}");
	}

	/**
	 * \RainLoop\Model\Account::SmtpConnectAndLogin() assigns the login password
	 * right before this hook, so the rule's credentials win here.
	 *
	 * @param \RainLoop\Model\Account $oAccount
	 * @param \MailSo\Smtp\SmtpClient $oSmtpClient
	 * @param \MailSo\Smtp\Settings $oSettings
	 */
	public function SmtpBeforeLogin(\RainLoop\Model\Account $oAccount, \MailSo\Smtp\SmtpClient $oSmtpClient, \MailSo\Smtp\Settings $oSettings): void
	{
		$sEmail = $oAccount->Email();
		if (empty($this->aRules[$sEmail])) {
			return;
		}
		$aRule = $this->aRules[$sEmail];
		unset($this->aRules[$sEmail]);
		if ($aRule['auth']) {
			$oSettings->username = $aRule['user'];
			$oSettings->passphrase = $aRule['pass'];
		}
	}

	private function storedRules(): array
	{
		$aSettings = $this->getUserSettings();
		$aRules = $aSettings['Rules'] ?? array();
		return \is_array($aRules) ? $aRules : array();
	}
}
