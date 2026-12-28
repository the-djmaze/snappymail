(rl => {
	if (!rl || !window.ko) {
		return;
	}

	const ko = window.ko;
	const CLIENT_TIMEOUT_MS = 25000;
	const STREAM_TIMEOUT_MS = 35000;

	const L = (key, fallback) => {
		const full = 'AI_SUITE/' + key;
		const val = rl.i18n(full);
		return val && val !== full ? val : fallback;
	};

	const loggedIn = () => !!rl.settings?.get?.('Auth');

	const basePath = () => (document.location.pathname || '/').replace(/\/+$/, '');
	const jsonEndpointUrl = () => `${basePath()}/?/Json/&q[]=/0/`;
	const partEndpointUrl = name => `${basePath()}/?/${name}`;

	const koComputable = fn => (ko.computed ? ko.computed(fn) : ko.pureComputed(fn));

	// Shared feature availability & cross-feature "Reply with AI" handoff
	const featureState = {
		summary: ko.observable(rl.pluginSettingsGet?.('ai-suite', 'summary_enabled') !== false),
		draft: ko.observable(rl.pluginSettingsGet?.('ai-suite', 'draft_enabled') !== false),
		qa: ko.observable(rl.pluginSettingsGet?.('ai-suite', 'qa_enabled') !== false),
		hasWebhook: ko.observable(!!rl.pluginSettingsGet?.('ai-suite', 'has_webhook'))
	};

	window.addEventListener('ai-suite-settings-updated', ev => {
		sessionCache.clear();
		const s = ev?.detail || {};
		if (Object.prototype.hasOwnProperty.call(s, 'summary_enabled')) {
			featureState.summary(!!s.summary_enabled);
		}
		if (Object.prototype.hasOwnProperty.call(s, 'draft_enabled')) {
			featureState.draft(!!s.draft_enabled);
		}
		if (Object.prototype.hasOwnProperty.call(s, 'qa_enabled')) {
			featureState.qa(!!s.qa_enabled);
		}
		if (Object.prototype.hasOwnProperty.call(s, 'has_webhook')) {
			featureState.hasWebhook(!!s.has_webhook);
		} else if (Object.prototype.hasOwnProperty.call(s, 'webhook_url')) {
			featureState.hasWebhook('' !== String(s.webhook_url || '').trim());
		}
	});

	let pendingComposeIntent = null;

	/**
	 * Aborts-aware JSON plugin request matching SnappyMail CSRF headers (Sec 9.3.1).
	 */
	const remoteCall = (action, params = {}, timeoutMs = CLIENT_TIMEOUT_MS, externalSignal = null) => {
		const controller = new AbortController();
		const onExternalAbort = () => controller.abort(new DOMException('Aborted', 'AbortError'));
		if (externalSignal) {
			if (externalSignal.aborted) {
				return Promise.reject(new DOMException('Aborted', 'AbortError'));
			}
			externalSignal.addEventListener('abort', onExternalAbort, { once: true });
		}

		const timerId = timeoutMs > 0
			? setTimeout(() => controller.abort(new DOMException('Timeout', 'TimeoutError')), timeoutMs)
			: 0;

		const payload = Object.assign({ Action: 'Plugin' + action }, params || {});
		return rl.fetchJSON(jsonEndpointUrl(), { method: 'POST', signal: controller.signal }, payload)
			.then(data => {
				if (data && data.Result) {
					return data.Result;
				}
				const err = new Error(data?.message || data?.Result?.error_message || 'Request failed');
				err.code = data?.code || 0;
				throw err;
			})
			.catch(err => {
				if (controller.signal.aborted && (!err || err.name !== 'TimeoutError')) {
					const abortErr = new Error(controller.signal.reason?.message === 'Timeout' ? 'Request timed out after 15 seconds.' : 'Request cancelled.');
					abortErr.aborted = controller.signal.reason?.message !== 'Timeout';
					abortErr.timeout = controller.signal.reason?.message === 'Timeout';
					throw abortErr;
				}
				throw err;
			})
			.finally(() => {
				if (timerId) {
					clearTimeout(timerId);
				}
				if (externalSignal) {
					externalSignal.removeEventListener('abort', onExternalAbort);
				}
			});
	};

	/**
	 * Streams SSE frames from ./?/PluginAiQa with AbortController cancellation.
	 */
	const streamQaRequest = async (payload, onFrame, externalSignal = null) => {
		const controller = new AbortController();
		const onExternalAbort = () => controller.abort(new DOMException('Aborted', 'AbortError'));
		if (externalSignal) {
			if (externalSignal.aborted) {
				throw new DOMException('Aborted', 'AbortError');
			}
			externalSignal.addEventListener('abort', onExternalAbort, { once: true });
		}

		const timerId = setTimeout(() => controller.abort(new DOMException('Timeout', 'TimeoutError')), STREAM_TIMEOUT_MS);
		try {
			const response = await rl.fetch(partEndpointUrl('PluginAiQa'), {
				method: 'POST',
				signal: controller.signal
			}, payload);

			if (!response.ok) {
				throw new Error('HTTP ' + response.status);
			}
			if (!response.body || !response.body.getReader) {
				const txt = await response.text();
				txt.split(/\r?\n/).forEach(line => {
					const t = line.trim();
					if (t.startsWith('data:')) {
						try {
							onFrame(JSON.parse(t.slice(5).trim()));
						} catch { /* ignore */ }
					}
				});
				return;
			}

			const reader = response.body.getReader();
			const decoder = new TextDecoder();
			let buffer = '';
			while (true) {
				const { done, value } = await reader.read();
				if (value) {
					buffer += decoder.decode(value, { stream: true });
				}
				let nlIdx;
				while ((nlIdx = buffer.indexOf('\n')) !== -1) {
					const line = buffer.slice(0, nlIdx).trim();
					buffer = buffer.slice(nlIdx + 1);
					if (line.startsWith('data:')) {
						const rawJson = line.slice(5).trim();
						if (rawJson && rawJson !== '[DONE]') {
							try {
								onFrame(JSON.parse(rawJson));
							} catch { /* skip malformed frame */ }
						}
					}
				}
				if (done) {
					break;
				}
			}
		} finally {
			clearTimeout(timerId);
			if (externalSignal) {
				externalSignal.removeEventListener('abort', onExternalAbort);
			}
		}
	};

	const escapeHtml = text => String(text || '')
		.replace(/&/g, '&amp;')
		.replace(/</g, '&lt;')
		.replace(/>/g, '&gt;')
		.replace(/"/g, '&quot;');

	const formatIcsDate = dateStr => {
		const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(dateStr || '').trim());
		if (m) {
			return `${m[1]}${m[2]}${m[3]}`;
		}
		const d = new Date(Date.now() + 86400000);
		return d.toISOString().slice(0, 10).replace(/-/g, '');
	};

	const buildIcsContent = (items, emailSubject) => {
		const stamp = new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d+Z$/, 'Z');
		const lines = [
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//SnappyMail//AI Suite//EN',
			'CALSCALE:GREGORIAN'
		];

		items.forEach((item, idx) => {
			const dt = formatIcsDate(item.due_date);
			const summary = String(item.task || 'Email Action Item').replace(/[\r\n]+/g, ' ');
			const desc = `Assignee: ${item.assignee || 'User'}\\nSource Email: ${String(emailSubject || '').replace(/[\r\n]+/g, ' ')}`;
			lines.push(
				'BEGIN:VEVENT',
				`UID:snappymail-aisuite-${Date.now()}-${idx}@snappymail.local`,
				`DTSTAMP:${stamp}`,
				`DTSTART;VALUE=DATE:${dt}`,
				`DTEND;VALUE=DATE:${dt}`,
				`SUMMARY:${summary}`,
				`DESCRIPTION:${desc}`,
				'END:VEVENT'
			);
		});

		lines.push('END:VCALENDAR', '');
		return lines.join('\r\n');
	};

	const downloadFile = (filename, content, mimeType) => {
		const blob = new Blob([content], { type: mimeType || 'text/plain;charset=utf-8' });
		const url = URL.createObjectURL(blob);
		const a = document.createElement('a');
		a.href = url;
		a.download = filename;
		document.body.appendChild(a);
		a.click();
		a.remove();
		setTimeout(() => URL.revokeObjectURL(url), 1000);
	};

	const googleCalHref = (item, subject) => {
		const dt = formatIcsDate(item.due_date);
		const qs = new URLSearchParams({
			action: 'TEMPLATE',
			text: item.task || 'Email Action Item',
			dates: `${dt}/${dt}`,
			details: `From email: ${subject || ''}\nAssignee: ${item.assignee || 'User'}`
		});
		return 'https://calendar.google.com/calendar/render?' + qs.toString();
	};

	/**
	 * Lightweight word-level visual diff between current text and proposed draft (Sec 1.2).
	 * Output is preview-only overlay HTML stripped prior to composer insertion.
	 */
	const buildVisualDiffHtml = (oldText, newText) => {
		const a = String(oldText || '').trim().split(/\s+/).filter(Boolean);
		const b = String(newText || '').trim().split(/\s+/).filter(Boolean);
		if (!a.length) {
			return `<ins class="ai-diff-add">${escapeHtml(newText)}</ins>`;
		}
		const n = Math.min(a.length, 220);
		const m = Math.min(b.length, 220);
		const dp = Array.from({ length: n + 1 }, () => new Uint16Array(m + 1));
		for (let i = n - 1; i >= 0; i--) {
			for (let j = m - 1; j >= 0; j--) {
				dp[i][j] = a[i] === b[j]
					? dp[i + 1][j + 1] + 1
					: Math.max(dp[i + 1][j], dp[i][j + 1]);
			}
		}
		const out = [];
		let i = 0;
		let j = 0;
		while (i < n && j < m) {
			if (a[i] === b[j]) {
				out.push(escapeHtml(a[i]));
				i++;
				j++;
			} else if (dp[i + 1][j] >= dp[i][j + 1]) {
				out.push(`<del class="ai-diff-del">${escapeHtml(a[i])}</del>`);
				i++;
			} else {
				out.push(`<ins class="ai-diff-add">${escapeHtml(b[j])}</ins>`);
				j++;
			}
		}
		while (i < n) {
			out.push(`<del class="ai-diff-del">${escapeHtml(a[i++])}</del>`);
		}
		while (j < m) {
			out.push(`<ins class="ai-diff-add">${escapeHtml(b[j++])}</ins>`);
		}
		if (b.length > m) {
			out.push(`<ins class="ai-diff-add">${escapeHtml(b.slice(m).join(' '))}</ins>`);
		}
		return out.join(' ');
	};

	/**
	 * Builds preview HTML highlighting re-hydrated entities as temporary preview-only overlays (Sec 9.2).
	 */
	const buildRehydratedPreviewHtml = (text, rehydratedValues) => {
		let html = escapeHtml(text).replace(/\n/g, '<br>');
		const vals = Array.isArray(rehydratedValues) ? [...rehydratedValues] : [];
		vals.sort((x, y) => String(y).length - String(x).length);
		vals.forEach(val => {
			const clean = String(val || '').trim();
			if (clean.length < 3) {
				return;
			}
			const escaped = escapeHtml(clean).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
			html = html.replace(new RegExp(escaped, 'g'), '<mark class="ai-rehydrated-entity" title="Re-hydrated locally from PII map">$&</mark>');
		});
		return html;
	};

	const urgencyMeta = summary => {
		const urg = summary?.urgency || {};
		const level = String(urg.level || 'low').toLowerCase();
		const score = Number(urg.score ?? 0);
		return {
			level,
			score,
			reason: urg.reason || '',
			label: `${level.toUpperCase()} PRIORITY`,
			cssClass: 'ai-urgency-' + (['critical', 'high', 'medium', 'low'].includes(level) ? level : 'low')
		};
	};

	const SESSION_CACHE_MAX = 40;
	const sessionCache = new Map();
	const msgKey = (msg, mode) => (msg && msg.folder && msg.uid) ? `${msg.folder}|${msg.uid}|${mode}` : '';
	const baseMsgId = msg => (msg && msg.folder && msg.uid) ? `${msg.folder}|${msg.uid}` : '';
	const getCached = key => {
		if (!key || !sessionCache.has(key)) {
			return null;
		}
		const val = sessionCache.get(key);
		sessionCache.delete(key);
		sessionCache.set(key, val);
		return val;
	};
	const putCached = (key, value) => {
		if (!key) {
			return;
		}
		if (sessionCache.size >= SESSION_CACHE_MAX) {
			const oldest = sessionCache.keys().next().value;
			sessionCache.delete(oldest);
		}
		sessionCache.set(key, value);
	};

	/* ---------------------------------------------------------------------- */
	/* Batch Summary Modal Popup ViewModel                                    */
	/* ---------------------------------------------------------------------- */

	class AiSuiteBatchModal extends rl.pluginPopupView {
		constructor() {
			super('PopupsAiSuiteBatch');
			this.loading = ko.observable(false);
			this.summary = ko.observable(null);
			this.messages = ko.observableArray([]);
			this.cached = ko.observable(false);
			this.warnings = ko.observableArray([]);
			this.errorText = ko.observable('');
			this.errorFix = ko.observable('');
			this.needsRetry = ko.observable(false);
			this.needsSettings = ko.observable(false);
			this.needsConsent = ko.observable(false);
			this.exportNotice = ko.observable('');
			this.items = ko.observableArray([]);

			this.subtitleText = koComputable(() => {
				const count = this.messages().length || this.items().length;
				return count ? `Consolidated executive summary of ${count} selected email(s)` : '';
			});
			this.categoryLabel = koComputable(() =>
				String(this.summary()?.category || 'other').replace(/_/g, ' ')
			);
			this.urgencyLabel = koComputable(() => urgencyMeta(this.summary()).label);
			this.urgencyClass = koComputable(() => urgencyMeta(this.summary()).cssClass);
			this.includedLabel = koComputable(() => `Included Emails (${this.messages().length})`);
		}

		onShow(selectedItems) {
			this.items(Array.isArray(selectedItems) ? selectedItems : []);
			this.loadBatch(false);
		}

		loadBatch(forceRefresh) {
			if (!this.items().length) {
				return;
			}
			this.loading(true);
			this.errorText('');
			this.errorFix('');
			this.warnings([]);
			this.exportNotice('');

			remoteCall('AiBatch', {
				messages: this.items(),
				force_refresh: forceRefresh ? 1 : 0
			}, CLIENT_TIMEOUT_MS).then(res => {
				this.loading(false);
				if (!res || !res.ok) {
					this.applyError(res);
					return;
				}
				this.summary(res.summary || null);
				this.messages(res.messages || []);
				this.cached(!!res.cached);

				const warns = [];
				if (res.privacy?.truncated) {
					warns.push('Long thread/batch content was budgeted chronologically to fit the context window.');
				}
				if (res.telemetry?.budget_warning) {
					warns.push('Monthly AI token budget exceeded.');
				}
				this.warnings(warns);
			}).catch(err => {
				this.loading(false);
				this.errorText(err.message || 'Batch summarization failed.');
				this.errorFix('Check connectivity or retry.');
				this.needsRetry(true);
				this.needsSettings(false);
				this.needsConsent(false);
			});
		}

		applyError(res) {
			const code = res?.error_code || '';
			this.errorText(res?.error_message || 'Unable to generate batch summary.');
			this.errorFix(res?.recommended_fix || '');
			this.needsConsent('consent_required' === code);
			this.needsSettings('not_configured' === code || 'auth_invalid' === code);
			this.needsRetry(!this.needsConsent() && 'feature_disabled' !== code);
		}

		acceptConsentAndRetry() {
			this.loading(true);
			remoteCall('AiConsent', { consent: 1 }, CLIENT_TIMEOUT_MS).then(res => {
				if (res?.ok) {
					this.loadBatch(false);
				} else {
					this.loading(false);
					this.errorText(res?.error || 'Could not save consent.');
				}
			}).catch(err => {
				this.loading(false);
				this.errorText(err.message || 'Could not save consent.');
			});
		}

		retry() {
			this.loadBatch(false);
		}

		refresh() {
			this.loadBatch(true);
		}

		openSettings() {
			this.close();
			rl.route?.set?.('settings/ai') || (location.hash = '#/settings/ai');
		}

		exportItemIcs = item => {
			downloadFile('action-item.ics', buildIcsContent([item], 'Batch AI Summary'), 'text/calendar;charset=utf-8');
			this.exportNotice('Downloaded .ics calendar event.');
		};
		googleCalendarUrl = item => googleCalHref(item, 'Batch AI Summary');
		hasWebhook = featureState.hasWebhook;
		exportItemWebhook = item => {
			this.exportNotice('Sending action item to webhook...');
			remoteCall('AiExportWebhook', { item, meta: { subject: 'Batch AI Summary' } }, 10000)
				.then(res => this.exportNotice(res.ok ? 'Exported to task app.' : (res.error_message || 'Webhook export failed.')))
				.catch(err => this.exportNotice(err.message || 'Webhook export failed.'));
		};
	}

	/* ---------------------------------------------------------------------- */
	/* Template Injections (MessageView, MessageList, PopupsCompose)          */
	/* ---------------------------------------------------------------------- */

	const injectMessageViewTemplate = () => {
		const tpl = document.getElementById('MailMessageView');
		if (!tpl || !tpl.content) {
			return;
		}
		const content = tpl.content;

		if (!content.querySelector('.aiSummaryButton')) {
			const btnGroup = Element.fromHTML(
				'<div class="btn-group">'
				+ '<a class="btn aiSummaryButton" data-bind="click: aiSummarizeClick, visible: aiSummaryFeatureEnabled" data-i18n="[title]AI_SUITE/BUTTON_SUMMARIZE">'
				+ '<span data-i18n="AI_SUITE/BUTTON_SUMMARIZE_SHORT"></span>'
				+ '</a>'
				+ '</div>'
			);
			const deleteBtn = content.querySelector('.top-toolbar [data-i18n="[title]GLOBAL/DELETE"]');
			(deleteBtn?.closest('.btn-group') || content.querySelector('.top-toolbar > .btn-group'))?.after(btnGroup);
		}

		const fixedToolbar = content.querySelector('.message-fixed-button-toolbar');
		if (fixedToolbar && !fixedToolbar.querySelector('.aiSummaryFixedBtn')) {
			const fixedBtnGroup = fixedToolbar.querySelector('.btn-group');
			const fixedBtn = Element.fromHTML(
				'<a class="btn btn-thin btn-transparent aiSummaryFixedBtn" data-bind="click: aiSummarizeClick, visible: aiSummaryFeatureEnabled" '
				+ 'data-i18n="[title]AI_SUITE/BUTTON_SUMMARIZE">✦</a>'
			);
			fixedBtnGroup ? fixedBtnGroup.before(fixedBtn) : fixedToolbar.append(fixedBtn);
		}

		const menu = content.querySelector('#more-view-dropdown-id + menu');
		if (menu && !menu.querySelector('.ai-summary-menu-item')) {
			menu.append(Element.fromHTML(
				'<li role="presentation" class="dividerbar ai-summary-menu-item" data-bind="visible: aiSummaryFeatureEnabled">'
				+ '<a href="#" tabindex="-1" data-icon="✦" data-bind="click: aiSummarizeClick" data-i18n="AI_SUITE/BUTTON_SUMMARIZE"></a>'
				+ '</li>'
				+ '<li role="presentation" class="ai-summary-menu-item" data-bind="visible: aiSummaryFeatureEnabled() && aiSummaryCanThread()">'
				+ '<a href="#" tabindex="-1" data-icon="🧵" data-bind="click: aiSummarizeThread" data-i18n="AI_SUITE/SUMMARIZE_THREAD"></a>'
				+ '</li>'
			));
		}

		const bodyText = content.querySelector('#messageItem .bodyText') || content.querySelector('.bodyText');
		if (bodyText && !content.querySelector('.ai-summary-slot')) {
			bodyText.before(Element.fromHTML(
				'<div class="ai-summary-slot" data-bind="template: { name: \'AiSuiteSummaryPanel\' }"></div>'
			));
		}
	};

	const injectMessageListTemplate = () => {
		const tpl = document.getElementById('MailMessageList');
		if (!tpl || !tpl.content) {
			return;
		}
		const content = tpl.content;

		if (!content.querySelector('.aiBatchSummaryBtn')) {
			const toolbar = content.querySelector('.btn-toolbar');
			const onCheckedGroup = toolbar?.querySelector('.btn-group.onCheckedShow');
			if (onCheckedGroup) {
				onCheckedGroup.after(Element.fromHTML(
					'<a href="#" tabindex="-1" class="btn onCheckedShow aiBatchSummaryBtn" '
					+ 'data-bind="click: aiBatchSummarize, visible: aiSummaryFeatureEnabled" data-i18n="[title]AI_SUITE/BATCH_SUMMARIZE">'
					+ '<span data-i18n="AI_SUITE/BUTTON_SUMMARIZE_SHORT"></span>'
					+ '</a>'
				));
			}
		}

		const menu = content.querySelector('#more-list-dropdown-id + menu');
		if (menu && !menu.querySelector('.ai-batch-menu-item')) {
			menu.append(Element.fromHTML(
				'<li role="presentation" class="dividerbar ai-batch-menu-item" data-bind="visible: aiSummaryFeatureEnabled, css: { disabled: !messageList.hasCheckedOrSelected() }">'
				+ '<a href="#" tabindex="-1" data-icon="✦" data-bind="click: aiBatchSummarize" data-i18n="AI_SUITE/BATCH_SUMMARIZE"></a>'
				+ '</li>'
			));
		}
	};

	const injectComposeTemplate = () => {
		const tpl = document.getElementById('PopupsCompose');
		if (!tpl || !tpl.content) {
			return;
		}
		const content = tpl.content;

		// 1. Add Sparkle Draft toggle icon to composer formatting/action toolbar above editor
		const toolbarSpacer = content.querySelector('.b-header > div[style*="display:flex"] > .btn-group');
		if (toolbarSpacer && !content.querySelector('.aiComposeToggleBtn')) {
			const draftBtnGroup = Element.fromHTML(
				'<div class="btn-group ai-compose-toggle-wrap" data-bind="visible: aiDraftFeatureEnabled">'
				+ '<a class="btn fontastic aiComposeToggleBtn" role="button" tabindex="0" '
				+ 'data-bind="click: aiToggleDraftBar, css: { \'btn-info\': aiDraftBarOpen }" '
				+ 'data-i18n="[title]AI_SUITE/DRAFT_TOGGLE_TITLE">✦</a>'
				+ '</div>'
			);
			toolbarSpacer.after(draftBtnGroup);
		}

		// 3. Inject AI Draft bar directly below the text editor (.textAreaParent inside #tab-body tabpanel)
		const editorParent = content.querySelector('.textAreaParent');
		if (editorParent && !content.querySelector('.ai-draft-slot')) {
			editorParent.after(Element.fromHTML(
				'<div class="ai-draft-slot" data-bind="template: { name: \'AiSuiteDraftBar\' }"></div>'
			));
		}
	};

	/* ---------------------------------------------------------------------- */
	/* Composer AI Email Drafts Controller (PopupsCompose)                    */
	/* ---------------------------------------------------------------------- */

	const attachComposeViewModel = view => {
		injectComposeTemplate();

		view.aiDraftFeatureEnabled = featureState.draft;
		view.aiDraftBarOpen = ko.observable(false);
		view.aiDraftBusy = ko.observable(false);
		view.aiDraftPrompt = ko.observable('');
		view.aiDraftInputFocus = ko.observable(false);
		view.aiDraftIncludeThread = ko.observable(true);
		view.aiShowThreadPreview = ko.observable(false);
		view.aiDraftThreadContext = ko.observable('');
		view.aiDraftKnownNames = ko.observableArray([]);

		view.aiDraftPreviewText = ko.observable('');
		view.aiDraftSubjectSuggestion = ko.observable('');
		view.aiDraftLanguage = ko.observable('');
		view.aiDraftAppliedAction = ko.observable('');
		view.aiDraftRehydratedValues = ko.observableArray([]);
		view.aiShowDiffPreview = ko.observable(false);
		view.aiDraftError = ko.observable('');
		view.aiDraftNeedsConsent = ko.observable(false);
		view.aiDraftNeedsSettings = ko.observable(false);
		view.aiDraftFeedback = ko.observable('');

		view.aiUndoStack = ko.observableArray([]);
		view.aiRedoStack = ko.observableArray([]);

		view.aiDraftLabels = {
			title: L('DRAFT_TITLE', 'AI Draft'),
			promptPlaceholder: L('DRAFT_PROMPT_PLACEHOLDER', 'Describe the reply or change you want...'),
			generate: L('DRAFT_GENERATE', 'Generate'),
			sendLocked: L('DRAFT_SEND_LOCKED', 'Send paused while AI generates draft'),
			threadCtx: L('DRAFT_THREAD_CTX', 'Thread context'),
			chipAccept: L('DRAFT_CHIP_ACCEPT', 'Accept & propose times'),
			chipDecline: L('DRAFT_CHIP_DECLINE', 'Politely decline'),
			chipDetails: L('DRAFT_CHIP_DETAILS', 'Ask for details'),
			chipThanks: L('DRAFT_CHIP_THANKS', 'Confirm & thank'),
			polish: L('DRAFT_REFINE_POLISH', 'Polish'),
			shorten: L('DRAFT_REFINE_SHORTEN', 'Shorten'),
			expand: L('DRAFT_REFINE_EXPAND', 'Expand'),
			formal: L('DRAFT_REFINE_FORMAL', 'More Formal'),
			casual: L('DRAFT_REFINE_CASUAL', 'More Casual'),
			grammar: L('DRAFT_REFINE_GRAMMAR', 'Fix Grammar'),
			subjectLabel: L('DRAFT_SUBJECT_LABEL', 'Suggested Subject'),
			applySubject: L('DRAFT_APPLY_SUBJECT', 'Apply Subject'),
			showDiff: L('DRAFT_SHOW_DIFF', 'Visual Diff'),
			insert: L('DRAFT_INSERT', 'Insert'),
			replace: L('DRAFT_REPLACE', 'Replace'),
			discard: L('DRAFT_DISCARD', 'Discard'),
			undo: L('DRAFT_UNDO', 'Undo'),
			redo: L('DRAFT_REDO', 'Redo'),
			acceptConsent: L('ACCEPT_AND_CONTINUE', 'Accept Consent & Continue'),
			openSettings: L('OPEN_SETTINGS', 'Open AI Settings')
		};

		view.aiDraftHasThreadContext = koComputable(() => !!String(view.aiDraftThreadContext() || '').trim());

		let draftAbortCtrl = null;

		const readEditableBodyText = () => {
			const htmlEd = view.oEditor;
			if (!htmlEd || !htmlEd.editor) {
				return '';
			}
			const ed = htmlEd.editor;
			if (htmlEd.isPlain()) {
				let txt = ed.getPlainData() || '';
				if (ed._prev_txt_sig && txt.includes(ed._prev_txt_sig)) {
					txt = txt.split(ed._prev_txt_sig)[0];
				}
				const replySplit = txt.search(/\n\nOn .+ wrote:\n/i);
				if (replySplit >= 0) {
					txt = txt.slice(0, replySplit);
				}
				return txt.trim();
			}
			const root = ed.squire?.getRoot?.();
			if (!root) {
				return '';
			}
			const clone = root.cloneNode(true);
			clone.querySelectorAll('div.rl-signature, blockquote').forEach(el => el.remove());
			return rl.Utils?.htmlToPlain ? rl.Utils.htmlToPlain(clone.innerHTML).trim() : (clone.innerText || '').trim();
		};

		const readFullSnapshot = () => {
			const htmlEd = view.oEditor;
			if (!htmlEd || !htmlEd.editor) {
				return { mode: 'plain', data: '', subject: view.subject?.() || '' };
			}
			return {
				mode: htmlEd.isPlain() ? 'plain' : 'wysiwyg',
				data: htmlEd.getData(),
				subject: view.subject?.() || ''
			};
		};

		const restoreSnapshot = snap => {
			const htmlEd = view.oEditor;
			if (!htmlEd || !htmlEd.editor || !snap) {
				return;
			}
			view.subject?.(snap.subject ?? view.subject());
			if ('plain' === snap.mode) {
				htmlEd.modePlain();
				htmlEd.editor.setPlainData(snap.data || '');
			} else {
				htmlEd.modeWysiwyg();
				htmlEd.editor.setData(snap.data || '');
			}
		};

		let savedHtmlRange = null;
		let savedPlainSel = null;
		let hasUserCursor = false;

		const captureEditorSelection = markUser => {
			const htmlEd = view.oEditor;
			const ed = htmlEd?.editor;
			if (!ed) {
				return;
			}
			if (htmlEd.isPlain()) {
				const ta = ed.plain;
				if (ta && 'number' === typeof ta.selectionStart) {
					savedPlainSel = { start: ta.selectionStart, end: ta.selectionEnd ?? ta.selectionStart };
					if (markUser) {
						hasUserCursor = true;
					}
				}
				return;
			}
			const squire = ed.squire;
			const root = squire?.getRoot?.();
			if (!squire || !root) {
				return;
			}
			const sel = window.getSelection?.();
			if (sel && sel.rangeCount > 0) {
				const r = sel.getRangeAt(0);
				if (root.contains(r.commonAncestorContainer)) {
					savedHtmlRange = r.cloneRange();
					if (markUser) {
						hasUserCursor = true;
					}
				}
			}
		};

		const bindEditorSelectionTracking = () => {
			const htmlEd = view.oEditor;
			if (!htmlEd || typeof htmlEd.onReady !== 'function') {
				return;
			}
			htmlEd.onReady(() => {
				const ed = htmlEd.editor;
				if (!ed || ed._aiSelTracked) {
					return;
				}
				ed._aiSelTracked = true;
				const root = ed.squire?.getRoot?.();
				if (root) {
					['mouseup', 'keyup', 'input'].forEach(evt => {
						root.addEventListener(evt, () => captureEditorSelection(true));
					});
					root.addEventListener('blur', () => captureEditorSelection(false));
				}
				ed.squire?.addEventListener?.('cursor', () => captureEditorSelection(false));
				ed.squire?.addEventListener?.('select', () => captureEditorSelection(true));
				if (ed.plain) {
					['mouseup', 'keyup', 'select', 'input'].forEach(evt => {
						ed.plain.addEventListener(evt, () => captureEditorSelection(true));
					});
					ed.plain.addEventListener('blur', () => captureEditorSelection(false));
				}
			});
		};
		bindEditorSelectionTracking();

		const findQuoteIntroNode = quoteNode => {
			if (!quoteNode) {
				return null;
			}
			const prev = quoteNode.previousElementSibling;
			if (!prev || ('P' !== prev.nodeName && 'DIV' !== prev.nodeName)) {
				return null;
			}
			const txt = (prev.textContent || '').trim();
			if (txt && (/(wrote|schrieb|a\s+écrit|ha\s+scritto|skrev)\s*:/i.test(txt) || /:\s*$/.test(txt))) {
				return prev;
			}
			return null;
		};

		/**
		 * Smart Insertion above signatures (Sec 1.3 & AC-6) + stripping preview overlays (Sec 1.2 & 9.2).
		 * In Insert mode (modeReplace === false), inserts at the user's current cursor/selection when positioned.
		 */
		const applyCleanTextToEditor = (rawText, modeReplace) => {
			const cleanText = String(rawText || '').replace(/\r\n/g, '\n').trim();
			if (!cleanText || !view.oEditor || !view.oEditor.editor) {
				return;
			}
			const snap = readFullSnapshot();
			view.aiUndoStack.push(snap);
			view.aiRedoStack([]);

			const htmlEd = view.oEditor;
			const ed = htmlEd.editor;

			if (htmlEd.isPlain()) {
				const full = ed.getPlainData() || '';
				if (!modeReplace) {
					const start = Math.max(0, Math.min(full.length, savedPlainSel ? savedPlainSel.start : (ed.plain?.selectionStart ?? 0)));
					const end = Math.max(start, Math.min(full.length, savedPlainSel ? savedPlainSel.end : (ed.plain?.selectionEnd ?? start)));
					ed.setPlainData(full.slice(0, start) + cleanText + full.slice(end));
					const nextPos = start + cleanText.length;
					if (ed.plain) {
						ed.plain.focus?.();
						ed.plain.setSelectionRange?.(nextPos, nextPos);
					}
					savedPlainSel = { start: nextPos, end: nextPos };
				} else {
					let tail = '';
					let body = full;

					const sigStr = ed._prev_txt_sig ? String(ed._prev_txt_sig).trim() : '';
					const sigPos = sigStr ? body.indexOf(sigStr) : -1;
					const quoteMatch = body.match(/\n\n[^\n]*(?:wrote|schrieb|a\s+écrit|ha\s+scritto|skrev)\s*:\s*\n/i);
					const quotePos = quoteMatch ? quoteMatch.index : -1;

					let splitAt = -1;
					if (sigPos >= 0 && quotePos >= 0) {
						splitAt = Math.min(sigPos, quotePos);
					} else if (sigPos >= 0) {
						splitAt = sigPos;
					} else if (quotePos >= 0) {
						splitAt = quotePos;
					}

					if (splitAt >= 0) {
						tail = body.slice(splitAt);
						body = body.slice(0, splitAt).trimEnd();
					}

					const sep = tail ? (tail.startsWith('\n\n') ? '' : '\n\n') : '';
					ed.setPlainData(cleanText + sep + tail);
				}
			} else {
				const squire = ed.squire;
				const root = squire.getRoot();
				const sigNode = root.querySelector('div.rl-signature');
				const quoteNode = root.querySelector('blockquote');
				const quoteIntroNode = findQuoteIntroNode(quoteNode);
				const quoteBoundary = quoteIntroNode || quoteNode;
				const anchor = (sigNode && quoteBoundary)
					? (sigNode.compareDocumentPosition(quoteBoundary) & Node.DOCUMENT_POSITION_FOLLOWING ? sigNode : quoteBoundary)
					: (sigNode || quoteBoundary);

				let targetRange = null;
				if (!modeReplace) {
					const liveSel = squire._isFocused ? window.getSelection?.() : null;
					if (liveSel && liveSel.rangeCount > 0 && root.contains(liveSel.getRangeAt(0).commonAncestorContainer)) {
						targetRange = liveSel.getRangeAt(0).cloneRange();
					} else if (savedHtmlRange && document.contains(savedHtmlRange.commonAncestorContainer) && root.contains(savedHtmlRange.commonAncestorContainer)) {
						targetRange = savedHtmlRange.cloneRange();
					} else {
						const sqSel = squire.getSelection?.();
						if (sqSel && root.contains(sqSel.commonAncestorContainer)) {
							targetRange = sqSel;
						}
					}

					// If user didn't explicitly place cursor and default selection landed inside signature/quote/reply-intro, fall back to top anchor
					if (targetRange && !hasUserCursor) {
						const container = targetRange.commonAncestorContainer;
						const inProtected = (sigNode && sigNode.contains(container))
							|| (quoteNode && quoteNode.contains(container))
							|| (quoteIntroNode && quoteIntroNode.contains(container));
						if (inProtected) {
							targetRange = null;
						}
					}
				}

				if (!modeReplace && targetRange && typeof squire.insertPlainText === 'function') {
					squire.setSelection?.(targetRange);
					squire.insertPlainText(cleanText, false);
					try {
						squire.saveUndoState?.();
					} catch { /* ignore */ }
					squire.focus?.();
					captureEditorSelection(true);
				} else {
					const paragraphs = cleanText.split(/\n{2,}/).filter(p => p.trim().length > 0);
					const frag = document.createDocumentFragment();
					paragraphs.forEach(p => {
						const div = document.createElement('div');
						div.innerHTML = escapeHtml(p.trim()).replace(/\n/g, '<br>');
						frag.appendChild(div);
					});
					const spacer = document.createElement('div');
					spacer.innerHTML = '<br>';
					frag.appendChild(spacer);

					if (modeReplace) {
						const toRemove = [];
						for (let node = root.firstChild; node && node !== anchor; node = node.nextSibling) {
							toRemove.push(node);
						}
						toRemove.forEach(n => n.remove());
					}

					if (anchor && anchor.parentNode === root) {
						root.insertBefore(frag, anchor);
					} else {
						root.appendChild(frag);
					}
					try {
						squire.saveUndoState?.();
					} catch { /* ignore */ }
					squire.focus?.();
				}
			}

			view.aiDraftPreviewText('');
			view.aiDraftSubjectSuggestion('');
			view.aiDraftAppliedAction('');
		};

		view.aiDraftPreviewHtml = koComputable(() => {
			const draft = view.aiDraftPreviewText();
			if (!draft) {
				return '';
			}
			if (view.aiShowDiffPreview()) {
				return buildVisualDiffHtml(readEditableBodyText(), draft);
			}
			return buildRehydratedPreviewHtml(draft, view.aiDraftRehydratedValues());
		});

		const runDraftRequest = (promptStr, actionStr) => {
			if (view.aiDraftBusy()) {
				return;
			}
			if (draftAbortCtrl) {
				draftAbortCtrl.abort();
			}
			draftAbortCtrl = new AbortController();

			view.aiDraftBusy(true);
			view.aiDraftError('');
			view.aiDraftNeedsConsent(false);
			view.aiDraftNeedsSettings(false);
			view.aiDraftFeedback('');

			const baseText = view.aiDraftPreviewText() || readEditableBodyText();
			remoteCall('AiDraft', {
				prompt: promptStr || '',
				refinement_action: actionStr || 'generate',
				current_subject: view.subject?.() || '',
				current_body: baseText,
				thread_context: view.aiDraftThreadContext() || '',
				include_thread_context: view.aiDraftIncludeThread() ? 1 : 0,
				known_names: view.aiDraftKnownNames() || []
			}, CLIENT_TIMEOUT_MS, draftAbortCtrl.signal).then(res => {
				view.aiDraftBusy(false);
				if (!res || !res.ok) {
					const code = res?.error_code || '';
					view.aiDraftError(res?.error_message || 'Failed to generate AI draft.');
					view.aiDraftNeedsConsent('consent_required' === code);
					view.aiDraftNeedsSettings('not_configured' === code || 'auth_invalid' === code);
					return;
				}
				view.aiDraftPreviewText(res.draft_body || '');
				view.aiDraftSubjectSuggestion(res.subject_suggestion || '');
				view.aiDraftLanguage(res.language_detected || '');
				view.aiDraftAppliedAction(res.refinement_action_applied || actionStr || 'generate');
				view.aiDraftRehydratedValues(res.privacy?.rehydrated_values || []);
				// Automatically surface Visual Diff on explicit refinement edits when existing text is present
				view.aiShowDiffPreview(actionStr && actionStr !== 'generate' && !!readEditableBodyText());
			}).catch(err => {
				view.aiDraftBusy(false);
				if (!err?.aborted) {
					view.aiDraftError(err?.message || 'AI draft generation failed.');
				}
			});
		};

		// Lock Send button cleanly via DOM class + capture guards without mutating ko.command (AC-7)
		const syncSendLockUi = busy => {
			const modal = document.getElementById('V-PopupsCompose');
			const sendBtn = modal?.querySelector('header a[data-bind*="sendCommand"]');
			if (!sendBtn) {
				return;
			}
			sendBtn.classList.toggle('ai-send-locked', !!busy);
			sendBtn.classList.toggle('disabled', !!busy);
			sendBtn.setAttribute('aria-disabled', busy ? 'true' : 'false');
			if (!sendBtn.dataset.aiLockClickBound) {
				sendBtn.dataset.aiLockClickBound = '1';
				sendBtn.addEventListener('click', ev => {
					if (view.aiDraftBusy()) {
						ev.preventDefault();
						ev.stopImmediatePropagation();
						view.aiDraftError(L('DRAFT_SEND_LOCKED', 'Send paused while AI generates draft'));
					}
				}, true);
			}
		};
		view.aiDraftBusy.subscribe(syncSendLockUi);
		if (!view._aiSendKeyGuardBound) {
			view._aiSendKeyGuardBound = true;
			document.addEventListener('keydown', ev => {
				if (view.aiDraftBusy() && view.visible?.() && (ev.metaKey || ev.ctrlKey) && 'Enter' === ev.key) {
					ev.preventDefault();
					ev.stopImmediatePropagation();
					view.aiDraftError(L('DRAFT_SEND_LOCKED', 'Send paused while AI generates draft'));
				}
			}, true);
		}

		const refreshThreadContextFromDom = () => {
			if (pendingComposeIntent) {
				view.aiDraftThreadContext(pendingComposeIntent.threadContext || '');
				view.aiDraftKnownNames(pendingComposeIntent.knownNames || []);
				view.aiDraftPrompt(pendingComposeIntent.prompt || '');
				if (pendingComposeIntent.autoOpen) {
					view.aiDraftBarOpen(true);
				}
				pendingComposeIntent = null;
				setTimeout(() => view.aiDraftInputFocus(true), 80);
				return;
			}
			const msgBody = document.querySelector('#messageItem .bodyText');
			const msgSubj = document.querySelector('#messageItem .subject');
			const msgFrom = document.querySelector('#messageItem .senderEmailsString');
			if (msgBody && (view.sInReplyTo || /^Re:/i.test(view.subject?.() || ''))) {
				const snippet = [
					msgFrom?.textContent ? `From: ${msgFrom.textContent.trim()}` : '',
					msgSubj?.textContent ? `Subject: ${msgSubj.textContent.trim()}` : '',
					(msgBody.innerText || '').trim().slice(0, 3000)
				].filter(Boolean).join('\n');
				view.aiDraftThreadContext(snippet);
			} else {
				view.aiDraftThreadContext('');
			}
		};

		if (!view._aiOnShowWrapped && typeof view.onShow === 'function') {
			view._aiOnShowWrapped = true;
			const origOnShow = view.onShow.bind(view);
			view.onShow = (...args) => {
				view.aiDraftPreviewText('');
				view.aiDraftError('');
				view.aiDraftAppliedAction('');
				view.aiUndoStack([]);
				view.aiRedoStack([]);
				savedHtmlRange = null;
				savedPlainSel = null;
				hasUserCursor = false;
				bindEditorSelectionTracking();
				const res = origOnShow(...args);
				setTimeout(refreshThreadContextFromDom, 40);
				return res;
			};
		}

		view.aiToggleDraftBar = () => {
			const next = !view.aiDraftBarOpen();
			view.aiDraftBarOpen(next);
			if (next) {
				if (!view.aiDraftThreadContext()) {
					refreshThreadContextFromDom();
				}
				setTimeout(() => view.aiDraftInputFocus(true), 40);
			}
		};
		view.aiCloseDraftBar = () => {
			if (draftAbortCtrl) {
				draftAbortCtrl.abort();
			}
			view.aiDraftBusy(false);
			view.aiDraftBarOpen(false);
		};
		view.aiToggleThreadPreview = () => view.aiShowThreadPreview(!view.aiShowThreadPreview());
		view.aiToggleDiffView = () => view.aiShowDiffPreview(!view.aiShowDiffPreview());

		view.aiGenerateDraft = () => {
			const prompt = String(view.aiDraftPrompt() || '').trim();
			if (prompt) {
				runDraftRequest(prompt, 'generate');
			}
			return false;
		};
		view.aiRunStarter = starterPrompt => {
			view.aiDraftPrompt(starterPrompt);
			runDraftRequest(starterPrompt, 'generate');
		};
		view.aiRefineDraft = action => {
			runDraftRequest(view.aiDraftPrompt() || '', action);
		};
		view.aiInsertDraft = () => applyCleanTextToEditor(view.aiDraftPreviewText(), false);
		view.aiReplaceDraft = () => applyCleanTextToEditor(view.aiDraftPreviewText(), true);
		view.aiDiscardDraft = () => {
			view.aiDraftPreviewText('');
			view.aiDraftSubjectSuggestion('');
			view.aiDraftAppliedAction('');
			view.aiShowDiffPreview(false);
		};
		view.aiApplySuggestedSubject = () => {
			const sugg = String(view.aiDraftSubjectSuggestion() || '').trim();
			if (sugg && typeof view.subject === 'function') {
				view.aiUndoStack.push(readFullSnapshot());
				view.aiRedoStack([]);
				view.subject(sugg);
			}
		};
		view.aiUndoDraftApply = () => {
			const stack = view.aiUndoStack();
			if (!stack.length) {
				return;
			}
			const current = readFullSnapshot();
			const prev = view.aiUndoStack.pop();
			view.aiRedoStack.push(current);
			restoreSnapshot(prev);
		};
		view.aiRedoDraftApply = () => {
			const stack = view.aiRedoStack();
			if (!stack.length) {
				return;
			}
			const current = readFullSnapshot();
			const next = view.aiRedoStack.pop();
			view.aiUndoStack.push(current);
			restoreSnapshot(next);
		};
		view.aiDraftAcceptConsent = () => {
			view.aiDraftBusy(true);
			remoteCall('AiConsent', { consent: 1 }, CLIENT_TIMEOUT_MS).then(res => {
				view.aiDraftBusy(false);
				if (res?.ok) {
					view.aiDraftError('');
					view.aiDraftNeedsConsent(false);
					runDraftRequest(view.aiDraftPrompt() || 'Polish this email', view.aiDraftPrompt() ? 'generate' : 'polish');
				}
			}).catch(() => view.aiDraftBusy(false));
		};
		view.aiDraftOpenSettings = () => {
			view.doClose?.();
			rl.route?.set?.('settings/ai') || (location.hash = '#/settings/ai');
		};
		view.aiSendDraftFeedback = rating => {
			view.aiDraftFeedback(rating);
			remoteCall('AiFeedback', { feature: 'draft', rating }, 8000).catch(() => {});
		};

		// Keyboard shortcut Alt+Shift+A inside compose dialog (Sec 9.3)
		document.addEventListener('keydown', ev => {
			if (!view.aiDraftFeatureEnabled() || !view.visible?.()) {
				return;
			}
			if (ev.altKey && ev.shiftKey && ev.key.toLowerCase() === 'a') {
				ev.preventDefault();
				view.aiToggleDraftBar();
			}
		});
	};

	/* ---------------------------------------------------------------------- */
	/* Message View Summary + Streaming SSE Q&A Controller (MailMessageView)  */
	/* ---------------------------------------------------------------------- */

	addEventListener('rl-view-model.create', event => {
		const view = event.detail;
		if (!view) {
			return;
		}

		if ('PopupsCompose' === view.viewModelTemplateID) {
			attachComposeViewModel(view);
			return;
		}

		if ('MailMessageList' === view.viewModelTemplateID) {
			injectMessageListTemplate();
			view.aiSummaryFeatureEnabled = featureState.summary;
			view.aiBatchSummarize = () => {
				if (!loggedIn() || !featureState.summary()) {
					return;
				}
				const selected = (view.messageList?.listCheckedOrSelected?.() || [])
					.filter(m => m && m.folder && m.uid > 0)
					.map(m => ({ folder: m.folder, uid: m.uid }));
				if (selected.length) {
					AiSuiteBatchModal.showModal([selected]);
				}
			};
			return;
		}

		if ('MailMessageView' !== view.viewModelTemplateID) {
			return;
		}

		injectMessageViewTemplate();

		let activeRequestSeq = 0;
		let autoRunTimer = null;
		let countdownTimer = null;
		let summaryAbortCtrl = null;
		let qaAbortCtrl = null;

		// Per-view Q&A session history map keyed by folder|uid (Sec 3.4.1)
		const qaHistoryStore = new Map();

		view.aiSummaryFeatureEnabled = featureState.summary;
		view.aiQaFeatureEnabled = featureState.qa;

		view.aiSummaryOpen = ko.observable(false);
		view.aiBodyCollapsed = ko.observable(false);
		view.aiLayoutSide = ko.observable(false);

		const syncSideLayoutClass = () => {
			const active = Boolean(view.aiLayoutSide() && view.aiSummaryOpen());
			const msgItem = document.getElementById('messageItem');
			const slot = msgItem?.querySelector('.ai-summary-slot');
			msgItem?.classList.toggle('ai-has-side-summary', active);
			slot?.parentElement?.classList.toggle('ai-side-grid-wrap', active);
		};
		view.aiSummaryOpen.subscribe(() => syncSideLayoutClass());
		view.aiLayoutSide.subscribe(() => syncSideLayoutClass());
		view.aiSummaryLoading = ko.observable(false);
		view.aiSummaryMode = ko.observable('single'); // 'single' | 'thread'
		view.aiMessageCount = ko.observable(1);
		view.aiSummaryData = ko.observable(null);
		view.aiActionItems = ko.observableArray([]);
		view.aiTakeawaysExpanded = ko.observable(false);
		view.aiSummaryCached = ko.observable(false);
		view.aiSummaryWarnings = ko.observableArray([]);
		view.aiSummaryError = ko.observable('');
		view.aiSummaryErrorFix = ko.observable('');
		view.aiSummaryNeedsRetry = ko.observable(false);
		view.aiSummaryNeedsSettings = ko.observable(false);
		view.aiSummaryNeedsConsent = ko.observable(false);
		view.aiLowConfOpen = ko.observable(false);
		view.aiPiiPopoverOpen = ko.observable(false);
		view.aiFeedbackSent = ko.observable('');
		view.aiRetryCountdown = ko.observable(0);

		view.aiSenderContext = ko.observable(null);
		view.aiPrivacyMeta = ko.observable(null);
		view.aiTelemetryMeta = ko.observable(null);
		view.aiExportNotice = ko.observable('');

		view.aiQaOpen = ko.observable(false);
		view.aiQaInput = ko.observable('');
		view.aiQaBusy = ko.observable(false);
		view.aiQaError = ko.observable('');
		view.aiQaHistory = ko.observableArray([]);

		view.aiSummaryCanThread = koComputable(() => {
			const msg = view.message?.();
			if (!msg) {
				return false;
			}
			return !!(
				(typeof msg.threads === 'function' && msg.threads().length > 1)
				|| msg.inReplyTo
				|| msg.references
				|| /^Re:/i.test(msg.subject?.() || '')
			);
		});

		view.aiScopeHeader = koComputable(() => {
			if (view.aiSummaryMode() === 'thread') {
				const count = Math.max(2, Number(view.aiMessageCount() || 2));
				return `${L('SCOPE_THREAD', 'Summary of thread')} (${count} messages)`;
			}
			return L('SCOPE_MESSAGE', 'Summary');
		});

		view.aiScopeToggleLabel = koComputable(() =>
			view.aiSummaryMode() === 'thread'
				? L('SINGLE_SHORT', 'This Message')
				: L('THREAD_SHORT', 'Summarize Thread')
		);

		view.aiLabels = {
			cached: L('CACHED_BADGE', 'Cached'),
			lowConfidence: L('LOW_CONFIDENCE', 'Low confidence'),
			summarizeThread: L('SUMMARIZE_THREAD', 'Summarize Full Thread'),
			retry: L('RETRY', 'Retry'),
			regenerate: L('REGENERATE', 'Regenerate'),
			configureCta: L('CONFIGURE_CTA', 'Configure AI in Settings'),
			acceptConsent: L('ACCEPT_AND_CONTINUE', 'Accept Consent & Continue'),
			timeSensitive: L('TIME_SENSITIVE', 'Time-sensitive'),
			keyTakeaways: L('KEY_TAKEAWAYS', 'Key Takeaways'),
			noTakeaways: L('NO_TAKEAWAYS', 'No key takeaways were extracted.'),
			actionItems: L('ACTION_ITEMS', 'Action Items'),
			exportIcs: L('EXPORT_ICS', 'Add to Calendar'),
			exportGcal: L('EXPORT_GCAL', 'Google Calendar'),
			exportNextcloud: L('EXPORT_NEXTCLOUD', 'Nextcloud Calendar'),
			copyTask: L('COPY_TASK', 'Copy Task'),
			exportWebhook: L('EXPORT_WEBHOOK', 'Send to Task App'),
			noActionItems: L('NO_ACTION_ITEMS', 'No explicit action items detected.'),
			replyWithAi: L('REPLY_WITH_AI', 'Reply with AI'),
			layoutSide: L('LAYOUT_SIDE', 'Side Panel'),
			layoutTop: L('LAYOUT_TOP', 'Banner'),
			qaTitle: L('QA_TITLE', 'Interactive Q&A'),
			qaPlaceholder: L('QA_PLACEHOLDER', 'Ask a question about this email or thread...'),
			qaAsk: L('QA_ASK', 'Ask'),
			qaStreaming: L('QA_STREAMING', 'Streaming...'),
			qaChipDeadlines: L('QA_CHIP_DEADLINES', 'What are the deadlines?'),
			qaChipAssigned: L('QA_CHIP_ASSIGNED', 'Who is assigned to what?'),
			qaChipRisks: L('QA_CHIP_RISKS', 'Risks & blockers?'),
			senderContext: L('SENDER_CONTEXT', 'Sender Context Insights'),
			from: rl.i18n('GLOBAL/FROM') && rl.i18n('GLOBAL/FROM') !== 'GLOBAL/FROM' ? rl.i18n('GLOBAL/FROM') : 'From',
			roleOrg: L('ROLE_ORG', 'Role / Organization'),
			priorEmails: L('PRIOR_EMAILS', 'Prior correspondence'),
			authStatus: L('AUTH_STATUS', 'Auth headers'),
			recentTopics: L('RECENT_TOPICS', 'Recent subjects')
		};

		view.aiHasNextcloud = koComputable(() => !!(rl.nextcloud && rl.nextcloud.selectCalendar));
		view.aiHasWebhook = featureState.hasWebhook;
		view.aiCategoryLabel = koComputable(() => String(view.aiSummaryData()?.category || 'other').replace(/_/g, ' '));
		view.aiIsLowConfidence = koComputable(() => {
			const s = view.aiSummaryData();
			if (!s || typeof s.confidence_score !== 'number') {
				return false;
			}
			return Number(s.confidence_score) < 0.70;
		});

		view.aiRetryCountdownText = koComputable(() => {
			const sec = Number(view.aiRetryCountdown() || 0);
			return sec > 0 ? `Rate limited (429) — retry in ${sec}s` : '';
		});

		view.aiVisibleTakeaways = koComputable(() => {
			const all = view.aiSummaryData()?.key_takeaways || [];
			return view.aiTakeawaysExpanded() || all.length <= 3 ? all : all.slice(0, 3);
		});
		view.aiHasExtraTakeaways = koComputable(() => (view.aiSummaryData()?.key_takeaways || []).length > 3);
		view.aiTakeawaysToggleLabel = koComputable(() => {
			const total = (view.aiSummaryData()?.key_takeaways || []).length;
			return view.aiTakeawaysExpanded() ? L('SHOW_LESS', 'Show less') : `${L('SHOW_MORE', 'Show more')} (+${total - 3})`;
		});

		view.aiSummaryUrgency = koComputable(() => view.aiSummaryData()?.urgency || { level: 'low', score: 0, reason: '' });
		view.aiUrgencyLabel = koComputable(() => urgencyMeta(view.aiSummaryData()).label);
		view.aiUrgencyClass = koComputable(() => urgencyMeta(view.aiSummaryData()).cssClass);

		view.aiSenderRelationship = koComputable(() => String(view.aiSenderContext()?.relationship || 'unknown').replace(/_/g, ' '));
		view.aiSenderDisplay = koComputable(() => {
			const c = view.aiSenderContext();
			return c ? (c.name ? `${c.name} <${c.email}>` : (c.email || c.domain || '')) : '';
		});
		view.aiSenderOrgRole = koComputable(() => {
			const c = view.aiSenderContext();
			return c ? [c.contact_title, c.contact_org].filter(Boolean).join(' · ') : '';
		});
		view.aiSenderHistoryText = koComputable(() => {
			const c = view.aiSenderContext();
			if (!c || !c.prior_message_count) {
				return '';
			}
			return c.last_contact_date ? `${c.prior_message_count} prior email(s), last ${c.last_contact_date}` : `${c.prior_message_count} prior email(s)`;
		});
		view.aiSenderAuth = koComputable(() => view.aiSenderContext()?.auth_summary || 'No auth headers');
		view.aiSenderRecentSubjects = koComputable(() => view.aiSenderContext()?.recent_subjects || []);

		view.aiPiiBadgeText = koComputable(() => {
			const p = view.aiPrivacyMeta();
			if (!p) {
				return '';
			}
			return p.pii_scrubbing
				? `🛡 PII scrubbed (${Number(p.pii_redactions || 0)})`
				: 'PII scrubbing off';
		});
		view.aiPiiPopoverTitle = koComputable(() => {
			const p = view.aiPrivacyMeta();
			const rehyd = Number(p?.rehydrated_count || 0);
			return `Masked before transmission (Re-hydrated locally: ${rehyd})`;
		});
		view.aiMaskedEntities = koComputable(() => view.aiPrivacyMeta()?.masked_entities || []);

		view.aiPrivacyFooterText = koComputable(() => {
			const p = view.aiPrivacyMeta();
			const t = view.aiTelemetryMeta();
			if (!p && !t) {
				return '';
			}
			const parts = [];
			if (p?.zdr_enforced) {
				parts.push('ZDR');
			}
			if (t?.provider) {
				parts.push(`${t.provider}/${t.model || ''}`);
			}
			if (t?.latency_ms) {
				parts.push(`${t.latency_ms}ms`);
			}
			const tok = (t?.prompt_tokens || 0) + (t?.completion_tokens || 0);
			if (tok > 0) {
				parts.push(`${tok} tokens`);
			}
			return parts.join(' · ');
		});

		const clearRetryCountdown = () => {
			if (countdownTimer) {
				clearInterval(countdownTimer);
				countdownTimer = null;
			}
			view.aiRetryCountdown(0);
		};

		const startRetryCountdown = seconds => {
			clearRetryCountdown();
			let rem = Math.max(1, Number(seconds || 15));
			view.aiRetryCountdown(rem);
			countdownTimer = setInterval(() => {
				rem -= 1;
				view.aiRetryCountdown(rem);
				if (rem <= 0) {
					clearRetryCountdown();
				}
			}, 1000);
		};

		const applyResult = (res, mode) => {
			view.aiSummaryMode(res.scope || mode);
			view.aiMessageCount(Number(res.message_count || 1));
			view.aiSummaryData(res.summary || null);
			const items = (res.summary?.action_items || []).map(item => ({
				task: item.task || '',
				assignee: item.assignee || 'User',
				due_date: item.due_date || null,
				checked: ko.observable(false)
			}));
			view.aiActionItems(items);
			view.aiTakeawaysExpanded(false);
			view.aiSummaryCached(!!res.cached);
			view.aiSenderContext(res.sender_context || null);
			view.aiPrivacyMeta(res.privacy || null);
			view.aiTelemetryMeta(res.telemetry || null);
			view.aiLowConfOpen(false);
			view.aiPiiPopoverOpen(false);

			const warns = [];
			if (res.empty_content) {
				warns.push('Minimal text body detected; attachments excluded.');
			}
			if (res.privacy?.truncated) {
				warns.push('Long content trimmed reverse-chronologically to fit context window.');
			}
			if (res.telemetry?.schema_fallback) {
				warns.push('Provider returned unstructured output; parsed via fallback.');
			}
			if (res.telemetry?.rate_limited_retried) {
				warns.push('Recovered after HTTP 429 rate-limit backoff.');
			}
			if (res.telemetry?.budget_warning) {
				warns.push('Monthly AI token budget exceeded.');
			}
			view.aiSummaryWarnings(warns);
			view.aiSummaryError('');
			view.aiSummaryErrorFix('');
			view.aiSummaryNeedsRetry(false);
			view.aiSummaryNeedsSettings(false);
			view.aiSummaryNeedsConsent(false);
			clearRetryCountdown();
			syncSideLayoutClass();
		};

		const runSummary = (mode, forceRefresh) => {
			const msg = view.message?.();
			if (!msg || !msg.folder || !(msg.uid > 0) || !featureState.summary()) {
				return;
			}
			if (summaryAbortCtrl) {
				summaryAbortCtrl.abort();
			}
			summaryAbortCtrl = new AbortController();

			const seq = ++activeRequestSeq;
			const targetKey = msgKey(msg, mode);

			view.aiSummaryOpen(true);
			view.aiBodyCollapsed(false);
			view.aiSummaryLoading(true);
			syncSideLayoutClass();
			view.aiSummaryError('');
			view.aiSummaryErrorFix('');
			view.aiSummaryNeedsRetry(false);
			view.aiSummaryNeedsSettings(false);
			view.aiSummaryNeedsConsent(false);
			view.aiExportNotice('');
			clearRetryCountdown();

			remoteCall('AiSummary', {
				folder: msg.folder,
				uid: msg.uid,
				scope: mode,
				include_thread: 'thread' === mode ? 1 : 0,
				thread_uids: 'thread' === mode ? (msg.threads?.() || []) : [],
				force_refresh: forceRefresh ? 1 : 0
			}, CLIENT_TIMEOUT_MS, summaryAbortCtrl.signal).then(res => {
				if (seq !== activeRequestSeq || msgKey(view.message?.(), mode) !== targetKey) {
					return;
				}
				view.aiSummaryLoading(false);
				if (!res || !res.ok) {
					const code = res?.error_code || '';
					view.aiSummaryError(res?.error_message || 'Unable to generate AI summary.');
					view.aiSummaryErrorFix(res?.recommended_fix || '');
					view.aiSummaryNeedsConsent('consent_required' === code);
					view.aiSummaryNeedsSettings('not_configured' === code || 'auth_invalid' === code);
					view.aiSummaryNeedsRetry(!view.aiSummaryNeedsConsent() && 'feature_disabled' !== code);
					if (res?.sender_context) {
						view.aiSenderContext(res.sender_context);
					}
					if ('rate_limit_429' === code && res?.retry_after_sec > 0) {
						startRetryCountdown(res.retry_after_sec);
					}
					return;
				}

				putCached(targetKey, res);
				applyResult(res, mode);
			}).catch(err => {
				if (err?.aborted || seq !== activeRequestSeq) {
					return;
				}
				view.aiSummaryLoading(false);
				view.aiSummaryError(err.message || 'AI summary request failed or timed out.');
				view.aiSummaryErrorFix('Check Settings → AI or click Retry.');
				view.aiSummaryNeedsRetry(true);
			});
		};

		view.aiSummarizeClick = () => {
			if (!loggedIn()) {
				return;
			}
			const msg = view.message?.();
			if (!msg) {
				return;
			}
			if (view.aiSummaryOpen() && view.aiSummaryData() && 'single' === view.aiSummaryMode()) {
				view.aiBodyCollapsed(!view.aiBodyCollapsed());
				return;
			}
			const cached = getCached(msgKey(msg, 'single'));
			if (cached) {
				applyResult({ ...cached, cached: true }, 'single');
				view.aiSummaryOpen(true);
				return;
			}
			runSummary('single', false);
		};

		view.aiSummarizeThread = () => {
			if (!loggedIn()) {
				return;
			}
			view.aiSummaryMode('thread');
			runSummary('thread', false);
		};

		view.aiToggleScope = () => {
			const nextMode = view.aiSummaryMode() === 'thread' ? 'single' : 'thread';
			const msg = view.message?.();
			if (!msg) {
				return;
			}
			const cached = getCached(msgKey(msg, nextMode));
			if (cached) {
				applyResult({ ...cached, cached: true }, nextMode);
				return;
			}
			runSummary(nextMode, false);
		};

		view.aiSummaryRegenerate = () => runSummary(view.aiSummaryMode(), true);
		view.aiSummaryRetry = () => runSummary(view.aiSummaryMode(), false);
		view.aiSummaryClose = () => {
			if (summaryAbortCtrl) {
				summaryAbortCtrl.abort();
			}
			view.aiSummaryOpen(false);
		};
		view.aiSummaryCollapseToggle = () => view.aiBodyCollapsed(!view.aiBodyCollapsed());
		view.aiToggleLayout = () => {
			view.aiLayoutSide(!view.aiLayoutSide());
			syncSideLayoutClass();
		};
		view.aiToggleLowConfTip = () => view.aiLowConfOpen(!view.aiLowConfOpen());
		view.aiTogglePiiPopover = () => view.aiPiiPopoverOpen(!view.aiPiiPopoverOpen());
		view.aiToggleTakeawaysExpanded = () => view.aiTakeawaysExpanded(!view.aiTakeawaysExpanded());
		view.aiToggleQaPanel = () => {
			view.aiQaOpen(!view.aiQaOpen());
			return true;
		};

		view.aiOpenSettings = () => {
			rl.route?.set?.('settings/ai') || (location.hash = '#/settings/ai');
			return false;
		};

		view.aiAcceptConsentAndRetry = () => {
			view.aiSummaryLoading(true);
			view.aiSummaryError('');
			remoteCall('AiConsent', { consent: 1 }, CLIENT_TIMEOUT_MS).then(res => {
				if (!res || !res.ok) {
					view.aiSummaryLoading(false);
					view.aiSummaryError(res?.error || 'Could not save consent.');
					return;
				}
				view.aiSummaryNeedsConsent(false);
				runSummary(view.aiSummaryMode(), false);
			}).catch(err => {
				view.aiSummaryLoading(false);
				view.aiSummaryError(err.message || 'Could not save consent.');
			});
		};

		// Cross-Feature Integration: Reply with AI from Summary Card or Action Item (Sec 9.1)
		const openReplyWithPrompt = promptSeed => {
			const msg = view.message?.();
			if (!msg || typeof view.replyCommand !== 'function') {
				return;
			}
			const bodyEl = document.querySelector('#messageItem .bodyText');
			const bodySnippet = bodyEl ? (bodyEl.innerText || '').trim().slice(0, 3000) : '';
			const takeaways = (view.aiSummaryData()?.key_takeaways || []).slice(0, 4).join('; ');
			pendingComposeIntent = {
				autoOpen: true,
				prompt: promptSeed,
				threadContext: [
					`From: ${msg.senderEmailsString || ''}`,
					`Subject: ${msg.subject?.() || ''}`,
					takeaways ? `Summary Takeaways: ${takeaways}` : '',
					bodySnippet
				].filter(Boolean).join('\n'),
				knownNames: view.aiSenderContext()?.name ? [view.aiSenderContext().name] : []
			};
			view.replyCommand();
		};

		view.aiReplyWithAiSummary = () => {
			const s = view.aiSummaryData();
			const firstTask = s?.action_items?.[0]?.task;
			const seed = firstTask
				? `Reply addressing this key point and action item: ${firstTask}`
				: `Draft a helpful reply addressing the key points in "${view.message?.()?.subject?.() || 'this email'}"`;
			openReplyWithPrompt(seed);
		};

		// Interactive Streaming Q&A + Citation Highlighting (Sec 3.4.1)
		const submitQaStream = async question => {
			const msg = view.message?.();
			const q = String(question || '').trim();
			if (!q || !msg || !msg.folder || !(msg.uid > 0) || view.aiQaBusy()) {
				return;
			}
			if (qaAbortCtrl) {
				qaAbortCtrl.abort();
			}
			qaAbortCtrl = new AbortController();

			const mId = baseMsgId(msg);
			const turn = {
				question: q,
				answer: ko.observable(''),
				citations: ko.observableArray([])
			};
			view.aiQaOpen(true);
			view.aiQaBusy(true);
			view.aiQaError('');
			view.aiQaHistory.push(turn);
			qaHistoryStore.set(mId, view.aiQaHistory());
			view.aiQaInput('');

			try {
				const priorTurns = view.aiQaHistory()
					.slice(0, -1)
					.map(t => ({ question: t.question, answer: typeof t.answer === 'function' ? t.answer() : t.answer }));

				await streamQaRequest({
					folder: msg.folder,
					uid: msg.uid,
					question: q,
					history: priorTurns,
					include_thread: 'thread' === view.aiSummaryMode() ? 1 : 0,
					thread_uids: msg.threads?.() || []
				}, frame => {
					if (baseMsgId(view.message?.()) !== mId) {
						return;
					}
					if (frame.ok === false) {
						view.aiQaError(frame.error_message || 'Q&A failed.');
						return;
					}
					if (frame.delta) {
						turn.answer(turn.answer() + frame.delta);
					}
					if (frame.done) {
						if (frame.answer && !turn.answer()) {
							turn.answer(frame.answer);
						}
						if (Array.isArray(frame.citations) && frame.citations.length) {
							turn.citations(frame.citations.map((c, idx) => ({
								...c,
								label: `[${idx + 1}] ${c.snippet || ''}`,
								highlight: () => view.aiHighlightCitation(c)
							})));
						}
					}
				}, qaAbortCtrl.signal);
			} catch (err) {
				if (!err?.aborted && baseMsgId(view.message?.()) === mId) {
					view.aiQaError(err.message || 'Q&A streaming failed.');
				}
			} finally {
				if (baseMsgId(view.message?.()) === mId) {
					view.aiQaBusy(false);
				}
			}
		};

		view.aiSubmitQuestion = () => {
			submitQaStream(view.aiQaInput());
			return false;
		};
		view.aiAskQuick = q => submitQaStream(q);

		view.aiHighlightCitation = citation => {
			const snippet = String(citation?.snippet || '').trim();
			const bodyEl = document.querySelector('#messageItem .bodyText');
			if (!bodyEl || !snippet) {
				return;
			}
			bodyEl.querySelectorAll('mark.ai-citation-highlight').forEach(mark => {
				const parent = mark.parentNode;
				parent?.replaceChild(document.createTextNode(mark.textContent || ''), mark);
				parent?.normalize();
			});

			const term = String(citation?.term || '').trim();
			const probes = [
				snippet.length > 36 ? snippet.slice(0, 36).trim() : snippet,
				snippet.length > 18 ? snippet.slice(0, 18).trim() : snippet,
				term
			].filter(p => p && p.length >= 3);

			for (const probe of probes) {
				const walker = document.createTreeWalker(bodyEl, NodeFilter.SHOW_TEXT);
				let node;
				while ((node = walker.nextNode())) {
					const idx = (node.nodeValue || '').toLowerCase().indexOf(probe.toLowerCase());
					if (idx !== -1) {
						const range = document.createRange();
						range.setStart(node, idx);
						range.setEnd(node, Math.min(node.nodeValue.length, idx + probe.length));
						const mark = document.createElement('mark');
						mark.className = 'ai-citation-highlight';
						range.surroundContents(mark);
						mark.scrollIntoView({ behavior: 'smooth', block: 'center' });
						return;
					}
				}
			}
		};

		view.aiSendFeedback = (feature, rating) => {
			view.aiFeedbackSent(rating);
			remoteCall('AiFeedback', { feature: feature || 'summary', rating }, 8000).catch(() => {});
		};

		view.aiExportItemIcs = item => {
			const subj = view.message?.()?.subject?.() || '';
			downloadFile('action-item.ics', buildIcsContent([item], subj), 'text/calendar;charset=utf-8');
			view.aiExportNotice('Downloaded .ics calendar event.');
		};
		view.aiGoogleCalendarUrl = item => googleCalHref(item, view.message?.()?.subject?.() || '');
		view.aiExportItemNextcloud = item => {
			const subj = view.message?.()?.subject?.() || '';
			const rawText = buildIcsContent([item], subj);
			rl.nextcloud.selectCalendar()
				.then(href => href && rl.nextcloud.calendarPut(href, { rawText }))
				.then(ok => ok && view.aiExportNotice('Added action item to Nextcloud Calendar.'))
				.catch(() => view.aiExportNotice('Could not add to Nextcloud Calendar.'));
		};
		view.aiCopyActionTask = item => {
			const txt = item?.task ? `${item.task}${item.due_date ? ` (Due: ${item.due_date})` : ''}` : '';
			if (txt) {
				navigator.clipboard?.writeText(txt)
					.then(() => view.aiExportNotice('Copied task to clipboard.'))
					.catch(() => view.aiExportNotice('Clipboard access denied.'));
			}
		};
		view.aiExportItemWebhook = item => {
			const msg = view.message?.();
			view.aiExportNotice('Sending to task webhook...');
			remoteCall('AiExportWebhook', {
				item,
				meta: {
					subject: msg?.subject?.() || '',
					from: msg?.senderEmailsString || '',
					folder: msg?.folder || '',
					uid: msg?.uid || 0
				}
			}, 10000).then(res => {
				view.aiExportNotice(res.ok ? 'Exported action item to task app.' : (res.error_message || 'Webhook export failed.'));
			}).catch(err => view.aiExportNotice(err.message || 'Webhook export failed.'));
		};

		const handleMessageChange = msg => {
			if (autoRunTimer) {
				clearTimeout(autoRunTimer);
				autoRunTimer = null;
			}
			if (summaryAbortCtrl) {
				summaryAbortCtrl.abort();
				summaryAbortCtrl = null;
			}
			if (qaAbortCtrl) {
				qaAbortCtrl.abort();
				qaAbortCtrl = null;
			}
			clearRetryCountdown();

			activeRequestSeq++;
			view.aiSummaryLoading(false);
			view.aiSummaryError('');
			view.aiSummaryErrorFix('');
			view.aiSummaryNeedsRetry(false);
			view.aiSummaryNeedsSettings(false);
			view.aiSummaryNeedsConsent(false);
			view.aiSummaryWarnings([]);
			view.aiSenderContext(null);
			view.aiPrivacyMeta(null);
			view.aiTelemetryMeta(null);
			view.aiExportNotice('');
			view.aiLowConfOpen(false);
			view.aiPiiPopoverOpen(false);
			view.aiFeedbackSent('');
			view.aiQaBusy(false);
			view.aiQaError('');
			view.aiQaInput('');
			syncSideLayoutClass();

			if (!msg || !msg.folder || !(msg.uid > 0)) {
				view.aiSummaryOpen(false);
				view.aiSummaryData(null);
				view.aiActionItems([]);
				view.aiQaHistory([]);
				return;
			}

			// Restore per-view Q&A session history if user returns to same message (Sec 3.4.1)
			const mId = baseMsgId(msg);
			view.aiQaHistory(qaHistoryStore.get(mId) || []);

			if (!featureState.summary() || !loggedIn()) {
				view.aiSummaryOpen(false);
				view.aiSummaryData(null);
				view.aiActionItems([]);
				return;
			}

			const key = msgKey(msg, 'single');
			const clientCached = getCached(key);
			if (clientCached) {
				applyResult({ ...clientCached, cached: true }, 'single');
				view.aiSummaryOpen(true);
				return;
			}

			view.aiSummaryMode('single');
			view.aiSummaryData(null);
			view.aiActionItems([]);
			view.aiSummaryOpen(true);
			view.aiSummaryLoading(true);
			const expectedKey = key;
			autoRunTimer = setTimeout(() => {
				autoRunTimer = null;
				if (msgKey(view.message?.(), 'single') === expectedKey) {
					runSummary('single', false);
				}
			}, 180);
		};

		view.message.subscribe(handleMessageChange);
		if (view.message?.()) {
			handleMessageChange(view.message());
		}

		// Keyboard shortcut Alt+Shift+S to summarize / focus summary card (Sec 9.3)
		document.addEventListener('keydown', ev => {
			if (!featureState.summary() || !view.message?.()) {
				return;
			}
			if (ev.altKey && ev.shiftKey && ev.key.toLowerCase() === 's') {
				ev.preventDefault();
				view.aiSummarizeClick();
			}
		});
	});

})(window.rl);
