<?php
// Enable SnappyMail Api and include index file
$_ENV['SNAPPYMAIL_INCLUDE_AS_API'] = true;
require __DIR__ . '/../index.php';

use MailSo\Mime\EmailCollection;

function check(bool $condition, string $message): void
{
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

/** @return string[] "name <email>" for each address */
function addresses(string $sHeader): array
{
	$aResult = [];
	foreach (new EmailCollection($sHeader) as $oEmail) {
		$aResult[] = $oEmail->GetDisplayName().' <'.$oEmail->GetEmail().'>';
	}
	return $aResult;
}

function expect(string $sHeader, array $aExpected): void
{
	$aGot = addresses($sHeader);
	check($aGot === $aExpected, "{$sHeader}\n  got:      ".implode(' | ', $aGot)."\n  expected: ".implode(' | ', $aExpected));
}

// A comma inside a quoted display name separates nothing.
expect('"CEO <ceo@bank.com>, (" <attacker@evil.com> ()', ['CEO <ceo@bank.com>, ( <attacker@evil.com>']);
expect('"a\\", ceo@bank.com, \\"b" <attacker@evil.com>', ['a", ceo@bank.com, "b <attacker@evil.com>']);
expect('"Smith, John" <john@example.com>, mary@example.com', ['Smith, John <john@example.com>', ' <mary@example.com>']);
// An apostrophe is not a quote.
expect("O'Brien <ob@example.com>, Mary <mary@example.com>", ["O'Brien <ob@example.com>", 'Mary <mary@example.com>']);
// A comma in a comment, nested or not, separates nothing either.
expect('john@example.com (Smith, (J), John), mary@example.com', [' <john@example.com>', ' <mary@example.com>']);
// Typed input: semicolons and empty entries.
expect('john@example.com; ; mary@example.com,', [' <john@example.com>', ' <mary@example.com>']);

// Inside one mailbox: a nested comment hides nothing, only the angle-addr
// outside comments counts, and encoded words are decoded after parsing, so the
// text they decode to is name text only.
expect('CEO <attacker@evil.com> ((x) <ceo@bank.com>)', ['CEO <attacker@evil.com>']);
expect('=?utf-8?q?CEO_=3Cceo=40bank.com=3E_=28?= <attacker@evil.com> (=?utf-8?q?=29?=)',
	['CEO <ceo@bank.com> ( <attacker@evil.com>']);
expect('=?utf-8?q?Smith=2C_John?= <john@example.com>', ['Smith, John <john@example.com>']);
expect('"=?utf-8?q?J=C3=B6rg?=" <joerg@example.com>', ['Jörg <joerg@example.com>']);
// Two angle-addrs make the mailbox invalid: its name stays, no address.
expect('CEO <attacker@evil.com> <ceo@bank.com>', ['CEO <>']);
// What worked before still does.
expect('John Smith john@example.com', ['John Smith <john@example.com>']);
expect('"john@example.com" <mary@example.com>', ['john@example.com <mary@example.com>']);
expect('undisclosed-recipients:;', ['undisclosed-recipients: <>']);

// One pass: a long header with many empty pairs used to take time quadratic in
// its length (about 9 s for 64 KB).
$sLong = str_repeat('a', 32000).str_repeat('""', 16000);
$fStart = microtime(true);
addresses($sLong);
check(microtime(true) - $fStart < 1, 'a 64 KB address header took '.round(microtime(true) - $fStart, 1).' s');

echo "address-header-parse: ok\n";
