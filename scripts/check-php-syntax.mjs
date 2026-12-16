import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';

function phpFiles(directory) {
    return fs.readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
        const file = path.join(directory, entry.name);
        return entry.isDirectory() ? phpFiles(file) : entry.isFile() && (file.endsWith('.php') || file.endsWith('.stub')) ? [file] : [];
    });
}
const roots = ['src', 'templates', 'tests', 'stubs', 'includes'].filter((directory) => fs.existsSync(directory) && fs.statSync(directory).isDirectory());
const files = ['pandatask.php', 'uninstall.php', ...roots.flatMap(phpFiles)];
let failed = false;
for (const file of files) {
    const result = spawnSync('php', ['-l', file], { encoding: 'utf8' });
    if (result.error || result.status !== 0) {
        failed = true;
        console.error(file, result.stderr || result.stdout || result.error);
    }
}
console.log(`PHP syntax: ${files.length} files checked; ${failed ? 'FAILED' : 'passed'}.`);
process.exitCode = failed ? 1 : 0;
