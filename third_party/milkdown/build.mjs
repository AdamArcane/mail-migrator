import { readdir, readFile, writeFile } from 'node:fs/promises';
import { join } from 'node:path';
import { build } from 'esbuild';

const output = '../../public/vendor/milkdown-crepe';
const { metafile } = await build({
    entryPoints: ['editor.js'],
    outdir: output,
    bundle: true,
    format: 'esm',
    minify: true,
    metafile: true,
    banner: { js: '/*! Milkdown Crepe and bundled dependencies. See LICENSE.txt. */' },
    alias: { vue: 'vue/dist/vue.runtime.esm-bundler.js' },
    define: {
        __VUE_OPTIONS_API__: 'true',
        __VUE_PROD_DEVTOOLS__: 'false',
        __VUE_PROD_HYDRATION_MISMATCH_DETAILS__: 'false',
    },
});

const packages = new Set();
for (const { inputs } of Object.values(metafile.outputs)) {
    for (const [path, { bytesInOutput }] of Object.entries(inputs)) {
        const match = path.match(/^((?:.*\/)?node_modules\/(?:@[^/]+\/)?[^/]+)\//);
        if (bytesInOutput && match) packages.add(match[1]);
    }
}

const notices = [];
for (const path of [...packages].sort()) {
    const { name, version, license } = JSON.parse(await readFile(join(path, 'package.json'), 'utf8'));
    const files = (await readdir(path)).filter((file) => /^(licen[cs]e|copying|notice)([.-]|$)/i.test(file)).sort();
    if (!files.length) throw new Error(`Missing license file for ${name}@${version}`);
    const texts = await Promise.all(files.map((file) => readFile(join(path, file), 'utf8')));
    notices.push([`----- ${name}@${version} (${license}) -----`, ...texts.map((text) => text.trim())].join('\n\n'));
}
await writeFile(join(output, 'LICENSE.txt'), notices.join('\n\n') + '\n');
