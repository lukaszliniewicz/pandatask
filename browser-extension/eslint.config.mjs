import js from '@eslint/js';
import globals from 'globals';
export default [{
  files: ['**/*.js'],
  ...js.configs.recommended,
  languageOptions: { ecmaVersion: 2022, sourceType: 'module', globals: { ...globals.browser, ...globals.webextensions } },
}, {
  files: ['scripts/preview-browser-addon.mjs', 'scripts/package-browser-addon.mjs', 'scripts/firefox-addon-release.mjs', 'scripts/sync-addon-shared.mjs', 'tests/browser-extension.test.mjs', 'tests/firefox-addon-release.test.mjs'],
  ...js.configs.recommended,
  languageOptions: { ecmaVersion: 2022, sourceType: 'module', globals: { ...globals.node, ...globals.browser } },
}];
