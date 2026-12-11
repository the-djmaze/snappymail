((rl) => {
	// The server enforces the rule; this only asks for the code at the right moment.
	const NS = 'PLUGIN_MULTI_ACCOUNT_2FA/',
		t = (key) => rl.i18n(NS + key),
		request = (action, params) =>
			new Promise((resolve) =>
				rl.pluginRemoteRequest(
					(iError, data) =>
						resolve({
							result: iError ? null : data?.Result,
							reason: (data?.messageAdditional || '').match(/linked-2fa:([a-z-]+)/)?.[1] || ''
						}),
					action,
					params
				)
			),
		// Text for a reason code the server sent (linked-2fa:<reason>), in the user's language.
		reasonText = (reason, email) =>
			'not-enrolled' === reason
				? t('NOT_ENROLLED').replace('%EMAIL%', email)
				: 'locked' === reason
					? t('LOCKED')
					: 'invalid' === reason || 'required' === reason
						? t('INVALID')
						: t('UNAVAILABLE').replace('%EMAIL%', email),
		// Dialog asking for the code of `email`; resolves true once the server accepted it.
		askCode = (email) =>
			new Promise((resolve) => {
				const dialog = document.createElement('dialog');
				dialog.className = 'linked-2fa';
				// SnappyMail keeps a dialog transparent until it has the "animate" class.
				dialog.classList.add('animate');
				dialog.style.maxWidth = '460px';
				dialog.innerHTML =
					'<header><a href="#" class="close">×</a><h3></h3></header>' +
					'<form id="linked-2fa-form" class="modal-body form-horizontal" autocomplete="off">' +
					'<div class="control-group"><label class="account-label"></label><strong class="who"></strong></div>' +
					'<div class="control-group"><label class="code-label"></label>' +
					'<input name="code" type="text" class="input-large" inputmode="numeric" pattern="[0-9]{6}" maxlength="6"' +
					' required autocomplete="one-time-code"></div>' +
					'<div class="control-group"><label></label>' +
					'<span><input name="remember" type="checkbox" checked> <span class="remember"></span></span></div>' +
					'<div class="alert error" role="alert" hidden></div>' +
					'</form>' +
					'<footer><button type="button" class="btn cancel"></button> ' +
					'<button type="submit" form="linked-2fa-form" class="btn"></button></footer>';
				const form = dialog.querySelector('form'),
					error = dialog.querySelector('.error'),
					done = (ok) => {
						dialog.close();
						dialog.remove();
						resolve(ok);
					};
				dialog.querySelector('h3').textContent = t('TITLE');
				dialog.querySelector('.account-label').textContent = rl.i18n('GLOBAL/EMAIL');
				dialog.querySelector('.who').textContent = email;
				dialog.querySelector('.code-label').textContent = t('CODE_OF_ACCOUNT');
				dialog.querySelector('.remember').textContent = t('REMEMBER');
				dialog.querySelector('[type=submit]').textContent = t('VERIFY');
				dialog.querySelector('.cancel').textContent = t('CANCEL');
				dialog.querySelector('.cancel').addEventListener('click', () => done(false));
				dialog.querySelector('.close').addEventListener('click', (event) => {
					event.preventDefault();
					done(false);
				});
				dialog.addEventListener('cancel', () => done(false));
				form.addEventListener('submit', async (event) => {
					event.preventDefault();
					error.hidden = true;
					const answer = await request('LinkedTwoFactorVerify', {
						email,
						totp_code: form.code.value.trim(),
						totp_remember: form.remember.checked ? '1' : ''
					});
					if (true === answer.result) {
						done(true);
					} else {
						error.textContent = reasonText(answer.reason || 'invalid', email);
						error.hidden = false;
						form.code.select();
					}
				});
				document.body.append(dialog);
				dialog.showModal();
				form.code.focus();
			}),
		// True when the browser may open the linked account.
		allow = async (email) => {
			const state = (await request('LinkedTwoFactorStatus', { email })).result;
			if ('trusted' === state) {
				return true;
			}
			if ('required' === state) {
				return askCode(email);
			}
			alert(t('not-enrolled' === state ? 'NOT_ENROLLED' : 'UNAVAILABLE').replace('%EMAIL%', email));
			return false;
		};

	// Before the bindings are applied, so the menu uses the wrapped handler.
	addEventListener('rl-view-model.create', (e) => {
		const vm = e.detail;
		if ('SystemDropDown' !== vm?.viewModelTemplateID) {
			return;
		}
		// "Sign out" only leaves the account in use; the others stay signed in.
		const logout = vm.logoutClick;
		vm.logoutClick = async () => {
			const answer = await request('LinkedSignOut', {});
			if ('account' === answer.result) {
				rl.route.root();
				setTimeout(() => location.reload(), 1);
			} else {
				logout.call(vm);
			}
		};
		const original = vm.accountClick;
		vm.accountClick = (account, event) => {
			if (!account?.email || 0 !== event.button || !account.isAdditional?.()) {
				return original.call(vm, account, event);
			}
			allow(account.email).then((ok) => ok && original.call(vm, account, event));
			return false; // knockout: prevent the default action
		};
	});

	// "Add account": the code of the account being linked goes along with its password.
	addEventListener('rl-view-model', (e) => {
		const vm = e.detail,
			form = vm?.viewModelDom?.querySelector?.('#accountform');
		if (!form || form.querySelector('[name=totp_code]')) {
			return;
		}
		const box = document.createElement('div');
		box.innerHTML =
			'<div class="control-group"><label class="code-label"></label>' +
			'<input name="totp_code" type="text" class="input-xlarge" inputmode="numeric" maxlength="6" autocomplete="one-time-code"></div>' +
			'<div class="control-group"><label></label>' +
			'<span><input name="totp_remember" type="checkbox" value="1" checked> <span class="remember"></span></span></div>';
		box.querySelector('.code-label').textContent = t('CODE_OF_ACCOUNT');
		box.querySelector('.remember').textContent = t('REMEMBER');
		form.append(box);
		const sync = () => {
			box.hidden = !!vm.isMain?.();
			box.querySelector('[name=totp_code]').value = '';
		};
		vm.isMain?.subscribe(sync);
		vm.email?.subscribe(sync);
		sync();
		// The server answers with a reason code; show it as the translated text. Replaced after
		// the other subscribers ran, so the page never keeps the code.
		vm.submitErrorAdditional?.subscribe((text) => {
			const reason = /linked-2fa:([a-z-]+)/.exec(text || '')?.[1];
			reason && queueMicrotask(() => vm.submitErrorAdditional(reasonText(reason, vm.email?.() || '')));
		});
	});
})(window.rl);
