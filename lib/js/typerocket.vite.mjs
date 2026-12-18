import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';

// Build the legacy PHP manifest from the files actually written to disk.
export function writeMixManifest({
    publicPath,
    files,
    filename = 'mix-manifest.json',
    versioned = true,
    hashLength = 32,
}) {
    const manifest = {};
    for (const file of files) {
        if (versioned) {
            const contents = fs.readFileSync(path.resolve(publicPath, file.slice(1)));
            const hash = crypto.createHash('md5').update(contents).digest('hex').slice(0, hashLength);
            manifest[file] = `${file}?id=${hash}`;
        } else {
            manifest[file] = file;
        }
    }

    fs.writeFileSync(path.resolve(publicPath, filename), `${JSON.stringify(manifest, null, 4)}\n`);
}

// Publish the starter theme assets and its PHP-readable Mix manifest.
export function mixManifestPlugin({ publicPath, entries, styles }) {
    const entryFiles = Object.entries(entries).map(([output, source]) => {
        return path.posix.join(output, path.basename(source));
    });
    const manifestFiles = [...entryFiles, ...Object.keys(styles)].map(file => `/${file}`);
    const writtenEntries = new Set();
    let mode = 'production';

    return {
        name: 'mix-manifest',
        apply: 'build',
        configResolved(config) {
            mode = config.mode;
        },
        buildStart() {
            for (const source of Object.values(styles)) {
                this.addWatchFile(path.resolve(source));
            }
        },
        writeBundle(_options, bundle) {
            for (const file of entryFiles) {
                if (Object.hasOwn(bundle, file)) {
                    writtenEntries.add(file);
                }
            }
            if (writtenEntries.size !== entryFiles.length) {
                return;
            }

            for (const [output, source] of Object.entries(styles)) {
                const css = fs.readFileSync(path.resolve(source));
                const absolutePath = path.resolve(publicPath, output);

                fs.mkdirSync(path.dirname(absolutePath), { recursive: true });
                fs.writeFileSync(absolutePath, css.length === 0 ? '\n' : css);
            }

            for (const file of entryFiles) {
                const absolutePath = path.resolve(publicPath, file);

                if (
                    fs.existsSync(absolutePath) &&
                    fs.readFileSync(absolutePath, 'utf8').trim() === ''
                ) {
                    fs.writeFileSync(absolutePath, '');
                }
            }

            const staleFiles = [
                ...Object.keys(styles).map((file) => `${file}.js`),
                ...entryFiles.map((file) => `${file}.map`),
            ];

            for (const staleFile of staleFiles) {
                const absolutePath = path.resolve(publicPath, staleFile);

                if (fs.existsSync(absolutePath)) {
                    fs.unlinkSync(absolutePath);
                }
            }

            writeMixManifest({
                publicPath,
                files: manifestFiles,
                versioned: mode === 'production',
            });
        },
    };
}
