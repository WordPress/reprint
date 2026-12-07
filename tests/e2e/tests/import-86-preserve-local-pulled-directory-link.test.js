/**
 * Test 86: preserve-local creates links through a directory link a pull wrote
 *
 * WP Cloud links a site's plugins through a directory link. A preserve-local
 * pull into a non-empty filesystem root must create that directory link and
 * then the plugin's `latest` link below it, so the plugin resolves locally,
 * and must move `latest` when the source does. A directory link that was in
 * the filesystem root before the first pull is local content: nothing is
 * written through it.
 *
 * Source:
 *   srv/wordpress -> ../wordpress
 *   wordpress/plugins/managed/latest -> 1.0  (later 2.0)
 *   wp-content/plugins/managed -> ../../srv/wordpress/plugins/managed/latest
 *
 * Pulled with --include :wp-content: --remap :wp-content: :fs-root:/wp-content.
 */
import { describe, it, beforeAll, afterAll } from 'vitest';
import assert from 'node:assert/strict';
import { existsSync, lstatSync, mkdirSync, readFileSync, readlinkSync, symlinkSync, writeFileSync } from 'node:fs';
import { execSync } from 'node:child_process';
import { join } from 'node:path';
import { setTimeout as sleep } from 'node:timers/promises';
import {
    runImporter, createTempDir, cleanupTempDir,
    getSiteUrl, getSiteSecret, getSiteDir, fsRootDir, readAuditLog,
} from '../lib/test-helpers.js';
import { ensureSite } from '../lib/site-setup.js';

describe('Import: preserve-local creates links through a directory link a pull wrote', () => {
    const site = 'preserve-local-directory-link';
    const arguments_ = ['--include', ':wp-content:', '--remap', ':wp-content:', ':fs-root:/wp-content',
        '--on-fs-root-nonempty=preserve-local'];
    let siteDir;
    // A filesystem root with local content, and one that also has its own srv/wordpress link.
    const roots = {};

    beforeAll(async () => {
        await ensureSite(site, {
            afterCreate: async (remoteSiteDir) => {
                for (const version of ['1.0', '2.0']) {
                    const versionDir = join(remoteSiteDir, 'wordpress', 'plugins', 'managed', version);
                    mkdirSync(versionDir, { recursive: true });
                    writeFileSync(join(versionDir, 'managed.php'), `<?php // managed ${version}`);
                }
                symlinkSync('1.0', join(remoteSiteDir, 'wordpress', 'plugins', 'managed', 'latest'));
                mkdirSync(join(remoteSiteDir, 'srv'), { recursive: true });
                symlinkSync('../wordpress', join(remoteSiteDir, 'srv', 'wordpress'));
                mkdirSync(join(remoteSiteDir, 'wp-content', 'plugins'), { recursive: true });
                symlinkSync('../../srv/wordpress/plugins/managed/latest',
                    join(remoteSiteDir, 'wp-content', 'plugins', 'managed'));
            },
        });
        siteDir = getSiteDir(site);
        for (const kind of ['pulled', 'local']) {
            const tempDir = createTempDir(`e2e-preserve-local-directory-link-${kind}`);
            const fsRoot = fsRootDir(tempDir);
            mkdirSync(join(fsRoot, 'wp-content'), { recursive: true });
            writeFileSync(join(fsRoot, 'wp-content', 'local.txt'), 'local');
            if (kind === 'local') {
                // The version directories exist too, so only the link in the
                // path keeps `latest` from being created.
                for (const version of ['1.0', '2.0']) {
                    mkdirSync(join(fsRoot, siteDir, 'local-wordpress', 'plugins', 'managed', version), { recursive: true });
                }
                mkdirSync(join(fsRoot, siteDir, 'srv'), { recursive: true });
                symlinkSync('../local-wordpress', join(fsRoot, siteDir, 'srv', 'wordpress'));
            }
            roots[kind] = { tempDir, fsRoot };
        }
    });

    afterAll(() => {
        for (const { tempDir } of Object.values(roots)) {
            cleanupTempDir(tempDir);
        }
    });

    function pull(kind, extraArgs) {
        const result = runImporter(`${getSiteUrl(site)}&directory=${siteDir}`, roots[kind].tempDir, 'files-pull', {
            secret: getSiteSecret(site),
            extraArgs,
            autoResume: !extraArgs.includes('--abort'),
        });
        assert.equal(result.exitCode, 0, `Expected exit 0\nstderr: ${result.stderr}\nstdout: ${result.stdout}`);
    }

    function assertPulledLinksResolve(version) {
        const { fsRoot, tempDir } = roots.pulled;
        assert.equal(readFileSync(join(fsRoot, 'wp-content', 'local.txt'), 'utf-8'), 'local');
        assert.equal(readlinkSync(join(fsRoot, siteDir, 'srv', 'wordpress')), '../wordpress');
        assert.equal(readlinkSync(join(fsRoot, siteDir, 'wordpress', 'plugins', 'managed', 'latest')), version);
        assert.equal(readFileSync(join(fsRoot, 'wp-content', 'plugins', 'managed', 'managed.php'), 'utf-8'),
            `<?php // managed ${version}`);
        assert.ok(!readAuditLog(tempDir).includes('symlink in path'), 'no write should be skipped for a link in its path');
    }

    function assertLocalLinkBlocks() {
        const { fsRoot, tempDir } = roots.local;
        assert.equal(readFileSync(join(fsRoot, 'wp-content', 'local.txt'), 'utf-8'), 'local');
        assert.equal(readlinkSync(join(fsRoot, siteDir, 'srv', 'wordpress')), '../local-wordpress');
        const localLatest = join(fsRoot, siteDir, 'local-wordpress', 'plugins', 'managed', 'latest');
        assert.ok(!existsSync(localLatest) && !isLink(localLatest),
            'nothing may be written through a link that was in the filesystem root before the first pull');
        assert.ok(readAuditLog(tempDir).includes(
            `PRESERVE-LOCAL skip file (symlink in path): ${siteDir}/srv/wordpress/plugins/managed/latest`));
    }

    function isLink(path) {
        try {
            return lstatSync(path).isSymbolicLink();
        } catch {
            return false;
        }
    }

    it('creates latest through the pulled directory link on the first pull', () => {
        pull('pulled', arguments_);
        assertPulledLinksResolve('1.0');
    });

    it('does not write through a directory link that existed locally', () => {
        pull('local', arguments_);
        assertLocalLinkBlocks();
    });

    it('moves latest through the pulled directory link on a later pull', async () => {
        // The index compares a link's ctime in whole seconds.
        await sleep(1100);
        execSync(`sudo ln -sfn 2.0 ${JSON.stringify(join(siteDir, 'wordpress', 'plugins', 'managed', 'latest'))}`);
        for (const kind of ['pulled', 'local']) {
            pull(kind, ['--abort']);
            pull(kind, arguments_);
        }
        assertPulledLinksResolve('2.0');
        assertLocalLinkBlocks();
    });
});
