# Send later

A **Later** button next to **Send** in the composer: a few usual times (later today, tomorrow morning or afternoon,
this weekend, next week) or a day and time. The email is saved, as a draft with its Bcc and attachments, in the
mailbox's "Scheduled" folder (named in the interface's language: "Programmate" in Italian; made the first time), and
leaves at that time:

- through the SMTP server of the mailbox it is from, without its Bcc header and draft headers, dated when it leaves;
- a copy goes to that mailbox's Sent folder and it leaves "Scheduled".

Deleting it from "Scheduled" before then cancels it. After 5 failed tries it stays there, starred. Once the server
took it, it is never sent again. An open scheduled email says when it leaves.

## Who sends it

The webmail session of that mailbox: before each message list, at most every 30 seconds. So with the webmail closed
nothing leaves, unless something else calls `SendLater::due($imap, $email, $smtpOf, $imapOf)` (e.g. a
timer, signed in as the mail server's master user). The webmail keeps no password, so it cannot do it alone.

The "Send later" window says so, unless the plugin setting **server_sends** is on (turn it on only when such a timer
runs).

## Other mailboxes

Another plugin may set `rl.sendLaterFrom = identity => address` in the browser: an identity it gives an address for
leaves from that mailbox. The PHP hook `send-later.account (string $from, ?Account &$account)` must then give
its account (checked when the email is scheduled, and when it is sent). Without them, only the open mailbox's own
emails are scheduled.

## What it keeps

`APP_PRIVATE_DATA/send-later/<sha1 of the address>.json`: per email (by Message-ID) its folder, the mailbox it is
from, the time, the tries.
