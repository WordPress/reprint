<?php

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Existing importer test namespace.
// phpcs:disable WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Quote literal filesystem paths in the generated test router.
namespace ImportTests;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../packages/reprint-client/src/import.php';

/**
 * files-pull with :wp-config: against the real exporter.
 *
 * A caller that runs the site with its own wp-config.php excludes the
 * source's, so it never reaches the filesystem root and flat-docroot has no
 * source config to place.
 */
final class WpConfigFilesPullTest extends TestCase {

    private string $root;
    private string $source;
    private string $stateDirectory;
    private string $fsRoot;
    private string $url;

    /** @var resource|null */
    private $server = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/wp-config-files-pull-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/source', 0700, true);
        $this->source = realpath($this->root . '/source');
        $this->stateDirectory = $this->root . '/state';
        $this->fsRoot = $this->root . '/files';
        mkdir($this->fsRoot, 0700, true);
        $this->url = $this->startExporter();
        \skip_files_pull_from_this_machine_on_windows();
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        $this->removeTree($this->root);
        parent::tearDown();
    }

    public function testExcludingWpConfigPullsTheSiteWithoutItsConfig(): void
    {
        $abspath = $this->source . '/html';
        $this->writeSite($abspath);
        $this->writePreflight($abspath, array($abspath => true), null, $abspath . '/wp-config.php');

        $this->pull(array('--exclude=:wp-config:'));

        $local = $this->fsRoot . $abspath;
        $this->assertFileDoesNotExist($local . '/wp-config.php');
        $this->assertSame('sample', file_get_contents($local . '/wp-config-sample.php'));
        $this->assertSame('core', file_get_contents($local . '/wp-load.php'));
        $this->assertSame('7.1.4', file_get_contents($local . '/wp-includes/version.php'));
        $this->assertSame('plugin', file_get_contents($local . '/wp-content/plugins/a/a.php'));

        $flatten_to = $this->root . '/flat';
        mkdir($flatten_to, 0700);
        file_put_contents($flatten_to . '/wp-config.php', 'local config');
        $this->runClient(array('flat-docroot', '--flatten-to=' . $flatten_to, '--force'));

        $this->assertFalse(is_link($flatten_to . '/wp-config.php'));
        $this->assertSame('local config', file_get_contents($flatten_to . '/wp-config.php'));
        $this->assertSame('core', file_get_contents($flatten_to . '/wp-load.php'));
    }

    /**
     * An older exporter reports no config path, so the client finds the
     * config in ABSPATH's parent from the WordPress roots preflight walked.
     */
    public function testExcludingWpConfigOmitsTheConfigAboveAbspathForAnOlderExporter(): void
    {
        $document_root = $this->source . '/srv/htdocs';
        $abspath = $document_root . '/__wp__';
        $this->writeSite($abspath, false);
        file_put_contents($document_root . '/wp-config.php', 'source config');
        $this->writePreflight($abspath, array($abspath => false, $document_root => true), $document_root);

        $this->pull(array('--exclude=:wp-config:'));

        $this->assertFileDoesNotExist($this->fsRoot . $document_root . '/wp-config.php');
        $this->assertSame('core', file_get_contents($this->fsRoot . $abspath . '/wp-load.php'));

        // Without the exclusion, flat-docroot would link the pulled config
        // from ABSPATH's parent into an empty --flatten-to.
        $flatten_to = $this->root . '/flat';
        $this->runClient(array('flat-docroot', '--flatten-to=' . $flatten_to));

        $this->assertFalse(is_link($flatten_to . '/wp-config.php'));
        $this->assertFileDoesNotExist($flatten_to . '/wp-config.php');
        $this->assertSame('core', file_get_contents($flatten_to . '/wp-load.php'));
    }

    /**
     * On WP Cloud, ABSPATH resolves to a shared core directory, so only the
     * config path the exporter reports leads to the one wp-load.php loaded.
     */
    public function testExcludingWpConfigOmitsTheConfigTheExporterReports(): void
    {
        $document_root = $this->source . '/srv/htdocs';
        $abspath = $this->source . '/wordpress/core/7.1.4';
        $this->writeSite($abspath, false);
        mkdir($document_root, 0700, true);
        file_put_contents($document_root . '/wp-config.php', 'source config');
        file_put_contents($document_root . '/index.php', 'front controller');
        $this->writePreflight(
            $abspath,
            array($document_root => true, $abspath => false),
            $document_root,
            $document_root . '/wp-config.php'
        );

        $this->pull(array('--exclude=:wp-config:'));

        $this->assertFileDoesNotExist($this->fsRoot . $document_root . '/wp-config.php');
        $this->assertSame('front controller', file_get_contents($this->fsRoot . $document_root . '/index.php'));
        $this->assertSame('core', file_get_contents($this->fsRoot . $abspath . '/wp-load.php'));
    }

    public function testIncludingWpConfigPullsOnlyThatFile(): void
    {
        $abspath = $this->source . '/html';
        $this->writeSite($abspath);
        $this->writePreflight($abspath, array($abspath => true));

        $this->pull(array('--include=:wp-config:'));

        $local = $this->fsRoot . $abspath;
        $this->assertSame('source config', file_get_contents($local . '/wp-config.php'));
        $this->assertSame(array('wp-config.php'), array_values(array_diff(scandir($local), array('.', '..'))));
    }

    /**
     * Mirror removes a local path only when it passes --include and
     * --exclude, so excluding the config keeps a copy an earlier pull
     * downloaded.
     */
    public function testMirrorKeepsAConfigAnEarlierPullDownloaded(): void
    {
        $abspath = $this->source . '/html';
        $this->writeSite($abspath);
        $this->writePreflight($abspath, array($abspath => true));
        $this->pull(array('--mode=mirror'));
        $local = $this->fsRoot . $abspath;
        $this->assertSame('source config', file_get_contents($local . '/wp-config.php'));

        file_put_contents($local . '/stray.txt', 'stray');

        $this->pull(array('--abort'));
        $this->pull(array('--exclude=:wp-config:', '--mode=mirror'));

        $this->assertSame('source config', file_get_contents($local . '/wp-config.php'));
        $this->assertFileDoesNotExist($local . '/stray.txt');
    }

    /**
     * Writes a small WordPress site with core, content, and a source config.
     */
    private function writeSite(string $abspath, bool $with_wp_config = true): void
    {
        $files = array(
            'index.php' => 'core',
            'wp-load.php' => 'core',
            'wp-settings.php' => 'core',
            'wp-config-sample.php' => 'sample',
            'wp-admin/index.php' => 'core',
            'wp-includes/version.php' => '7.1.4',
            'wp-content/plugins/a/a.php' => 'plugin',
        );
        if ($with_wp_config) {
            $files['wp-config.php'] = 'source config';
        }
        foreach ($files as $relative_path => $contents) {
            $path = $abspath . '/' . $relative_path;
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0700, true);
            }
            file_put_contents($path, $contents);
        }
    }

    /**
     * Writes the preflight record a WordPress source at $abspath reports.
     *
     * @param string             $abspath        Source ABSPATH.
     * @param array<string,bool> $roots          Detected root path => whether it holds wp-config.php.
     * @param string|null        $document_root  Source document root; ABSPATH when null.
     * @param string|null        $wp_config_path wp-config.php the exporter reports wp-load.php
     *                                           loaded; null, as older exporters report.
     */
    private function writePreflight(string $abspath, array $roots, ?string $document_root = null, ?string $wp_config_path = null): void
    {
        $detected_roots = array();
        foreach ($roots as $root_path => $has_wp_config) {
            $detected_roots[] = array(
                'path' => $root_path,
                'wp_config_path' => $has_wp_config ? $root_path . '/wp-config.php' : null,
            );
        }
        $client = new \ImportClient($this->url, $this->stateDirectory, $this->fsRoot, array('allow_http' => true));
        \write_current_pull_state($client, array(
            'preflight' => array(
                'http_code' => 200,
                'data' => array(
                    'ok' => true,
                    'path_format' => \WordPress\Reprint\Server\Utils::native_path_format(),
                    'runtime' => array('document_root' => $document_root ?? $abspath),
                    'wp_detect' => array('roots' => $detected_roots),
                    'database' => array('wp' => array(
                        'wp_config_path' => $wp_config_path,
                        'paths_urls' => array(
                            'abspath' => $abspath,
                            'content_dir' => $abspath . '/wp-content',
                        ),
                    )),
                ),
            ),
        ));
    }

    /** @param list<string> $arguments Extra files-pull arguments. */
    private function pull(array $arguments): void
    {
        $this->runClient(array_merge(array('files-pull', '--secret=test-secret'), $arguments));
    }

    /**
     * Runs the client against the exporter and asserts that it succeeds.
     *
     * @param list<string> $arguments Command name followed by its options.
     */
    private function runClient(array $arguments): void
    {
        $command = array_shift($arguments);
        $process = proc_open(
            array_merge(
                array(
                    PHP_BINARY,
                    __DIR__ . '/../../packages/reprint-client/bin/reprint-client',
                    $command,
                    $this->url,
                    '--state-dir=' . $this->stateDirectory,
                    '--fs-root=' . $this->fsRoot,
                    '--allow-unsafe-http',
                ),
                $arguments
            ),
            array(array('pipe', 'r'), array('pipe', 'w'), array('pipe', 'w')),
            $pipes,
            $this->root
        );
        $this->assertIsResource($process);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $output . (string) @file_get_contents($this->root . '/server.log'));
    }

    private function startExporter(): string
    {
        $router = $this->root . '/router.php';
        file_put_contents($router, '<?php '
            . ' require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true)
            . '; require ' . var_export(dirname(__DIR__, 2) . '/packages/reprint-server/src/export.php', true)
            . '; (new WordPress\\Reprint\\Server\\HTTPServer())->handle_request();');
        $listener = stream_socket_server('tcp://127.0.0.1:0', $error_number, $error_message);
        $this->assertIsResource($listener, $error_message);
        $address = stream_socket_get_name($listener, false);
        fclose($listener);
        $this->server = proc_open(
            array(PHP_BINARY, '-S', $address, $router),
            array(0 => array('pipe', 'r'), 1 => array('file', $this->root . '/server.log', 'a'), 2 => array('file', $this->root . '/server.log', 'a')),
            $pipes
        );
        $this->assertIsResource($this->server);
        fclose($pipes[0]);
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            $connection = @stream_socket_client('tcp://' . $address, $error_number, $error_message, 0.1);
            if (is_resource($connection)) {
                fclose($connection);
                return 'http://' . $address . '/';
            }
            usleep(10000);
        }
        $this->fail('The exporter did not start: ' . file_get_contents($this->root . '/server.log'));
    }

    private function removeTree(string $directory): void
    {
        if (!is_dir($directory) || is_link($directory)) {
            return;
        }
        foreach (scandir($directory) ?: array() as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                $this->removeTree($path);
            } else {
                unlink($path);
            }
        }
        rmdir($directory);
    }
}
