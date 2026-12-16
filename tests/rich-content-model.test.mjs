import test from 'node:test';
import assert from 'node:assert/strict';
import { JSDOM } from 'jsdom';
import {
    convertMermaidMarkdownFences,
    normalizeMermaidContent,
    plainTextToHtml,
    readMermaidFigure,
    serializeMermaidFigure,
    validateMermaidSource,
} from '../src/rich-content/mermaidContent.mjs';
import {
    looksLikeTaskMarkdown,
    markdownToTaskHtml,
    MARKDOWN_FILE_ERROR,
    TASK_DESCRIPTION_MAX_LENGTH,
    validateMarkdownFile,
    validateTaskDescriptionLength,
    validateTaskMarkdown,
} from '../src/rich-content/markdownContent.mjs';

test('plain task text becomes escaped canonical paragraph HTML', () => {
    assert.equal(
        plainTextToHtml('First <line>\nsecond & line\n\nNext'),
        '<p>First &lt;line&gt;<br>second &amp; line</p><p>Next</p>'
    );
});

test('Mermaid figures use the shared canonical markup and escape source metadata', () => {
    const html = serializeMermaidFigure({
        source: 'flowchart LR\nA[<unsafe>] --> B',
        title: 'A & B',
        caption: '<caption>',
        description: 'Accessible <text>',
    });

    assert.match(html, /<figure class="pandat69-mermaid iarf-mermaid">/);
    assert.match(html, /class="pandat69-mermaid-title iarf-mermaid-title"/);
    assert.match(html, /class="pandat69-mermaid-stage iarf-mermaid-stage"/);
    assert.match(html, /class="language-mermaid"/);
    assert.match(html, /A &amp; B/);
    assert.match(html, /A\[&lt;unsafe&gt;\] --&gt; B/);
    assert.doesNotMatch(html, /<unsafe>/);
});

test('stored Mermaid figures with the old classes still read their source and metadata', () => {
    const { document } = new JSDOM(
        '<figure class="iarf-mermaid"><div class="iarf-mermaid-header"><strong class="iarf-mermaid-title">Review flow</strong></div><div class="iarf-mermaid-stage"><pre class="iarf-mermaid-source"><code class="language-mermaid">flowchart LR\nA --&gt; B</code></pre></div><figcaption class="iarf-mermaid-caption">Caption</figcaption><span class="iarf-mermaid-description">Description</span></figure>'
    ).window;
    const content = readMermaidFigure(document.querySelector('figure'));
    assert.equal(content.source, 'flowchart LR\nA --> B');
    assert.equal(content.title, 'Review flow');
    assert.equal(content.caption, 'Caption');
    assert.equal(content.description, 'Description');
    const modern = new JSDOM(
        serializeMermaidFigure({ source: content.source, title: content.title })
    ).window.document.querySelector('figure');
    assert.equal(readMermaidFigure(modern).source, content.source);
    assert.equal(readMermaidFigure(modern).title, 'Review flow');
});

test('Markdown Mermaid fences convert to editable canonical figures', () => {
    const converted = convertMermaidMarkdownFences('Before\n\n```mermaid\nflowchart LR\nA --> B\n```\n\nAfter');
    assert.match(converted, /Before/);
    assert.match(converted, /<figure class="pandat69-mermaid iarf-mermaid">/);
    assert.match(converted, /flowchart LR\nA --&gt; B/);
    assert.match(converted, /After/);
});

test('Mermaid source validation blocks configuration and click actions', () => {
    assert.equal(validateMermaidSource('flowchart LR\nA --> B'), null);
    assert.match(validateMermaidSource('%%{init: {"theme":"dark"}}%%\nflowchart LR\nA --> B'), /init directives/);
    assert.match(validateMermaidSource('---\nconfig:\n  theme: dark\n---\nflowchart LR\nA --> B'), /frontmatter configuration/);
    assert.match(validateMermaidSource('flowchart LR\nA --> B\nclick A "https://example.com"'), /click actions/);
});

test('oversized Mermaid source is preserved for visible validation', () => {
    const source = `flowchart LR\n${'A --> B\n'.repeat(10_001)}`;
    const normalized = normalizeMermaidContent({ source });

    assert.equal(normalized.source, source.trim());
    assert.match(validateMermaidSource(normalized.source), /50,000 characters or fewer/);
    assert.throws(
        () => serializeMermaidFigure(normalized),
        /50,000 characters or fewer/
    );
});

test('Markdown detection distinguishes document syntax from ordinary hash text', () => {
    assert.equal(looksLikeTaskMarkdown('# Heading\n\nA **bold** paragraph.'), true);
    assert.equal(looksLikeTaskMarkdown('See issue #123 for the ordinary prose.'), false);
    assert.equal(looksLikeTaskMarkdown('| Name | State |\n| --- | --- |\n| Paste | Fixed |'), true);
    assert.equal(looksLikeTaskMarkdown('[Pandatask](https://example.test)'), true);
    assert.equal(looksLikeTaskMarkdown('![Diagram][architecture]'), true);
});

test('Markdown conversion handles mixed block and inline syntax without raw markers', () => {
    const html = markdownToTaskHtml('# Heading\n\nA **bold** paragraph.\n\n- One\n- Two');

    assert.match(html, /<h1>Heading<\/h1>/);
    assert.match(html, /A <strong>bold<\/strong> paragraph/);
    assert.match(html, /<ul>/);
    assert.doesNotMatch(html, /# Heading|\*\*bold\*\*/);
});

test('unsupported Markdown structures produce actionable validation errors', () => {
    assert.match(validateTaskMarkdown('- [ ] Not silently downgraded'), /Task-list checkboxes/);
    assert.match(validateTaskMarkdown('![Diagram](https://example.test/image.png)'), /Markdown images/);
    assert.throws(
        () => markdownToTaskHtml('![Diagram](https://example.test/image.png)'),
        /attachment or paste a link/
    );
});

test('Markdown file validation rejects non-text by type and by first bytes', async () => {
    const pngBytes = new Uint8Array([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a, 0x00, 0x00, 0x00, 0x0d]);
    // A PNG by type is rejected before its bytes are read as text (SA-09).
    assert.equal(
        await validateMarkdownFile(new File([pngBytes], 'diagram.png', { type: 'image/png' })),
        MARKDOWN_FILE_ERROR
    );
    // A PNG renamed to .md is caught by the NUL in its first bytes.
    assert.equal(
        await validateMarkdownFile(new File([pngBytes], 'diagram.md', { type: 'text/markdown' })),
        MARKDOWN_FILE_ERROR
    );
    assert.equal(
        await validateMarkdownFile(new File(['%PDF-1.7\n'], 'brief.pdf', { type: 'application/pdf' })),
        MARKDOWN_FILE_ERROR
    );
    // Real text and Markdown files pass, whatever the browser calls them.
    assert.equal(await validateMarkdownFile(new File(['# Heading\n\nSome text.'], 'notes.md', { type: 'text/markdown' })), null);
    assert.equal(await validateMarkdownFile(new File(['Plain words.'], 'notes.markdown', { type: 'text/plain' })), null);
    assert.equal(await validateMarkdownFile(new File(['No type.'], 'notes.md')), null);
    assert.equal(await validateMarkdownFile(new File(['Octet stream.'], 'notes.md', { type: 'application/octet-stream' })), null);
    assert.equal(await validateMarkdownFile(null), null);
});

test('task-description length validation matches the REST contract', () => {
    assert.equal(validateTaskDescriptionLength('x'.repeat(TASK_DESCRIPTION_MAX_LENGTH)), null);
    assert.match(validateTaskDescriptionLength('x'.repeat(TASK_DESCRIPTION_MAX_LENGTH + 1)), /10,000/);
});
