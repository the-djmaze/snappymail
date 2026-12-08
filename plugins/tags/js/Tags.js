/**
 * Tags in the interface (index.php says what a tag is). Added to SnappyMail's own views from outside:
 *  - MailFolderList: a «Tags» section under the folders
 *  - MailMessageList: each row's tags
 *  - MailMessageView: the email's tags and a menu to put or take them (in place of the core's «Tags» row)
 *  - Settings → Tags
 */
(rl => { if (rl) {

	const COLORS = ['red', 'orange', 'yellow', 'green', 'teal', 'blue', 'purple', 'pink', 'gray'],
		t = key => rl.i18n('TAGS/' + key),
		// a tag without a name of its own (Thunderbird's $label1…5) is named by SnappyMail's MESSAGE_TAGS translation
		standardName = key => {
			const name = rl.i18n('MESSAGE_TAGS/' + key.toLowerCase());
			return name.startsWith('MESSAGE_TAGS/') ? '' : name;
		},
		STANDARD = ['$label1', '$label2', '$label3', '$label4', '$label5'],
		STANDARD_COLORS = ['red', 'orange', 'green', 'blue', 'purple'],
		// the saved list, named: Thunderbird's five always first, in their order (renamed, hidden, never removed or moved)
		// a name that is only the keyword ("Promotions" for promotions, as an adopted keyword got) is no name of its own
		ownName = tag => tag.name && tag.name.toLowerCase() !== tag.key.toLowerCase() ? tag.name : '',
		isStandard = key => STANDARD.includes(key.toLowerCase()),
		standardFirst = list => STANDARD.map((key, i) => list.find(tag => tag.key.toLowerCase() === key)
			|| { key, name: '', color: STANDARD_COLORS[i], menu: true, list: true })
			.concat(list.filter(tag => !isStandard(tag.key))),
		named = list => standardFirst(list).map(tag => ({ ...tag, name: ownName(tag) || standardName(tag.key) || foundName(tag.key) })),
		// a keyword found on emails, not in the list: itself, with a capital (the person names it in Settings → Tags;
		// only Thunderbird's five have SnappyMail's translations)
		foundName = key => standardName(key) || key.charAt(0).toUpperCase() + key.slice(1),
		// keywords that are tags (not system flags $…, the snooze plugin's Snoozed…, mailbox:…)
		isTagKeyword = key => /^[\p{L}\p{N}_.-]+$/u.test(key) && !/^snoozed/i.test(key),
		// filled once signed in (this file also runs on the sign-in page, and the page does not reload after it)
		tags = ko.observableArray([]),
		ready = (() => {
			let done = false;
			return () => done || !rl.settings.get('Tags') || (done = true, tags(named(rl.settings.get('Tags'))));
		})(),
		byKey = ko.computed(() => new Map(tags().map(tag => [tag.key.toLowerCase(), tag]))),
		// the email's tags, in the order of the list (flags are lowercase in SnappyMail)
		tagsOf = flags => {
			const set = new Set((flags || []).map(flag => String(flag).toLowerCase()));
			return tags().filter(tag => set.has(tag.key.toLowerCase()));
		},
		// a name → a keyword: what Thunderbird does (lowercase, no spaces), letters without accents
		keyOf = name => name.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase()
			.replace(/[^a-z0-9_.-]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 64),
		pill = tag => {
			const el = document.createElement('span');
			el.className = 'tag-pill tag-c-' + tag.color;
			el.textContent = tag.name;
			return el;
		},

		// ---------- the folder you are in, and a tag's link in it ----------

		currentFolder = () => {
			const find = list => {
				for (const folder of list || []) {
					if (folder.selected?.()) return folder;
					const sub = find(folder.subFolders?.());
					if (sub) return sub;
				}
			};
			return find(rl.app.folderList()) || (rl.app.folderList() || []).find(folder => folder.isInbox());
		},
		search = tag => 'keyword=' + tag.key,
		href = tag => '#/mailbox/' + (currentFolder()?.fullNameHash || 'INBOX') + '/' + encodeURI(search(tag)),

		save = list => new Promise((resolve, reject) => rl.pluginRemoteRequest((iError, oData) => {
			const saved = oData?.Result?.tags;
			if (iError || !saved) return reject(new Error(t('NOT_SAVED')));
			tags(named(saved));
			resolve(saved);
		}, 'TagsSave', { tags: list })),

		/** put or take one tag on an email (and on its copies in the list) */
		setTag = (message, key, on) => rl.app.Remote.request('MessageSetKeyword', iError => {
			if (iError) return;
			const lower = key.toLowerCase(),
				update = item => {
					const flags = item.flags().filter(flag => flag !== lower);
					on && flags.push(lower);
					item.flags(flags);
				};
			update(message);
			rl.app.messageList().forEach(item => item !== message && item.folder === message.folder && item.uid == message.uid && update(item));
		}, { folder: message.folder, uids: message.uid, keyword: key, setAction: on ? 1 : 0 }),

		inject = (templateId, callback) => {
			const template = document.getElementById(templateId);
			template?.content && callback(template.content);
		};

	// <div data-bind="tagPills: flags">: the email's tags, coloured
	// (tagPillsInList: only the tags to show in the message list)
	const pills = inList => ({
		update: (element, fValueAccessor) => {
			ready();
			const flags = ko.unwrap(fValueAccessor()) || [], known = byKey(),
				list = tagsOf(flags).filter(tag => !inList || tag.list).concat(inList ? [] :
					// on the open email also the tags not in the list (another program's), grey
					flags.map(String).filter(key => isTagKeyword(key) && !known.has(key.toLowerCase()))
						.map(key => ({ key, name: foundName(key), color: 'gray' })));
			byKey();      // depends on the list too (a renamed tag)
			element.replaceChildren(...list.map(pill));
			element.hidden = !list.length;
		}
	});
	ko.bindingHandlers.tagPills = pills(false);
	ko.bindingHandlers.tagPillsInList = pills(true);

	// ---------- the templates, before any view uses them ----------

	inject('MailFolderList', content => content.querySelector('.b-content')?.append(Element.fromHTML(
		`<div class="b-tags" data-bind="visible: menuTags().length">
			<div class="b-tags-title" data-bind="text: menuTagsTitle"></div>
			<ul class="b-tags-list" data-bind="foreach: menuTags">
				<li><a data-bind="attr: {href: href}, css: {selected: selected}">
					<span class="dot" data-bind="css: 'tag-c-' + color"></span><span data-bind="text: name"></span>
				</a></li>
			</ul>
		</div>`)));

	inject('MailMessageList', content => content.querySelectorAll('.messageListItem').forEach(row =>
		(row.querySelector('.previewParent') || row.querySelector('.subjectParent'))?.after(
			Element.fromHTML('<div class="tagsParent" data-bind="tagPillsInList: flags"></div>'))));

	// SnappyMail's own dropdown (btn, dropdown-menu, li > a), opened by its .show
	inject('MailMessageView', content => content.querySelector('.messageTags')?.before(Element.fromHTML(
		`<div class="tags-row" data-bind="visible: tagsAllowed">
			<span class="tags-row-pills" data-bind="tagPills: message()?.flags"></span>
			<span class="btn-group dropdown tags-row-menu" data-bind="css: {open: tagsMenuOpen}">
				<a class="btn btn-thin btn-transparent tags-row-button" href="#" aria-haspopup="menu"
					data-bind="click: tagsMenuToggle, attr: {'aria-expanded': tagsMenuOpen() ? 'true' : 'false', title: tagsAddLabel}">
					<i class="tags-icon tags-icon-tag"></i> <span data-bind="text: tagsAddLabel"></span>
				</a>
				<menu class="dropdown-menu tags-menu" role="menu" data-bind="css: {show: tagsMenuOpen}">
					<li role="presentation" class="tags-menu-search">
						<input type="text" autocomplete="off"
							data-bind="textInput: tagsFilter, hasFocus: tagsSearchFocus, attr: {placeholder: tagsSearchLabel}, event: {keydown: tagsKey}">
					</li>
					<!-- ko foreach: tagsShown -->
					<li role="presentation" data-bind="css: {other: other}">
						<a href="#" role="menuitemcheckbox" data-bind="click: toggle, attr: {'aria-checked': on ? 'true' : 'false', title: key}">
							<span class="dot" data-bind="css: 'tag-c-' + color"></span><span class="name" data-bind="text: name, css: {on: on}"></span><i class="tags-icon tags-icon-check" data-bind="visible: on"></i>
						</a>
					</li>
					<!-- /ko -->
					<li role="presentation" data-bind="visible: tagsCanCreate">
						<a href="#" data-icon="✚" data-bind="click: tagsCreate, text: tagsCreateLabel"></a>
					</li>
					<li role="presentation" class="dividerbar">
						<a href="#/settings/tags" data-icon="⚙" data-bind="click: tagsMenuClose, text: tagsManageLabel"></a>
					</li>
				</menu>
			</span>
		</div>`)));

	// ---------- what those templates use, on their views ----------

	addEventListener('rl-view-model.create', event => {
		const view = event.detail;
		ready();
		switch (view.viewModelTemplateID) {
			case 'MailFolderList':
				view.menuTagsTitle = t('TITLE');
				view.menuTags = ko.computed(() => tags().filter(tag => tag.menu).map(tag => ({
					...tag,
					href: ko.computed(() => href(tag)),
					selected: ko.computed(() => (rl.app.messageList.listSearch() || '') === search(tag))
				})));
				break;

			// a tag's search says which tag and in which folder (on a phone the folder's name is not on screen)
			case 'MailMessageList': {
				const coreDesc = view.messageListSearchDesc;
				// the tag searched (keyword=…), by its name and colour
				view.tagSearch = ko.computed(() => {
					const found = /^keyword=([^\s]+)$/i.exec(rl.app.messageList.listSearch() || '');
					if (!found) return null;
					const key = decodeURIComponent(found[1]);
					return byKey().get(key.toLowerCase()) || { key, name: foundName(key), color: 'gray' };
				});
				view.messageListSearchDesc = ko.computed(() => {
					const tag = view.tagSearch();
					return tag ? t('SEARCHING').replace('%TAG%', tag.name).replace('%FOLDER%', currentFolder()?.localName?.() || '')
						: coreDesc();
				});
				break;
			}

			// advanced search: its Tag list by the tags' names, in their order (SnappyMail names only Thunderbird's five)
			case 'PopupsAdvancedSearch':
				view.keywords = ko.computed(() => {
					const known = byKey(), found = (currentFolder()?.optionalTags?.() || []).map(String)
						.filter(key => isTagKeyword(key) && !known.has(key.toLowerCase()));
					return [{ value: '', label: '' }].concat(tags().map(tag => ({ value: tag.key, label: tag.name })),
						found.map(key => ({ value: key, label: foundName(key) })));
				});
				break;

			case 'MailMessageView': {
				view.tagsAddLabel = t('BUTTON');
				view.tagsSearchLabel = t('SEARCH');
				view.tagsManageLabel = t('MANAGE');
				view.tagsMenuOpen = ko.observable(false);
				view.tagsSearchFocus = ko.observable(false);
				view.tagsFilter = ko.observable('');
				view.tagsMenuToggle = () => {
					const open = !view.tagsMenuOpen();
					view.tagsFilter('');
					view.tagsMenuOpen(open);
					open && setTimeout(() => view.tagsSearchFocus(true), 0);
				};
				view.tagsMenuClose = () => { view.tagsMenuOpen(false); return true; };
				// the list's tags, then the other tags on this email and on the emails of this folder
				view.tagsShown = ko.computed(() => {
					const message = view.message();
					if (!message) return [];
					const flags = message.flags(), known = byKey(), filter = view.tagsFilter().trim().toLowerCase(),
						item = (tag, other) => {
							const on = flags.includes(tag.key.toLowerCase());
							return { ...tag, other, on, toggle: () => setTag(message, tag.key, !on) };
						},
						others = [...new Set(flags.concat(currentFolder()?.optionalTags?.() || []).map(key => String(key)))]
							.filter(key => isTagKeyword(key) && !known.has(key.toLowerCase()))
							.map(key => item({ key, name: foundName(key), color: 'gray' }, true));
					return tags().map(tag => item(tag, false)).concat(others)
						.filter(tag => !filter || tag.name.toLowerCase().includes(filter) || tag.key.toLowerCase().includes(filter));
				});
				view.tagsCanCreate = ko.computed(() => {
					const name = view.tagsFilter().trim().toLowerCase(), key = keyOf(name);
					return !!key && !byKey().has(key) && !view.tagsShown().some(tag => tag.name.toLowerCase() === name);
				});
				view.tagsCreateLabel = ko.computed(() => t('CREATE').replace('%NAME%', view.tagsFilter().trim()));
				view.tagsCreate = () => {
					const message = view.message(), name = view.tagsFilter().trim(), key = keyOf(name);
					if (!message || !key) return;
					view.tagsFilter('');
					const known = byKey().get(key);
					(known ? Promise.resolve() : save(tags().concat([{ key, name, color: COLORS[tags().length % COLORS.length], menu: true, list: true }])))
						.then(() => setTag(message, known?.key || key, true), () => {});
				};
				// Enter: the only tag left by the search, or a new one; Escape: closed
				view.tagsKey = (vm, event) => {
					if ('Enter' === event.key) {
						const shown = view.tagsShown();
						1 === shown.length ? shown[0].toggle() : view.tagsCanCreate() && view.tagsCreate();
						return false;
					}
					'Escape' === event.key && view.tagsMenuOpen(false);
					return true;
				};
				view.message.subscribe(() => view.tagsMenuOpen(false));
				break;
			}
		}
	});

	// On a phone a folder closes the column, so the list shows: a tag does the same (SnappyMail's own button, the
	// list's toggleLeft, after the route changed, and only if nothing else closed it already)
	document.addEventListener('click', event => {
		const html = document.documentElement;
		event.target.closest?.('.b-tags-list a') && html.classList.contains('rl-mobile') && setTimeout(() =>
			html.classList.contains('rl-left-panel-disabled') || document.querySelector('#V-MailMessageList .toggleLeft')?.click());
	});

	// a click outside the open tags menu closes it
	document.addEventListener('click', event => {
		const open = document.querySelector('.tags-menu.show');
		if (open && !event.target.closest?.('.tags-row-menu')) {
			const view = ko.dataFor(open);
			view?.tagsMenuOpen?.(false);
		}
	}, true);

	// ---------- Settings → Tags ----------

	class TagsSettings
	{
		constructor()
		{
			ready();
			this.t = t;
			this.colorOptions = COLORS.map(color => ({ value: color, label: t('COLOR_' + color.toUpperCase()) }));
			this.rows = ko.observableArray([]);
			this.found = ko.observableArray([]);
			this.newName = ko.observable('');
			// the keyword written on the emails: from the name, unless written here (e.g. «school» for «Scuola»)
			this.newKey = ko.observable('');
			this.newKeyAuto = ko.computed(() => keyOf(this.newName().trim()));
			this.message = ko.observable('');
			this.error = ko.observable(false);
		}

		row(tag)
		{
			const row = {
				key: tag.key,
				// Thunderbird's five: renamed and hidden, never removed or moved
				fixed: isStandard(tag.key),
				name: ko.observable(tag.name),
				color: ko.observable(tag.color),
				menu: ko.observable(!!tag.menu),
				list: ko.observable(!!tag.list)
			};
			['name', 'color', 'menu', 'list'].forEach(field => row[field].subscribe(() => this.save()));
			return row;
		}

		onShow()
		{
			this.rows(tags().map(tag => this.row(tag)));
			this.message('');
			// keywords already on emails here, not in the list: offered (Thunderbird's, a rule's, another webmail's)
			const known = byKey(), folder = currentFolder();
			this.found((folder?.optionalTags?.() || []).filter(key => isTagKeyword(key) && !known.has(key.toLowerCase())));
		}

		save()
		{
			save(this.rows().map(row => ({ key: row.key, name: row.name() === standardName(row.key) || row.name() === foundName(row.key) ? '' : row.name(), color: row.color(), menu: row.menu(), list: row.list() })))
				.then(() => { this.error(false); this.message(t('SAVED')); },
					error => { this.error(true); this.message(error.message); });
		}

		add()
		{
			const name = this.newName().trim(), key = keyOf(this.newKey().trim()) || keyOf(name);
			if (!key || this.rows().some(row => row.key.toLowerCase() === key)) {
				this.error(true);
				key && this.message(t('EXISTS').replace('%KEY%', key));
				return;
			}
			this.newName('');
			this.newKey('');
			this.found.remove(found => found.toLowerCase() === key);
			this.rows.push(this.row({ key, name, color: COLORS[this.rows().length % COLORS.length], menu: true, list: true }));
			this.save();
		}

		adopt(key)
		{
			this.found.remove(key);
			this.rows.push(this.row({ key, name: foundName(key), color: 'gray', menu: true, list: true }));
			this.save();
		}

		/** a row one place up (the order of the menu and of the email's menu), below Thunderbird's five */
		canUp(row)
		{
			const at = this.rows().indexOf(row);
			return !row.fixed && at > 0 && !this.rows()[at - 1].fixed;
		}

		up(row)
		{
			const at = this.rows().indexOf(row);
			if (this.canUp(row)) {
				this.rows.splice(at - 1, 2, row, this.rows()[at - 1]);
				this.save();
			}
		}

		remove(row)
		{
			row.fixed || this.rows.remove(row);
			this.save();
		}
	}

	rl.addSettingsViewModel(TagsSettings, 'TagsSettingsTab', 'TAGS/TAB', 'tags');

	// for other plugins (a filter that puts tags): the list, named and coloured, in its order
	rl.tags = { list: () => (ready(), tags()), observable: tags };

}})(window.rl);
