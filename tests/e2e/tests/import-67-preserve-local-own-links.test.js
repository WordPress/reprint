/**
 * Test 67: preserve-local updates links an earlier pull created
 *
 * With --on-fs-root-nonempty=preserve-local, a link that Reprint created on
 * the first pull belongs to Reprint, so a later delta pull must follow the
 * source when a host-managed plugin moves to another version directory.
 * A link that was already in the filesystem root before the first pull is
 * local content and must stay as it is.
 *
 * Source:
 *   wp-content/plugins/managed -> ../../shared-plugins/managed/1.0  (later 2.0)
 *   wp-content/plugins/hosted  -> ../../shared-plugins/hosted
 *
 * Filesystem root before the first pull:
 *   <site path>/wp-content/plugins/hosted -> local-hosted
 */
import { describe, it, beforeAll, afterAll } from 'vitest';
import assert from 'node:assert/strict';
import { mkdirSync, readFileSync, readlinkSync, symlinkSync, writeFileSync } from 'node:fs';
import { execSync } from 'node:child_process';
import { join } from 'node:path';
import { setTimeout as sleep } from 'node:timers/promises';
import {
    runImporter, createTempDir, cleanupTempDir,
    getSiteUrl, getSiteSecret, getSiteDir, fsRootDir, readAuditLog,
} from '../lib/test-helpers.js';
import { ensureSite } from '../lib/site-setup.js';

describe('Import: preserve-local updates links an earlier pull created', () => {
    const site = 'preserve-local-own-links';
    let siteDir;
    let tempDir;
    let localPlugins;

    beforeAll(async () => {
        await ensureSite(site, {
            afterCreate: async (remoteSiteDir) => {
                for (const version of ['1.0', '2.0']) {
                    const versionDir = join(remoteSiteDir, 'shared-plugins', 'managed', version);
                    mkdirSync(versionDir, { recursive: true });
                    writeFileSync(join(versionDir, 'managed.php'), `<?php // managed ${version}`);
                }
                mkdirSync(join(remoteSiteDir, 'shared-plugins', 'hosted'), { recursive: true });
                writeFileSync(join(remoteSiteDir, 'shared-plugins', 'hosted', 'hosted.php'), '<?php // remote hosted');
                const pluginsDir = join(remoteSiteDir, 'wp-content', 'plugins');
                mkdirSync(pluginsDir, { recursive: true });
                symlinkSync('../../shared-plugins/managed/1.0', join(pluginsDir, 'managed'));
                symlinkSync('../../shared-plugins/hosted', join(pluginsDir, 'hosted'));
            },
        });
        siteDir = getSiteDir(site);
        tempDir = createTempDir('e2e-preserve-local-own-links');
        localPlugins = join(fsRootDir(tempDir), siteDir, 'wp-content', 'plugins');
        mkdirSync(join(localPlugins, 'local-hosted'), { recursive: true });
        writeFileSync(join(localPlugins, 'local-hosted', 'hosted.php'), '<?php // local hosted');
        symlinkSync('local-hosted', join(localPlugins, 'hosted'));
    });

    afterAll(() => {
        cleanupTempDir(tempDir);
    });

    function pull(extraArgs) {
        const result = runImporter(`${getSiteUrl(site)}&directory=${siteDir}`, tempDir, 'files-pull', {
            secret: getSiteSecret(site),
            extraArgs,
            autoResume: !extraArgs.includes('--abort'),
        });
        assert.equal(result.exitCode, 0, `Expected exit 0\nstderr: ${result.stderr}\nstdout: ${result.stdout}`);
    }

    it('creates the managed link and keeps the local hosted link', () => {
        pull(['--on-fs-root-nonempty=preserve-local']);
        assert.equal(readlinkSync(join(localPlugins, 'managed')), '../../shared-plugins/managed/1.0');
        assert.equal(readFileSync(join(localPlugins, 'managed', 'managed.php'), 'utf-8'), '<?php // managed 1.0');
        assert.equal(readlinkSync(join(localPlugins, 'hosted')), 'local-hosted');
    });

    it('moves the managed link to the new version on a delta pull', async () => {
        // The index compares a link's ctime in whole seconds.
        await sleep(1100);
        execSync(`sudo ln -sfn ../../shared-plugins/managed/2.0 ${JSON.stringify(join(siteDir, 'wp-content', 'plugins', 'managed'))}`);
        execSync(`sudo ln -sfn ../../shared-plugins/managed ${JSON.stringify(join(siteDir, 'wp-content', 'plugins', 'hosted'))}`);
        pull(['--abort']);
        pull(['--on-fs-root-nonempty=preserve-local']);
        assert.equal(readlinkSync(join(localPlugins, 'managed')), '../../shared-plugins/managed/2.0');
        assert.equal(readFileSync(join(localPlugins, 'managed', 'managed.php'), 'utf-8'), '<?php // managed 2.0');
        assert.equal(readlinkSync(join(localPlugins, 'hosted')), 'local-hosted',
            'a link that was in the filesystem root before the first pull must stay');
        assert.equal(readFileSync(join(localPlugins, 'local-hosted', 'hosted.php'), 'utf-8'), '<?php // local hosted');
        assert.ok(readAuditLog(tempDir).includes('PRESERVE-LOCAL'), 'the kept link should be logged as a preserve-local skip');
    });
});
