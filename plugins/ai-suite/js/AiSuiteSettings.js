(rl => {
	if (!rl) {
		return;
	}

	const EMPTY_TELEMETRY = {
		requests_total: 0,
		by_feature: { summary: 0, draft: 0, qa: 0, batch: 0 },
		cache_hits: 0,
		cache_hit_rate_pct: 0,
		errors_total: 0,
		error_rate_pct: 0,
		error_distribution: {
			rate_limit_429: 0,
			timeout: 0,
			auth_error: 0,
			schema_fallback: 0,
			network_error: 0,
			other: 0
		},
		latency: { avg_ms: 0, p95_ms: 0, last_ms: 0, max_ms: 0 },
		tokens: {
			prompt: 0,
			completion: 0,
			total: 0,
			current_month: { prompt: 0, completion: 0, total: 0 }
		},
		feedback: { up: 0, down: 0, report: 0 }
	};

	const DEFAULT_MODELS = {
		openai: 'gpt-4o-mini',
		anthropic: 'claude-3-5-haiku-latest',
		gemini: 'gemini-2.5-flash',
		mistral: 'mistral-small-latest',
		ollama: 'llama3.2',
		custom: 'gpt-4o-mini'
	};

	class AiSuiteSettings {
		constructor() {
			this.loading = ko.observable(false);
			this.saving = ko.observable(false);
			this.testing = ko.observable(false);

			this.providers = ko.observableArray([
				{ id: 'openai', label: 'OpenAI', zdr_note: '' },
				{ id: 'anthropic', label: 'Anthropic (Claude)', zdr_note: '' },
				{ id: 'gemini', label: 'Google Gemini', zdr_note: '' },
				{ id: 'mistral', label: 'Mistral AI', zdr_note: '' },
				{ id: 'ollama', label: 'Ollama (Self-Hosted / Local)', zdr_note: '' },
				{ id: 'custom', label: 'Custom (OpenAI-Compatible HTTPS)', zdr_note: '' }
			]);

			this.overrideProviders = ko.computed(() => [
				{ id: '', label: 'Default Provider' },
				...(this.providers() || [])
			]);

			this.provider = ko.observable('openai');
			this.model = ko.observable('gpt-4o-mini');
			this.customUrl = ko.observable('');
			this.apiKeyInput = ko.observable('');
			this.hasApiKey = ko.observable(false);
			this.providerReady = ko.observable(false);
			this.apiKeyMask = ko.observable('');
			this.keySource = ko.observable('none');
			this.allowUserKeys = ko.observable(true);
			this.providerProfiles = {};
			this._lastProvider = 'openai';
			this._applyingPayload = false;

			// Independent Feature Toggles & Per-Feature Model Selection
			this.summaryEnabled = ko.observable(true);
			this.draftEnabled = ko.observable(true);
			this.qaEnabled = ko.observable(true);
			this.summaryProvider = ko.observable('');
			this.summaryModel = ko.observable('');
			this.draftProvider = ko.observable('');
			this.draftModel = ko.observable('');
			this.qaProvider = ko.observable('');
			this.qaModel = ko.observable('');

			this.gdprConsent = ko.observable(false);
			this.gdprConsentAt = ko.observable(0);
			this.piiScrubbing = ko.observable(true);
			this.scrubEmails = ko.observable(true);
			this.enforceZdr = ko.observable(true);
			this.cacheTtl = ko.observable('86400');
			this.contextWindow = ko.observable(16000);
			this.summaryLanguage = ko.observable('auto');

			this.webhookUrl = ko.observable('');
			this.webhookSecretInput = ko.observable('');
			this.hasWebhookSecret = ko.observable(false);
			this.monthlyTokenBudget = ko.observable(0);

			this.cryptoCipher = ko.observable('aes-256-gcm');
			this.cryptoSupported = ko.observable(true);
			this.telemetry = ko.observable(EMPTY_TELEMETRY);

			this.testStatus = ko.observable('idle');
			this.testMessage = ko.observable('');
			this.testFix = ko.observable('');

			this.saveMessage = ko.observable('');
			this.saveError = ko.observable(false);

			this.busy = ko.computed(() => this.loading() || this.saving() || this.testing());

			this.providerZdrNote = ko.computed(() => {
				const found = (this.providers() || []).find(p => p.id === this.provider());
				return found?.zdr_note || '';
			});

			this.modelPlaceholder = ko.computed(() =>
				DEFAULT_MODELS[this.provider()] || 'gpt-4o-mini'
			);

			this.endpointPlaceholder = ko.computed(() =>
				'ollama' === this.provider()
					? 'http://127.0.0.1:11434/v1/chat/completions'
					: 'https://your-gateway.example.com/v1/chat/completions'
			);

			this.apiKeyPlaceholder = ko.computed(() => {
				if (this.hasApiKey()) {
					return this.apiKeyMask() ? `Saved: ${this.apiKeyMask()}` : 'Saved (AES-256-GCM encrypted)';
				}
				return 'Enter API key...';
			});

			this.savedKeyStatus = ko.computed(() => {
				if (!this.hasApiKey()) {
					return '';
				}
				return 'admin' === this.keySource()
					? 'Using server default key'
					: `Saved key: ${this.apiKeyMask()}`;
			});

			this.cryptoBadge = ko.computed(() =>
				this.cryptoSupported()
					? 'AES-256-GCM + TLS 1.3'
					: 'AES-256-GCM unavailable on server'
			);

			this.consentTimestampText = ko.computed(() => {
				const ts = Number(this.gdprConsentAt() || 0);
				return ts ? 'Consent recorded: ' + new Date(ts * 1000).toLocaleString() : '';
			});

			this.teleRequests = ko.computed(() => Number(this.telemetry()?.requests_total ?? 0));
			this.teleFeatureMix = ko.computed(() => {
				const t = this.telemetry() || {};
				const f = t.by_feature || {};
				return `Cache hit ${Number(t.cache_hit_rate_pct ?? 0)}% · Sum:${Number(f.summary ?? 0)} Draft:${Number(f.draft ?? 0)} QA:${Number(f.qa ?? 0)}`;
			});
			this.teleAvgLatency = ko.computed(() => `${Number(this.telemetry()?.latency?.avg_ms ?? 0)} ms`);
			this.teleLatencySub = ko.computed(() => {
				const lat = this.telemetry()?.latency || {};
				return `P95: ${Number(lat.p95_ms ?? 0)} ms · Max: ${Number(lat.max_ms ?? 0)} ms`;
			});
			this.teleErrorRate = ko.computed(() => `${Number(this.telemetry()?.error_rate_pct ?? 0)}%`);
			this.teleErrorDist = ko.computed(() => {
				const dist = this.telemetry()?.error_distribution || {};
				return `429: ${Number(dist.rate_limit_429 ?? 0)} · Auth: ${Number(dist.auth_error ?? 0)} · Timeout: ${Number(dist.timeout ?? 0)}`;
			});
			this.teleTokensMonth = ko.computed(() => Number(this.telemetry()?.tokens?.current_month?.total ?? 0));
			this.teleTokensSub = ko.computed(() => {
				const cur = this.telemetry()?.tokens?.current_month || {};
				return `Prompt: ${Number(cur.prompt ?? 0)} · Comp: ${Number(cur.completion ?? 0)}`;
			});
			this.teleFeedbackVal = ko.computed(() => {
				const fb = this.telemetry()?.feedback || {};
				return `👍 ${Number(fb.up ?? 0)} / 👎 ${Number(fb.down ?? 0)}`;
			});
			this.teleFeedbackSub = ko.computed(() => {
				const fb = this.telemetry()?.feedback || {};
				return `Reports: ${Number(fb.report ?? 0)}`;
			});

			this.provider.subscribe(nextProvider => {
				if (this._applyingPayload) {
					this._lastProvider = nextProvider;
					return;
				}
				if (this._lastProvider && this._lastProvider !== nextProvider) {
					this.snapshotProviderProfile(this._lastProvider);
				}
				this._lastProvider = nextProvider;
				this.restoreProviderProfile(nextProvider);
				this.testStatus('idle');
				this.testMessage('');
				this.testFix('');
			});
		}

		snapshotProviderProfile(providerId) {
			if (!providerId) {
				return;
			}
			const prev = this.providerProfiles[providerId] || {};
			const typedKey = String(this.apiKeyInput() || '').trim();
			this.providerProfiles[providerId] = {
				model: String(this.model() || '').trim(),
				custom_url: String(this.customUrl() || '').trim(),
				api_key_input: typedKey,
				clear_api_key: !!prev.clear_api_key && !typedKey,
				has_api_key: !!this.hasApiKey(),
				provider_ready: !!this.providerReady(),
				api_key_mask: this.apiKeyMask() || '',
				key_source: this.keySource() || 'none'
			};
		}

		restoreProviderProfile(providerId) {
			const prof = this.providerProfiles[providerId] || {};
			this.model(prof.model || DEFAULT_MODELS[providerId] || 'gpt-4o-mini');
			this.customUrl(prof.custom_url || '');
			this.apiKeyInput(prof.api_key_input || '');
			this.hasApiKey(!!prof.has_api_key);
			this.providerReady(!!prof.provider_ready);
			this.apiKeyMask(prof.api_key_mask || '');
			this.keySource(prof.key_source || 'none');
		}

		onBuild() {
			this.loadSettings();
		}

		onShow() {
			this.loadSettings();
		}

		loadSettings() {
			this.loading(true);
			this.saveMessage('');
			rl.pluginRemoteRequest((iError, oData) => {
				this.loading(false);
				if (iError || !oData?.Result) {
					return;
				}
				this.applyPayload(oData.Result);
			}, 'AiSettings', { mode: 'get' });
		}

		applyPayload(res) {
			this._applyingPayload = true;
			try {
				if (Array.isArray(res.providers)) {
					this.providers(res.providers);
				}
				const s = res.settings || {};
				const activeProvider = s.provider || 'openai';
				const nextProfiles = {};
				const serverProfiles = s.provider_configs || {};

				Object.keys(DEFAULT_MODELS).forEach(pid => {
					const srv = serverProfiles[pid] || {};
					nextProfiles[pid] = {
						model: srv.model || DEFAULT_MODELS[pid] || 'gpt-4o-mini',
						custom_url: srv.custom_url || '',
						api_key_input: '',
						clear_api_key: false,
						has_api_key: !!srv.has_api_key,
						provider_ready: !!srv.provider_ready,
						api_key_mask: srv.api_key_mask || '',
						key_source: srv.key_source || 'none'
					};
				});

				nextProfiles[activeProvider] = {
					model: s.model || nextProfiles[activeProvider]?.model || DEFAULT_MODELS[activeProvider] || 'gpt-4o-mini',
					custom_url: s.custom_url ?? nextProfiles[activeProvider]?.custom_url ?? '',
					api_key_input: '',
					clear_api_key: false,
					has_api_key: !!s.has_api_key,
					provider_ready: !!s.provider_ready,
					api_key_mask: s.api_key_mask || '',
					key_source: s.key_source || 'none'
				};

				this.providerProfiles = nextProfiles;
				this.provider(activeProvider);
				this._lastProvider = activeProvider;
				this.restoreProviderProfile(activeProvider);
				this.allowUserKeys(s.allow_user_keys !== false);

			this.summaryEnabled(s.summary_enabled !== false);
			this.draftEnabled(s.draft_enabled !== false);
			this.qaEnabled(s.qa_enabled !== false);
			this.summaryProvider(s.summary_provider || '');
			this.summaryModel(s.summary_model || '');
			this.draftProvider(s.draft_provider || '');
			this.draftModel(s.draft_model || '');
			this.qaProvider(s.qa_provider || '');
			this.qaModel(s.qa_model || '');

			this.gdprConsent(!!s.gdpr_consent);
			this.gdprConsentAt(Number(s.gdpr_consent_at || 0));
			this.piiScrubbing(s.pii_scrubbing !== false);
			this.scrubEmails(s.scrub_emails !== false);
			this.enforceZdr(s.enforce_zdr !== false);
			this.cacheTtl(String(s.cache_ttl || 86400));
			this.contextWindow(Number(s.context_window || 16000));
			this.summaryLanguage(s.summary_language || 'auto');

			this.webhookUrl(s.webhook_url || '');
			this.hasWebhookSecret(!!s.has_webhook_secret);
			this.monthlyTokenBudget(Number(s.monthly_token_budget || 0));

			if (res.crypto) {
				this.cryptoCipher(res.crypto.cipher || 'aes-256-gcm');
				this.cryptoSupported(!!res.crypto.supported);
			}
			if (res.telemetry) {
				this.telemetry(res.telemetry);
			}
			window.dispatchEvent(new CustomEvent('ai-suite-settings-updated', { detail: s }));
			} finally {
				this._applyingPayload = false;
			}
		}

		saveSettings() {
			if (this.busy()) {
				return;
			}
			this.saving(true);
			this.saveMessage('');
			this.saveError(false);

			const activeProvider = this.provider();
			this.snapshotProviderProfile(activeProvider);

			const providerConfigs = {};
			Object.entries(this.providerProfiles).forEach(([pid, prof]) => {
				if (!prof) {
					return;
				}
				const entry = {
					model: prof.model || DEFAULT_MODELS[pid] || 'gpt-4o-mini',
					custom_url: prof.custom_url || ''
				};
				if (prof.api_key_input) {
					entry.api_key = prof.api_key_input;
				} else if (prof.clear_api_key) {
					entry.clear_api_key = 1;
				}
				providerConfigs[pid] = entry;
			});

			const params = {
				mode: 'save',
				provider: activeProvider,
				model: String(this.model() || '').trim(),
				custom_url: String(this.customUrl() || '').trim(),
				provider_configs: providerConfigs,
				summary_enabled: this.summaryEnabled() ? 1 : 0,
				draft_enabled: this.draftEnabled() ? 1 : 0,
				qa_enabled: this.qaEnabled() ? 1 : 0,
				summary_provider: this.summaryProvider() || '',
				summary_model: String(this.summaryModel() || '').trim(),
				draft_provider: this.draftProvider() || '',
				draft_model: String(this.draftModel() || '').trim(),
				qa_provider: this.qaProvider() || '',
				qa_model: String(this.qaModel() || '').trim(),
				gdpr_consent: this.gdprConsent() ? 1 : 0,
				pii_scrubbing: this.piiScrubbing() ? 1 : 0,
				scrub_emails: this.scrubEmails() ? 1 : 0,
				enforce_zdr: this.enforceZdr() ? 1 : 0,
				cache_ttl: Number(this.cacheTtl() || 86400),
				context_window: Number(this.contextWindow() || 16000),
				summary_language: this.summaryLanguage(),
				webhook_url: String(this.webhookUrl() || '').trim(),
				monthly_token_budget: Number(this.monthlyTokenBudget() || 0)
			};

			const newKey = String(this.apiKeyInput() || '').trim();
			if (newKey) {
				params.api_key = newKey;
			}
			const newSecret = String(this.webhookSecretInput() || '').trim();
			if (newSecret) {
				params.webhook_secret = newSecret;
			}

			rl.pluginRemoteRequest((iError, oData) => {
				this.saving(false);
				const res = oData?.Result;
				if (iError || !res || !res.ok) {
					this.saveError(true);
					this.saveMessage(res?.error || oData?.message || 'Failed to save AI Suite settings.');
					return;
				}
				this.apiKeyInput('');
				this.webhookSecretInput('');
				this.applyPayload(res);
				this.saveError(false);
				this.saveMessage('Settings encrypted and saved.');
			}, 'AiSettings', params);
		}

		clearApiKey() {
			if (this.busy()) {
				return;
			}
			const targetProvider = this.provider();
			this.saving(true);
			rl.pluginRemoteRequest((iError, oData) => {
				this.saving(false);
				if (!iError && oData?.Result?.ok) {
					this.apiKeyInput('');
					const srvProf = oData.Result.settings?.provider_configs?.[targetProvider] || {};
					this.providerProfiles[targetProvider] = {
						...(this.providerProfiles[targetProvider] || {}),
						api_key_input: '',
						clear_api_key: false,
						has_api_key: !!srvProf.has_api_key,
						provider_ready: !!srvProf.provider_ready,
						api_key_mask: srvProf.api_key_mask || '',
						key_source: srvProf.key_source || 'none'
					};
					if (this.provider() === targetProvider) {
						this.hasApiKey(!!srvProf.has_api_key);
						this.providerReady(!!srvProf.provider_ready);
						this.apiKeyMask(srvProf.api_key_mask || '');
						this.keySource(srvProf.key_source || 'none');
					}
					this.saveError(false);
					this.saveMessage('Stored API key removed.');
				}
			}, 'AiSettings', { mode: 'save', clear_api_key: 1, clear_provider: targetProvider });
		}

		clearWebhookSecret() {
			if (this.busy()) {
				return;
			}
			this.saving(true);
			rl.pluginRemoteRequest((iError, oData) => {
				this.saving(false);
				if (!iError && oData?.Result?.ok) {
					this.webhookSecretInput('');
					this.applyPayload(oData.Result);
					this.saveError(false);
					this.saveMessage('Webhook secret removed.');
				}
			}, 'AiSettings', { mode: 'save', clear_webhook_secret: 1 });
		}

		testConnection() {
			if (this.busy()) {
				return;
			}
			this.testing(true);
			this.testStatus('idle');
			this.testMessage('');
			this.testFix('');

			const params = {
				provider: this.provider(),
				model: String(this.model() || '').trim(),
				custom_url: String(this.customUrl() || '').trim()
			};
			const rawKey = String(this.apiKeyInput() || '').trim();
			if (rawKey) {
				params.api_key = rawKey;
			}

			rl.pluginRemoteRequest((iError, oData) => {
				this.testing(false);
				const res = oData?.Result;
				if (iError || !res) {
					this.testStatus('fail');
					this.testMessage(oData?.message || 'Connection test failed.');
					this.testFix('Verify SnappyMail server connectivity and try again.');
					return;
				}
				if (res.ok) {
					this.testStatus('ok');
					this.testMessage(`${res.message} (${res.latency_ms || 0} ms · ${res.tls || 'TLS 1.3'})`);
					this.testFix('');
				} else {
					this.testStatus('fail');
					this.testMessage(res.message || 'Connection test failed.');
					this.testFix(res.recommended_fix || '');
				}
				this.loadTelemetryRefresh();
			}, 'AiTestConnection', params, 15000);
		}

		loadTelemetryRefresh() {
			rl.pluginRemoteRequest((iError, oData) => {
				if (!iError && oData?.Result?.telemetry) {
					this.telemetry(oData.Result.telemetry);
				}
			}, 'AiSettings', { mode: 'get' });
		}

		exportTelemetry() {
			rl.pluginRemoteRequest((iError, oData) => {
				if (iError || !oData?.Result?.ok) {
					return;
				}
				const json = JSON.stringify(oData.Result, null, 2);
				const blob = new Blob([json], { type: 'application/json;charset=utf-8' });
				const url = URL.createObjectURL(blob);
				const a = document.createElement('a');
				a.href = url;
				a.download = 'ai-suite-usage-export.json';
				document.body.appendChild(a);
				a.click();
				a.remove();
				setTimeout(() => URL.revokeObjectURL(url), 1000);
			}, 'AiExportTelemetry');
		}

		purgeData(optOut) {
			if (optOut && !window.confirm('Revoke AI processing consent, delete your stored API keys, and erase all cached summaries and telemetry?')) {
				return;
			}
			this.saving(true);
			rl.pluginRemoteRequest((iError, oData) => {
				this.saving(false);
				if (!iError && oData?.Result?.ok) {
					this.saveError(false);
					this.saveMessage(optOut
						? 'Opted out and erased all cached summaries, keys, and telemetry.'
						: `Purged ${oData.Result.cache_entries_deleted || 0} cached summary file(s).`
					);
					this.loadSettings();
				}
			}, 'AiPurgeData', { opt_out: optOut ? 1 : 0 });
		}
	}

	rl.addSettingsViewModel(
		AiSuiteSettings,
		'AiSuiteSettingsTab',
		'AI_SUITE/SETTINGS_TAB',
		'ai'
	);

})(window.rl);
