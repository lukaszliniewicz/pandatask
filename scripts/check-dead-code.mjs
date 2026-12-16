import fs from 'node:fs';
import { spawnSync } from 'node:child_process';
import { checkBaseline, digest, inventory } from './static-baseline.mjs';

const types = ['files', 'exports', 'types', 'nsExports', 'nsTypes', 'enumMembers', 'namespaceMembers', 'duplicates'];
const result = spawnSync(process.execPath, ['node_modules/knip/bin/knip.js', '--include', types.join(','), '--reporter', 'json', '--no-config-hints'], {
    encoding: 'utf8', maxBuffer: 16 * 1024 * 1024,
});
if (result.error || ![0, 1].includes(result.status)) throw new Error(result.stderr || result.stdout || String(result.error));
const report = JSON.parse(result.stdout);
if (!Array.isArray(report.issues)) throw new Error('Incomplete Knip report.');
const diagnostics = report.issues.flatMap((issue) => types.flatMap((type) => (issue[type] ?? []).map((item) => ({
    file: issue.file, rule: type, message: `${type}: ${item.name}`, severity: 'review', line: item.line,
}))));
checkBaseline(inventory(diagnostics, digest(fs.readFileSync('knip.json')), 'Knip unused code'),
    'quality-baselines/dead-code.json', process.argv.includes('--write-baseline'), process.argv.includes('--accept-debt'));
