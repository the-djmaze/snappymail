<?php
// Enable SnappyMail Api and include index file
$_ENV['SNAPPYMAIL_INCLUDE_AS_API'] = true;
require __DIR__ . '/../index.php';

use MailSo\Mail\MailClient;

function check(bool $condition, string $message): void
{
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

function searchThreadUids(array $aUids, array $aThreads, array $aSearched): array
{
	$oMethod = new ReflectionMethod(MailClient::class, 'SearchThreadUids');
	$oMethod->setAccessible(true);
	return $oMethod->invoke(null, $aUids, $aThreads, $aSearched);
}

// The latest reply (14) changed the subject and does not match the search.
// The collapsed row must therefore be represented by 13, and its thread
// list must not contain 14: the GUI uses that list for the count and for
// whole-thread delete/move.
[$aRepresentatives, $aThreads] = searchThreadUids(
	[20, 14, 13, 12, 11, 10],
	[[11, 12, 13, 14], [10], [20]],
	[11, 12, 13]
);
check($aRepresentatives === [13], 'representative is not the most recent matching UID');
check($aThreads === [[11, 12, 13]], 'thread map still contains a non-matching UID');

// Representative order follows the original sorted list, not thread-map
// order, and a matching singleton keeps its own place.
[$aRepresentatives, $aThreads] = searchThreadUids(
	[30, 14, 13, 12, 11, 10],
	[[11, 12, 13, 14], [10], [30]],
	[10, 11, 30]
);
check($aRepresentatives === [30, 11, 10], 'representatives lost the original list order');
check($aThreads === [[11], [10], [30]], 'matching thread maps are wrong');

// A searched UID missing from every thread map is still shown.
[$aRepresentatives, $aThreads] = searchThreadUids(
	[42, 41],
	[[41]],
	[42]
);
check($aRepresentatives === [42], 'uncovered searched UID was dropped');
check($aThreads === [[42]], 'uncovered searched UID has no thread map');

// Cached thread maps can contain string UIDs while SEARCH returns ints.
[$aRepresentatives, $aThreads] = searchThreadUids(
	['14', '13', '12'],
	[['12', '13', '14']],
	[12, 13]
);
check($aRepresentatives === ['13'], 'string/int UID mix broke the representative');
check($aThreads === [['12', '13']], 'string/int UID mix broke the thread map');

echo "thread-search-uids: ok\n";
