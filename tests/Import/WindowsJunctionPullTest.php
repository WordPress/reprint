<?php

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Shared importer test namespace.
// phpcs:disable Generic.Classes.OpeningBraceSameLine.BraceOnNewLine -- Match importer test style.
namespace ImportTests;

use LocalLink;
use PHPUnit\Framework\TestCase;
use WordPress\Reprint\Server\Utils;

require_once __DIR__ . '/../../packages/reprint-client/src/import.php';
require_once __DIR__ . '/LinkOrCopyAssertions.php';

/**
 * A Windows account that may not create symlinks pulls WP Cloud's chains of
 * plugin links as junctions to the final version directory.
 *
 * On WP Cloud, `wp-content/plugins/jetpack` links to
 * `../../../wordpress/plugins/jetpack/latest`, `/srv/wordpress` links to
 * `../wordpress`, and `latest` links to a version directory. A junction to
 * the next link in that chain resolves, but PHP's realpath() on Windows
 * follows only part of it, so WordPress saw the plugin under three paths and
 * built plugin URLs such as `/wp-content/plugins/C:/Users/...`.
 */
final class WindowsJunctionPullTest extends TestCase
{
    use LinkOrCopyAssertions;

    private const WP_CONTENT = '/srv/htdocs/wp-content';

    private string $root;
    private string $files;
    private string $url;
    /** @var resource|null */
    private $server = null;

    protected function setUp(): void
    {
        if (Utils::native_path_format() !== 'windows') {
            $this->markTestSkipped('Junctions are a Windows substitute for symlinks.');
        }
        $this->root = sys_get_temp_dir() . '/windows-junction-pull-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/files/wp-content', 0700, true);
        $this->root = Utils::realpath_with_missing_tail($this->root);
        $this->files = $this->root . '/files';
        // Preserve-local pulls into a site folder that already has content.
        file_put_contents($this->files . '/wp-content/local.txt', 'local');
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($listener);
        $address = stream_socket_get_name($listener, false);
        fclose($listener);
        $this->url = 'http://' . $address . '/';
        $this->server = proc_open([PHP_BINARY, '-S', $address, __DIR__ . '/fixtures/scripted-unix-source-router.php'],
            [0 => ['pipe', 'r'], 1 => ['file', $this->root . '/server.log', 'a'], 2 => ['file', $this->root . '/server.log', 'a']],
            $pipes, $this->root);
        $this->assertIsResource($this->server);
        fclose($pipes[0]);
        for ($attempt = 0; $attempt < 100; ++$attempt) {
            $connection = @stream_socket_client('tcp://' . $address, $number, $message, 0.1);
            if ($connection) {
                fclose($connection);
                return;
            }
            usleep(20000);
        }
        $this->fail(file_get_contents($this->root . '/server.log'));
    }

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
     * The plugin folder resolves to the real version folder after the first
     * pull, and to the new one after `latest` moves on the source. A junction
     * the user made at the plugin's path stays as it is.
     *
     * @dataProvider plugin_path_owners
     * @param bool $user_junction_existed Whether a junction the user made sat at the plugin's path before the first pull.
     */
    public function testPluginLinkChainResolvesToTheVersionFolderAcrossPulls(bool $user_junction_existed): void
    {
        $local_plugin = $this->files . '/wp-content/plugins/jetpack';
        if ($user_junction_existed) {
            mkdir($this->files . '/my-jetpack', 0700, true);
            file_put_contents($this->files . '/my-jetpack/jetpack.php', 'mine');
            mkdir(dirname($local_plugin), 0700, true);
            $this->assertTrue(LocalLink::create_junction($this->files . '/my-jetpack', $local_plugin));
        }
        $arguments = ['--include=' . self::WP_CONTENT, '--remap', self::WP_CONTENT, ':fs-root:/wp-content',
            '--on-fs-root-nonempty=preserve-local'];

        foreach (['16.5-beta', '16.6'] as $pull_number => $version) {
            $this->write_source($version, 10 + $pull_number);
            if ($pull_number > 0) {
                $this->pull_files(array_merge($arguments, ['--abort']));
            }
            $this->pull_files($arguments);
            // realpath() caches its results, and the pull changed the links.
            clearstatcache(true);

            if ($user_junction_existed) {
                $this->assertSame(realpath($this->files . '/my-jetpack'), realpath($local_plugin),
                    'A junction the user made must stay as it is.');
                continue;
            }
            $version_folder = realpath($this->files . '/wordpress/plugins/jetpack/' . $version);
            $this->assertNotFalse($version_folder);
            $this->assertSame('Jetpack ' . $version, file_get_contents($local_plugin . '/jetpack.php'));
            if (self::php_can_create_symlinks()) {
                // An account that may create symlinks gets the source's chain
                // of symlinks, which this change leaves as it was.
                continue;
            }
            $this->assertTrue(LocalLink::is_junction($local_plugin), 'An account that may not create symlinks gets a junction.');
            $this->assertSame($version_folder, realpath(readlink($local_plugin)), 'The junction points straight at the version folder.');
            // WordPress records realpath() of the plugin folder and compares it with __FILE__.
            $this->assertSame($version_folder, realpath($local_plugin));
            $this->assertSame($version_folder . DIRECTORY_SEPARATOR . 'jetpack.php', realpath($local_plugin . '/jetpack.php'));
        }

        $local_loader = $this->files . '/wp-content/mu-plugins/loader.php';
        $this->assertSame('loader', file_get_contents($local_loader));
        if (!self::php_can_create_symlinks()) {
            $copy_lines = preg_grep('~mu-plugins/loader\.php.*cop~i', file($this->root . '/state/audit.log'));
            $this->assertNotEmpty($copy_lines, 'The audit log must say the file link became a copy.');
        }
    }

    /** @return array[] Whether a junction the user made sat at the plugin's path. */
    public static function plugin_path_owners(): array
    {
        return ['link the pull writes' => [false], 'junction the user made' => [true]];
    }

    /**
     * Describes the WP Cloud source as the exporter indexes it with `latest` at $version.
     *
     * @param string $version Version directory that `latest` points at.
     * @param int    $latest_ctime Source ctime of `latest`; a change makes the next pull update it.
     */
    private function write_source(string $version, int $latest_ctime): void
    {
        $entries = [
            ['path' => self::WP_CONTENT . '/mu-plugins/loader-real.php', 'type' => 'file', 'ctime' => 7, 'contents' => 'loader'],
            ['path' => self::WP_CONTENT . '/mu-plugins/loader.php', 'type' => 'link', 'ctime' => 7, 'value' => 'loader-real.php'],
            ['path' => self::WP_CONTENT . '/plugins/jetpack', 'type' => 'link', 'ctime' => 7,
                'value' => '../../../wordpress/plugins/jetpack/latest', 'target' => '/wordpress/plugins/jetpack/' . $version],
            ['path' => '/srv/wordpress', 'type' => 'link', 'ctime' => 7, 'value' => '../wordpress', 'target' => '../wordpress',
                'intermediate' => true, 'listed_under' => self::WP_CONTENT . '/plugins/jetpack'],
            ['path' => '/srv/wordpress/plugins/jetpack/latest', 'type' => 'link', 'ctime' => $latest_ctime, 'value' => $version,
                'target' => $version, 'intermediate' => true, 'listed_under' => self::WP_CONTENT . '/plugins/jetpack'],
        ];
        // Both versions stay on the source, so a junction left at the old one would still resolve.
        foreach (['16.5-beta', '16.6'] as $source_version) {
            $entries[] = ['path' => '/wordpress/plugins/jetpack/' . $source_version . '/jetpack.php', 'type' => 'file', 'ctime' => 7,
                'contents' => 'Jetpack ' . $source_version];
        }
        file_put_contents($this->root . '/source.json', json_encode($entries));
    }

    /**
     * Seeds the source's preflight, then runs the real CLI against the scripted source.
     *
     * @param string[] $arguments Path selections, remaps, and modes.
     */
    private function pull_files(array $arguments): void
    {
        $state_directory = $this->root . '/state';
        if (!is_dir($state_directory)) {
            $client = new \ImportClient($this->url, $state_directory, $this->files, ['allow_http' => true]);
            \write_current_pull_state($client, [
                'preflight' => ['data' => ['ok' => true, 'path_format' => 'unix',
                    'database' => ['wp' => ['paths_urls' => ['abspath' => '/srv/htdocs']]],
                    'wp_detect' => ['roots' => [['path' => '/srv/htdocs']]]], 'http_code' => 200],
            ]);
            unset($client);
            gc_collect_cycles();
        }
        $command = array_merge([PHP_BINARY, dirname(__DIR__, 2) . '/packages/reprint-client/src/import.php',
            'files-pull', $this->url, '--state-dir=' . $state_directory, '--fs-root=' . $this->files,
            '--allow-unsafe-http', '--progress=jsonl', '--secret=test-secret', '--follow-symlinks'], $arguments);
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $this->root . '/pull.log', 'w'],
            2 => ['file', $this->root . '/pull.log', 'a']], $pipes);
        $this->assertIsResource($process);
        fclose($pipes[0]);
        $this->assertSame(0, proc_close($process), file_get_contents($this->root . '/pull.log'));
    }

    /** Removes test paths without following links. */
    private function remove_tree(string $path): void
    {
        foreach (scandir($path) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $child = $path . '/' . $entry;
            if (LocalLink::is_link($child)) {
                Utils::remove_symlink($child);
            } elseif (is_dir($child)) {
                $this->remove_tree($child);
            } else {
                unlink($child);
            }
        }
        rmdir($path);
    }
}
