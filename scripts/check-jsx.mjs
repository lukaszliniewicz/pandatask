import fs from 'node:fs';
import { ESLint } from 'eslint';
import js from '@eslint/js';
import globals from 'globals';
import react from 'eslint-plugin-react';
import hooks from 'eslint-plugin-react-hooks';
import parser from '@typescript-eslint/parser';
import { checkBaseline, digest, inventory } from './static-baseline.mjs';

const eslint = new ESLint({
    overrideConfigFile: true,
    overrideConfig: [{
        files: ['**/*.{jsx,tsx}'],
        languageOptions: { parser, globals: { ...globals.browser, wp: 'readonly' }, parserOptions: { ecmaFeatures: { jsx: true }, sourceType: 'module' } },
        linterOptions: { reportUnusedDisableDirectives: false },
        plugins: { react, 'react-hooks': hooks },
        rules: {
            ...js.configs.recommended.rules,
            'react/jsx-uses-react': 'error', 'react/jsx-uses-vars': 'error',
            'react-hooks/rules-of-hooks': 'error', 'react-hooks/exhaustive-deps': 'warn',
            'no-unused-vars': ['error', { ignoreRestSiblings: true }],
        },
    }],
});
const results = await eslint.lintFiles(['src/**/*.{jsx,tsx}']);
if (!results.length || results.some((result) => result.fatalErrorCount)) throw new Error('JSX analysis incomplete.');
if (process.argv.includes('--report')) {
    console.log(await (await eslint.loadFormatter('stylish')).format(results));
    process.exitCode = results.some((result) => result.errorCount || result.warningCount) ? 1 : 0;
} else {
    const diagnostics = results.flatMap((result) => result.messages.map((message) => ({
        file: result.filePath, rule: message.ruleId, message: message.message, severity: message.severity, line: message.line,
    })));
    checkBaseline(inventory(diagnostics, digest(fs.readFileSync(new URL(import.meta.url))), 'JSX correctness'),
        'quality-baselines/jsx.json', process.argv.includes('--write-baseline'), process.argv.includes('--accept-debt'));
}
