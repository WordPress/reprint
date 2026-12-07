/**
 * Test 66: --remap rewrites relative link values that cross a remap rule
 *
 * WP Cloud links a site's plugin to a shared, versioned copy with a relative
 * value, for example wp-content/plugins/akismet ->
 * ../../../wordpress/plugins/akismet/latest. `--remap :wp-content:
 * :fs-root:/wp-content` moves the link, but not the shared copy, which stays
 * at its remote path below the filesystem root. Unless the importer rewrites
 * the value, the link no longer reaches the copy: WP Cloud's value climbs
 * out of the filesystem root and is refused, and this fixture's shorter
 * value points at a path where nothing was downloaded.
 *
 * Source (inside the e2e site so the default selection downloads it):
 *   <site>/wp-content/plugins/managed -> ../../shared-plugins/managed/1.0
 *   <site>/shared-plugins/managed/{1.0,2.0}/managed.php
 *
 * The pull uses the v1 composition's --no-follow-symlinks, so the target is
 * never followed: the rewrite must come from the remap rules alone.
 */
import { describe, it, beforeAll, afterAll } from 'vitest';
import assert from 'node:assert/strict';
import { lstatSync, mkdirSync, readFileSync, readlinkSync, symlinkSync, writeFileSync } from 'node:fs';
import { execSync } from 'node:child_process';
import { join } from 'node:path';
import { setTimeout as sleep } from 'node:timers/promises';
import {
    runImporter, createTempDir, cleanupTempDir,
    getSiteUrl, getSiteSecret, getSiteDir, fsRootDir,
} from '../lib/test-helpers.js';
import { ensureSite } from '../lib/site-setup.js';

describe('Import: --remap rewrites relative link values across rules', () => {
    const site = 'remap-relative-link-targets';
    let siteDir;
    let tempDir;
    let fsRoot;

    beforeAll(async () => {
        await ensureSite(site, {
            afterCreate: async (remoteSiteDir) => {
                for (const version of ['1.0', '2.0']) {
                    const versionDir = join(remoteSiteDir, 'shared-plugins', 'managed', version);
                    mkdirSync(versionDir, { recursive: true });
                    writeFileSync(join(versionDir, 'managed.php'), `<?php // managed ${version}`);
                }
                const pluginsDir = join(remoteSiteDir, 'wp-content', 'plugins');
                mkdirSync(pluginsDir, { recursive: true });
                symlinkSync('../../shared-plugins/managed/1.0', join(pluginsDir, 'managed'));
            },
        });
        siteDir = getSiteDir(site);
        tempDir = createTempDir('e2e-remap-relative-link-targets');
        fsRoot = fsRootDir(tempDir);
    });

    afterAll(() => {
        cleanupTempDir(tempDir);
    });

    const pullArgs = ['--remap', ':wp-content:', ':fs-root:/wp-content', '--no-follow-symlinks'];
    const localLink = () => join(fsRoot, 'wp-content', 'plugins', 'managed');
    const expectedValue = (version) => `../../${siteDir.replace(/^\/+/, '')}/shared-plugins/managed/${version}`;

    function pull(extraArgs = pullArgs) {
        const result = runImporter(`${getSiteUrl(site)}&directory=${siteDir}`, tempDir, 'files-pull', {
            secret: getSiteSecret(site),
            extraArgs,
            autoResume: !extraArgs.includes('--abort'),
        });
        assert.equal(result.exitCode, 0, `Expected exit 0\nstderr: ${result.stderr}\nstdout: ${result.stdout}`);
    }

    it('rewrites the remapped link to reach the unmapped shared copy', () => {
        pull();
        assert.ok(lstatSync(localLink()).isSymbolicLink(), 'the plugin link should be created');
        assert.equal(readlinkSync(localLink()), expectedValue('1.0'));
        assert.equal(readFileSync(join(localLink(), 'managed.php'), 'utf-8'), '<?php // managed 1.0');
    });

    it('follows a later change of the remote link on a delta pull', async () => {
        // The index compares a link's ctime in whole seconds.
        await sleep(1100);
        execSync(`sudo ln -sfn ../../shared-plugins/managed/2.0 ${JSON.stringify(join(siteDir, 'wp-content', 'plugins', 'managed'))}`);
        pull(['--abort']);
        pull();
        assert.equal(readlinkSync(localLink()), expectedValue('2.0'));
        assert.equal(readFileSync(join(localLink(), 'managed.php'), 'utf-8'), '<?php // managed 2.0');
    });
});
