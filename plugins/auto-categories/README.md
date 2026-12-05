# Automatic categories

Each new email in INBOX gets a category, as an IMAP keyword: `bills`, `school`, `bank`, `shipping`, `account`,
`social`, `promotions`, or none. When someone changes an email's category, the next emails from that sender follow.
No service to run: it works when the webmail is opened.

## How it sorts

Three voices, strongest first (`Classifier.php`):

1. **The sender**: emails from an address someone already corrected go where they were put; after two addresses of
   one domain taught the same, the whole domain does.
2. **Learned words**: a small naive Bayes over sender, subject and the start of the text, trained on the corrections
   (from 6 of them, and only when clearly sure).
3. **Rules**: words that mean "bill", "school", "bank", "parcel", "account", "social", "advertising", and headers
   (`List-Unsubscribe`, `Precedence: bulk` → advertising; the big social networks' domains → social). The words are
   Italian: for another language, add its words to the tables in `Classifier.php`.

An email that already has one of the categories (put by a Sieve rule, by another client) is left as it is.

## When it runs

- When the webmail loads a message list (in any folder), at most every 30 seconds per mailbox, up to 50 new emails at
  a time: emails that arrived with the webmail closed are sorted when it is opened. The list that is loading already
  shows them sorted.
- The first time: the emails of the last 30 days (setting "first_days"; 0: only the new ones).
- Corrections: the emails sorted in the last 30 days are watched; a category changed in any client that sets IMAP
  keywords (or taken off: "none") is learned at the next look. The JSON action `AutoCategoriesSet {folder, uid,
  category}` sets the category of an email and learns it at once (the menu in an open email uses it).

## What it keeps

Per mailbox, in SnappyMail's storage (`storage/<domain>/<user>/`): `auto-categories-state` (where it got to, the
emails it watches) and `auto-categories-brain` (the senders it remembers and the latest 3000 corrections). Nothing
leaves the server.

## Needs

A server that keeps custom keywords in INBOX (`\*` in `PERMANENTFLAGS`: Dovecot, Cyrus, most do); without, nothing is
tagged.

## In the webmail

`js/AutoCategories.js` adds to SnappyMail's views, without changes to the core:
- the folder list: the categories, each a search of INBOX (`keyword=<category>`);
- the message list: each email's category as a coloured label (`css/`); with a theme that has quick filters
  (`quickFilters` on the view), the categories among them;
- an open email: a «Category» menu next to the tags;
- Settings → Categories: which ones to see (the plugin's user settings; the others are hidden, the emails keep them);
- with a rules plugin that runs the hook `simple-rules.labels` (none ships with SnappyMail yet): a rule can give a
  category.

The names are in `langs/` under `MESSAGE_TAGS`, so SnappyMail's tags and other plugins name them the same.

## Tests

    php tests/classifier_test.php
