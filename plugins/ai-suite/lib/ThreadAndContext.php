<?php

declare(strict_types=1);

namespace Plugins\AiSuite;

use MailSo\Imap\Enumerations\FetchType;

/**
 * Read-only IMAP message/thread loader and local Sender Context Insights builder.
 */
final class ThreadAndContext
{
	private const MAX_THREAD_MESSAGES = 12;
	private const MAX_BATCH_MESSAGES = 15;
	private const MAX_THREAD_CANDIDATES = 120;

	public static function fetchMessage(\RainLoop\Actions $oActions, string $sFolder, int $iUid): ?\MailSo\Mail\Message
	{
		if ('' === $sFolder || $iUid <= 0) {
			return null;
		}
		return $oActions->MailClient()->Message($sFolder, $iUid, true);
	}

	/**
	 * Collects messages belonging to a thread across current folder, INBOX, and Sent.
	 *
	 * @return \MailSo\Mail\Message[]
	 */
	public static function fetchThreadMessages(
		\RainLoop\Actions $oActions,
		\RainLoop\Model\Account $oAccount,
		string $sFolder,
		int $iUid,
		array $aHintUids = []
	): array
	{
		$oSeed = self::fetchMessage($oActions, $sFolder, $iUid);
		if (!$oSeed) {
			return [];
		}

		$aKeys = self::extractThreadKeys($oSeed);
		$aCollected = [];
		$sSeedKey = $sFolder . "\0" . $iUid;
		$aCollected[$sSeedKey] = $oSeed;

		foreach ($aHintUids as $mHintUid) {
			$iHintUid = (int) $mHintUid;
			if ($iHintUid > 0 && $iHintUid !== $iUid && \count($aCollected) < self::MAX_THREAD_MESSAGES) {
				$sKey = $sFolder . "\0" . $iHintUid;
				if (!isset($aCollected[$sKey])) {
					try {
						$oMsg = self::fetchMessage($oActions, $sFolder, $iHintUid);
						if ($oMsg) {
							$aCollected[$sKey] = $oMsg;
						}
					} catch (\Throwable $e) {
						// Ignore inaccessible thread member
					}
				}
			}
		}

		if (!empty($aKeys)) {
			$oImap = $oActions->ImapClient();
			$aFolders = self::candidateFolders($oActions, $oAccount, $oImap, $sFolder);
			$sCriterion = self::buildThreadCriterion($oImap, \array_slice($aKeys, 0, 4));

			if ('' !== $sCriterion) {
				foreach ($aFolders as $sTargetFolder) {
					if (\count($aCollected) >= self::MAX_THREAD_MESSAGES) {
						break;
					}
					try {
						$oImap->FolderExamine($sTargetFolder);
						$aFoundUids = $oImap->MessageSearch($sCriterion, true);
						if (!\is_array($aFoundUids) || empty($aFoundUids)) {
							continue;
						}
						$aFoundUids = \array_slice(\array_values(\array_unique(\array_map('intval', $aFoundUids))), -self::MAX_THREAD_CANDIDATES);
						foreach ($aFoundUids as $iCandidateUid) {
							if ($iCandidateUid <= 0 || \count($aCollected) >= self::MAX_THREAD_MESSAGES) {
								break;
							}
							$sKey = $sTargetFolder . "\0" . $iCandidateUid;
							if (isset($aCollected[$sKey])) {
								continue;
							}
							$oCandidate = self::fetchMessage($oActions, $sTargetFolder, $iCandidateUid);
							if ($oCandidate && self::sharesThreadKey($oCandidate, $aKeys)) {
								$aCollected[$sKey] = $oCandidate;
							}
						}
					} catch (\Throwable $e) {
						// Skip folder on search error
					}
				}
			}
		}

		$aList = \array_values($aCollected);
		\usort($aList, static function (\MailSo\Mail\Message $a, \MailSo\Mail\Message $b): int {
			$iTa = (int) ($a->iHeaderTimeStampInUTC ?: $a->iInternalTimeStampInUTC);
			$iTb = (int) ($b->iHeaderTimeStampInUTC ?: $b->iInternalTimeStampInUTC);
			return $iTa <=> $iTb;
		});

		return \array_slice($aList, 0, self::MAX_THREAD_MESSAGES);
	}

	/**
	 * @param array<array{folder: string, uid: int}> $aItems
	 * @return \MailSo\Mail\Message[]
	 */
	public static function fetchBatchMessages(\RainLoop\Actions $oActions, array $aItems): array
	{
		$aMessages = [];
		$aSeen = [];
		foreach ($aItems as $aItem) {
			if (\count($aMessages) >= self::MAX_BATCH_MESSAGES) {
				break;
			}
			$sFolder = \trim((string) ($aItem['folder'] ?? ''));
			$iUid = (int) ($aItem['uid'] ?? 0);
			if ('' === $sFolder || $iUid <= 0) {
				continue;
			}
			$sKey = $sFolder . "\0" . $iUid;
			if (isset($aSeen[$sKey])) {
				continue;
			}
			$aSeen[$sKey] = true;
			try {
				$oMsg = self::fetchMessage($oActions, $sFolder, $iUid);
				if ($oMsg) {
					$aMessages[] = $oMsg;
				}
			} catch (\Throwable $e) {
				// Skip unreadable message
			}
		}
		return $aMessages;
	}

	/**
	 * Extracts participant display names across From/To/Cc for PII masking & re-hydration.
	 *
	 * @param \MailSo\Mail\Message[] $aMessages
	 * @return string[]
	 */
	public static function collectParticipantNames(array $aMessages): array
	{
		$aNames = [];
		foreach ($aMessages as $oMsg) {
			foreach ([$oMsg->From(), $oMsg->oTo, $oMsg->oCc, $oMsg->oSender, $oMsg->oReplyTo] as $oCol) {
				if (!$oCol) {
					continue;
				}
				foreach ($oCol as $oEmail) {
					if ($oEmail instanceof \MailSo\Mime\Email) {
						$sName = \trim($oEmail->GetDisplayName());
						if (\mb_strlen($sName, 'UTF-8') >= 3 && !\in_array($sName, $aNames, true)) {
							$aNames[] = $sName;
						}
					}
				}
			}
		}
		return $aNames;
	}

	/**
	 * Builds local Sender Context Insights (address book profile, authentication,
	 * and prior correspondence history) without leaking contacts externally.
	 */
	public static function buildSenderContext(
		\RainLoop\Actions $oActions,
		\RainLoop\Model\Account $oAccount,
		\MailSo\Mail\Message $oMessage
	): array
	{
		$oSender = self::primaryEmail($oMessage->From());
		$sEmail = $oSender ? $oSender->GetEmail() : '';
		$sName = $oSender ? $oSender->GetDisplayName() : '';
		$sDomain = $oSender ? $oSender->GetDomain() : '';

		$aContext = [
			'name' => $sName,
			'email' => $sEmail,
			'domain' => $sDomain,
			'relationship' => 'unknown',
			'known_contact' => false,
			'contact_org' => '',
			'contact_title' => '',
			'prior_message_count' => 0,
			'last_contact_date' => null,
			'recent_subjects' => [],
			'auth_summary' => self::formatAuthSummary($oMessage),
		];

		if ('' === $sEmail) {
			return $aContext;
		}

		try {
			$oAddressBook = $oActions->AddressBookProvider($oAccount);
			if ($oAddressBook && $oAddressBook->IsActive()) {
				$oContact = $oAddressBook->GetContactByEmail($sEmail);
				if ($oContact) {
					$aContext['known_contact'] = true;
					$oVCard = $oContact->vCard;
					if ($oVCard) {
						if (isset($oVCard->FN) && '' === $aContext['name']) {
							$aContext['name'] = \trim((string) $oVCard->FN);
						}
						if (isset($oVCard->ORG)) {
							$aContext['contact_org'] = \trim(\str_replace(';', ' ', (string) $oVCard->ORG));
						}
						if (isset($oVCard->TITLE)) {
							$aContext['contact_title'] = \trim((string) $oVCard->TITLE);
						}
					}
				}
			}
		} catch (\Throwable $e) {
			// AddressBook unavailable
		}

		try {
			$oImap = $oActions->ImapClient();
			$aFolders = self::candidateFolders($oActions, $oAccount, $oImap, (string) $oMessage->sFolder);
			$bUseCache = false;
			$aMatched = [];

			foreach ($aFolders as $sTargetFolder) {
				try {
					$oImap->FolderExamine($sTargetFolder);
					$oCriteria = \MailSo\Imap\SearchCriterias::fromString(
						$oImap,
						$sTargetFolder,
						'email=' . \rawurlencode($sEmail),
						true,
						$bUseCache
					);
					$aUids = $oImap->MessageSearch((string) $oCriteria, true);
					if (!\is_array($aUids) || empty($aUids)) {
						continue;
					}
					$aFiltered = [];
					foreach ($aUids as $iCandidateUid) {
						$iCandidateUid = (int) $iCandidateUid;
						if ($iCandidateUid > 0 && !($sTargetFolder === (string) $oMessage->sFolder && $iCandidateUid === $oMessage->Uid())) {
							$aFiltered[] = $iCandidateUid;
						}
					}
					$aContext['prior_message_count'] += \count($aFiltered);
					$aRecentUids = \array_slice($aFiltered, -4);
					if (!empty($aRecentUids)) {
						$aResponses = $oImap->Fetch(
							[FetchType::UID, FetchType::ENVELOPE, FetchType::INTERNALDATE],
							\implode(',', $aRecentUids),
							true
						);
						foreach ($aResponses as $oResp) {
							$sSubj = \MailSo\Base\Utils::DecodeHeaderValue((string) $oResp->GetFetchEnvelopeValue(1, ''), 'utf-8');
							$sDateRaw = (string) $oResp->GetFetchEnvelopeValue(0, '');
							$iTs = '' !== $sDateRaw ? (\strtotime($sDateRaw) ?: 0) : 0;
							$aMatched[] = [
								'subject' => \trim($sSubj) ?: '(no subject)',
								'timestamp' => $iTs,
							];
						}
					}
				} catch (\Throwable $e) {
					// Skip folder
				}
			}

			if (!empty($aMatched)) {
				\usort($aMatched, static fn (array $a, array $b): int => $b['timestamp'] <=> $a['timestamp']);
				if ($aMatched[0]['timestamp'] > 0) {
					$aContext['last_contact_date'] = \gmdate('Y-m-d', $aMatched[0]['timestamp']);
				}
				$aSubjects = [];
				foreach ($aMatched as $aItem) {
					if (!\in_array($aItem['subject'], $aSubjects, true)) {
						$aSubjects[] = $aItem['subject'];
					}
					if (\count($aSubjects) >= 3) {
						break;
					}
				}
				$aContext['recent_subjects'] = $aSubjects;
			}
		} catch (\Throwable $e) {
			// Skip history lookup
		}

		if ($aContext['prior_message_count'] >= 5) {
			$aContext['relationship'] = $aContext['known_contact'] ? 'trusted_frequent' : 'frequent';
		} elseif ($aContext['prior_message_count'] > 0 || $aContext['known_contact']) {
			$aContext['relationship'] = $aContext['known_contact'] ? 'known_contact' : 'previous_correspondent';
		} else {
			$aContext['relationship'] = 'first_time';
		}

		return $aContext;
	}

	public static function extractPriority(\MailSo\Mail\Message $oMessage): int
	{
		$oHeaders = $oMessage->Headers;
		if (!$oHeaders instanceof \MailSo\Mime\HeaderCollection) {
			return 3;
		}
		$sVal = $oHeaders->ValueByName('X-MSMail-Priority')
			?: $oHeaders->ValueByName('Importance')
			?: $oHeaders->ValueByName('X-Priority');
		if ('' !== $sVal) {
			if (\preg_match('/^[h12]/i', \trim($sVal))) {
				return 1;
			}
			if (\preg_match('/^[l45]/i', \trim($sVal))) {
				return 5;
			}
		}
		return 3;
	}

	public static function formatEmailCollection(?\MailSo\Mime\EmailCollection $oCollection): string
	{
		if (!$oCollection) {
			return '';
		}
		$aParts = [];
		foreach ($oCollection as $oEmail) {
			if ($oEmail instanceof \MailSo\Mime\Email) {
				$aParts[] = $oEmail->ToString(false, true);
			}
		}
		return \implode(', ', $aParts);
	}

	private static function primaryEmail(?\MailSo\Mime\EmailCollection $oCollection): ?\MailSo\Mime\Email
	{
		if (!$oCollection) {
			return null;
		}
		foreach ($oCollection as $oEmail) {
			if ($oEmail instanceof \MailSo\Mime\Email) {
				return $oEmail;
			}
		}
		return null;
	}

	private static function formatAuthSummary(\MailSo\Mail\Message $oMessage): string
	{
		$aParts = [];
		$aDkim = $oMessage->DKIM;
		$aSpf = $oMessage->SPF;
		$aDmarc = $oMessage->DMARC;
		if (!empty($aSpf[0][0])) {
			$aParts[] = 'SPF:' . $aSpf[0][0];
		}
		if (!empty($aDkim[0][0])) {
			$aParts[] = 'DKIM:' . $aDkim[0][0];
		}
		if (!empty($aDmarc[0][0])) {
			$aParts[] = 'DMARC:' . $aDmarc[0][0];
		}
		return !empty($aParts) ? \implode(' · ', $aParts) : 'No auth headers';
	}

	private static function extractThreadKeys(\MailSo\Mail\Message $oMessage): array
	{
		$aKeys = [];
		$sRaw = \implode(' ', [
			(string) $oMessage->sMessageId,
			(string) $oMessage->InReplyTo,
			(string) $oMessage->References,
		]);
		if (\preg_match_all('/<([^>\s]{3,200})>/', $sRaw, $aMatches)) {
			foreach ($aMatches[1] as $sId) {
				$sId = \strtolower(\trim($sId));
				if ('' !== $sId && !\in_array($sId, $aKeys, true)) {
					$aKeys[] = $sId;
				}
			}
		}
		return $aKeys;
	}

	private static function sharesThreadKey(\MailSo\Mail\Message $oMessage, array $aKeys): bool
	{
		return !empty(\array_intersect($aKeys, self::extractThreadKeys($oMessage)));
	}

	private static function buildThreadCriterion(\MailSo\Imap\ImapClient $oImap, array $aKeys): string
	{
		$aTerms = [];
		foreach ($aKeys as $sKey) {
			$sEsc = \MailSo\Imap\SearchCriterias::escapeSearchString($oImap, $sKey);
			$aTerms[] = 'HEADER Message-ID ' . $sEsc;
			$aTerms[] = 'HEADER References ' . $sEsc;
			$aTerms[] = 'HEADER In-Reply-To ' . $sEsc;
		}
		$iCount = \count($aTerms);
		if (0 === $iCount) {
			return '';
		}
		if (1 === $iCount) {
			return $aTerms[0];
		}
		return \str_repeat('OR ', $iCount - 1) . \implode(' ', $aTerms);
	}

	private static function candidateFolders(
		\RainLoop\Actions $oActions,
		\RainLoop\Model\Account $oAccount,
		\MailSo\Imap\ImapClient $oImap,
		string $sCurrentFolder
	): array
	{
		$sSent = '';
		try {
			$oSettings = $oActions->SettingsProvider(true)->Load($oAccount);
			if ($oSettings && \method_exists($oSettings, 'GetConf')) {
				$sSent = \trim((string) $oSettings->GetConf('SentFolder', ''));
			}
		} catch (\Throwable $e) {
			$sSent = '';
		}

		if ('' === $sSent) {
			try {
				$sNameFallback = '';
				foreach ($oImap->FolderList('', '*') as $oFolder) {
					if (\is_object($oFolder) && isset($oFolder->FullName)) {
						if (\method_exists($oFolder, 'Role') && 'sent' === (string) $oFolder->Role()) {
							$sSent = (string) $oFolder->FullName;
							break;
						}
						$sShort = \method_exists($oFolder, 'Name') ? (string) $oFolder->Name() : (string) $oFolder->FullName;
						if ('' === $sNameFallback && \in_array(\strtolower(\trim($sShort)), ['sent', 'sent items', 'sent mail'], true)) {
							$sNameFallback = (string) $oFolder->FullName;
						}
					}
				}
				if ('' === $sSent && '' !== $sNameFallback) {
					$sSent = $sNameFallback;
				}
			} catch (\Throwable $e) {
				$sSent = '';
			}
		}

		$aResult = [];
		foreach ([$sCurrentFolder, 'INBOX', $sSent] as $sCandidate) {
			if ('' !== $sCandidate && !\in_array($sCandidate, $aResult, true)) {
				$aResult[] = $sCandidate;
			}
		}
		return $aResult;
	}
}
