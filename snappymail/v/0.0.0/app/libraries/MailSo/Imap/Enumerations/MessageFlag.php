<?php

/*
 * This file is part of MailSo.
 *
 * (c) 2014 Usenko Timur
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 *
 * https://www.iana.org/assignments/imap-jmap-keywords/imap-jmap-keywords.xhtml
 */

namespace MailSo\Imap\Enumerations;

/**
 * @category MailSo
 * @package Imap
 * @subpackage Enumerations
 */
//enum MessageFlag: string
abstract class MessageFlag
{
	const
//		RECENT = '\\Recent', // IMAP4rev2 deprecated
		SEEN = '\\Seen',
		DELETED = '\\Deleted',
		FLAGGED = '\\Flagged',
		ANSWERED = '\\Answered',
		DRAFT = '\\Draft',
		// https://datatracker.ietf.org/doc/html/rfc3503
		MDNSENT = '$MDNSent',
		// https://datatracker.ietf.org/doc/html/rfc8457
		IMPORTANT = '$Important',
		// https://datatracker.ietf.org/doc/html/rfc5788
		FORWARDED = '$Forwarded',
		// https://datatracker.ietf.org/doc/html/rfc9051#section-2.3.2
		JUNK = '$Junk',
		NOTJUNK = '$NotJunk',
		PHISHING = '$Phishing',
/*
		// https://www.rfc-editor.org/info/rfc9979/#section-3.1
		$MailFlagBit0
		$MailFlagBit1
		$MailFlagBit2
		// https://www.rfc-editor.org/info/rfc9979/#section-4
		$hasattachment
		$hasnoattachment
		// https://www.rfc-editor.org/info/rfc9979/#section-5
		$hasmemo
		$memo
		// https://www.rfc-editor.org/info/rfc9979/#section-6
		$canunsubscribe
*/
		UNSUBSCRIBED => '$unsubscribed';
}
