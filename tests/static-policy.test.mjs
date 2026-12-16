import assert from 'node:assert/strict';
import { test } from 'node:test';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { additions, checkBaseline, digest, inventory } from '../scripts/static-baseline.mjs';

test('configuration hashes survive LF/CRLF checkout conversion', () => {
    assert.equal(digest(Buffer.from('rules\r\n')), digest('rules\n'));
});

test('baseline rejects new, substituted and duplicated findings, but allows moving or fixing debt', () => {
    const originalCwd = process.cwd();
    const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'pandatask-static-'));
    try {
        process.chdir(directory);
        fs.writeFileSync('example.js', 'const unused = 1;\n');
        const finding = { file: 'example.js', line: 1, rule: 'no-unused-vars', message: 'Unused variable', severity: 2 };
        const baseline = inventory([finding], 'config', 'test');
        fs.writeFileSync('baseline.json', JSON.stringify(baseline));
        fs.writeFileSync('example.js', '\nconst unused = 1;\n');
        assert.deepEqual(additions(inventory([{ ...finding, line: 2 }], 'config', 'test'), baseline), []);
        assert.deepEqual(additions(inventory([], 'config', 'test'), baseline), []);
        assert.equal(additions(inventory([{ ...finding, line: 2 }, { ...finding, line: 2 }], 'config', 'test'), baseline)[0].count, 1);
        assert.throws(() => checkBaseline(inventory([{ ...finding, line: 2 }, { ...finding, line: 2 }], 'config', 'test'), 'baseline.json', true), /growth refused/);
        assert.equal(additions(inventory([{ ...finding, line: 2, message: 'Different defect' }], 'config', 'test'), baseline).length, 1);
        fs.writeFileSync('example.js', 'const other = 2;\n');
        assert.equal(additions(inventory([finding], 'config', 'test'), baseline).length, 1);
        assert.throws(() => additions(inventory([], 'changed config', 'test'), baseline), /configuration changed/);
        assert.throws(() => inventory([{ ...finding, file: path.join(directory, '..', 'outside.js') }], 'config', 'test'), /Outside analysis root/);
    } finally {
        process.chdir(originalCwd);
        fs.rmSync(directory, { recursive: true, force: true });
    }
});
