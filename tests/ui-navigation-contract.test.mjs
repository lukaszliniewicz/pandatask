import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const readTree = (directory) => fs.readdirSync(path.join(root, directory), { withFileTypes: true })
    .flatMap((entry) => {
        const relative = `${directory}/${entry.name}`;
        if (entry.isDirectory()) return readTree(relative);
        return /\.(jsx?|mjs|scss)$/.test(entry.name) ? [relative] : [];
    });

const sources = [...readTree('src'), ...readTree('assets/scss')]
    .map((relative) => ({ relative, text: fs.readFileSync(path.join(root, relative), 'utf8') }));

const removedClasses = [
    'pandat69-settings-tabs',
    'pandat69-form-tabs',
    'pandat69-form-tab',
    'pandat69-tab-error-dot',
    'pandat69-detail-disclosure',
    'pandat69-disclosure-hint',
    'pandat69-history-toggle',
    'pandat69-date-selector',
    'pandat69-current-month-display-tasks',
    'pandat69-current-week-display',
    'pandat69-date-range-full',
    'pandat69-date-range-compact',
    'pandat69-user-suggestions',
    'pandat69-user-suggestion-item',
    'pandat69-selected-users-container',
    'pandat69-selected-user',
    'pandat69-mention-dropdown',
    'pandat69-mention-item',
];

test('removed navigation classes do not come back in src or styles', () => {
    for (const className of removedClasses) {
        const pattern = new RegExp(`\\b${className}\\b(?!-)`);
        for (const { relative, text } of sources) {
            assert.doesNotMatch(text, pattern, `${className} is back in ${relative}`);
        }
    }
});

test('user and task pickers carry no inline styles', () => {
    for (const relative of ['src/components/UserSelect.jsx', 'src/components/TaskSelect.jsx']) {
        const text = fs.readFileSync(path.join(root, relative), 'utf8');
        assert.doesNotMatch(text, /\bstyle=\{/i, `${relative} has an inline style`);
    }
});

test('the four shared navigation components exist and are exported', () => {
    const index = fs.readFileSync(path.join(root, 'src/components/ui/index.js'), 'utf8');
    for (const [file, name] of [
        ['Tabs.jsx', 'Tabs'],
        ['Disclosure.jsx', 'Disclosure'],
        ['DateNavigator.jsx', 'DateNavigator'],
        ['Combobox.jsx', 'Combobox'],
    ]) {
        assert.equal(fs.existsSync(path.join(root, 'src/components/ui', file)), true, `${file} exists`);
        assert.match(index, new RegExp(name), `index.js exports ${name}`);
    }
    const combobox = fs.readFileSync(path.join(root, 'src/components/ui/Combobox.jsx'), 'utf8');
    assert.match(combobox, /aria-activedescendant/);
    assert.match(combobox, /200/);
    const mainScss = fs.readFileSync(path.join(root, 'assets/scss/main.scss'), 'utf8');
    assert.match(mainScss, /@use "components\/ui-navigation";/);
});
