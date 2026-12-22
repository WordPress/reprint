<?php

declare(strict_types=1);

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Existing importer test namespace.

namespace ImportTests;

use ImportClient;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../packages/reprint-client/bin/reprint-client';

/**
 * Round trips between files-pull and files-push for one source fixture.
 *
 * Each fixture in roundTripFixtures() must pass two properties:
 *
 * 1. No-op round trip: files-pull, change nothing, then files-diff reports no
 *    local paths to push or delete, and files-push sends nothing and leaves
 *    the source tree unchanged.
 * 2. Push then pull: files-pull, make the fixture's local change, files-push
 *    it, then files-pull again. The second pull leaves the local tree as the
 *    push left it.
 *
 * Both run the production CLI for every command against one real `php -S`
 * server. The router in tests/fixtures/push-endpoint-router.php loads the
 * WordPress plugin entry point, which serves both the export endpoints that
 * files-pull reads and the push endpoints that files-push writes, so the
 * source and the push target are the same directory, as on a real site.
 *
 * To cover a new kind of path, add one entry to roundTripFixtures(). When a
 * property fails today because of a known bug, name the bug in that entry's
 * `known_failures`; the test then reports itself incomplete while the bug
 * remains and fails once the property passes, so the marker cannot go stale.
 */
final class PushRoundTripTest extends TestCase {

    private const SECRET = 'push-round-trip-test-secret';

    private const NO_OP_ROUND_TRIP = 'no-op round trip';
    private const PUSH_THEN_PULL = 'push then pull';

    /** @var resource|null PHP built-in server process. */
    private $server_process;

    private string $root;
    private string $source_root;
    private string $filesystem_root;
    private string $state_directory;
    private string $remote_reprint_api_url;

    protected function setUp(): void
    {
        parent::setUp();
        if (!function_exists('curl_init') || PHP_VERSION_ID < 80100) {
            $this->markTestSkipped('files-push requires PHP 8.1+ with curl.');
        }
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('These fixtures pull a Unix source on this machine.');
        }
        $root = sys_get_temp_dir() . '/push-round-trip-' . bin2hex(random_bytes(6));
        mkdir($root . '/source', 0700, true);
        mkdir($root . '/reprint', 0700, true);
        $this->root = (string) realpath($root);
        $this->source_root = $this->root . '/source';
        $this->filesystem_root = $this->root . '/local';
        $this->state_directory = $this->root . '/state';
        file_put_contents($this->root . '/secret', self::SECRET);
        file_put_contents($this->root . '/push-authorization', hash('sha256', self::SECRET));
        file_put_contents($this->root . '/managed-push', '');
        file_put_contents($this->root . '/custom-auth', '');
        file_put_contents($this->root . '/reprint-directory', $this->root . '/reprint');
        file_put_contents($this->root . '/excluded-paths.json', '[]');
        file_put_contents($this->root . '/docroot-configuration.json', '{}');
        $this->startServer();
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server_process)) {
            proc_terminate($this->server_process);
            proc_close($this->server_process);
        }
        if (isset($this->root)) {
            $this->removeTree($this->root);
        }
        parent::tearDown();
    }

    /**
     * @dataProvider roundTripFixtures
     * @param array<string,mixed> $fixture See roundTripFixtures().
     */
    public function testNoOpRoundTripSendsNothing(array $fixture): void
    {
        $this->checkProperty($fixture, self::NO_OP_ROUND_TRIP, function () use ($fixture): void {
            $this->pullSourceFixture($fixture);
            $source_before_push = $this->snapshotTree($this->source_root);

            $diff = $this->runCli('files-diff', ['--progress=jsonl']);
            $this->assertSame(0, $diff['exit'], 'files-diff failed: ' . $diff['output']);
            $push = $this->runFilesPush();

            // One comparison reports every difference at once. An empty
            // push still creates a push session and commits it; it uploads
            // no local paths and no deleted paths.
            $this->assertSame(
                [
                    'files-diff changes' => [],
                    'files-push local paths' => 0,
                    'source changes' => [],
                ],
                [
                    'files-diff changes' => $this->filesDiffChanges($diff['stdout']),
                    'files-push local paths' => $push['files_total'] ?? null,
                    'source changes' => $this->treeChanges($source_before_push, $this->snapshotTree($this->source_root)),
                ],
                'Right after a pull, files-diff and files-push must find nothing to send.'
            );
        });
    }

    /**
     * @dataProvider roundTripFixtures
     * @param array<string,mixed> $fixture See roundTripFixtures().
     */
    public function testPushThenPullLeavesTheLocalTreeUnchanged(array $fixture): void
    {
        $this->checkProperty($fixture, self::PUSH_THEN_PULL, function () use ($fixture): void {
            $local_document_root = $this->pullSourceFixture($fixture);
            $source_before_push = $this->snapshotTree($this->source_root);
            $changes = $fixture['change_local_tree']($this->filesystem_root, $local_document_root);
            $expected_source = $source_before_push;
            foreach ($changes as $document_root_relative_path => $contents) {
                $source_relative_path = '/' . $fixture['document_root'] . '/' . $document_root_relative_path;
                if ($contents === null) {
                    unset($expected_source[$source_relative_path]);
                } else {
                    $expected_source[$source_relative_path] = 'file ' . md5($contents);
                }
            }
            ksort($expected_source, SORT_STRING);

            // The remote index compares ctime in whole seconds. Pushing in
            // a later second than the pull makes the pushed paths look
            // changed to the next pull, so that pull downloads them again.
            sleep(1);
            $this->runFilesPush();
            $this->assertSame(
                [],
                $this->treeChanges($expected_source, $this->snapshotTree($this->source_root)),
                'files-push must apply exactly the local change to the source.'
            );
            $local_tree_after_push = $this->snapshotTree($this->filesystem_root);

            // A completed pull only reports itself complete when run again.
            // Abort it so the next run starts a delta pull.
            $this->runFilesPull(array_merge($fixture['pull_options'], ['--abort']));
            $this->runFilesPull($fixture['pull_options']);

            $this->assertSame(
                [],
                $this->treeChanges($local_tree_after_push, $this->snapshotTree($this->filesystem_root)),
                'A pull right after a push must leave the local tree unchanged.'
            );
        });
    }

    /**
     * Source fixtures for both round-trip properties.
     *
     * Each fixture is an array with these keys:
     *
     * - `document_root`: source document root, relative to the source root.
     * - `build_source`: callable(string $source_root): void that writes the
     *   source tree. The source root stands for `/` on the source machine.
     * - `pull_options`: files-pull CLI options. `:source:` in an option is
     *   replaced with the source root.
     * - `change_local_tree`: callable(string $filesystem_root, string
     *   $local_document_root): array that makes the local change for the
     *   push-then-pull test. It returns the file contents files-push must
     *   leave on the source, or null for a deleted file, keyed by
     *   document-root-relative path.
     * - `known_failures`: map from property name to the known bug that makes
     *   it fail today.
     *
     * @return iterable<string,array{0:array<string,mixed>}>
     */
    public static function roundTripFixtures(): iterable
    {
        $edit_add_and_delete = static function (string $filesystem_root, string $local_document_root): array {
            file_put_contents($local_document_root . '/index.php', '<?php // edited locally');
            file_put_contents($local_document_root . '/wp-content/themes/example/added.css', 'p {}');
            unlink($local_document_root . '/wp-content/themes/example/remove-me.css');
            return [
                'index.php' => '<?php // edited locally',
                'wp-content/themes/example/added.css' => 'p {}',
                'wp-content/themes/example/remove-me.css' => null,
            ];
        };
        $write_plain_site = static function (string $document_root): void {
            mkdir($document_root . '/wp-content/themes/example', 0700, true);
            mkdir($document_root . '/wp-content/uploads/2026/12', 0700, true);
            mkdir($document_root . '/wp-content/empty-directory', 0700, true);
            file_put_contents($document_root . '/index.php', '<?php // front controller');
            file_put_contents($document_root . '/wp-content/themes/example/style.css', 'body {}');
            file_put_contents($document_root . '/wp-content/themes/example/remove-me.css', 'a {}');
            file_put_contents($document_root . '/wp-content/uploads/2026/12/photo.jpg', random_bytes(300));
        };

        yield 'plain tree' => [[
            'document_root' => 'site',
            'build_source' => static function (string $source_root) use ($write_plain_site): void {
                $write_plain_site($source_root . '/site');
            },
            'pull_options' => [],
            'change_local_tree' => $edit_add_and_delete,
            'known_failures' => [],
        ]];

        yield 'WP Cloud links' => [[
            'document_root' => 'srv/htdocs',
            'build_source' => static function (string $source_root) use ($write_plain_site): void {
                // WP Cloud: /srv/wordpress -> ../wordpress, a managed plugin's
                // `latest` -> its current version, and the site's plugin
                // directory links through /srv/wordpress to `latest`.
                $versions = $source_root . '/wordpress/plugins/akismet';
                mkdir($versions . '/5.7.2', 0700, true);
                file_put_contents($versions . '/5.7.2/akismet.php', '<?php // Akismet 5.7.2');
                symlink('5.7.2', $versions . '/latest');
                $write_plain_site($source_root . '/srv/htdocs');
                mkdir($source_root . '/srv/htdocs/wp-content/plugins', 0700, true);
                symlink('../wordpress', $source_root . '/srv/wordpress');
                symlink(
                    '../../../wordpress/plugins/akismet/latest',
                    $source_root . '/srv/htdocs/wp-content/plugins/akismet'
                );
            },
            'pull_options' => ['--follow-symlinks'],
            'change_local_tree' => $edit_add_and_delete,
            'known_failures' => [
                self::NO_OP_ROUND_TRIP => 'files-pull records the intermediate link `latest` at its path'
                    . ' through the pulled `srv/wordpress` link, `srv/wordpress/plugins/akismet/latest`, in the'
                    . ' local index (#1041 chose to keep that path). The fresh local index does not descend into'
                    . ' links and finds the link at `wordpress/plugins/akismet/latest`, so files-diff reports'
                    . ' a link to push and a deletion of `srv/wordpress/plugins`. files-push plans neither'
                    . ' only because both paths lie outside the document root.',
            ],
        ]];

        yield '--exclude-host-plugins' => [[
            'document_root' => 'site',
            'build_source' => static function (string $source_root) use ($write_plain_site): void {
                $write_plain_site($source_root . '/site');
                mkdir($source_root . '/site/wp-content/mu-plugins/wpcomsh', 0700, true);
                mkdir($source_root . '/site/wp-content/plugins/pressable-onepress-login', 0700, true);
                file_put_contents($source_root . '/site/wp-content/mu-plugins/wpcomsh-loader.php', '<?php // Host loader');
                file_put_contents($source_root . '/site/wp-content/mu-plugins/wpcomsh/plugin.php', '<?php // Host package');
                file_put_contents(
                    $source_root . '/site/wp-content/plugins/pressable-onepress-login/plugin.php',
                    '<?php // Host sign-on'
                );
            },
            'pull_options' => ['--exclude-host-plugins'],
            'change_local_tree' => $edit_add_and_delete,
            'known_failures' => [],
        ]];

        yield '--remap of wp-content' => [[
            'document_root' => 'site',
            'build_source' => static function (string $source_root) use ($write_plain_site): void {
                $write_plain_site($source_root . '/site');
            },
            'pull_options' => ['--remap', ':source:/site/wp-content', ':fs-root:/wp-content'],
            'change_local_tree' => static function (string $filesystem_root, string $local_document_root): array {
                file_put_contents($local_document_root . '/index.php', '<?php // edited locally');
                file_put_contents($filesystem_root . '/wp-content/themes/example/style.css', 'body { color: blue; }');
                return [
                    'index.php' => '<?php // edited locally',
                    'wp-content/themes/example/style.css' => 'body { color: blue; }',
                ];
            },
            'known_failures' => [
                // The no-op round trip passes only because files-push never
                // looks at the remapped directory.
                self::PUSH_THEN_PULL => 'files-push does not follow --remap: it maps local paths below'
                    . ' the local document root only, so a change in the remapped `wp-content` is never'
                    . ' sent. Making push follow --remap is outside the path notes plan (closed #414 and #415).',
            ],
        ]];
    }

    /**
     * Runs one property and applies the fixture's known-failure marker.
     *
     * @param array<string,mixed> $fixture See roundTripFixtures().
     */
    private function checkProperty(array $fixture, string $property, callable $check): void
    {
        $known_failure = $fixture['known_failures'][$property] ?? null;
        if ($known_failure === null) {
            $check();
            return;
        }
        try {
            $check();
        } catch (AssertionFailedError $failure) {
            $comparison_failure = $failure instanceof ExpectationFailedException
                ? $failure->getComparisonFailure()
                : null;
            $this->markTestIncomplete(
                'Known failure: ' . $known_failure . "\n" . $failure->getMessage()
                . ( $comparison_failure === null ? '' : $comparison_failure->getDiff() )
            );
        }
        $this->fail(
            'The ' . $property . ' property now passes, so remove its known failure: ' . $known_failure
        );
    }

    /**
     * Writes the source fixture, points the server at its document root, and
     * runs the first files-pull.
     *
     * @param array<string,mixed> $fixture See roundTripFixtures().
     * @return string Local absolute path of the source document root.
     */
    private function pullSourceFixture(array $fixture): string
    {
        $fixture['build_source']($this->source_root);
        $remote_document_root = $this->source_root . '/' . $fixture['document_root'];
        file_put_contents(
            $this->root . '/docroot-configuration.json',
            json_encode([
                'document_root' => $remote_document_root,
                'maximum_part_bytes' => 1024 * 1024,
            ], JSON_THROW_ON_ERROR)
        );
        $client = new ImportClient(
            $this->remote_reprint_api_url,
            $this->state_directory,
            $this->filesystem_root,
            ['allow_http' => true]
        );
        write_current_pull_state($client, [
            'preflight' => [
                'http_code' => 200,
                'data' => [
                    'ok' => true,
                    'path_format' => 'unix',
                    'runtime' => ['document_root' => $remote_document_root],
                    'wp_detect' => ['roots' => [['path' => $remote_document_root]]],
                    'database' => ['wp' => ['paths_urls' => [
                        'abspath' => $remote_document_root . '/',
                        'content_dir' => $remote_document_root . '/wp-content',
                    ]]],
                ],
            ],
        ]);
        $this->runFilesPull($fixture['pull_options']);
        return $this->filesystem_root . $remote_document_root;
    }

    /** @param list<string> $pull_options files-pull CLI options. */
    private function runFilesPull(array $pull_options): void
    {
        $pull_options = array_map(
            function (string $option): string {
                return str_replace(':source:', $this->source_root, $option);
            },
            $pull_options
        );
        $pull = $this->runCli(
            'files-pull',
            array_merge(['--secret=' . self::SECRET, '--progress=jsonl'], $pull_options)
        );
        $this->assertSame(0, $pull['exit'], 'files-pull failed: ' . $pull['output']);
        if (in_array('--abort', $pull_options, true)) {
            return;
        }
        $completions = array_filter(
            $this->jsonLines($pull['stdout']),
            static function (array $record): bool {
                return ( $record['type'] ?? null ) === 'lifecycle'
                    && ( $record['command'] ?? null ) === 'files-pull'
                    && ( $record['event'] ?? null ) === 'complete';
            }
        );
        $this->assertNotEmpty($completions, 'files-pull must run a pull, not report an earlier one: ' . $pull['output']);
    }

    /** @return array<string,mixed> The files-push command result. */
    private function runFilesPush(): array
    {
        $push = $this->runCli('files-push', ['--secret=' . self::SECRET, '--progress=jsonl']);
        $this->assertSame(0, $push['exit'], 'files-push failed: ' . $push['output']);
        $result = null;
        foreach ($this->jsonLines($push['stdout']) as $record) {
            if (
                ( $record['command'] ?? null ) === 'files-push'
                && isset($record['status'])
                && !isset($record['type'])
            ) {
                $result = $record;
            }
        }
        $this->assertIsArray($result, 'files-push printed no result: ' . $push['output']);
        $this->assertSame('complete', $result['status'], $push['output']);
        return $result;
    }

    /**
     * @param list<string> $options Command options after the shared ones.
     * @return array{exit:int,stdout:string,output:string}
     */
    private function runCli(string $command, array $options): array
    {
        $process = proc_open(
            array_merge([
                PHP_BINARY,
                __DIR__ . '/../../packages/reprint-client/bin/reprint-client',
                $command,
                $this->remote_reprint_api_url,
                '--allow-unsafe-http',
                '--state-dir=' . $this->state_directory,
                '--fs-root=' . $this->filesystem_root,
            ], $options),
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
            $this->root
        );
        $this->assertIsResource($process);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [
            'exit' => proc_close($process),
            'stdout' => $stdout,
            'output' => $stdout . $stderr,
        ];
    }

    /** @return list<string> files-diff actions with decoded local relative paths. */
    private function filesDiffChanges(string $stdout): array
    {
        $changes = [];
        foreach ($this->jsonLines($stdout) as $record) {
            if (( $record['command'] ?? null ) === 'files-diff' && isset($record['action'])) {
                // Shorten the temporary source root in failure messages.
                $local_relative_path = str_replace(
                    ltrim($this->source_root, '/'),
                    ':source:',
                    (string) base64_decode( (string) $record['path_b64'], true)
                );
                $changes[] = $record['action'] . ' ' . $local_relative_path
                    . ( isset($record['type']) ? ' (' . $record['type'] . ')' : '' );
            }
        }
        return $changes;
    }

    /** @return list<array<string,mixed>> */
    private function jsonLines(string $output): array
    {
        $records = [];
        foreach (preg_split('/\R/', trim($output)) ?: [] as $line) {
            $record = json_decode($line, true);
            if (is_array($record)) {
                $records[] = $record;
            }
        }
        return $records;
    }

    /**
     * Lists the paths whose snapshot entry differs.
     *
     * @param array<string,string> $before Snapshot from snapshotTree().
     * @param array<string,string> $after Snapshot from snapshotTree().
     * @return array<string,string> Change description keyed by relative path.
     */
    private function treeChanges(array $before, array $after): array
    {
        $changes = [];
        foreach ($before + $after as $relative_path => $unused) {
            $old = $before[$relative_path] ?? 'missing';
            $new = $after[$relative_path] ?? 'missing';
            if ($old !== $new) {
                $changes[$relative_path] = $old . ' => ' . $new;
            }
        }
        ksort($changes, SORT_STRING);
        return $changes;
    }

    /**
     * Describes every path below a directory without following links.
     *
     * @return array<string,string> Type and contents or link value, keyed by relative path.
     */
    private function snapshotTree(string $directory, string $relative_path = ''): array
    {
        $snapshot = [];
        $names = scandir($directory . $relative_path);
        $this->assertIsArray($names);
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $child = $relative_path . '/' . $name;
            $absolute_path = $directory . $child;
            if (is_link($absolute_path)) {
                $snapshot[$child] = 'link -> ' . readlink($absolute_path);
            } elseif (is_dir($absolute_path)) {
                $snapshot[$child] = 'dir';
                $snapshot += $this->snapshotTree($directory, $child);
            } else {
                $snapshot[$child] = 'file ' . md5_file($absolute_path);
            }
        }
        ksort($snapshot, SORT_STRING);
        return $snapshot;
    }

    private function startServer(): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0', $error_number, $error);
        $this->assertNotFalse($listener, (string) $error);
        $address = stream_socket_get_name($listener, false);
        $this->assertIsString($address);
        fclose($listener);
        $router = realpath(__DIR__ . '/../fixtures/push-endpoint-router.php');
        $this->assertIsString($router);
        $server_log = $this->root . '/server.log';
        $this->server_process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-S', $address, $router],
            [['pipe', 'r'], ['file', $server_log, 'a'], ['file', $server_log, 'a']],
            $pipes,
            dirname($router),
            array_merge($_ENV, [
                'REPRINT_PUSH_TEST_SECRET_CONFIG' => $this->root . '/secret',
                'REPRINT_PUSH_TEST_PUBLIC_KEYS_CONFIG' => $this->root . '/public-keys.json',
                'REPRINT_PUSH_TEST_AUTHORIZATION_CONFIG' => $this->root . '/push-authorization',
                'REPRINT_PUSH_TEST_MANAGED_PUSH_CONFIG' => $this->root . '/managed-push',
                'REPRINT_PUSH_TEST_CUSTOM_AUTH_CONFIG' => $this->root . '/custom-auth',
                'REPRINT_PUSH_TEST_ABSPATH' => $this->source_root,
                'REPRINT_PUSH_TEST_DOCROOT_CONFIG' => $this->root . '/docroot-configuration.json',
                'REPRINT_PUSH_TEST_DIRECTORY_CONFIG' => $this->root . '/reprint-directory',
                'REPRINT_PUSH_TEST_EXCLUDED_PATHS_CONFIG' => $this->root . '/excluded-paths.json',
            ])
        );
        $this->assertIsResource($this->server_process);
        fclose($pipes[0]);
        $deadline = microtime(true) + 5;
        do {
            $connection = @stream_socket_client('tcp://' . $address, $connect_error, $connect_error_message, 0.1);
            if (is_resource($connection)) {
                fclose($connection);
                $this->remote_reprint_api_url = 'http://' . $address . '/?reprint-api=1';
                return;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        $this->fail('The round-trip test server did not start: ' . file_get_contents($server_log));
    }

    /** Removes a tree without following links. */
    private function removeTree(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach ( (array) scandir($path) as $name) {
                if ($name !== '.' && $name !== '..') {
                    $this->removeTree($path . '/' . $name);
                }
            }
            rmdir($path);
        } elseif (is_link($path) || file_exists($path)) {
            unlink($path);
        }
    }
}
