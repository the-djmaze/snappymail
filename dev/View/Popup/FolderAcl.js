import { AbstractViewPopup } from 'Knoin/AbstractViews';
import { addObservablesTo } from 'External/ko';
import { FolderUserStore } from 'Stores/User/Folder';
import Remote from 'Remote/User/Fetch';

export class FolderACLPopupView extends AbstractViewPopup {
	constructor() {
		super('FolderACL');
		addObservablesTo(this, {
			create: false,
			mine: false,
			folderName: '',
			identifier: ''
		});
		this.rights = ko.observableArray();
	}

	submitForm(/*form*/) {
		if (!this.mine()) {
			let rights = this.rights().join('');
			if (/[TEXK]/.test(FolderUserStore.getCapabilityValue('RIGHTS'))) {
				rights = rights.replace(/[^alrswipkxte]g/, '');
			} else {
				rights = rights.replace(/[kx]/, 'c').replace(/[te]/, 'd').replace(/[^alrswipcd]/g, '');
			}
			Remote.request('FolderSetACL',
				(iError, data) => {
					if (!iError && data.Result) {
						const acl = this.acl;
						if (!acl.identifier) {
							this.folder.ACL.push(acl);
						}
						acl.rights(rights);
					}
				}, {
					folder: this.folderName(),
					identifier: this.identifier(),
					rights: rights
				}
			);
		}
		this.close();
	}

	beforeShow(folder, acl) {
		this.folder = folder;
		this.create(!acl.identifier());
		this.mine(acl.mine());
		this.acl = acl;
		this.folderName(folder.fullName);
		this.identifier(acl.identifier());
/*
		this.ACLAllowed && Remote.request('FolderIdentifierRights', (iError, data) => {
			if (!iError && data.Result) {
				this.rights(data.Result.rights.split(''));
			}
		}, {
			folder: folder.fullName,
			identifier: acl.identifier
		});
*/
		// The "RIGHTS=" capability MUST NOT include any of the rights defined in RFC 2086.
		// So is like "RIGHTS=TEXK"
		// old = new: c = k + x, d = t + e
		// That way we know it supports RFC 4314
		let rights = acl.rights();
		if (/[TEXK]/.test(FolderUserStore.getCapabilityValue('RIGHTS'))) {
			rights = rights.replace(/[^alrswipkxte]/g, '');
		} else {
			rights = rights.replace(/[^alrswipcd]/g, '').replace('c', 'kx').replace('d', 'te');
		}
		this.rights(rights.split(''));
	}
}
