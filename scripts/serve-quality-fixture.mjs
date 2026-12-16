import fs from 'node:fs/promises';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const webpack = require('webpack');
const MiniCssExtractPlugin = require('mini-css-extract-plugin');
const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const fixture = process.argv[2] || 'quality-drafts';
if (!/^[a-z][a-z0-9-]*$/.test(fixture)) throw new Error('Invalid quality fixture name.');
const output = await fs.mkdtemp(path.join(os.tmpdir(), 'pandatask-quality-ui-'));
const compiler = webpack({
    mode: 'development', devtool: false,
    entry: path.join(root, `tests/fixtures/${fixture}.jsx`),
    output: { path: output, filename: 'fixture.js' },
    plugins: [new MiniCssExtractPlugin({ filename: 'fixture.css' })],
    resolve: { extensions: ['.js', '.jsx', '.ts', '.tsx', '.mjs'] },
    module: { rules: [
        { test: /\.css$/, use: [MiniCssExtractPlugin.loader, require.resolve('css-loader')] },
        { test: /\.[jt]sx?$/, exclude: /node_modules/, use: { loader: require.resolve('babel-loader'), options: { babelrc: false, configFile: false, presets: [require.resolve('@babel/preset-react'), require.resolve('@babel/preset-typescript')] } } },
        { test: /\.scss$/, use: [MiniCssExtractPlugin.loader, require.resolve('css-loader'), { loader: require.resolve('sass-loader'), options: { sassOptions: { silenceDeprecations: ['legacy-js-api'] } } }] },
    ] },
});
await new Promise((resolve, reject) => compiler.run((error, stats) => {
    compiler.close(() => {});
    if (error || stats.hasErrors()) reject(error || new Error(stats.toString({ all: false, errors: true })));
    else resolve();
}));
await fs.writeFile(path.join(output, 'index.html'), '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Pandatask quality acceptance</title><link rel="stylesheet" href="fixture.css"><style>body{padding:24px;font-family:system-ui}button{margin:4px}</style><div id="root"></div><script src="fixture.js"></script></html>');
const server = http.createServer(async (request, response) => {
    const pathname = new URL(request.url, 'http://localhost').pathname;
    const filename = pathname === '/' ? 'index.html' : path.basename(pathname);
    response.setHeader('Cache-Control', 'no-store');
    response.setHeader('Content-Type', filename.endsWith('.js') ? 'text/javascript' : filename.endsWith('.css') ? 'text/css' : 'text/html');
    try { response.end(await fs.readFile(path.join(output, filename))); }
    catch { response.writeHead(404).end(); }
});
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
console.log(`Quality fixture: http://127.0.0.1:${server.address().port}`);
const close = () => server.close(async () => {
    await fs.rm(output, { recursive: true, force: true });
    process.exit(0);
});
process.on('SIGINT', close);
process.on('SIGTERM', close);
