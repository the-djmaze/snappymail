# Login OpenID Connect

Sign in to SnappyMail with an OpenID Connect provider (Pocket ID, Authelia, Authentik, Keycloak…). "Sign in with
<provider>" appears under the usual form, which stays. Two ways to open the mailbox, chosen by its domain:

- **A. The mail server takes the provider's token** (your own Dovecot or Stalwart, with OAUTHBEARER/XOAUTH2 against
  the same provider): no password anywhere. The mailbox is the `email` the provider gives.
- **B. The mail server only takes a password** (typically a hosting provider's): asked once per device, kept
  encrypted for that device.

## How it works (B: a password)

- Authorization code flow with PKCE and state, as a confidential client; the person is the `sub` of the userinfo
  endpoint. `?LoginOidc` starts it, `?LoginOidcCallback` is the redirect URI.
- The first time on a device, the plugin asks for the mailbox's address and password and checks them with the usual
  sign-in (`LoginProcess`, so other plugins such as two-step verification apply). Then it keeps them encrypted for
  **that device**, and the provider is enough there: the credentials go through SnappyMail's one-time SSO hash, with
  `signMe`.
- Another device gives the password once. Optionally (Settings → Sign-in, **off by default**, each person for their
  own mailbox) it can show a QR code instead, scanned by a linked phone: the address in the QR code carries the new
  device's key after the `#`, which browsers never send to a server; the phone sends it with its own cookie, the
  server makes the new device's copy at once and forgets both keys. Nothing secret waits on the server meanwhile: it
  only knows that device X is waiting (5 minutes at most).
- Settings → Sign-in lists the linked devices and removes one (a lost phone) or all of them.

## A: the provider's token

- For the domains in "Sign in with the token for these domains" (`*` for all), the callback keeps the provider's tokens
  for this device (the same per-device encryption as below) and signs in at once, on any device, nothing asked. The
  scope asks for `offline_access` (a refresh token); a provider that gives none stops there with a message.
- When SnappyMail connects to IMAP, SMTP or ManageSieve (`*.before-login`), the access token goes as OAUTHBEARER
  (or XOAUTH2), renewed with the refresh token shortly before it ends. Taken back or ended at the provider: the
  mailbox no longer opens, and the provider's sign-in starts over.
- What SnappyMail keeps as the mailbox's "password" is never sent to the mail server: a value derived from the
  server's secret and the identity, the same on every device, so the data SnappyMail encrypts with it (a contact
  server's password, PGP backups) open anywhere. For that reason **no additional accounts** in mode A: their
  passwords would rest on the server's secret alone. (The login-gmail and login-o365 plugins use the provider's user
  id there, which is not a secret.)
- The mail server checks the token itself. Dovecot 2.4, asking the provider's userinfo endpoint, e.g.:

  ```
  auth_mechanisms {
    plain = yes
    oauthbearer = yes
    xoauth2 = yes
  }
  oauth2 {
    introspection_mode = auth
    introspection_url = https://id.example.com/api/oidc/userinfo
    username_attribute = email
  }
  ```

  Sending: Dovecot's submission service takes the token too, and relays (`submission_relay_host`).

## What is stored, and what opens it

Each device gets a random 32-byte key of its own, in an HttpOnly, SameSite=Lax cookie (`oidc_device`, 400 days,
renewed at each sign-in). Its copy of the password is XChaCha20-Poly1305 with a key derived by HKDF from that
device key, with the server's secret as salt; the identity and the device id are bound in as additional data. One
file per identity under `_data_/_default_/login-oidc/` (0600).

- The server alone (its data **and** its secret), a backup or a stolen disk open nothing: the other half of each key
  is only on the devices.
- A stolen cookie alone opens nothing either: it needs the server's secret.
- Whoever controls the running server sees the password when someone signs in, as with the usual sign-in.

The server's secret: the environment variable `LOGIN_OIDC_SECRET` (preferred: a copy of the data folder alone does not
have it), else the plugin setting. At least 32 random characters, e.g. `openssl rand -hex 32`.

## Setup

1. At the provider: a confidential OIDC client, redirect URI `https://<webmail>/?LoginOidcCallback`, scopes
   `openid email profile` (and `offline_access` for mode A).
2. Admin panel → Extensions → Login OpenID Connect, three groups (each field says what it wants):
   - **At the provider**: the provider's address (issuer, e.g. `https://id.example.com`), client id and secret, the
     text of the button. The callback to register is shown there.
   - **This webmail**: its address as people open it (empty: taken from the request), the server's secret (empty
     when `LOGIN_OIDC_SECRET` is set, see 3).
   - **Opening the mailbox**: for mode A, the domains whose mail server takes the token. When people's email at the
     provider is not their mailbox (a personal address), "Mailbox claim": a claim the provider's admin sets per
     person (Pocket ID: a custom claim, e.g. `mailbox`, released with `profile`). For mode A the mail server must
     read the same claim (Dovecot: `username_attribute`). Who has no such claim uses their email.
3. `LOGIN_OIDC_SECRET` in the environment of PHP. With PHP-FPM (the official Docker image) the environment is not
   passed on by default (`clear_env`): add `env[LOGIN_OIDC_SECRET] = "…"` to the pool's configuration, or use the
   plugin setting.

The redirect back from the provider is a top-level navigation started by another site: the plugin lets only its own
two routes through SnappyMail's Sec-Fetch check, and only as page loads (`filter.http-paths`). Some providers rebuild
the redirect URI as `?LoginOidcCallback=&code=…`: that works too.

## Hooks, for other plugins (none is needed)

| Hook | When |
|---|---|
| `login-oidc.settings (array &$aSettings)` | fill the settings, e.g. from the environment |
| `login-oidc.signed-in (string $sEmail, array $aIdentity)` | someone came in with this identity (`iss`, `sub`, `email`, `name`) |
| `login-oidc.link-error (\Throwable $oError, ?array &$aField)` | the mailbox refused: ask for one more field on the link page (e.g. a two-step code) |
| `login-oidc.mailbox-changed` (listened) `(string $sOld, string $sNew, SensitiveString $oPassword)` | another plugin makes a different mailbox the one the identity opens (e.g. it changes the main account): the device doing it stays linked, the others link again at their next sign-in |
