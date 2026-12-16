import fs from 'node:fs';
import { spawnSync } from 'node:child_process';
import { checkBaseline, digest, inventory } from './static-baseline.mjs';

const result = spawnSync('php', ['vendor/bin/phpcs', '--standard=phpcs.xml.dist', '--report=json', '--no-colors', '-q'], {
    encoding: 'utf8', maxBuffer: 32 * 1024 * 1024,
});
if (result.error || ![0, 1, 2].includes(result.status)) {
    throw new Error(result.stderr || result.stdout || String(result.error || `PHPCS exited ${result.status}`));
}
const report = JSON.parse(result.stdout);
if (!report.totals || !report.files) throw new Error('Incomplete PHPCS report.');
const diagnostics = Object.entries(report.files).flatMap(([file, data]) => data.messages.map((message) => ({
    file, rule: message.source, message: message.message, severity: message.type, line: message.line,
})));
const count = report.totals.errors + report.totals.warnings;
if (diagnostics.length !== count) throw new Error('PHPCS totals do not match the diagnostics.');
const current = inventory(diagnostics, digest(Buffer.concat([fs.readFileSync('phpcs.xml.dist'), fs.readFileSync('composer.lock')])), 'WordPress PHPCS');
checkBaseline(current, 'quality-baselines/wpcs.json', process.argv.includes('--write-baseline'), process.argv.includes('--accept-debt'));
