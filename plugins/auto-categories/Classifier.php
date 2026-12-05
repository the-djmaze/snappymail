<?php
/**
 * Which category an email belongs to: rules that know Italian family mail, plus what the person taught by correcting.
 *
 * Three voices, strongest first:
 *   1. the sender: when someone put emails from an address (or, after two addresses, a whole domain) in a category,
 *      the next ones go there;
 *   2. learned words: a small naive Bayes over sender, subject and the start of the text, trained on the corrections;
 *   3. the rules below: words and headers that mean "bill", "school", "bank", "parcel", "account", "social",
 *      "advertising". The words are Italian; for another language, add its words to each table.
 * Nothing leaves the server.
 *
 * Plain functions, no SnappyMail inside: tests/classifier_test.php runs them alone.
 */
class AutoCategoriesClassifier
{
	/** IMAP keywords (lower case): what the webmail shows as the email's category */
	const CATEGORIES = array('bills', 'school', 'bank', 'shipping', 'account', 'social', 'promotions');
	const NONE = '';                    // "no category": also something people teach

	const RULES = array(
		'bills' => array('bolletta' => 3, 'bollette' => 3, 'fattura' => 3, 'fatture' => 2, 'fornitura' => 2, 'importo' => 1, 'scadenza' => 1, 'pagamento' => 1, 'addebito' => 1, 'luce' => 1, 'gas' => 1, 'energia' => 1, 'acqua' => 1, 'canone' => 2, 'tari' => 2, 'condominio' => 2, 'rata' => 1, 'utenza' => 2, 'pod' => 1, 'pdr' => 2, 'kwh' => 2, 'smc' => 2, 'telefonia' => 1),
		'school' => array('scuola' => 3, 'scolastico' => 2, 'scolastica' => 2, 'classe' => 1, 'docente' => 2, 'docenti' => 2, 'maestra' => 2, 'maestre' => 2, 'alunno' => 2, 'alunni' => 2, 'circolare' => 2, 'registro' => 1, 'elettronico' => 1, 'colloqui' => 2, 'uscita' => 1, 'didattica' => 2, 'gita' => 2, 'mensa' => 1, 'nido' => 2, 'materna' => 2, 'primaria' => 2, 'istituto' => 1, 'comprensivo' => 3, 'dirigente' => 1, 'genitori' => 1, 'famiglie' => 1, 'iscrizione' => 1, 'iscrizioni' => 1),
		'bank' => array('banca' => 2, 'bancario' => 2, 'estratto' => 2, 'conto' => 1, 'bonifico' => 3, 'bonifici' => 2, 'carta' => 1, 'iban' => 2, 'movimento' => 1, 'movimenti' => 1, 'saldo' => 1, 'mutuo' => 2, 'prestito' => 1, 'investimenti' => 1, 'titoli' => 1, 'banking' => 2, 'rendiconto' => 2, 'f24' => 2, 'addebitato' => 1, 'accredito' => 2, 'prelievo' => 2),
		'shipping' => array('spedizione' => 3, 'spedito' => 2, 'spedita' => 2, 'pacco' => 3, 'pacchi' => 2, 'consegna' => 2, 'consegnato' => 2, 'corriere' => 3, 'tracking' => 3, 'ordine' => 1, 'ritiro' => 1, 'locker' => 2, 'brt' => 3, 'gls' => 3, 'sda' => 3, 'dhl' => 3, 'ups' => 3, 'fedex' => 3, 'tnt' => 2, 'poste' => 1, 'raccomandata' => 1, 'arrivo' => 1),
		'account' => array('verifica' => 2, 'verification' => 2, 'verify' => 2, 'otp' => 3, 'accesso' => 2, 'login' => 2, 'password' => 3, 'account' => 2, 'registrazione' => 3, 'registrato' => 2, 'registrata' => 2, 'benvenuto' => 1, 'benvenuta' => 1, 'conferma' => 2, 'confermare' => 2, 'attivazione' => 3, 'attiva' => 1, 'reimposta' => 3, 'reimpostare' => 3, 'recupero' => 2, 'recupera' => 2, 'dimenticato' => 2, 'dispositivo' => 1, 'autenticazione' => 3, 'sicurezza' => 2, 'credenziali' => 3, 'username' => 2, 'profilo' => 1, 'pin' => 1),
		'social' => array('facebook' => 3, 'instagram' => 3, 'linkedin' => 3, 'tiktok' => 3, 'pinterest' => 3, 'reddit' => 3, 'twitter' => 3, 'threads' => 2, 'snapchat' => 3, 'whatsapp' => 2, 'telegram' => 2, 'strava' => 3, 'follower' => 3, 'followers' => 3, 'taggato' => 3, 'tag' => 1, 'commentato' => 2, 'commento' => 1, 'amicizia' => 2, 'post' => 1, 'storia' => 1, 'like' => 1, 'menzionato' => 3, 'collegamento' => 1, 'invito' => 1),
		'promotions' => array('offerta' => 2, 'offerte' => 2, 'sconto' => 2, 'sconti' => 2, 'promo' => 2, 'promozione' => 2, 'saldi' => 2, 'coupon' => 2, 'codice' => 1, 'black' => 1, 'friday' => 2, 'newsletter' => 3, 'imperdibile' => 3, 'gratis' => 1, 'regalo' => 1, 'novita' => 1, 'scopri' => 1, 'acquista' => 2, 'approfitta' => 3, 'esclusiva' => 2, 'disiscriviti' => 2),
	);
	const MIN_RULE_SCORE = 3;           // below this the rules stay silent
	const SOCIAL_DOMAINS = array('facebookmail.com', 'facebook.com', 'instagram.com', 'mail.instagram.com', 'linkedin.com',
		'x.com', 'twitter.com', 'tiktok.com', 'pinterest.com', 'reddit.com', 'redditmail.com', 'threads.net', 'snapchat.com',
		'whatsapp.com', 'telegram.org', 'strava.com', 'nextdoor.com');
	const MIN_LEARNED_EXAMPLES = 6;     // the learned words speak only once there is something to learn from
	const LEARNED_MARGIN = 2.0;         // …and only when clearly sure (log-odds between the best two)
	const DOMAIN_AFTER = 2;             // two addresses of one domain taught the same: the whole domain goes there
	const MAX_EXAMPLES = 3000;          // what is learned from: the latest corrections

	// ---------- words ----------

	/** Lower case, no accents: «Novità» → «novita» */
	public static function norm(string $sText) : string
	{
		$sText = \mb_strtolower($sText, 'UTF-8');
		if (\class_exists('Normalizer')) {
			return (string) \preg_replace('/\p{Mn}+/u', '', (string) \Normalizer::normalize($sText, \Normalizer::FORM_D));
		}
		return \strtr($sText, array('à' => 'a', 'á' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'å' => 'a', 'è' => 'e', 'é' => 'e',
			'ê' => 'e', 'ë' => 'e', 'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'ö' => 'o',
			'õ' => 'o', 'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', 'ñ' => 'n', 'ý' => 'y', 'ÿ' => 'y'));
	}

	public static function words(string $sText) : array
	{
		\preg_match_all('/[a-z0-9]+/', self::norm($sText), $m);
		return $m[0];
	}

	public static function address(string $sSender) : string
	{
		return \preg_match('/[\w.+-]+@[\w.-]+/u', $sSender, $m) ? \strtolower($m[0]) : '';
	}

	/** mario@news.shop.example.it → shop.example.it (the last three parts at most: subdomains of one sender) */
	public static function domain(string $sAddress) : string
	{
		$sHost = (string) \substr($sAddress, (int) \strrpos($sAddress, '@') + (\str_contains($sAddress, '@') ? 1 : 0));
		$aParts = \explode('.', $sHost);
		return \count($aParts) > 3 ? \implode('.', \array_slice($aParts, -3)) : $sHost;
	}

	/** What the learned part looks at: who sent it, and the words of subject and text */
	public static function features(array $aMail) : array
	{
		$sAddress = self::address($aMail['sender'] ?? '');
		$aOut = $sAddress ? array('from:' . $sAddress, 'dom:' . self::domain($sAddress)) : array();
		foreach (self::words($aMail['subject'] ?? '') as $w) {
			$aOut[] = 's:' . $w;
		}
		foreach (\array_slice(self::words($aMail['text'] ?? ''), 0, 200) as $w) {
			$aOut[] = 't:' . $w;
		}
		return $aOut;
	}

	// ---------- the three voices ----------

	/** [category, score] from the rules, or [NONE, 0] */
	public static function byRules(array $aMail) : array
	{
		$aSubject = \array_flip(self::words($aMail['subject'] ?? ''));
		$aText = \array_flip(self::words(\mb_substr($aMail['text'] ?? '', 0, 3000)));
		$aSender = \array_flip(self::words($aMail['sender'] ?? ''));
		$aScores = array();
		foreach (self::RULES as $sCat => $aTable) {
			$s = 0;
			foreach ($aTable as $w => $iWeight) {
				$w = (string) $w;
				if (isset($aSubject[$w])) {
					$s += 2 * $iWeight;
				} else if (isset($aText[$w]) || isset($aSender[$w])) {
					$s += $iWeight;
				}
			}
			$aScores[$sCat] = $s;
		}
		$aHeaders = $aMail['headers'] ?? array();
		// mailing lists and bulk senders are advertising unless something else is clearly stronger
		if (!empty($aHeaders['list-unsubscribe']) || \in_array(self::norm(\trim($aHeaders['precedence'] ?? '')), array('bulk', 'list'), true)) {
			$aScores['promotions'] += 4;
		}
		$sAddress = self::address($aMail['sender'] ?? '');
		$sHost = \str_contains($sAddress, '@') ? \substr($sAddress, \strrpos($sAddress, '@') + 1) : '';
		foreach (self::SOCIAL_DOMAINS as $d) {
			if ($sHost === $d || \str_ends_with($sHost, '.' . $d)) {
				$aScores['social'] += 10;
				break;
			}
		}
		// "noreply" and "security" senders often send account notices (a code, "your password…")
		if (\preg_match('/^(no-?reply|notifiche|notifications?|alert|account|security|sicurezza)[\w.+-]*@/', $sAddress)) {
			$aScores['account'] += 1;
		}
		$sCat = (string) \array_keys($aScores, \max($aScores))[0];
		$iBest = $aScores[$sCat];
		if ($iBest < self::MIN_RULE_SCORE) {
			return array(self::NONE, 0);
		}
		// a bill from a list (most utilities send them with List-Unsubscribe) stays a bill
		if ('promotions' === $sCat && $aScores['bills'] >= self::MIN_RULE_SCORE + 2) {
			return array('bills', $aScores['bills']);
		}
		return array($sCat, $iBest);
	}

	/** Naive Bayes over the examples [[category, features], …]: [category, margin] or [null, 0] when there is not enough */
	public static function guess(array $aExamples, array $aFeatures) : array
	{
		$aDocs = array();
		$aCounts = array();
		foreach ($aExamples as [$sCat, $aFeats]) {
			$aDocs[$sCat] = ($aDocs[$sCat] ?? 0) + 1;
			foreach (\array_unique($aFeats) as $f) {
				$aCounts[$sCat][$f] = ($aCounts[$sCat][$f] ?? 0) + 1;
			}
		}
		$iTotal = \array_sum($aDocs);
		if ($iTotal < self::MIN_LEARNED_EXAMPLES || \count($aDocs) < 2) {
			return array(null, 0);
		}
		$aScores = array();
		$aFeatures = \array_unique($aFeatures);
		foreach ($aDocs as $sCat => $n) {
			$s = \log($n / $iTotal);
			foreach ($aFeatures as $f) {
				$s += \log((($aCounts[$sCat][$f] ?? 0) + 1) / ($n + 2));
			}
			$aScores[(string) $sCat] = $s;
		}
		\arsort($aScores);
		$aKeys = \array_keys($aScores);
		return array((string) $aKeys[0], $aScores[$aKeys[0]] - $aScores[$aKeys[1]]);
	}

	/** [category, why]: $aBrain = {senders: {address or domain: category}, examples: [[category, features], …]} */
	public static function classify(array $aMail, array $aBrain) : array
	{
		$aSenders = $aBrain['senders'] ?? array();
		$sAddress = self::address($aMail['sender'] ?? '');
		if ($sAddress && \array_key_exists($sAddress, $aSenders)) {
			return array((string) $aSenders[$sAddress], 'sender');
		}
		$sDomain = self::domain($sAddress);
		if ($sDomain && \array_key_exists($sDomain, $aSenders)) {
			return array((string) $aSenders[$sDomain], 'domain');
		}
		[$sCat, $fMargin] = self::guess($aBrain['examples'] ?? array(), self::features($aMail));
		if (null !== $sCat && $fMargin >= self::LEARNED_MARGIN) {
			return array($sCat, 'learned');
		}
		[$sCat] = self::byRules($aMail);
		return array($sCat, $sCat ? 'rules' : '');
	}

	/** A correction: this email (from this sender) belongs to $sCategory (NONE: to none) */
	public static function teach(array &$aBrain, array $aMail, string $sCategory) : void
	{
		$aBrain['examples'][] = array($sCategory, self::features($aMail));
		$aBrain['examples'] = \array_slice($aBrain['examples'], -self::MAX_EXAMPLES);
		$sAddress = self::address($aMail['sender'] ?? '');
		if (!$sAddress) {
			return;
		}
		$aBrain['senders'][$sAddress] = $sCategory;
		$sDomain = self::domain($sAddress);
		$iSame = 0;
		foreach ($aBrain['senders'] as $sKey => $sCat) {
			$sKey = (string) $sKey;
			$iSame += (\str_contains($sKey, '@') && self::domain($sKey) === $sDomain && $sCat === $sCategory) ? 1 : 0;
		}
		if ($iSame >= self::DOMAIN_AFTER) {
			$aBrain['senders'][$sDomain] = $sCategory;
		}
	}

	// ---------- reading an email: its headers and the start of its text ----------

	/** {sender, subject, text, headers {list-unsubscribe, precedence, list-id}} */
	public static function parse(string $sHeaders, string $sText = '') : array
	{
		$aHeaders = self::headers($sHeaders);
		return array(
			'sender' => self::decode($aHeaders['from'] ?? ''),
			'subject' => self::decode($aHeaders['subject'] ?? ''),
			'text' => \mb_substr(self::text($aHeaders, $sText), 0, 5000),
			'headers' => \array_intersect_key($aHeaders, array_flip(array('list-unsubscribe', 'precedence', 'list-id')))
		);
	}

	/** {lower-case name: value} (the first of each), folded lines joined */
	public static function headers(string $sRaw) : array
	{
		$aOut = array();
		$sRaw = \preg_replace('/\r?\n[ \t]+/', ' ', $sRaw);
		foreach (\preg_split('/\r?\n/', $sRaw) as $sLine) {
			if (\preg_match('/^([!-9;-~]+):[ \t]*(.*)$/', $sLine, $m)) {
				$sName = \strtolower($m[1]);
				isset($aOut[$sName]) || $aOut[$sName] = \trim($m[2]);
			}
		}
		return $aOut;
	}

	private static function decode(string $sValue) : string
	{
		if (!\str_contains($sValue, '=?')) {
			return self::utf8($sValue, 'UTF-8');
		}
		$s = \function_exists('iconv_mime_decode') ? @\iconv_mime_decode($sValue, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') : false;
		return false === $s ? (string) \mb_decode_mimeheader($sValue) : $s;
	}

	private static function utf8(string $s, string $sCharset) : string
	{
		$sCharset = \strtoupper(\trim($sCharset, " \"'")) ?: 'UTF-8';
		if ('UTF-8' === $sCharset || 'US-ASCII' === $sCharset) {
			return \mb_check_encoding($s, 'UTF-8') ? $s : \mb_convert_encoding($s, 'UTF-8', 'ISO-8859-1');
		}
		$r = @\mb_convert_encoding($s, 'UTF-8', $sCharset);
		return false === $r || null === $r ? \mb_convert_encoding($s, 'UTF-8', 'ISO-8859-1') : $r;
	}

	/** Base64 that may be cut short (only the start of a body is fetched): whole groups of four */
	private static function base64(string $s) : string
	{
		$s = (string) \preg_replace('/[^A-Za-z0-9+\/=]/', '', $s);
		return (string) \base64_decode(\substr($s, 0, \intdiv(\strlen($s), 4) * 4));
	}

	private static function param(string $sHeader, string $sName) : string
	{
		return \preg_match('/;\s*' . $sName . '\s*=\s*(?:"([^"]*)"|([^;\s]+))/i', $sHeader, $m) ? ($m[1] ?: $m[2]) : '';
	}

	/** The plain text of a (cut short) body: text/plain, else the HTML without tags */
	private static function text(array $aHeaders, string $sBody, int $iDepth = 0) : string
	{
		$sType = \strtolower(\trim(\explode(';', $aHeaders['content-type'] ?? 'text/plain')[0]));
		if (\str_starts_with($sType, 'multipart/') && $iDepth < 4) {
			$sBoundary = self::param($aHeaders['content-type'] ?? '', 'boundary');
			if ('' === $sBoundary) {
				return '';
			}
			$sHtml = '';
			foreach (\array_slice(\preg_split('/^--' . \preg_quote($sBoundary, '/') . '(?:--)?[ \t]*\r?$/m', $sBody), 1) as $sPart) {
				$aParts = \preg_split('/\r?\n\r?\n/', \ltrim($sPart, "\r\n"), 2);
				$aPartHeaders = self::headers($aParts[0]);
				if (\str_starts_with(\strtolower($aPartHeaders['content-disposition'] ?? ''), 'attachment')) {
					continue;
				}
				$sPartType = \strtolower(\trim(\explode(';', $aPartHeaders['content-type'] ?? 'text/plain')[0]));
				if (\str_starts_with($sPartType, 'multipart/') || 'text/plain' === $sPartType) {
					$s = self::text($aPartHeaders, $aParts[1] ?? '', $iDepth + 1);
					if ('' !== \trim($s) && 'text/plain' === $sPartType) {
						return $s;
					}
					$sHtml = $sHtml ?: $s;
				} else if ('text/html' === $sPartType && '' === $sHtml) {
					$sHtml = self::text($aPartHeaders, $aParts[1] ?? '', $iDepth + 1);
				}
			}
			return $sHtml;
		}
		if ('text/plain' !== $sType && 'text/html' !== $sType) {
			return '';
		}
		$sBody = match (\strtolower(\trim($aHeaders['content-transfer-encoding'] ?? ''))) {
			'quoted-printable' => \quoted_printable_decode($sBody),
			'base64' => self::base64($sBody),
			default => $sBody
		};
		$sBody = self::utf8($sBody, self::param($aHeaders['content-type'] ?? '', 'charset'));
		if ('text/html' === $sType) {
			$sBody = \preg_replace('/<(script|style)\b.*?<\/\1>|<[^>]+>/si', ' ', $sBody);
			$sBody = \html_entity_decode($sBody, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		}
		return \trim((string) \preg_replace('/\s+/u', ' ', $sBody));
	}
}
