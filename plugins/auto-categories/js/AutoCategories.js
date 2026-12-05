/**
 * Automatic categories in the interface, added to SnappyMail's own views (nothing in the core knows of them):
 *  - the folder list: the categories, each one a search of INBOX (keyword=<category>)
 *  - the message list: each email's category, as a coloured label; with a view that has quick filters (a theme can
 *    add them), the categories among them
 *  - an open email: its category, to change in one step (the server learns from it: index.php, AutoCategoriesSet)
 *  - Settings → Categories: which ones to see
 * Names are MESSAGE_TAGS/<keyword> (langs/), so the core's tags and other plugins (simple-rules) name them the same.
 */
(rl => { if (rl) {

	const KEYS = ['bills', 'school', 'bank', 'shipping', 'account', 'social', 'promotions'],
		search = key => 'keyword=' + key,
		name = key => rl.i18n('MESSAGE_TAGS/' + key),
		hidden = ko.observable(rl.settings.get('AutoCategoriesHidden') || []),
		visible = ko.computed(() => KEYS.filter(key => !hidden().includes(key))),
		categoryOf = flags => visible().find(key => flags.includes(key)) || '',
		inbox = () => (rl.app.folderList() || []).find(folder => folder.isInbox()),
		// the link that lists one category: INBOX, searched
		href = key => '#/mailbox/' + (inbox()?.fullNameHash || 'INBOX') + '/' + encodeURI(search(key)),
		selected = key => (rl.app.messageList.listSearch() || '') === search(key) && !!inbox()?.selected(),
		link = key => ({
			key,
			label: name(key),
			href: ko.computed(() => href(key)),
			selected: ko.computed(() => selected(key))
		}),
		links = KEYS.map(link),
		shownLinks = ko.computed(() => links.filter(item => visible().includes(item.key))),

		/** One category instead of the email's current one ('' none): on the server (which learns it), then here */
		setCategory = (message, key) => {
			const folder = message.folder, uid = message.uid;
			rl.pluginRemoteRequest((iError, oData) => {
				if (iError || !oData?.Result?.ok) return;
				const update = item => {
					const flags = item.flags().filter(flag => !KEYS.includes(flag));
					key && flags.push(key);
					item.flags(flags);
				};
				update(message);
				rl.app.messageList().forEach(item => item !== message && item.folder === folder && item.uid == uid && update(item));
			}, 'AutoCategoriesSet', { folder, uid, category: key });
		},

		inject = (templateId, callback) => {
			const template = document.getElementById(templateId);
			template?.content && callback(template.content);
		};

	// a row's label: <div data-bind="autoCategory: flags">
	ko.bindingHandlers.autoCategory = {
		update: (element, fValueAccessor) => {
			const key = categoryOf(ko.unwrap(fValueAccessor()) || []);
			element.textContent = key ? name(key) : '';
			element.hidden = !key;
			key ? element.dataset.category = key : delete element.dataset.category;
		}
	};

	// ---------- the templates, before any view uses them ----------

	inject('MailFolderList', content => {
		const title = Element.fromHTML('<div class="b-categories-title" data-bind="visible: autoCategories().length, text: autoCategoriesTitle"></div>'),
			list = Element.fromHTML(`<ul class="b-categories auto-categories" data-bind="foreach: autoCategories">
				<li><a data-bind="attr: {href: href, 'data-category': key}, css: {selected: selected}"><span class="dot"></span><!-- ko text: label --><!-- /ko --></a></li>
			</ul>`);
		content.querySelector('.b-content')?.append(title, list);
	});

	// On a phone a folder closes the column, so the list shows: a category does the same. SnappyMail's own button
	// (the list's toggleLeft), after the route changed, and only if nothing else closed it already
	document.addEventListener('click', e => {
		const html = document.documentElement;
		e.target.closest?.('.auto-categories a') && html.classList.contains('rl-mobile') && setTimeout(() =>
			html.classList.contains('rl-left-panel-disabled') || document.querySelector('#V-MailMessageList .toggleLeft')?.click());
	});

	inject('MailMessageList', content => content.querySelectorAll('.messageListItem').forEach(row =>
		(row.querySelector('.previewParent') || row.querySelector('.subjectParent'))?.after(
			Element.fromHTML('<div class="categoryParent" data-bind="autoCategory: flags"></div>'))));

	inject('MailMessageView', content => content.querySelector('.messageTags')?.before(Element.fromHTML(
		`<label class="messageCategory"><span data-bind="text: autoCategoryTitle"></span>
			<select data-bind="options: autoCategoryChoices, optionsText: 'label', optionsValue: 'key', value: autoCategory"></select></label>`)));

	// ---------- what those templates use, on their views ----------

	addEventListener('rl-view-model.create', event => {
		const view = event.detail;
		switch (view.viewModelTemplateID) {
			case 'MailFolderList':
				view.autoCategories = shownLinks;
				view.autoCategoriesTitle = rl.i18n('AUTO_CATEGORIES/TITLE');
				break;

			case 'MailMessageList':
				if (view.quickFilters) {
					// the theme's quick filters, then the categories (on a phone, where the folder list is hidden)
					const base = view.quickFilters,
						filters = links.map(item => ({ ...item, label: ko.observable(item.label), phoneOnly: true }));
					view.quickFilters = ko.computed(() => ko.unwrap(base).concat(filters.filter(item => visible().includes(item.key))));
				}
				break;

			case 'MailMessageView':
				view.autoCategoryTitle = rl.i18n('AUTO_CATEGORIES/CATEGORY');
				view.autoCategoryChoices = ko.computed(() => [{ key: '', label: rl.i18n('AUTO_CATEGORIES/NONE') }]
					.concat(visible().map(key => ({ key, label: name(key) }))));
				view.autoCategory = ko.computed({
					read: () => categoryOf(view.message()?.flags() || []),
					write: key => {
						const message = view.message();
						message && key !== categoryOf(message.flags()) && setCategory(message, key);
					}
				});
				break;
		}
	});

	// ---------- Settings → Categories ----------

	class AutoCategoriesSettings
	{
		constructor()
		{
			this.message = ko.observable('');
			this.error = ko.observable(false);
			this.loading = false;
			this.categories = KEYS.map(key => {
				const on = ko.observable(true);
				on.subscribe(() => this.save());
				return { key, label: name(key), on };
			});
		}

		onShow()
		{
			this.loading = true;
			this.categories.forEach(item => item.on(!hidden().includes(item.key)));
			this.loading = false;
			this.message('');
		}

		save()
		{
			if (this.loading) return;
			const list = this.categories.filter(item => !item.on()).map(item => item.key);
			hidden(list);
			rl.pluginRemoteRequest((iError, oData) => {
				const failed = !!(iError || !oData?.Result);
				this.error(failed);
				this.message(rl.i18n(failed ? 'AUTO_CATEGORIES/NOT_SAVED' : 'AUTO_CATEGORIES/SAVED'));
			}, 'AutoCategoriesHide', { hidden: list });
		}
	}

	rl.addSettingsViewModel(AutoCategoriesSettings, 'AutoCategoriesSettingsTab', 'AUTO_CATEGORIES/TAB', 'categories');

}})(window.rl);
