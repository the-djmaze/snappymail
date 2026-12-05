<?php
/**
 * Sending later, without a service of its own.
 *
 * The webmail saves the email (as a draft: Bcc and attachments included) in the mailbox's "Scheduled" folder and says
 * when, and from which mailbox. At that time it is sent through that mailbox's SMTP server, a copy goes to its Sent
 * folder and it leaves "Scheduled". Deleting it from "Scheduled" before then is cancelling it. After MAX_TRIES failed
 * sends it is left there, starred. Once the server took it, it is never sent again.
 *
 * Who sends it: the session of that mailbox (each message list, at most every RUN_EVERY seconds), or anything else
 * that calls due() with its own SMTP and IMAP clients (e.g. a timer, through the mail server's master user).
 *
 * Kept per mailbox in APP_PRIVATE_DATA/send-later/<sha1 of the address>.json; emails are found again by their
 * Message-ID (uids change when an email moves).
 */
class SendLater
{
	const FOLDER_NAMES = array('Scheduled', 'Programmate', 'Programmati', 'Geplant', 'Programado', 'Programmé');
	const MAX_TRIES = 5;
	const RUN_EVERY = 30;

	// ---------- what is kept, per mailbox ----------

	public static function dir() : string
	{
		$sDir = APP_PRIVATE_DATA . 'send-later/';
		\is_dir($sDir) || \mkdir($sDir, 0700, true);
		return $sDir;
	}

	private static function file(string $sEmail) : string
	{
		return self::dir() . \sha1(\strtolower(\trim($sEmail))) . '.json';
	}

	/** $fChange(array &$aData) on the mailbox's data, under a lock; returns what it returned */
	public static function change(string $sEmail, callable $fChange)
	{
		$rFile = \fopen(self::file($sEmail), 'c+');
		\flock($rFile, LOCK_EX);
		try {
			$aData = \json_decode((string) \stream_get_contents($rFile), true);
			$aData = (\is_array($aData) ? $aData : array()) + array('email' => $sEmail, 'scheduled' => array(), 'at' => 0);
			$mResult = $fChange($aData);
			\ftruncate($rFile, 0);
			\rewind($rFile);
			\fwrite($rFile, \json_encode($aData));
			\fflush($rFile);
			return $mResult;
		} finally {
			\flock($rFile, LOCK_UN);
			\fclose($rFile);
		}
	}

	public static function read(string $sEmail) : array
	{
		$sData = \is_file(self::file($sEmail)) ? (string) \file_get_contents(self::file($sEmail)) : '';
		$aData = $sData ? \json_decode($sData, true) : null;
		return (\is_array($aData) ? $aData : array()) + array('email' => $sEmail, 'scheduled' => array(), 'at' => 0);
	}

	/** The mailboxes with something waiting: [address, …] */
	public static function mailboxes() : array
	{
		$aOut = array();
		foreach (\glob(self::dir() . '*.json') ?: array() as $sFile) {
			$aData = \json_decode((string) \file_get_contents($sFile), true);
			empty($aData['email']) || empty($aData['scheduled']) || $aOut[] = (string) $aData['email'];
		}
		return $aOut;
	}

	/** Something to send now (or a sent one still to take out of the folder) */
	public static function pending(string $sEmail) : bool
	{
		return (bool) \array_filter(self::read($sEmail)['scheduled'],
			fn($a) => !empty($a['sent']) || (empty($a['failed']) && (int) $a['at'] <= \time()));
	}

	// ---------- the webmail asks ----------

	/** The mailbox's schedule folder (its full name), made and subscribed when missing */
	public static function folder(\MailSo\Imap\ImapClient $oImap, string $sName = 'Scheduled') : string
	{
		$aNames = \array_map('mb_strtolower', \array_merge(array($sName), self::FOLDER_NAMES));
		foreach ($oImap->FolderList('', '*') as $oFolder) {
			$aParts = \preg_split('/[.\/]/', $oFolder->FullName);
			if ($oFolder->Selectable() && \in_array(\mb_strtolower((string) \end($aParts)), $aNames, true)) {
				return $oFolder->FullName;
			}
		}
		try {
			$oNamespaces = $oImap->GetNamespaces();
			$sName = ($oNamespaces ? $oNamespaces->GetPersonalPrefix() : '') . $sName;
		} catch (\Throwable $oException) {
		}
		try {
			$oImap->FolderCreate($sName);
		} catch (\Throwable $oException) {
			// already there (made meanwhile): fine
		}
		try {
			$oImap->FolderSubscribe($sName);
		} catch (\Throwable $oException) {
		}
		return $sName;
	}

	/** The email saved in $sFolder ($iUid) of $sEmail's mailbox goes at $iAt from $sFrom */
	public static function schedule(\MailSo\Imap\ImapClient $oImap, string $sEmail, string $sFrom, string $sFolder, int $iUid, int $iAt) : array
	{
		if ($iAt <= \time() || '' === $sFolder || $iUid < 1) {
			return array('error' => 'invalid');
		}
		$oImap->FolderSelect($sFolder);
		$sId = self::messageIds($oImap, array($iUid))[$iUid] ?? '';
		if ('' === $sId) {
			return array('error' => 'no_message_id');
		}
		self::change($sEmail, function (array &$aData) use ($sId, $sFolder, $sFrom, $iAt) {
			$aData['scheduled'][$sId] = array('folder' => $sFolder, 'from' => $sFrom, 'at' => $iAt, 'tries' => 0,
				'failed' => false, 'sent' => false);
		});
		return array('ok' => true);
	}

	/** {emails [{message_id, at (unix), from, failed}]} */
	public static function scheduled(string $sEmail) : array
	{
		$aOut = array();
		foreach (self::read($sEmail)['scheduled'] as $sId => $aRow) {
			empty($aRow['sent']) && $aOut[] = array('message_id' => (string) $sId, 'at' => (int) $aRow['at'],
				'from' => (string) $aRow['from'], 'failed' => !empty($aRow['failed']));
		}
		\usort($aOut, fn($a, $b) => $a['at'] <=> $b['at']);
		return array('emails' => $aOut);
	}

	// ---------- sending ----------

	/**
	 * The scheduled emails saved in this mailbox whose time came: sent. $fSmtp(string $sFrom): a signed-in SMTP client
	 * of that mailbox ('' = this one); $fImapOf(string $sFrom): an IMAP client of it for the copy in Sent ([client,
	 * close it?]). Once the server took an email it is marked sent at once: it never goes out twice.
	 */
	public static function due(\MailSo\Imap\ImapClient $oImap, string $sEmail, callable $fSmtp, callable $fImapOf) : int
	{
		$iSent = 0;
		foreach (self::read($sEmail)['scheduled'] as $sId => $aRow) {
			$sId = (string) $sId;
			$sFrom = (string) $aRow['from'] ?: $sEmail;
			if (!empty($aRow['sent'])) {
				self::takeOut($oImap, $sEmail, $sId, $aRow['folder']);
				continue;
			}
			if (!empty($aRow['failed']) || (int) $aRow['at'] > \time()) {
				continue;
			}
			$iUid = 0;
			try {
				$oImap->FolderSelect($aRow['folder']);
				$iUid = self::find($oImap, $sId);
				if (!$iUid) {                       // deleted (cancelled) or moved away: nothing to send
					self::change($sEmail, function (array &$aData) use ($sId) { unset($aData['scheduled'][$sId]); });
					continue;
				}
				$aFetch = $oImap->Fetch(array('UID', 'BODY.PEEK[]'), (string) $iUid, true);
				$sRaw = $aFetch ? (string) $aFetch[0]->GetFetchValue('BODY[]') : '';
				if ('' === $sRaw) {
					throw new \RuntimeException('fetch');
				}
				[$sMessage, $aRcpt, $sMailFrom] = self::outgoing($sRaw);
				if (!$aRcpt) {
					throw new \RuntimeException('no recipients');
				}
				$oSmtp = $fSmtp($sFrom);
				try {
					$oSmtp->MailFrom($sMailFrom ?: $sFrom, \strlen($sMessage));
					foreach ($aRcpt as $sTo) {
						$oSmtp->Rcpt($sTo);
					}
					$oSmtp->Data($sMessage);
				} finally {
					try {
						$oSmtp->Disconnect();           // QUIT, then the connection closed
					} catch (\Throwable $oException) {
					}
				}
			} catch (\Throwable $oException) {
				\error_log("Send later, {$sEmail}: " . $oException->getMessage());
				$bFailed = (int) ($aRow['tries'] ?? 0) + 1 >= self::MAX_TRIES;
				self::change($sEmail, function (array &$aData) use ($sId, $bFailed) {
					if (isset($aData['scheduled'][$sId])) {
						$aData['scheduled'][$sId]['tries'] = (int) ($aData['scheduled'][$sId]['tries'] ?? 0) + 1;
						$aData['scheduled'][$sId]['failed'] = $bFailed;
					}
				});
				if ($bFailed && $iUid) {            // left in the folder, starred: it was not sent
					try {
						$oImap->MessageStoreFlag(new \MailSo\Imap\SequenceSet(array($iUid)), array('\\Flagged'),
							\MailSo\Imap\Enumerations\StoreAction::ADD_FLAGS_SILENT);
					} catch (\Throwable $oException) {
					}
				}
				continue;
			}
			// it went out: from here on nothing sends it again
			self::change($sEmail, function (array &$aData) use ($sId) {
				isset($aData['scheduled'][$sId]) && $aData['scheduled'][$sId]['sent'] = true;
			});
			$iSent++;
			self::toSent($sMessage, $sFrom, $sEmail, $oImap, $fImapOf);
			self::takeOut($oImap, $sEmail, $sId, $aRow['folder']);
		}
		return $iSent;
	}

	/** A sent email out of the schedule folder; when it fails it stays marked sent and the next round tries again */
	private static function takeOut(\MailSo\Imap\ImapClient $oImap, string $sEmail, string $sId, string $sFolder) : void
	{
		try {
			$oImap->FolderSelect($sFolder);
			$iUid = self::find($oImap, $sId);
			if ($iUid) {
				$oUids = new \MailSo\Imap\SequenceSet(array($iUid));
				$oImap->MessageStoreFlag($oUids, array('\\Deleted'), \MailSo\Imap\Enumerations\StoreAction::ADD_FLAGS_SILENT);
				$oImap->FolderExpunge($oUids);
			}
			self::change($sEmail, function (array &$aData) use ($sId) { unset($aData['scheduled'][$sId]); });
		} catch (\Throwable $oException) {
			\error_log("Send later, {$sEmail}: a sent email could not leave the folder (tried again): " . $oException->getMessage());
		}
	}

	/** A copy of what was sent in the Sent folder of the mailbox it left from (failing here never resends it) */
	private static function toSent(string $sMessage, string $sFrom, string $sEmail, \MailSo\Imap\ImapClient $oImap, callable $fImapOf) : void
	{
		$bOwn = false;
		$oClient = null;
		try {
			[$oClient, $bOwn] = 0 === \strcasecmp($sFrom, $sEmail) ? array($oImap, false) : $fImapOf($sFrom);
			$sSent = '';
			$aNames = array('sent', 'sent items', 'sent messages', 'posta inviata', 'inviata', 'inviati', 'inbox.sent');
			foreach ($oClient->FolderList('', '*') as $oFolder) {
				if ('sent' === $oFolder->Role()) {
					$sSent = $oFolder->FullName;
					break;
				}
				if (!$sSent && $oFolder->Selectable() && \in_array(\mb_strtolower($oFolder->FullName), $aNames, true)) {
					$sSent = $oFolder->FullName;
				}
			}
			if ($sSent) {
				$rStream = \fopen('php://memory', 'r+');
				\fwrite($rStream, $sMessage);
				\rewind($rStream);
				$oClient->MessageAppendStream($sSent, $rStream, \strlen($sMessage), array('\\Seen'));
				\fclose($rStream);
			}
		} catch (\Throwable $oException) {
			\error_log("Send later: copy in Sent of {$sFrom}: " . $oException->getMessage());
		} finally {
			$bOwn && $oClient && $oClient->Disconnect();
		}
	}

	/** A saved draft → [the message to send, its recipients, the From address]: no Bcc, no draft headers, today's date */
	public static function outgoing(string $sRaw) : array
	{
		$sRaw = \preg_replace('/\r?\n/', "\r\n", $sRaw);
		$iCut = \strpos($sRaw, "\r\n\r\n");
		$sHead = false === $iCut ? $sRaw : \substr($sRaw, 0, $iCut);
		$sBody = false === $iCut ? '' : \substr($sRaw, $iCut + 4);
		$aLines = \preg_split('/\r\n(?![ \t])/', $sHead);
		$aKeep = $aRcpt = array();
		$sFrom = '';
		foreach ($aLines as $sLine) {
			$sName = \strtolower(\trim((string) \strstr($sLine, ':', true)));
			$sValue = \trim((string) \substr((string) \strstr($sLine, ':'), 1));
			if (\in_array($sName, array('to', 'cc', 'bcc'), true)) {
				foreach (new \MailSo\Mime\EmailCollection(\MailSo\Base\Utils::DecodeHeaderValue($sValue)) as $oAddress) {
					$sAddress = $oAddress->GetEmail(true);
					\str_contains($sAddress, '@') && !\in_array(\strtolower($sAddress), \array_map('strtolower', $aRcpt), true) && $aRcpt[] = $sAddress;
				}
			}
			if ('from' === $sName) {
				try {
					$sFrom = \MailSo\Mime\Email::Parse(\MailSo\Base\Utils::DecodeHeaderValue($sValue))->GetEmail(true);
				} catch (\Throwable $oException) {
				}
			}
			\in_array($sName, array('bcc', 'x-draft-info', 'date'), true) || $aKeep[] = $sLine;
		}
		$aKeep[] = 'Date: ' . \date('r');
		return array(\implode("\r\n", $aKeep) . "\r\n\r\n" . $sBody, $aRcpt, $sFrom);
	}

	// ---------- IMAP ----------

	/** {uid: Message-ID} of these emails of the selected folder */
	private static function messageIds(\MailSo\Imap\ImapClient $oImap, array $aUids) : array
	{
		$aOut = array();
		foreach ($oImap->Fetch(array('UID', 'BODY.PEEK[HEADER.FIELDS (MESSAGE-ID)]'), \implode(',', $aUids), true) as $oResponse) {
			$sHead = (string) $oResponse->GetFetchValue('BODY[HEADER.FIELDS (MESSAGE-ID)]');
			if (\preg_match('/^message-id:\s*(<[^>\r\n]+>)/im', $sHead, $m)) {
				$aOut[(int) $oResponse->GetFetchValue('UID')] = $m[1];
			}
		}
		return $aOut;
	}

	/** The uid of the email with this Message-ID in the selected folder, 0 when it is not there */
	private static function find(\MailSo\Imap\ImapClient $oImap, string $sId) : int
	{
		$aUids = $oImap->MessageSearch('HEADER Message-ID ' . $oImap->EscapeString(\str_replace(array('\\', '"'), '', $sId)), true);
		return $aUids ? (int) \max($aUids) : 0;
	}
}
