<?php

/*
 * This file is part of MailSo.
 *
 * (c) 2014 Usenko Timur
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace MailSo\Imap\Enumerations;

/**
 * @category MailSo
 * @package Imap
 * @subpackage Enumerations
 */
//enum FolderType: int
abstract class FolderType
{
	const USER = 0;
	const INBOX = 1;
	const SENT = 2;
	const DRAFTS = 3;
	const JUNK = 4;
	const TRASH = 5;
	const ARCHIVE = 6;

	// https://www.rfc-editor.org/info/rfc9979/#section-8
	const SNOOZED = 7,
	const SCHEDULED = 8,
	const MEMOS = 9,

	// https://www.rfc-editor.org/info/rfc8457#section-3
	const IMPORTANT = 10;

	const FLAGGED = 11;
	const ALL = 13;

	// TODO: SnappyMail
	const TEMPLATES = 19;

	// Kolab
	const CONFIGURATION = 20;
	const CALENDAR = 21;
	const CONTACTS = 22;
	const TASKS    = 23;
	const NOTES    = 24;
	const FILES    = 25;
	const JOURNAL  = 26;
}
