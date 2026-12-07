(rl => { if (rl) {

	const esc = s => String(s).replace(/[&<>"]/g, c => '&#' + c.charCodeAt(0) + ';');

	// The sign-in page: "Sign in with <provider>" under the usual form, when the server has it configured
	addEventListener('rl-view-model', e => {
		const vm = e.detail, provider = rl.settings.get('LoginOidc');
		if (!vm || 'Login' !== vm.viewModelTemplateID || !provider) return;
		const form = vm.viewModelDom?.querySelector('form');
		if (!form || form.querySelector('.login-oidc')) return;
		const box = document.createElement('div');
		box.className = 'login-oidc';
		box.innerHTML = '<div class="login-oidc-or"><span>' + esc(rl.i18n('LOGIN_OIDC/OR')) + '</span></div>'
			+ '<a class="btn login-oidc-button" href="./?LoginOidc">'
			+ '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path><path d="m9 12 2 2 4-4"></path></svg>'
			+ '<span>' + esc(rl.i18n('LOGIN_OIDC/SIGN_IN_WITH', { PROVIDER: provider })) + '</span></a>';
		form.append(box);
	});

	// A linked phone scanned a new device's QR code: <webmail>#login-oidc-pair=<id>.<key>. The part after # never
	// reaches a server; it is kept for this tab (through a sign-in, if needed) and taken out of the address at once.
	const PAIR = 'login-oidc-pair';
	const m = location.hash.match(/^#login-oidc-pair=([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]{43})$/);
	if (m) {
		try { sessionStorage.setItem(PAIR, m[1] + '.' + m[2]); } catch (e) {}
		history.replaceState(null, '', location.pathname + location.search);
	}
	const pairNow = () => {
		let v = null;
		try { v = sessionStorage.getItem(PAIR); sessionStorage.removeItem(PAIR); } catch (e) {}
		const [id, key] = (v || '').split('.');
		if (!id || !key) return;
		rl.pluginRemoteRequest((iError, oData) => {
			const r = oData?.Result;
			if (iError || !r || r.error) {
				alert(rl.i18n('LOGIN_OIDC/PAIR_GONE'));
				return;
			}
			if (!confirm(rl.i18n('LOGIN_OIDC/PAIR_ASK', { NAME: r.name }))) return;
			rl.pluginRemoteRequest((iError2, oData2) => {
				const r2 = oData2?.Result;
				alert(rl.i18n(!iError2 && r2?.ok ? 'LOGIN_OIDC/PAIR_DONE'
					: 'not_this_device' === r2?.error ? 'LOGIN_OIDC/PAIR_NOT_HERE'
					: 'off' === r2?.error ? 'LOGIN_OIDC/PAIR_OFF' : 'LOGIN_OIDC/PAIR_GONE'));
			}, 'LoginOidcPairConfirm', { id, key });
		}, 'LoginOidcPairInfo', { id });
	};
	// once signed in (the mail or the settings are on screen)
	addEventListener('rl-view-model', e => {
		const id = e.detail?.viewModelTemplateID || '';
		if (/^(MailMessageList|SettingsPane|MailFolderList)$/.test(id)) setTimeout(pairNow, 300);
	});

	// Settings → Sign-in: the devices this mailbox opens from, pairing by QR code, forget them
	class LoginOidcSettings
	{
		constructor()
		{
			this.configured = ko.observable(false);
			this.email = ko.observable('');
			this.provider = ko.observable('');
			this.devices = ko.observableArray([]);
			this.pairing = ko.observable(false);
			this.pairing.subscribe(on => this.loading || rl.pluginRemoteRequest((iError, oData) => {
				if (iError || !oData?.Result) {
					this.message(rl.i18n('LOGIN_OIDC/FAILED'));
					this.loading = true; this.pairing(!on); this.loading = false;
				}
			}, 'LoginOidcSetPairing', { on: on ? 1 : 0 }));
			this.message = ko.observable('');
			this.linkedText = ko.computed(() => rl.i18n('LOGIN_OIDC/LINKED', { EMAIL: esc(this.email()), PROVIDER: esc(this.provider()) }));
			this.titleText = ko.computed(() => rl.i18n('LOGIN_OIDC/SETTINGS_TITLE', { PROVIDER: this.provider() || 'OpenID Connect' }));
			this.notLinkedText = ko.computed(() => rl.i18n('LOGIN_OIDC/NOT_LINKED', { PROVIDER: this.provider() }));
		}

		onShow()
		{
			this.message('');
			this.load();
		}

		load()
		{
			rl.pluginRemoteRequest((iError, oData) => {
				const r = oData?.Result;
				if (iError || !r) return;
				const day = new Intl.DateTimeFormat(document.documentElement.lang || undefined, { dateStyle: 'medium' });
				this.configured(!!r.configured);
				this.email(r.email || '');
				this.provider(r.provider || '');
				this.devices((r.devices || []).map(d => ({ ...d, mine: rl.i18n('LOGIN_OIDC/THIS_DEVICE'), forgetText: rl.i18n('LOGIN_OIDC/FORGET'),
					when: d.last ? rl.i18n('LOGIN_OIDC/LAST_USED', { WHEN: day.format(new Date(d.last * 1000)) }) : '' })));
				this.loading = true; this.pairing(!!r.pairing); this.loading = false;
			}, 'LoginOidcStatus');
		}

		forget(device)
		{
			if (!confirm(rl.i18n('LOGIN_OIDC/FORGET_ASK'))) return;
			rl.pluginRemoteRequest((iError, oData) => {
				iError || !oData?.Result ? this.message(rl.i18n('LOGIN_OIDC/FAILED')) : this.devices.remove(device);
			}, 'LoginOidcForgetDevice', { id: device.id });
		}

		unlink()
		{
			if (!confirm(rl.i18n('LOGIN_OIDC/UNLINK_ASK'))) return;
			rl.pluginRemoteRequest(iError => {
				this.message(rl.i18n(iError ? 'LOGIN_OIDC/FAILED' : 'LOGIN_OIDC/UNLINKED'));
				iError || this.devices([]);
			}, 'LoginOidcUnlink');
		}
	}

	rl.addSettingsViewModel(LoginOidcSettings, 'LoginOidcSettingsTab', 'LOGIN_OIDC/TAB', 'sign-in');

}})(window.rl);
