import { encodeHtml } from 'Common/Html';

import { AbstractModel } from 'Knoin/AbstractModel';

'use strict';

export class EmailModel extends AbstractModel {
	/**
	 * @param {string=} email = ''
	 * @param {string=} name = ''
	 * @param {string=} dkimStatus = 'none'
	 */
	constructor(email, name, dkimStatus = 'none') {
		super();
		this.email = (email || '').trim();
		this.name = (name || '').trim();
		this.dkimStatus = dkimStatus;
		this.cleanup();
	}

	/**
	 * @static
	 * @param {FetchJsonEmail} json
	 * @returns {?EmailModel}
	 */
	static reviveFromJson(json) {
		const email = super.reviveFromJson(json);
		email?.cleanup();
		return email?.valid() ? email : null;
	}

	/**
	 * @returns {boolean}
	 */
	valid() {
		return this.name || this.email;
	}

	/**
	 * @returns {void}
	 */
	cleanup() {
		if (this.name === this.email) {
			this.name = '';
		}
	}

	/**
	 * @param {boolean} asLink = false
	 * @param {boolean} friendly = false
	 * @returns {string}
	 */
	toHTML(asLink, friendly) {
		let name = this.name,
			html = encodeHtml(name),
			email = this.email,
			result = encodeHtml(email),
			toLink = html =>
				'<a href="mailto:' + result
				+ (name ? '?to=' + encodeURIComponent('"' + name + '" <' + email + '>') : '')
				+ '" target="_blank" tabindex="-1">'
				+ (html || result)
				+ '</a>';
		if (result) {
			if (asLink) {
				result = (friendly || !name)
					? toLink(html)
					: encodeHtml('"' + name + '" <') + toLink() + encodeHtml('>');
			} else if (html) {
				result = friendly
					? html
					: '"' + html + '" <' + result + '>';
			}
		}
		return result || html;
	}

	toString(friendlyView) {
		let name = this.name,
		   email = this.email;
		return friendlyView
			? (name || email)
			: (email ? (name ? '"' + name + '" <' + email + '>' : email) : name);
	}

	get domain() {
		return this.email.replace(/^.+@([^@]+)$/, '$1');
//		return this.email.slice(this.email.lastIndexOf('@'))
	}
}
