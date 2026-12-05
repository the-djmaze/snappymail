<?php
/**
 * Automatic categories: each new email in INBOX gets one of bills, school, bank, shipping, account, social, promotions
 * (an IMAP keyword), or none; and when someone changes an email's category (in the webmail or any client that sets
 * keywords), the next emails from that sender follow. Classifier.php says how.
 *
 * No daemon: it runs when the webmail loads a message list (at most once every RUN_EVERY seconds per mailbox, at most
 * BATCH emails at a time): emails that arrive with the webmail closed are sorted when it is opened. The first time, the
 * emails of the last days ("first_days").
 *
 * Kept per mailbox in SnappyMail's storage (StorageType::CONFIG): where it got to (STATE) and what it learned (BRAIN).
 * Nothing leaves the server. Needs a server that keeps custom keywords (\* in INBOX's PERMANENTFLAGS); without, it
 * does nothing.
 */
class AutoCategoriesPlugin extends \RainLoop\Plugins\AbstractPlugin
{
	const
		NAME     = 'Automatic categories',
		AUTHOR   = 'Filippo Giuliani',
		VERSION  = '1.0',
		RELEASE  = '2026-12-05',
		REQUIRED = '2.38.0',
		CATEGORY = 'General',
		LICENSE  = 'MIT',
		DESCRIPTION = 'Sorts new emails into categories (bills, school, bank, shipping…) and learns from corrections.';

	const STATE = 'auto-categories-state';
	const BRAIN = 'auto-categories-brain';
	const RUN_EVERY = 30;           // seconds between two looks at one INBOX
	const BATCH = 50;               // new emails per look
	const WATCH_DAYS = 30;          // changes of category are looked for on the emails sorted in the last 30 days
	const WATCH_MAX = 1000;
	const TEXT_BYTES = 16000;       // enough of the body to understand it

	public function Init() : void
	{
		require_once __DIR__ . '/Classifier.php';
		$this->UseLangs(true);                  // langs/: its texts, and the categories' names in MESSAGE_TAGS
		$this->addJs('js/AutoCategories.js');
		$this->addCss('css/AutoCategories.css');
		$this->addTemplate('templates/AutoCategoriesSettingsTab.html');
		$this->addHook('filter.app-data', 'FilterAppData');
		$this->addHook('json.before-MessageList', 'BeforeMessageList');
		$this->addJsonHook('AutoCategoriesSet', 'JsonSet');
		$this->addJsonHook('AutoCategoriesHide', 'JsonHide');
		// Settings → Rules (plugins/simple-rules): a rule can give one of the categories
		$this->addHook('simple-rules.labels', 'RuleLabels');
	}

	/** The categories this person turned off (Settings → Categories), for the page from the start */
	public function FilterAppData($bAdmin, &$aResult) : void
	{
		if (!$bAdmin && \is_array($aResult) && !empty($aResult['Auth'])) {
			try {
				$aResult['AutoCategoriesHidden'] = $this->hidden();
			} catch (\Throwable $oException) {
			}
		}
	}

	/** {hidden: ["social", …]}: the categories not to show */
	public function JsonHide()
	{
		$aHidden = \array_values(\array_intersect(\AutoCategoriesClassifier::CATEGORIES, (array) $this->jsonParam('hidden', array())));
		$aSettings = $this->getUserSettings();
		$aSettings['hidden'] = $aHidden;
		return $this->jsonResponse(__FUNCTION__, $this->saveUserSettings($aSettings));
	}

	/** The categories as labels a rule can give (plugins/simple-rules); names from MESSAGE_TAGS */
	public function RuleLabels(array &$aLabels) : void
	{
		$aLabels['keys'] = \AutoCategoriesClassifier::CATEGORIES;
		$aLabels['noReply'] = array('promotions', 'social');          // never answered automatically
		$aLabels['title'] = 'AUTO_CATEGORIES/RULE_CATEGORY';
		$aLabels['none'] = 'AUTO_CATEGORIES/RULE_NONE';
	}

	private function hidden() : array
	{
		return \array_values(\array_intersect(\AutoCategoriesClassifier::CATEGORIES, (array) ($this->getUserSettings()['hidden'] ?? array())));
	}

	protected function configMapping() : array
	{
		return array(
			\RainLoop\Plugins\Property::NewInstance('first_days')->SetLabel('The first time, sort the emails of the last … days')
				->SetType(\RainLoop\Enumerations\PluginPropertyType::INT)->SetDefaultValue(30)
		);
	}

	/** A look at INBOX before the list is read, so the list already has the categories; a failure never stops the list */
	public function BeforeMessageList() : void
	{
		try {
			$oAccount = \RainLoop\Api::Actions()->getAccountFromToken(false);
			if (!$oAccount) {
				return;
			}
			$aState = $this->load($oAccount, self::STATE);
			if (\time() - (int) ($aState['at'] ?? 0) < self::RUN_EVERY) {
				return;
			}
			$aState['at'] = \time();
			$this->save($oAccount, self::STATE, $aState);       // first: a list loaded meanwhile does not do it twice
			$this->round($oAccount, $aState);
		} catch (\Throwable $oException) {
			\error_log('Automatic categories: ' . $oException->getMessage());
		}
	}

	/** {folder (INBOX), uid, category ('' none)}: an email's category set now, and learned (no need to wait the next look) */
	public function JsonSet()
	{
		$sFolder = (string) $this->jsonParam('folder', 'INBOX') ?: 'INBOX';
		$iUid = (int) $this->jsonParam('uid', 0);
		$sCategory = (string) $this->jsonParam('category', '');
		$oAccount = \RainLoop\Api::Actions()->getAccountFromToken(false);
		if (!$oAccount || $iUid <= 0 || ('' !== $sCategory && !\in_array($sCategory, \AutoCategoriesClassifier::CATEGORIES, true))) {
			return $this->jsonResponse(__FUNCTION__, array('error' => 'invalid'));
		}
		try {
			$oImap = $this->imap($oAccount);
			$oInfo = $oImap->FolderSelect($sFolder);
			$this->tag($oImap, array($iUid), $sCategory, \AutoCategoriesClassifier::CATEGORIES);
			$aMails = $this->fetch($oImap, array($iUid));
			if (isset($aMails[$iUid])) {
				$aBrain = $this->load($oAccount, self::BRAIN);
				\AutoCategoriesClassifier::teach($aBrain, $aMails[$iUid]['mail'], $sCategory);
				$this->save($oAccount, self::BRAIN, $aBrain);
				$aState = $this->load($oAccount, self::STATE);
				if ('INBOX' === \strtoupper($sFolder) && (int) ($aState['uidvalidity'] ?? 0) === (int) $oInfo->UIDVALIDITY) {
					unset($aState['watch'][$iUid]);         // learned: not a correction to find later
					$this->save($oAccount, self::STATE, $aState);
				}
			}
			return $this->jsonResponse(__FUNCTION__, array('ok' => true));
		} catch (\Throwable $oException) {
			\error_log('Automatic categories (set): ' . $oException->getMessage());
			return $this->jsonResponse(__FUNCTION__, array('error' => 'imap'));
		}
	}

	// ---------- one look at INBOX ----------

	private function round(\RainLoop\Model\Account $oAccount, array $aState) : void
	{
		$oImap = $this->imap($oAccount);
		$oInfo = $oImap->FolderSelect('INBOX');
		$bKeywords = false;
		foreach ((array) $oInfo->PermanentFlags as $sFlag) {
			$bKeywords = $bKeywords || '\\*' === $sFlag;
		}
		if (!$bKeywords) {
			return;                                 // the server would not keep them
		}
		$iValidity = (int) $oInfo->UIDVALIDITY;
		if ((int) ($aState['uidvalidity'] ?? 0) !== $iValidity) {
			// the first time, or the mailbox was rebuilt (its uids mean other emails now): the last days again
			$iDays = \max(0, (int) $this->Config()->Get('plugin', 'first_days', 30));
			$aUids = $iDays ? $oImap->MessageSearch('SINCE ' . \date('j-M-Y', \time() - $iDays * 86400), true) : array();
			$aState = array('at' => \time(), 'uidvalidity' => $iValidity, 'watch' => array(),
				'last' => $aUids ? \min($aUids) - 1 : \max(0, (int) $oInfo->UIDNEXT - 1));
		}
		$aBrain = null;
		$brain = function () use (&$aBrain, $oAccount) {
			return $aBrain ??= $this->load($oAccount, self::BRAIN);
		};

		// 1. corrections: the emails sorted lately whose category someone changed
		$iSince = \time() - self::WATCH_DAYS * 86400;
		$aState['watch'] = \array_filter((array) ($aState['watch'] ?? array()), fn($a) => (int) $a[1] >= $iSince);
		$aChanged = array();
		if ($aState['watch']) {
			$aNow = $this->flags($oImap, \array_keys($aState['watch']));
			foreach ($aState['watch'] as $iUid => [$sOurs]) {
				if (!isset($aNow[$iUid])) {
					unset($aState['watch'][$iUid]);         // moved or deleted: nothing to learn from that
					continue;
				}
				$aCats = \array_values(\array_intersect(\AutoCategoriesClassifier::CATEGORIES, $aNow[$iUid]));
				if ($aCats !== ('' === $sOurs ? array() : array($sOurs))) {
					$aNew = \array_values(\array_diff($aCats, array($sOurs)));
					$aChanged[$iUid] = $aNew ? $aNew[0] : \AutoCategoriesClassifier::NONE;
				}
			}
		}
		if ($aChanged) {
			$aBrain = $brain();
			foreach ($this->fetch($oImap, \array_keys($aChanged)) as $iUid => $aItem) {
				\AutoCategoriesClassifier::teach($aBrain, $aItem['mail'], $aChanged[$iUid]);
			}
			$aState['watch'] = \array_diff_key($aState['watch'], $aChanged);
		}

		// 2. the new emails
		$iLast = (int) $aState['last'];
		$aUids = \array_filter(\array_map('intval', $oImap->MessageSearch('UID ' . ($iLast + 1) . ':*', true)), fn($i) => $i > $iLast);
		\sort($aUids);
		$aUids = \array_slice($aUids, 0, self::BATCH);
		if ($aUids) {
			$aBrain = $brain();
			$aTag = array();
			foreach ($this->fetch($oImap, $aUids) as $iUid => $aItem) {
				$aCats = \array_values(\array_intersect(\AutoCategoriesClassifier::CATEGORIES, $aItem['flags']));
				if ($aCats) {
					$sCat = $aCats[0];                      // someone already chose (a rule, another client): touch nothing
				} else {
					[$sCat] = \AutoCategoriesClassifier::classify($aItem['mail'], $aBrain);
					'' === $sCat || $aTag[$sCat][] = $iUid;
				}
				$aState['watch'][$iUid] = array($sCat, \time());
			}
			foreach ($aTag as $sCat => $aCatUids) {
				$this->tag($oImap, $aCatUids, $sCat, array());
			}
			$aState['last'] = \max($aUids);
		}
		if (\count($aState['watch']) > self::WATCH_MAX) {
			$aState['watch'] = \array_slice($aState['watch'], -self::WATCH_MAX, null, true);
		}
		null === $aBrain || !$aChanged || $this->save($oAccount, self::BRAIN, $aBrain);
		$aState['at'] = \time();
		$this->save($oAccount, self::STATE, $aState);
	}

	// ---------- IMAP ----------

	private function imap(\RainLoop\Model\Account $oAccount) : \MailSo\Imap\ImapClient
	{
		$oActions = \RainLoop\Api::Actions();
		$oImap = $oActions->ImapClient();
		$oImap->IsLoggined() || $oAccount->ImapConnectAndLogin($this->Manager(), $oImap, $oActions->Config());
		return $oImap;
	}

	/** {uid: [lower-case flags]} (the emails gone are missing) */
	private function flags(\MailSo\Imap\ImapClient $oImap, array $aUids) : array
	{
		$aOut = array();
		foreach (\array_chunk($aUids, 200) as $aChunk) {
			foreach ($oImap->Fetch(array('UID', 'FLAGS'), \implode(',', $aChunk), true) as $oResponse) {
				$aOut[(int) $oResponse->GetFetchValue('UID')] = \array_map('strtolower', (array) ($oResponse->GetFetchValue('FLAGS') ?: array()));
			}
		}
		return $aOut;
	}

	/** {uid: {flags, mail}}: each email's headers and the start of its text, read without marking it read */
	private function fetch(\MailSo\Imap\ImapClient $oImap, array $aUids) : array
	{
		$aOut = array();
		$sText = 'BODY.PEEK[TEXT]<0.' . self::TEXT_BYTES . '>';
		foreach (\array_chunk($aUids, 25) as $aChunk) {
			foreach ($oImap->Fetch(array('UID', 'FLAGS', 'BODY.PEEK[HEADER]', $sText), \implode(',', $aChunk), true) as $oResponse) {
				$iUid = (int) $oResponse->GetFetchValue('UID');
				$aOut[$iUid] = array(
					'flags' => \array_map('strtolower', (array) ($oResponse->GetFetchValue('FLAGS') ?: array())),
					'mail' => \AutoCategoriesClassifier::parse((string) $oResponse->GetFetchValue('BODY[HEADER]'),
						(string) ($oResponse->GetFetchValue('BODY[TEXT]<0>') ?? $oResponse->GetFetchValue('BODY[TEXT]') ?? ''))
				);
			}
		}
		return $aOut;
	}

	/** $sCategory on these emails ('' none), the other categories in $aOff taken off */
	private function tag(\MailSo\Imap\ImapClient $oImap, array $aUids, string $sCategory, array $aOff) : void
	{
		$oUids = new \MailSo\Imap\SequenceSet($aUids);
		$aOff = \array_values(\array_diff($aOff, array($sCategory)));
		$aOff && $oImap->MessageStoreFlag($oUids, $aOff, \MailSo\Imap\Enumerations\StoreAction::REMOVE_FLAGS_SILENT);
		'' === $sCategory || $oImap->MessageStoreFlag($oUids, array($sCategory), \MailSo\Imap\Enumerations\StoreAction::ADD_FLAGS_SILENT);
	}

	// ---------- storage: one JSON each, per mailbox ----------

	private function load(\RainLoop\Model\Account $oAccount, string $sKey) : array
	{
		// by address: an added mailbox has its own folder (an account object would put it in the main one's)
		$sData = \RainLoop\Api::Actions()->StorageProvider()->Get($oAccount->Email(),
			\RainLoop\Providers\Storage\Enumerations\StorageType::CONFIG, $sKey);
		$aData = $sData ? \json_decode($sData, true) : null;
		return \is_array($aData) ? $aData : array();
	}

	private function save(\RainLoop\Model\Account $oAccount, string $sKey, array $aData) : void
	{
		\RainLoop\Api::Actions()->StorageProvider()->Put($oAccount->Email(),
			\RainLoop\Providers\Storage\Enumerations\StorageType::CONFIG, $sKey, \json_encode($aData));
	}
}
