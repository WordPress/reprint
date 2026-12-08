<?php

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Shared importer test namespace.
// phpcs:disable Generic.Classes.OpeningBraceSameLine.BraceOnNewLine -- Match importer test style.
namespace ImportTests;

use LocalLink;
use PHPUnit\Framework\TestCase;
use WordPress\Reprint\Server\Utils;

require_once __DIR__ . '/../../packages/reprint-client/src/import.php';

/** Local links resolve from their own directory on every client OS. */
final class LocalLinkTest extends TestCase
{
    private string $root;

    /** @var string Working directory before the test changed it. */
    private string $working_directory;

    protected function setUp(): void
    {
        $this->working_directory = getcwd();
        $this->root = sys_get_temp_dir() . '/local-link-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/files/wordpress/plugins/akismet/latest', 0700, true);
        mkdir($this->root . '/files/wp-content/plugins', 0700, true);
        mkdir($this->root . '/elsewhere', 0700);
        file_put_contents($this->root . '/files/wordpress/plugins/akismet/latest/akismet.php', 'akismet');
        $this->root = Utils::realpath_with_missing_tail($this->root);
        if (!$this->can_create_symlinks()) {
            $this->markTestSkipped('This account cannot create symlinks.');
        }
        // PHP once checked relative targets from here rather than from the link.
        chdir($this->root . '/elsewhere');
    }

    protected function tearDown(): void
    {
        chdir($this->working_directory);
        if (isset($this->root)) {
            $this->remove_tree($this->root);
        }
    }

    public function testADirectoryLinkResolvesFromAnotherWorkingDirectory(): void
    {
        $link_path = $this->root . '/files/wp-content/plugins/akismet';
        $link_value = LocalLink::link_value(dirname($link_path), $this->root . '/files/wordpress/plugins/akismet/latest');

        $this->assertTrue(LocalLink::create_symlink($link_value, $link_path));

        $this->assertTrue(LocalLink::is_link($link_path));
        $this->assertSame('akismet', file_get_contents($link_path . '/akismet.php'));
        $this->assertSame($this->root . '/elsewhere', Utils::normalize_path(getcwd(), Utils::native_path_format()), 'the working directory is restored');
        $this->assertTrue(LocalLink::has_value($link_path, $link_value));
        $this->assertFalse(LocalLink::has_value($link_path, LocalLink::link_value(dirname($link_path), $this->root . '/elsewhere')));
    }

    public function testAFileLinkResolvesFromAnotherWorkingDirectory(): void
    {
        $link_path = $this->root . '/files/wp-content/akismet.php';
        $link_value = LocalLink::link_value(dirname($link_path), $this->root . '/files/wordpress/plugins/akismet/latest/akismet.php');

        $this->assertTrue(LocalLink::create_symlink($link_value, $link_path));

        $this->assertSame('akismet', file_get_contents($link_path));
        $this->assertTrue(LocalLink::has_value($link_path, $link_value));
    }

    /** A Unix source sends forward slashes; the local value must still resolve. */
    public function testASourceLinkValueResolvesOnThisFilesystem(): void
    {
        $link_path = $this->root . '/files/wp-content/plugins/akismet';
        $link_value = LocalLink::native_link_value('../../wordpress/plugins/akismet/latest', $link_path);

        $this->assertTrue(LocalLink::create_symlink($link_value, $link_path));

        $this->assertSame('akismet', file_get_contents($link_path . '/akismet.php'));
        $this->assertTrue(LocalLink::has_value($link_path, $link_value));
    }

    public function testRemovingADirectoryLinkKeepsItsTarget(): void
    {
        $link_path = $this->root . '/files/wp-content/plugins/akismet';
        $link_value = LocalLink::native_link_value('../../wordpress/plugins/akismet/latest', $link_path);
        $this->assertTrue(LocalLink::create_symlink($link_value, $link_path));

        $this->assertTrue(Utils::remove_symlink($link_path));

        $this->assertFalse(LocalLink::is_link($link_path));
        $this->assertFileDoesNotExist($link_path);
        $this->assertFileExists($this->root . '/files/wordpress/plugins/akismet/latest/akismet.php');
    }

    /**
     * Records the Windows behavior LocalLink works around.
     *
     * A forward-slash relative value is stored verbatim and does not resolve,
     * and readlink() reports the resolved target instead of a relative value.
     */
    public function testWindowsLinkBehaviorThatLocalLinkWorksAround(): void
    {
        if (Utils::native_path_format() !== 'windows') {
            $this->markTestSkipped('Windows link behavior.');
        }
        chdir($this->root . '/files/wp-content/plugins');
        if (!@symlink('../../wordpress/plugins/akismet/latest', 'forward')) {
            $this->markTestSkipped('PHP cannot create symlinks for this account.');
        }
        $this->assertTrue(symlink('..\\..\\wordpress\\plugins\\akismet\\latest', 'backward'));

        $this->assertFileDoesNotExist($this->root . '/files/wp-content/plugins/forward/akismet.php');
        $this->assertFileExists($this->root . '/files/wp-content/plugins/backward/akismet.php');
        $this->assertSame(
            realpath($this->root . '/files/wordpress/plugins/akismet/latest'),
            readlink($this->root . '/files/wp-content/plugins/backward')
        );
    }

    /** flat-docroot reaches a pulled plugin link through its relative wp-content link. */
    public function testALinkReachedThroughARelativeLinkResolves(): void
    {
        mkdir($this->root . '/site');
        $site_link_path = $this->root . '/site/wp-content';
        $this->assertTrue(LocalLink::create_symlink(LocalLink::native_link_value('../files/wp-content', $site_link_path), $site_link_path));
        $plugin_link_path = $this->root . '/files/wp-content/plugins/akismet';
        $this->assertTrue(LocalLink::create_symlink(LocalLink::native_link_value('../../wordpress/plugins/akismet/latest', $plugin_link_path), $plugin_link_path));

        $this->assertSame('akismet', file_get_contents($this->root . '/site/wp-content/plugins/akismet/akismet.php'));
    }

    /** An account without the symlink privilege gets a junction for a directory. */
    public function testAJunctionStandsInForADirectorySymlink(): void
    {
        if (Utils::native_path_format() !== 'windows') {
            $this->markTestSkipped('Junctions are a Windows substitute.');
        }
        $target_path = $this->root . '/files/wordpress/plugins/akismet/latest';
        $link_path = $this->root . '/files/wp-content/plugins/akismet';
        $link_value = LocalLink::link_value(dirname($link_path), $target_path);

        $this->assertTrue($this->create_substitute($link_value, $link_path));

        $this->assertFalse(is_link($link_path), 'PHP does not report a junction as a link');
        $this->assertTrue(LocalLink::is_link($link_path));
        $this->assertTrue(LocalLink::has_value($link_path, $link_value));
        $this->assertSame('akismet', file_get_contents($link_path . '/akismet.php'));
        Utils::remove_without_following_links($link_path);
        $this->assertFalse(LocalLink::is_link($link_path));
        $this->assertFileDoesNotExist($link_path);
        $this->assertSame('akismet', file_get_contents($target_path . '/akismet.php'), 'removing the junction keeps its target');
    }

    /** An account without the symlink privilege gets a copy of a file. */
    public function testACopyStandsInForAFileSymlink(): void
    {
        if (Utils::native_path_format() !== 'windows') {
            $this->markTestSkipped('Copies are a Windows substitute.');
        }
        $target_path = $this->root . '/files/wordpress/plugins/akismet/latest/akismet.php';
        $link_path = $this->root . '/files/wp-content/akismet.php';
        $link_value = LocalLink::link_value(dirname($link_path), $target_path);

        $this->assertTrue($this->create_substitute($link_value, $link_path));

        $this->assertSame('akismet', file_get_contents($link_path));
        $this->assertTrue(LocalLink::has_value($link_path, $link_value));
        $this->assertFalse(LocalLink::has_value($link_path, LocalLink::link_value(dirname($link_path), $this->root . '/elsewhere')));
        file_put_contents($link_path, 'changed');
        $this->assertSame('akismet', file_get_contents($target_path), 'writing the stand-in leaves the target alone');
        $this->assertFalse(LocalLink::has_value($link_path, $link_value));
        Utils::remove_without_following_links($link_path);
        $this->assertFileDoesNotExist($link_path);
    }

    /**
     * WP Cloud's plugin link reaches its version directory through two more links.
     *
     * `wp-content/plugins/jetpack -> ../../srv/wordpress/plugins/jetpack/latest`,
     * `srv/wordpress -> ../wordpress`, and `latest -> 16.5-beta`.
     */
    public function testFinalDirectoryFollowsEveryLinkInAChain(): void
    {
        $plugin_link_path = $this->create_wp_cloud_plugin_chain();

        $this->assertSame(
            $this->root . '/files/wordpress/plugins/jetpack/16.5-beta',
            LocalLink::final_directory($plugin_link_path)
        );
        $this->assertSame(
            $this->root . '/files/wordpress/plugins/jetpack/16.5-beta',
            LocalLink::final_directory($this->root . '/files/srv/wordpress/plugins/jetpack/latest')
        );
    }

    /** The pull refuses such a link because the directory it reaches is outside the filesystem root. */
    public function testFinalDirectoryOfAChainThatLeavesTheFilesystemRootIsOutsideIt(): void
    {
        mkdir($this->root . '/elsewhere/wordpress/plugins/jetpack/16.5-beta', 0700, true);
        mkdir($this->root . '/files/srv', 0700);
        $this->assertTrue(LocalLink::create_symlink(LocalLink::native_link_value('../../elsewhere/wordpress', $this->root . '/files/srv/wordpress'), $this->root . '/files/srv/wordpress'));

        // The path a plugin link's value would name.
        $final_directory = LocalLink::final_directory($this->root . '/files/srv/wordpress/plugins/jetpack/16.5-beta');

        $this->assertSame($this->root . '/elsewhere/wordpress/plugins/jetpack/16.5-beta', $final_directory);
        $this->assertFalse(Utils::path_is_same_as_or_descendant_of($final_directory, $this->root . '/files'));
    }

    /** A link in the chain that has not been created yet leaves nothing to point a junction at. */
    public function testFinalDirectoryOfAnIncompleteChainIsNull(): void
    {
        $this->create_wp_cloud_plugin_chain();
        Utils::remove_symlink($this->root . '/files/wordpress/plugins/jetpack/latest');

        // The path the plugin link's value names.
        $this->assertNull(LocalLink::final_directory($this->root . '/files/srv/wordpress/plugins/jetpack/latest'));
        $this->assertNull(LocalLink::final_directory($this->root . '/files/wp-content/plugins/missing'));
        $this->assertNull(
            LocalLink::final_directory($this->root . '/files/wordpress/plugins/akismet/latest/akismet.php'),
            'A file is not a directory a junction can point at.'
        );
    }

    /** A later pull moves `latest` to a new version; the chain then leads there. */
    public function testFinalDirectoryFollowsALinkThatMovedInTheMiddleOfTheChain(): void
    {
        $this->create_wp_cloud_plugin_chain();
        mkdir($this->root . '/files/wordpress/plugins/jetpack/16.6');
        $latest_path = $this->root . '/files/wordpress/plugins/jetpack/latest';
        Utils::remove_symlink($latest_path);
        $this->assertTrue(LocalLink::create_symlink(LocalLink::native_link_value('16.6', $latest_path), $latest_path));
        clearstatcache(true);

        // The path the plugin link's value names. A junction made before the
        // move still points at 16.5-beta; the pull repoints it.
        $this->assertSame(
            $this->root . '/files/wordpress/plugins/jetpack/16.6',
            LocalLink::final_directory($this->root . '/files/srv/wordpress/plugins/jetpack/latest')
        );
    }

    /**
     * The junction for the plugin points straight at the version directory,
     * so realpath() of the plugin folder is that directory. Every link in the
     * chain is a junction, as for an account without the symlink privilege.
     */
    public function testAJunctionThroughAChainPointsAtTheFinalDirectory(): void
    {
        if (Utils::native_path_format() !== 'windows') {
            $this->markTestSkipped('Junctions are a Windows substitute.');
        }
        $plugin_link_path = $this->create_wp_cloud_plugin_chain(true);
        $version_directory = $this->root . '/files/wordpress/plugins/jetpack/16.5-beta';

        $this->assertTrue(LocalLink::is_junction($plugin_link_path));
        $this->assertSame(realpath($version_directory), realpath(readlink($plugin_link_path)));
        $this->assertSame(realpath($version_directory), realpath($plugin_link_path));
        $this->assertSame('jetpack', file_get_contents($plugin_link_path . '/jetpack.php'));
        $plugin_link_value = LocalLink::native_link_value('../../srv/wordpress/plugins/jetpack/latest', $plugin_link_path);
        $this->assertTrue(LocalLink::has_value($plugin_link_path, $plugin_link_value), 'A junction matches the value whose chain leads to its directory.');
        $this->assertFalse(LocalLink::has_value($plugin_link_path, LocalLink::link_value(dirname($plugin_link_path), $this->root . '/elsewhere')));
    }

    /**
     * After `latest` moves, the plugin junction no longer has the value whose
     * chain now leads to the new version, so a pull repoints it.
     */
    public function testAJunctionNoLongerMatchesAfterItsChainMoves(): void
    {
        if (Utils::native_path_format() !== 'windows') {
            $this->markTestSkipped('Junctions are a Windows substitute.');
        }
        $plugin_link_path = $this->create_wp_cloud_plugin_chain(true);
        $plugin_link_value = LocalLink::native_link_value('../../srv/wordpress/plugins/jetpack/latest', $plugin_link_path);
        mkdir($this->root . '/files/wordpress/plugins/jetpack/16.6');
        $latest_path = $this->root . '/files/wordpress/plugins/jetpack/latest';
        Utils::remove_symlink($latest_path);
        $this->assertTrue($this->create_substitute(LocalLink::native_link_value('16.6', $latest_path), $latest_path));
        clearstatcache(true);

        $this->assertFalse(LocalLink::has_value($plugin_link_path, $plugin_link_value));
        $this->assertTrue(LocalLink::has_value($latest_path, LocalLink::native_link_value('16.6', $latest_path)));
    }

    /**
     * Builds WP Cloud's chain of links to a plugin version directory.
     *
     * @param bool $as_junctions Whether to create each link as the junction an account without the symlink privilege gets.
     * @return string Local path of the plugin link.
     */
    private function create_wp_cloud_plugin_chain(bool $as_junctions = false): string
    {
        $versions = $this->root . '/files/wordpress/plugins/jetpack';
        mkdir($versions . '/16.5-beta', 0700, true);
        file_put_contents($versions . '/16.5-beta/jetpack.php', 'jetpack');
        mkdir($this->root . '/files/srv', 0700);
        $links = [
            [$this->root . '/files/srv/wordpress', '../wordpress'],
            [$this->root . '/files/srv/wordpress/plugins/jetpack/latest', '16.5-beta'],
            [$this->root . '/files/wp-content/plugins/jetpack', '../../srv/wordpress/plugins/jetpack/latest'],
        ];
        foreach ($links as [$link_path, $source_link_value]) {
            $link_value = LocalLink::native_link_value($source_link_value, $link_path);
            $this->assertTrue(
                $as_junctions ? $this->create_substitute($link_value, $link_path) : LocalLink::create_symlink($link_value, $link_path),
                "Could not create {$link_path}"
            );
        }
        return $this->root . '/files/wp-content/plugins/jetpack';
    }

    /** Calls the substitute directly, so an administrator account covers it too. */
    private function create_substitute(string $link_value, string $link_path): bool
    {
        return ( new \ReflectionMethod(LocalLink::class, 'create_symlink_substitute') )->invoke(null, $link_value, $link_path);
    }

    private function can_create_symlinks(): bool
    {
        $probe = $this->root . '/elsewhere/probe';
        if (!LocalLink::create_symlink($this->root . '/files', $probe)) {
            return false;
        }
        Utils::remove_symlink($probe);
        return true;
    }

    private function remove_tree(string $path): void
    {
        if (LocalLink::is_link($path)) {
            Utils::remove_symlink($path);
            return;
        }
        if (!is_dir($path)) {
            @unlink($path);
            return;
        }
        foreach (array_diff(scandir($path), ['.', '..']) as $entry) {
            $this->remove_tree($path . '/' . $entry);
        }
        rmdir($path);
    }
}
