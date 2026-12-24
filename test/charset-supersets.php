<?php

// Run with: php test/charset-supersets.php
// Outlook and Exchange send text in code page 936 as "gb2312" and in code page 949
// as "ks_c_5601-1987". Characters that GB2312 and EUC-KR don't have were lost.

$_ENV['SNAPPYMAIL_INCLUDE_AS_API'] = true;
require dirname(__DIR__) . '/index.php';

use MailSo\Base\Utils;

function check(string $got, string $want, string $message): void
{
	if ($got !== $want) {
		throw new RuntimeException("{$message}: got [{$got}], want [{$want}]");
	}
}

$cases = [
	// "皆様 議事録 髙 €" in code page 936
	[['gb2312', 'GB2312', 'gb_2312-80', 'gbk', 'x-gbk'], 'bdd4989420d768cac2e56820f37b2080', '皆様 議事録 髙 €'],
	// "안녕 뷁 똠방각하" in code page 949
	[['ks_c_5601-1987', 'euc-kr', 'EUC-KR'], 'bec8b3e72094ee208c63b9e6b0a2c7cf', '안녕 뷁 똠방각하'],
];
foreach ($cases as [$charsets, $hex, $want]) {
	$raw = hex2bin($hex);
	foreach ($charsets as $charset) {
		check(Utils::ConvertEncoding($raw, $charset, 'utf-8'), $want, "{$charset} text");
		check(Utils::DecodeHeaderValue("=?{$charset}?B?" . base64_encode($raw) . '?='), $want, "{$charset} header");
	}
}

echo "charset-supersets: checks OK\n";
