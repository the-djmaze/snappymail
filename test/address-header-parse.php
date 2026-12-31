<?php

// Run with: php test/address-header-parse.php
// From, To and Cc are parsed from the raw header of any incoming message, and
// what comes out is shown as the sender, next to the DKIM and DMARC results for
// the domain the mail servers actually checked. A header that RFC 5322 reads as
// one mailbox must therefore not come out as a different one.
define('APP_VERSION', 'test');
spl_autoload_register(static function (string $class): void {
	if (str_starts_with($class, 'Tachyon\\Util\\')) {
		$file = dirname(__DIR__).'/tachyon/v/0.0.0/app/libraries/tachyon_util/'.strtolower(str_replace('\\', '/', substr($class, 13))).'.php';
	} else {
		$file = dirname(__DIR__).'/tachyon/v/0.0.0/app/libraries/'.str_replace('\\', '/', $class).'.php';
	}
	if (is_file($file)) {
		require_once $file;
	}
});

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

echo "address-header-parse: ok\n";
