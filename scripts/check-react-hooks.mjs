import { ESLint } from 'eslint';
import hooks from 'eslint-plugin-react-hooks';
import parser from '@typescript-eslint/parser';

// wp-scripts' default config does not cover our JSX hook-order contract.
const eslint = new ESLint({
    overrideConfigFile: true,
    overrideConfig: [{
        files: ['**/*.{jsx,tsx}'],
        languageOptions: { parser, parserOptions: { ecmaFeatures: { jsx: true }, sourceType: 'module' } },
        plugins: { 'react-hooks': hooks },
        rules: { 'react-hooks/rules-of-hooks': 'error' },
    }],
});
const results = await eslint.lintFiles(['src/**/*.{jsx,tsx}']);
const errors = results.reduce((total, result) => total + result.errorCount, 0);
if (errors) console.error(await (await eslint.loadFormatter('stylish')).format(results));
else console.log(`React hook order passed across ${results.length} components.`);
process.exitCode = errors ? 1 : 0;
