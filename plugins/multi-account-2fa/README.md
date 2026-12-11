# Multi-Account 2FA

Every additional account asks for its own two-factor code.

SnappyMail only asks for the code of the account you sign in with: an account added with "Add account" opens without its own. This plugin asks for it, once per browser, and switching stays one click afterwards.

- Adding an account needs its password and its current code. Set up 2-step verification on it first, with a direct sign-in.
- On another browser, the first switch asks for the code again. "Remember on this browser" lasts 30 days.
- A new 2FA secret revokes every remembered browser.
- Wrong codes lock linking for a while and are written to the auth log, so fail2ban rules apply.
- Logout signs out of the account in use only, for additional accounts. Each sign-in of the main account starts with no linked accounts.
- **Limitation:** the account signed in first is the main one, and SnappyMail keeps the additional accounts inside its session. Signing out of the main account signs out of all of them. Changing that would mean changing SnappyMail itself.

The server enforces this on the IMAP, SMTP and Sieve login of the additional account.

Requires the **Two Factor Authentication** plugin. If you disable this plugin, also disable additional accounts.

It protects the webmail only: IMAP and SMTP clients still need just the password.

Full documentation and tests: https://github.com/heberholanda/snappymail-multi-account-2fa
