import { createHash } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';

// Line numbers are deliberately absent: moving unchanged debt is not new debt.
// The source line, rule, message, severity and multiplicity remain significant.
export const digest = (value) => createHash('sha256').update(value.toString().replace(/\r\n/g, '\n')).digest('hex');

export function inventory(diagnostics, configurationHash, tool) {
    const files = {};
    for (const diagnostic of diagnostics) {
        const file = path.relative(process.cwd(), path.resolve(diagnostic.file)).replaceAll('\\', '/');
        if (file.startsWith('../') || path.isAbsolute(file)) throw new Error(`Outside analysis root: ${file}`);
        const lines = fs.readFileSync(file, 'utf8').split(/\r?\n/);
        const key = digest(JSON.stringify([
            diagnostic.rule, diagnostic.message, diagnostic.severity,
            diagnostic.line ? (lines[diagnostic.line - 1] ?? '').trim() : '',
        ]));
        files[file] ??= {};
        files[file][key] = (files[file][key] ?? 0) + 1;
    }
    return {
        schema: 1, tool, configurationHash, total: diagnostics.length,
        files: Object.fromEntries(Object.entries(files).sort().map(([file, entries]) => [
            file, Object.fromEntries(Object.entries(entries).sort()),
        ])),
    };
}

export function additions(current, baseline) {
    if (baseline.schema !== 1 || baseline.tool !== current.tool ||
        baseline.configurationHash !== current.configurationHash) {
        throw new Error('Baseline schema, tool or configuration changed; review and recapture explicitly.');
    }
    return Object.entries(current.files).flatMap(([file, entries]) =>
        Object.entries(entries).flatMap(([key, count]) => {
            const added = count - (baseline.files[file]?.[key] ?? 0);
            return added > 0 ? [{ file, key, count: added }] : [];
        })
    );
}

export function checkBaseline(current, baselinePath, write = false, acceptDebt = false) {
    if (write) {
        if (fs.existsSync(baselinePath) && !acceptDebt) {
            const previous = JSON.parse(fs.readFileSync(baselinePath, 'utf8'));
            if (additions(current, previous).length) {
                throw new Error('Baseline growth refused. Review the findings and use --accept-debt only with an explicit rationale.');
            }
        }
        fs.mkdirSync(path.dirname(baselinePath), { recursive: true });
        fs.writeFileSync(baselinePath, JSON.stringify(current, null, 2) + '\n');
        console.log(`Recorded ${current.total} existing ${current.tool} findings in ${baselinePath}. Review any increase.`);
        return;
    }
    const baseline = JSON.parse(fs.readFileSync(baselinePath, 'utf8'));
    const added = additions(current, baseline);
    const count = added.reduce((sum, entry) => sum + entry.count, 0);
    if (count) {
        console.error(`${current.tool}: ${count} new findings in ${[...new Set(added.map((entry) => entry.file))].join(', ')}. Run the raw report for details.`);
        process.exitCode = 1;
    } else {
        console.log(`${current.tool}: no new findings; ${current.total} remain (${baseline.total - current.total} below baseline).`);
    }
}
