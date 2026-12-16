<?php
/**
 * Sign in with an OpenID Connect provider (Pocket ID, Authelia, Authentik, Keycloak…), for mail servers that only take
 * a password.
 *
 * "Sign in with <provider>" under the usual form (which stays). Authorization code flow with PKCE and state, as a
 * confidential client; the person is the `sub` of the userinfo endpoint. The mail server only takes a password, so the
 * first time on a device the person gives the mailbox's address and password once: they are checked with the usual
 * sign-in (LoginProcess) and kept encrypted for THAT device:
 *
 *   - each device has a random 32-byte key of its own, in an HttpOnly cookie (400 days, renewed at each sign-in);
 *   - its copy is XChaCha20-Poly1305 with a key derived (HKDF) from that device key, with the server's secret as salt,
 *     the identity and the device id as additional data;
 *   - so neither the server (its data and its secret) nor a stolen cookie alone opens a copy.
 *
 * Then the provider is enough on that device: the credentials go through SnappyMail's one-time SSO hash, with signMe.
 * Another device gives the password once or, if the person turned it on (Settings → Sign-in, off by default), shows a
 * QR code that a linked phone scans: the new device's key travels in the QR (after the #, never sent to the server
 * by the new device), the phone sends it with its own, and the server makes the new copy at once and forgets both.
 * Nothing secret waits on the server meanwhile. Settings → Sign-in lists the devices and removes one or all.
 *
 * Settings: the plugin's configuration (admin panel), or another plugin through the hook below.
 *
 * Hooks it runs (for other plugins; nothing needs them):
 *   login-oidc.settings        (array &$aSettings)            fill or change the settings (e.g. from the environment)
 *   login-oidc.signed-in       (string $sEmail, array $aId)   someone came in with this identity (iss, sub, email, name)
 *   login-oidc.link-error      (\Throwable $oError, ?array &$aField)   the mailbox refused: another plugin may ask for
 *                              one more field on the link page: ['name' => …, 'label' => …, 'error' => …]
 * Hook it listens to:
 *   login-oidc.mailbox-changed (string $sOldEmail, string $sNewEmail, \SnappyMail\SensitiveString $oPassword)
 *                              another plugin makes a different mailbox the one an identity opens (e.g. it changes the
 *                              main account): the device doing it is linked to the new one at once, without asking;
 *                              the others give the password (or a QR code) at their next sign-in
 */
class LoginOidcPlugin extends \RainLoop\Plugins\AbstractPlugin
{
	const
		NAME     = 'Login OpenID Connect',
		AUTHOR   = 'Filippo Giuliani',
		VERSION  = '1.1',
		RELEASE  = '2026-12-16',
		REQUIRED = '3.0.1',
		CATEGORY = 'Login',
		LICENSE  = 'MIT',
		DESCRIPTION = 'Sign in with an OpenID Connect provider; the mailbox password is kept encrypted per device.';

	const STATE_TTL = 600;
	const PAIR_TTL = 300;            // a new device's QR code: 5 minutes
	const LINK_TRIES = 5;            // wrong passwords on one link page: then the provider again
	const LINK_DELAY = 3;            // seconds an answer to a wrong one waits (as the usual sign-in)
	const DEVICE_COOKIE = 'oidc_device';
	const DEVICE_DAYS = 400;         // the longest browsers keep a cookie
	const TOKEN_EARLY = 60;          // the provider's token renewed a minute before it ends (a quarter of short ones)

	private static ?array $aSettings = null;

	public function Init(): void
	{
		$this->UseLangs(true);
		$this->addJs('js/LoginOidc.js');
		$this->addCss('style.css');
		$this->addTemplate('templates/LoginOidcSettingsTab.html');
		$this->addHook('filter.app-data', 'FilterAppData');
		$this->addHook('filter.http-paths', 'HttpPaths');
		$this->addHook('login-oidc.mailbox-changed', 'MailboxChanged');
		// mode A: mail servers that take the provider's token (OAUTHBEARER / XOAUTH2) instead of a password
		$this->addHook('imap.before-login', 'TokenLogin');
		$this->addHook('smtp.before-login', 'TokenLogin');
		$this->addHook('sieve.before-login', 'TokenLogin');
		$this->addHook('filter.account', 'FilterAccount');
		$this->addPartHook('LoginOidc', 'Start');
		$this->addPartHook('LoginOidcCallback', 'Callback');
		$this->addPartHook('LoginOidcLink', 'Link');
		$this->addPartHook('LoginOidcPair', 'Pair');
		$this->addPartHook('LoginOidcWait', 'Wait');
		$this->addJsonHook('LoginOidcStatus', 'JsonStatus');
		$this->addJsonHook('LoginOidcUnlink', 'JsonUnlink');
		$this->addJsonHook('LoginOidcForgetDevice', 'JsonForgetDevice');
		$this->addJsonHook('LoginOidcPairInfo', 'JsonPairInfo');
		$this->addJsonHook('LoginOidcPairConfirm', 'JsonPairConfirm');
		$this->addJsonHook('LoginOidcSetPairing', 'JsonSetPairing');
	}

	protected function configMapping(): array
	{
		$P = fn($n) => \RainLoop\Plugins\Property::NewInstance($n);
		$T = \RainLoop\Enumerations\PluginPropertyType::class;
		$fGroup = function (string $sLabel, array $aItems) {
			$oGroup = new \RainLoop\Plugins\PropertyCollection($sLabel);
			$oGroup->exchangeArray($aItems);
			return $oGroup;
		};
		// Not settings(): this runs before the plugin has its configuration. The address as this page was reached
		$oHttp = \MailSo\Base\Http::SingletonInstance();
		$sHere = $oHttp->GetHost(true) ? ($oHttp->IsSecure() ? 'https://' : 'http://') . $oHttp->GetHost(true)
			. \rtrim(\preg_replace('/(index\.php)?[?#].*$/', '', (string) ($_SERVER['REQUEST_URI'] ?? '/')), '/') . '/' : '';
		$sCallback = 'the webmail address (below) followed by ?LoginOidcCallback' . ($sHere ? ", e.g. {$sHere}?LoginOidcCallback" : '');
		$bEnvSecret = '' !== \trim((string) \getenv('LOGIN_OIDC_SECRET'));
		return array(
			$fGroup('1. At the provider', array(
				$P('issuer')->SetLabel('Provider address (issuer)')->SetType($T::URL)->SetPlaceholder('https://id.example.com')
					->SetDescription('The address of the OpenID Connect provider, as in its discovery document (…/.well-known/openid-configuration). Pocket ID: its own address. Keycloak: https://…/realms/<realm>.'),
				$P('client_id')->SetLabel('Client ID')->SetType($T::STRING)
					->SetDescription("Make a new client at the provider for this webmail: confidential (with a secret), scopes openid email profile (and offline_access for the sign-in with the token, below). Its callback / redirect URI: {$sCallback}."),
				$P('client_secret')->SetLabel('Client secret')->SetType($T::PASSWORD)->SetEncrypted()
					->SetDescription('The secret the provider gave for that client.'),
				$P('provider')->SetLabel('Button text')->SetType($T::STRING)->SetDefaultValue('OpenID Connect')
					->SetDescription('The provider\'s name, under the sign-in form: "Sign in with …" (e.g. Pocket ID).'),
				$P('no_query')->SetLabel('Query workaround')->SetType($T::BOOL)
					->SetDescription('Microsoft and Authentik disallow query parameters. This will try to use rewrite engine')
			)),
			$fGroup('2. This webmail', array(
				$P('public_url')->SetLabel('Webmail address')->SetType($T::URL)->SetPlaceholder('https://mail.example.com/')
					->SetDescription('The address people open, ending with /. Empty: taken from each request, which is fine unless a reverse proxy changes the host or https. The callback above follows it.'),
				$P('secret')->SetLabel('Server secret')->SetType($T::PASSWORD)
					->SetDescription($bEnvSecret
						? 'Set by the environment variable LOGIN_OIDC_SECRET: leave this empty.'
						: 'Required: at least 32 random characters (openssl rand -hex 32). Better: leave this empty and set the environment variable LOGIN_OIDC_SECRET instead, so a copy of the data folder alone does not have it. Without it the sign-in button does not show.')
			)),
			$fGroup('3. Opening the mailbox', array(
				$P('token_domains')->SetLabel('Sign in with the token for these domains')->SetType($T::STRING)
					->SetPlaceholder('example.com example.org')
					->SetDescription('Only when the mail server checks the provider\'s token itself (your own Dovecot or Stalwart with OAUTHBEARER against this provider, see the README): then no password at all. Space separated, * for all. Empty (e.g. a hosting provider\'s mail server): each person gives the mailbox password once per device. No additional accounts for these domains.'),
				$P('mailbox_claim')->SetLabel('Mailbox claim')->SetType($T::STRING)->SetPlaceholder('email')
					->SetDescription('Empty when people\'s email at the provider is their mailbox. Otherwise the name of a claim with the mailbox address, set per person at the provider (Pocket ID: a custom claim, e.g. mailbox). With the token, the mail server must read the same claim (Dovecot: username_attribute). Someone without it: their email.')
			))
		);
	}

	// ---------- settings ----------

	private function settings(): array
	{
		if (null === self::$aSettings) {
			$oConfig = $this->Config();
			$aSettings = array(
				'issuer' => \trim((string) $oConfig->Get('plugin', 'issuer', '')),
				'client_id' => \trim((string) $oConfig->Get('plugin', 'client_id', '')),
				'client_secret' => \trim((string) $oConfig->getDecrypted('plugin', 'client_secret', '')),
				'provider' => \trim((string) $oConfig->Get('plugin', 'provider', '')) ?: 'OpenID Connect',
				'no_query' => !empty($oConfig->Get('plugin', 'no_query', '')),
				'public_url' => \trim((string) $oConfig->Get('plugin', 'public_url', '')),
				'secret' => \trim((string) \getenv('LOGIN_OIDC_SECRET')) ?: \trim((string) $oConfig->Get('plugin', 'secret', '')),
				'token_domains' => \strtolower(\trim((string) $oConfig->Get('plugin', 'token_domains', ''))),
				'mailbox_claim' => \trim((string) $oConfig->Get('plugin', 'mailbox_claim', '')),
				'redirect_uri' => ''
			);
			$this->Manager()->RunHook('login-oidc.settings', array(&$aSettings));
			if ('' === $aSettings['public_url']) {
				$oHttp = \MailSo\Base\Http::SingletonInstance();
				$aSettings['public_url'] = ($oHttp->IsSecure() ? 'https://' : 'http://') . $oHttp->GetHost(true)
					. \preg_replace('/[?#].*$/', '', (string) ($_SERVER['REQUEST_URI'] ?? '/'));
			}
			$aSettings['public_url'] = \rtrim($aSettings['public_url'], '/') . '/';
			$aSettings['redirect_uri'] = $aSettings['redirect_uri'] ?:
				($aSettings['public_url'] . ($aSettings['no_query'] ? '' : '?') . 'LoginOidcCallback');
			self::$aSettings = $aSettings;
		}
		return self::$aSettings;
	}

	private function configured(): bool
	{
		$a = $this->settings();
		return $a['issuer'] && $a['client_id'] && $a['client_secret'] && 32 <= \strlen($a['secret']);
	}

	public function FilterAppData($bAdmin, &$aResult): void
	{
		if (!$bAdmin && \is_array($aResult)) {
			$aResult['LoginOidc'] = $this->configured() ? $this->settings()['provider'] : '';
			$oMain = $this->configured() ? \RainLoop\Api::Actions()->getMainAccountFromToken(false) : null;
			if ($oMain && $this->tokenMode($oMain->Email()) && isset($aResult['Capa'])) {
				$aResult['Capa']['AdditionalAccounts'] = false;
			}
		}
	}

	/**
	 * Before SnappyMail's Sec-Fetch check: the provider's redirect back (and a link to the way in from another site)
	 * are page loads another site starts. Only those two, and only as page loads; the callback has its own checks
	 * (the state cookie, PKCE). Some providers write the return address "?LoginOidcCallback=&code=…".
	 */
	public function HttpPaths(array &$aPaths): void
	{
		if (!empty($_SERVER['PATH_INFO'])) {
			if (\str_ends_with($_SERVER['PATH_INFO'], 'LoginOidcCallback')) {
				\array_unshift($aPaths, 'LoginOidcCallback');
			} else if (\str_ends_with($_SERVER['PATH_INFO'], 'LoginOidc')) {
				\array_unshift($aPaths, 'LoginOidc');
			}
		}

		if (empty($aPaths[0])) {
			return;
		}
		$sName = \rtrim($aPaths[0], '=');
		if (\in_array($sName, array('LoginOidc', 'LoginOidcCallback'), true)) {
			$aPaths[0] = $sName;
			$oConfig = \RainLoop\Api::Config();
			$oConfig->Set('security', 'secfetch_allow',
				\trim($oConfig->Get('security', 'secfetch_allow', '') . ';mode=navigate,dest=document', ';'));
		}
	}

	// ---------- storage: one file per identity, one encrypted copy per device ----------

	private static function dir(): string
	{
		$sDir = APP_PRIVATE_DATA . 'login-oidc/';
		\is_dir($sDir) || \mkdir($sDir, 0700, true);
		return $sDir;
	}

	private static function file(string $sSub): string
	{
		return self::dir() . \hash('sha256', 'login-oidc|' . $sSub) . '.json';
	}

	/** The server's half of every key */
	private function key(): string
	{
		return \hash_hkdf('sha256', $this->settings()['secret'], SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES, 'login-oidc-v1');
	}

	private static function owner(string $sEmail): string
	{
		return \hash('sha256', 'owner|' . \strtolower(\trim($sEmail)));
	}

	private static function b64url(string $s): string
	{
		return \rtrim(\strtr(\base64_encode($s), '+/', '-_'), '=');
	}

	/** This browser's device key from its cookie: ['id' => …, 'key' => 32 bytes], or null */
	private static function device(): ?array
	{
		$sCookie = (string) ($_COOKIE[self::DEVICE_COOKIE] ?? '');
		if (!\preg_match('/^([A-Za-z0-9_-]{22})\.([A-Za-z0-9_-]{43})$/D', $sCookie, $m)) {
			return null;
		}
		$sKey = \base64_decode(\strtr($m[2], '-_', '+/') . '=');
		return 32 === \strlen($sKey) ? array('id' => $m[1], 'key' => $sKey) : null;
	}

	private function newDevice(): array
	{
		$aDevice = array('id' => self::b64url(\random_bytes(16)), 'key' => \random_bytes(32));
		$this->giveDevice($aDevice);
		return $aDevice;
	}

	/** The cookie (again: each sign-in starts its 400 days again) */
	private function giveDevice(array $aDevice): void
	{
		\setcookie(self::DEVICE_COOKIE, $aDevice['id'] . '.' . self::b64url($aDevice['key']), array(
			'expires' => \time() + self::DEVICE_DAYS * 86400, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
			'secure' => \str_starts_with($this->settings()['public_url'], 'https:')));
	}

	/** The key of one device's copy: its cookie AND the server's secret (either alone opens nothing) */
	private function deviceKey(array $aDevice): string
	{
		return \hash_hkdf('sha256', $aDevice['key'], SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES,
			'login-oidc-device|' . $aDevice['id'], $this->key());
	}

	/** "Chrome · Android", "Safari · iPhone"…: to tell the devices apart */
	private static function deviceName(): string
	{
		$sUa = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
		$sOs = \preg_match('/iPhone/', $sUa) ? 'iPhone' : (\preg_match('/iPad/', $sUa) ? 'iPad' : (\preg_match('/Android/', $sUa) ? 'Android'
			: (\preg_match('/Windows/', $sUa) ? 'Windows' : (\preg_match('/Mac OS X|Macintosh/', $sUa) ? 'Mac' : (\preg_match('/Linux/', $sUa) ? 'Linux' : '')))));
		$sBrowser = \preg_match('/Edg\//', $sUa) ? 'Edge' : (\preg_match('/Firefox\//', $sUa) ? 'Firefox'
			: (\preg_match('/Chrome\//', $sUa) ? 'Chrome' : (\preg_match('/Safari\//', $sUa) ? 'Safari' : '')));
		return \trim($sBrowser . ($sBrowser && $sOs ? ' · ' : '') . $sOs) ?: '?';
	}

	private static function readStored(string $sSub): ?array
	{
		$aStored = \is_readable(self::file($sSub)) ? \json_decode((string) \file_get_contents(self::file($sSub)), true) : null;
		return \is_array($aStored) ? $aStored : null;
	}

	private static function writeStored(string $sSub, array $aStored): bool
	{
		$sFile = self::file($sSub);
		if (empty($aStored['devices'])) {
			return !\is_file($sFile) || \unlink($sFile);
		}
		$bOk = false !== \file_put_contents($sFile . '.tmp', \json_encode($aStored), LOCK_EX);
		return $bOk && \chmod($sFile . '.tmp', 0600) && \rename($sFile . '.tmp', $sFile);
	}

	/** The link of this identity with one more device (or this device again), for this mailbox */
	private function save(string $sSub, string $sEmail, string $sPassword, array $aDevice, ?string $sName = null, ?array $aToken = null): bool
	{
		$aStored = self::readStored($sSub);
		// another mailbox than the one the other devices open: a new link, the other devices go
		if (!$aStored || !\hash_equals((string) ($aStored['owner'] ?? ''), self::owner($sEmail))) {
			// the identity itself, sealed with the server's key: to move the link when another mailbox takes its place
			$sSubNonce = \random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
			$aStored = array('v' => 1, 'devices' => array(), 'owner' => self::owner($sEmail),
				'sub' => \base64_encode($sSubNonce . \sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($sSub, 'login-oidc-sub', $sSubNonce, $this->key())));
		}
		$aStored['email'] = $sEmail;        // the address (not a secret): to ask its devices for a new one
		$sNonce = \random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
		$sPlain = \json_encode(array('email' => $sEmail, 'password' => $sPassword) + ($aToken ? array('token' => $aToken) : array()));
		$sCipher = \sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($sPlain, 'login-oidc|' . $sSub . '|' . $aDevice['id'],
			$sNonce, $this->deviceKey($aDevice));
		\sodium_memzero($sPlain);
		$aOld = $aStored['devices'][$aDevice['id']] ?? array();
		$aStored['devices'][$aDevice['id']] = array('nonce' => \base64_encode($sNonce), 'data' => \base64_encode($sCipher),
			'name' => $sName ?? self::deviceName(), 'at' => $aOld['at'] ?? \time(), 'last' => \time());
		$aStored['at'] = \time();
		return self::writeStored($sSub, $aStored);
	}

	/** What this device's copy opens: ['email' => …, 'password' => …], or null */
	private function openDevice(string $sSub, array $aStored, ?array $aDevice): ?array
	{
		$aEntry = $aDevice ? ($aStored['devices'][$aDevice['id']] ?? null) : null;
		if (!$aEntry) {
			return null;
		}
		$sPlain = \sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(\base64_decode((string) $aEntry['data']),
			'login-oidc|' . $sSub . '|' . $aDevice['id'], \base64_decode((string) $aEntry['nonce']), $this->deviceKey($aDevice));
		$aData = false === $sPlain ? null : \json_decode($sPlain, true);
		return \is_array($aData) && !empty($aData['email']) && isset($aData['password']) ? $aData : null;
	}

	/** This mailbox's links: [file => [sub or null, stored]] */
	private function linksOf(string $sEmail): array
	{
		$n = \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
		$aOut = array();
		foreach (\glob(self::dir() . '*.json') ?: array() as $sFile) {
			$aStored = \json_decode((string) \file_get_contents($sFile), true);
			if (!\is_array($aStored) || !\hash_equals((string) ($aStored['owner'] ?? ''), self::owner($sEmail))) {
				continue;
			}
			$sRaw = \base64_decode((string) ($aStored['sub'] ?? ''));
			$sSub = \strlen($sRaw) > $n
				? \sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(\substr($sRaw, $n), 'login-oidc-sub', \substr($sRaw, 0, $n), $this->key())
				: false;
			$aOut[$sFile] = array(false !== $sSub && self::file($sSub) === $sFile ? $sSub : null, $aStored);
		}
		return $aOut;
	}

	// ---------- OpenID Connect ----------

	private function http(string $sMethod, string $sUrl, ?string $sBody = null, array $aHeaders = array()): ?array
	{
		$oRequest = \SnappyMail\HTTP\Request::factory();
		$oRequest->timeout = 15;
		$oRequest->block_private_ips = false;           // the provider may well be on the same network
		$oRequest->verify_peer = true;
		$oResponse = $oRequest->doRequest($sMethod, $sUrl, $sBody, \array_merge(array('Accept: application/json'), $aHeaders));
		if (!$oResponse || 200 > $oResponse->status || 300 <= $oResponse->status) {
			\SnappyMail\Log::warning('LoginOidc', "{$sMethod} {$sUrl} → " . ($oResponse ? $oResponse->status : 'no answer'));
			return null;
		}
		$aData = \json_decode((string) $oResponse->body, true);
		return \is_array($aData) ? $aData : null;
	}

	private function discovery(): ?array
	{
		$oCacher = \RainLoop\Api::Actions()->Cacher();
		$sKey = 'login-oidc/discovery/' . \sha1($this->settings()['issuer']);
		$sCached = $oCacher->Get($sKey);
		if ($sCached && ($aData = \json_decode($sCached, true))) {
			return $aData;
		}
		$aData = $this->http('GET', \rtrim($this->settings()['issuer'], '/') . '/.well-known/openid-configuration');
		if ($aData && !empty($aData['authorization_endpoint']) && !empty($aData['token_endpoint']) && !empty($aData['userinfo_endpoint'])) {
			$oCacher->Set($sKey, \json_encode($aData));
			return $aData;
		}
		return null;
	}

	private function stateCookie(): array
	{
		return array('expires' => \time() + self::STATE_TTL, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
			'secure' => \str_starts_with($this->settings()['public_url'], 'https:'));
	}

	/** ?LoginOidc: off to the provider */
	public function Start(): bool
	{
		if (!$this->configured() || !($aDiscovery = $this->discovery())) {
			return $this->page($this->t('PAGE_UNAVAILABLE'), '<p>' . $this->t('PAGE_UNAVAILABLE_TEXT') . '</p>');
		}
		$sState = self::b64url(\random_bytes(24));
		$sVerifier = self::b64url(\random_bytes(48));
		\RainLoop\Api::Actions()->Cacher()->Set('login-oidc/state/' . $sState, \json_encode(array('verifier' => $sVerifier, 'time' => \time())));
		\setcookie('oidc_state', $sState, $this->stateCookie());
		\header('Location: ' . $aDiscovery['authorization_endpoint'] . '?' . \http_build_query(array(
			'response_type' => 'code',
			'client_id' => $this->settings()['client_id'],
			'redirect_uri' => $this->settings()['redirect_uri'],
			// a token that renews the hour-long one (mode A); providers that give it anyway ignore the scope
			'scope' => 'openid email profile' . ($this->settings()['token_domains'] ? ' offline_access' : ''),
			'state' => $sState,
			'code_challenge' => self::b64url(\hash('sha256', $sVerifier, true)),
			'code_challenge_method' => 'S256'
		)));
		return true;
	}

	/** ?LoginOidcCallback&code=…&state=…: who it is; in at once if this device is linked, else the form */
	public function Callback(): bool
	{
		$sState = (string) ($_GET['state'] ?? '');
		$oCacher = \RainLoop\Api::Actions()->Cacher();
		$sSaved = $sState ? $oCacher->Get('login-oidc/state/' . $sState, true) : null;
		$aSaved = $sSaved ? \json_decode($sSaved, true) : null;
		\setcookie('oidc_state', '', array('expires' => 1) + $this->stateCookie());
		if (!$aSaved || !\hash_equals((string) ($_COOKIE['oidc_state'] ?? ''), $sState) || \time() - $aSaved['time'] > self::STATE_TTL) {
			return $this->page($this->t('PAGE_EXPIRED'), '<p>' . $this->t('PAGE_EXPIRED_TEXT') . '</p>' . $this->again());
		}
		if (!empty($_GET['error']) || empty($_GET['code']) || !($aDiscovery = $this->discovery())) {
			return $this->page($this->t('PAGE_FAILED'), '<p>' . $this->t('PAGE_NOT_CONFIRMED') . '</p><p><a class="btn" href="./">' . $this->t('BACK_TO_SIGN_IN') . '</a></p>');
		}
		$aToken = $this->http('POST', $aDiscovery['token_endpoint'], \http_build_query(array(
			'grant_type' => 'authorization_code',
			'code' => (string) $_GET['code'],
			'redirect_uri' => $this->settings()['redirect_uri'],
			'client_id' => $this->settings()['client_id'],
			'client_secret' => $this->settings()['client_secret'],
			'code_verifier' => $aSaved['verifier']
		)), array('Content-Type: application/x-www-form-urlencoded'));
		$aUser = !empty($aToken['access_token'])
			? $this->http('GET', $aDiscovery['userinfo_endpoint'], null, array('Authorization: Bearer ' . $aToken['access_token']))
			: null;
		$sSub = (string) ($aUser['sub'] ?? '');
		if ('' === $sSub) {
			return $this->page($this->t('PAGE_FAILED'), '<p>' . $this->t('PAGE_NO_IDENTITY') . '</p><p><a class="btn" href="./">' . $this->t('BACK_TO_SIGN_IN') . '</a></p>');
		}
		$aIdentity = array('iss' => (string) ($aDiscovery['issuer'] ?? \rtrim($this->settings()['issuer'], '/')), 'sub' => $sSub,
			'email' => (string) ($aUser['email'] ?? ''), 'email_verified' => !empty($aUser['email_verified']),
			'name' => (string) ($aUser['name'] ?? ''));
		$sMailbox = $this->mailboxOf($aUser);

		// mode A: the mail server takes the provider's token; nothing to ask, on any device
		if ($sMailbox && $this->tokenMode($sMailbox)) {
			if (empty($aToken['refresh_token'])) {
				\SnappyMail\Log::warning('LoginOidc', 'no refresh token from the provider: mode A needs one (offline_access)');
				return $this->page($this->t('PAGE_FAILED'), '<p>' . $this->t('PAGE_NO_REFRESH') . '</p><p><a class="btn" href="./">' . $this->t('BACK_TO_SIGN_IN') . '</a></p>');
			}
			$aDevice = self::device() ?: $this->newDevice();
			$this->giveDevice($aDevice);
			$this->save($sSub, $sMailbox, $this->accountSecret($sSub), $aDevice, null, self::tokenOf($aToken));
			$this->Manager()->RunHook('login-oidc.signed-in', array($sMailbox, $aIdentity));
			return $this->enter($sMailbox, $this->accountSecret($sSub));
		}

		$aDevice = self::device();
		$aStored = self::readStored($sSub);
		$aLinked = $aStored ? $this->openDevice($sSub, $aStored, $aDevice) : null;
		$bStale = $aLinked && $this->passwordRefused($aLinked['email'], $aLinked['password']);
		if ($aLinked && !$bStale) {
			$aStored['devices'][$aDevice['id']]['last'] = \time();
			self::writeStored($sSub, $aStored);
			$this->giveDevice($aDevice);
			$this->Manager()->RunHook('login-oidc.signed-in', array($aLinked['email'], $aIdentity));
			return $this->enter($aLinked['email'], $aLinked['password']);
		}
		// Not linked, or not on this device yet: the form, with a one-time ticket that stands for this identity
		$sTicket = self::b64url(\random_bytes(24));
		$oCacher->Set('login-oidc/ticket/' . $sTicket, \json_encode(array('sub' => $sSub, 'identity' => $aIdentity, 'time' => \time(), 'stale' => $bStale)));
		if ($bStale) {
			// the mailbox password was changed at the provider: the new one, kept again for this device
			return $this->linkForm($sTicket, $aLinked['email'], $aIdentity['name'], '', null, true, false, true);
		}
		return $this->linkForm($sTicket, $sMailbox, $aIdentity['name'], '', null, $aStored && !empty($aStored['devices']),
			$aStored && !empty($aStored['devices']) && !empty($aStored['pairing']));
	}

	/** POST ?LoginOidcLink: check the mailbox with the usual sign-in, keep it encrypted for this device, sign in */
	public function Link(): bool
	{
		$oCacher = \RainLoop\Api::Actions()->Cacher();
		$sTicket = (string) ($_POST['ticket'] ?? '');
		$sSaved = $sTicket ? $oCacher->Get('login-oidc/ticket/' . $sTicket) : null;
		$aSaved = $sSaved ? \json_decode($sSaved, true) : null;
		if (!$aSaved || \time() - $aSaved['time'] > self::STATE_TTL) {
			return $this->page($this->t('PAGE_TIMEOUT'), '<p>' . $this->t('PAGE_TIMEOUT_TEXT') . '</p>' . $this->again());
		}
		$sEmail = \trim((string) ($_POST['email'] ?? ''));
		$sPassword = (string) ($_POST['password'] ?? '');
		$aStoredNow = self::readStored($aSaved['sub']);
		$bNewDevice = (bool) $aStoredNow;
		$bPairing = $bNewDevice && empty($aSaved['stale']) && !empty($aStoredNow['pairing']);
		try {
			$oAccount = \RainLoop\Api::Actions()->LoginProcess($sEmail, new \SnappyMail\SensitiveString($sPassword));
			\RainLoop\Api::Actions()->SetSignMeToken($oAccount);
		} catch (\Throwable $oException) {
			$oPrevious = $oException->getPrevious();
			\SnappyMail\Log::warning('LoginOidc', 'linking ' . $sEmail . ' failed: ' . \get_class($oException) . ' '
				. $oException->getCode() . ' ' . $oException->getMessage() . ($oPrevious ? ' <- ' . $oPrevious->getMessage() : ''));
			// another plugin (two-step verification…) may need one more field on this page
			$aField = null;
			$this->Manager()->RunHook('login-oidc.link-error', array($oException, &$aField));
			if (empty($aField['quiet'])) {
				// a wrong password: wait, as the usual sign-in does, and only a few tries on this page
				$fWait = self::LINK_DELAY - (\microtime(true) - $_SERVER['REQUEST_TIME_FLOAT']);
				0 < $fWait && \usleep((int) ($fWait * 1000000));
				$aSaved['tries'] = (int) ($aSaved['tries'] ?? 0) + 1;
				if (self::LINK_TRIES <= $aSaved['tries']) {
					$oCacher->Delete('login-oidc/ticket/' . $sTicket);
					return $this->page($this->t('LINK_TOO_MANY'), '<p>' . $this->t('LINK_TOO_MANY_TEXT') . '</p>' . $this->again());
				}
				$oCacher->Set('login-oidc/ticket/' . $sTicket, \json_encode($aSaved));
			}
			if ($aField) {
				return $this->linkForm($sTicket, $sEmail, '', (string) ($aField['error'] ?? ''), $aField, $bNewDevice, $bPairing, !empty($aSaved['stale']));
			}
			switch ($oException instanceof \RainLoop\Exceptions\ClientException ? $oException->getCode() : 0) {
				case \RainLoop\Notifications::ConnectionError:
				case \RainLoop\Notifications::MailServerError:
					$sError = 'LINK_NO_SERVER'; break;
				case \RainLoop\Notifications::DomainNotAllowed:
				case \RainLoop\Notifications::AccountNotAllowed:
					$sError = 'LINK_DOMAIN'; break;
				case \RainLoop\Notifications::AuthError:
					// a refused password comes as LoginBadCredentialsException, anything else is a server problem
					$sError = $oPrevious && !($oPrevious instanceof \MailSo\Imap\Exceptions\LoginBadCredentialsException)
						? 'LINK_NO_SERVER' : 'LINK_WRONG'; break;
				default:
					$sError = 'LINK_FAILED';
			}
			return $this->linkForm($sTicket, $sEmail, '', $this->t($sError), null, $bNewDevice, $bPairing, !empty($aSaved['stale']));
		}
		$oCacher->Delete('login-oidc/ticket/' . $sTicket);
		$aDevice = self::device() ?: $this->newDevice();
		$this->giveDevice($aDevice);
		$this->save($aSaved['sub'], $sEmail, $sPassword, $aDevice) || \SnappyMail\Log::error('LoginOidc', 'cannot write the link');
		$this->Manager()->RunHook('login-oidc.signed-in', array($sEmail, $aSaved['identity'] ?? array('sub' => $aSaved['sub'])));
		\header('Location: ./');
		return true;
	}

	/**
	 * The copy kept for this device no longer opens the mailbox (its password was changed at the provider)?
	 * Only a refused password counts: a server that does not answer leaves the usual path, which says so.
	 * As an additional account: no session and no sign-in hooks, only the IMAP login.
	 */
	private function passwordRefused(string $sEmail, string $sPassword): bool
	{
		try {
			\RainLoop\Api::Actions()->LoginProcess($sEmail, new \SnappyMail\SensitiveString($sPassword), false);
			return false;
		} catch (\Throwable $oException) {
			$bRefused = $oException instanceof \RainLoop\Exceptions\ClientException
				&& \RainLoop\Notifications::AuthError === $oException->getCode()
				&& $oException->getPrevious() instanceof \MailSo\Imap\Exceptions\LoginBadCredentialsException;
			$bRefused && \SnappyMail\Log::notice('LoginOidc', 'the copy kept for this device of ' . $sEmail . ' is refused: password changed?');
			return $bRefused;
		}
	}

	/** The person's mailbox address: the claim set in "mailbox_claim" (set by the provider's admin), else their email.
	 *  The identity keeps the email: other plugins (login-oidc.signed-in) know the person by it */
	private function mailboxOf(array $aUser): string
	{
		$sClaim = $this->settings()['mailbox_claim'];
		$sMailbox = ('' !== $sClaim && 'email' !== $sClaim && \is_string($aUser[$sClaim] ?? null)) ? \trim($aUser[$sClaim]) : '';
		return \str_contains($sMailbox, '@') ? $sMailbox : (string) ($aUser['email'] ?? '');
	}

	// ---------- mode A: the provider's token as the mailbox's credential ----------

	private function tokenMode(string $sEmail): bool
	{
		$sDomains = $this->settings()['token_domains'];
		$sDomain = \strtolower((string) \substr((string) \strrchr(\trim($sEmail), '@'), 1));
		return '' !== $sDomains && '' !== $sDomain
			&& ('*' === $sDomains || \in_array($sDomain, \preg_split('/[\s,]+/', $sDomains, -1, PREG_SPLIT_NO_EMPTY), true));
	}

	/**
	 * What SnappyMail keeps as the mailbox's "password" in mode A. Never sent to the mail server (the token goes),
	 * the same on every device, so what SnappyMail encrypts with it (contacts' sync password, PGP backups) opens
	 * anywhere. No additional accounts in mode A (FilterAccount): their passwords would rest on it.
	 */
	private function accountSecret(string $sSub): string
	{
		return \bin2hex(\hash_hkdf('sha256', $this->settings()['secret'], 32, 'login-oidc-token-account|' . $sSub));
	}

	private static function tokenOf(array $aResponse, array $aOld = array()): array
	{
		return array(
			'access' => (string) $aResponse['access_token'],
			// some providers turn the refresh token over at each use, others keep it
			'refresh' => (string) ($aResponse['refresh_token'] ?? ($aOld['refresh'] ?? '')),
			'expires' => \time() + ($iLife = \max(20, (int) ($aResponse['expires_in'] ?? 3600))),
			'early' => \min(self::TOKEN_EARLY, \intdiv($iLife, 4))
		);
	}

	/** This device's token for this mailbox (renewed when it is about to end), or null */
	private function deviceToken(string $sEmail): ?string
	{
		static $aCache = array();
		$sKey = \strtolower($sEmail);
		if (isset($aCache[$sKey])) {
			return $aCache[$sKey];
		}
		$aDevice = self::device();
		if (!$aDevice) {
			return null;
		}
		foreach ($this->linksOf($sEmail) as [$sSub, $aStored]) {
			$aOpen = $sSub ? $this->openDevice($sSub, $aStored, $aDevice) : null;
			if (!$aOpen || empty($aOpen['token']['refresh'])) {
				continue;
			}
			$aToken = $aOpen['token'];
			if ((int) $aToken['expires'] - (int) ($aToken['early'] ?? self::TOKEN_EARLY) <= \time()) {
				$aDiscovery = $this->discovery();
				$aNew = $aDiscovery ? $this->http('POST', $aDiscovery['token_endpoint'], \http_build_query(array(
					'grant_type' => 'refresh_token',
					'refresh_token' => $aToken['refresh'],
					'client_id' => $this->settings()['client_id'],
					'client_secret' => $this->settings()['client_secret']
				)), array('Content-Type: application/x-www-form-urlencoded')) : null;
				if (empty($aNew['access_token'])) {
					// ended or taken back at the provider: the mailbox no longer opens; the provider's sign-in again
					\SnappyMail\Log::notice('LoginOidc', 'the token of ' . $sEmail . ' could not be renewed');
					return null;
				}
				$aToken = self::tokenOf($aNew, $aToken);
				$this->save($sSub, $aOpen['email'], $aOpen['password'], $aDevice, $aStored['devices'][$aDevice['id']]['name'] ?? null, $aToken);
			}
			return $aCache[$sKey] = $aToken['access'];
		}
		return null;
	}

	/** imap/smtp/sieve.before-login: a mailbox in mode A gives the token instead of the password */
	public function TokenLogin(\RainLoop\Model\Account $oAccount, \MailSo\Net\NetClient $oClient, \MailSo\Net\ConnectSettings $oSettings): void
	{
		if ($oAccount instanceof \RainLoop\Model\MainAccount && $this->configured() && $this->tokenMode($oAccount->Email())) {
			$sToken = $this->deviceToken($oAccount->Email());
			if ($sToken) {
				$oSettings->passphrase = new \SnappyMail\SensitiveString($sToken);
				$oSettings->SASLMechanisms = \array_values(\array_unique(\array_merge(array('OAUTHBEARER', 'XOAUTH2'), $oSettings->SASLMechanisms)));
			}
		}
	}

	/** Mode A: no additional accounts (their passwords would rest on accountSecret(), the server's key alone) */
	public function FilterAccount($oAccount): void
	{
		if ($oAccount instanceof \RainLoop\Model\AdditionalAccount && $this->configured()) {
			$oMain = \RainLoop\Api::Actions()->getMainAccountFromToken(false);
			if ($oMain && $this->tokenMode($oMain->Email())) {
				throw new \RainLoop\Exceptions\ClientException(\RainLoop\Notifications::AccountNotAllowed);
			}
		}
	}

	private function enter(string $sEmail, string $sPassword): bool
	{
		$sHash = \RainLoop\Api::CreateUserSsoHash($sEmail, $sPassword, array('signMe' => true));
		// Not a redirect: it would still belong to the page load the provider started, and SnappyMail rightly refuses
		// ?Sso from other sites. This page moves on by itself, so ?Sso is a load started by the webmail.
		$sUrl = \htmlspecialchars('./?Sso&hash=' . \rawurlencode((string) $sHash), ENT_QUOTES, 'UTF-8');
		\header('Content-Type: text/html; charset=utf-8');
		\header('Cache-Control: no-store');
		\header("Content-Security-Policy: default-src 'none'; base-uri 'none'; frame-ancestors 'none'");
		\header('Referrer-Policy: no-referrer');
		echo "<!doctype html><meta charset=\"utf-8\"><meta http-equiv=\"refresh\" content=\"0;url={$sUrl}\"><title>…</title>"
			. "<p style=\"font:15px system-ui;text-align:center;margin-top:30vh\"><a href=\"{$sUrl}\">→</a></p>";
		return true;
	}

	// ---------- a new device paired from a linked phone (a QR code; off unless the person turns it on) ----------

	private static function pairKey(string $sId): string
	{
		return 'login-oidc/pair/' . $sId;
	}

	/** POST ?LoginOidcPair (the new device's page): its key, and the QR code a linked phone scans */
	public function Pair(): bool
	{
		$oCacher = \RainLoop\Api::Actions()->Cacher();
		$sTicket = (string) ($_POST['ticket'] ?? '');
		$aSaved = $sTicket ? \json_decode((string) $oCacher->Get('login-oidc/ticket/' . $sTicket), true) : null;
		$aStored = $aSaved ? self::readStored($aSaved['sub']) : null;
		if (!$aSaved || \time() - $aSaved['time'] > self::STATE_TTL || !$aStored || empty($aStored['devices']) || empty($aStored['pairing'])) {
			return $this->page($this->t('PAGE_TIMEOUT'), '<p>' . $this->t('PAGE_TIMEOUT_TEXT') . '</p>' . $this->again());
		}
		$aDevice = self::device() ?: $this->newDevice();
		$sId = self::b64url(\random_bytes(18));
		// only who asks and from which device: nothing secret (the key is in this device's cookie and in its QR code)
		$oCacher->Set(self::pairKey($sId), \json_encode(array('sub' => $aSaved['sub'], 'identity' => $aSaved['identity'] ?? array(),
			'owner' => $aStored['owner'], 'device' => $aDevice['id'], 'name' => self::deviceName(), 'time' => \time())));
		return $this->pairPage($sId, $aDevice);
	}

	/** The QR code: <webmail>#login-oidc-pair=<id>.<this device's key>; the part after # never reaches a server */
	private function pairPage(string $sId, array $aDevice): bool
	{
		$sUrl = $this->settings()['public_url'] . '#login-oidc-pair=' . $sId . '.' . self::b64url($aDevice['key']);
		$oQr = \SnappyMail\QRCode::getMinimumQRCode($sUrl, \SnappyMail\QRCode::ERROR_CORRECT_LEVEL_M);
		$n = $oQr->getModuleCount();
		$sPath = '';
		for ($r = 0; $r < $n; ++$r) {
			for ($c = 0; $c < $n; ++$c) {
				$oQr->isDark($r, $c) && $sPath .= 'M' . ($c + 4) . ' ' . ($r + 4) . 'h1v1h-1z';
			}
		}
		$iSize = $n + 8;
		\header('Refresh: 3; url=./?LoginOidcWait&r=' . \rawurlencode($sId));
		return $this->page($this->t('PAIR_TITLE'), '<p>' . $this->t('PAIR_TEXT') . '</p>'
			. "<div class=\"qr\"><svg xmlns=\"http://www.w3.org/2000/svg\" viewBox=\"0 0 {$iSize} {$iSize}\" shape-rendering=\"crispEdges\">"
			. "<rect width=\"{$iSize}\" height=\"{$iSize}\" fill=\"#fff\"/><path d=\"{$sPath}\" fill=\"#000\"/></svg></div>"
			. '<p class="small">' . $this->t('PAIR_WAIT') . '</p>'
			. '<p class="small"><a href="./?LoginOidc">' . $this->t('PAIR_USE_PASSWORD') . '</a></p>');
	}

	/** GET ?LoginOidcWait&r=…: the new device (only it: its cookie) looks whether a linked phone made its copy */
	public function Wait(): bool
	{
		$oCacher = \RainLoop\Api::Actions()->Cacher();
		$sId = (string) ($_GET['r'] ?? '');
		$aPair = $sId ? \json_decode((string) $oCacher->Get(self::pairKey($sId)), true) : null;
		$aDevice = self::device();
		if (!\is_array($aPair) || !$aDevice || !\hash_equals($aPair['device'], $aDevice['id']) || \time() - $aPair['time'] > self::PAIR_TTL) {
			$sId && $oCacher->Delete(self::pairKey($sId));
			return $this->page($this->t('PAGE_TIMEOUT'), '<p>' . $this->t('PAIR_EXPIRED') . '</p>' . $this->again());
		}
		$aStored = self::readStored($aPair['sub']);
		$aLinked = $aStored ? $this->openDevice($aPair['sub'], $aStored, $aDevice) : null;
		if (!$aLinked) {
			return $this->pairPage($sId, $aDevice);           // not yet: the same QR code again (from the cookie)
		}
		$oCacher->Delete(self::pairKey($sId));
		$this->giveDevice($aDevice);
		$this->Manager()->RunHook('login-oidc.signed-in', array($aLinked['email'], $aPair['identity'] ?: array('sub' => $aPair['sub'])));
		return $this->enter($aLinked['email'], $aLinked['password']);
	}

	// ---------- the pages of the flow ----------

	private function again(): string
	{
		return '<p><a class="btn" href="./?LoginOidc">' . $this->t('SIGN_IN_WITH', array('PROVIDER' => $this->provider())) . '</a></p>';
	}

	private function provider(): string
	{
		return \htmlspecialchars($this->settings()['provider'], ENT_QUOTES, 'UTF-8');
	}

	private function linkForm(string $sTicket, string $sEmail, string $sName, string $sError, ?array $aField, bool $bNewDevice, bool $bPairing = false, bool $bStale = false): bool
	{
		$h = fn($s) => \htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
		return $this->page($this->t($bStale ? 'STALE_TITLE' : ($bNewDevice ? 'DEVICE_TITLE' : 'LINK_TITLE')),
			($sName ? '<p>' . $this->t('LINK_HELLO', array('NAME' => $h($sName))) . '</p>' : '')
			. '<p>' . $this->t($bStale ? 'STALE_TEXT' : ($bNewDevice ? 'DEVICE_TEXT' : 'LINK_TEXT'), array('PROVIDER' => $this->provider())) . '</p>'
			. ($sError ? '<p class="err">' . $h($sError) . '</p>' : '')
			. '<form method="post" action="./?LoginOidcLink">'
			. '<input type="hidden" name="ticket" value="' . $h($sTicket) . '">'
			. '<label>' . $this->t('EMAIL') . '<input name="email" type="email" required autocomplete="username" value="' . $h($sEmail) . '"></label>'
			. '<label>' . $this->t('MAILBOX_PASSWORD') . '<input name="password" type="password" required autocomplete="current-password" autofocus></label>'
			// asked by another plugin (two-step verification…)
			. ($aField ? '<label>' . $h($aField['label'] ?? '') . '<input name="' . $h($aField['name'] ?? 'code')
				. '" required autocomplete="one-time-code" inputmode="numeric"></label>' : '')
			. '<button type="submit">' . $this->t('LINK_AND_ENTER') . '</button>'
			. '</form>'
			// the person allows it (Settings → Sign-in): a linked phone scans this device's QR code, without the password
			. ($bPairing ? '<form method="post" action="./?LoginOidcPair"><input type="hidden" name="ticket" value="' . $h($sTicket) . '">'
				. '<button type="submit" class="secondary">' . $this->t('PAIR_BUTTON') . '</button></form>' : '')
			. '<p class="small"><a href="./">' . $this->t('CANCEL_USUAL') . '</a></p>');
	}

	private static function lang(): string
	{
		try {
			return \RainLoop\Api::Actions()->GetLanguage() ?: 'en';
		} catch (\Throwable $oException) {
			return 'en';
		}
	}

	/** A text of the plugin's own pages, from langs/<language>.json over langs/en.json; %KEY% filled from $aVars */
	private function t(string $sKey, array $aVars = array()): string
	{
		static $aTexts = null;
		if (null === $aTexts) {
			$fRead = fn($sLang) => (\json_decode((string) @\file_get_contents(__DIR__ . "/langs/{$sLang}.json"), true) ?: array())['LOGIN_OIDC'] ?? array();
			$sLang = \preg_replace('/[^a-zA-Z-]/', '', self::lang());
			$aTexts = \array_replace($fRead('en'), $fRead(\explode('-', $sLang)[0]), $fRead($sLang));
		}
		$sText = $aTexts[$sKey] ?? $sKey;
		foreach ($aVars as $sName => $sValue) {
			$sText = \str_replace('%' . $sName . '%', $sValue, $sText);
		}
		return $sText;
	}

	private function page(string $sTitle, string $sBody): bool
	{
		\header('Content-Type: text/html; charset=utf-8');
		\header('Cache-Control: no-store');
		\header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
		$sTitle = \htmlspecialchars($sTitle, ENT_QUOTES, 'UTF-8');
		$sLang = \htmlspecialchars(self::lang(), ENT_QUOTES, 'UTF-8');
		echo <<<HTML
<!doctype html><html lang="{$sLang}"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$sTitle}</title><style>
:root{color-scheme:light dark;--bg:light-dark(#f7f8fa,#111317);--surface:light-dark(#fff,#1a1d23);--ink:light-dark(#111827,#e8eaed);
--muted:light-dark(#6b7280,#9aa0a9);--line:light-dark(#e5e7eb,#2c313a);--primary:light-dark(#1e3a5f,#8fb3d9);--primary-ink:light-dark(#fff,#0f1a26);--danger:light-dark(#c2410c,#f08a5d)}
body{margin:0;min-height:100dvh;display:grid;place-items:center;background:var(--bg);color:var(--ink);font:15px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif;padding:16px;box-sizing:border-box}
main{width:min(420px,100%);background:var(--surface);border:1px solid var(--line);border-radius:12px;padding:28px}
h1{margin:0 0 12px;font-size:22px;letter-spacing:-.02em;color:var(--primary)}p{margin:0 0 12px}.small{font-size:13px;color:var(--muted)}
.err{color:var(--danger);font-weight:600}label{display:flex;flex-direction:column;gap:4px;font-size:13px;font-weight:600;margin:0 0 12px}
input{font:inherit;height:42px;padding:0 12px;border:1px solid var(--line);border-radius:8px;background:var(--surface);color:var(--ink)}
button,.btn{display:inline-flex;align-items:center;justify-content:center;width:100%;height:44px;border:0;border-radius:10px;
background:var(--primary);color:var(--primary-ink);font:inherit;font-weight:600;text-decoration:none;cursor:pointer;margin:4px 0 12px}
button.secondary{background:transparent;color:var(--primary);border:1px solid var(--line)}
.qr{width:min(260px,100%);margin:8px auto 16px}.qr svg{display:block;width:100%;height:auto;border-radius:8px}
a{color:var(--primary)}</style></head><body><main><h1>{$sTitle}</h1>{$sBody}</main></body></html>
HTML;
		return true;
	}

	// ---------- Settings → Sign-in ----------

	public function JsonStatus()
	{
		$oAccount = \RainLoop\Api::Actions()->getMainAccountFromToken(false);
		$aDevices = array();
		$bPairing = false;
		$aMine = self::device();
		if ($oAccount && $this->configured()) {
			foreach ($this->linksOf($oAccount->Email()) as [$sSub, $aStored]) {
				$bPairing = $bPairing || !empty($aStored['pairing']);
				foreach ((array) ($aStored['devices'] ?? array()) as $sId => $aEntry) {
					$aDevices[] = array('id' => (string) $sId, 'name' => (string) ($aEntry['name'] ?? '?'),
						'at' => (int) ($aEntry['at'] ?? 0), 'last' => (int) ($aEntry['last'] ?? 0),
						'current' => $aMine && \hash_equals($aMine['id'], (string) $sId));
				}
			}
		}
		\usort($aDevices, fn($a, $b) => $b['last'] <=> $a['last']);
		return $this->jsonResponse(__FUNCTION__, array(
			'configured' => $this->configured(),
			'provider' => $this->settings()['provider'],
			'email' => $oAccount ? $oAccount->Email() : '',
			'devices' => $aDevices,
			'pairing' => $bPairing
		));
	}

	/** The pairing a scanned QR code points to, if it is for this mailbox: {name} (nothing secret) */
	private function pairOf(string $sId): ?array
	{
		$oAccount = \RainLoop\Api::Actions()->getMainAccountFromToken(false);
		$aPair = $oAccount && $this->configured() && '' !== $sId
			? \json_decode((string) \RainLoop\Api::Actions()->Cacher()->Get(self::pairKey($sId)), true) : null;
		return \is_array($aPair) && \time() - $aPair['time'] <= self::PAIR_TTL
			&& \hash_equals((string) $aPair['owner'], self::owner($oAccount->Email())) ? $aPair : null;
	}

	/** {id}: what the phone that scanned the QR code asks about before confirming */
	public function JsonPairInfo()
	{
		$aPair = $this->pairOf((string) $this->jsonParam('id', ''));
		return $this->jsonResponse(__FUNCTION__, $aPair ? array('name' => (string) $aPair['name']) : array('error' => 'gone'));
	}

	/**
	 * {id, key}: the phone confirms. Its own copy opens with its cookie; the new device's copy is made at once with the
	 * key from the QR code; both keys are forgotten with this request. Only a linked device can do it.
	 */
	public function JsonPairConfirm()
	{
		$sId = (string) $this->jsonParam('id', '');
		$aPair = $this->pairOf($sId);
		$sKey = (string) $this->jsonParam('key', '');
		$sRaw = \preg_match('/^[A-Za-z0-9_-]{43}$/D', $sKey) ? \base64_decode(\strtr($sKey, '-_', '+/') . '=') : '';
		if (!$aPair || 32 !== \strlen($sRaw)) {
			return $this->jsonResponse(__FUNCTION__, array('error' => 'gone'));
		}
		$aStored = self::readStored($aPair['sub']);
		if (!$aStored || empty($aStored['pairing'])) {
			return $this->jsonResponse(__FUNCTION__, array('error' => 'off'));
		}
		$aLinked = $this->openDevice($aPair['sub'], $aStored, self::device());
		if (!$aLinked) {
			return $this->jsonResponse(__FUNCTION__, array('error' => 'not_this_device'));
		}
		$bOk = $this->save($aPair['sub'], $aLinked['email'], $aLinked['password'], array('id' => $aPair['device'], 'key' => $sRaw), $aPair['name']);
		\sodium_memzero($sRaw);
		return $this->jsonResponse(__FUNCTION__, $bOk ? array('ok' => true) : array('error' => 'failed'));
	}

	/** {on}: allow (or not) a new device to be paired by scanning its QR code with a linked one */
	public function JsonSetPairing()
	{
		$oAccount = \RainLoop\Api::Actions()->getMainAccountFromToken(false);
		if (!$oAccount || !$this->configured()) {
			return $this->jsonResponse(__FUNCTION__, false);
		}
		$bOn = (bool) $this->jsonParam('on', false);
		$bDone = false;
		foreach ($this->linksOf($oAccount->Email()) as [$sSub, $aStored]) {
			if ($sSub) {
				$aStored['pairing'] = $bOn;
				$bDone = self::writeStored($sSub, $aStored) || $bDone;
			}
		}
		return $this->jsonResponse(__FUNCTION__, $bDone);
	}

	/** Forget every copy of this mailbox's password (the provider asks again, on every device) */
	public function JsonUnlink()
	{
		$oAccount = \RainLoop\Api::Actions()->getMainAccountFromToken(false);
		if (!$oAccount || !$this->configured()) {
			return $this->jsonResponse(__FUNCTION__, false);
		}
		$iRemoved = 0;
		foreach (\array_keys($this->linksOf($oAccount->Email())) as $sFile) {
			\unlink($sFile) && $iRemoved++;
		}
		return $this->jsonResponse(__FUNCTION__, array('removed' => $iRemoved));
	}

	/** {id}: forget one device's copy (a lost phone): its cookie opens nothing any more */
	public function JsonForgetDevice()
	{
		$oAccount = \RainLoop\Api::Actions()->getMainAccountFromToken(false);
		$sId = (string) $this->jsonParam('id', '');
		if (!$oAccount || !$this->configured() || '' === $sId) {
			return $this->jsonResponse(__FUNCTION__, false);
		}
		$bDone = false;
		foreach ($this->linksOf($oAccount->Email()) as [$sSub, $aStored]) {
			if ($sSub && isset($aStored['devices'][$sId])) {
				unset($aStored['devices'][$sId]);
				$bDone = self::writeStored($sSub, $aStored);
			}
		}
		return $this->jsonResponse(__FUNCTION__, $bDone);
	}

	/** Another mailbox takes this one's place: only the device doing it can be kept (the others' keys are on them) */
	public function MailboxChanged(string $sOldEmail, string $sNewEmail, \SnappyMail\SensitiveString $oPassword): void
	{
		if (!$this->configured()) {
			return;
		}
		$aDevice = self::device();
		foreach ($this->linksOf($sOldEmail) as $sFile => [$sSub, $aStored]) {
			\unlink($sFile);
			if ($sSub && $aDevice) {
				$this->save($sSub, $sNewEmail, $oPassword->getValue(), $aDevice) || \SnappyMail\Log::error('LoginOidc', 'cannot move a link');
			}
		}
	}
}
