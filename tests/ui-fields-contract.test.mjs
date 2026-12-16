import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const componentsRoot = path.join(root, 'src/components');

// Files whose native controls belong to other packets: the comboboxes and
// rich-text editor internals still use native elements until B1/B2 land.
const excludedPrefixes = [
    'rich-text/',
    'ui/',
];
const excludedFiles = new Set([
    'src/components/MentionTextarea.jsx',
    'src/components/UserSelect.jsx',
    'src/components/TaskSelect.jsx',
    // The board view switcher select is owned by the segmented-control packet.
    'src/components/Header.jsx',
]);

function jsxFiles(directory) {
    return fs.readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
        const full = path.join(directory, entry.name);
        if (entry.isDirectory()) return jsxFiles(full);
        return entry.name.endsWith('.jsx') ? [full] : [];
    }).sort();
}

function nativeControlTypes(source) {
    const types = [];
    const pattern = /<(input|select|textarea)\b[^>]*?(?:>|$)/gs;
    let match;
    while ((match = pattern.exec(source)) !== null) {
        const segment = match[0].slice(0, 600);
        const typeMatch = segment.match(/\btype="([^"]+)"/);
        types.push({ tag: match[1], type: typeMatch ? typeMatch[1] : undefined });
    }
    return types;
}

test('in-scope components use the field components, not native controls', () => {
    const violations = [];
    for (const file of jsxFiles(componentsRoot)) {
        const relative = path.relative(root, file).split(path.sep).join('/');
        const insideComponents = relative.slice('src/components/'.length);
        if (excludedFiles.has(relative)) continue;
        if (excludedPrefixes.some((prefix) => insideComponents.startsWith(prefix))) continue;
        const source = fs.readFileSync(file, 'utf8');
        for (const control of nativeControlTypes(source)) {
            if (control.type === 'checkbox' || control.type === 'radio') continue;
            violations.push(`${relative}: <${control.tag}${control.type ? ` type="${control.type}"` : ''}>`);
        }
        for (const legacy of ['pandat69-input', 'pandat69-select', 'pandat69-textarea']) {
            if (new RegExp(`\\b${legacy}\\b`).test(source)) {
                violations.push(`${relative}: legacy class ${legacy}`);
            }
        }
    }
    assert.deepEqual(violations, []);
});

test('the consolidated hint and error classes have one definition each', () => {
    const violations = [];
    for (const file of jsxFiles(componentsRoot)) {
        const relative = path.relative(root, file).split(path.sep).join('/');
        if (excludedFiles.has(relative)) continue;
        const source = fs.readFileSync(file, 'utf8');
        for (const legacy of ['pandat69-field-hint', 'pandat69-error-text', 'pandat69-form-label', 'pandat69-inline-error', 'pandat69-checklist-error']) {
            if (source.includes(legacy)) violations.push(`${relative}: ${legacy}`);
        }
    }
    assert.deepEqual(violations, []);

    const styles = fs.readdirSync(path.join(root, 'assets/scss/base')).map((name) => path.join(root, 'assets/scss/base', name))
        .concat(fs.readdirSync(path.join(root, 'assets/scss/components')).map((name) => path.join(root, 'assets/scss/components', name)))
        .filter((file) => file.endsWith('.scss'));
    const definitions = { hint: 0, error: 0 };
    for (const file of styles) {
        const source = fs.readFileSync(file, 'utf8');
        definitions.hint += (source.match(/\.pandat69-ui-field-hint(?![\w-])/g) || []).length;
        definitions.error += (source.match(/\.pandat69-ui-field-error(?![\w-])/g) || []).length;
    }
    assert.equal(definitions.hint, 1);
    assert.equal(definitions.error, 1);
});

test('the NiceSelect !important select block is gone from _forms.scss', () => {
    const forms = fs.readFileSync(path.join(root, 'assets/scss/base/_forms.scss'), 'utf8');
    assert.doesNotMatch(forms, /\.pandat69-select/);
    assert.doesNotMatch(forms, /Fixed Select Styles/);
});
