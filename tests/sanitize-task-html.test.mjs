import assert from 'node:assert/strict';
import test from 'node:test';
import { JSDOM } from 'jsdom';

globalThis.window = new JSDOM('<!doctype html><body></body>').window;
const { sanitizeTaskHtml } = await import(
	'../src/rich-content/sanitizeTaskHtml.mjs'
);

test('rich description HTML is sanitised before it reaches the DOM', () => {
	const html = sanitizeTaskHtml(
		'<p>Safe <strong>text</strong></p>' +
			'<script>window.example = 1;</script>' +
			'<img src="x" onerror="window.example = 2">' +
			'<a href="javascript:alert(1)">bad link</a>'
	);

	assert.match(html, /<p>Safe <strong>text<\/strong><\/p>/);
	assert.doesNotMatch(html, /<script/);
	assert.doesNotMatch(html, /onerror/);
	assert.doesNotMatch(html, /javascript:/);
});

test('sanitising keeps classes and Mermaid figure markup intact', () => {
	const html = sanitizeTaskHtml(
		'<figure class="iarf-mermaid"><div class="iarf-mermaid-stage">' +
			'<pre class="iarf-mermaid-source"><code class="language-mermaid">' +
			'flowchart LR A --&gt; B</code></pre></div></figure>'
	);

	assert.match(html, /<figure class="iarf-mermaid">/);
	assert.match(html, /class="iarf-mermaid-stage"/);
	assert.match(html, /class="language-mermaid"/);
});

test('sanitising keeps both Mermaid figure classes written from now on', () => {
	const html = sanitizeTaskHtml(
		'<figure class="pandat69-mermaid iarf-mermaid"><div class="pandat69-mermaid-stage">' +
			'<pre class="pandat69-mermaid-source"><code class="language-mermaid">' +
			'flowchart LR A --&gt; B</code></pre></div></figure>'
	);

	assert.match(html, /<figure class="pandat69-mermaid iarf-mermaid">/);
	assert.match(html, /class="pandat69-mermaid-stage"/);
	assert.match(html, /class="language-mermaid"/);
});

test('links keep an explicit _blank target with a forced safe rel', () => {
	const html = sanitizeTaskHtml(
		'<a href="https://example.org" target="_blank">blank</a>' +
			'<a href="https://example.org" target="_self" rel="opener">self</a>' +
			'<a href="https://example.org" target="_blank" rel="nofollow">marked</a>'
	);

	assert.match(html, /<a href="https:\/\/example\.org" target="_blank" rel="noopener noreferrer">blank<\/a>/);
	assert.doesNotMatch(html, /target="_self"/);
	assert.doesNotMatch(html, /target="_blank" rel="opener"/);
	assert.match(html, /target="_blank" rel="noopener noreferrer">marked<\/a>/);
});

test('empty and missing HTML sanitise to an empty string', () => {
	assert.equal(sanitizeTaskHtml(''), '');
	assert.equal(sanitizeTaskHtml(null), '');
	assert.equal(sanitizeTaskHtml(undefined), '');
});
