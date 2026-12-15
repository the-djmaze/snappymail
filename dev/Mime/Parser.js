import { decodeEncodedWords } from 'Mime/Encoding';
import { addressparser } from 'Mime/Address';
import { MimePart } from 'Mime/Part';

export function ParseMime(text)
{
	// mailbox-list or address-list
	const lists = ['from','reply-to','to','cc','bcc'];

	const isHead = (candidate) =>
	{
		// Unfold potential header lines: join lines that start with whitespace with previous line
		let lines = candidate.replace(/\r?\n([ \t])/g, '$1');
		lines = lines.split(/\r?\n/).filter(line => line.trim() !== '');
		const headerLines = lines.filter(line => /^[\w-]+:\s*.+/.test(line));
		// Heuristic: if more than 50% of lines look like headers, we consider it a header section
		return (headerLines.length > 0 && headerLines.length / lines.length > 0.5);
	}

	const ParsePart = (mimePart, start_pos = 0, id = '') =>
	{
		let part = new MimePart,
			head = mimePart.match(/^[\s\S]+?\r?\n\r?\n/)?.[0],
			headers = {};
		if (id) {
			part = new MimePart(text.slice(start_pos, start_pos + mimePart.length)),
			part.id = id;
		}

		// get headers
		if (head && isHead(head)) {
			head.replace(/\r?\n\s+/g, ' ').split(/\r?\n/).forEach(header => {
				let match = header.match(/^([^:]+):\s*([^;]+)/),
					params = {};
				if (match) {
					[...header.matchAll(/;\s*([^;=]+)=\s*"?([^;"]+)"?/g)].forEach(param =>
						params[param[1].trim().toLowerCase()] = param[2].trim()
					);
					let field = match[1].trim().toLowerCase();
					if (lists.includes(field)) {
						match[2] = addressparser(match[2]);
					} else if ('keywords' === field) {
						match[2] = match[2].split(',').forEach(entry => decodeEncodedWords(entry.trim()));
						match[2] = (headers[field]?.value || []).concat(match[2]);
					} else {
						match[2] = decodeEncodedWords(match[2].trim());
						if ('comments' === field) {
							match[2] = (headers[field]?.value || []).push(match[2]);
						}
					}
					headers[field] = {
						value: match[2],
						params: params
					};
				}
			});

			// get body
			part.bodyStart = start_pos + head.length;

			// get child parts
			let boundary = headers['content-type']?.params.boundary;
			if (boundary) {
				part.boundary = boundary;
				let regex = new RegExp('(?:^|\r?\n)--' + RegExp.escape(boundary) + '(?:--)?(?:\r?\n|$)', 'g'),
					body = mimePart.slice(head.length),
					bodies = body.split(regex),
					pos = part.bodyStart;
				[...body.matchAll(regex)].forEach(([boundary], index) => {
					if (!index) {
						// Mostly something like: "This is a multi-part message in MIME format."
						part.setBody(bodies[0]);
					}
					// Not the end?
					if ('--' != boundary.trim().slice(-2)) {
						pos += bodies[index].length + boundary.length;
						part.children.push(ParsePart(bodies[1+index], pos, ((id ? id + '.' : '') + (1+index))));
					}
				});
			}
		}
		part.headers = headers;

		return part;
	};

	return ParsePart(text);
}
