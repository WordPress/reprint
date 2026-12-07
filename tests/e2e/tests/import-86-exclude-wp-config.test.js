/**
 * Test 86: files-pull --exclude=:wp-config:
 *
 * A caller that runs the copy with its own wp-config.php leaves the source's
 * out. Preflight names the wp-config.php that wp-load.php loaded, and the pull
 * downloads everything except that file. Test 61 covers a config in ABSPATH's
 * parent.
 */
import { describe, it, beforeAll, afterAll } from 'vitest';
import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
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
    });
});
