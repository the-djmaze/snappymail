(rl => { if (rl) {

	const templateId = 'PopupsCompose',

		i18n = key => rl.i18n('SCHEDULED_SEND/' + key),

		// Value for <input type="datetime-local">, in the time zone of the browser
		toLocalInput = date =>
			new Date(date.getTime() - date.getTimezoneOffset() * 60000).toISOString().slice(0, 16),

		// FolderType.Drafts
		draftsFolder = () => {
			let result = '';
			const walk = folders => folders.forEach(folder => {
				if (3 === folder.type?.()) {
					result = folder.fullName;
				}
				folder.subFolders?.().length && walk(folder.subFolders());
			});
			walk(rl.app.folderList() || []);
			return result;
		},

		errorText = (iError, data) =>
			data?.messageAdditional || data?.message || data?.ErrorMessage || i18n('ERROR') + ' (' + iError + ')';

	/**
	 * Composer
	 *
	 * Scheduling runs the normal send command, so all its checks, its error
	 * handling and what it does on success are reused. Only the request is
	 * changed: it goes to the plugin, which stores the message instead of
	 * sending it.
	 */

	// {at, view} while the send command runs for a scheduled message
	let pending = null,
		patched = false;

	const
		doc = document,
		pad = n => (n < 10 ? '0' : '') + n,
		toDateInput = d => d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()),
		toTimeInput = d => pad(d.getHours()) + ':' + pad(d.getMinutes()),
		locale = () => doc.documentElement.lang || undefined,
		sameDay = (a, b) => toDateInput(a) === toDateInput(b),
		shortDate = date => date.toLocaleString(locale(), sameDay(date, new Date)
			? {hour: '2-digit', minute: '2-digit'}
			: {weekday: 'short', hour: '2-digit', minute: '2-digit'}),
		longDate = date => date.toLocaleString(locale(),
			{weekday: 'long', day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit'}),

		// The choices of the menu, without those that make no sense right now
		presets = () => {
			const now = new Date,
				day = (offset, hour) => new Date(now.getFullYear(), now.getMonth(), now.getDate() + offset, hour, 0),
				inOneHour = new Date(Math.ceil((now.getTime() + 3600000) / 300000) * 300000),
				evening = day(0, 18),
				// Days until next Monday, 7 when today is Monday
				toMonday = (8 - now.getDay()) % 7 || 7,
				list = [['IN_ONE_HOUR', inOneHour]];
			// Not when it is the same as "in one hour", or over
			evening - now > 5400000 && list.push(['THIS_EVENING', evening]);
			list.push(['TOMORROW_MORNING', day(1, 8)]);
			// Tomorrow morning already is Monday morning
			toMonday > 1 && list.push(['MONDAY_MORNING', day(toMonday, 8)]);
			return list.map(([key, date]) => ({
				label: i18n(key),
				hint: shortDate(date),
				at: Math.floor(date.getTime() / 1000)
			}));
		},

		toast = at => {
			doc.getElementById('scheduled-send-toast')?.remove();
			const el = Element.fromHTML('<div id="scheduled-send-toast" role="status">'
				+ '<span></span><a href="#/settings/scheduled-send"></a><a class="scheduled-send-toast-close">✖</a></div>');
			el.children[0].textContent = i18n('SCHEDULED_FOR').replace('%DATE%', longDate(new Date(at * 1000)));
			el.children[1].textContent = i18n('VIEW_LIST');
			el.addEventListener('click', e => e.target.closest('a') && el.remove());
			doc.body.append(el);
			setTimeout(() => el.remove(), 10000);
		},

		patchRemote = () => {
			if (!patched) {
				patched = true;
				const Remote = rl.app.Remote,
					request = Remote.request;
				Remote.request = function(action, callback, params, ...rest) {
					if ('SendMessage' === action && pending) {
						const {at, view} = pending;
						pending = null;
						params = Object.assign({}, params, {scheduledAt: at});
						action = 'PluginScheduledSendAdd';
						const done = callback;
						callback = (iError, data) => {
							if (iError) {
								// Nothing was sent: say so next to the date, not on the Send button
								view.sending(false);
								view.scheduledSendFailed(at, errorText(iError, data));
							} else {
								done(iError, data);
								toast(at);
							}
						};
					}
					return request.call(this, action, callback, params, ...rest);
				};
			}
		};

	addEventListener('rl-view-model.create', e => {
		if (templateId === e.detail.viewModelTemplateID) {
			const view = e.detail, // ComposePopupView
				header = doc.getElementById(templateId).content.querySelector('header'),
				sendButton = header?.querySelector('.btn');
			if (!sendButton) {
				return;
			}

			view.scheduledSendPresets = ko.observableArray();
			view.scheduledSendOpen = ko.observable(false);
			view.scheduledSendDate = ko.observable('');
			view.scheduledSendTime = ko.observable('');
			view.scheduledSendMin = ko.observable('');
			view.scheduledSendError = ko.observable('');

			const schedule = at => {
					if (!view.sending() && !view.saving()) {
						view.scheduledSendError('');
						patchRemote();
						pending = {at: at, view: view};
						view.sendCommand();
						// The checks of the send command failed: nothing is requested
						if (view.sending()) {
							return true;
						}
						pending = null;
					}
					return false;
				},
				fill = date => {
					view.scheduledSendMin(toDateInput(new Date));
					view.scheduledSendDate(toDateInput(date));
					view.scheduledSendTime(toTimeInput(date));
				};

			// The menu opens: its choices depend on the current time
			view.scheduledSendRefresh = () => {
				view.scheduledSendPresets(presets());
				view.scheduledSendOpen(false);
				return true;
			};

			view.scheduledSendPreset = preset => schedule(preset.at);

			view.scheduledSendCustom = () => {
				const now = new Date;
				view.scheduledSendError('');
				// Tomorrow morning
				view.scheduledSendDate()
				|| fill(new Date(now.getFullYear(), now.getMonth(), now.getDate() + 1, 8, 0));
				view.scheduledSendMin(toDateInput(now));
				view.scheduledSendOpen(true);
			};

			view.scheduledSendClose = () => view.scheduledSendOpen(false);

			view.scheduledSendConfirm = () => {
				const at = Math.floor(
					new Date(view.scheduledSendDate() + 'T' + view.scheduledSendTime()).getTime() / 1000);
				if (!at || at * 1000 <= Date.now()) {
					view.scheduledSendError(i18n('ERROR_PAST'));
				} else {
					// Stays open when the message is not ready, such as no recipient
					schedule(at) && view.scheduledSendOpen(false);
				}
			};

			view.scheduledSendFailed = (at, error) => {
				fill(new Date(at * 1000));
				view.scheduledSendError(error);
				view.scheduledSendOpen(true);
			};

			// The message could not be built: nothing is requested either
			view.sending.subscribe(value => value || (pending = null));

			// [ Send ][▾]
			const group = Element.fromHTML(`
			<div class="btn-group dropdown scheduled-send" data-bind="registerBootstrapDropdown: true">
				<a class="btn dropdown-toggle" data-bind="click: scheduledSendRefresh"
					data-i18n="[title]SCHEDULED_SEND/BUTTON">▾</a>
				<menu class="dropdown-menu" role="menu">
					<!-- ko foreach: scheduledSendPresets -->
					<li role="presentation">
						<a href="#" tabindex="-1" data-bind="click: $root.scheduledSendPreset">
							<span data-bind="text: label"></span>
							<small data-bind="text: hint"></small>
						</a>
					</li>
					<!-- /ko -->
					<li class="dividerbar" role="presentation">
						<a href="#" tabindex="-1" data-bind="click: scheduledSendCustom"
							data-i18n="SCHEDULED_SEND/CUSTOM"></a>
					</li>
				</menu>
				<div class="scheduled-send-panel" data-bind="visible: scheduledSendOpen">
					<a class="scheduled-send-panel-close" data-bind="click: scheduledSendClose">✖</a>
					<strong data-i18n="SCHEDULED_SEND/BUTTON"></strong>
					<div>
						<input type="date" data-bind="value: scheduledSendDate, attr: {min: scheduledSendMin}">
						<input type="time" data-bind="value: scheduledSendTime">
					</div>
					<div class="scheduled-send-panel-error"
						data-bind="visible: scheduledSendError, text: scheduledSendError"></div>
					<a class="btn btn-success" data-bind="click: scheduledSendConfirm"
						data-i18n="SCHEDULED_SEND/CONFIRM"></a>
				</div>
			</div>`);
			sendButton.replaceWith(group);
			group.prepend(sendButton);
		}
	});

	addEventListener('rl-vm-visible', e => {
		if (templateId === e.detail.viewModelTemplateID) {
			e.detail.scheduledSendOpen?.(false);
			e.detail.scheduledSendError?.('');
			e.detail.scheduledSendDate?.('');
			pending = null;
		}
	});

	/**
	 * Settings > Scheduled
	 */

	class ScheduledSendUserSettings
	{
		constructor()
		{
			this.loading = ko.observable(false);
			this.configured = ko.observable(true);
			this.error = ko.observable('');
			this.notice = ko.observable('');
			this.list = ko.observableArray();
		}

		onShow()
		{
			this.error('');
			this.notice('');
			this.load();
		}

		load()
		{
			this.loading(true);
			rl.pluginRemoteRequest((iError, data) => {
				this.loading(false);
				if (iError) {
					this.error(errorText(iError, data));
				} else {
					this.configured(!!data.Result.configured);
					this.list((data.Result.list || []).map(job => Object.assign(job, {
						date: new Date(job.at * 1000).toLocaleString(),
						failed: 'failed' === job.state,
						status: i18n('failed' === job.state ? 'STATE_FAILED' : (job.tries ? 'STATE_RETRY' : 'STATE_PENDING')),
						busy: ko.observable(false)
					})));
				}
			}, 'ScheduledSendList');
		}

		run(job, action, notice)
		{
			if (!job.busy()) {
				job.busy(true);
				this.error('');
				this.notice('');
				rl.pluginRemoteRequest((iError, data) => {
					job.busy(false);
					if (iError) {
						this.error(errorText(iError, data));
					} else {
						this.notice(i18n(notice));
					}
					this.load();
				}, action, {id: job.id, folder: draftsFolder()}, 120000);
			}
		}

		cancel(job)
		{
			this.run(job, 'ScheduledSendCancel', 'CANCELLED');
		}

		sendNow(job)
		{
			this.run(job, 'ScheduledSendNow', 'SENT');
		}
	}

	rl.addSettingsViewModel(ScheduledSendUserSettings, 'ScheduledSendUserSettings',
		'SCHEDULED_SEND/TAB', 'scheduled-send');

}})(window.rl);
