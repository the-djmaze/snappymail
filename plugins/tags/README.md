# Tags

The IMAP keywords SnappyMail already sets (the "Tags" row of an open email), made visible like folders, with the
person's names and colours:

- **Folder list**: a "Tags" section; a tag is a search of the open folder (`keyword=<tag>`), as Thunderbird's quick
  filter does. The description under the search field says the tag and the folder.
- **Message list**: the email's tags as coloured labels.
- **An open email**: its tags, and a menu to search, put, take and create tags (also the keywords found on the
  folder's emails that are not in the list yet).
- **Settings → Tags**: name, colour, and whether a tag shows in the folder list and in the message list (each on
  its own); reorder; add one (its keyword is chosen from the name, or written by hand); adopt a keyword found on
  emails. Thunderbird's five (`$label1`…`$label5`) are always there, first: they can be renamed and hidden, not
  removed or moved.
- **Advanced search**: the Tag list shows the names.

A tag is only a keyword on the email: any IMAP client (Thunderbird's tags) or a Sieve rule (`addflag`) sees and
sets the same. The list of tags with names and colours is kept per user in SnappyMail's
user settings. Only `$label1`…`$label5` are translated (SnappyMail's `MESSAGE_TAGS`); every other name is the
person's.

The pages and menus use SnappyMail's own pieces (table, e-checkbox, btn, dropdown-menu), so every theme draws them;
the CSS only adds the tags' colours and the layout.

For other code, such as a Sieve editor that offers "add tag" as an action, the plugin exposes the list with names
and colours: `rl.tags.list()` returns `[{ key, name, color, menu, list }]`, and `rl.tags.observable` is the same as
a knockout observable. Without the plugin, `rl.tags` is undefined.

Needs the IMAP server to allow keywords (`PERMANENTFLAGS` with `\*`), as SnappyMail's own Tags row does.
