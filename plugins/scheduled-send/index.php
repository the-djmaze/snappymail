<?php

use Plugins\ScheduledSend\PermanentException;
use Plugins\ScheduledSend\Queue;
use Plugins\ScheduledSend\Sender;
use Plugins\ScheduledSend\UncertainException;
use RainLoop\Enumerations\PluginPropertyType;
use RainLoop\Exceptions\ClientException;
use RainLoop\Notifications;
use RainLoop\Plugins\Property;

class ScheduledSendPlugin extends \RainLoop\Plugins\AbstractPlugin
{
	const
		NAME     = 'Scheduled Send',
		AUTHOR   = 'SnappyMail',
		URL      = 'https://snappymail.eu/',
		VERSION  = '1.1',
		RELEASE  = '2026-12-09',
		REQUIRED = '3.1.4',
		CATEGORY = 'General',
		LICENSE  = 'MIT',
		DESCRIPTION = 'Send a message later: choose a date and time in the composer, a cron job sends it';

	const
		// Name of the HTTP header that carries the cron secret
		SECRET_HEADER = 'HTTP_X_SCHEDULED_SEND_SECRET',
		// Seconds after which a cron run starts no new sending
		BUDGET = 45;

	/**
	 * Not null while a message is being scheduled:
	 * the hooks collect the message in it instead of letting it go.
	 */
	private ?array $aCapture = null;

	private ?Queue $oQueue = null;

	public function Supported(): string
	{
		return \function_exists('sodium_crypto_box_seal') ? '' : 'The PHP sodium extension is required';
	}

	public function Init(): void
	{
		$this->UseLangs(true);

		$this->addJs('scheduled-send.js');
		$this->addCss('scheduled-send.css');
		$this->addTemplate('templates/ScheduledSendUserSettings.html');

		$this->addJs('admin.js', true);
		$this->addTemplate('templates/ScheduledSendAdminSettings.html', true);

		$this->addHook('filter.send-message', 'onSendMessage');
		$this->addHook('filter.smtp-message-stream', 'onSmtpMessageStream');
		$this->addHook('filter.message-rcpt', 'onMessageRcpt');
		$this->addHook('filter.smtp-from', 'onSmtpFrom');
		$this->addHook('filter.smtp-hidden-rcpt', 'onSmtpHiddenRcpt');
		$this->addHook('smtp.before-connect', 'onSmtpBeforeConnect');
		$this->addHook('login.success', 'onLoginSuccess');

		$this->addJsonHook('ScheduledSendAdd', 'DoAdd');
		$this->addJsonHook('ScheduledSendList', 'DoList');
		$this->addJsonHook('ScheduledSendCancel', 'DoCancel');
		$this->addJsonHook('ScheduledSendNow', 'DoNow');
		$this->addJsonHook('ScheduledSendAdminStatus', 'DoAdminStatus');
		$this->addJsonHook('ScheduledSendAdminGenerate', 'DoAdminGenerate');

		// https://example.com/?ScheduledSendCron
		$this->addPartHook('ScheduledSendCron', 'ServiceCron');
	}

	protected function configMapping(): array
	{
		return array(
			Property::NewInstance('max_days')->SetLabel('Maximum delay (days)')
				->SetType(PluginPropertyType::INT)
				->SetDefaultValue(365),
			Property::NewInstance('max_pending')->SetLabel('Maximum scheduled messages per user')
				->SetType(PluginPropertyType::INT)
				->SetDefaultValue(50),
			Property::NewInstance('max_total_mb')->SetLabel('Maximum size of the scheduled messages per user (MB)')
				->SetType(PluginPropertyType::INT)
				->SetDefaultValue(200)
		);
	}

	private function queue(): Queue
	{
		if (!$this->oQueue) {
			require_once __DIR__ . '/Queue.php';
			require_once __DIR__ . '/Sender.php';
			$this->oQueue = new Queue();
		}
		return $this->oQueue;
	}

	private function limit(string $sName, int $iDefault): int
	{
		return \max(1, (int) $this->Config()->Get('plugin', $sName, $iDefault));
	}

	private static function error(string $sMessage, ?\Throwable $oPrevious = null): ClientException
	{
		return new ClientException(Notifications::CantSendMessage, $oPrevious, $sMessage);
	}

	/**
	 * Scheduling: hooks
	 *
	 * DoAdd() runs the normal DoSendMessage(), so the message is built exactly
	 * as it would be sent (attachments, signing, encryption, other plugins).
	 * The hooks below collect it, and the last one that runs before any
	 * connection to the SMTP server stores the job and aborts the sending.
	 */

	public function onSendMessage($oMessage): void
	{
		if (null !== $this->aCapture) {
			$this->aCapture['message'] = $oMessage;
		}
	}

	public function onSmtpMessageStream($oAccount, &$rMessageStream, &$iMessageStreamSize): void
	{
		if (null !== $this->aCapture) {
			// By reference: plugins that run after this one may replace the stream
			$this->aCapture['stream'] = &$rMessageStream;
		}
	}

	public function onMessageRcpt($oAccount, $oRcpt): void
	{
		if (null !== $this->aCapture) {
			$this->aCapture['rcpt'] = $oRcpt;
		}
	}

	public function onSmtpFrom($oAccount, $oMessage, &$sFrom): void
	{
		if (null !== $this->aCapture) {
			$this->aCapture['from'] = &$sFrom;
		}
	}

	public function onSmtpHiddenRcpt($oAccount, $oMessage, &$aHiddenRcpt): void
	{
		if (null !== $this->aCapture) {
			$this->aCapture['hidden'] = &$aHiddenRcpt;
		}
	}

	public function onSmtpBeforeConnect($oAccount, $oSmtpClient, $oSettings): void
	{
		if (null === $this->aCapture || isset($this->aCapture['id'])) {
			return;
		}

		// Whatever happens from here, this request must not reach the SMTP server
		if ($oSettings->usePhpMail) {
			throw new \RuntimeException('Scheduled send does not support PHP mail()');
		}

		$oMessage = $this->aCapture['message'] ?? null;
		$rStream = $this->aCapture['stream'] ?? null;
		$oRcpt = $this->aCapture['rcpt'] ?? null;
		if (!$oMessage || !\is_resource($rStream) || !$oRcpt) {
			throw new \RuntimeException('Scheduled send: the message could not be collected');
		}

		\rewind($rStream);
		$sMime = \stream_get_contents($rStream);
		\rewind($rStream);
		if (!\is_string($sMime) || !\strlen($sMime)) {
			throw new \RuntimeException('Scheduled send: the message could not be collected');
		}

		$aRcpt = array();
		foreach ($oRcpt as $oEmail) {
			$aRcpt[] = $oEmail->GetEmail();
		}
		$aHidden = array();
		foreach ((array) ($this->aCapture['hidden'] ?? array()) as $sEmail) {
			if (\is_string($sEmail) && \preg_match('/^[^@\s]+@[^@\s]+$/', $sEmail)) {
				$aHidden[] = $sEmail;
			}
		}
		$sFrom = (string) ($this->aCapture['from'] ?? '');
		if (!$aRcpt || !\strlen($sFrom)) {
			throw new \RuntimeException('Scheduled send: the message has no sender or no recipient');
		}

		$oQueue = $this->queue();
		$sOwner = $this->aCapture['owner'];
		$iTotal = \strlen($sMime);
		foreach ($oQueue->all($sOwner) as $aMeta) {
			$iTotal += (int) ($aMeta['size'] ?? 0);
		}
		if ($iTotal > $this->limit('max_total_mb', 200) * 1048576) {
			throw new \RuntimeException('Your scheduled messages take too much space');
		}

		$oActions = $this->Manager()->Actions();
		$oTo = $oMessage->GetTo();
		$oCc = $oMessage->GetCc();
		$oBcc = $oMessage->GetBcc();

		$this->aCapture['id'] = $oQueue->add(
			array(
				'owner' => $sOwner,
				'account' => $oAccount->Email(),
				'at' => $this->aCapture['at']
			),
			array(
				'from' => $sFrom,
				'rcpt' => $aRcpt,
				'hidden' => $aHidden,
				'dsn' => !empty($oActions->GetActionParam('dsn', 0)),
				'requireTLS' => !empty($oActions->GetActionParam('requireTLS', 0)),
				'messageId' => $oMessage->MessageId(),
				'saveFolder' => (string) $oActions->GetActionParam('saveFolder', ''),
				'draftInfo' => $oActions->GetActionParam('draftInfo', null),
				'subject' => $oMessage->GetSubject(),
				'to' => \implode(', ', \array_filter(array(
					$oTo ? $oTo->ToString() : '',
					$oCc ? $oCc->ToString() : '',
					$oBcc ? $oBcc->ToString() : ''
				))),
				// The message is stored as sent by SMTP, without this header
				'bcc' => $oBcc ? $oBcc->ToString(true) : ''
			),
			$sMime,
			$oAccount->jsonSerialize()
		);

		throw new \RuntimeException('Scheduled send: stored, not sent');
	}

	/**
	 * A changed password must not break the waiting messages
	 */
	public function onLoginSuccess($oAccount): void
	{
		if ($oAccount instanceof \RainLoop\Model\MainAccount && !$this->Supported()) {
			try {
				$this->queue()->reseal($oAccount->Email(), $oAccount->jsonSerialize());
			} catch (\Throwable $e) {
				\SnappyMail\Log::warning('ScheduledSend', $e->getMessage());
			}
		}
	}

	/**
	 * User actions
	 */

	public function DoAdd(): array
	{
		$oActions = $this->Manager()->Actions();
		$oAccount = $oActions->getAccountFromToken();
		$sOwner = $oActions->getMainAccountFromToken()->Email();
		$oQueue = $this->queue();

		if (!$oQueue->isConfigured()) {
			throw static::error('Scheduled sending is not configured yet, ask your administrator');
		}

		$iAt = (int) $this->jsonParam('scheduledAt', 0);
		$iNow = \time();
		if ($iAt <= $iNow) {
			throw static::error('The date must be in the future');
		}
		if ($iAt > $iNow + $this->limit('max_days', 365) * 86400) {
			throw static::error('The date is too far in the future');
		}
		if (\count($oQueue->all($sOwner)) >= $this->limit('max_pending', 50)) {
			throw static::error('You have too many scheduled messages');
		}

		$this->aCapture = array('at' => $iAt, 'owner' => $sOwner);
		$oException = null;
		try {
			$oActions->DoSendMessage();
		} catch (\Throwable $e) {
			$oException = $e;
		}
		$aCapture = $this->aCapture;
		$this->aCapture = null;

		if (empty($aCapture['id'])) {
			if ($oException instanceof ClientException) {
				throw $oException;
			}
			if ($oException) {
				throw static::error($oException->getMessage(), $oException);
			}
			// Can not happen: the sending went through without reaching the hooks
			throw static::error('The message was sent immediately');
		}

		// DoSendMessage() removes the draft after the sending, which it did not reach
		$sDraftFolder = (string) $this->jsonParam('messageFolder', '');
		$iDraftUid = (int) $this->jsonParam('messageUid', 0);
		if (\strlen($sDraftFolder) && 0 < $iDraftUid) {
			try {
				$oActions->ImapClient()->MessageDelete($sDraftFolder, new \MailSo\Imap\SequenceSet($iDraftUid));
			} catch (\Throwable $e) {
				\SnappyMail\Log::warning('ScheduledSend', "Draft not removed: {$e->getMessage()}");
			}
		}

		return $this->jsonResponse(__FUNCTION__, array('id' => $aCapture['id'], 'at' => $iAt));
	}

	public function DoList(): array
	{
		$oActions = $this->Manager()->Actions();
		$sAccount = $oActions->getAccountFromToken()->Email();
		$sOwner = $oActions->getMainAccountFromToken()->Email();
		$oQueue = $this->queue();
		$aResult = array();
		foreach ($oQueue->all($sOwner) as $aMeta) {
			$aInfo = $oQueue->info($aMeta['id']) ?: array();
			$aResult[] = array(
				'id' => $aMeta['id'],
				'at' => (int) $aMeta['at'],
				'state' => $aMeta['state'],
				'tries' => (int) $aMeta['tries'],
				'error' => (string) $aMeta['error'],
				'account' => (string) ($aMeta['account'] ?? ''),
				// Cancel and send now use the connection of the current account
				'current' => $sAccount === ($aMeta['account'] ?? ''),
				'subject' => (string) ($aInfo['subject'] ?? ''),
				'to' => (string) ($aInfo['to'] ?? '')
			);
		}
		return $this->jsonResponse(__FUNCTION__, array(
			'configured' => $oQueue->isConfigured(),
			'list' => $aResult
		));
	}

	/**
	 * Claim a job of the current account
	 */
	private function claimOwn(): array
	{
		$oActions = $this->Manager()->Actions();
		$oAccount = $oActions->getAccountFromToken();
		$sOwner = $oActions->getMainAccountFromToken()->Email();
		$oQueue = $this->queue();

		$sId = (string) $this->jsonParam('id', '');
		$aMeta = Queue::validId($sId) ? $oQueue->meta($sId) : null;
		if (!$aMeta || $sOwner !== $aMeta['owner']) {
			throw static::error('This scheduled message does not exist anymore');
		}
		if ($oAccount->Email() !== ($aMeta['account'] ?? '')) {
			throw static::error("Switch to the account {$aMeta['account']} first");
		}
		if (!$oQueue->claim($sId)) {
			throw static::error('This scheduled message is being sent');
		}
		return array($oQueue, $sId, $oAccount, $oActions);
	}

	/**
	 * Cancel: the message goes back to the Drafts folder
	 */
	public function DoCancel(): array
	{
		list($oQueue, $sId, $oAccount, $oActions) = $this->claimOwn();
		try {
			// The client knows it, also when it was detected and never saved
			$sFolder = (string) $this->jsonParam('folder', '');
			if (!\strlen($sFolder)) {
				$oSettingsLocal = $oActions->SettingsProvider(true)->Load($oAccount);
				$sFolder = $oSettingsLocal ? (string) $oSettingsLocal->GetConf('DraftsFolder', '') : '';
			}
			if (!\strlen($sFolder)) {
				throw new \RuntimeException('No Drafts folder is set');
			}
			Sender::toDrafts($oQueue, $sId, $sFolder, $oAccount, $oActions);
		} catch (\Throwable $e) {
			$oQueue->release($sId);
			throw new ClientException(Notifications::CantSaveMessage, $e);
		}
		$oQueue->finish($sId);
		return $this->jsonResponse(__FUNCTION__, array('folder' => $sFolder));
	}

	public function DoNow(): array
	{
		list($oQueue, $sId, $oAccount, $oActions) = $this->claimOwn();
		try {
			Sender::send($oQueue, $sId, $oAccount, $oActions);
		} catch (UncertainException $e) {
			$oQueue->fail($sId, $e->getMessage(), false);
			throw static::error($e->getMessage(), $e);
		} catch (\Throwable $e) {
			// Nothing was sent: leave the job as it was
			$oQueue->release($sId);
			throw static::error($e->getMessage(), $e);
		}
		$oQueue->finish($sId);
		return $this->jsonResponse(__FUNCTION__, true);
	}

	/**
	 * Admin actions
	 * Plugin actions are not protected by the core: check it here.
	 */

	private function isAdmin(): bool
	{
		$oActions = $this->Manager()->Actions();
		return $oActions instanceof \RainLoop\ActionsAdmin && $oActions->IsAdminLoggined(false);
	}

	public function DoAdminStatus(): array
	{
		if (!$this->isAdmin()) {
			return $this->jsonResponse(__FUNCTION__, false);
		}
		$oQueue = $this->queue();
		$aCount = array('pending' => 0, 'failed' => 0);
		foreach ($oQueue->all() as $aMeta) {
			++$aCount['failed' === $aMeta['state'] ? 'failed' : 'pending'];
		}
		return $this->jsonResponse(__FUNCTION__, array(
			'configured' => $oQueue->isConfigured(),
			'pending' => $aCount['pending'],
			'failed' => $aCount['failed']
		));
	}

	/**
	 * Create the cron secret. It is returned once and not stored:
	 * the server only keeps the public key made from it.
	 */
	public function DoAdminGenerate(): array
	{
		if (!$this->isAdmin()) {
			return $this->jsonResponse(__FUNCTION__, false);
		}
		$sSecret = \bin2hex(\random_bytes(32));
		$this->queue()->setSecret($sSecret);
		return $this->jsonResponse(__FUNCTION__, array('secret' => $sSecret));
	}

	/**
	 * Cron: send what is due
	 * curl -fsS -H "X-Scheduled-Send-Secret: ..." "https://example.com/?ScheduledSendCron"
	 */
	public function ServiceCron(...$aParts): bool
	{
		\header('Content-Type: text/plain; charset=utf-8');
		\header('Cache-Control: no-store');

		if ($this->Supported()) {
			\MailSo\Base\Http::StatusHeader(503);
			echo "not supported\n";
			return true;
		}
		$oQueue = $this->queue();
		$sSecret = (string) ($_SERVER[static::SECRET_HEADER] ?? '');
		if (!$oQueue->isConfigured()) {
			\MailSo\Base\Http::StatusHeader(503);
			echo "not configured\n";
			return true;
		}
		if (!$oQueue->checkSecret($sSecret)) {
			\MailSo\Base\Http::StatusHeader(403);
			echo "forbidden\n";
			return true;
		}

		$rLock = $oQueue->lock();
		if (!$rLock) {
			echo "busy\n";
			return true;
		}

		// A sending must not be cut by the end of the HTTP request
		\ignore_user_abort(true);
		\function_exists('set_time_limit') && @\set_time_limit(300);

		$iStart = \time();
		$aCount = array('sent' => 0, 'retry' => 0, 'failed' => 0, 'left' => 0);
		try {
			$oQueue->recoverStale();
			foreach ($oQueue->due($iStart) as $aMeta) {
				if (\time() - $iStart > static::BUDGET) {
					++$aCount['left'];
				} else if ($oQueue->claim($aMeta['id'])) {
					++$aCount[$this->sendJob($oQueue, $aMeta, $sSecret)];
				}
			}
		} finally {
			\flock($rLock, \LOCK_UN);
			\fclose($rLock);
		}

		echo "sent={$aCount['sent']} retry={$aCount['retry']} failed={$aCount['failed']} left={$aCount['left']}\n";
		return true;
	}

	/**
	 * @return string sent | retry | failed
	 */
	private function sendJob(Queue $oQueue, array $aMeta, #[\SensitiveParameter] string $sSecret): string
	{
		$sId = $aMeta['id'];
		$oActions = $this->Manager()->Actions();
		try {
			$aCredentials = Queue::unseal($oQueue->sealedCredentials($sId, true), $sSecret);
			if (!$aCredentials) {
				// The cron secret was changed after this message was scheduled
				$oQueue->fail($sId, 'The credentials cannot be read anymore, cancel this message and schedule it again', false);
				return 'failed';
			}
			// Not AdditionalAccount: it needs the session of the main account
			$oAccount = \RainLoop\Model\MainAccount::NewInstanceFromTokenArray($oActions, $aCredentials, true);
			if (!$oAccount) {
				throw new \RuntimeException('The account cannot be loaded');
			}
			Sender::send($oQueue, $sId, $oAccount, $oActions);
			$oQueue->finish($sId);
			return 'sent';
		} catch (UncertainException | PermanentException $e) {
			$oQueue->fail($sId, $e->getMessage(), false);
			return 'failed';
		} catch (\Throwable $e) {
			\SnappyMail\Log::warning('ScheduledSend', "Message {$sId}: {$e->getMessage()}");
			$oQueue->fail($sId, $e->getMessage(), true);
			$aMeta = $oQueue->meta($sId);
			return $aMeta && 'failed' === $aMeta['state'] ? 'failed' : 'retry';
		}
	}
}
