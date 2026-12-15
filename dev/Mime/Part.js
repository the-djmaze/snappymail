import { BDecode, BEncode, QPDecode, decodeText } from 'Mime/Encoding';

export class MimePart
{
	// When set, this part came from an existing message
	#raw;

	constructor(raw)
	{
		this.#raw = raw;

		this.headers = {};
		this.bodyData = '';
		this.boundary = '';
		this.children = [];
/*
		this.id = 0;
		// https://datatracker.ietf.org/doc/html/rfc5322#section-3.6
		// https://datatracker.ietf.org/doc/html/rfc4021
		this.headers = {
			// Required
			date = null,
			from = [], // mailbox-list
			// Optional
			sender          = [], // mailbox MUST occur with multi-address
			'reply-to'      = [], // address-list
			to              = [], // address-list
			cc              = [], // address-list
			bcc             = [], // address-list
			'message-id'    = '', // msg-id SHOULD be present
			'in-reply-to'   = '', // 1*msg-id SHOULD occur in some replies
			references      = '', // 1*msg-id SHOULD occur in some replies
			subject         = '', // unstructured
			// Optional unlimited
			comments        = [], // unstructured
			keywords        = [], // phrase *("," phrase)
			// https://datatracker.ietf.org/doc/html/rfc5322#section-3.6.6
			'resent-date'   = [],
			'resent-from'   = [],
			'resent-sender' = [],
			'resent-to'     = [],
			'resent-cc'     = [],
			'resent-bcc'    = [],
			'resent-msg-id' = [],
			// https://datatracker.ietf.org/doc/html/rfc5322#section-3.6.7
			trace           = [],
			'return-path'   = '', // angle-addr
			received        = [],
			// optional others outside RFC5322
			'mime-version'              = '', // RFC2045
			'content-transfer-encoding' = '',
			'content-type'              = '',
			'delivered-to'              = [], // RFC9228 addr-spec
			'authentication-results'    = '', // dkim, spf, dmarc
			'dkim-signature'            = '',
			'x-rspamd-queue-id'         = '',
			'x-rspamd-action'           = '',
			'x-spamd-bar'               = '',
			'x-rspamd-server'           = '',
			'x-spamd-result'            = '',
			'x-remote-address'          = '',
			// etc.
		};
	}

	'application/pgp-encrypted'
	'application/octet-stream'
	'text/plain; charset=utf-8'
	'text/html; charset=utf-8'
	'multipart/related'
	'multipart/mixed'
	'multipart/alternative'
	'multipart/signed; micalg="pgp-sha256"; protocol="application/pgp-signature";
	'multipart/signed; micalg="sha-256"; protocol="application/pkcs7-signature";
	'multipart/encrypted; protocol="application/pgp-encrypted"'
*/
	}

	// Used by ComposePopupView
	toString() {
		if (this.#raw) {
			return this.#raw;
		}

		const hasSub = this.children.length,
			boundary = this.boundary || (this.boundary = 'part' + Jua.randomId()),
			headers = this.headers;
		if (hasSub && !headers['Content-Type'].includes(boundary)) {
			headers['Content-Type'] += `; boundary="${boundary}"`;
		}
		let result = Object.entries(headers)
			.map(([key, value]) => `${key}: ${value}`)
			.join('\r\n')
			+ '\r\n';
		if (this.bodyData) {
			result += '\r\n' + this.bodyData.replace(/\r?\n/g, '\r\n');
		}
		if (hasSub) {
			this.children.forEach(part => result += '\r\n--' + boundary + '\r\n' + part);
			result += '\r\n--' + boundary + '--\r\n';
		}
		return result;
	}

	setBody(data) {
		if (/^[\x20-\x7E]*$/.test(data)) {
			this.headers['Content-Transfer-Encoding'] = '7Bit';
			this.bodyData = data;
		} else {
			this.headers['Content-Transfer-Encoding'] = 'base64';
			this.bodyData = BEncode(data).match(/.{1,76}/g).join('\r\n');
		}
	}

	header(name) {
		return this.headers?.[name];
	}

	headerValue(name) {
		return this.header(name)?.value;
	}

	get raw() {
		return this.#raw;
	}
/*
	get rawHead() {
		const p = this.#raw.search(/\r?\n\r?\n/);
		return p > 0 ? this.#raw.substr(0, p) : '';
	}
*/
	get rawBody() {
		return this.#raw.substr(
			Math.max(0, this.#raw.search(/\r?\n\r?\n/))
		).trimStart();
	}

	get hasHeader() {
		for (const prop in this.headers) {
			if (Object.hasOwn(this.headers, prop)) {
				return true;
			}
		}
		return false;
	}

	get body() {
		let body = this.rawBody,
			charset = this.header('content-type')?.params.charset,
			encoding = this.headerValue('content-transfer-encoding')?.toLowerCase();
		if ('quoted-printable' == encoding) {
			body = QPDecode(body);
		} else if ('base64' == encoding) {
			body = BDecode(body.replace(/\r?\n/g, ''));
		}
		return decodeText(charset, body);
	}

	get dataUrl() {
		let body = this.rawBody,
			encoding = this.headerValue('content-transfer-encoding')?.toLowerCase();
		if ('base64' == encoding) {
			body = body.replace(/\r?\n/g, '');
		} else {
			if ('quoted-printable' == encoding) {
				body = QPDecode(body);
			}
			body = BEncode(body);
		}
		return 'data:' + this.headerValue('content-type') + ';base64,' + body;
	}

	forEach(fn) {
		fn(this);
		this.children.forEach(part => part.forEach(fn));
	}

	getByContentType(type) {
		if (type == this.headerValue('content-type')?.toLowerCase()) {
			return this;
		}
		let i = 0, p = this.children, part;
		for (i; i < p.length; ++i) {
			if ((part = p[i].getByContentType(type))) {
				return part;
			}
		}
	}
}
