
import { addObservablesTo, koComputable } from 'External/ko';

import { getNotification } from 'Common/Translator';

import Remote from 'Remote/User/Fetch';

import { AbstractViewPopup } from 'Knoin/AbstractViews';

import { IdentityModel } from 'Model/Identity';

import { AccountUserStore } from 'Stores/User/Account';

import { folderListOptionsBuilder } from 'Common/Folders';
import { i18n } from 'Common/Translator';
import { defaultOptionsAfterRender } from 'Common/Utils';

import { showScreenPopup } from 'Knoin/Knoin';
import { AskPopupView } from 'View/Popup/Ask';

export class IdentityPopupView extends AbstractViewPopup {
	constructor() {
		super('Identity');

		addObservablesTo(this, {
			identity: null,
			edit: false,
			labelFocused: false,
			nameFocused: false,
			submitRequest: false,
			submitError: '',

			smtpMode: '',
			smtpHost: '',
			smtpPort: 465,
			smtpSecure: 'ssl',
			smtpUser: '',
			smtpPass: '',
			smtpAccount: ''
		});

		this.smtpManual = koComputable(() => 'manual' === this.smtpMode());
		this.smtpUseAccount = koComputable(() => 'account' === this.smtpMode());
		this.accountSelectList = koComputable(() =>
			AccountUserStore().filter(item => item && item.isAdditional())
				.map(item => ({ email: item.email, name: item.name || item.email }))
		);
/*
		this.email.valueHasMutated();
		this.replyTo.valueHasMutated();
		this.bcc.valueHasMutated();
*/
		this.folderSelectList = koComputable(() =>
			folderListOptionsBuilder(
				[],
				[['', '('+i18n('GLOBAL/DEFAULT')+')']]
			)
		);
		this.defaultOptionsAfterRender = defaultOptionsAfterRender;

		this.createSelfSigned = this.createSelfSigned.bind(this);
		this.setSMimeKeyPass = this.setSMimeKeyPass.bind(this);
	}

	createSelfSigned() {
		AskPopupView.password('', 'CRYPTO/CREATE_SELF_SIGNED').then(result => {
			if (result) {
				const identity = this.identity();
				Remote.request('SMimeCreateCertificate', (iError, oData) => {
					if (oData.Result.x509) {
						identity.smimeKey(oData.Result.pkey);
						identity.smimeCertificate(oData.Result.x509);
					} else {
						this.submitError(oData.message);
					}
				}, {
					name: identity.name,
					email: identity.email,
					privateKey: identity.smimeKey(),
					passphrase: result.password
				});
			}
		});
	}

	async setSMimeKeyPass() {
		const identity = this.identity();
		let old = null
		if (identity.smimeKeyEncrypted()) {
			old = await AskPopupView.password(i18n('CRYPTO/CURRENT_PASS'), 'CRYPTO/DECRYPT');
			if (!old) {
				return;
			}
		}
		AskPopupView.password(i18n('CRYPTO/NEW_PASS'), 'GLOBAL/SAVE').then(result => {
			if (result) {
				Remote.request('SMimeExportPrivateKey', (iError, oData) => {
					if (oData.Result) {
						identity.smimeKey(oData.Result);
					} else {
						this.submitError(oData.message);
					}
				}, {
					privateKey: identity.smimeKey(),
					oldPassphrase: old?.password,
					newPassphrase: result.password
				});
			}
		});
	}

	submitForm(form) {
		if (!this.submitRequest() && form.reportValidity()) {
			let identity = this.identity();
			identity.signature?.__fetchEditorValue?.();
			this.submitRequest(true);
			const data = new FormData(form),
				params = {};
			data.forEach((value, key) => {
				// smtp fields are sent as one nested object below
				key.startsWith('smtp[') || (params[key] = value);
			});
			params.Id = identity.id();
			params.Signature = identity.signature();
			params.smtp = {
				mode: this.smtpMode(),
				host: this.smtpHost(),
				port: this.smtpPort(),
				secure: this.smtpSecure(),
				user: this.smtpUser(),
				pass: this.smtpPass(),
				account: this.smtpAccount()
			};
			Remote.request('IdentityUpdate', iError => {
					this.submitRequest(false);
					if (iError) {
						this.submitError(getNotification(iError));
					} else {
						rl.app.loadAccountsAndIdentities();
						this.close();
					}
				}, params
			);
		}
	}

	/**
	 * @param {?IdentityModel} oIdentity
	 */
	onShow(identity) {
		this.submitRequest(false);
		this.submitError('');
		if (identity) {
			this.edit(true);
		} else {
			this.edit(false);
			identity = new IdentityModel;
			identity.id(Jua.randomId());
		}
		const smtp = identity.smtp() || {};
		this.smtpMode(smtp.mode || '');
		this.smtpHost(smtp.host || '');
		this.smtpPort(smtp.port || 465);
		this.smtpSecure(smtp.secure || 'ssl');
		this.smtpUser(smtp.user || '');
		this.smtpPass(smtp.pass || '');
		this.smtpAccount(smtp.account || '');

		this.identity(identity);
	}

	afterShow() {
		this.identity().id() ? this.labelFocused(true) : this.nameFocused(true);
	}

	onClose() {
		if (!this.identity().exists()) {
			showScreenPopup(AskPopupView, [
				i18n('POPUPS_ASK/DESC_WANT_CLOSE_THIS_WINDOW'),
				() => this.close()
			]);
			return false;
		}
	}
}
