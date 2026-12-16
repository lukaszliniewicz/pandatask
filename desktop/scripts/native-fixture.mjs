import { chmod, mkdir, mkdtemp } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { spawn } from 'node:child_process';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
if (process.argv.slice(2).some((arg) => arg !== '--xwayland')) throw new Error('Only --xwayland is supported.');
const profile = await mkdtemp(path.join(tmpdir(), 'pandatask-capture-fixture-'));
await chmod(profile, 0o700);
for (const name of ['data', 'config', 'cache']) await mkdir(path.join(profile, name), { mode: 0o700 });
console.log(`Disposable local-only capture profile: ${profile}`);
console.log('Debug fixture key; use disposable documents and recordings only. No delivery or updates.');
const child = spawn(path.join(root, 'src-tauri/target/debug/pandatask-capture'), [], {
  stdio: 'inherit',
  env: {
    ...process.env,
    PANDATASK_CAPTURE_FIXTURE_ROOT: profile,
    XDG_DATA_HOME: path.join(profile, 'data'),
    XDG_CONFIG_HOME: path.join(profile, 'config'),
    XDG_CACHE_HOME: path.join(profile, 'cache'),
    GDK_BACKEND: process.argv.includes('--xwayland') ? 'x11' : 'wayland',
    PANDATASK_CAPTURE_GDK_BACKEND: process.argv.includes('--xwayland') ? 'x11' : 'wayland',
  },
});
child.on('error', (error) => { console.error(error.message); process.exitCode = 1; });
child.on('exit', (code) => { console.log(`Fixture retained for recovery checks: ${profile}`); process.exitCode = code ?? 1; });
