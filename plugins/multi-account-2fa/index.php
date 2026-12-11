<?php

use RainLoop\Exceptions\ClientException;
use RainLoop\Model\Account;
use RainLoop\Model\AdditionalAccount;
use RainLoop\Notifications;
use RainLoop\Providers\Storage\Enumerations\StorageType;

/**
 * A linked ("additional") account asks for its own two-step verification code once per browser.
 *
 * Enforcement sits on the IMAP, SMTP and Sieve logins of the linked account, not on UI actions:
 * every path that reaches its mail (add, switch, unread counter, import, read, send) has to log
 * in there. The check runs after the password was accepted, so it cannot be used to test codes
 * of an account whose password is unknown.
 */
class MultiAccount2faPlugin extends \RainLoop\Plugins\AbstractPlugin
{
	const
		NAME     = 'Multi-Account 2FA',
		AUTHOR   = 'Heber Holanda',
		URL      = 'https://github.com/heberholanda/snappymail-multi-account-2fa',
		VERSION  = '1.3.0',
		RELEASE  = '2026-12-11',
		REQUIRED = '3.3.1',
		CATEGORY = 'Login',
		LICENSE  = 'MIT',
		DESCRIPTION = 'Each additional account asks for its own two-factor code, once per browser';

	const MARKER = 'linked-2fa';

	/** Checked by Admin -> Extensions before the plugin can be enabled. */
	public function Supported(): string
	{
		return \is_readable(APP_PLUGINS_PATH . 'two-factor-auth/index.php')
			|| \is_readable(APP_PLUGINS_PATH . 'two-factor-auth.phar')
			? ''
			: 'Install the "Two Factor Authentication" plugin first';
	}

	public function Init(): void
	{
		$this->UseLangs(true);
		$this->addJs('js/multi-account-2fa.js');
		$this->addHook('imap.after-login', 'GuardLogin');
		$this->addHook('smtp.before-connect', 'GuardPhpMail');
		$this->addHook('smtp.after-login', 'GuardLogin');
		$this->addHook('sieve.after-login', 'GuardLogin');
		$this->addJsonHook('LinkedTwoFactorStatus', 'DoStatus');
		$this->addJsonHook('LinkedTwoFactorVerify', 'DoVerify');
		$this->addJsonHook('LinkedSignOut', 'DoSignOut');
		$this->addHook('login.success', 'ForgetLinked');
	}

	protected function configMapping(): array
	{
		return [
			\RainLoop\Plugins\Property::NewInstance('remember_days')
				->SetLabel('Days a browser is remembered')
				->SetType(\RainLoop\Enumerations\PluginPropertyType::INT)
				->SetDefaultValue(30),
			\RainLoop\Plugins\Property::NewInstance('require_enrolled')
				->SetLabel('Refuse to link an account that has no 2FA')
				->SetType(\RainLoop\Enumerations\PluginPropertyType::BOOL)
				->SetDefaultValue(true),
			\RainLoop\Plugins\Property::NewInstance('max_attempts')
				->SetLabel('Wrong codes before the account is locked for linking')
				->SetType(\RainLoop\Enumerations\PluginPropertyType::INT)
				->SetDefaultValue(5),
			\RainLoop\Plugins\Property::NewInstance('lock_minutes')
				->SetLabel('Lock duration in minutes')
				->SetType(\RainLoop\Enumerations\PluginPropertyType::INT)
				->SetDefaultValue(10),
		];
	}

	/** Hook: runs after a successful IMAP/SMTP/Sieve login of any account. */
	public function GuardLogin(Account $oAccount, $oClient, bool $bResult, $oSettings): void
	{
		if ($bResult && $oAccount instanceof AdditionalAccount) {
			$this->authorize(
				$this->normalize($oAccount->ParentEmail()),
				$oAccount->Email(),
				\trim((string) $this->jsonParam('totp_code', '')),
				!empty($this->jsonParam('totp_remember', '')),
				$oAccount
			);
		}
	}

	/**
	 * Hook: sending through PHP mail() never connects or logs in, so smtp.after-login does not
	 * run. SnappyMail still runs smtp.before-connect there, which is where it is checked.
	 */
	public function GuardPhpMail(Account $oAccount, $oClient, $oSettings): void
	{
		if ($oSettings->usePhpMail && $oAccount instanceof AdditionalAccount) {
			$this->authorize(
				$this->normalize($oAccount->ParentEmail()),
				$oAccount->Email(),
				\trim((string) $this->jsonParam('totp_code', '')),
				!empty($this->jsonParam('totp_remember', '')),
				$oAccount
			);
		}
	}

	/** JSON: does this browser still need a code for the given linked account? */
	public function DoStatus(): array
	{
		[$sMain, $sLinked, $oLinked] = $this->linkedFromRequest();
		$sSecret = $this->secretOf($oLinked->Email());
		if (null === $sSecret) {
			$sState = $this->Config()->Get('plugin', 'require_enrolled', true) ? 'not-enrolled' : 'trusted';
		} else {
			$sState = $this->isTrusted($sMain, $sLinked, $sSecret) ? 'trusted' : 'required';
		}
		return $this->jsonResponse(__FUNCTION__, $sState);
	}

	/** JSON: check a code and remember this browser. */
	public function DoVerify(): array
	{
		[$sMain, , $oLinked] = $this->linkedFromRequest();
		$this->authorize($sMain, $oLinked->Email(),
			\trim((string) $this->jsonParam('totp_code', '')),
			!empty($this->jsonParam('totp_remember', '')),
			$oLinked);
		return $this->jsonResponse(__FUNCTION__, true);
	}

	/**
	 * JSON: sign out of the account in use only.
	 * An additional account is unlinked and the session goes back to the main account.
	 * Signing out of the main account ends the session, which also holds the others,
	 * so they are unlinked too: nothing stays stored for the next sign-in.
	 */
	public function DoSignOut(): array
	{
		$oActions = $this->Manager()->Actions();
		$oMain = $oActions->getMainAccountFromToken();
		$oActive = $oActions->getAccountFromToken();
		$aAccounts = $oActions->GetAccounts($oMain);
		if ($oActive instanceof AdditionalAccount) {
			$sActive = $this->normalize($oActive->Email());
			foreach (\array_keys($aAccounts) as $sEmail) {
				if ($this->normalize((string) $sEmail) === $sActive) {
					unset($aAccounts[$sEmail]);
				}
			}
			$oActions->SetAccounts($oMain, $aAccounts);
			\SnappyMail\Cookies::clear(\RainLoop\Actions::AUTH_ADDITIONAL_TOKEN_KEY);
			return $this->jsonResponse(__FUNCTION__, 'account');
		}
		$aAccounts && $oActions->SetAccounts($oMain, []);
		return $this->jsonResponse(__FUNCTION__, 'main');
	}

	/** Hook: a main account signed in; accounts linked in an earlier session are not carried over. */
	public function ForgetLinked(Account $oAccount): void
	{
		$oActions = $this->Manager()->Actions();
		if ($oAccount instanceof \RainLoop\Model\MainAccount && $oActions->GetAccounts($oAccount)) {
			$oActions->SetAccounts($oAccount, []);
		}
	}

	/**
	 * @throws ClientException unless this browser is trusted or the code is right
	 */
	private function authorize(string $sMain, string $sAddress, string $sCode, bool $bRemember, ?Account $oAccount = null): void
	{
		$sSecret = $this->secretOf($sAddress);
		$sLinked = $this->normalize($sAddress);
		if (null === $sSecret) {
			if ($this->Config()->Get('plugin', 'require_enrolled', true)) {
				$this->refuse('not-enrolled', 'Sign in to this account directly and set up 2-step verification first.');
			}
			return;
		}
		if ($this->isTrusted($sMain, $sLinked, $sSecret)) {
			return;
		}
		if ('' === $sCode) {
			$this->refuse('required', 'This account requires its own verification code.');
		}
		$this->checkCode($sLinked, $sSecret, $sCode, $oAccount);
		$this->trust($sMain, $sLinked, $sSecret, $bRemember);
	}

	private function checkCode(string $sLinked, string $sSecret, string $sCode, ?Account $oAccount): void
	{
		$iNow = \time();
		$iWindow = 60 * \max(1, (int) $this->Config()->Get('plugin', 'lock_minutes', 10));
		$aState = \json_decode((string) $this->storage()->Get($sLinked, StorageType::CONFIG, 'linked_2fa'), true) ?: [];
		$aFails = \array_values(\array_filter($aState['fails'] ?? [], fn($t) => $t > $iNow - $iWindow));

		if (\count($aFails) >= \max(1, (int) $this->Config()->Get('plugin', 'max_attempts', 5))) {
			$this->refuse('locked', 'Too many wrong codes. Try again later.');
		}

		// A code already used here cannot be replayed while it is still valid.
		$sUsed = \hash_hmac('sha256', $sCode, $this->key());
		$bReplay = \hash_equals((string) ($aState['used'] ?? ''), $sUsed) && ($aState['used_at'] ?? 0) > $iNow - 90;

		if ($bReplay || !\SnappyMail\TOTP::Verify($sSecret, $sCode)) {
			$aFails[] = $iNow;
			$this->saveState($sLinked, ['fails' => $aFails] + $aState);
			// Same auth log line as a wrong password, so tools such as fail2ban see it.
			$oActions = $this->Manager()->Actions();
			$oActions->LoggerAuthHelper($oAccount, $oAccount ? '' : $sLinked); // names the linked account
			$oActions->Logger()->Write(self::MARKER . ": wrong code for {$sLinked}", \LOG_WARNING);
			$this->refuse('invalid', 'Wrong verification code.');
		}

		$this->saveState($sLinked, ['fails' => [], 'used' => $sUsed, 'used_at' => $iNow]);
	}

	private function saveState(string $sLinked, array $aState): void
	{
		$this->storage()->Put($sLinked, StorageType::CONFIG, 'linked_2fa', \json_encode($aState));
	}

	/** Secret of an account that has 2FA enabled (official two-factor-auth plugin), else null. */
	private function secretOf(string $sEmail): ?string
	{
		$sData = (string) $this->storage()->Get($sEmail, StorageType::CONFIG, 'two_factor');
		// Storage paths are case sensitive: try the address as given, then in lower case.
		if ('' === $sData && \strtolower($sEmail) !== $sEmail) {
			$sData = (string) $this->storage()->Get(\strtolower($sEmail), StorageType::CONFIG, 'two_factor');
		}
		$aData = $this->decode($sData);
		return !empty($aData['Enable']) && !empty($aData['Secret']) ? (string) $aData['Secret'] : null;
	}

	/** Reads the data like two-factor-auth does, including the formats of its older versions. */
	private function decode(string $sData): array
	{
		if ('' !== $sData && !\str_contains($sData, 'User')) {
			$sData = (string) \MailSo\Base\Utils::UrlSafeBase64Decode($sData);
			if ('' !== $sData) {
				$sKey = \md5(APP_SALT);
				$sData = (string) (\is_callable('xxtea_decrypt')
					? \xxtea_decrypt($sData, $sKey)
					: \MailSo\Base\Xxtea::decrypt($sData, $sKey));
			}
		}
		$mData = \json_decode($sData, true);
		if (!\is_array($mData)) {
			$mData = @\unserialize($sData, ['allowed_classes' => false]);
		}
		return \is_array($mData) ? $mData : [];
	}

	// ------------------------------------------------------------- remembered browser

	private function isTrusted(string $sMain, string $sLinked, string $sSecret): bool
	{
		$aParts = \explode('.', (string) \SnappyMail\Cookies::get($this->cookieName($sMain, $sLinked)));
		if (2 !== \count($aParts) || !\hash_equals($this->sign($aParts[0]), $aParts[1])) {
			return false;
		}
		$aData = \json_decode((string) \base64_decode($aParts[0]), true);
		if (!\is_array($aData)
			|| ($aData['m'] ?? '') !== $sMain
			|| ($aData['l'] ?? '') !== $sLinked
			|| ($aData['f'] ?? '') !== $this->fingerprint($sSecret) // a new secret revokes
			|| ($aData['e'] ?? 0) < \time()
		) {
			return false;
		}
		// Rolling expiry, renewed at most once a day.
		if (!empty($aData['r']) && $aData['e'] < \time() + 86400 * ($this->rememberDays() - 1)) {
			$this->trust($sMain, $sLinked, $sSecret, true);
		}
		return true;
	}

	private function trust(string $sMain, string $sLinked, string $sSecret, bool $bRemember): void
	{
		// Not remembered: a session cookie, valid for one day at most.
		$iExpires = \time() + ($bRemember ? 86400 * $this->rememberDays() : 86400);
		$sPayload = \base64_encode(\json_encode([
			'm' => $sMain, 'l' => $sLinked, 'f' => $this->fingerprint($sSecret),
			'e' => $iExpires, 'r' => $bRemember
		]));
		$sName = $this->cookieName($sMain, $sLinked);
		$sValue = $sPayload . '.' . $this->sign($sPayload);
		\SnappyMail\Cookies::set($sName, $sValue, $bRemember ? $iExpires : 0);
		$_COOKIE[$sName] = $sValue; // visible to the rest of this request
	}

	private function rememberDays(): int
	{
		return \max(1, (int) $this->Config()->Get('plugin', 'remember_days', 30));
	}

	private function cookieName(string $sMain, string $sLinked): string
	{
		return 'sm2fa_' . \substr(\hash('sha256', $sMain . "\0" . $sLinked), 0, 20);
	}

	private function key(): string
	{
		return \hash('sha256', APP_SALT . self::MARKER, true);
	}

	private function sign(string $sData): string
	{
		return \hash_hmac('sha256', $sData, $this->key());
	}

	private function fingerprint(string $sSecret): string
	{
		return \substr(\hash_hmac('sha256', $sSecret, $this->key()), 0, 16);
	}

	// ------------------------------------------------------------- helpers

	/** Signed-in main account and one of ITS linked accounts: no probing of arbitrary mailboxes. */
	private function linkedFromRequest(): array
	{
		$oActions = $this->Manager()->Actions();
		$oMain = $oActions->getMainAccountFromToken();
		$sLinked = $this->normalize((string) $this->jsonParam('email', ''));
		foreach ($oActions->GetAccounts($oMain) as $sEmail => $aAccount) {
			if ($this->normalize((string) $sEmail) === $sLinked) {
				// Only used to name it in the auth log; creating it does not connect anywhere.
				$oLinked = AdditionalAccount::NewInstanceFromTokenArray($oActions, $aAccount);
				return [$this->normalize($oMain->Email()), $sLinked, $oLinked];
			}
		}
		throw new ClientException(Notifications::AccountDoesNotExist);
	}

	private function normalize(string $sEmail): string
	{
		return \strtolower(\SnappyMail\IDN::emailToAscii(\trim($sEmail)));
	}

	private function storage(): \RainLoop\Providers\Storage
	{
		return $this->Manager()->Actions()->StorageProvider();
	}

	private function refuse(string $sReason, string $sMessage): void
	{
		throw new ClientException(Notifications::AuthError, null, self::MARKER . ":{$sReason} - {$sMessage}");
	}
}
