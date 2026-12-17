<?php

namespace Plugins\ScheduledSend;

use MailSo\Imap\Enumerations\MessageFlag;
use MailSo\Imap\Enumerations\StoreAction;
use MailSo\Imap\SequenceSet;
use RainLoop\Model\Account;

/**
 * Thrown when the sending failed after the message data was started:
 * the message may have been delivered, so it must not be sent again.
 */
class UncertainException extends \RuntimeException {}

/**
 * Thrown when nothing was sent and trying again can not help.
 */
class PermanentException extends \RuntimeException {}

abstract class Sender
{
	/**
	 * Send a claimed job.
	 *
	 * @throws UncertainException when the message may have been delivered
	 * @throws PermanentException when it was not and never will be
	 * @throws \Throwable when it was not, and trying again may help
	 */
	public static function send(Queue $oQueue, string $sId, Account $oAccount, \RainLoop\Actions $oActions): void
	{
		$aInfo = $oQueue->info($sId, true);
		$sMime = $oQueue->mime($sId, true);
		if (!$aInfo || null === $sMime || empty($aInfo['rcpt']) || empty($aInfo['from'])) {
			throw new PermanentException('The scheduled message cannot be read');
		}

		$sMime = static::setHeader($sMime, 'Date', \gmdate('r'));

		$oSmtpClient = new \MailSo\Smtp\SmtpClient();
		$oSmtpClient->SetLogger(\RainLoop\Api::Logger());
		$oAccount->SmtpConnectAndLogin($oActions->Plugins(), $oSmtpClient);
		if ($oSmtpClient->Settings->usePhpMail) {
			throw new PermanentException('Scheduled send does not support PHP mail()');
		}
		if ($oSmtpClient->maxSize() && \strlen($sMime) > $oSmtpClient->maxSize()) {
			throw new PermanentException('Message size ' . \strlen($sMime) . ' bigger then max ' . $oSmtpClient->maxSize());
		}

		$bDsn = !empty($aInfo['dsn']);
		$oSmtpClient->MailFrom($aInfo['from'], 0, $bDsn, !empty($aInfo['requireTLS']), $bDsn ? ($aInfo['messageId'] ?? '') : '');
		foreach ($aInfo['rcpt'] as $sEmail) {
			$oSmtpClient->Rcpt($sEmail, $bDsn);
		}
		foreach ($aInfo['hidden'] ?? [] as $sEmail) {
			$oSmtpClient->Rcpt($sEmail);
		}

		$rStream = static::stream($sMime);
		$oQueue->markDataStarted($sId);
		try {
			$oSmtpClient->DataWithStream($rStream);
		} catch (\MailSo\Smtp\Exceptions\NegativeResponseException $e) {
			// The server answered that it refuses the message: not delivered
			$oQueue->clearDataStarted($sId);
			throw $e;
		} catch (\Throwable $e) {
			throw new UncertainException(\rtrim(
				'The sending was interrupted, the message may have been sent: ' . $e->getMessage(), ': '), 0, $e);
		} finally {
			\fclose($rStream);
		}

		// Delivered. Whatever fails from here must never cause a second sending.
		try {
			$oSmtpClient->Disconnect();
		} catch (\Throwable $e) {
		}
		try {
			static::afterSend($aInfo, $sMime, $oAccount, $oActions);
		} catch (\Throwable $e) {
			\SnappyMail\Log::error('ScheduledSend', "Message {$sId} sent, but: {$e->getMessage()}");
		}
	}

	/**
	 * Store the copy in the Sent folder and flag the message that was answered or forwarded.
	 */
	private static function afterSend(array $aInfo, string $sMime, Account $oAccount, \RainLoop\Actions $oActions): void
	{
		$sSaveFolder = (string) ($aInfo['saveFolder'] ?? '');
		$aDraftInfo = $aInfo['draftInfo'] ?? null;
		$bFlag = \is_array($aDraftInfo) && 3 === \count($aDraftInfo);
		if (!\strlen($sSaveFolder) && !$bFlag) {
			return;
		}

		$oImapClient = static::imap($oAccount, $oActions);
		try {
			if (\strlen($sSaveFolder)) {
				static::append($oImapClient, $sSaveFolder, static::addHeader($sMime, 'Bcc', $aInfo['bcc'] ?? ''));
			}
			if ($bFlag) {
				$sFlag = [
					'reply' => MessageFlag::ANSWERED,
					'reply-all' => MessageFlag::ANSWERED,
					'forward' => MessageFlag::FORWARDED
				][\strtolower((string) $aDraftInfo[0])] ?? '';
				$iUid = (int) $aDraftInfo[1];
				if ($sFlag && 0 < $iUid
				 && $oImapClient->FolderSelect((string) $aDraftInfo[2])->IsFlagSupported($sFlag)) {
					$oImapClient->MessageStoreFlag(new SequenceSet($iUid), [$sFlag], StoreAction::ADD_FLAGS_SILENT);
				}
			}
		} finally {
			try {
				$oImapClient->Disconnect();
			} catch (\Throwable $e) {
			}
		}
	}

	/**
	 * Put the message of a claimed job back in the Drafts folder.
	 */
	public static function toDrafts(Queue $oQueue, string $sId, string $sFolder, Account $oAccount, \RainLoop\Actions $oActions): void
	{
		$aInfo = $oQueue->info($sId, true);
		$sMime = $oQueue->mime($sId, true);
		if (!$aInfo || null === $sMime) {
			throw new \RuntimeException('The scheduled message cannot be read');
		}
		$sMime = static::addHeader($sMime, 'Bcc', $aInfo['bcc'] ?? '');
		$aDraftInfo = $aInfo['draftInfo'] ?? null;
		if (\is_array($aDraftInfo) && 3 === \count($aDraftInfo)) {
			// Same format as \MailSo\Mime\Message::SetDraftInfo()
			$sType = \preg_replace('/[^a-z-]/', '', \strtolower((string) $aDraftInfo[0]));
			$sMime = static::addHeader($sMime, 'X-Draft-Info',
				"type={$sType}; uid=" . (int) $aDraftInfo[1] . '; folder=' . \base64_encode((string) $aDraftInfo[2]));
		}
		$oImapClient = static::imap($oAccount, $oActions);
		try {
			static::append($oImapClient, $sFolder, $sMime);
		} finally {
			try {
				$oImapClient->Disconnect();
			} catch (\Throwable $e) {
			}
		}
	}

	/**
	 * An own connection: the one of Actions belongs to the account of the session.
	 */
	private static function imap(Account $oAccount, \RainLoop\Actions $oActions): \MailSo\Imap\ImapClient
	{
		$oImapClient = new \MailSo\Imap\ImapClient();
		$oImapClient->SetLogger(\RainLoop\Api::Logger());
		$oAccount->ImapConnectAndLogin($oActions->Plugins(), $oImapClient, $oActions->Config());
		return $oImapClient;
	}

	private static function append(\MailSo\Imap\ImapClient $oImapClient, string $sFolder, string $sMime): void
	{
		$rStream = static::stream($sMime);
		try {
			$oImapClient->MessageAppendStream($sFolder, $rStream, \strlen($sMime), [MessageFlag::SEEN]);
		} finally {
			\fclose($rStream);
		}
	}

	/**
	 * @return resource
	 */
	private static function stream(string $sData)
	{
		$rStream = \fopen('php://temp', 'r+b');
		\fwrite($rStream, $sData);
		\rewind($rStream);
		return $rStream;
	}

	/**
	 * Replace a header of the message, or add it when missing.
	 */
	public static function setHeader(string $sMime, string $sName, string $sValue): string
	{
		$iPos = \strpos($sMime, "\r\n\r\n");
		$sHead = false === $iPos ? $sMime : \substr($sMime, 0, $iPos);
		$sBody = false === $iPos ? '' : \substr($sMime, $iPos);
		$iCount = 0;
		$sHead = \preg_replace(
			'/^' . \preg_quote($sName, '/') . ':[^\r\n]*(?:\r\n[ \t][^\r\n]*)*/mi',
			\addcslashes("{$sName}: {$sValue}", '\\$'),
			$sHead, 1, $iCount
		);
		return $iCount ? $sHead . $sBody : static::addHeader($sMime, $sName, $sValue);
	}

	/**
	 * Add a header at the top of the message.
	 */
	public static function addHeader(string $sMime, string $sName, string $sValue): string
	{
		$sValue = \trim(\preg_replace('/[\r\n]+[ \t]*/', ' ', $sValue));
		if (!\strlen($sValue)) {
			return $sMime;
		}
		// Fold the long lists of addresses
		return "{$sName}: " . \str_replace(', ', ",\r\n ", $sValue) . "\r\n" . $sMime;
	}
}
