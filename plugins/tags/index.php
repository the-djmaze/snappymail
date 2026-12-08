<?php
/**
 * Tags: the IMAP keywords SnappyMail already sets (the «Tags» row of an open email), made visible like folders:
 *  - the folder list: a «Tags» section, each tag a search of the current folder (keyword=<tag>)
 *  - the message list: the email's tags as coloured labels
 *  - an open email: its tags as coloured labels, and a menu to put or take them
 *  - Settings → Tags: name, colour, whether it shows in the folder list and in the message list (each on its own);
 *    new ones; the ones found on emails. Which emails get a tag by themselves is up to the rules (Sieve), not here
 *
 * Names: a tag's own (Settings), else MESSAGE_TAGS/<keyword> (SnappyMail's, for $label1…5), else the keyword itself:
 * the person names the others in Settings → Tags.
 *
 * A tag is only a keyword on the email: any IMAP client (Thunderbird's tags) or a Sieve rule (addflag) sees and sets
 * the same. The list of tags with their names and colours is kept per user, in SnappyMail's user settings.
 */
class TagsPlugin extends \RainLoop\Plugins\AbstractPlugin
{
	const
		NAME     = 'Tags',
		AUTHOR   = 'Filippo Giuliani',
		VERSION  = '0.1',
		RELEASE  = '2026-12-08',
		REQUIRED = '2.38.0',
		CATEGORY = 'General',
		LICENSE  = 'MIT',
		DESCRIPTION = 'Tags (IMAP keywords) with names and colours, in the folder list, the message list and the email.';

	const COLORS = array('red', 'orange', 'yellow', 'green', 'teal', 'blue', 'purple', 'pink', 'gray');
	const MAX = 100;

	public function Init() : void
	{
		$this->UseLangs(true);
		$this->addJs('js/Tags.js');
		$this->addCss('css/Tags.css');
		$this->addTemplate('templates/TagsSettingsTab.html');
		$this->addHook('filter.app-data', 'FilterAppData');
		$this->addJsonHook('TagsSave', 'JsonSave');
	}

	public function FilterAppData($bAdmin, &$aResult) : void
	{
		if (!$bAdmin && \is_array($aResult) && !empty($aResult['Auth'])) {
			try {
				$aResult['Tags'] = $this->tags();
			} catch (\Throwable $oException) {
			}
		}
	}

	/** {tags: [{key, name, color, menu, list}]} → saved as they are, once cleaned */
	public function JsonSave()
	{
		$aTags = $this->clean((array) $this->jsonParam('tags', array()));
		$aSettings = $this->getUserSettings();
		$aSettings['tags'] = $aTags;
		return $this->jsonResponse(__FUNCTION__, $this->saveUserSettings($aSettings) ? array('tags' => $aTags) : false);
	}

	/** Thunderbird's five tags, the ones SnappyMail already offers: always there and first, in this order */
	const STANDARD = array(
		array('key' => '$label1', 'color' => 'red'),
		array('key' => '$label2', 'color' => 'orange'),
		array('key' => '$label3', 'color' => 'green'),
		array('key' => '$label4', 'color' => 'blue'),
		array('key' => '$label5', 'color' => 'purple')
	);

	private function tags() : array
	{
		$aSettings = $this->getUserSettings();
		return $this->clean(isset($aSettings['tags']) ? (array) $aSettings['tags'] : array());
	}

	private function clean(array $aTags) : array
	{
		$aOut = array();
		foreach ($aTags as $aTag) {
			if (!\is_array($aTag)) {
				continue;
			}
			// an IMAP keyword is an atom: no spaces, no ( ) { % * " \ ] and no leading \ (system flags)
			$sKey = \trim((string) ($aTag['key'] ?? ''));
			if ('' === $sKey || \strlen($sKey) > 64 || \preg_match('/[\x00-\x20\x7f-\xff(){%*"\\\\\]]/', $sKey)
			 || isset($aOut[\strtolower($sKey)])) {
				continue;
			}
			$sName = \trim(\preg_replace('/\s+/u', ' ', (string) ($aTag['name'] ?? '')));
			$sColor = (string) ($aTag['color'] ?? '');
			$aOut[\strtolower($sKey)] = array(
				'key' => $sKey,
				'name' => \mb_substr($sName, 0, 40),   // '' : the translation of MESSAGE_TAGS/<key> (Tags.js)
				'color' => \in_array($sColor, self::COLORS, true) ? $sColor : 'gray',
				'menu' => !empty($aTag['menu']),
				'list' => !empty($aTag['list'])
			);
		}
		// Thunderbird's five first, in their order (a missing one comes back as never saved), then the others
		$aFirst = array();
		foreach (self::STANDARD as $aTag) {
			$aFirst[] = $aOut[$aTag['key']] ?? $aTag + array('name' => '', 'menu' => true, 'list' => true);
			unset($aOut[$aTag['key']]);
		}
		return \array_slice(\array_merge($aFirst, \array_values($aOut)), 0, self::MAX);
	}
}
