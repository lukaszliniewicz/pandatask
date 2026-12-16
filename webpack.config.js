const defaultConfig = require('@wordpress/scripts/config/webpack.config');
const MiniCssExtractPlugin = require('mini-css-extract-plugin');
const { BannerPlugin } = require('webpack');
const fs = require('fs');
const path = require('path');

// We extend the default config to override the entry point.
// `@wordpress/scripts` would normally look for `src/index.js`.
module.exports = {
    ...defaultConfig,
    optimization: {
        ...defaultConfig.optimization,
        // Keep bundled licence comments out of the JavaScript itself: Terser
        // writes them to a *.LICENSE.txt file beside each bundle (O-01), so
        // the main.js size budget is unaffected apart from the banner line.
        // Mutate the instance @wordpress/scripts created rather than
        // reconstructing it: its stored options are the normalised form,
        // which the constructor schema rejects (it reports an unknown
        // "minimizer" property).
        minimizer: (defaultConfig.optimization?.minimizer || []).map((plugin) => {
            if (plugin.constructor?.name === 'TerserPlugin') {
                plugin.options.extractComments = {
                    condition: /@license|@preserve|@copyright|^\s*!/,
                    filename: '[file].LICENSE.txt',
                };
            }
            return plugin;
        }),
    },
    plugins: [
        // Every JavaScript chunk carries a banner pointing at the
        // third-party notices at the plugin root (Q-02). Most upstream
        // dist files carry no licence comment for Terser to extract, so
        // without this only a few bundles have a *.LICENSE.txt beside
        // them and the rest ship no licence pointer at all. The full
        // licence texts live in THIRD-PARTY-NOTICES.md.
        new BannerPlugin({
            banner: 'Pandatask is GPL-3.0-or-later; third-party licence texts for code bundled in this file are listed in THIRD-PARTY-NOTICES.md at the plugin root.',
            // Lazy chunk asset names carry a ?ver= query, and the stage
            // runs after Terser's OPTIMIZE_SIZE stage (700) so the
            // banner stays in the chunk instead of being extracted
            // into a LICENSE.txt by Terser.
            test: /\.js(\?.*)?$/,
            entryOnly: false,
            stage: 750,
        }),
        ...defaultConfig.plugins.map((plugin) => {
            if (!(plugin instanceof MiniCssExtractPlugin)) {
                return plugin;
            }

            return new MiniCssExtractPlugin({
                ...plugin.options,
                // Lazy CSS chunks otherwise have stable numeric URLs (for example,
                // 471.css), so browsers and CDNs can pair a new JS release with an
                // obsolete stylesheet. Keep the entry stylesheet stable because
                // WordPress versions it, and content-hash every lazy stylesheet.
                // Key the filename on the numeric chunk id (not the readable JS
                // chunk name) so hashed lazy stylesheets keep their numeric
                // prefix even when their JS chunk carries a webpackChunkName.
                chunkFilename: '[id].[contenthash:8].css',
            });
        }),
    ],
    module: {
        ...defaultConfig.module,
        rules: [
            ...defaultConfig.module.rules,
            {
                // Keep the engine in one on-demand group, like the former
                // standalone asset, while resolving its sanitizer from the lock.
                test: /node_modules[\\/]mermaid[\\/]dist[\\/]/,
                parser: { dynamicImportMode: 'eager' },
            },
            {
                // Source modules only export values; the stylesheet imports
                // are matched by their own rules and stay side-effectful.
                // Declaring this lets webpack tree-shake the ui barrel so
                // lazy-only components are not kept in the entry chunk
                // merely because a lazy chunk imports the same barrel.
                test: /\.(?:js|jsx|mjs|ts|tsx)$/,
                exclude: /node_modules/,
                sideEffects: false,
            },
        ],
    },
    entry: {
        // We define 'main' as our entry point.
        // This will read `src/index.jsx` and output `build/main.js`
        // and any imported CSS/SCSS to `build/main.css`.
        main: path.resolve(process.cwd(), 'src/index.jsx'),
        // The host appearance adapter is a separate entry, built only when
        // its source is present (the public tree leaves it out).
        ...(fs.existsSync(path.resolve(process.cwd(), 'src/appearance-adapter/index.js'))
            ? { 'appearance-adapter': path.resolve(process.cwd(), 'src/appearance-adapter/index.js') }
            : {}),
    },
    output: {
        ...defaultConfig.output,
        // The output is placed in the `build` directory in the plugin root.
        path: path.resolve(process.cwd(), 'build'),
        filename: '[name].js', // This will be main.js
    },
};
