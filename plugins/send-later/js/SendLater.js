/**
 * Send later, in the webmail (index.php and SendLater.php do the rest):
 *  - the composer: «Later» next to «Send»; a few usual times or a day and time, then the email is saved in the
 *    mailbox's "Scheduled" folder and the server is told when (and from which mailbox) it leaves
 *  - an open email in "Scheduled": when it leaves (or that it could not)
 */
(rl => { if (rl) {

	const pad = n => String(n).padStart(2, '0'),
		at = (date, hour) => { const d = new Date(date); d.setHours(hour, 0, 0, 0); return d; },
		inDays = n => { const d = new Date(); d.setDate(d.getDate() + n); return d; },
		localInput = d => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`,
		lang = () => document.documentElement.lang || undefined,
		longWhen = date => new Intl.DateTimeFormat(lang(),
			{ weekday: 'long', day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit' }).format(date),
		t = (key, params) => rl.i18n('SEND_LATER/' + key, params),
		request = (action, params, timeout) => new Promise((resolve, reject) => rl.pluginRemoteRequest((iError, oData) => {
			const result = oData?.Result;
			iError || !result || result.error ? reject(new Error(t('FAILED'))) : resolve(result);
		}, action, params, timeout || 30000)),
		remote = (action, params, timeout) => new Promise((resolve, reject) => rl.app.Remote.request(action, (iError, oData) =>
			iError || !oData?.Result ? reject(new Error(t('FAILED'))) : resolve(oData.Result), params, timeout)),
		// a short line at the bottom for a few seconds
		notice = text => {
			const el = document.createElement('div');
			el.className = 'send-later-notice';
			el.setAttribute('role', 'status');
			el.textContent = text;
			document.body.append(el);
			setTimeout(() => el.classList.add('out'), 3500);
			setTimeout(() => el.remove(), 4200);
		},
		// the folder list again ("Scheduled" is made the first time)
		reloadFolders = () => {
			const Collection = rl.app.folderList()?.constructor;
			Collection?.reviveFromJson && rl.app.Remote.abort('Folders').post('Folders').then(
				data => Collection.reviveFromJson(data?.Result)?.storeIt(), () => {});
		},
		isScheduledFolder = folder => !!folder && folder === scheduledFolder;

	let scheduledFolder = '';

	// ---------- "Send when?" ----------

	class SendLaterPopupView extends rl.pluginPopupView {
		constructor() {
			super('SendLater');
			this.addObservables({ custom: '', error: '' });
			this.presets = ko.observableArray([]);
			this.t = t;
			this.warn = !rl.pluginSettingsGet('send-later', 'server_sends');
			this.fDone = null;
		}

		onShow(done) {
			this.fDone = done;
			this.error('');
			const now = new Date(), day = now.getDay(), list = [];
			now.getHours() < 17 && list.push(['LATER_TODAY', at(now, 18)]);
			list.push(['TOMORROW_MORNING', at(inDays(1), 8)], ['TOMORROW_AFTERNOON', at(inDays(1), 14)]);
			day >= 1 && day <= 4 && list.push(['WEEKEND', at(inDays(6 - day), 9)]);          // Monday to Thursday: Saturday
			list.push(['NEXT_WEEK', at(inDays(((8 - day) % 7) || 7), 8)]);                    // next Monday
			const fmt = new Intl.DateTimeFormat(lang(), { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
			this.presets(list.map(([key, date]) => ({ label: t(key), when: fmt.format(date), date })));
			this.custom(localInput(at(inDays(1), 8)));
		}

		pick(preset) {
			this.choose(preset.date);
		}

		pickCustom() {
			const date = new Date(this.custom());
			isNaN(date) || date <= new Date() ? this.error(t('PAST')) : this.choose(date);
		}

		choose(date) {
			const done = this.fDone;
			this.fDone = null;
			this.close();
			done?.(date);
		}
	}

	// ---------- the composer ----------

	const schedule = compose => {
		if (compose.saving() || compose.sending()) return;
		compose.emptyToError(!compose.to().trim() && !compose.cc().trim() && !compose.bcc().trim());
		compose.attachmentsInProcessError(!!compose.attachmentsInProcess().length);
		compose.attachmentsInErrorError(!!compose.attachmentsInError().length);
		if (compose.attachmentsInProcessError() || compose.attachmentsInErrorError()) {
			compose.attachmentsArea();
		}
		if (compose.emptyToError() || compose.attachmentsInProcessError() || compose.attachmentsInErrorError()) return;
		SendLaterPopupView.showModal([date => {
			// an identity of another of the person's mailboxes leaves from there: another plugin may set
			// rl.sendLaterFrom(identity) → that mailbox's address ('' the open one)
			const from = rl.sendLaterFrom?.(compose.currentIdentity()) || '';
			compose.sendError(false);
			compose.sending(true);
			request('SendLaterFolder', { name: t('FOLDER') })
				.then(r => (scheduledFolder = r.folder, compose.getMessageRequestParams(r.folder, 1)))
				.then(params => remote('SaveMessage', params, 200000))
				.then(saved => saved.uid ? saved : Promise.reject(new Error(t('FAILED'))))
				.then(saved => request('SendLaterSchedule', { folder: saved.folder, uid: saved.uid, from,
					at: Math.floor(date.getTime() / 1000) }))
				.then(() => {
					compose.sending(false);
					reloadFolders();
					rl.app.messageList.reload(true, true);
					notice(t('SCHEDULED', { WHEN: longWhen(date) }));
					compose.close();
				})
				.catch(e => {
					compose.sending(false);
					compose.sendError(true);
					compose.sendErrorDesc(e?.message || String(e));
				});
		}]);
	};

	const inject = (templateId, callback) => {
		const template = document.getElementById(templateId);
		template?.content && callback(template.content);
	};

	inject('PopupsCompose', content => {
		const send = content.querySelector('header [data-bind*="sendCommand"]');
		// a space before, as between SnappyMail's own buttons
		send?.after(' ', Element.fromHTML(`<a class="btn send-later-btn" href="#" data-bind="click: sendLaterClick, css: {disabled: sending}, attr: {title: sendLaterTitle}"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="13" r="8"></circle><path d="M12 9v4l2 2M5 3 2 6M22 6l-3-3"></path></svg><span class="hide-mobile" data-bind="text: sendLaterLabel"></span></a>`));
	});

	// ---------- an open scheduled email: when it leaves ----------

	inject('MailMessageView', content => content.querySelector('#messageItem')?.prepend(Element.fromHTML(
		`<div class="send-later-note" data-bind="visible: $root.sendLaterNote, css: {failed: $root.sendLaterNote()?.failed}"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="13" r="8"></circle><path d="M12 9v4l2 2M5 3 2 6M22 6l-3-3"></path></svg><span data-bind="text: $root.sendLaterNote()?.text"></span></div>`)));

	const bare = id => String(id || '').replace(/^<|>$/g, '').toLowerCase();

	addEventListener('rl-view-model.create', event => {
		const view = event.detail;
		switch (view.viewModelTemplateID) {
			case 'PopupsCompose':
				view.sendLaterClick = () => schedule(view);
				view.sendLaterTitle = t('BUTTON_TITLE');
				view.sendLaterLabel = t('BUTTON');
				break;

			case 'MailMessageView':
				view.sendLaterNote = ko.observable(null);
				view.message.subscribe(message => {
					view.sendLaterNote(null);
					const name = (message?.folder || '').split(/[./]/).pop();
					if (!message || !(isScheduledFolder(message.folder) || /^(scheduled|programmate|programmati)$/i.test(name))) return;
					request('SendLaterList', {}).then(r => {
						const item = (r.emails || []).find(e => bare(e.message_id) === bare(message.messageId));
						item && view.message() === message && view.sendLaterNote({
							text: t(item.failed ? 'FAILED_NOTE' : 'SCHEDULED_FOR', { WHEN: longWhen(new Date(item.at * 1000)) }),
							failed: !!item.failed
						});
					}, () => {});
				});
				break;
		}
	});

}})(window.rl);
