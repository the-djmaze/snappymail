<?php
/**
 * Send later: a «Later» button next to «Send» in the composer. The email is saved in the mailbox's "Scheduled"
 * folder and leaves at the chosen time (SendLater.php says how); an open scheduled email says when it leaves.
 *
 * Sent while the mailbox is open in the webmail (each message list). To send with the webmail closed, something
 * else calls SendLater::due() with clients of its own (e.g. a timer signed in as the mail server's master user).
 *
 * Hook for other plugins:
 *   send-later.account (string $sFrom, ?\RainLoop\Model\Account &$oAccount)   the account an email «from» another of
 *       the person's mailboxes leaves through (by default only the open mailbox's own emails are sent)
 */
class SendLaterPlugin extends \RainLoop\Plugins\AbstractPlugin
{
	const
		NAME     = 'Send later',
		AUTHOR   = 'Filippo Giuliani',
		VERSION  = '1.0',
		RELEASE  = '2026-12-05',
		REQUIRED = '2.38.0',
		CATEGORY = 'General',
		LICENSE  = 'MIT',
		DESCRIPTION = 'Schedule an email to be sent at a chosen time.';

	public function Init() : void
	{
		require_once __DIR__ . '/SendLater.php';
		$this->UseLangs(true);
		$this->addJs('js/SendLater.js');
		$this->addCss('css/SendLater.css');
		$this->addTemplate('templates/PopupsSendLater.html');
		$this->addJsonHook('SendLaterFolder', 'JsonFolder');
		$this->addJsonHook('SendLaterSchedule', 'JsonSchedule');
		$this->addJsonHook('SendLaterList', 'JsonList');
		$this->addHook('json.before-MessageList', 'BeforeMessageList');
	}

	protected function configMapping() : array
	{
		return array(
			\RainLoop\Plugins\Property::NewInstance('server_sends')
				->SetLabel('Something on the server sends due emails')
				->SetType(\RainLoop\Enumerations\PluginPropertyType::BOOL)
				->SetDescription('Only when a timer on the server calls SendLater::due() (see README). Off: the "Send later" window warns that emails only leave while SnappyMail is open.')
				->SetAllowedInJs(true)
				->SetDefaultValue(false)
		);
	}

	/** {name} → {folder}: where the open mailbox keeps the emails to send later (made when missing, named $name) */
	public function JsonFolder()
	{
		$sName = \trim((string) $this->jsonParam('name', ''));
		\preg_match('/^[\p{L}\p{N} _-]{1,40}$/uD', $sName) || $sName = 'Scheduled';
		return $this->withImap(__FUNCTION__, fn($oAccount, $oImap) => array('folder' => \SendLater::folder($oImap, $sName)));
	}

	/** {folder, uid, from ('' the open mailbox), at (unix time)} → {ok} | {error} */
	public function JsonSchedule()
	{
		return $this->withImap(__FUNCTION__, function ($oAccount, $oImap) {
			// only from the person's own mailboxes: whatever sends it later trusts this
			$sFrom = $this->account($oAccount, \trim((string) $this->jsonParam('from', '')))->Email();
			return \SendLater::schedule($oImap, $oAccount->Email(), $sFrom,
				\mb_substr((string) $this->jsonParam('folder', ''), 0, 300), (int) $this->jsonParam('uid', 0), (int) $this->jsonParam('at', 0));
		});
	}

	/** → {emails [{message_id, at, from, failed}]}: the open mailbox's emails waiting to leave */
	public function JsonList()
	{
		$oAccount = \RainLoop\Api::Actions()->getAccountFromToken(false);
		return $this->jsonResponse(__FUNCTION__, $oAccount ? \SendLater::scheduled($oAccount->Email()) : array('emails' => array()));
	}

	/** Before a message list: the open mailbox's emails whose time came, sent (at most every RUN_EVERY seconds) */
	public function BeforeMessageList() : void
	{
		try {
			$oActions = \RainLoop\Api::Actions();
			$oAccount = $oActions->getAccountFromToken(false);
			if (!$oAccount || !\SendLater::pending($oAccount->Email())) {
				return;
			}
			$sEmail = $oAccount->Email();
			if (\time() - (int) \SendLater::read($sEmail)['at'] < \SendLater::RUN_EVERY) {
				return;
			}
			\SendLater::change($sEmail, function (array &$aData) { $aData['at'] = \time(); });
			$oImap = $this->imap($oAccount);
			\SendLater::due($oImap, $sEmail, function (string $sFrom) use ($oAccount, $oActions) {
				$oSmtp = new \MailSo\Smtp\SmtpClient();
				$oSmtp->SetLogger($oActions->Logger());
				$this->account($oAccount, $sFrom)->SmtpConnectAndLogin($this->Manager(), $oSmtp);
				return $oSmtp;
			}, function (string $sFrom) use ($oAccount, $oActions) {
				$oImap = new \MailSo\Imap\ImapClient();
				$oImap->SetLogger($oActions->Logger());
				$this->account($oAccount, $sFrom)->ImapConnectAndLogin($this->Manager(), $oImap, $oActions->Config());
				return array($oImap, true);
			});
		} catch (\Throwable $oException) {
			\error_log('Send later: ' . $oException->getMessage());
		}
	}

	/** The account an email from $sFrom leaves through: the open one, or one another plugin knows (send-later.account) */
	private function account(\RainLoop\Model\Account $oOpen, string $sFrom) : \RainLoop\Model\Account
	{
		if ('' === $sFrom || 0 === \strcasecmp($sFrom, $oOpen->Email())) {
			return $oOpen;
		}
		$oAccount = null;
		$this->Manager()->RunHook('send-later.account', array($sFrom, &$oAccount));
		if (!$oAccount instanceof \RainLoop\Model\Account) {
			throw new \RuntimeException($sFrom . ' is not one of the person\'s mailboxes');
		}
		return $oAccount;
	}

	private function imap(\RainLoop\Model\Account $oAccount) : \MailSo\Imap\ImapClient
	{
		$oActions = \RainLoop\Api::Actions();
		$oImap = $oActions->ImapClient();
		$oImap->IsLoggined() || $oAccount->ImapConnectAndLogin($this->Manager(), $oImap, $oActions->Config());
		return $oImap;
	}

	/** $fDo(account, IMAP client) on the open mailbox, as the page's answer ({error} when it fails) */
	private function withImap(string $sFunction, callable $fDo)
	{
		try {
			$oAccount = \RainLoop\Api::Actions()->getAccountFromToken(false);
			if (!$oAccount) {
				return $this->jsonResponse($sFunction, array('error' => 'auth'));
			}
			return $this->jsonResponse($sFunction, $fDo($oAccount, $this->imap($oAccount)));
		} catch (\Throwable $oException) {
			\error_log('Send later, ' . $sFunction . ': ' . $oException->getMessage());
			return $this->jsonResponse($sFunction, array('error' => 'imap'));
		}
	}
}
