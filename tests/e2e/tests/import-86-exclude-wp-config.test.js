/**
 * Test 86: files-pull --exclude=:wp-config:
 *
 * A caller that runs the copy with its own wp-config.php leaves the source's
 * out. Preflight names the wp-config.php that wp-load.php loaded, in ABSPATH
 * or in ABSPATH's parent, and the pull downloads everything except that file.
 */
import { describe, it, beforeAll, afterAll } from 'vitest';
import assert from 'node:assert/strict';
import {
    existsSync,
    lstatSync,
    mkdirSync,
    readdirSync,
    readFileSync,
    renameSync,
    writeFileSync,
} from 'node:fs';
import { join } from 'node:path';
import {
    cleanupTempDir,
    createTempDir,
    fsRootDir,
    getSiteDir,
    getSiteSecret,
    getSiteUrl,
    pullStateDirectory,
    runImporter,
} from '../lib/test-helpers.js';
import { ensureSite } from '../lib/site-setup.js';

function importUrl(site) {
    return `${getSiteUrl(site)}&directory=${getSiteDir(site)}`;
}

function reportedWpConfigPath(site, tempDir) {
    const state = JSON.parse(readFileSync(
        join(pullStateDirectory(tempDir, importUrl(site)), 'state.json'),
        'utf-8',
    ));
    return state.preflight.data.database.wp.wp_config_path;
}

describe('Import: files-pull --exclude=:wp-config:', { timeout: 300000 }, () => {
    describe('wp-config.php in ABSPATH', () => {
        const site = 'exclude-wp-config';
        let tempDir;

        beforeAll(async () => {
            await ensureSite(site);
            tempDir = createTempDir('e2e-exclude-wp-config');
        });

        afterAll(() => {
            cleanupTempDir(tempDir);
        });

        it('pulls the site without its wp-config.php', () => {
            const result = runImporter(importUrl(site), tempDir, 'files-pull', {
                secret: getSiteSecret(site),
                extraArgs: ['--exclude=:wp-config:'],
            });
            assert.equal(result.exitCode, 0, `${result.stderr}\n${result.stdout}`);

            const siteDir = getSiteDir(site);
            assert.equal(reportedWpConfigPath(site, tempDir), join(siteDir, 'wp-config.php'));
            const importedRoot = join(fsRootDir(tempDir), siteDir);
            assert.ok(!existsSync(join(importedRoot, 'wp-config.php')), 'wp-config.php must not be downloaded');
            assert.ok(existsSync(join(importedRoot, 'wp-config-sample.php')));
            assert.ok(existsSync(join(importedRoot, 'wp-load.php')));
            assert.ok(existsSync(join(importedRoot, 'wp-includes/version.php')));
            assert.ok(existsSync(join(importedRoot, 'wp-content')));
        });

        it('leaves a local wp-config.php alone in flat-docroot', () => {
            const flattenTo = join(tempDir, 'flattened');
            mkdirSync(flattenTo, { recursive: true });
            writeFileSync(join(flattenTo, 'wp-config.php'), '<?php // local config\n');

            const result = runImporter(importUrl(site), tempDir, 'flat-docroot', {
                secret: getSiteSecret(site),
                extraArgs: [`--flatten-to=${flattenTo}`, '--force'],
            });
            assert.equal(result.exitCode, 0, `${result.stderr}\n${result.stdout}`);

            assert.ok(!lstatSync(join(flattenTo, 'wp-config.php')).isSymbolicLink());
            assert.equal(readFileSync(join(flattenTo, 'wp-config.php'), 'utf-8'), '<?php // local config\n');
            assert.ok(existsSync(join(flattenTo, 'wp-load.php')));
        });
    });

    describe('wp-config.php above ABSPATH', () => {
        const site = 'exclude-parent-wp-config';
        let tempDir;

        beforeAll(async () => {
            const siteUrl = new URL(getSiteUrl(site)).origin;
            await ensureSite(site, {
                customDb: async (_dbName, connection) => {
                    await connection.query(
                        "UPDATE wp_options SET option_value = ? WHERE option_name = 'home'",
                        [siteUrl],
                    );
                    await connection.query(
                        "UPDATE wp_options SET option_value = ? WHERE option_name = 'siteurl'",
                        [`${siteUrl}/wordpress`],
                    );
                },
                afterCreate: async (siteDir) => {
                    const wordpressDir = join(siteDir, 'wordpress');
                    mkdirSync(wordpressDir);
                    for (const entry of readdirSync(siteDir)) {
                        if (entry === 'wordpress' || entry === 'wp-config.php') {
                            continue;
                        }
                        renameSync(join(siteDir, entry), join(wordpressDir, entry));
                    }
                    writeFileSync(
                        join(siteDir, 'index.php'),
                        `<?php
define( 'WP_USE_THEMES', true );
require __DIR__ . '/wordpress/wp-blog-header.php';
`,
                    );
                    // Make the post-provision file move visible to PHP-FPM immediately.
                    writeFileSync(join(siteDir, '.user.ini'), 'opcache.revalidate_freq=0\n');
                },
            });
            tempDir = createTempDir('e2e-exclude-parent-wp-config');
        });

        afterAll(() => {
            cleanupTempDir(tempDir);
        });

        it('pulls the site without the wp-config.php in the parent of ABSPATH', () => {
            const result = runImporter(importUrl(site), tempDir, 'files-pull', {
                secret: getSiteSecret(site),
                extraArgs: ['--exclude=:wp-config:'],
            });
            assert.equal(result.exitCode, 0, `${result.stderr}\n${result.stdout}`);

            const siteDir = getSiteDir(site);
            assert.equal(reportedWpConfigPath(site, tempDir), join(siteDir, 'wp-config.php'));
            const importedRoot = join(fsRootDir(tempDir), siteDir);
            assert.ok(!existsSync(join(importedRoot, 'wp-config.php')), 'wp-config.php must not be downloaded');
            assert.ok(existsSync(join(importedRoot, 'index.php')));
            assert.ok(existsSync(join(importedRoot, 'wordpress/wp-load.php')));
        });
    });
});
