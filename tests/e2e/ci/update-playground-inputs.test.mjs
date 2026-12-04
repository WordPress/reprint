import assert from 'node:assert/strict';
import { execFile } from 'node:child_process';
import { mkdir, mkdtemp, readFile, rm, writeFile, access } from 'node:fs/promises';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { promisify } from 'node:util';
import { test } from 'node:test';

const run = promisify(execFile);

test('Playground updates keep packages and generated startup together', async () => {
    const directory = await mkdtemp(join(tmpdir(), 'reprint-playground-update-'));
    const files = [
        'tests/e2e/package.json',
        'tests/e2e/package-lock.json',
        'packages/reprint-client/src/lib/target-runtime/class-playground-cli-applier.php',
    ];
    const packages = ['@wp-playground/cli', '@php-wasm/node', '@php-wasm/universal'];
    let packageVersion = '99.0.0';
    const server = createServer((request, response) => {
        const path = decodeURIComponent(request.url);
        response.setHeader('Content-Type', 'application/json');
        if (path.startsWith('/npm/')) {
            const name = path.slice('/npm/'.length).replace(/\/latest$/, '');
            assert.ok(packages.includes(name), `Unexpected npm lookup: ${path}`);
            const metadata = {
                name,
                version: packageVersion,
                dependencies: name === '@wp-playground/cli' ? { '@php-wasm/node': packageVersion, '@php-wasm/universal': packageVersion } : {},
                dist: { tarball: `${url}/never-download.tgz`, integrity: `sha512-${Buffer.alloc(64).toString('base64')}` },
            };
            response.end(JSON.stringify(path.endsWith('/latest') ? metadata : {
                name, 'dist-tags': { latest: packageVersion }, versions: { [packageVersion]: metadata },
            }));
        } else {
            response.statusCode = 500;
            response.end('The updater must resolve metadata without downloading or executing packages.');
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const url = `http://127.0.0.1:${server.address().port}`;
    try {
        for (const file of [...files, 'bin/update-playground-inputs.mjs']) {
            await mkdir(join(directory, file, '..'), { recursive: true });
        }
        await writeFile(join(directory, files[0]), JSON.stringify({
            name: 'update-fixture', private: true,
            scripts: { preinstall: 'node -e "require(\'fs\').writeFileSync(\'executed\', \'wrong\')"' },
            dependencies: Object.fromEntries(packages.map((name) => [name, '1.0.0'])),
        }, null, 2) + '\n');
        await writeFile(join(directory, files[1]), JSON.stringify({
            name: 'update-fixture', lockfileVersion: 3, packages: {
                '': { name: 'update-fixture', dependencies: Object.fromEntries(packages.map((name) => [name, '1.0.0'])) },
                ...Object.fromEntries(packages.map((name) => [`node_modules/${name}`, { version: '1.0.0' }])),
            },
        }, null, 2) + '\n');
        const applier = await readFile(new URL(`../../../${files[2]}`, import.meta.url), 'utf8');
        await writeFile(join(directory, files[2]), applier.replace(/private const CLI_VERSION = '[^']+';/, "private const CLI_VERSION = '1.0.0';"));
        const source = await readFile(new URL('../../../bin/update-playground-inputs.mjs', import.meta.url), 'utf8');
        await writeFile(join(directory, 'bin/update-playground-inputs.mjs'), source
            .replaceAll('https://registry.npmjs.org', `${url}/npm`));
        const update = () => run(process.execPath, [join(directory, 'bin/update-playground-inputs.mjs')], {
            env: { ...process.env, npm_config_registry: `${url}/npm/`, npm_config_cache: join(directory, 'npm-cache') },
        });
        await update();
        const updated = await Promise.all(files.map((file) => readFile(join(directory, file), 'utf8')));
        for (const name of packages) {
            assert.equal(JSON.parse(updated[0]).dependencies[name], '99.0.0');
            assert.equal(JSON.parse(updated[1]).packages[`node_modules/${name}`].version, '99.0.0');
        }
        assert.ok(updated[2].includes("private const CLI_VERSION = '99.0.0';"));
        await assert.rejects(access(join(directory, 'tests/e2e/executed')), /ENOENT/);
        await update();
        assert.deepEqual(await Promise.all(files.map((file) => readFile(join(directory, file), 'utf8'))), updated);
        packageVersion = '1.0.0';
        await update();
        assert.deepEqual(await Promise.all(files.map((file) => readFile(join(directory, file), 'utf8'))), updated);
    } finally {
        server.closeAllConnections();
        await new Promise((resolve) => server.close(resolve));
        await rm(directory, { recursive: true, force: true });
    }
});
