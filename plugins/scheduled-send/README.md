# Scheduled Send

Send a message later: in the composer, choose a date and time instead of sending now.
The message is kept on the server and a cron job sends it, also when you are logged out.

Users get:

- a "Send later" menu attached to "Send" in the composer, with shortcuts
  (in 1 hour, this evening, tomorrow morning, Monday morning) and a date
  and time picker;
- a "Scheduled" tab in the settings that lists the waiting messages, where each one can be
  sent now or cancelled. A cancelled message goes back to the Drafts folder.

## Requirements

- PHP sodium extension.
- A cron job (or any scheduler) that can call the webmail over HTTP every minute.
- Accounts that log in with a user name and a password. See [Limits](#limits).

## Setup

1. Enable the extension in the admin panel.
2. Open the new "Scheduled Send" tab of the admin panel and create the cron secret.
   It is shown once, with the line to add to the crontab.
3. Add that line to the crontab of any user on any machine that can reach the webmail:

```
* * * * * curl -fsS -m 300 -H "X-Scheduled-Send-Secret: THE_SECRET" "https://webmail.example.com/?ScheduledSendCron" >/dev/null
```

To keep the secret out of the crontab, put the header in a file that only the cron user
can read and use `-H @/path/to/file` (curl 7.55 or newer).

Until the secret is created, users cannot schedule messages.

The call answers with one line, for example `sent=1 retry=0 failed=0 left=0`.
`left` counts the messages that are due but were kept for the next run: a run starts no
new sending after 45 seconds. A run may still last longer than that, so check that the
timeouts of PHP-FPM (`request_terminate_timeout`) and of the web server
(`fastcgi_read_timeout`, `proxy_read_timeout`) allow a few minutes.

Only one run works at a time; a call made during another one answers `busy`.

## How it works

When a message is scheduled, it is built exactly as if it was sent: attachments, signing,
encryption and the other extensions are applied. Just before the connection to the SMTP
server the extension stores it and stops the sending.

Each message is a directory in `data/_data_/_default_/scheduled-send/jobs/`:

| File | Content | Protection |
|---|---|---|
| `meta.json` | owner, time, state, tries, last error | none |
| `mime.bin` | the message | encrypted, key derived from `data/SALT.php` |
| `info.bin` | sender, recipients, subject, folders | encrypted, same key |
| `cred.bin` | the IMAP and SMTP credentials of the account | sealed, see below |

When a message is due, the cron run moves its directory to `sending/` (a job can only be
taken once), sends the message, stores the copy in the Sent folder and flags the message
that was answered or forwarded. The `Date` header is set to the time of the real sending.

A failure before the message data is sent is tried again after 1, 5, 15, 60 and 180
minutes; then the message is marked as failed and stays in the list of the user with the
error. A message that is too big for the SMTP server fails at once, without retry.
A failure during or after the message data is never tried again automatically,
because the message may have been delivered: the user decides to send it again or not.
If the message is sent but the copy cannot be stored in the Sent folder, this is only
written to the log.

## Security

The server has to keep the password of the account until the message is sent.

- The credentials are sealed with a public key (libsodium sealed box). The private key is
  derived from the cron secret, which the server does not store. So the files in `data/`
  are not enough to read a password: a leaked backup or a file disclosure does not give
  them away.
- Someone who can run code on the web server can still catch the secret at the next cron
  call, and with it open the credentials of the waiting messages.
- The messages themselves are encrypted with a key derived from `data/SALT.php`, which is
  on the same disk: this only protects against a leak of the queue directory alone.
- The credentials are sealed again at each successful login, so a changed password does
  not break the waiting messages. This is only done for the main account.
- Everything about a message is removed as soon as it is sent or cancelled.
- Creating a new cron secret makes the waiting messages unsendable: their owners have to
  cancel them and schedule them again.

## Limits

- Accounts whose login depends on the session are not supported: OAuth (Gmail, Office
  365), single sign-on, proxy authentication. Their messages fail when they are due and
  show the error in the list.
- Domains that send with PHP `mail()` are not supported.
- A signed or encrypted message is sealed when it is scheduled. Once cancelled it is back
  in Drafts as it was built, and cannot be edited anymore.
- "Send now" and "Cancel" need the account that scheduled the message to be the current
  one.
- The precision is the one of the cron job.

## Settings

| Setting | Default |
|---|---|
| Maximum delay (days) | 365 |
| Maximum scheduled messages per user | 50 |
| Maximum size of the scheduled messages per user (MB) | 200 |
