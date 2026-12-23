import { rmSync } from 'node:fs';
import { resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { transformSync } from 'esbuild';
import { compile } from 'sass';
import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import { writeMixManifest } from './lib/js/typerocket.vite.mjs';

const publicPath = 'assets/dist';
const versionedFiles = [
    '/js/builder.ext.js',
    '/js/core.js',
    '/js/media-focal-point.js',
    '/css/core.css',
    '/js/global.js',
];

const entries = {
    client: 'assets/js/core.js',
    media: 'assets/js/media-focal-point.js',
    builder: 'assets/js/builder.ext.jsx',
    global: 'assets/js/global.js',
};

function mixManifest({ minifyCss }) {
    const written = new Set();

    return {
        name: 'mix-manifest',
        apply: 'build',
        buildStart() {
            if (this.environment.name !== 'client') {
                return;
            }

            const stylesheet = compile('assets/sass/core.scss', { style: 'expanded' });
            for (const url of stylesheet.loadedUrls) {
                if (url.protocol === 'file:') {
                    this.addWatchFile(fileURLToPath(url));
                }
            }

            const css = minifyCss
                ? transformSync(stylesheet.css, { loader: 'css', minify: true }).code
                : stylesheet.css;

            this.emitFile({
                type: 'asset',
                fileName: 'css/core.css',
                source: css,
            });
        },
        writeBundle(_, bundle) {
            rmSync(resolve(publicPath, 'js/core-css.js'), { force: true });
            rmSync(resolve(publicPath, 'assets/core-css.css'), { force: true });

            for (const file of Object.keys(bundle)) {
                written.add(`/${file}`);
            }

            if (versionedFiles.every(file => written.has(file))) {
                writeMixManifest({ publicPath, files: versionedFiles, hashLength: 20 });
            }
        },
    };
}

export default defineConfig(({ mode }) => ({
    plugins: [
        react({
            jsxRuntime: 'classic',
        }),
        mixManifest({
            minifyCss: mode === 'production',
        }),
    ],
    builder: {
        sharedConfigBuild: true,
        async buildApp(builder) {
            // WordPress enqueues each JavaScript entry as a classic script.
            for (const name of Object.keys(entries)) {
                await builder.build(builder.environments[name]);
            }
        },
    },
    environments: Object.fromEntries(Object.entries(entries).map(([name, entry]) => [
        name,
        {
            consumer: 'client',
            build: {
                rolldownOptions: {
                    input: resolve(entry),
                    output: {
                        format: 'iife',
                        codeSplitting: false,
                    },
                },
            },
        },
    ])),
    build: {
        outDir: publicPath,
        emptyOutDir: false,
        manifest: false,
        minify: mode === 'production',
        cssMinify: false,
        watch: process.env.npm_lifecycle_event === 'watch-poll'
            ? { chokidar: { usePolling: true } }
            : null,
        rolldownOptions: {
            output: {
                entryFileNames: 'js/[name].js',
                assetFileNames: 'assets/[name][extname]',
            },
        },
    },
    css: {
        preprocessorOptions: {
            scss: {
                style: 'expanded',
            },
        },
    },
}));
