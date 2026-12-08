(rl => {

	const
		cfg = () => rl.settings.get('Plugins')?.['virustotal'] || {},
		i18n = (key, replace) => rl.i18n('VIRUSTOTAL/' + key, replace),
		i18nOr = (key, fallbackKey) => {
			const text = i18n(key);
			const fullKey = 'VIRUSTOTAL/' + key;
			if (!text || text === fullKey || text === key) {
				const fallback = i18n(fallbackKey);
				const fullFallback = 'VIRUSTOTAL/' + fallbackKey;
				if (!fallback || fallback === fullFallback || fallback === fallbackKey) {
					return fallbackKey;
				}
				return fallback;
			}
			return text;
		},
		request = (action, params) => new Promise((resolve, reject) =>
			rl.pluginRemoteRequest(
				(iError, oData) => iError ? reject(iError) : resolve(oData?.Result),
				action,
				params
			)
		),
		errorText = result => {
			if (result && result.error) {
				return i18nOr(
					'ERROR_' + String(result.error).toUpperCase().replace(/-/g, '_'),
					'ERROR_FAILED'
				);
			}
			return '';
		},
		openUrl = url => {
			if (url) {
				window.open(url, '_blank', 'noopener,noreferrer');
			}
		},
		formatStats = stats => {
			if (!stats) {
				return i18n('UNKNOWN');
			}
			return i18n('STATS', {
				MALICIOUS: stats.malicious || 0,
				SUSPICIOUS: stats.suspicious || 0,
				UNDETECTED: stats.undetected || 0
			});
		},
		decodeEntities = value => {
			const t = document.createElement('textarea');
			t.innerHTML = String(value || '');
			return t.value;
		},
		isSkipUrl = url => {
			const lower = url.toLowerCase();
			return lower.includes('/unsubscribe')
				|| lower.includes('list-manage')
				|| lower.startsWith('mailto:');
		},
		isHttpUrl = url => {
			if (!url || url.length < 8 || url.length > 2048) {
				return false;
			}
			try {
				const u = new URL(url);
				return 'http:' === u.protocol || 'https:' === u.protocol;
			} catch (e) {
				return false;
			}
		},
		extractAnchorUrls = msg => {
			const html = msg.html() || '';
			const found = [];
			const seen = new Set();
			if (!html) {
				return found;
			}
			const doc = new DOMParser().parseFromString(html, 'text/html');
			doc.querySelectorAll('a[href]').forEach(a => {
				if (found.length >= 25) {
					return;
				}
				let u = decodeEntities(a.getAttribute('href') || '').trim();
				u = u.replace(/[.,;:!?)]+$/, '');
				if (!isHttpUrl(u) || isSkipUrl(u) || seen.has(u)) {
					return;
				}
				seen.add(u);
				found.push(u);
			});
			return found;
		},
		attachmentParams = attachment => ({
			folder: attachment.folder || '',
			uid: String(attachment.uid || ''),
			mimeIndex: String(attachment.mimeIndex || ''),
			file_name: attachment.fileName || 'attachment.bin'
		});

	const showResult = (view, title, body, guiUrl) => {
		view.vtTitle(title);
		view.vtBody(body || '');
		view.vtGuiUrl(guiUrl || '');
		view.vtError('');
		view.vtPanel(true);
	};

	const resetLinkStatuses = view => {
		(view.vtLinks() || []).forEach(item => item.status(''));
	};

	const checkAttachment = async (view, attachment, submit) => {
		view.vtBusy(true);
		view.vtError('');
		view.vtLinks([]);
		try {
			const params = attachmentParams(attachment);
			if (!params.folder || !params.uid) {
				throw new Error(i18nOr('ERROR_BAD_PART', 'ERROR_FAILED'));
			}

			if (submit) {
				if (!cfg().allow_submit) {
					throw new Error(i18nOr('ERROR_SUBMIT_DISABLED', 'ERROR_FAILED'));
				}
				if (!window.confirm(i18n('CONFIRM_SUBMIT'))) {
					return;
				}
				const result = await request('VirusTotalSubmit', params);
				const err = errorText(result);
				if (err) {
					showResult(view, attachment.fileName, err, result?.gui_url || '');
					return;
				}
				showResult(
					view,
					attachment.fileName,
					result.submitted
						? i18n('SUBMITTED', { HASH: result.sha256 || '' })
						: formatStats(result.stats),
					result.gui_url
				);
				return;
			}

			const result = await request('VirusTotalFile', params);
			const err = errorText(result);
			if (err) {
				showResult(view, attachment.fileName, err, result?.gui_url || '');
				return;
			}
			if (result.mode === 'link' || !result.known) {
				showResult(
					view,
					attachment.fileName,
					result.mode === 'link'
						? i18n('LINK_MODE_HINT')
						: i18n('UNKNOWN'),
					result.gui_url
				);
				if (result.mode === 'link') {
					openUrl(result.gui_url);
				}
				return;
			}
			showResult(view, attachment.fileName, formatStats(result.stats), result.gui_url);
		} catch (e) {
			view.vtError(e.message || i18nOr('ERROR_FAILED', 'ERROR_FAILED'));
			view.vtPanel(true);
		} finally {
			view.vtBusy(false);
		}
	};

	const listLinks = view => {
		const msg = view.message();
		if (!msg) {
			return;
		}
		view.vtError('');
		view.vtGuiUrl('');
		view.vtBody('');
		const urls = extractAnchorUrls(msg);
		if (!urls.length) {
			view.vtLinks([]);
			showResult(view, i18n('LINKS'), i18n('NO_LINKS'), '');
			return;
		}
		view.vtLinks(urls.map(url => ({
			url,
			status: ko.observable('')
		})));
		view.vtTitle(i18n('LINKS'));
		view.vtPanel(true);
	};

	const checkOneLink = async (view, item) => {
		if (!item || !item.url || view.vtBusy()) {
			return;
		}
		view.vtBusy(true);
		view.vtError('');
		try {
			const result = await request('VirusTotalUrl', { url: item.url });
			const err = errorText(result);
			if (err) {
				item.status(err);
				return;
			}
			view.vtGuiUrl(result.gui_url || '');
			if (result.mode === 'link') {
				item.status(i18n('LINK_MODE_HINT'));
				openUrl(result.gui_url);
			} else if (!result.known) {
				item.status(i18n('UNKNOWN'));
			} else {
				item.status(formatStats(result.stats));
			}
		} catch (e) {
			item.status(e.message || i18nOr('ERROR_FAILED', 'ERROR_FAILED'));
		} finally {
			view.vtBusy(false);
		}
	};

	rl.addButton('messageView.toolbar', {
		label: 'VIRUSTOTAL/CHECK_LINKS',
		icon: view => view.vtBusy && view.vtBusy() ? 'spinner' : 'lock',
		visible: view => !!view.message && !!view.message(),
		action: view => listLinks(view)
	});

	let panelSlotRegistered = false;
	let attachButtonsInjected = false;

	const injectAttachmentButtons = () => {
		if (attachButtonsInjected) {
			return;
		}
		const template = document.getElementById('MailMessageView');
		if (!template || !template.content) {
			return;
		}
		attachButtonsInjected = true;
		template.content.querySelectorAll('.attachmentItem').forEach(li => {
			if (li.querySelector('.vt-attach-actions')) {
				return;
			}
			const anchor = li.querySelector('.attachmentCalendar, .checkboxAttachment');
			const wrap = Element.fromHTML(`<span class="vt-attach-actions" style="margin-left:0.5em"
				data-bind="visible: download">
				<span class="g-ui-link" data-bind="click: () => $parent.vtCheckAttachment($data), text: $parent.vtCheckLabel"></span>
				<span class="g-ui-link" style="margin-left:0.4em"
					data-bind="visible: $parent.vtAllowSubmit, click: () => $parent.vtSubmitAttachment($data), text: $parent.vtSubmitLabel"></span>
			</span>`);
			if (anchor) {
				anchor.before(wrap);
			} else {
				li.append(wrap);
			}
		});
	};

	addEventListener('rl-view-model.create', e => {
		const view = e.detail;
		if ('MailMessageView' !== view.viewModelTemplateID) {
			return;
		}

		view.vtBusy = ko.observable(false);
		view.vtPanel = ko.observable(false);
		view.vtTitle = ko.observable('');
		view.vtBody = ko.observable('');
		view.vtGuiUrl = ko.observable('');
		view.vtError = ko.observable('');
		view.vtLinks = ko.observableArray([]);
		view.vtHasKey = !!cfg().has_api_key;
		view.vtAllowSubmit = !!cfg().allow_submit;
		view.vtJoinUrl = cfg().join_url || 'https://www.virustotal.com/gui/join-us';
		view.vtKeyUrl = cfg().key_url || 'https://www.virustotal.com/gui/my-apikey';
		view.vtDocsUrl = cfg().docs_url || 'https://docs.virustotal.com/docs/api-overview';
		view.vtCheckLabel = i18n('CHECK');
		view.vtSubmitLabel = i18n('SUBMIT');
		view.vtOpenGuiLabel = i18n('OPEN_GUI');
		view.vtOptionalKey = i18n('OPTIONAL_KEY') + ' ';
		view.vtGetKeyLabel = i18n('GET_API_KEY');
		view.vtCreateAccountLabel = i18n('CREATE_ACCOUNT');
		view.vtDocsLabel = i18n('API_DOCS');
		view.vtOpenGui = () => openUrl(view.vtGuiUrl());
		view.vtClosePanel = () => view.vtPanel(false);
		view.vtCheckAttachment = attachment => checkAttachment(view, attachment, false);
		view.vtSubmitAttachment = attachment => checkAttachment(view, attachment, true);
		view.vtCheckOneLink = item => checkOneLink(view, item);
		view.vtOpenLinkGui = item => {
			if (!item || !item.url) {
				return;
			}
			// Build GUI URL client-side only as a convenience; preferred path is Check.
			const id = btoa(unescape(encodeURIComponent(item.url)))
				.replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/g, '');
			openUrl('https://www.virustotal.com/gui/url/' + id);
		};

		view.message.subscribe(() => {
			view.vtPanel(false);
			view.vtError('');
			view.vtBody('');
			view.vtTitle('');
			view.vtGuiUrl('');
			view.vtLinks([]);
			resetLinkStatuses(view);
		});

		injectAttachmentButtons();

		if (!panelSlotRegistered) {
			panelSlotRegistered = true;
			rl.addToSlot('messageView.beforeBody', 'VirusTotalPanel', v => v);
		}
	});

})(window.rl);
