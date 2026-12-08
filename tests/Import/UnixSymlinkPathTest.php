<?php

declare(strict_types=1);

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Existing importer test namespace.
// phpcs:disable WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Quote fixture paths in the real exporter router.
namespace ImportTests;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../packages/reprint-client/src/import.php';

/** Pull Unix links over the real HTTP API without treating their names as Windows paths. */
final class UnixSymlinkPathTest extends TestCase {

    private string $root;
    private string $source;
    private string $url;

    /** @var resource|null Local exporter process. */
    private $server;

    /** Start a real exporter for an isolated Unix source tree. */
    protected function setUp(): void
    {
        if (PHP_OS === 'WINNT') {
            $this->markTestSkipped('These fixtures use literal Unix backslash names.');
        }
        $this->root = sys_get_temp_dir() . '/unix-link-path-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/source', 0700, true);
        $this->root = realpath($this->root);
        $this->source = $this->root . '/source';
        $repository = dirname(__DIR__, 2);
        $router = $this->root . '/router.php';
        file_put_contents($router, '<?php require ' . var_export($repository . '/vendor/autoload.php', true)
            . '; require ' . var_export($repository . '/packages/reprint-server/src/export.php', true)
            . '; (new WordPress\\Reprint\\Server\\HTTPServer())->handle_request();');
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($listener);
        $address = stream_socket_get_name($listener, false);
        fclose($listener);
        $this->server = proc_open([PHP_BINARY, '-S', $address, $router], [
            0 => ['pipe', 'r'], 1 => ['file', $this->root . '/server.log', 'a'], 2 => ['file', $this->root . '/server.log', 'a'],
        ], $pipes);
        $this->assertIsResource($this->server);
        fclose($pipes[0]);
        for ($attempt = 0; $attempt < 100; ++$attempt) {
            $connection = @stream_socket_client('tcp://' . $address, $code, $message, 0.1);
            if ($connection) {
                fclose($connection);
                $this->url = 'http://' . $address . '/';
                return;
            }
            usleep(20000);
        }
        $this->fail(file_get_contents($this->root . '/server.log'));
    }

    /** Release the listener and remove only this test's files, without following links. */
    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        if (isset($this->root)) {
            $this->remove_tree($this->root);
        }
    }

    /**
     * Both directory and file links must follow a remapped target on first and later pulls.
     *
     * @dataProvider relative_targets
     * @param string $target Relative link target on the Unix source.
     * @param bool $directory Whether the link points at a directory rather than a file.
     */
    public function testRemappedRelativeTargetsKeepTheirUnixNames(string $target, bool $directory): void
    {
        $target_path = $this->source . '/' . ( str_starts_with($target, './') ? substr($target, 2) : $target );
        $source_file = $target_path . ( $directory ? '/image.txt' : '' );
        if (!is_dir(dirname($source_file))) {
            mkdir(dirname($source_file), 0700, true);
        }
        file_put_contents($source_file, 'first image');
        symlink($target, $this->source . '/gallery');
        $this->assertSame('first image', file_get_contents($this->source . '/gallery' . ( $directory ? '/image.txt' : '' )));

        $arguments = ['--include=' . $this->source, '--remap', $this->source, ':fs-root:/site',
            '--remap', $target_path, ':fs-root:/media'];
        foreach (['first image', 'updated image with more bytes'] as $contents) {
            file_put_contents($source_file, $contents);
            if ($contents !== 'first image') {
                $this->pull_files(array_merge($arguments, ['--abort']));
            }
            $this->pull_files($arguments);
            $local_link = $this->root . '/files/site/gallery';
            $this->assertSame($contents, file_get_contents($this->root . '/files/media' . ( $directory ? '/image.txt' : '' )));
            $this->assertTrue(is_link($local_link));
            $this->assertSame('../media', readlink($local_link), 'The copied link must follow the remapped target.');
            $this->assertSame($contents, file_get_contents($local_link . ( $directory ? '/image.txt' : '' )));
        }
    }

    /**
     * A relative link moved by a remap must still reach its target's mapped location.
     *
     * WP Cloud links wp-content/plugins/akismet to ../../../wordpress/plugins/akismet/latest.
     * Remapping wp-content to the filesystem root's wp-content moves the link but not
     * /srv/wordpress, which stays at its remote path below the filesystem root. The link
     * value must change on the first pull, stay the same on an unchanged delta pull, and
     * follow a later change of the remote target.
     *
     * @dataProvider remapped_link_target_modes
     * @param string[] $mode_arguments How the pull treats the link's target.
     * @param bool $target_downloaded Whether the target's files arrive with the pull.
     */
    public function testRelativeLinkLeavingARemappedDirectoryReachesTheMappedTarget(array $mode_arguments, bool $target_downloaded): void
    {
        $document_root = $this->source . '/srv/htdocs';
        $plugin_versions = $this->source . '/srv/wordpress/plugins/akismet';
        mkdir($document_root . '/wp-content/plugins', 0700, true);
        file_put_contents($document_root . '/index.php', '<?php // Site');
        foreach (['5.3', '5.4'] as $version) {
            mkdir($plugin_versions . '/' . $version, 0700, true);
            file_put_contents($plugin_versions . '/' . $version . '/akismet.php', 'Akismet ' . $version);
        }
        $remote_link = $document_root . '/wp-content/plugins/akismet';
        symlink('../../../wordpress/plugins/akismet/5.3', $remote_link);
        $this->assertSame('Akismet 5.3', file_get_contents($remote_link . '/akismet.php'));

        $arguments = array_merge(['--include=' . $document_root,
            '--remap', $document_root . '/wp-content', ':fs-root:/wp-content'], $mode_arguments);
        $local_link = $this->root . '/files/wp-content/plugins/akismet';
        $local_target_prefix = '../../' . ltrim($this->source, '/') . '/srv/wordpress/plugins/akismet/';

        $this->pull_files($arguments);
        $this->assertTrue(is_link($local_link), file_get_contents($this->root . '/state/audit.log'));
        $this->assertSame($local_target_prefix . '5.3', readlink($local_link));
        $this->assertSame('<?php // Site', file_get_contents($this->root . '/files' . $document_root . '/index.php'));
        if ($target_downloaded) {
            $this->assertSame('Akismet 5.3', file_get_contents($local_link . '/akismet.php'));
        }

        $this->pull_files(array_merge($arguments, ['--abort']));
        $this->pull_files($arguments);
        $this->assertSame($local_target_prefix . '5.3', readlink($local_link), 'A delta pull must write the same link value.');

        // The index compares a link's ctime in whole seconds.
        sleep(1);
        unlink($remote_link);
        symlink('../../../wordpress/plugins/akismet/5.4', $remote_link);
        $this->pull_files(array_merge($arguments, ['--abort']));
        $this->pull_files($arguments);
        $this->assertSame($local_target_prefix . '5.4', readlink($local_link));
        if ($target_downloaded) {
            $this->assertSame('Akismet 5.4', file_get_contents($local_link . '/akismet.php'));
        }
    }

    /** @return array[] Pull arguments for the link's target and whether its files arrive. */
    public static function remapped_link_target_modes(): array
    {
        return [
            'followed target' => [[], true],
            'target not followed' => [['--no-follow-symlinks'], false],
        ];
    }

    /** A relative link outside a remapped directory must reach a target which moved with it. */
    public function testRelativeLinkIntoARemappedDirectoryReachesTheMappedTarget(): void
    {
        $document_root = $this->source . '/srv/htdocs';
        mkdir($document_root . '/wp-content/uploads', 0700, true);
        file_put_contents($document_root . '/wp-content/uploads/image.txt', 'image');
        symlink('wp-content/uploads', $document_root . '/media');

        $this->pull_files(['--no-follow-symlinks', '--include=' . $document_root,
            '--remap', $document_root . '/wp-content', ':fs-root:/wp-content']);

        $local_link = $this->root . '/files' . $document_root . '/media';
        $depth = substr_count(trim($document_root, '/'), '/') + 1;
        $this->assertSame(str_repeat('../', $depth) . 'wp-content/uploads', readlink($local_link));
        $this->assertSame('image', file_get_contents($local_link . '/image.txt'));
    }

    /** A relative link whose target moves with it keeps the value the source sent. */
    public function testRelativeLinkWithinOneRemappedDirectoryKeepsItsValue(): void
    {
        $document_root = $this->source . '/srv/htdocs';
        mkdir($document_root . '/wp-content/plugins/real', 0700, true);
        file_put_contents($document_root . '/wp-content/plugins/real/plugin.php', 'plugin');
        symlink('./real/../real', $document_root . '/wp-content/plugins/alias');

        $this->pull_files(['--no-follow-symlinks', '--include=' . $document_root,
            '--remap', $document_root . '/wp-content', ':fs-root:/wp-content']);

        $local_link = $this->root . '/files/wp-content/plugins/alias';
        $this->assertSame('./real/../real', readlink($local_link));
        $this->assertSame('plugin', file_get_contents($local_link . '/plugin.php'));
    }

    /** A relative link under one rule reaches a target under a deeper rule. */
    public function testRelativeLinkBetweenNestedRemapRulesReachesTheMappedTarget(): void
    {
        $document_root = $this->source . '/srv/htdocs';
        mkdir($document_root . '/wp-content/uploads/2025', 0700, true);
        mkdir($document_root . '/wp-content/plugins', 0700, true);
        file_put_contents($document_root . '/wp-content/uploads/2025/image.txt', 'image');
        symlink('../uploads/2025', $document_root . '/wp-content/plugins/gallery');

        $this->pull_files(['--no-follow-symlinks', '--include=' . $document_root,
            '--remap', $document_root, ':fs-root:/site',
            '--remap', $document_root . '/wp-content/uploads', ':fs-root:/media']);

        $local_link = $this->root . '/files/site/wp-content/plugins/gallery';
        $this->assertSame('../../../media/2025', readlink($local_link));
        $this->assertSame('image', file_get_contents($local_link . '/image.txt'));
    }

    /**
     * An intermediate link whose relative value crosses a rule still reaches its mapped target.
     *
     * Its target is followed and indexed, so this guards the followed-target
     * rewrite that the --remap rewrite shares a code path with.
     */
    public function testIntermediateLinkCrossingARemapRuleReachesTheMappedTarget(): void
    {
        $document_root = $this->source . '/srv/htdocs';
        mkdir($document_root . '/wp-content/plugins', 0700, true);
        mkdir($this->root . '/versions/akismet/5.3', 0700, true);
        mkdir($this->root . '/shared/akismet', 0700, true);
        file_put_contents($this->root . '/versions/akismet/5.3/akismet.php', 'Akismet 5.3');
        symlink('../../versions/akismet/5.3', $this->root . '/shared/akismet/latest');
        symlink($this->root . '/shared/akismet/latest', $document_root . '/wp-content/plugins/akismet');

        $this->pull_files(['--include=' . $document_root, '--remap', $document_root, ':fs-root:/site',
            '--remap', $this->root . '/shared', ':fs-root:/shared']);

        $local_intermediate_link = $this->root . '/files/shared/akismet/latest';
        $this->assertTrue(is_link($local_intermediate_link), file_get_contents($this->root . '/state/audit.log'));
        $this->assertSame('../../' . ltrim($this->root, '/') . '/versions/akismet/5.3', readlink($local_intermediate_link));
        $this->assertSame('Akismet 5.3', file_get_contents($this->root . '/files/site/wp-content/plugins/akismet/akismet.php'));
    }

    /**
     * A rule that places a link's target at the link's own path must not turn the link into a loop.
     *
     * Remapping the shared plugin copy into the plugin slot puts its files
     * where the link would go. A link pointing at itself would make every
     * later file write in that directory fail.
     *
     * @dataProvider remapped_link_target_modes
     * @param string[] $mode_arguments How the pull treats the link's target.
     */
    public function testRemapOntoTheLinkPathDoesNotCreateALinkLoop(array $mode_arguments): void
    {
        $document_root = $this->source . '/srv/htdocs';
        $shared_plugin = $this->source . '/srv/wordpress/plugins/akismet/5.3';
        mkdir($document_root . '/wp-content/plugins', 0700, true);
        mkdir($shared_plugin, 0700, true);
        file_put_contents($shared_plugin . '/akismet.php', 'Akismet 5.3');
        symlink('../../../wordpress/plugins/akismet/5.3', $document_root . '/wp-content/plugins/akismet');

        $this->pull_files(array_merge(['--include=' . $document_root, '--include=' . $shared_plugin,
            '--remap', $document_root . '/wp-content', ':fs-root:/wp-content',
            '--remap', $shared_plugin, ':fs-root:/wp-content/plugins/akismet'], $mode_arguments));

        $local_plugin = $this->root . '/files/wp-content/plugins/akismet';
        $this->assertFalse(is_link($local_plugin), 'The plugin directory must not be a link to itself.');
        $this->assertSame('Akismet 5.3', file_get_contents($local_plugin . '/akismet.php'));
    }

    /**
     * Ordinary backslashes, drive-like names, share-like names, and mixed Unix components.
     *
     * @return array[] Each row supplies a literal target and whether it is a directory.
     */
    public static function relative_targets(): array
    {
        $cases = [];
        foreach (['photos', 'photo\\old', 'D:\\photos', 'd:\\photos', 'D:/photos', '\\\\server\\share',
            '\\\\server/share\\photos', '\\photos', 'D:photos', 'D:\\..\\photos', './D:\\photos'] as $target) {
            foreach ([true, false] as $directory) {
                $cases[$target . ( $directory ? ' directory' : ' file' )] = [$target, $directory];
            }
        }
        return $cases;
    }

    /**
     * Selecting only the final link still needs intermediate links outside that selection.
     *
     * @dataProvider intermediate_names
     * @param string $name Unix link name which resembles a Windows root.
     */
    public function testSelectedLinkRetainsIntermediateUnixLinks(string $name): void
    {
        mkdir($this->root . '/outside/photos', 0700, true);
        file_put_contents($this->root . '/outside/photos/image.txt', 'outside image');
        symlink($this->root . '/outside', $this->source . '/' . $name);
        symlink($name . '/photos', $this->source . '/gallery');
        $this->assertSame('outside image', file_get_contents($this->source . '/gallery/image.txt'));

        $this->pull_files(['--include=' . $this->source . '/gallery']);
        $local_source = $this->root . '/files' . $this->source;
        $this->assertTrue(is_link($local_source . '/' . $name), 'The source index must retain the intermediate link.');
        $this->assertTrue(is_link($local_source . '/gallery'));
        $this->assertSame('outside image', file_get_contents($local_source . '/gallery/image.txt'));
    }

    /** @return array[] Relative Unix names whose prefixes resemble Windows absolute paths. */
    public static function intermediate_names(): array
    {
        return [['D:\\bridge'], ['\\\\server\\share']];
    }

    /**
     * Excluding slash-delimited directories must not exclude a literal backslash name.
     *
     * @dataProvider distinct_names
     * @param string $literal Name containing literal backslashes.
     * @param string $directories Separate slash-delimited directories.
     */
    public function testExclusionsKeepBackslashNamesDistinct(string $literal, string $directories): void
    {
        foreach ([$literal, $directories] as $name) {
            mkdir($this->source . '/' . $name, 0700, true);
            file_put_contents($this->source . '/' . $name . '/image.txt', $name);
        }
        $this->pull_files(['--include=' . $this->source, '--exclude=' . $this->source . '/' . $directories,
            '--remap', $this->source, ':fs-root:/site']);
        $this->assertSame($literal, file_get_contents($this->root . '/files/site/' . $literal . '/image.txt'));
        $this->assertFileDoesNotExist($this->root . '/files/site/' . $directories . '/image.txt');
    }

    /** @return array[] Distinct Unix names which Windows separator replacement would conflate. */
    public static function distinct_names(): array
    {
        return [['photo\\old', 'photo/old'], ['D:\\photos', 'D:/photos'], ['\\\\server\\share', 'server/share']];
    }

    /**
     * Host-plugin filtering must not leave a link to a package it did not download.
     *
     * @dataProvider host_plugin_links
     * @param bool $include_host_plugins Whether to include the source-host plugin.
     * @param bool $shared_target Whether another selected link needs the same package.
     */
    public function testHostPluginExclusionDoesNotLeaveDanglingIntermediateLinks(bool $include_host_plugins, bool $shared_target): void
    {
        $package = $this->root . '/shared/wpcomsh';
        mkdir($package . '/10.0.0-alpha', 0700, true);
        file_put_contents($package . '/10.0.0-alpha/plugin.php', '<?php // Host plugin');
        symlink('10.0.0-alpha', $package . '/latest');
        mkdir($this->source . '/wp-content/mu-plugins', 0700, true);
        symlink($package . '/latest', $this->source . '/wp-content/mu-plugins/wpcomsh');
        file_put_contents($this->source . '/index.php', '<?php // Site');
        if ($shared_target) {
            symlink($package . '/latest', $this->source . '/shared-plugin');
        }

        $arguments = ['--include=' . $this->source, '--remap', $this->source, ':fs-root:/site',
            '--remap', $this->root . '/shared', ':fs-root:/shared',
            $include_host_plugins ? '--include-host-plugins' : '--exclude-host-plugins'];
        foreach ([false, true] as $second_pull) {
            if ($second_pull) {
                $this->pull_files(array_merge($arguments, ['--abort']));
            }
            $this->pull_files($arguments);
            $local_package = $this->root . '/files/shared/wpcomsh';
            $this->assertSame('<?php // Site', file_get_contents($this->root . '/files/site/index.php'));
            $this->assertSame($include_host_plugins, is_link($this->root . '/files/site/wp-content/mu-plugins/wpcomsh'));
            if ($include_host_plugins || $shared_target) {
                $this->assertSame('<?php // Host plugin', file_get_contents($local_package . '/latest/plugin.php'));
            } else {
                $this->assertFalse(is_link($local_package . '/latest'), 'An excluded package must not leave a dangling intermediate link.');
                $this->assertFileDoesNotExist($local_package . '/10.0.0-alpha/plugin.php');
                $audit_log = file_get_contents($this->root . '/state/audit.log');
                $this->assertStringContainsString('target was not downloaded: ' . $package . '/10.0.0-alpha', $audit_log);
                $this->assertStringNotContainsString('escapes filesystem root', $audit_log);
            }
        }
    }

    /** @return array[] Whether host plugins are included and another link uses their target. */
    public static function host_plugin_links(): array
    {
        return [
            'excluded host plugin' => [false, false],
            'included host plugin' => [true, false],
            'target used by another link' => [false, true],
        ];
    }

    /** A link below another link may name its target through that parent's alias. */
    public function testIntermediateTargetBelowAnotherLinkRemainsReadable(): void
    {
        mkdir($this->root . '/shared/version', 0700, true);
        file_put_contents($this->root . '/shared/version/plugin.php', '<?php // Plugin');
        symlink('version', $this->root . '/shared/latest');
        symlink('shared', $this->root . '/bridge');
        symlink($this->root . '/bridge/latest', $this->source . '/plugin');

        $this->pull_files(['--include=' . $this->source]);

        $this->assertSame('<?php // Plugin', file_get_contents($this->root . '/files' . $this->source . '/plugin/plugin.php'));
    }

    /**
     * Intermediate links must respect explicit exclusions just like downloaded paths.
     *
     * @dataProvider intermediate_exclusions
     * @param string $excluded_path Relative path excluded from the shared package.
     */
    public function testIntermediateLinksRespectExplicitExclusions(string $excluded_path): void
    {
        mkdir($this->root . '/shared/version', 0700, true);
        file_put_contents($this->root . '/shared/version/plugin.php', '<?php // Plugin');
        symlink('version', $this->root . '/shared/latest');
        symlink($this->root . '/shared/latest', $this->source . '/plugin');

        $this->pull_files(['--include=' . $this->source,
            '--exclude=' . $this->root . '/shared/' . $excluded_path,
            '--remap', $this->root . '/shared', ':fs-root:/shared']);

        $this->assertFalse(is_link($this->root . '/files/shared/latest'));
        $this->assertSame($excluded_path === 'latest', file_exists($this->root . '/files/shared/version/plugin.php'));
    }

    /** @return array[] Exclude either the intermediate link itself or its target contents. */
    public static function intermediate_exclusions(): array
    {
        return [['latest'], ['version'], ['version/plugin.php']];
    }

    /**
     * Preserve-local updates links an earlier pull created, and keeps links it did not.
     *
     * A host-managed plugin moves from one version directory to another on the
     * source. The pulled link must follow it on the next delta pull, whether the
     * source changes the link the site selects (`regular`) or a link inside the
     * followed target path (`intermediate`, like WP Cloud's `latest`). A link that
     * was already in the filesystem root before the first pull stays untouched.
     *
     * @dataProvider own_link_kinds
     * @param string $kind Which source link changes: `regular` or `intermediate`.
     */
    public function testPreserveLocalUpdatesLinksAnEarlierPullCreated(string $kind): void
    {
        $versions = $this->root . '/shared/akismet';
        foreach (['5.3', '5.4'] as $version) {
            mkdir($versions . '/' . $version, 0700, true);
            file_put_contents($versions . '/' . $version . '/akismet.php', 'Akismet ' . $version);
        }
        mkdir($this->source . '/plugins', 0700, true);
        mkdir($this->source . '/drop-ins', 0700, true);
        file_put_contents($this->source . '/drop-ins/remote-cache.php', 'remote cache');
        symlink('../drop-ins/remote-cache.php', $this->source . '/plugins/object-cache.php');
        $changing_link = $kind === 'regular' ? $this->source . '/plugins/akismet' : $versions . '/latest';
        if ($kind === 'regular') {
            symlink($versions . '/5.3', $changing_link);
        } else {
            symlink('5.3', $changing_link);
            symlink($versions . '/latest', $this->source . '/plugins/akismet');
        }
        $this->assertSame('Akismet 5.3', file_get_contents($this->source . '/plugins/akismet/akismet.php'));

        $files = $this->root . '/files';
        mkdir($files . '/site/plugins', 0700, true);
        file_put_contents($files . '/site/plugins/local-cache.php', 'local cache');
        symlink('local-cache.php', $files . '/site/plugins/object-cache.php');

        $arguments = ['--include=' . $this->source, '--on-fs-root-nonempty=preserve-local',
            '--remap', $this->source, ':fs-root:/site', '--remap', $this->root . '/shared', ':fs-root:/shared'];
        $local_plugin = $files . '/site/plugins/akismet';
        $local_changing_link = $kind === 'regular' ? $local_plugin : $files . '/shared/akismet/latest';
        $this->pull_files($arguments);
        $this->assertSame('Akismet 5.3', file_get_contents($local_plugin . '/akismet.php'));

        // The index compares a link's ctime in whole seconds.
        sleep(1);
        unlink($changing_link);
        symlink($kind === 'regular' ? $versions . '/5.4' : '5.4', $changing_link);
        $this->pull_files(array_merge($arguments, ['--abort']));
        $this->pull_files($arguments);

        $this->assertSame($kind === 'regular' ? '../../shared/akismet/5.4' : '5.4', readlink($local_changing_link));
        $this->assertSame('Akismet 5.4', file_get_contents($local_plugin . '/akismet.php'));
        $this->assertSame('local-cache.php', readlink($files . '/site/plugins/object-cache.php'),
            'A link that was in the filesystem root before the first pull must stay.');
        $this->assertSame('remote cache', file_get_contents($files . '/site/drop-ins/remote-cache.php'));
    }

    /**
     * The remote index keeps each link's value from the source, not the value written locally.
     *
     * The plugin link's absolute value is rewritten by `--remap`, the
     * intermediate `latest` link is recreated after the fetch, and the file link
     * keeps its relative value. A later pull of the unchanged links keeps the
     * recorded values.
     */
    public function testRemoteIndexKeepsTheSourceLinkValues(): void
    {
        $arguments = $this->create_linked_plugin_source();
        $this->pull_files($arguments);
        $files = $this->root . '/files';
        $this->assertSame('../../shared/akismet/latest', readlink($files . '/site/plugins/akismet'),
            'The --remap rewrite must change the local value of the plugin link.');
        $this->assertSame('Akismet 5.3', file_get_contents($files . '/site/plugins/akismet/akismet.php'));

        $expected_link_values = $this->linked_plugin_source_link_values();
        $this->assertSame($expected_link_values, $this->remote_index_link_values());

        $this->pull_files(array_merge($arguments, ['--abort']));
        $this->pull_files($arguments);
        $this->assertSame($expected_link_values, $this->remote_index_link_values());
    }

    /**
     * The remote index follows a source link value that changes between pulls.
     *
     * The intermediate `latest` link moves from `5.3` to an absolute value for
     * the same directory, which `--remap` turns back into the same local value,
     * so the local link stays as it was. A regular link moves to another file.
     */
    public function testRemoteIndexFollowsChangedSourceLinkValues(): void
    {
        $arguments = $this->create_linked_plugin_source();
        $this->pull_files($arguments);
        $files = $this->root . '/files';
        $this->assertSame('5.3', readlink($files . '/shared/akismet/latest'));

        // The index compares a link's ctime in whole seconds.
        sleep(1);
        $versions = $this->root . '/shared/akismet';
        unlink($versions . '/latest');
        symlink($versions . '/5.3', $versions . '/latest');
        unlink($this->source . '/plugins/object-cache.php');
        file_put_contents($this->source . '/drop-ins/other-cache.php', 'other cache');
        symlink('../drop-ins/other-cache.php', $this->source . '/plugins/object-cache.php');
        $this->pull_files(array_merge($arguments, ['--abort']));
        $this->pull_files($arguments);

        $this->assertSame('5.3', readlink($files . '/shared/akismet/latest'),
            'The new absolute value must still give the same local value.');
        $this->assertSame('other cache', file_get_contents($files . '/site/plugins/object-cache.php'));
        $this->assertSame([
            $versions . '/latest' => $versions . '/5.3',
            $this->source . '/plugins/akismet' => $versions . '/latest',
            $this->source . '/plugins/object-cache.php' => '../drop-ins/other-cache.php',
        ], $this->remote_index_link_values());
    }

    /**
     * A pull records the link values missing from a remote index an older Reprint wrote.
     *
     * Older versions wrote link entries without `link_value_b64`. The
     * intermediate `latest` link is never fetched and already has its value
     * locally, so only the intermediate-link pass can fill its entry.
     */
    public function testPullFillsLinkValuesMissingFromAnOlderRemoteIndex(): void
    {
        $arguments = $this->create_linked_plugin_source();
        $this->pull_files($arguments);

        $remote_index_files = glob($this->root . '/state/remotes/*/pull/remote-index.jsonl');
        $this->assertCount(1, $remote_index_files);
        $older_remote_index = '';
        foreach (file($remote_index_files[0], FILE_IGNORE_NEW_LINES) as $line) {
            $entry = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            unset($entry['link_value_b64']);
            $older_remote_index .= json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        }
        file_put_contents($remote_index_files[0], $older_remote_index);
        $this->assertSame(
            array_fill_keys(array_keys($this->linked_plugin_source_link_values()), null),
            $this->remote_index_link_values()
        );

        $this->pull_files(array_merge($arguments, ['--abort']));
        $this->pull_files($arguments);
        $this->assertSame($this->linked_plugin_source_link_values(), $this->remote_index_link_values());
    }

    /**
     * Builds a WP Cloud-style plugin link through an intermediate `latest` link, plus a file link.
     *
     * @return string[] Pull arguments which remap the site and the shared plugin copies.
     */
    private function create_linked_plugin_source(): array
    {
        $versions = $this->root . '/shared/akismet';
        mkdir($versions . '/5.3', 0700, true);
        file_put_contents($versions . '/5.3/akismet.php', 'Akismet 5.3');
        symlink('5.3', $versions . '/latest');
        mkdir($this->source . '/plugins', 0700, true);
        mkdir($this->source . '/drop-ins', 0700, true);
        file_put_contents($this->source . '/drop-ins/remote-cache.php', 'remote cache');
        symlink($versions . '/latest', $this->source . '/plugins/akismet');
        symlink('../drop-ins/remote-cache.php', $this->source . '/plugins/object-cache.php');
        return ['--include=' . $this->source,
            '--remap', $this->source, ':fs-root:/site', '--remap', $this->root . '/shared', ':fs-root:/shared'];
    }

    /** @return array<string,string> Source link value by remote absolute path for create_linked_plugin_source(). */
    private function linked_plugin_source_link_values(): array
    {
        return [
            $this->root . '/shared/akismet/latest' => '5.3',
            $this->source . '/plugins/akismet' => $this->root . '/shared/akismet/latest',
            $this->source . '/plugins/object-cache.php' => '../drop-ins/remote-cache.php',
        ];
    }

    /**
     * Reads the link entries of the saved remote index.
     *
     * @return array<string,string|null> Link value by remote absolute path, or null when none is recorded.
     */
    private function remote_index_link_values(): array
    {
        $remote_index_files = glob($this->root . '/state/remotes/*/pull/remote-index.jsonl');
        $this->assertCount(1, $remote_index_files);
        $link_values = [];
        foreach (file($remote_index_files[0], FILE_IGNORE_NEW_LINES) as $line) {
            $entry = \RemoteIndexReader::decode_index_line($line, 'unix');
            if ($entry['type'] === 'link') {
                $link_values[$entry['path']] = $entry['link_value'] ?? null;
            }
        }
        return $link_values;
    }

    /** @return array[] Which source link changes between the two pulls. */
    public static function own_link_kinds(): array
    {
        return ['regular link' => ['regular'], 'intermediate link' => ['intermediate']];
    }

    /**
     * Preserve-local creates links through a directory link that a pull wrote.
     *
     * This is the WP Cloud layout: `srv/wordpress -> ../wordpress`, and a plugin
     * links to `srv/wordpress/plugins/akismet/latest -> 5.7.2`. The pull writes
     * `srv/wordpress` itself, so `latest` must be created through it on the
     * first pull, and follow the source to `5.8.0` on a later pull. A
     * `srv/wordpress` link that was in the filesystem root before the first
     * pull keeps blocking both.
     *
     * @dataProvider directory_link_owners
     * @param bool $local_link_existed Whether `srv/wordpress` was a local link before the first pull.
     */
    public function testPreserveLocalCreatesLinksThroughADirectoryLinkAPullWrote(bool $local_link_existed): void
    {
        $versions = $this->source . '/wordpress/plugins/akismet';
        foreach (['5.7.2', '5.8.0'] as $version) {
            mkdir($versions . '/' . $version, 0700, true);
            file_put_contents($versions . '/' . $version . '/akismet.php', 'Akismet ' . $version);
        }
        symlink('5.7.2', $versions . '/latest');
        mkdir($this->source . '/srv/htdocs/wp-content/plugins', 0700, true);
        symlink('../wordpress', $this->source . '/srv/wordpress');
        symlink('../../../wordpress/plugins/akismet/latest', $this->source . '/srv/htdocs/wp-content/plugins/akismet');
        $this->assertSame('Akismet 5.7.2', file_get_contents($this->source . '/srv/htdocs/wp-content/plugins/akismet/akismet.php'));

        $files = $this->root . '/files';
        mkdir($files . '/wp-content', 0700, true);
        file_put_contents($files . '/wp-content/local.txt', 'local');
        $local_source = $files . $this->source;
        if ($local_link_existed) {
            // The version directories exist locally too, so only the link
            // in the path keeps `latest` from being created.
            mkdir($local_source . '/local-wordpress/plugins/akismet/5.7.2', 0700, true);
            mkdir($local_source . '/local-wordpress/plugins/akismet/5.8.0', 0700, true);
            mkdir($local_source . '/srv', 0700, true);
            symlink('../local-wordpress', $local_source . '/srv/wordpress');
        }

        $wp_content = $this->source . '/srv/htdocs/wp-content';
        $arguments = ['--include=' . $wp_content, '--remap', $wp_content, ':fs-root:/wp-content',
            '--on-fs-root-nonempty=preserve-local'];
        foreach (['5.7.2', '5.8.0'] as $version) {
            if ($version === '5.8.0') {
                // The index compares a link's ctime in whole seconds.
                sleep(1);
                unlink($versions . '/latest');
                symlink('5.8.0', $versions . '/latest');
                $this->pull_files(array_merge($arguments, ['--abort']));
            }
            $this->pull_files($arguments);

            $this->assertSame('Akismet ' . $version, file_get_contents($local_source . '/wordpress/plugins/akismet/' . $version . '/akismet.php'));
            if ($local_link_existed) {
                $this->assertSame('../local-wordpress', readlink($local_source . '/srv/wordpress'));
                $this->assertFalse(is_link($local_source . '/local-wordpress/plugins/akismet/latest'),
                    'A link that was in the filesystem root before the first pull must not be written through.');
            } else {
                $this->assertSame($version, readlink($local_source . '/wordpress/plugins/akismet/latest'));
                $this->assertSame('Akismet ' . $version, file_get_contents($files . '/wp-content/plugins/akismet/akismet.php'));
            }
        }
    }

    /** @return array[] Whether a local link sat where the pull writes `srv/wordpress`. */
    public static function directory_link_owners(): array
    {
        return ['link the pull wrote' => [false], 'link that existed locally' => [true]];
    }

    /**
     * Preserve-local writes remapped parts through a directory link a pull wrote, and not through a local one.
     *
     * `--remap` can place a source directory below the local path of a pulled
     * link. Its file, empty directory, and symlink then land in the link's
     * target, which the pull also wrote, and a later pull updates the file
     * there. When a local link sat at that path before the first pull, none
     * of them is written through it.
     *
     * @dataProvider directory_link_owners
     * @param bool $local_link_existed Whether `site/linked` was a local link before the first pull.
     */
    public function testPreserveLocalWritesRemappedPartsThroughALinkAPullWrote(bool $local_link_existed): void
    {
        mkdir($this->source . '/site', 0700, true);
        mkdir($this->source . '/content', 0700, true);
        file_put_contents($this->source . '/content/index.php', 'content');
        symlink('../content', $this->source . '/site/linked');
        // Sorts after `site`, so the link exists before these parts arrive.
        mkdir($this->source . '/zz-extra/empty', 0700, true);
        file_put_contents($this->source . '/zz-extra/extra.txt', 'extra');
        symlink('extra.txt', $this->source . '/zz-extra/extra-link');

        $files = $this->root . '/files';
        mkdir($files . '/site', 0700, true);
        file_put_contents($files . '/site/local.txt', 'local');
        if ($local_link_existed) {
            mkdir($files . '/local-content', 0700, true);
            symlink('../local-content', $files . '/site/linked');
        }

        $arguments = ['--include=' . $this->source . '/site', '--include=' . $this->source . '/zz-extra',
            '--on-fs-root-nonempty=preserve-local',
            '--remap', $this->source . '/site', ':fs-root:/site',
            '--remap', $this->source . '/content', ':fs-root:/content',
            '--remap', $this->source . '/zz-extra', ':fs-root:/site/linked/extra'];
        foreach (['extra', 'changed extra'] as $extra) {
            if ($extra === 'changed extra') {
                // The index compares ctime in whole seconds.
                sleep(1);
                file_put_contents($this->source . '/zz-extra/extra.txt', $extra);
                $this->pull_files(array_merge($arguments, ['--abort']));
            }
            $this->pull_files($arguments);

            if ($local_link_existed) {
                $this->assertSame('../local-content', readlink($files . '/site/linked'));
                $this->assertSame(['.', '..'], scandir($files . '/local-content'),
                    'Nothing may be written through a link that was in the filesystem root before the first pull.');
            } else {
                $this->assertSame('content', file_get_contents($files . '/site/linked/index.php'));
                $this->assertSame($extra, file_get_contents($files . '/content/extra/extra.txt'));
                $this->assertSame($extra, file_get_contents($files . '/content/extra/extra-link'));
                $this->assertDirectoryExists($files . '/content/extra/empty');
            }
        }
    }

    /** An empty source directory can map directly onto the existing filesystem root. */
    public function testEmptyDirectoryCanMapToTheFilesystemRoot(): void
    {
        $this->pull_files(['--include=' . $this->source, '--remap', $this->source, ':fs-root:/']);
        $this->assertDirectoryExists($this->root . '/files');
        $entries = file($this->root . '/state/remotes/' . md5($this->url) . '/pull/remote-index.jsonl', FILE_IGNORE_NEW_LINES);
        $this->assertCount(1, $entries);
        $entry = json_decode($entries[0], true);
        $this->assertSame('dir', $entry['type']);
        $this->assertSame($this->source, base64_decode($entry['path']));
    }

    /**
     * Seed file-only preflight metadata, then run the real CLI, index endpoint, and file endpoint.
     *
     * @param string[] $arguments Additional CLI path selections and remaps.
     */
    private function pull_files(array $arguments): void
    {
        $state_directory = $this->root . '/state';
        if (!is_dir($state_directory)) {
            $client = new \ImportClient($this->url, $state_directory, $this->root . '/files', ['allow_http' => true]);
            \write_current_pull_state($client, [
                'preflight' => ['data' => ['ok' => true, 'path_format' => 'unix', 'database' => ['wp' => ['paths_urls' => ['abspath' => $this->source]]], 'wp_detect' => ['roots' => [['path' => $this->source]]]], 'http_code' => 200],
            ]);
        }
        $command = array_merge([PHP_BINARY, dirname(__DIR__, 2) . '/packages/reprint-client/src/import.php',
            'files-pull', $this->url, '--state-dir=' . $state_directory, '--fs-root=' . $this->root . '/files',
            '--allow-unsafe-http', '--progress=jsonl', '--secret=test-secret'],
            in_array('--no-follow-symlinks', $arguments, true) ? [] : ['--follow-symlinks'], $arguments);
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $this->root . '/pull.log', 'w'],
            2 => ['file', $this->root . '/pull.log', 'a']], $pipes);
        $this->assertIsResource($process);
        fclose($pipes[0]);
        $this->assertSame(0, proc_close($process), file_get_contents($this->root . '/pull.log'));
    }

    /** Remove a fixture tree without traversing any symlink targets. */
    private function remove_tree(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) as $name) {
                if ($name !== '.' && $name !== '..') {
                    $this->remove_tree($path . '/' . $name);
                }
            }
            rmdir($path);
        } else {
            unlink($path);
        }
    }
}
