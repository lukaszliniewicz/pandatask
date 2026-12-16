// Internal-code leak scan for rendered pages (packet L-04).
//
// collectLeaks(page) gathers what a member can read or hear: the visible
// text, the title / aria-label / aria-description / placeholder / alt
// attribute values, the text of every live region, and the hidden
// screen-reader instruction text that draggable elements point to with
// aria-describedby. findLeaks then reports any internal code in that
// material, with the pattern that matched and where it was found.

const LEAK_PATTERNS = [
	{ id: 'board slug', pattern: /\b(group|user|board|project)_\d+\b/ },
	{ id: 'board number', pattern: /\b(Group|User) \d+\b/ },
	{ id: 'draggable generic', pattern: /\bDraggable item\b/i },
	{
		id: 'api code',
		pattern: /\b(has_descendants|not_on_destination|pandatask_\w+|rest_\w+)\b/,
	},
	{ id: 'snake_case word', pattern: /\b[a-z]+(_[a-z0-9]+)+\b/ },
	// Hyphenated words are only leaks for the known status keys.
	{ id: 'status key', pattern: /\b(in-progress|awaiting-review)\b/i },
	{ id: 'undefined', pattern: /\bundefined\b/ },
	{ id: 'NaN', pattern: /\bNaN\b/ },
	{ id: 'object string', pattern: /\[object Object\]/ },
	{ id: 'internal system name', pattern: /\bmcp\b/i },
	{ id: 'untriaged', pattern: /\bUntriaged\b/i },
];

const snippetAround = (text, index, length) => {
	const start = Math.max(0, index - 40);
	const end = Math.min(text.length, index + length + 40);
	return `${start > 0 ? '…' : ''}${text.slice(start, end)}${end < text.length ? '…' : ''}`;
};

const findLeaks = (collected) => {
	const leaks = [];
	for (const entry of collected) {
		for (const { id, pattern } of LEAK_PATTERNS) {
			const match = pattern.exec(entry.text);
			if (match) {
				leaks.push({
					pattern: id,
					source: entry.source,
					match: match[0],
					text: snippetAround(entry.text, match.index, match[0].length),
				});
				pattern.lastIndex = 0;
			}
		}
	}
	return leaks;
};

export const collectPageText = async (page) =>
	page.evaluate(() => {
		const describe = (element) => {
			const tag = element.tagName.toLowerCase();
			const label =
				element.getAttribute('aria-label') ||
				element.getAttribute('title') ||
				'';
			return label ? `${tag} "${label}"` : tag;
		};
		const collected = [
			{ source: 'visible text', text: document.body.innerText || '' },
		];
		const attributeNames = [
			'title',
			'aria-label',
			'aria-description',
			'placeholder',
			'alt',
		];
		for (const element of document.querySelectorAll('*')) {
			for (const name of attributeNames) {
				const value = element.getAttribute(name);
				if (value) {
					collected.push({
						source: `${name} on ${describe(element)}`,
						text: value,
					});
				}
			}
		}
		for (const region of document.querySelectorAll('[aria-live]')) {
			const text = region.textContent || '';
			if (text.trim()) {
				collected.push({ source: 'live region', text });
			}
		}
		// The screen-reader instructions a draggable element describes
		// itself with are visually hidden, so innerText can miss them.
		for (const describedBy of document.querySelectorAll(
			'[aria-describedby]',
		)) {
			for (const id of (describedBy.getAttribute('aria-describedby') ||
				'').split(/\s+/)) {
				const target = id && document.getElementById(id);
				const text = target?.textContent || '';
				if (text.trim()) {
					collected.push({
						source: `described-by text for ${describe(describedBy)}`,
						text,
					});
				}
			}
		}
		return collected;
	});

export const collectLeaks = async (page) =>
	findLeaks(await collectPageText(page));

export const formatLeaks = (leaks) =>
	leaks
		.map(
			(leak) =>
				`${leak.pattern} "${leak.match}" in ${leak.source}: ${leak.text}`,
		)
		.join('\n');
