<?php

namespace ImportTests;

use PHPUnit\Framework\TestCase;
use WordPress\Reprint\Server\Utils;

require_once __DIR__ . '/../../packages/reprint-client/bin/reprint-client';

class MergeWpContentTest extends TestCase
{
    private const REMOTE_URL = 'https://source.example/export.php';
    private const ABSPATH = '/srv/htdocs/wordpress/';
    // Plugins and uploads live outside WP_CONTENT_DIR.
    private const DETACHED_LAYOUT = [
        'content_dir' => '/srv/htdocs/wp-content',
        'plugins_dir' => '/srv/plugins',
        'uploads' => ['basedir' => '/srv/uploads'],
    ];

    private string $tempDir;
    private string $stateDir;
    private string $filesystemRoot;
    private string $siteDir;
    private string $remoteStateDir;
    private string $pulledWpContent;
    private string $localWpContent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir() . '/merge-wp-content-' . uniqid('', true);
        $this->stateDir = $this->tempDir . '/state';
        $this->filesystemRoot = $this->tempDir . '/fs-root';
        $this->siteDir = $this->tempDir . '/site';
        $this->remoteStateDir = $this->stateDir . '/remotes/' . md5(self::REMOTE_URL);
        $this->pulledWpContent = $this->filesystemRoot . self::ABSPATH . 'wp-content';
        $this->localWpContent = $this->siteDir . '/wp-content';
        mkdir($this->stateDir, 0755, true);
        mkdir($this->pulledWpContent, 0755, true);
        mkdir($this->localWpContent, 0755, true);
        mkdir($this->remoteStateDir, 0755, true);
        file_put_contents($this->remoteStateDir . '/local_index.jsonl', '');
    }

    protected function tearDown(): void
    {
        $this->recursiveDelete($this->tempDir);
        parent::tearDown();
    }

    public function testEntriesOnlyTheLocalSiteHoldsReachThePulledTree(): void
    {
        $this->writePulled('plugins/from-the-pull/plugin.php', '<?php // pulled');
        $this->writeLocal('plugins/local-only/plugin.php', '<?php // local');
        $this->writeLocal('themes/local-theme/style.css', '/* local */');
        $this->writeLocal('custom-folder/note.txt', 'keep me');

        $this->merge();

        $this->assertFileExists(
            $this->pulledWpContent . '/plugins/local-only/plugin.php',
            'a local-only plugin now lives under the filesystem root, where files-push reads',
        );
        $this->assertFileExists($this->pulledWpContent . '/themes/local-theme/style.css');
        $this->assertFileExists($this->pulledWpContent . '/custom-folder/note.txt');
        $this->assertFileDoesNotExist(
            $this->localWpContent . '/plugins/local-only/plugin.php',
            'and no longer under --from: entries move, they are not copied',
        );
        $this->assertFileExists($this->pulledWpContent . '/plugins/from-the-pull/plugin.php');
    }

    public function testAPluginBothSidesHaveIsNeverMerged(): void
    {
        // A same-name plugin is a whole unit.
        $this->writePulled('plugins/woocommerce/woocommerce.php', 'Version: 9.2');
        $this->writePulled('plugins/woocommerce/includes/class-wc-new.php', 'new');
        $this->writeLocal('plugins/woocommerce/woocommerce.php', 'Version: 8.5');
        $this->writeLocal('plugins/woocommerce/includes/class-wc-legacy.php', 'old');
        $this->writeLocal('plugins/woocommerce/legacy-assets/old.js', 'old');
        $this->writeLocal('plugins/my-dev-plugin/plugin.php', 'mine');

        $this->merge();

        $plugins = $this->pulledWpContent . '/plugins';
        $this->assertFileDoesNotExist(
            $plugins . '/woocommerce/includes/class-wc-legacy.php',
            'a file the pulled version dropped is not carried into it',
        );
        $this->assertFileDoesNotExist(
            $plugins . '/woocommerce/legacy-assets/old.js',
            'nor is a whole directory the pulled version dropped',
        );
        $this->assertFileExists($plugins . '/woocommerce/includes/class-wc-new.php');
        $this->assertSame('Version: 9.2', file_get_contents($plugins . '/woocommerce/woocommerce.php'));
        $this->assertFileExists(
            $plugins . '/my-dev-plugin/plugin.php',
            'a plugin only the local site has still moves whole',
        );
    }

    public function testAThemeBothSidesHaveIsNeverMerged(): void
    {
        $this->writePulled('themes/twentytwentyfive/style.css', 'Version: 1.3');
        $this->writeLocal('themes/twentytwentyfive/style.css', 'Version: 1.0');
        $this->writeLocal('themes/twentytwentyfive/patterns/dropped.php', 'old');
        $this->writeLocal('themes/my-child-theme/style.css', 'mine');

        $this->merge();

        $themes = $this->pulledWpContent . '/themes';
        $this->assertFileDoesNotExist($themes . '/twentytwentyfive/patterns/dropped.php');
        $this->assertSame('Version: 1.3', file_get_contents($themes . '/twentytwentyfive/style.css'));
        $this->assertFileExists($themes . '/my-child-theme/style.css');
    }

    public function testUploadsMergeFileByFile(): void
    {
        $this->writePulled('uploads/2026/01/pulled.jpg', 'pulled');
        $this->writeLocal('uploads/2026/01/local.jpg', 'local');
        $this->writeLocal('uploads/2025/12/older.jpg', 'local');

        $this->merge();

        $uploads = $this->pulledWpContent . '/uploads';
        $this->assertFileExists(
            $uploads . '/2026/01/local.jpg',
            'a local-only file inside a month both sides have is kept',
        );
        $this->assertFileExists($uploads . '/2025/12/older.jpg');
        $this->assertFileExists($uploads . '/2026/01/pulled.jpg');
    }

    public function testAnUnknownDirectoryBothSidesHaveIsLeftToThePull(): void
    {
        $this->writePulled('languages/admin-en_GB.mo', 'pulled');
        $this->writeLocal('languages/plugins/local-only.mo', 'local');
        $this->writeLocal('my-own-folder/keep.txt', 'local');

        $this->merge();

        $this->assertFileDoesNotExist(
            $this->pulledWpContent . '/languages/plugins/local-only.mo',
        );
        $this->assertFileExists($this->pulledWpContent . '/my-own-folder/keep.txt');
    }

    public function testAMovedSymlinkStillResolvesFromItsNewDepth(): void
    {
        $this->writePulled('plugins/from-the-pull/plugin.php', '<?php');
        $this->writeFile($this->siteDir . '/shared-store/local-plugin/plugin.php', '<?php // shared store');
        mkdir($this->localWpContent . '/plugins', 0755, true);
        // The destination parent is at a different depth.
        \LocalLink::create_symlink(
            \LocalLink::native_link_value('../../shared-store/local-plugin', $this->localWpContent . '/plugins/linked-plugin'),
            $this->localWpContent . '/plugins/linked-plugin',
        );

        $this->merge();

        $moved = $this->pulledWpContent . '/plugins/linked-plugin';
        $this->assertTrue(\LocalLink::is_link($moved), 'the entry is still a symlink, not a copy of its target');
        if (DIRECTORY_SEPARATOR === '/') {
            // Windows PHP reads a relative value back as its absolute target.
            $this->assertStringNotContainsString(
                '/',
                substr(readlink($moved), 0, 1),
                'and its value is still relative, because files-push sends it verbatim',
            );
        }
        $this->assertFileExists(
            $moved . '/plugin.php',
            'and it resolves from the deeper parent',
        );
        $this->assertStringContainsString(
            'shared store',
            file_get_contents($moved . '/plugin.php'),
        );
    }

    public function testASymlinkToASiblingStillResolvesAfterBothMove(): void
    {
        // A destination theme makes the merger move each source child.
        $this->writePulled('themes/twentytwentyfive/style.css', '/* pulled */');
        $this->writeLocal('themes/parent-theme/style.css', '/* parent */');
        \LocalLink::create_symlink('parent-theme', $this->localWpContent . '/themes/child-theme');

        $this->merge();

        $moved = $this->pulledWpContent . '/themes/child-theme';
        $this->assertTrue(\LocalLink::is_link($moved));
        $this->assertTrue(
            \LocalLink::has_value($moved, 'parent-theme'),
            'a value pointing inside the merged tree still names the sibling; observed ' . json_encode(@readlink($moved)),
        );
        $this->assertFileExists(
            $moved . '/style.css',
            'so it finds the parent at the parent\'s new home',
        );
    }

    public function testASymlinkToASkippedSiblingResolvesToThePulledCopy(): void
    {
        $this->writePulled('themes/parent-theme/style.css', '/* pulled parent */');
        $this->writeLocal('themes/parent-theme/style.css', '/* local parent */');
        \LocalLink::create_symlink('parent-theme', $this->localWpContent . '/themes/child-theme');

        $this->merge();

        $moved = $this->pulledWpContent . '/themes/child-theme';
        $this->assertTrue(\LocalLink::has_value($moved, 'parent-theme'), 'observed ' . json_encode(@readlink($moved)));
        $this->assertSame(
            '/* pulled parent */',
            file_get_contents($moved . '/style.css'),
        );
    }

    public function testTheExplodedLayoutRoutesEachComponentToItsOwnSource(): void
    {
        // Uploads are detached from wp-content.
        $this->writeFile(
            $this->filesystemRoot . '/srv/htdocs/wp-content/plugins/from-the-pull/plugin.php',
            '<?php',
        );
        $this->writeFile($this->filesystemRoot . '/srv/uploads/2026/01/pulled.jpg', 'pulled');
        $this->writeLocal('plugins/local-only/plugin.php', '<?php // local');
        $this->writeLocal('uploads/2026/02/local.jpg', 'local');
        $this->writeLocal('local-folder/note.txt', 'keep me');

        $this->merge([
            'content_dir' => '/srv/htdocs/wp-content',
            'uploads' => ['basedir' => '/srv/uploads'],
        ]);

        $this->assertFileExists(
            $this->filesystemRoot . '/srv/htdocs/wp-content/plugins/local-only/plugin.php',
            'a local-only plugin lands under the plugins source',
        );
        $this->assertFileExists(
            $this->filesystemRoot . '/srv/uploads/2026/02/local.jpg',
            'a local-only upload lands under the detached uploads source, not under content_dir',
        );
        $this->assertFileExists(
            $this->filesystemRoot . '/srv/htdocs/wp-content/local-folder/note.txt',
            'an entry belonging to no component lands under content_dir',
        );
    }

    public function testARoutedComponentDirectoryIsRenamedIntoAPathThePullNeverWrote(): void
    {
        // A scoped pull can leave a detached destination absent.
        $this->writeFile(
            $this->filesystemRoot . '/var/www/wp-content/plugins/from-the-pull/plugin.php',
            '<?php',
        );
        $this->writeLocal('uploads/2026/02/local.jpg', 'local');
        $inodeBefore = fileinode($this->localWpContent . '/uploads/2026/02/local.jpg');

        $this->merge([
            'content_dir' => '/var/www/wp-content',
            'uploads' => ['basedir' => '/mnt/uploads'],
        ]);

        $moved = $this->filesystemRoot . '/mnt/uploads/2026/02/local.jpg';
        $this->assertFileExists(
            $moved,
            'the whole local uploads tree moves to the directory preflight names',
        );
        $this->assertDirectoryDoesNotExist(
            $this->filesystemRoot . '/var/www/wp-content/uploads',
            'and not to the conventional place inside wp-content',
        );
        $this->assertSame(
            $inodeBefore,
            fileinode($moved),
            'and it was renamed there, not copied file by file into a path rename could not reach',
        );
    }

    public function testASecondRunChangesNothing(): void
    {
        $this->writePulled('plugins/from-the-pull/plugin.php', '<?php');
        $this->writeLocal('plugins/local-only/plugin.php', '<?php // local');

        $this->merge();
        $firstPass = $this->describeTree($this->filesystemRoot);

        $this->merge();

        $this->assertSame(
            $firstPass,
            $this->describeTree($this->filesystemRoot),
            're-running moves nothing further: everything the local site had is already there',
        );
    }

    public function testASecondRunAfterFlatteningIsANoOp(): void
    {
        $this->writePulled('plugins/from-the-pull/plugin.php', '<?php');
        $this->writeLocal('plugins/local-only/plugin.php', '<?php // local');

        $this->merge();

        // flat-docroot replaces wp-content with a symlink into the pulled tree.
        $this->recursiveDelete($this->localWpContent);
        \LocalLink::create_symlink($this->pulledWpContent, $this->localWpContent);
        $beforeSecondRun = $this->describeTree($this->filesystemRoot);

        $this->merge();

        $this->assertSame(
            $beforeSecondRun,
            $this->describeTree($this->filesystemRoot),
            'a symlinked source holds nothing of its own, so nothing moves',
        );
    }

    public function testAMoveThatCannotCompleteLeavesTheLocalSiteUntouched(): void
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $this->markTestSkipped('Directory permissions do not stop root from writing.');
        }
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Windows chmod() sets only the read-only attribute of files.');
        }

        $this->writePulled('plugins/from-the-pull/plugin.php', '<?php');
        $this->writeLocal('plugins/local-only/plugin.php', '<?php // local');
        // Both rename and the copy fallback write to this directory.
        chmod($this->pulledWpContent . '/plugins', 0555);

        try {
            $this->merge();
            $this->fail('the failed move should have stopped the command');
        } catch (\RuntimeException $exception) {
            // Expected.
        } finally {
            chmod($this->pulledWpContent . '/plugins', 0755);
        }

        $this->assertFileExists(
            $this->localWpContent . '/plugins/local-only/plugin.php',
            'the entry that could not move is still where it was',
        );
    }

    public function testACopyThatFailsPartwayLeavesNothingAtTheDestination(): void
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $this->markTestSkipped('File permissions do not stop root from reading.');
        }
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Windows chmod() sets only the read-only attribute of files.');
        }

        $this->writePulled('plugins/from-the-pull/plugin.php', '<?php');
        $this->writeLocal('plugins/local-only/first.php', '<?php // copied');
        $this->writeLocal('plugins/local-only/second.php', '<?php // unreadable');
        $this->writeLocal('plugins/local-only/third.php', '<?php // never reached');
        // Force the copy fallback to encounter an unreadable file.
        chmod($this->localWpContent . '/plugins/local-only/second.php', 0000);
        chmod($this->localWpContent . '/plugins', 0555);

        try {
            $this->merge();
            $this->fail('the failed copy should have stopped the command');
        } catch (\RuntimeException $exception) {
            // Expected.
        } finally {
            chmod($this->localWpContent . '/plugins', 0755);
            chmod($this->localWpContent . '/plugins/local-only/second.php', 0644);
        }

        $plugins = $this->pulledWpContent . '/plugins';
        $this->assertFileDoesNotExist(
            $plugins . '/local-only',
            'a half-copied entry must not sit at the name the next run reads as the pulled copy',
        );
        $this->assertSame(
            [],
            glob($plugins . '/*.reprint-merge-incomplete') ?: [],
            'and the staging path it copied into is cleared',
        );
        $this->assertFileExists(
            $this->localWpContent . '/plugins/local-only/first.php',
            'the original is untouched, so a later run can try again',
        );
    }

    /** Exercise the copy path directly because filesystem boundaries are not portable. */
    public function testTheCopyFallbackKeepsPermissions(): void
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $this->markTestSkipped('The umask a root process runs under is not the point here.');
        }
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Windows chmod() sets only the read-only attribute of files.');
        }

        $this->writeLocal('plugins/local-only/plugin.php', '<?php // local');
        $this->writeLocal('plugins/local-only/bin/run.sh', '#!/bin/sh');
        $this->writeLocal('plugins/local-only/private/secret.key', 'key');
        chmod($this->localWpContent . '/plugins/local-only/bin/run.sh', 0755);
        chmod($this->localWpContent . '/plugins/local-only/private', 0700);

        $copied = $this->pulledWpContent . '/plugins/local-only';
        $this->copyEntry($this->localWpContent . '/plugins/local-only', $copied);

        $this->assertSame('0755', $this->permissionsOf($copied . '/bin/run.sh'));
        $this->assertSame('0700', $this->permissionsOf($copied . '/private'));
        $this->assertSame(
            $this->permissionsOf($this->localWpContent . '/plugins/local-only/plugin.php'),
            $this->permissionsOf($copied . '/plugin.php'),
            'an ordinary file keeps what it had rather than taking the umask',
        );
    }

    /** Exercise the copy fallback directly because filesystem boundaries are not portable. */
    public function testACopiedPluginsLinksIntoItselfReachTheCopy(): void
    {
        $source = $this->localWpContent . '/plugins/local-only';
        $this->writeLocal('plugins/local-only/assets/app.js', 'app');
        foreach (['current' => $source . '/assets', 'app.js' => $source . '/assets/app.js'] as $linkName => $target) {
            $this->assertTrue(
                \LocalLink::create_symlink(\LocalLink::link_value($source, $target), $source . '/' . $linkName),
                "the link {$linkName} could not be created",
            );
        }
        $destination = $this->pulledWpContent . '/plugins/local-only';

        $this->copyEntry($source, $destination);
        // The merge removes the source once the copy is in place.
        \WordPress\Reprint\Server\Utils::remove_without_following_links($source);

        $this->assertTrue(\LocalLink::is_link($destination . '/current'), 'a link to a directory stays a link');
        $this->assertSame(
            'app',
            file_get_contents($destination . '/current/app.js'),
            'and reaches the copied directory, not the removed source',
        );
        $this->assertSame('app', file_get_contents($destination . '/app.js'));
    }

    public function testARelativeFromIsResolvedAgainstTheWorkingDirectory(): void
    {
        $this->writePulled('plugins/from-the-pull/plugin.php', '<?php');
        $this->writeLocal('plugins/local-only/plugin.php', '<?php // local');

        $workingDirectory = getcwd();
        try {
            chdir($this->tempDir);
            $this->merge([], './site/wp-content');
        } finally {
            chdir($workingDirectory);
        }

        $this->assertFileExists(
            $this->pulledWpContent . '/plugins/local-only/plugin.php',
            'a relative --from moves entries just as an absolute one does',
        );
        $this->assertFileDoesNotExist($this->localWpContent . '/plugins/local-only/plugin.php');
    }

    public function testTheCommandRefusesWhileAFilePullIsUnfinished(): void
    {
        $this->writeLocal('plugins/local-only/plugin.php', '<?php // local');
        mkdir($this->remoteStateDir . '/pull', 0755, true);
        file_put_contents($this->remoteStateDir . '/pull/index.wal', '');

        try {
            $this->merge();
            $this->fail('an open files-pull lifecycle should have stopped the command');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('interrupted files-pull', $exception->getMessage());
        }

        $this->assertFileExists(
            $this->localWpContent . '/plugins/local-only/plugin.php',
            'nothing moved: mid-download every unfetched path looks absent',
        );
    }

    public function testTheCommandRefusesWhenNoFilePullHasCompleted(): void
    {
        $this->writeLocal('plugins/local-only/plugin.php', '<?php // local');
        unlink($this->remoteStateDir . '/local_index.jsonl');

        try {
            $this->merge();
            $this->fail('a missing local index should have stopped the command');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('requires a completed file pull', $exception->getMessage());
        }

        $this->assertFileExists($this->localWpContent . '/plugins/local-only/plugin.php');
    }

    public function testTheCommandRefusesAWordPressRootAsFrom(): void
    {
        // The mistake --from invites: naming the site directory. Merging it
        // would move wp-admin, wp-includes and wp-config.php into wp-content.
        $this->writePulled('plugins/from-the-pull/plugin.php', '<?php');
        $this->writeLocal('plugins/local-only/plugin.php', '<?php // local');
        $this->writeFile($this->siteDir . '/wp-load.php', '<?php // wp-load');

        try {
            $this->merge([], $this->siteDir);
            $this->fail('a WordPress root should have been refused');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('is a WordPress root', $exception->getMessage());
        }

        $this->assertFileExists(
            $this->localWpContent . '/plugins/local-only/plugin.php',
            'and nothing moved',
        );
        $this->assertFileDoesNotExist($this->pulledWpContent . '/wp-load.php');
    }

    public function testTheCommandRefusesWhenFromAndTheDestinationOverlap(): void
    {
        $this->writePulled('plugins/from-the-pull/plugin.php', '<?php');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('one holds the other');
        // --from is the destination itself.
        $this->merge([], $this->pulledWpContent);
    }

    public function testARemappedPullMergesIntoTheRemappedWpContent(): void
    {
        // Pulled straight into a site directory: wp-content and the plugins
        // and uploads WordPress keeps outside it all land in <fs-root>/wp-content.
        $remap = [[':wp-content:', ':fs-root:/wp-content']];
        $remappedWpContent = $this->filesystemRoot . '/wp-content';
        $this->writeFile($remappedWpContent . '/plugins/from-the-pull/plugin.php', '<?php');
        $this->writeFile($remappedWpContent . '/uploads/2026/01/pulled.jpg', 'pulled');
        $this->writeLocal('plugins/local-only/plugin.php', '<?php // local');
        $this->writeLocal('uploads/2026/02/local.jpg', 'local');
        $this->writeLocal('local-folder/note.txt', 'keep me');

        $this->merge(self::DETACHED_LAYOUT, null, $remap, $remap);

        $this->assertFileExists(
            $remappedWpContent . '/plugins/local-only/plugin.php',
            'a local-only plugin lands where the remap put the detached plugins directory',
        );
        $this->assertFileExists(
            $remappedWpContent . '/uploads/2026/02/local.jpg',
            'a local-only upload lands where the remap put the detached uploads directory',
        );
        $this->assertFileExists($remappedWpContent . '/local-folder/note.txt');
        foreach (['/srv/htdocs/wp-content', '/srv/plugins', '/srv/uploads'] as $unremappedPath) {
            $this->assertDirectoryDoesNotExist(
                $this->filesystemRoot . $unremappedPath,
                'nothing lands at the unremapped source paths',
            );
        }
    }

    public function testTheCommandRefusesRemapRulesThatDifferFromThePull(): void
    {
        $this->writeLocal('plugins/local-only/plugin.php', '<?php // local');

        try {
            $this->merge(
                self::DETACHED_LAYOUT,
                null,
                [[':wp-content:', ':fs-root:/elsewhere/wp-content']],
                [[':wp-content:', ':fs-root:/wp-content']],
            );
            $this->fail('different --remap rules should have stopped the command');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('differ from the ones the completed files-pull used', $exception->getMessage());
            // Windows realpath() returns backslashes; remap targets use forward slashes.
            $resolvedFilesystemRoot = Utils::normalize_path(realpath($this->filesystemRoot), Utils::native_path_format());
            $this->assertStringContainsString(
                '/srv/htdocs/wp-content -> ' . $resolvedFilesystemRoot . '/elsewhere/wp-content,',
                $exception->getMessage(),
                'the error names the rules it received',
            );
        }

        $this->assertFileExists($this->localWpContent . '/plugins/local-only/plugin.php', 'and nothing moved');
        $this->assertDirectoryDoesNotExist($this->filesystemRoot . '/elsewhere');
    }

    public function testTheCommandRefusesAMissingRemapAfterARemappedPull(): void
    {
        $this->writeLocal('plugins/local-only/plugin.php', '<?php // local');

        try {
            $this->merge(self::DETACHED_LAYOUT, null, [], [[':wp-content:', ':fs-root:/wp-content']]);
            $this->fail('a missing --remap should have stopped the command');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('but received none', $exception->getMessage());
        }

        $this->assertFileExists($this->localWpContent . '/plugins/local-only/plugin.php');
        $this->assertDirectoryDoesNotExist($this->filesystemRoot . '/srv/plugins');
    }

    public function testTheCommandRefusesARemapAfterAPullWithoutOne(): void
    {
        $this->writeLocal('plugins/local-only/plugin.php', '<?php // local');

        try {
            $this->merge(self::DETACHED_LAYOUT, null, [[':wp-content:', ':fs-root:/wp-content']], []);
            $this->fail('a --remap the pull never used should have stopped the command');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('the completed files-pull used no --remap rules', $exception->getMessage());
        }

        $this->assertFileExists($this->localWpContent . '/plugins/local-only/plugin.php');
        $this->assertDirectoryDoesNotExist($this->filesystemRoot . '/wp-content');
    }

    public function testTheCommandRefusesARemapItCannotCheckAgainstAnOlderPull(): void
    {
        $this->writeLocal('plugins/local-only/plugin.php', '<?php // local');

        try {
            $this->merge(self::DETACHED_LAYOUT, null, [[':wp-content:', ':fs-root:/wp-content']]);
            $this->fail('a --remap with no recorded pull rules should have stopped the command');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('that pull recorded no remap rules', $exception->getMessage());
        }

        $this->assertFileExists($this->localWpContent . '/plugins/local-only/plugin.php');
    }

    public function testTheOverlapGuardChecksTheRemappedDestinations(): void
    {
        $remap = [[':wp-content:', ':fs-root:/wp-content']];

        // Inside the remapped wp-content, but clear of every unremapped path.
        $from = $this->filesystemRoot . '/wp-content/wp-content-before-pull';
        mkdir($from, 0755, true);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('one holds the other');
        $this->merge(self::DETACHED_LAYOUT, $from, $remap, $remap);
    }

    private function copyEntry(string $sourceEntry, string $destinationEntry): void
    {
        $merger = new \WpContentMerger(
            $this->localWpContent,
            $this->pulledWpContent,
            [],
            function (string $line): void {}
        );
        $copyEntry = new \ReflectionMethod($merger, 'copy_entry');
        $copyEntry->invoke($merger, $sourceEntry, $destinationEntry);
    }

    /**
     * @param array<int,array{0:string,1:string}>      $remap     --remap pairs passed to merge-wp-content.
     * @param array<int,array{0:string,1:string}>|null $pullRemap --remap pairs the completed files-pull
     *                                                            used, or null for state written before
     *                                                            remap tracking.
     */
    private function merge(array $pathsUrls = [], ?string $from = null, array $remap = [], ?array $pullRemap = null): void
    {
        $this->writeState([
            'preflight' => [
                'data' => [
                    'database' => [
                        'wp' => [
                            'table_prefix' => 'wp_',
                            'paths_urls' => array_merge(
                                ['abspath' => self::ABSPATH],
                                $pathsUrls,
                            ),
                        ],
                    ],
                ],
            ],
        ]);

        if ($pullRemap !== null) {
            // files-pull records its rules' fingerprint on this call.
            $pullClient = $this->makeClient();
            $this->loadClientState($pullClient);
            $pullClient->prepare_files_pull_options(['remap' => $pullRemap]);
        }

        $client = $this->makeClient();
        $this->loadClientState($client);
        $client->run_merge_wp_content(['from' => $from ?? $this->localWpContent, 'remap' => $remap]);
    }

    private function writePulled(string $relative, string $contents): void
    {
        $this->writeFile($this->pulledWpContent . '/' . $relative, $contents);
    }

    private function writeLocal(string $relative, string $contents): void
    {
        $this->writeFile($this->localWpContent . '/' . $relative, $contents);
    }

    private function writeFile(string $path, string $contents): void
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }
        file_put_contents($path, $contents);
    }

    private function permissionsOf(string $path): string
    {
        clearstatcache(true, $path);
        return substr(sprintf('%o', fileperms($path)), -4);
    }

    /** @return string[] */
    private function describeTree(string $dir): array
    {
        $described = [];
        $stack = [$dir];
        while ($stack !== []) {
            $current = array_pop($stack);
            foreach (scandir($current) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $path = $current . '/' . $entry;
                $relative = substr($path, strlen($dir));
                if (\LocalLink::is_link($path)) {
                    $described[] = 'link ' . $relative . ' -> ' . readlink($path);
                    continue;
                }
                if (is_dir($path)) {
                    $described[] = 'dir  ' . $relative;
                    $stack[] = $path;
                    continue;
                }
                $described[] = 'file ' . $relative . ' ' . md5_file($path);
            }
        }
        sort($described);
        return $described;
    }

    private function writeState(array $state): void
    {
        \write_current_pull_state($this->makeClient(), $state);
    }

    private function makeClient(): \ImportClient
    {
        return new \ImportClient(
            self::REMOTE_URL,
            $this->stateDir,
            $this->filesystemRoot,
        );
    }

    private function loadClientState(\ImportClient $client): void
    {
        $reflection = new \ReflectionClass($client);
        $method = $reflection->getMethod('load_state');
        $property = $reflection->getProperty('state');
        $property->setValue($client, $method->invoke($client));
    }

    private function recursiveDelete(string $dir): void
    {
        if (!is_dir($dir) || \LocalLink::is_link($dir)) {
            if (\LocalLink::is_link($dir)) {
                \WordPress\Reprint\Server\Utils::remove_symlink($dir);
            }
            return;
        }
        foreach (scandir($dir) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (\LocalLink::is_link($path)) {
                \WordPress\Reprint\Server\Utils::remove_symlink($path);
                continue;
            }
            if (is_file($path)) {
                unlink($path);
                continue;
            }
            if (is_dir($path)) {
                @chmod($path, 0755);
                $this->recursiveDelete($path);
            }
        }
        rmdir($dir);
    }
}
