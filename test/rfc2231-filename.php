<?php

// Run with: php test/rfc2231-filename.php
// Attachment names in BODYSTRUCTURE parameters (RFC 2231): a language tag
// ("us-ascii'en-us'..."), sections without "*" (not percent-encoded) and a
// literal "+" (which is not a space) were decoded wrong or lost.

$_ENV['SNAPPYMAIL_INCLUDE_AS_API'] = true;
require dirname(__DIR__) . '/index.php';

function check(bool $condition, string $message): void
{
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

function fileName(array $params): string
{
	$structure = \MailSo\Imap\BodyStructure::NewInstance(
		['application', 'octet-stream', null, null, null, 'base64', '100', null, ['attachment', $params]]
	);
	return $structure ? $structure->FileName() : '';
}

$cases = [
	// RFC 2231 section 4 example, with a language
	"us-ascii'en-us'This%20is%20%2A%2A%2Afun%2A%2A%2A.txt" => 'This is ***fun***.txt',
	"UTF-8''Q1+Q2%20r%C3%A9sum%C3%A9.pdf" => 'Q1+Q2 résumé.pdf',
	"ISO-8859-1''caf%E9.txt" => 'café.txt',
];
foreach ($cases as $value => $want) {
	$got = fileName(['filename*', $value]);
	check($got === $want, "got [{$got}], want [{$want}]");
}

$sections = [
	// RFC 2231 section 4.1 example: the last section is not percent-encoded
	'This is even more ***fun*** isn\'t it!.txt' => [
		'filename*0*', "us-ascii'en'This%20is%20even%20more%20",
		'filename*1*', '%2A%2A%2Afun%2A%2A%2A%20',
		'filename*2', "isn't it!.txt",
	],
	'A long file name that continues here.pdf' => [
		'filename*1', 'continues here.pdf',
		'filename*0', 'A long file name that ',
	],
	'C++ notes 100%.txt' => [
		'filename*0*', "UTF-8''C++%20",
		'filename*1*', 'notes%20',
		'filename*2', '100%.txt',
	],
];
foreach ($sections as $want => $params) {
	$got = fileName($params);
	check($got === $want, "got [{$got}], want [{$want}]");
}

echo 'rfc2231-filename: '.(count($cases) + count($sections))." checks OK\n";
