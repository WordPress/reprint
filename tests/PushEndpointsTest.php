<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use WordPress\Reprint\Server\FileIndexProcessor;

require_once __DIR__ . '/../packages/reprint-client/bin/reprint-client';
require_once __DIR__ . '/../packages/reprint-client/src/lib/upload/class-multipart-push-stream-client.php';

final class PushEndpointsTest extends TestCase {

    private const SECRET = 'real-push-endpoint-test-secret';
    private const POST_MAX_BYTES = 8192;

    /** @var resource|null */
    private $server_process;

    /** @var resource[] */
    private array $server_pipes = [];

    /** @var array<int,ReprintProcessLock> */
    private array $sender_process_locks = [];

    private string $root;
    private string $docroot;
    private string $wordpress_root;
    private string $reprint_directory;
    private string $secret_configuration_path;
    private string $push_authorization_configuration_path;
    private string $managed_push_configuration_path;
    private string $custom_auth_configuration_path;
    private string $reprint_configuration_path;
    private string $docroot_configuration_path;
    private string $excluded_paths_configuration_path;
    private string $gate_endpoint_configuration_path;
    private string $gate_ready_path;
    private string $gate_release_path;
    private string $remote_reprint_api_url;

    /** @var list<string> CLI credential flags; empty when the key is in the state directory. */
    private array $credential_options = ['--secret=' . self::SECRET];

    protected function setUp(): void
    {
        parent::setUp();
        if (!function_exists('curl_init') || PHP_VERSION_ID < 80100) {
            $this->markTestSkipped('Push endpoint E2E requires PHP curl with CURL_READFUNC_PAUSE support.');
        }
        $this->root = sys_get_temp_dir() . '/push-endpoints-' . bin2hex(random_bytes(6));
        $this->docroot = $this->root . '/site';
        $this->wordpress_root = $this->docroot . '/__wp__';
        $this->reprint_directory = $this->root . '/reprint';
        $this->secret_configuration_path = $this->root . '/secret';
        $this->push_authorization_configuration_path = $this->root . '/push-authorization';
        $this->managed_push_configuration_path = $this->root . '/managed-push';
        $this->custom_auth_configuration_path = $this->root . '/custom-auth';
        $this->reprint_configuration_path = $this->root . '/reprint-directory';
        $this->docroot_configuration_path = $this->root . '/docroot-configuration.json';
        $this->excluded_paths_configuration_path = $this->root . '/excluded-paths.json';
        $this->gate_endpoint_configuration_path = $this->root . '/gate-endpoint';
        $this->gate_ready_path = $this->root . '/gate-ready';
        $this->gate_release_path = $this->root . '/gate-release';
        mkdir($this->wordpress_root, 0700, true);
        mkdir($this->reprint_directory, 0700, true);
        file_put_contents($this->secret_configuration_path, self::SECRET);
        file_put_contents($this->push_authorization_configuration_path, hash('sha256', self::SECRET));
        file_put_contents($this->managed_push_configuration_path, '');
        file_put_contents($this->custom_auth_configuration_path, '');
        file_put_contents($this->reprint_configuration_path, $this->reprint_directory);
        file_put_contents($this->gate_endpoint_configuration_path, '');
        $this->writeDocrootConfiguration([
            'document_root' => $this->docroot,
        ]);
        $this->writeExcludedPaths(['preserved']);
        file_put_contents($this->docroot . '/remove.txt', 'old');
        mkdir($this->docroot . '/preserved');
        file_put_contents($this->docroot . '/preserved/value.txt', 'keep');
        [$this->server_process, $this->server_pipes, $this->remote_reprint_api_url] = $this->startServer(self::POST_MAX_BYTES);
    }

    protected function tearDown(): void
    {
        $this->stopServer($this->server_process, $this->server_pipes);
        foreach ($this->sender_process_locks as $process_lock) {
            $process_lock->close();
        }
        $this->sender_process_locks = [];
        if (isset($this->root)) {
            $this->removeTree($this->root);
        }
        parent::tearDown();
    }

    public function testExistingTokenCannotUsePushEndpointsWithoutAuthorization(): void
    {
        file_put_contents($this->push_authorization_configuration_path, '');
        $push_session_id = str_repeat('0', 32);

        $authentication = $this->requestPushEndpoint(
            'not-the-server-secret',
            'POST',
            'push_create',
            $push_session_id
        );
        $this->assertSame(403, $authentication['http_code']);
        $this->assertSame('signature_mismatch', $authentication['response']['reason']);

        $requests = [
            ['POST', 'push_create', null, null],
            ['POST', 'push_upload', 'not a multipart body', 'application/octet-stream'],
            ['GET', 'push_status', null, null],
            ['POST', 'push_commit', null, null],
            ['POST', 'push_remove', null, null],
        ];
        foreach ($requests as [$method, $endpoint, $body, $content_type]) {
            $response = $this->requestPushEndpoint(
                self::SECRET,
                $method,
                $endpoint,
                $push_session_id,
                $body,
                $content_type
            );
            $this->assertSame(403, $response['http_code'], $endpoint . ': ' . $response['body']);
            $this->assertSame('rejected', $response['response']['status']);
            $this->assertSame('push_disabled', $response['response']['reason']);
        }

        $future_endpoint = $this->requestPushEndpoint(
            self::SECRET,
            'POST',
            'push_future_operation',
            $push_session_id
        );
        $this->assertSame(403, $future_endpoint['http_code']);
        $this->assertSame('push_disabled', $future_endpoint['response']['reason']);

        $overridden_commit = $this->requestPushEndpoint(
            self::SECRET,
            'POST',
            'push_commit',
            $push_session_id,
            'endpoint=push_create&push_session_id=' . str_repeat('1', 32),
            'application/x-www-form-urlencoded'
        );
        $this->assertSame(403, $overridden_commit['http_code'], $overridden_commit['body']);
        $this->assertSame('push_disabled', $overridden_commit['response']['reason']);
        $this->assertDirectoryDoesNotExist($this->reprint_directory . '/.reprint/push');
        $this->assertSame('old', file_get_contents($this->docroot . '/remove.txt'));
        $this->assertSame('keep', file_get_contents($this->docroot . '/preserved/value.txt'));
    }

    public function testLegacyQueryAliasStillRunsLegacyAndCanonicalConfigurationFilters(): void
    {
        $canonical_remote_reprint_api_url = $this->remote_reprint_api_url;
        $this->remote_reprint_api_url = str_replace(
            'reprint-api=1',
            'site-export-api=1',
            $canonical_remote_reprint_api_url
        );

        try {
            $response = $this->requestPushEndpoint(
                self::SECRET,
                'POST',
                'push_create',
                str_repeat('a', 32)
            );
        } finally {
            $this->remote_reprint_api_url = $canonical_remote_reprint_api_url;
        }

        $this->assertSame(200, $response['http_code'], $response['body']);
        $this->assertSame('created', $response['response']['status']);
    }

    public function testAuthorizedFuturePushEndpointUsesPushErrorContract(): void
    {
        $response = $this->requestPushEndpoint(
            self::SECRET,
            'POST',
            'push_future_operation',
            str_repeat('f', 32)
        );

        $this->assertSame(400, $response['http_code'], $response['body']);
        $this->assertSame('rejected', $response['response']['status']);
        $this->assertSame('invalid_request', $response['response']['reason']);
        $this->assertStringContainsString('Invalid endpoint', $response['response']['detail']);
        $this->assertArrayNotHasKey('error', $response['response']);
        $this->assertArrayNotHasKey('trace', $response['response']);
    }

    public function testCustomAuthenticationCannotBypassPushAuthorization(): void
    {
        file_put_contents($this->push_authorization_configuration_path, '');
        file_put_contents($this->custom_auth_configuration_path, 'enabled');

        $response = $this->requestPushEndpoint(
            null,
            'POST',
            'push_create',
            str_repeat('1', 32)
        );

        $this->assertSame(403, $response['http_code'], $response['body']);
        $this->assertSame('push_disabled', $response['response']['reason']);
        $this->assertDirectoryDoesNotExist($this->reprint_directory . '/.reprint/push');
    }

    public function testPersonalConsentDoesNotSurviveTokenRotation(): void
    {
        $first_push_session_id = str_repeat('2', 32);
        $first = $this->requestPushEndpoint(
            self::SECRET,
            'POST',
            'push_create',
            $first_push_session_id
        );
        $this->assertSame(200, $first['http_code'], $first['body']);

        $rotated_secret = 'rotated-push-endpoint-test-secret';
        file_put_contents($this->secret_configuration_path, $rotated_secret);
        $second_push_session_id = str_repeat('3', 32);
        $second = $this->requestPushEndpoint(
            $rotated_secret,
            'POST',
            'push_create',
            $second_push_session_id
        );

        $this->assertSame(403, $second['http_code'], $second['body']);
        $this->assertSame('push_disabled', $second['response']['reason']);
        $this->assertDirectoryDoesNotExist(
            $this->reprint_directory . '/.reprint/push/' . $second_push_session_id
        );
    }

    public function testManagedStateOverridesPersonalConsent(): void
    {
        file_put_contents($this->push_authorization_configuration_path, '');
        file_put_contents($this->managed_push_configuration_path, 'true');
        $managed_enabled = $this->requestPushEndpoint(
            self::SECRET,
            'POST',
            'push_create',
            str_repeat('4', 32)
        );
        $this->assertSame(200, $managed_enabled['http_code'], $managed_enabled['body']);

        file_put_contents($this->push_authorization_configuration_path, hash('sha256', self::SECRET));
        file_put_contents($this->managed_push_configuration_path, 'false');
        $managed_disabled = $this->requestPushEndpoint(
            self::SECRET,
            'POST',
            'push_create',
            str_repeat('5', 32)
        );
        $this->assertSame(403, $managed_disabled['http_code'], $managed_disabled['body']);
        $this->assertSame('push_disabled', $managed_disabled['response']['reason']);
        $this->assertSame(
            'Push access is disabled by the hosting provider through REPRINT_SERVER_PUSH_ENABLED.',
            $managed_disabled['response']['detail']
        );
    }

    public function testRevokedAuthorizationCannotStartCommit(): void
    {
        $client = $this->newClient(self::SECRET);
        $push_session_id = str_repeat('6', 32);
        $create = $client->send_push_request('POST', 'push_create', [
            'push_session_id' => $push_session_id,
        ], ['created']);
        $this->assertSame('complete', $create['status'], (string) json_encode($create));

        $upload = $this->sendUploadRequest($client, $push_session_id, [
            [
                'type' => 'file',
                'path' => 'must-not-install.txt',
                'total_bytes' => 4,
                'offset' => 0,
                'payload' => 'deny',
            ],
            [
                'type' => 'delete-list',
                'offset' => 0,
                'complete' => true,
                'payload' => '',
            ],
        ]);
        $this->assertSame('complete', $upload['status'], (string) json_encode($upload));

        file_put_contents($this->push_authorization_configuration_path, '');
        $commit = $this->requestPushEndpoint(
            self::SECRET,
            'POST',
            'push_commit',
            $push_session_id
        );

        $this->assertSame(403, $commit['http_code'], $commit['body']);
        $this->assertSame('push_disabled', $commit['response']['reason']);
        $push_directory = $this->reprint_directory . '/.reprint/push/' . $push_session_id;
        $this->assertFileDoesNotExist($push_directory . '/commit.json');
        $this->assertFileDoesNotExist($this->reprint_directory . '/.reprint/push/commit-state');
        $this->assertFileDoesNotExist($this->docroot . '/.maintenance');
        $this->assertFileDoesNotExist($this->docroot . '/must-not-install.txt');
        $this->assertSame('old', file_get_contents($this->docroot . '/remove.txt'));
    }

    public function testRevokedAuthorizationAllowsDurableCommitRecovery(): void
    {
        $client = $this->newClient(self::SECRET);
        $push_session_id = str_repeat('7', 32);
        $create = $client->send_push_request('POST', 'push_create', [
            'push_session_id' => $push_session_id,
        ], ['created']);
        $this->assertSame('complete', $create['status'], (string) json_encode($create));

        $upload = $this->sendUploadRequest($client, $push_session_id, [
            [
                'type' => 'file',
                'path' => 'installed.txt',
                'total_bytes' => 4,
                'offset' => 0,
                'payload' => 'new!',
            ],
            [
                'type' => 'delete-list',
                'offset' => 0,
                'complete' => true,
                'payload' => '',
            ],
        ]);
        $this->assertSame('complete', $upload['status'], (string) json_encode($upload));

        $commit_before_revocation = null;
        for ($request = 0; $request < 10; ++$request) {
            $commit_before_revocation = $client->send_push_request('POST', 'push_commit', [
                'push_session_id' => $push_session_id,
            ], ['accepted']);
            $this->assertSame('complete', $commit_before_revocation['status'], (string) json_encode($commit_before_revocation));
            if (is_file($this->docroot . '/installed.txt')) {
                break;
            }
        }
        $this->assertIsArray($commit_before_revocation);
        $this->assertTrue($commit_before_revocation['response']['send_next_request']);
        $this->assertSame('new!', file_get_contents($this->docroot . '/installed.txt'));
        $this->assertFileExists($this->docroot . '/.maintenance');

        file_put_contents($this->push_authorization_configuration_path, '');
        do {
            $commit = $client->send_push_request('POST', 'push_commit', [
                'push_session_id' => $push_session_id,
            ], ['accepted']);
            $this->assertSame('complete', $commit['status'], (string) json_encode($commit));
        } while ($commit['response']['send_next_request']);

        $this->assertSame('complete', $commit['response']['phase']);
        $this->assertFileDoesNotExist($this->docroot . '/.maintenance');
        $this->assertFileDoesNotExist($this->reprint_directory . '/.reprint/push/commit-state');
    }

    public function testPersonalOptInEnablesSignedEndpointsReceiveManyChangesCommitAndRemove(): void
    {
        $client = $this->newClient(self::SECRET);
        $push_session_id = str_repeat('a', 32);

        $create = $client->send_push_request('POST', 'push_create', [
            'push_session_id' => $push_session_id,
        ], ['created']);
        $this->assertSame('complete', $create['status'], (string) json_encode($create));
        $this->assertSame('created', $create['response']['status']);
        $this->assertSame($push_session_id, $create['response']['push_session_id']);
        $this->assertSame(4, $create['response']['max_part_bytes']);
        $this->assertSame(self::POST_MAX_BYTES, $create['response']['post_max_bytes']);
        $this->assertSame(200, $create['response']['http_code']);
        $client->set_max_part_bytes($create['response']['max_part_bytes']);
        $client->apply_reported_limits([$create['response']['post_max_bytes']]);

        $this->assertTrue($client->start_upload_request($push_session_id));
        $this->assertTrue($client->send_part([
            'type' => 'file',
            'path' => 'nested/file.bin',
            'total_bytes' => 8,
            'offset' => 0,
            'payload' => "ab\0c",
        ]));
        $this->assertTrue($client->send_part([
            'type' => 'file',
            'path' => 'nested/file.bin',
            'total_bytes' => 8,
            'offset' => 4,
            'payload' => 'defg',
        ]));
        $this->assertTrue($client->send_part([
            'type' => 'directory',
            'path' => 'empty-directory',
            'payload' => '',
        ]));
        $this->assertTrue($client->send_part([
            'type' => 'symlink',
            'path' => 'file-link',
            'target' => 'nested/file.bin',
            'payload' => '',
        ]));
        $delete_payload = "remove.txt\0";
        $delete_offset = 0;
        foreach (str_split($delete_payload, 4) as $delete_piece) {
            $this->assertTrue($client->send_part([
                'type' => 'delete-list',
                'offset' => $delete_offset,
                'payload' => $delete_piece,
            ]));
            $delete_offset += strlen($delete_piece);
        }
        $this->assertTrue($client->send_part([
            'type' => 'delete-list',
            'offset' => $delete_offset,
            'complete' => true,
            'payload' => '',
        ]));
        $upload = $client->finish_request();
        $this->assertSame('complete', $upload['status'], (string) json_encode($upload));
        $this->assertSame([
            'status' => 'accepted',
            'push_session_id' => $push_session_id,
            'changes_accepted' => 8,
            'last_change' => [
                'state' => 'complete',
                'type' => 'delete-list',
                'accepted_bytes' => strlen($delete_payload),
            ],
            'http_code' => 200,
        ], $upload['response']);

        $status = $client->send_push_request('GET', 'push_status', [
            'push_session_id' => $push_session_id,
            'path_b64' => base64_encode('nested/file.bin'),
        ], ['accepted']);
        $this->assertSame('complete', $status['status'], (string) json_encode($status));
        $this->assertSame([
            'status' => 'accepted',
            'push_session_id' => $push_session_id,
            'phase' => 'receiving_work',
            'work_deletes_bytes' => strlen($delete_payload),
            'work_deletes_complete' => true,
            'path' => [
                'path_b64' => base64_encode('nested/file.bin'),
                'state' => 'complete',
                'type' => 'file',
                'accepted_bytes' => 8,
            ],
            'http_code' => 200,
        ], $status['response']);

        $commit_requests = 0;
        do {
            $commit = $client->send_push_request('POST', 'push_commit', [
                'push_session_id' => $push_session_id,
            ], ['accepted']);
            $this->assertSame('complete', $commit['status'], (string) json_encode($commit));
            $this->assertSame([
                'status',
                'push_session_id',
                'phase',
                'send_next_request',
                'entries_processed',
                'http_code',
            ], array_keys($commit['response']));
            $this->assertSame('accepted', $commit['response']['status']);
            $this->assertSame($push_session_id, $commit['response']['push_session_id']);
            $this->assertContains($commit['response']['phase'], ['deleting_files', 'installing_files', 'complete']);
            $this->assertIsBool($commit['response']['send_next_request']);
            $this->assertIsInt($commit['response']['entries_processed']);
            $this->assertSame(200, $commit['response']['http_code']);
            ++$commit_requests;
        } while ($commit['response']['send_next_request']);

        $this->assertGreaterThan(1, $commit_requests, 'The one-entry endpoint budget must require repeated commit calls.');
        $this->assertSame('complete', $commit['response']['phase']);
        $this->assertFileDoesNotExist($this->docroot . '/remove.txt');
        $this->assertSame("ab\0cdefg", file_get_contents($this->docroot . '/nested/file.bin'));
        $this->assertDirectoryExists($this->docroot . '/empty-directory');
        $this->assertSame([], array_values(array_diff(scandir($this->docroot . '/empty-directory') ?: [], ['.', '..'])));
        $this->assertTrue(is_link($this->docroot . '/file-link'));
        $this->assertSame('nested/file.bin', readlink($this->docroot . '/file-link'));
        $this->assertSame('keep', file_get_contents($this->docroot . '/preserved/value.txt'));
        $this->assertFileDoesNotExist($this->wordpress_root . '/nested/file.bin');
        $this->assertDirectoryDoesNotExist($this->wordpress_root . '/empty-directory');
        $this->assertDirectoryExists($this->reprint_directory . '/.reprint/push/' . $push_session_id);
        $this->assertSame(dirname($this->docroot), dirname($this->reprint_directory));

        do {
            $remove = $client->send_push_request('POST', 'push_remove', [
                'push_session_id' => $push_session_id,
            ], ['accepted']);
            $this->assertSame('complete', $remove['status'], (string) json_encode($remove));
            $this->assertSame([
                'status' => 'accepted',
                'push_session_id' => $push_session_id,
                'removed' => $remove['response']['removed'],
                'http_code' => 200,
            ], $remove['response']);
        } while (!$remove['response']['removed']);
        $push_directory = $this->reprint_directory . '/.reprint/push/' . $push_session_id;
        clearstatcache(true, $push_directory);
        $this->assertDirectoryDoesNotExist($push_directory);
    }

    public function testPushRemoveReportsCreateRemoveLockContentionWithoutRenamingTheLiveDirectory(): void
    {
        $client = $this->newClient(self::SECRET);
        $push_session_id = str_repeat('c', 32);
        $create = $client->send_push_request('POST', 'push_create', [
            'push_session_id' => $push_session_id,
        ], ['created']);
        $this->assertSame('complete', $create['status'], (string) json_encode($create));
        $push_directory = $this->reprint_directory . '/.reprint/push/' . $push_session_id;
        $push_sessions_directory = dirname($push_directory);
        $lock_process = $this->startLockProcess($push_sessions_directory . '/create-remove.lock');

        try {
            $remove = $client->send_push_request('POST', 'push_remove', [
                'push_session_id' => $push_session_id,
            ], ['accepted']);
        } finally {
            $this->stopLockProcess($lock_process);
        }

        $this->assertSame('retry', $remove['status'], (string) json_encode($remove));
        $this->assertSame('lock_acquisition_failure', $remove['reason']);
        $this->assertSame(423, $remove['response']['http_code']);
        clearstatcache(true, $push_directory);
        $this->assertDirectoryExists($push_directory);
        $this->assertDirectoryDoesNotExist($push_sessions_directory . '/.removing-' . $push_session_id);
    }

    public function testRemovalTombstoneBlocksCreateAndConvergesThroughHttpEndpoints(): void
    {
        $client = $this->newClient(self::SECRET);
        $push_session_id = str_repeat('d', 32);
        $create = $client->send_push_request('POST', 'push_create', [
            'push_session_id' => $push_session_id,
        ], ['created']);
        $this->assertSame('complete', $create['status'], (string) json_encode($create));

        $directory_parts = [];
        for ($index = 0; $index < 270; ++$index) {
            $directory_parts[] = [
                'type' => 'directory',
                'path' => 'remove-entry-' . $index,
                'payload' => '',
            ];
            if (count($directory_parts) === 15 || $index === 269) {
                $upload = $this->sendUploadRequest($client, $push_session_id, $directory_parts);
                $this->assertSame('complete', $upload['status'], (string) json_encode($upload));
                $this->assertSame(count($directory_parts), $upload['parts_sent']);
                $directory_parts = [];
            }
        }

        $push_directory = $this->reprint_directory . '/.reprint/push/' . $push_session_id;
        $push_sessions_directory = dirname($push_directory);
        $tombstone = $push_sessions_directory . '/.removing-' . $push_session_id;
        $first_remove = $client->send_push_request('POST', 'push_remove', [
            'push_session_id' => $push_session_id,
        ], ['accepted']);
        $this->assertSame('complete', $first_remove['status'], (string) json_encode($first_remove));
        $this->assertSame([
            'status' => 'accepted',
            'push_session_id' => $push_session_id,
            'removed' => false,
            'http_code' => 200,
        ], $first_remove['response']);
        clearstatcache(true, $push_directory);
        clearstatcache(true, $tombstone);
        $this->assertDirectoryDoesNotExist($push_directory);
        $this->assertDirectoryExists($tombstone);

        $blocked_create = $client->send_push_request('POST', 'push_create', [
            'push_session_id' => $push_session_id,
        ], ['created']);
        $this->assertSame('retry', $blocked_create['status'], (string) json_encode($blocked_create));
        $this->assertSame('lock_acquisition_failure', $blocked_create['reason']);
        $this->assertSame(423, $blocked_create['response']['http_code']);
        clearstatcache(true, $push_directory);
        clearstatcache(true, $tombstone);
        $this->assertDirectoryDoesNotExist($push_directory);
        $this->assertDirectoryExists($tombstone);

        $lock_process = $this->startLockProcess($push_sessions_directory . '/create-remove.lock');
        try {
            $blocked_remove = $client->send_push_request('POST', 'push_remove', [
                'push_session_id' => $push_session_id,
            ], ['accepted']);
        } finally {
            $this->stopLockProcess($lock_process);
        }
        $this->assertSame('retry', $blocked_remove['status'], (string) json_encode($blocked_remove));
        $this->assertSame('lock_acquisition_failure', $blocked_remove['reason']);
        $this->assertSame(423, $blocked_remove['response']['http_code']);
        clearstatcache(true, $tombstone);
        $this->assertDirectoryExists($tombstone);

        $remove_requests = 0;
        do {
            $remove = $client->send_push_request('POST', 'push_remove', [
                'push_session_id' => $push_session_id,
            ], ['accepted']);
            ++$remove_requests;
            $this->assertLessThan(10, $remove_requests, 'Bounded HTTP removal did not converge.');
            $this->assertSame('complete', $remove['status'], (string) json_encode($remove));
            $this->assertSame([
                'status' => 'accepted',
                'push_session_id' => $push_session_id,
                'removed' => $remove['response']['removed'],
                'http_code' => 200,
            ], $remove['response']);
        } while (!$remove['response']['removed']);

        $repeated_remove = $client->send_push_request('POST', 'push_remove', [
            'push_session_id' => $push_session_id,
        ], ['accepted']);
        $this->assertSame('complete', $repeated_remove['status'], (string) json_encode($repeated_remove));
        $this->assertSame([
            'status' => 'accepted',
            'push_session_id' => $push_session_id,
            'removed' => true,
            'http_code' => 200,
        ], $repeated_remove['response']);
        clearstatcache(true, $tombstone);
        $this->assertDirectoryDoesNotExist($tombstone);

        $recreated = $client->send_push_request('POST', 'push_create', [
            'push_session_id' => $push_session_id,
        ], ['created']);
        $this->assertSame('complete', $recreated['status'], (string) json_encode($recreated));
        $this->assertSame(200, $recreated['response']['http_code']);
        clearstatcache(true, $push_directory);
        $this->assertDirectoryExists($push_directory);
    }

    public function testPushCreateReportsNormalizedExcludedPathsWhenCreatingAndReopening(): void
    {
        $excluded_paths = [
            'z-last',
            "non-utf8-\xff",
            'a-first',
            'z-last',
        ];
        $this->writeExcludedPaths($excluded_paths);
        $expected_excluded_paths_b64 = array_map('base64_encode', [
            'a-first',
            "non-utf8-\xff",
            'z-last',
        ]);
        $client = $this->newClient(self::SECRET);
        $push_session_id = str_repeat('1', 32);

        $created = $client->send_push_request('POST', 'push_create', [
            'push_session_id' => $push_session_id,
        ], ['created']);
        $reopened = $client->send_push_request('POST', 'push_create', [
            'push_session_id' => $push_session_id,
        ], ['created']);

        $expected_response = [
            'status' => 'created',
            'push_session_id' => $push_session_id,
            'max_part_bytes' => 4,
            'post_max_bytes' => self::POST_MAX_BYTES,
            'excluded_paths_b64' => $expected_excluded_paths_b64,
            'http_code' => 200,
        ];
        $this->assertSame('complete', $created['status'], (string) json_encode($created));
        $this->assertSame($expected_response, $created['response']);
        $this->assertSame('complete', $reopened['status'], (string) json_encode($reopened));
        $this->assertSame($expected_response, $reopened['response']);
        $push_metadata = json_decode(
            (string) file_get_contents($this->reprint_directory . '/.reprint/push/' . $push_session_id . '/push.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $this->assertSame($expected_excluded_paths_b64, $push_metadata['excluded_paths_b64']);
    }

    public function testPushCreateReportsTheActiveCommitBeforeCreatingAnotherSession(): void
    {
        $client = $this->newClient(self::SECRET);
        $committing_push_session_id = str_repeat('3', 32);
        $next_push_session_id = str_repeat('4', 32);

        $create = $client->send_push_request('POST', 'push_create', [
            'push_session_id' => $committing_push_session_id,
        ], ['created']);
        $this->assertSame('complete', $create['status'], (string) json_encode($create));
        $upload = $this->sendUploadRequest($client, $committing_push_session_id, [
            [
                'type' => 'file',
                'path' => 'installed.txt',
                'total_bytes' => 4,
                'offset' => 0,
                'payload' => 'new!',
            ],
            [
                'type' => 'delete-list',
                'offset' => 0,
                'complete' => true,
                'payload' => '',
            ],
        ]);
        $this->assertSame('complete', $upload['status'], (string) json_encode($upload));
        $commit = $client->send_push_request('POST', 'push_commit', [
            'push_session_id' => $committing_push_session_id,
        ], ['accepted']);
        $this->assertSame('complete', $commit['status'], (string) json_encode($commit));
        $this->assertTrue($commit['response']['send_next_request']);

        $create_while_committing = $client->send_push_request('POST', 'push_create', [
            'push_session_id' => $next_push_session_id,
        ], ['created']);

        $this->assertSame('failed', $create_while_committing['status'], (string) json_encode($create_while_committing));
        $this->assertSame('commit_required', $create_while_committing['reason']);
        $this->assertSame(
            $committing_push_session_id,
            $create_while_committing['response']['blocking_push_session_id']
        );
        $this->assertSame(
            'Push session ' . $committing_push_session_id . ' must finish committing this document root before another push session can start.',
            $create_while_committing['detail']
        );
        $this->assertSame(409, $create_while_committing['response']['http_code']);
        $this->assertDirectoryDoesNotExist(
            $this->reprint_directory . '/.reprint/push/' . $next_push_session_id
        );
    }

    public function testPushCreateRejectsCorruptCommitOwnerState(): void
    {
        $push_sessions_directory = $this->reprint_directory . '/.reprint/push';
        mkdir($push_sessions_directory, 0700, true);
        file_put_contents($push_sessions_directory . '/commit-state', "not-a-push-session\n");

        $client = $this->newClient(self::SECRET);
        $push_session_id = str_repeat('4', 32);
        $result = $client->send_push_request('POST', 'push_create', [
            'push_session_id' => $push_session_id,
        ], ['created']);

        $this->assertSame('failed', $result['status'], (string) json_encode($result));
        $this->assertSame('corrupted_push_state', $result['reason']);
        $this->assertSame(
            'Reprint cannot identify the active push commit because its commit-state marker is malformed.',
            $result['detail']
        );
        $this->assertDirectoryDoesNotExist($push_sessions_directory . '/' . $push_session_id);
    }

    /** A target refusal must name a usable blocking push session before it is saved. */
    public function testSenderRejectsMalformedBlockingPushSessionIds(): void
    {
        $responses = [[], ['blocking_push_session_id' => null], ['blocking_push_session_id' => 17],
            ['blocking_push_session_id' => []], ['blocking_push_session_id' => 'short'],
            ['blocking_push_session_id' => str_repeat('z', 32)]];
        foreach ($responses as $number => $fields) {
            file_put_contents($this->root . '/response-overrides.json', json_encode([
                'push_create' => ['status' => 'error', 'reason' => 'commit_required'] + $fields,
            ]));
            $local_docroot = $this->root . '/malformed-local-' . $number;
            $push_state_directory = $this->root . '/malformed-state-' . $number;
            mkdir($local_docroot);
            $options = $this->senderOptions($local_docroot, $push_state_directory);
            $sender = $this->startSender($options);
            try {
                $this->assertFalse($sender->next_step());
                $this->assertSame('failed', $sender->get_status());
                $this->assertSame('unexpected_response', $sender->get_reason());
                $this->assertStringContainsString('blocking_push_session_id', $sender->get_detail());
                $this->assertSame('creating', $sender->get_phase());
                $this->assertFalse($sender->next_step());
                $state = $this->loadActiveState($push_state_directory);
                $this->assertSame('creating', $state['phase']);
                $this->assertNull($state['blocking_push_session_id']);
            } finally {
                $this->closeSender($sender);
            }
            unlink($this->root . '/response-overrides.json');
            $sender = $this->resumeSender($options);
            try {
                $this->assertTrue($sender->next_step());
                $this->assertSame('starting_plan', $sender->get_phase());
            } finally {
                $this->closeSender($sender);
            }
        }
    }

    /** A missing target session ends this run and returns the durable phase to creating. */
    public function testSenderCanResumeAfterTheBlockingPushSessionIsNotFound(): void
    {
        file_put_contents($this->root . '/response-overrides.json', json_encode([
            'push_create' => ['status' => 'error', 'reason' => 'commit_required',
                'blocking_push_session_id' => str_repeat('e', 32)],
        ]));
        $local_docroot = $this->root . '/missing-blocking-local';
        $push_state_directory = $this->root . '/missing-blocking-state';
        mkdir($local_docroot);
        $options = $this->senderOptions($local_docroot, $push_state_directory);
        $sender = $this->startSender($options);
        try {
            $this->assertTrue($sender->next_step());
            $this->assertSame('finishing_previous_commit', $sender->get_phase());
            unlink($this->root . '/response-overrides.json');
            $this->assertFalse($sender->next_step());
            $this->assertSame('push_not_found', $sender->get_reason());
            $this->assertSame('creating', $sender->get_phase());
            $this->assertFalse($sender->next_step());
            $state = $this->loadActiveState($push_state_directory);
            $this->assertSame('creating', $state['phase']);
            $this->assertNull($state['blocking_push_session_id']);
        } finally {
            $this->closeSender($sender);
        }
        $sender = $this->resumeSender($options);
        try {
            $this->assertTrue($sender->next_step());
            $this->assertSame('starting_plan', $sender->get_phase());
            $this->assertSame("push_create\npush_commit\npush_create\n", file_get_contents($this->root . '/request.log'));
        } finally {
            $this->closeSender($sender);
        }
    }

    /** Local abort leaves the live target session intact and sends no HTTP request. */
    public function testFilesPushAbortDoesNotContactTheTarget(): void
    {
        $local_docroot = $this->root . '/abort-local';
        $state_directory = $this->root . '/abort-cli-state';
        mkdir($local_docroot);
        mkdir($state_directory);
        file_put_contents($local_docroot . '/next.txt', 'next');
        $push_state_directory = $this->filesPushStateDirectory($state_directory);
        $sender = $this->startSender($this->senderOptions($local_docroot, $push_state_directory));
        try {
            $this->assertTrue($sender->next_step());
            $this->assertSame('starting_plan', $sender->get_phase());
            $push_session_id = $this->loadActiveState($push_state_directory)['push_session_id'];
        } finally {
            $this->closeSender($sender);
        }
        $request_log = file_get_contents($this->root . '/request.log');
        $this->credential_options = [];
        $aborted = $this->runFilesPushCli($local_docroot, $state_directory, [], '/', ['--abort']);
        $this->assertSame(0, $aborted['exit'], $aborted['output']);
        $this->assertSame('aborted', $this->lastCliCommandResult($aborted['stdout'])['status']);
        $this->assertSame($request_log, file_get_contents($this->root . '/request.log'));
        $this->assertNull($this->loadActiveState($push_state_directory));
        $this->assertDirectoryDoesNotExist($push_state_directory . '/plan');
        $this->assertDirectoryExists($this->reprint_directory . '/.reprint/push/' . $push_session_id);
        $this->assertSame('old', file_get_contents($this->docroot . '/remove.txt'));
        $this->assertFileDoesNotExist($this->docroot . '/next.txt');
    }

    /** Older senders stored the unvalidated target field in this phase. */
    public function testSenderResumesLegacyInvalidBlockingPushSessionState(): void
    {
        foreach ([null, 17, [], 'short', str_repeat('z', 32)] as $number => $blocking_push_session_id) {
            $local_docroot = $this->root . '/legacy-blocking-local-' . $number;
            $push_state_directory = $this->root . '/legacy-blocking-state-' . $number;
            mkdir($local_docroot);
            $options = $this->senderOptions($local_docroot, $push_state_directory);
            $sender = $this->startSender($options);
            $this->closeSender($sender);
            $state = $this->loadActiveState($push_state_directory);
            // This is the record the old create_push_session() writer produced
            // after a commit_required response containing the value above.
            $state['phase'] = 'finishing_previous_commit';
            $state['blocking_push_session_id'] = $blocking_push_session_id;
            file_put_contents($push_state_directory . '/sender.json', json_encode($state));
            $sender = $this->resumeSender($options);
            try {
                $this->assertTrue($sender->next_step());
                $this->assertSame('creating', $sender->get_phase());
                $this->assertFileDoesNotExist($this->root . '/request.log');
                $this->assertNull($this->loadActiveState($push_state_directory)['blocking_push_session_id']);
            } finally {
                $this->closeSender($sender);
            }
        }
    }

    public function testHighLevelSenderFinishesPreviousCommitBeforeCreatingItsPushSession(): void
    {
        $client = $this->newClient(self::SECRET);
        $blocking_push_session_id = str_repeat('5', 32);

        $create = $client->send_push_request('POST', 'push_create', [
            'push_session_id' => $blocking_push_session_id,
        ], ['created']);
        $this->assertSame('complete', $create['status'], (string) json_encode($create));
        $upload = $this->sendUploadRequest($client, $blocking_push_session_id, [
            [
                'type' => 'file',
                'path' => 'blocking.txt',
                'total_bytes' => 4,
                'offset' => 0,
                'payload' => 'hold',
            ],
            [
                'type' => 'delete-list',
                'offset' => 0,
                'complete' => true,
                'payload' => '',
            ],
        ]);
        $this->assertSame('complete', $upload['status'], (string) json_encode($upload));
        $commit = $client->send_push_request('POST', 'push_commit', [
            'push_session_id' => $blocking_push_session_id,
        ], ['accepted']);
        $this->assertSame('complete', $commit['status'], (string) json_encode($commit));
        $this->assertTrue($commit['response']['send_next_request']);

        $local_docroot = $this->root . '/next-local-docroot';
        $push_state_directory = $this->root . '/next-sender-state';
        mkdir($local_docroot, 0700, true);
        file_put_contents($local_docroot . '/next.txt', 'next');
        $options = $this->senderOptions($local_docroot, $push_state_directory);

        $sender = $this->startSender($options);
        $initial_state = $this->loadActiveState($push_state_directory);
        $this->assertIsArray($initial_state);
        $current_push_session_id = $initial_state['push_session_id'];
        try {
            $this->assertTrue($sender->next_step());
            $this->assertSame('finishing_previous_commit', $sender->get_phase());
            $state = $this->loadActiveState($push_state_directory);
            $this->assertIsArray($state);
            $this->assertSame($current_push_session_id, $state['push_session_id']);
            $this->assertSame($blocking_push_session_id, $state['blocking_push_session_id']);
        } finally {
            $this->closeSender($sender);
        }

        $resumed_sender = $this->resumeSender($options);
        try {
            $this->assertTrue($resumed_sender->next_step());
            $this->assertSame('finishing_previous_commit', $resumed_sender->get_phase());
        } finally {
            $this->closeSender($resumed_sender);
        }

        $state = $this->loadActiveState($push_state_directory);
        $this->assertIsArray($state);
        $this->assertSame($blocking_push_session_id, $state['blocking_push_session_id']);
        $result = $this->runSender($local_docroot, $push_state_directory);

        $this->assertSame('complete', $result['status'], (string) json_encode($result));
        $this->assertSame('hold', file_get_contents($this->docroot . '/blocking.txt'));
        $this->assertSame('next', file_get_contents($this->docroot . '/next.txt'));
        $this->assertNull($this->loadActiveState($push_state_directory));
    }

    public function testUploadAndMissingPathStatusExposeOnlyDocumentedFields(): void
    {
        $client = $this->newClient(self::SECRET);
        $push_session_id = str_repeat('b', 32);
        $create = $client->send_push_request('POST', 'push_create', [
            'push_session_id' => $push_session_id,
        ], ['created']);
        $this->assertSame('complete', $create['status'], (string) json_encode($create));

        $upload = $this->sendUploadRequest($client, $push_session_id, [[
            'type' => 'file',
            'path' => 'value.txt',
            'total_bytes' => 1,
            'offset' => 0,
            'payload' => 'x',
        ]]);
        $this->assertSame('complete', $upload['status'], (string) json_encode($upload));
        $this->assertSame([
            'status' => 'accepted',
            'push_session_id' => $push_session_id,
            'changes_accepted' => 1,
            'last_change' => [
                'path_b64' => base64_encode('value.txt'),
                'state' => 'complete',
                'type' => 'file',
                'accepted_bytes' => 1,
            ],
            'http_code' => 200,
        ], $upload['response']);

        $status = $client->send_push_request('GET', 'push_status', [
            'push_session_id' => $push_session_id,
            'path_b64' => base64_encode('missing.txt'),
        ], ['accepted']);
        $this->assertSame('complete', $status['status'], (string) json_encode($status));
        $this->assertSame([
            'status' => 'accepted',
            'push_session_id' => $push_session_id,
            'phase' => 'receiving_work',
            'work_deletes_bytes' => 0,
            'work_deletes_complete' => false,
            'path' => [
                'path_b64' => base64_encode('missing.txt'),
                'state' => 'missing',
                'accepted_bytes' => 0,
            ],
            'http_code' => 200,
        ], $status['response']);
    }

    public function testUploadReportsDeclaredRequestBodyLimitOn413(): void
    {
        $push_session_id = str_repeat('d', 32);
        $url = $this->remote_reprint_api_url . '&endpoint=push_upload&push_session_id=' . $push_session_id;
        $headers = ( new Site_Export_HMAC_Client(self::SECRET) )->get_envelope_auth_headers('POST', $url);
        $curl_headers = ['Content-Type: multipart/mixed; boundary=oversized-endpoint-test'];
        foreach ($headers as $name => $value) {
            $curl_headers[] = $name . ': ' . $value;
        }
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => str_repeat('x', self::POST_MAX_BYTES + 1),
            CURLOPT_HTTPHEADER => $curl_headers,
            CURLOPT_RETURNTRANSFER => true,
        ]);
        $body = curl_exec($handle);
        $this->assertIsString($body);
        $this->assertSame(413, curl_getinfo($handle, CURLINFO_HTTP_CODE), $body);

        $this->assertSame([
            'status' => 'rejected',
            'reason' => 'request_too_large',
            'detail' => 'The decoded request body declares 8193 bytes, exceeding the target post_max_size of 8192 bytes.',
            'post_max_bytes' => self::POST_MAX_BYTES,
        ], json_decode($body, true, 512, JSON_THROW_ON_ERROR));
    }

    public function testChunkedUploadEnforcesDecodedRequestBodyLimitWhileStreaming(): void
    {
        $client = $this->newClient(self::SECRET);
        $push_session_id = str_repeat('f', 32);
        $create = $client->send_push_request('POST', 'push_create', [
            'push_session_id' => $push_session_id,
        ], ['created']);
        $this->assertSame('complete', $create['status'], (string) json_encode($create));
        $this->assertSame(self::POST_MAX_BYTES, $create['response']['post_max_bytes']);

        // MultipartPushStreamClient uses CURLOPT_UPLOAD without a known body
        // length, so this reaches the production router as chunked transport.
        $this->assertTrue($client->start_upload_request($push_session_id));
        for ($part = 0; $part < 200; ++$part) {
            if (!$client->send_part([
                'type' => 'directory',
                'path' => 'request-limit-' . $part,
                'payload' => '',
            ])) {
                break;
            }
        }

        $upload = $client->finish_request();
        $this->assertGreaterThan(self::POST_MAX_BYTES, $upload['body_bytes_sent']);
        $this->assertSame('request_too_large', $upload['reason'], (string) json_encode($upload));
        $this->assertSame('The decoded request body reached 8193 bytes, exceeding the target post_max_size of 8192 bytes.', $upload['detail']);
        $this->assertSame([
            'status' => 'rejected',
            'reason' => 'request_too_large',
            'detail' => 'The decoded request body reached 8193 bytes, exceeding the target post_max_size of 8192 bytes.',
            'observed_request_body_bytes' => self::POST_MAX_BYTES + 1,
            'post_max_bytes' => self::POST_MAX_BYTES,
        ], $upload['response']);
    }

    public function testChunkedUploadDistinguishesEofTrailingDataAndRequestLimitAtTheFragmentBoundary(): void
    {
        $maximum_request_body_bytes = \WordPress\Reprint\Server\MultipartProcessor::MAX_INPUT_FRAGMENT_BYTES;
        $this->writeDocrootConfiguration([
            'document_root' => $this->docroot,
            'maximum_part_bytes' => $maximum_request_body_bytes,
        ]);
        [$server_process, $server_pipes, $remote_reprint_api_url] = $this->startServer($maximum_request_body_bytes);

        try {
            $client = $this->newClient(self::SECRET, $remote_reprint_api_url);
            $clean_push_session_id = str_repeat('0', 32);
            $clean_create = $client->send_push_request('POST', 'push_create', [
                'push_session_id' => $clean_push_session_id,
            ], ['created']);
            $this->assertSame('complete', $clean_create['status'], (string) json_encode($clean_create));
            $this->assertSame($maximum_request_body_bytes, $clean_create['response']['post_max_bytes']);

            $boundary = 'endpoint-fragment-limit';
            $suffix = "\r\n--" . $boundary . "--\r\n";
            $payload_bytes = $maximum_request_body_bytes;
            do {
                $previous_payload_bytes = $payload_bytes;
                $prefix = '--' . $boundary . "\r\n"
                    . "X-Chunk-Type: file\r\n"
                    . 'X-File-Path: ' . base64_encode('fragment-limit.bin') . "\r\n"
                    . 'X-File-Size: ' . $payload_bytes . "\r\n"
                    . "X-Chunk-Offset: 0\r\n"
                    . 'Content-Length: ' . $payload_bytes . "\r\n\r\n";
                $payload_bytes = $maximum_request_body_bytes - strlen($prefix) - strlen($suffix);
            } while ($payload_bytes !== $previous_payload_bytes);
            $multipart_body = $prefix . str_repeat('x', $payload_bytes) . $suffix;
            $this->assertSame($maximum_request_body_bytes, strlen($multipart_body));

            $clean_upload = $this->sendChunkedUploadRequest(
                $remote_reprint_api_url,
                $clean_push_session_id,
                $boundary,
                $multipart_body
            );
            $this->assertSame(200, $clean_upload['http_code'], (string) json_encode($clean_upload));
            $this->assertSame('accepted', $clean_upload['response']['status']);

            $over_limit_push_session_id = str_repeat('1', 32);
            $over_limit_create = $client->send_push_request('POST', 'push_create', [
                'push_session_id' => $over_limit_push_session_id,
            ], ['created']);
            $this->assertSame('complete', $over_limit_create['status'], (string) json_encode($over_limit_create));
            $over_limit_upload = $this->sendChunkedUploadRequest(
                $remote_reprint_api_url,
                $over_limit_push_session_id,
                $boundary,
                $multipart_body,
                'y'
            );
            $this->assertSame(413, $over_limit_upload['http_code'], (string) json_encode($over_limit_upload));
            $this->assertSame('rejected', $over_limit_upload['response']['status']);
            $this->assertSame('request_too_large', $over_limit_upload['response']['reason']);
            $this->assertSame($maximum_request_body_bytes + 1, $over_limit_upload['response']['observed_request_body_bytes']);
            $this->assertSame($maximum_request_body_bytes, $over_limit_upload['response']['post_max_bytes']);
        } finally {
            $this->stopServer($server_process, $server_pipes);
        }

        $larger_maximum_request_body_bytes = $maximum_request_body_bytes * 2;
        [$server_process, $server_pipes, $remote_reprint_api_url] = $this->startServer($larger_maximum_request_body_bytes);
        try {
            $client = $this->newClient(self::SECRET, $remote_reprint_api_url);
            $trailing_byte_push_session_id = str_repeat('2', 32);
            $create = $client->send_push_request('POST', 'push_create', [
                'push_session_id' => $trailing_byte_push_session_id,
            ], ['created']);
            $this->assertSame('complete', $create['status'], (string) json_encode($create));
            $this->assertSame($larger_maximum_request_body_bytes, $create['response']['post_max_bytes']);

            $trailing_byte_upload = $this->sendChunkedUploadRequest(
                $remote_reprint_api_url,
                $trailing_byte_push_session_id,
                $boundary,
                $multipart_body,
                'y'
            );
            $this->assertSame(400, $trailing_byte_upload['http_code'], (string) json_encode($trailing_byte_upload));
            $this->assertSame('rejected', $trailing_byte_upload['response']['status']);
            $this->assertSame('invalid_request', $trailing_byte_upload['response']['reason']);
            $this->assertStringContainsString(
                'bytes after the closing boundary',
                $trailing_byte_upload['response']['detail']
            );
        } finally {
            $this->stopServer($server_process, $server_pipes);
        }
    }

    public function testLogicExceptionUsesGenericServerFailureResponse(): void
    {
        $endpoints = new \WordPress\Reprint\Server\PushEndpoints([
            'reprint_directory' => $this->reprint_directory,
            'docroot' => $this->docroot,
            'excluded_paths' => [],
        ]);
        $respond_to_failure = new ReflectionMethod($endpoints, 'respond_to_failure');
        $respond_to_failure->setAccessible(true);
        http_response_code(200);
        ob_start();
        $respond_to_failure->invoke($endpoints, new LogicException('Internal multipart invariant failed.'));
        $body = (string) ob_get_clean();

        $this->assertSame(500, http_response_code());
        $this->assertSame([
            'status' => 'rejected',
            'reason' => 'filesystem_error',
            'detail' => 'The push endpoint failed while processing the request.',
        ], json_decode($body, true, 512, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('invariant', $body);
    }

    public function testFailureResponseDoesNotExposeInternalExceptionContext(): void
    {
        $endpoints = new \WordPress\Reprint\Server\PushEndpoints([
            'reprint_directory' => $this->reprint_directory,
            'docroot' => $this->docroot,
            'excluded_paths' => [],
        ]);
        $respond_to_failure = new ReflectionMethod($endpoints, 'respond_to_failure');
        $respond_to_failure->setAccessible(true);
        http_response_code(200);
        ob_start();
        $respond_to_failure->invoke(
            $endpoints,
            new \WordPress\Reprint\Server\PushException(
                \WordPress\Reprint\Server\PushSession::ERROR_SAME_DEVICE,
                'The work and document-root filesystems differ.',
                [
                    'status' => 'context-status',
                    'reason' => 'context-reason',
                    'detail' => 'context-detail',
                    'operation' => 'install',
                    'path_b64' => base64_encode('private-path'),
                ]
            )
        );
        $body = (string) ob_get_clean();

        $this->assertSame(409, http_response_code());
        $this->assertSame([
            'status' => 'rejected',
            'reason' => 'same_device',
            'detail' => 'The work and document-root filesystems differ.',
        ], json_decode($body, true, 512, JSON_THROW_ON_ERROR));
    }

    public function testInvalidBase64CursorReturnsInvalidRequestBeforePushDispatch(): void
    {
        $response = $this->newClient(self::SECRET)->send_push_request('POST', 'push_create', [
            'push_session_id' => str_repeat('9', 32),
            'cursor' => 'not-base64',
        ], ['created']);

        $this->assertSame('failed', $response['status']);
        $this->assertSame('invalid_request', $response['reason']);
        $this->assertSame('Cursor must be base64-encoded or rp.-prefixed ROT13-base64. Received invalid base64: not-base64', $response['detail']);
        $this->assertSame(400, $response['response']['http_code']);
        $this->assertArrayNotHasKey('trace', $response['response']);
    }

    public function testEndpointConfigurationRejectsReprintDirectoryInsideDocumentRoot(): void
    {
        $symlink_parent = $this->root . '/symlink-parent';
        mkdir($symlink_parent, 0700);
        symlink($this->docroot, $symlink_parent . '/docroot-link');
        $reprint_directories = [
            $this->docroot,
            $this->docroot . '/missing-reprint-directory',
            $symlink_parent . '/docroot-link/missing-reprint-directory',
        ];

        foreach ($reprint_directories as $reprint_directory) {
            try {
                new \WordPress\Reprint\Server\PushEndpoints([
                    'reprint_directory' => $reprint_directory,
                    'docroot' => $this->docroot,
                    'excluded_paths' => [],
                ]);
                $this->fail('Push endpoints accepted reprint_directory ' . json_encode($reprint_directory) . ' inside the document root.');
            } catch (InvalidArgumentException $exception) {
                $this->assertSame(
                    'Push endpoints require reprint_directory ' . json_encode($reprint_directory)
                    . ' to be outside docroot ' . json_encode($this->docroot) . '; observed it inside that document root.',
                    $exception->getMessage()
                );
            }
        }

        $configured_reprint_directory = $this->docroot . '/router-reprint-directory';
        file_put_contents($this->reprint_configuration_path, $configured_reprint_directory);
        $response = $this->newClient(self::SECRET)->send_push_request('POST', 'push_create', [
            'push_session_id' => str_repeat('e', 32),
        ], ['created']);
        $this->assertSame('failed', $response['status']);
        $this->assertSame('not_configured', $response['reason']);
        $canonical_docroot = realpath($this->docroot);
        $this->assertIsString($canonical_docroot);
        $this->assertSame(
            'Push endpoints require reprint_directory ' . json_encode($configured_reprint_directory)
            . ' to be outside docroot ' . json_encode($canonical_docroot) . '; observed it inside that document root.',
            $response['detail']
        );
        $this->assertSame(503, $response['response']['http_code']);
        $this->assertArrayNotHasKey('trace', $response['response']);
    }

    public function testPushCreateRejectsNonexistentDocumentRootServerVariable(): void
    {
        $this->writeDocrootConfiguration([
            'document_root' => $this->root . '/missing-document-root',
        ]);

        $response = $this->newClient(self::SECRET)->send_push_request('POST', 'push_create', [
            'push_session_id' => str_repeat('4', 32),
        ], ['created']);

        $this->assertSame('failed', $response['status'], (string) json_encode($response));
        $this->assertSame('not_configured', $response['reason']);
        $this->assertSame(503, $response['response']['http_code']);
        $this->assertArrayNotHasKey('trace', $response['response']);
    }

    public function testPushCreateRejectsMissingServerDocumentRootWithoutFallingBackToWordPressRoot(): void
    {
        $this->writeDocrootConfiguration([]);
        $push_session_id = str_repeat('a', 32);

        $response = $this->newClient(self::SECRET)->send_push_request('POST', 'push_create', [
            'push_session_id' => $push_session_id,
        ], ['created']);

        $this->assertSame('failed', $response['status'], (string) json_encode($response));
        $this->assertSame('not_configured', $response['reason']);
        $this->assertSame(
            'Push endpoints require docroot or DOCUMENT_ROOT to name an existing directory; observed null.',
            $response['detail']
        );
        $this->assertSame(503, $response['response']['http_code']);
        $this->assertDirectoryExists($this->wordpress_root);
        $this->assertDirectoryDoesNotExist($this->reprint_directory . '/.reprint/push/' . $push_session_id);
    }

    public function testPlatformDocrootOptionOverridesDocumentRootServerVariable(): void
    {
        $explicit_docroot = $this->root . '/explicit-document-root';
        mkdir($explicit_docroot, 0700);
        $this->writeDocrootConfiguration([
            'document_root' => $this->root . '/missing-server-document-root',
            'docroot' => $explicit_docroot,
        ]);
        $push_session_id = str_repeat('5', 32);

        $response = $this->newClient(self::SECRET)->send_push_request('POST', 'push_create', [
            'push_session_id' => $push_session_id,
        ], ['created']);

        $this->assertSame('complete', $response['status'], (string) json_encode($response));
        $push_metadata = json_decode(
            (string) file_get_contents($this->reprint_directory . '/.reprint/push/' . $push_session_id . '/push.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $this->assertSame(realpath($explicit_docroot), base64_decode($push_metadata['docroot_b64'], true));
        $this->assertNotSame(realpath($this->docroot), base64_decode($push_metadata['docroot_b64'], true));
    }

    /** A nested document root does not identify a private location beside it. */
    public function testPushRequiresAnExplicitPrivateDirectory(): void
    {
        file_put_contents($this->reprint_configuration_path, '');
        $push_session_id = str_repeat('7', 32);

        $response = $this->newClient(self::SECRET)->send_push_request('POST', 'push_create', [
            'push_session_id' => $push_session_id,
        ], ['created']);

        $this->assertSame('failed', $response['status'], (string) json_encode($response));
        $this->assertSame('not_configured', $response['reason']);
        $this->assertSame(503, $response['response']['http_code']);
        $this->assertStringContainsString('reprint_directory', $response['detail']);
        $this->assertStringContainsString('outside all web roots', $response['detail']);
        $this->assertStringContainsString('reprint_server_api_options', $response['detail']);
        $default_directory = dirname($this->docroot)
            . '/.reprint-' . substr(hash('sha256', (string) realpath($this->docroot)), 0, 12);
        $this->assertDirectoryDoesNotExist($default_directory);
    }

    /** An explicit private path still works when DOCUMENT_ROOT is a symlink. */
    public function testConfiguredPushDirectoryUsesCanonicalDocumentRoot(): void
    {
        $document_root_link = $this->root . '/document-root-link';
        symlink($this->docroot, $document_root_link);
        $this->writeDocrootConfiguration(['document_root' => $document_root_link]);
        $push_session_id = str_repeat('7', 32);

        $response = $this->newClient(self::SECRET)->send_push_request('POST', 'push_create', [
            'push_session_id' => $push_session_id,
        ], ['created']);

        $this->assertSame('complete', $response['status'], (string) json_encode($response));
        $push_directory = $this->reprint_directory . '/.reprint/push/' . $push_session_id;
        $this->assertDirectoryExists($push_directory);
        $metadata = json_decode( (string) file_get_contents($push_directory . '/push.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(realpath($this->docroot), base64_decode($metadata['docroot_b64'], true));
    }

    public function testParentSegmentInExcludedPathReturnsNotConfigured(): void
    {
        $this->writeExcludedPaths(['../bad']);
        $response = $this->newClient(self::SECRET)->send_push_request('POST', 'push_create', [
            'push_session_id' => str_repeat('8', 32),
        ], ['created']);

        $this->assertSame('failed', $response['status']);
        $this->assertSame('not_configured', $response['reason']);
        $this->assertSame('Excluded path must not contain a parent component: Li4vYmFk.', $response['detail']);
        $this->assertSame(503, $response['response']['http_code']);
        $this->assertArrayNotHasKey('trace', $response['response']);
    }

    public function testSymlinkedPluginInsideDocumentRootExcludesBothPaths(): void
    {
        $physical_plugin_path = 'shared/reprint';
        $physical_plugin_directory = $this->docroot . '/' . $physical_plugin_path;
        $logical_plugin_path = 'wp-content/plugins/reprint';
        $logical_plugin_directory = $this->docroot . '/' . $logical_plugin_path;
        mkdir($physical_plugin_directory, 0700, true);
        mkdir(dirname($logical_plugin_directory), 0700, true);
        foreach (['index.php', 'lib.php', 'compat.php'] as $file) {
            copy(dirname(__DIR__) . '/reprint-server-wp/' . $file, $physical_plugin_directory . '/' . $file);
        }
        symlink(dirname(__DIR__) . '/vendor', $physical_plugin_directory . '/vendor');
        symlink($physical_plugin_directory, $logical_plugin_directory);
        $plugin_index_hash = hash_file('sha256', $physical_plugin_directory . '/index.php');
        $this->writeExcludedPaths([]);
        $this->writeDocrootConfiguration([
            'document_root' => $this->docroot,
            'wp_plugin_dir' => dirname($logical_plugin_directory),
            'plugin_basename' => 'reprint/index.php',
            'plugin_directory' => $physical_plugin_directory,
        ]);
        $client = $this->newClient(self::SECRET);
        $push_session_id = str_repeat('b', 32);
        $create = $client->send_push_request('POST', 'push_create', [
            'push_session_id' => $push_session_id,
        ], ['created']);
        $this->assertSame('complete', $create['status'], (string) json_encode($create));

        foreach ([$physical_plugin_path, $logical_plugin_path] as $plugin_path) {
            $upload = $this->sendUploadRequest($client, $push_session_id, [[
                'type' => 'file', 'path' => $plugin_path . '/index.php',
                'total_bytes' => 4, 'offset' => 0, 'payload' => 'new!',
            ]]);
            $this->assertSame('failed', $upload['status'], (string) json_encode($upload));
            $this->assertSame('invalid_request', $upload['reason']);
            $delete = $this->sendUploadRequest($client, $push_session_id, [[
                'type' => 'delete-list', 'offset' => 0, 'complete' => true,
                'payload' => $plugin_path . "\0",
            ]]);
            $this->assertSame('failed', $delete['status'], (string) json_encode($delete));
            $this->assertSame('invalid_request', $delete['reason']);
        }
        $this->assertEqualsCanonicalizing([
            base64_encode($physical_plugin_path), base64_encode($logical_plugin_path),
        ], $create['response']['excluded_paths_b64']);
        $delete_parent = $this->sendUploadRequest($client, $push_session_id, [[
            'type' => 'delete-list', 'offset' => 0, 'complete' => true, 'payload' => "shared\0",
        ]]);
        $this->assertSame('failed', $delete_parent['status'], (string) json_encode($delete_parent));
        $this->assertSame('invalid_request', $delete_parent['reason']);

        $sibling_path = 'shared/other/file.txt';
        $upload = $this->sendUploadRequest($client, $push_session_id, [
            ['type' => 'file', 'path' => $sibling_path, 'total_bytes' => 4, 'offset' => 0, 'payload' => 'safe'],
            ['type' => 'delete-list', 'offset' => 0, 'complete' => true, 'payload' => ''],
        ]);
        $this->assertSame('complete', $upload['status'], (string) json_encode($upload));
        do {
            $commit = $client->send_push_request('POST', 'push_commit', [
                'push_session_id' => $push_session_id,
            ], ['accepted']);
            $this->assertSame('complete', $commit['status'], (string) json_encode($commit));
        } while ($commit['response']['send_next_request']);
        $this->assertSame('safe', file_get_contents($this->docroot . '/' . $sibling_path));
        $this->assertTrue(is_link($logical_plugin_directory));
        $this->assertSame($plugin_index_hash, hash_file('sha256', $physical_plugin_directory . '/index.php'));
    }

    public function testSymlinkedPluginLogicalPathIsExcludedFromPush(): void
    {
        $physical_plugin_directory = realpath(dirname(__DIR__) . '/reprint-server-wp');
        $this->assertIsString($physical_plugin_directory);
        $plugins_directory = $this->docroot . '/wp-content/plugins';
        $plugins_directory_alias = $this->root . '/plugins-directory-alias';
        $logical_plugin_path = 'wp-content/plugins/reprint';
        $logical_plugin_directory = $this->docroot . '/' . $logical_plugin_path;
        mkdir($plugins_directory, 0700, true);
        symlink($plugins_directory, $plugins_directory_alias);
        symlink($physical_plugin_directory, $logical_plugin_directory);
        $this->assertNotSame($plugins_directory_alias, $plugins_directory);
        $this->assertNotSame($plugins_directory_alias, realpath($this->docroot));
        $canonical_plugins_directory = realpath($plugins_directory);
        $this->assertIsString($canonical_plugins_directory);
        $this->assertSame($canonical_plugins_directory, realpath($plugins_directory_alias));
        $plugin_entrypoint_hash = hash_file('sha256', $physical_plugin_directory . '/index.php');
        $this->assertIsString($plugin_entrypoint_hash);
        $this->writeExcludedPaths([]);
        $this->writeDocrootConfiguration([
            'document_root' => $this->docroot,
            'wp_plugin_dir' => $plugins_directory_alias,
            'plugin_basename' => 'reprint/index.php',
            'maximum_part_bytes' => 1024,
        ]);
        $client = $this->newClient(self::SECRET);
        $push_session_id = str_repeat('6', 32);

        $create = $client->send_push_request('POST', 'push_create', [
            'push_session_id' => $push_session_id,
        ], ['created']);
        $this->assertSame('complete', $create['status'], (string) json_encode($create));
        $this->assertSame([
            'status' => 'created',
            'push_session_id' => $push_session_id,
            'max_part_bytes' => 1024,
            'post_max_bytes' => self::POST_MAX_BYTES,
            'excluded_paths_b64' => [base64_encode($logical_plugin_path)],
            'http_code' => 200,
        ], $create['response']);

        $upload_plugin = $this->sendUploadRequest($client, $push_session_id, [[
            'type' => 'directory',
            'path' => $logical_plugin_path,
            'payload' => '',
        ]]);
        $this->assertSame('failed', $upload_plugin['status'], (string) json_encode($upload_plugin));
        $this->assertSame('invalid_request', $upload_plugin['reason']);
        $this->assertStringContainsString('Excluded document-root-relative path', $upload_plugin['detail']);

        $delete_plugin = $this->sendUploadRequest($client, $push_session_id, [[
            'type' => 'delete-list',
            'offset' => 0,
            'complete' => true,
            'payload' => $logical_plugin_path . "\0",
        ]]);
        $this->assertSame('failed', $delete_plugin['status'], (string) json_encode($delete_plugin));
        $this->assertSame('invalid_request', $delete_plugin['reason']);
        $this->assertStringContainsString('Excluded document-root-relative path', $delete_plugin['detail']);

        $upload_plugin_parent = $this->sendUploadRequest($client, $push_session_id, [[
            'type' => 'directory',
            'path' => 'wp-content/plugins',
            'payload' => '',
        ]]);
        $this->assertSame('failed', $upload_plugin_parent['status'], (string) json_encode($upload_plugin_parent));
        $this->assertSame('invalid_request', $upload_plugin_parent['reason']);
        $this->assertStringContainsString('Excluded document-root-relative path', $upload_plugin_parent['detail']);

        $sibling_path = 'wp-content/plugins/other/file.php';
        $upload_sibling = $this->sendUploadRequest($client, $push_session_id, [
            [
                'type' => 'file',
                'path' => $sibling_path,
                'total_bytes' => 4,
                'offset' => 0,
                'payload' => 'safe',
            ],
            [
                'type' => 'delete-list',
                'offset' => 0,
                'complete' => true,
                'payload' => '',
            ],
        ]);
        $this->assertSame('complete', $upload_sibling['status'], (string) json_encode($upload_sibling));
        $this->assertSame(2, $upload_sibling['parts_sent']);
        do {
            $commit = $client->send_push_request('POST', 'push_commit', [
                'push_session_id' => $push_session_id,
            ], ['accepted']);
            $this->assertSame('complete', $commit['status'], (string) json_encode($commit));
        } while ($commit['response']['send_next_request']);

        $this->assertSame('safe', file_get_contents($this->docroot . '/' . $sibling_path));
        $this->assertTrue(is_link($logical_plugin_directory));
        $this->assertSame($physical_plugin_directory, readlink($logical_plugin_directory));
        $this->assertSame($physical_plugin_directory, realpath($logical_plugin_directory));
        $this->assertSame($plugin_entrypoint_hash, hash_file('sha256', $physical_plugin_directory . '/index.php'));
    }

    public function testPreflightDoesNotConstructPushEndpoints(): void
    {
        file_put_contents($this->push_authorization_configuration_path, '');
        file_put_contents($this->reprint_configuration_path, $this->docroot . '/invalid-push-directory');
        $url = \WordPress\Reprint\Server\Utils::endpoint_url($this->remote_reprint_api_url, 'preflight');
        $headers = ( new Site_Export_HMAC_Client(self::SECRET) )->get_curl_headers('POST', $url);
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => '',
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
        ]);
        $body = curl_exec($handle);
        $this->assertIsString($body);
        $this->assertSame(200, curl_getinfo($handle, CURLINFO_HTTP_CODE), $body);
        $this->assertSame('application/octet-stream', curl_getinfo($handle, CURLINFO_CONTENT_TYPE));

        $response = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('ok', $response);
        $this->assertSame(
            parse_url($response['database']['wp']['home'], PHP_URL_HOST),
            base64_decode($response['database']['wp']['home_domain_b64'], true)
        );
        $this->assertStringNotContainsString('Push endpoints require', $body);
    }

    public function testSuccessfulPushResponseSendsNoCacheHeaders(): void
    {
        $push_session_id = str_repeat('2', 32);
        $create = $this->newClient(self::SECRET)->send_push_request('POST', 'push_create', [
            'push_session_id' => $push_session_id,
        ], ['created']);
        $this->assertSame('complete', $create['status'], (string) json_encode($create));

        $status = $this->sendPushRequestWithHeaders('GET', 'push_status', [
            'push_session_id' => $push_session_id,
        ], self::SECRET);

        $this->assertSame(200, $status['http_code'], $status['body']);
        $this->assertSame([
            'status' => 'accepted',
            'push_session_id' => $push_session_id,
            'phase' => 'receiving_work',
            'work_deletes_bytes' => 0,
            'work_deletes_complete' => false,
            'path' => null,
        ], json_decode($status['body'], true, 512, JSON_THROW_ON_ERROR));
        $this->assertNoCacheHeaders($status['headers']);
        $this->assertSame(['application/octet-stream'], $status['headers']['content-type'] ?? []);
    }

    public function testPushAuthenticationFailureSendsNoCacheHeaders(): void
    {
        $authentication_failure = $this->sendPushRequestWithHeaders('POST', 'push_create', [
            'push_session_id' => str_repeat('3', 32),
        ], 'incorrect-secret');

        $this->assertSame(403, $authentication_failure['http_code'], $authentication_failure['body']);
        $this->assertSame('signature_mismatch', json_decode($authentication_failure['body'], true, 512, JSON_THROW_ON_ERROR)['reason']);
        $this->assertNoCacheHeaders($authentication_failure['headers']);
        $this->assertSame(['application/octet-stream'], $authentication_failure['headers']['content-type'] ?? []);
    }

    public function testEndpointGuardsRejectWrongMethodContentTypeAndAuthentication(): void
    {
        $push_session_id = str_repeat('b', 32);
        $client = $this->newClient(self::SECRET);

        $wrong_method = $client->send_push_request('GET', 'push_create', [
            'push_session_id' => $push_session_id,
        ], ['created']);
        $this->assertSame('failed', $wrong_method['status']);
        $this->assertSame('invalid_request', $wrong_method['reason']);
        $this->assertSame('Push endpoint requires POST; observed GET.', $wrong_method['detail']);

        $wrong_secret = $this->newClient('not-the-server-secret');
        $authentication = $wrong_secret->send_push_request('POST', 'push_create', [
            'push_session_id' => $push_session_id,
        ], ['created']);
        $this->assertSame('failed', $authentication['status']);
        $this->assertSame('signature_mismatch', $authentication['reason']);
        $this->assertStringContainsString('HMAC signature verification failed', $authentication['detail']);

        $create = $client->send_push_request('POST', 'push_create', [
            'push_session_id' => $push_session_id,
        ], ['created']);
        $this->assertSame('complete', $create['status']);
        $push_lock = fopen($this->reprint_directory . '/.reprint/push/' . $push_session_id . '/push.lock', 'c+b');
        $this->assertIsResource($push_lock);
        $this->assertTrue(flock($push_lock, LOCK_EX | LOCK_NB));
        $lock_contention = $client->send_push_request('GET', 'push_status', [
            'push_session_id' => $push_session_id,
        ], ['accepted']);
        $this->assertSame('retry', $lock_contention['status']);
        $this->assertSame('lock_acquisition_failure', $lock_contention['reason']);
        flock($push_lock, LOCK_UN);
        fclose($push_lock);

        $url = $this->remote_reprint_api_url . '&endpoint=push_upload&push_session_id=' . $push_session_id;
        $headers = ( new Site_Export_HMAC_Client(self::SECRET) )->get_envelope_auth_headers('POST', $url);
        $curl_headers = ['Content-Type: application/json'];
        foreach ($headers as $name => $value) {
            $curl_headers[] = $name . ': ' . $value;
        }
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => '{}',
            CURLOPT_HTTPHEADER => $curl_headers,
            CURLOPT_RETURNTRANSFER => true,
        ]);
        $body = curl_exec($handle);
        $this->assertIsString($body);
        $this->assertSame(400, curl_getinfo($handle, CURLINFO_HTTP_CODE));
        $response = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('invalid_request', $response['reason']);
        $this->assertStringContainsString('multipart/mixed', $response['detail']);

        $boundary = 'truncated-endpoint-test';
        $truncated_body = '--' . $boundary . "\r\n"
            . "X-Chunk-Type: file\r\n"
            . 'X-File-Path: ' . base64_encode('truncated.txt') . "\r\n"
            . "X-File-Size: 1\r\n"
            . "X-Chunk-Offset: 0\r\n"
            . "Content-Length: 1\r\n\r\n"
            . 'x';
        $headers = ( new Site_Export_HMAC_Client(self::SECRET) )->get_envelope_auth_headers('POST', $url);
        $curl_headers = ['Content-Type: multipart/mixed; boundary=' . $boundary];
        foreach ($headers as $name => $value) {
            $curl_headers[] = $name . ': ' . $value;
        }
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $truncated_body,
            CURLOPT_HTTPHEADER => $curl_headers,
            CURLOPT_RETURNTRANSFER => true,
        ]);
        $body = curl_exec($handle);
        $this->assertIsString($body);
        $this->assertSame(400, curl_getinfo($handle, CURLINFO_HTTP_CODE));
        $response = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('invalid_request', $response['reason']);
        $this->assertStringContainsString('multipart body ended before', $response['detail']);
    }

    /**
     * Completes mixed local work while reopening at each durable boundary.
     *
     * Each open sender carries one multipart request at most and the next
     * sender continues from the boundary confirmed for that request.
     */
    public function testHighLevelSenderStreamsAndResumesFromDurableBoundaries(): void
    {
        $local_docroot = $this->root . '/local-docroot';
        mkdir($local_docroot . '/nested', 0700, true);
        mkdir($local_docroot . '/empty-directory', 0700, true);
        file_put_contents($local_docroot . '/nested/large.bin', str_repeat('A', 2000));
        file_put_contents($local_docroot . '/same-size.txt', 'new!');
        symlink('nested/large.bin', $local_docroot . '/file-link');
        file_put_contents($this->docroot . '/same-size.txt', 'old!');
        mkdir($this->docroot . '/replace-directory');
        file_put_contents($this->docroot . '/replace-directory/old.txt', 'old');
        file_put_contents($local_docroot . '/replace-directory', 'replacement');

        $local_index_fixture_file = $this->root . '/local-index-fixture.jsonl';
        $this->writeIndex($local_index_fixture_file, [
            'remove.txt' => [1, 3, 'file'],
            'replace-directory' => [1, 0, 'dir', false],
            'replace-directory/old.txt' => [1, 3, 'file'],
            'same-size.txt' => [1, 4, 'file'],
        ]);
        $push_state_directory = $this->root . '/sender-state';
        $this->seedLocalIndex($push_state_directory, $local_index_fixture_file);
        $local_index_file = $this->localIndexFile(dirname($push_state_directory));
        $initial_local_index_contents = file_get_contents($local_index_file);
        $this->assertIsString($initial_local_index_contents);

        $commit_advances = 0;
        $saw_saving_local_index = false;
        $saw_completing = false;
        for ($step = 0; $step < 200; ++$step) {
            $result = $this->nextSenderDurableBoundary($local_docroot, $push_state_directory);
            $this->assertNotSame('failed', $result['status'], (string) json_encode($result));
            $state = $this->loadActiveState($push_state_directory);
            if (is_array($state) && $state['phase'] === 'committing') {
                ++$commit_advances;
            }
            if (is_array($state) && $state['phase'] === 'saving_local_index') {
                $this->assertSame($initial_local_index_contents, file_get_contents($local_index_file));
                $saw_saving_local_index = true;
            }
            if (is_array($state) && $state['phase'] === 'completing') {
                $this->assertNull($state['push_plan_cursor']);
                $this->assertDirectoryExists($push_state_directory . '/plan');
                $fresh_local_index_file = $push_state_directory . '/plan/fresh_local_index.jsonl';
                $this->assertFileExists($fresh_local_index_file);
                $this->assertSame(
                    file_get_contents($fresh_local_index_file),
                    file_get_contents($local_index_file)
                );
                $saw_completing = true;
            }
            if ($result['status'] !== 'continue') {
                break;
            }
        }

        $this->assertSame('complete', $result['status'], (string) json_encode($result));
        $this->assertTrue($saw_saving_local_index);
        $this->assertTrue($saw_completing);
        $this->assertGreaterThan(1, $commit_advances, 'The endpoint work budget must require repeated commit requests.');
        $this->assertSame(str_repeat('A', 2000), file_get_contents($this->docroot . '/nested/large.bin'));
        $this->assertSame('new!', file_get_contents($this->docroot . '/same-size.txt'));
        $this->assertSame('replacement', file_get_contents($this->docroot . '/replace-directory'));
        $this->assertDirectoryExists($this->docroot . '/empty-directory');
        $this->assertTrue(is_link($this->docroot . '/file-link'));
        $this->assertFileDoesNotExist($this->docroot . '/remove.txt');
        $this->assertSame('keep', file_get_contents($this->docroot . '/preserved/value.txt'));
        $this->assertNull($this->loadActiveState($push_state_directory));
        $this->assertDirectoryDoesNotExist($push_state_directory . '/plan');
        $this->assertFileDoesNotExist($push_state_directory . '/excluded_paths.json');
        $this->assertFileExists($local_index_file);
        $this->assertSame(
            [],
            glob($push_state_directory . '/*index*'),
            'The push state directory must not retain another local index.'
        );
    }

    /**
     * Continues a partial file from the successful upload response without another status request.
     */
    public function testHighLevelSenderRetainsReceiverConfirmedFileOffsetWhileOpen(): void
    {
        $local_docroot = $this->root . '/retained-file-offset-local-docroot';
        mkdir($local_docroot, 0700, true);
        file_put_contents($local_docroot . '/large.bin', str_repeat('A', 6000));
        $push_state_directory = $this->root . '/retained-file-offset-state';
        $sender = $this->startSender(
            $this->senderOptions($local_docroot, $push_state_directory)
        );
        try {
            $this->takeSenderStepsUntilPhase($sender, 'pushing_paths');
            $state_path = $push_state_directory . '/sender.json';
            $state_inode_before_upload = fileinode($state_path);
            $this->assertIsInt($state_inode_before_upload);
            $finished_requests = $this->countEndpointRequests('push_upload');
            for ($step = 0; $step < 100; ++$step) {
                $this->assertTrue($sender->next_step(), (string) json_encode($this->senderResult($sender)));
                if ($this->countEndpointRequests('push_upload') > $finished_requests) {
                    break;
                }
            }
            $this->assertGreaterThan($finished_requests, $this->countEndpointRequests('push_upload'));
            $this->assertSame(1, $this->countEndpointRequests('push_status'));
            $confirmed_progress = $sender->get_progress();
            $this->assertSame(6000, $confirmed_progress['file_bytes_total']);
            $this->assertGreaterThan(0, $confirmed_progress['file_bytes_done']);
            $this->assertLessThan(6000, $confirmed_progress['file_bytes_done']);
            clearstatcache(true, $state_path);
            $this->assertSame($state_inode_before_upload, fileinode($state_path));

            $this->assertTrue($sender->next_step());

            $this->assertSame(1, $this->countEndpointRequests('push_status'));
            $this->assertSame(
                $confirmed_progress['file_bytes_done'],
                $sender->get_progress()['file_bytes_done']
            );
        } finally {
            $sender->cancel();
            $this->closeSender($sender);
        }
    }

    /**
     * Reports completed local paths only after the target confirms their request.
     */
    public function testHighLevelSenderReportsTargetConfirmedPathProgress(): void
    {
        $local_docroot = $this->root . '/progress-local-docroot';
        mkdir($local_docroot, 0700, true);
        file_put_contents($local_docroot . '/first.txt', 'first');
        file_put_contents($local_docroot . '/second.txt', 'second');
        $push_state_directory = $this->root . '/progress-state';
        $options = $this->senderOptions($local_docroot, $push_state_directory);

        $sender = $this->startSender($options);
        try {
            $this->takeSenderStepsUntilPhase($sender, 'pushing_paths');
            $this->assertSame(
                [
                    'phase' => 'pushing_paths',
                    'files_done' => 0,
                    'files_total' => 2,
                    'file_bytes_done' => 0,
                    'file_bytes_total' => 11,
                ],
                $sender->get_progress()
            );

            $this->assertTrue($sender->next_step());
            $this->assertSame(0, $sender->get_progress()['files_done']);
            $this->assertSame(0, $sender->get_progress()['file_bytes_done']);
            $sender->cancel();
            $this->assertSame(0, $sender->get_progress()['files_done']);
            $this->assertSame(0, $sender->get_progress()['file_bytes_done']);

            $files_done = $sender->get_progress()['files_done'];
            for ($step = 0; $step < 20 && $files_done === 0; ++$step) {
                $this->assertTrue($sender->next_step());
                $files_done = $sender->get_progress()['files_done'];
            }
            $confirmed_progress = $sender->get_progress();
            $this->assertGreaterThan(0, $confirmed_progress['files_done']);
            $this->assertLessThanOrEqual(2, $confirmed_progress['files_done']);
            $this->assertSame(11, $confirmed_progress['file_bytes_total']);
            $this->assertSame(
                $confirmed_progress['files_done'] === 1 ? 5 : 11,
                $confirmed_progress['file_bytes_done']
            );
        } finally {
            if ($sender->get_status() === 'continue') {
                $sender->cancel();
            }
            $this->closeSender($sender);
        }

        $sender = $this->resumeSender($options);
        try {
            $this->assertSame($confirmed_progress, $sender->get_progress());
            while ($sender->next_step()) {
                continue;
            }
            $this->assertSame(
                [
                    'phase' => 'completing',
                    'files_done' => 2,
                    'files_total' => 2,
                ],
                $sender->get_progress()
            );
        } finally {
            $this->closeSender($sender);
        }
    }

    public function testHighLevelSenderResumesStateWrittenBeforeDocumentRootMappingAndProgressTotals(): void
    {
        $local_docroot = $this->root . '/old-sender-state-local-docroot';
        mkdir($local_docroot, 0700, true);
        file_put_contents($local_docroot . '/value.txt', 'value');
        $push_state_directory = $this->root . '/old-sender-state';
        $options = $this->senderOptions($local_docroot, $push_state_directory);

        $sender = $this->startSender($options);
        try {
            $this->takeSenderStepsUntilPhase($sender, 'committing');
        } finally {
            $this->closeSender($sender);
        }

        $state = $this->loadActiveState($push_state_directory);
        $this->assertIsArray($state);
        $this->assertIsArray($state['push_plan_cursor']);
        unset($state['document_root_local_relative_path']);
        unset($state['local_paths_to_push_count']);
        unset($state['local_paths_pushed']);
        unset($state['local_file_bytes_to_push']);
        unset($state['local_file_bytes_pushed']);
        unset($state['push_plan_cursor']['document_root_local_relative_path']);
        unset($state['push_plan_cursor']['position']['local_paths_to_push_count']);
        unset($state['push_plan_cursor']['position']['local_file_bytes_to_push']);
        file_put_contents(
            $push_state_directory . '/sender.json',
            json_encode($state, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
        );

        $sender = $this->resumeSender($options);
        try {
            $this->assertSame(['phase' => 'committing'], $sender->get_progress());
            while ($sender->next_step()) {
                continue;
            }
            $this->assertSame('complete', $sender->get_status());
        } finally {
            $this->closeSender($sender);
        }

        $this->assertSame('value', file_get_contents($this->docroot . '/value.txt'));
        $this->assertNull($this->loadActiveState($push_state_directory));
    }

    /**
     * Continues deleted paths and their completion from successful upload responses.
     */
    public function testHighLevelSenderRetainsReceiverConfirmedDeletedPathsWhileOpen(): void
    {
        $local_docroot = $this->root . '/retained-deleted-paths-local-docroot';
        mkdir($local_docroot, 0700, true);
        $local_index_fixture_file = $this->root . '/retained-deleted-paths-local-index.jsonl';
        $local_index_entries = [];
        for ($index = 0; $index < 60; ++$index) {
            $local_index_entries[sprintf('delete-%02d.txt', $index)] = [1, 1, 'file'];
        }
        $this->writeIndex($local_index_fixture_file, $local_index_entries);
        $push_state_directory = $this->root . '/retained-deleted-paths-state';
        $this->seedLocalIndex($push_state_directory, $local_index_fixture_file);
        $sender = $this->startSender(
            $this->senderOptions($local_docroot, $push_state_directory)
        );
        try {
            $this->takeSenderStepsUntilPhase($sender, 'pushing_deletes');
            $progress = $sender->get_progress();
            $this->assertSame('pushing_deletes', $progress['phase']);
            $this->assertSame(0, $progress['files_done']);
            $this->assertSame(0, $progress['files_total']);
            $this->assertSame(0, $progress['deleted_paths_bytes_done']);
            $this->assertGreaterThan(0, $progress['deleted_paths_bytes_total']);
            $this->takeSenderStepsUntilPhase($sender, 'committing');

            $this->assertGreaterThan(1, $this->countEndpointRequests('push_upload'));
            $this->assertSame(1, $this->countEndpointRequests('push_status'));
        } finally {
            $this->closeSender($sender);
        }
    }

    /**
     * Sends one local path to delete and returns before reading the next one.
     */
    public function testHighLevelSenderSendsOneDeletionListPartPerStep(): void
    {
        $local_docroot = $this->root . '/single-delete-part-local-docroot';
        mkdir($local_docroot, 0700, true);
        $local_index_fixture_file = $this->root . '/single-delete-part-local-index.jsonl';
        $local_index_entries = [];
        for ($index = 0; $index < 20; ++$index) {
            $local_index_entries[sprintf('delete-%02d.txt', $index)] = [1, 1, 'file'];
        }
        $this->writeIndex($local_index_fixture_file, $local_index_entries);
        $push_state_directory = $this->root . '/single-delete-part-state';
        $this->seedLocalIndex($push_state_directory, $local_index_fixture_file);

        for ($step = 0; $step < 30; ++$step) {
            $result = $this->nextSenderDurableBoundary($local_docroot, $push_state_directory);
            $this->assertNotSame('failed', $result['status'], (string) json_encode($result));
            $state = $this->loadActiveState($push_state_directory);
            if (is_array($state) && $state['phase'] === 'pushing_deletes') {
                break;
            }
        }
        $this->assertIsArray($state);

        $local_paths_to_delete_handle_property = new ReflectionProperty(
            PushFilesSender::class,
            'local_paths_to_delete_handle'
        );
        $sender = $this->resumeSender(
            $this->senderOptions($local_docroot, $push_state_directory)
        );
        try {
            $this->assertTrue($sender->next_step());
            $local_paths_to_delete_handle = $local_paths_to_delete_handle_property->getValue($sender);
            $this->assertIsResource($local_paths_to_delete_handle);
            $this->assertSame(14, ftell($local_paths_to_delete_handle));

            $this->assertTrue($sender->next_step());
            $this->assertSame(28, ftell($local_paths_to_delete_handle));
        } finally {
            if ($sender->get_status() === 'continue') {
                $sender->cancel();
            }
            $this->closeSender($sender);
        }
    }

    /**
     * Uses the completed deletion plan when a deleted path reappears locally.
     */
    public function testHighLevelSenderUsesCompletedDeletionPlanWhenPathReappearsLocally(): void
    {
        $local_docroot = $this->root . '/reappeared-delete-local-docroot';
        mkdir($local_docroot, 0700, true);
        file_put_contents($this->docroot . '/returned.txt', 'old');
        $local_index_fixture_file = $this->root . '/reappeared-delete-local-index.jsonl';
        $this->writeIndex($local_index_fixture_file, [
            'returned.txt' => [1, 3, 'file'],
        ]);
        $push_state_directory = $this->root . '/reappeared-delete-state';
        $this->seedLocalIndex($push_state_directory, $local_index_fixture_file);
        $options = $this->senderOptions($local_docroot, $push_state_directory);

        $sender = $this->startSender($options);
        try {
            $this->takeSenderStepsUntilPhase($sender, 'pushing_deletes');
            file_put_contents($local_docroot . '/returned.txt', 'new');
        } finally {
            $this->closeSender($sender);
        }
        $result = $this->runSender($local_docroot, $push_state_directory);

        $this->assertSame('complete', $result['status'], (string) json_encode($result));
        $this->assertSame('new', file_get_contents($local_docroot . '/returned.txt'));
        $this->assertFileDoesNotExist($this->docroot . '/returned.txt');
    }

    /**
     * Uses the completed deletion plan after a pushed replacement disappears locally.
     */
    public function testHighLevelSenderUsesCompletedDeletionPlanAfterPushedReplacementDisappearsLocally(): void
    {
        $local_docroot = $this->root . '/disappeared-replacement-local-docroot';
        mkdir($local_docroot, 0700, true);
        file_put_contents($local_docroot . '/replace.txt', 'new');
        mkdir($this->docroot . '/replace.txt');
        file_put_contents($this->docroot . '/replace.txt/old.txt', 'old');
        $local_index_fixture_file = $this->root . '/disappeared-replacement-local-index.jsonl';
        $this->writeIndex($local_index_fixture_file, [
            'replace.txt' => [1, 0, 'dir', false],
            'replace.txt/old.txt' => [1, 3, 'file'],
        ]);
        $push_state_directory = $this->root . '/disappeared-replacement-state';
        $this->seedLocalIndex($push_state_directory, $local_index_fixture_file);

        for ($step = 0; $step < 30; ++$step) {
            $result = $this->nextSenderDurableBoundary($local_docroot, $push_state_directory);
            $this->assertNotSame('failed', $result['status'], (string) json_encode($result));
            $state = $this->loadActiveState($push_state_directory);
            if (is_array($state) && $state['phase'] === 'pushing_deletes') {
                break;
            }
        }
        $this->assertIsArray($state);
        unlink($local_docroot . '/replace.txt');

        $result = $this->runSender($local_docroot, $push_state_directory);

        $this->assertSame('complete', $result['status'], (string) json_encode($result));
        $this->assertSame('new', file_get_contents($this->docroot . '/replace.txt'));
    }

    /**
     * Retains one open PushPlan while storing its cursor after each planning step.
     */
    public function testHighLevelSenderRetainsPushPlanAcrossPlanningSteps(): void
    {
        $local_docroot = $this->root . '/retained-plan-local-docroot';
        mkdir($local_docroot, 0700, true);
        for ($index = 0; $index < 513; ++$index) {
            file_put_contents($local_docroot . sprintf('/file-%04d.txt', $index), 'x');
        }
        $push_state_directory = $this->root . '/retained-plan-state';
        $fresh_local_index_path = $push_state_directory . '/plan/fresh_local_index.jsonl';
        $plan_property = new ReflectionProperty(PushFilesSender::class, 'plan');
        $fresh_local_index_handle_property = new ReflectionProperty(
            PushPlan::class,
            'fresh_local_index_handle'
        );
        $fresh_local_index_handle = null;

        $sender = $this->startSender(
            $this->senderOptions($local_docroot, $push_state_directory)
        );
        try {
            $this->takeSenderStepsUntilPhase($sender, 'planning');
            $this->takeSenderStepsUntilPlanPhase(
                $sender,
                $push_state_directory,
                'indexing'
            );
            $create_result = $this->senderResult($sender);
            $this->assertSame('planning', $create_result['phase']);
            $plan = $plan_property->getValue($sender);
            $this->assertInstanceOf(PushPlan::class, $plan);
            $fresh_local_index_handle = $fresh_local_index_handle_property->getValue($plan);
            $this->assertIsResource($fresh_local_index_handle);

            $cursor_before_step = $this->loadPlanPosition($push_state_directory);

            $sender->next_step();

            $first_plan_result = $this->senderResult($sender);
            $this->assertSame('planning', $first_plan_result['phase']);
            $this->assertSame($plan, $plan_property->getValue($sender));
            $cursor_after_first_step = $this->loadPlanPosition($push_state_directory);
            $this->assertNotSame($cursor_before_step, $cursor_after_first_step);
            $this->assertCount(
                256,
                file($fresh_local_index_path, FILE_IGNORE_NEW_LINES)
            );

            $sender->next_step();

            $second_plan_result = $this->senderResult($sender);
            $this->assertSame('planning', $second_plan_result['phase']);
            $this->assertSame($plan, $plan_property->getValue($sender));
            $this->assertNotSame(
                $cursor_after_first_step,
                $this->loadPlanPosition($push_state_directory)
            );
            $this->assertCount(
                512,
                file($fresh_local_index_path, FILE_IGNORE_NEW_LINES)
            );
        } finally {
            $this->closeSender($sender);
        }

        $this->assertFalse(is_resource($fresh_local_index_handle));
    }

    /**
     * Builds the fresh local index in bounded steps and continues after close().
     */
    public function testHighLevelSenderBuildsFreshLocalIndexInBoundedSteps(): void
    {
        $local_docroot = $this->root . '/bounded-index-local-docroot';
        mkdir($local_docroot, 0700, true);
        for ($index = 0; $index < 257; ++$index) {
            file_put_contents($local_docroot . sprintf('/file-%04d.txt', $index), 'x');
        }
        $push_state_directory = $this->root . '/bounded-index-state';
        $fresh_local_index_path = $push_state_directory . '/plan/fresh_local_index.jsonl';
        $options = $this->senderOptions($local_docroot, $push_state_directory);
        $plan_property = new ReflectionProperty(PushFilesSender::class, 'plan');
        $file_index_processor_property = new ReflectionProperty(PushPlan::class, 'file_index_processor');
        $fresh_local_index_handle_property = new ReflectionProperty(
            PushPlan::class,
            'fresh_local_index_handle'
        );

        $sender = $this->startSender($options);
        try {
            $this->assertSame('creating', $sender->get_phase());
            $this->takeSenderStepsUntilPhase($sender, 'planning');
            $this->takeSenderStepsUntilPlanPhase(
                $sender,
                $push_state_directory,
                'indexing'
            );
            $this->assertFileExists($fresh_local_index_path);
            $this->assertFileExists($push_state_directory . '/plan/excluded_paths.json');
            $this->assertFileDoesNotExist($push_state_directory . '/plan/cursor.json');
            $this->assertSame(
                file_get_contents($push_state_directory . '/excluded_paths.json'),
                file_get_contents($push_state_directory . '/plan/excluded_paths.json')
            );
            $plan = $plan_property->getValue($sender);
            $this->assertInstanceOf(PushPlan::class, $plan);
            $file_index_processor = $file_index_processor_property->getValue($plan);
            $fresh_local_index_handle = $fresh_local_index_handle_property->getValue($plan);
            $this->assertInstanceOf(FileIndexProcessor::class, $file_index_processor);
            $this->assertIsResource($fresh_local_index_handle);

            $this->assertTrue($sender->next_step());
            $this->assertSame('planning', $sender->get_phase());
            $this->assertSame($plan, $plan_property->getValue($sender));
            $this->assertSame($file_index_processor, $file_index_processor_property->getValue($plan));
            $this->assertSame($fresh_local_index_handle, $fresh_local_index_handle_property->getValue($plan));
            $plan_cursor = $this->loadPlanPosition($push_state_directory);
            $this->assertSame('indexing', $plan_cursor['phase']);
            $this->assertSame(ftell($fresh_local_index_handle), $plan_cursor['fresh_local_index_byte_offset']);
            $this->assertNotEmpty($plan_cursor['file_index_cursor']['stack']);
            $state = $this->loadActiveState($push_state_directory);
            $this->assertIsArray($state);
            $this->assertArrayNotHasKey('file_index_cursor', $state);
            $this->assertArrayNotHasKey('fresh_local_index_byte_offset', $state);
        } finally {
            $this->closeSender($sender);
        }
        $this->assertFalse(is_resource($fresh_local_index_handle));

        $sender = $this->resumeSender($options);
        try {
            $this->assertSame('planning', $sender->get_phase());
            $resumed_plan = $plan_property->getValue($sender);
            $this->assertIsResource($fresh_local_index_handle_property->getValue($resumed_plan));
            $this->takeSenderStepsUntilPlanPhase($sender, $push_state_directory, 'starting_diff');
            $this->assertFileExists($fresh_local_index_path);

            $this->assertTrue($sender->next_step());
            $this->assertSame('planning', $sender->get_phase());
            $plan_cursor = $this->loadPlanPosition($push_state_directory);
            $this->assertSame('diffing', $plan_cursor['phase']);
            $this->assertFileExists($fresh_local_index_path);
            $progress = $sender->get_progress();
            $this->assertSame('planning', $progress['phase']);
            $this->assertSame('diffing', $progress['planning_phase']);
            $this->assertSame(0, $progress['index_bytes_done']);
            $this->assertGreaterThan(0, $progress['index_bytes_total']);
            $state = $this->loadActiveState($push_state_directory);
            $this->assertIsArray($state);
            $this->assertArrayNotHasKey('file_index_cursor', $state);
            $this->assertArrayNotHasKey('fresh_local_index_byte_offset', $state);
        } finally {
            $this->closeSender($sender);
        }

        $index_lines = file($fresh_local_index_path, FILE_IGNORE_NEW_LINES);
        $this->assertIsArray($index_lines);
        $this->assertCount(257, $index_lines);
    }

    /**
     * Continues fresh local indexing after the process dies between steps.
     */
    public function testHighLevelSenderContinuesFreshLocalIndexAfterProcessDeath(): void
    {
        if (
            !function_exists('pcntl_fork')
            || !function_exists('posix_kill')
            || !defined('SIGKILL')
        ) {
            $this->markTestSkipped('Fresh-local-index process-death coverage requires pcntl and posix.');
        }
        $local_docroot = $this->root . '/killed-index-local-docroot';
        mkdir($local_docroot, 0700, true);
        $local_index_entries = [];
        for ($index = 0; $index < 257; ++$index) {
            $local_relative_path = sprintf('file-%04d.txt', $index);
            $path = $local_docroot . '/' . $local_relative_path;
            file_put_contents($path, 'x');
            $stat = lstat($path);
            $this->assertIsArray($stat);
            $local_index_entries[$local_relative_path] = [$stat['ctime'], $stat['size'], 'file'];
        }
        $push_state_directory = $this->root . '/killed-index-state';
        $local_index_fixture_file = $this->root . '/killed-index-local-index.jsonl';
        $this->writeIndex($local_index_fixture_file, $local_index_entries);
        $this->seedLocalIndex($push_state_directory, $local_index_fixture_file);
        $options = $this->senderOptions($local_docroot, $push_state_directory);

        $child = pcntl_fork();
        $this->assertNotSame(-1, $child);
        if ($child === 0) {
            $sender = $this->startSender($options);
            $this->takeSenderStepsUntilPhase($sender, 'planning');
            $this->takeSenderStepsUntilPlanPhase(
                $sender,
                $push_state_directory,
                'indexing'
            );
            if (!$sender->next_step()) {
                exit(2);
            }
            posix_kill(getmypid(), SIGKILL);
            exit(3);
        }

        pcntl_waitpid($child, $child_status);
        $this->assertTrue(pcntl_wifsignaled($child_status));
        $this->assertSame(SIGKILL, pcntl_wtermsig($child_status));
        $state = $this->loadActiveState($push_state_directory);
        $this->assertIsArray($state);
        $this->assertSame('planning', $state['phase']);
        $plan_cursor = $this->loadPlanPosition($push_state_directory);
        $this->assertSame('indexing', $plan_cursor['phase']);
        $this->assertGreaterThan(0, $plan_cursor['fresh_local_index_byte_offset']);

        $result = $this->runSender($local_docroot, $push_state_directory);

        $this->assertSame('complete', $result['status']);
        $local_index_lines = file(
            $this->localIndexFile(dirname($push_state_directory)),
            FILE_IGNORE_NEW_LINES
        );
        $this->assertIsArray($local_index_lines);
        $this->assertCount(257, $local_index_lines);
    }

    /**
     * Retains the path lists and current local file until close().
     */
    public function testHighLevelSenderRetainsOpenFilesUntilClose(): void
    {
        $local_docroot = $this->root . '/retained-handles-local-docroot';
        mkdir($local_docroot, 0700, true);
        file_put_contents($local_docroot . '/file.bin', str_repeat('A', 130));
        $local_index_fixture_file = $this->root . '/retained-handles-local-index.jsonl';
        $local_index_entries = [];
        for ($index = 0; $index < 20; ++$index) {
            $local_index_entries[sprintf('delete-%02d.txt', $index)] = [1, 1, 'file'];
        }
        $this->writeIndex($local_index_fixture_file, $local_index_entries);
        $push_state_directory = $this->root . '/retained-handles-state';
        $this->seedLocalIndex($push_state_directory, $local_index_fixture_file);

        $local_paths_to_push_handle_property = new ReflectionProperty(
            PushFilesSender::class,
            'local_paths_to_push_handle'
        );
        $local_file_handle_property = new ReflectionProperty(PushFilesSender::class, 'local_file_handle');
        $local_paths_to_delete_handle_property = new ReflectionProperty(
            PushFilesSender::class,
            'local_paths_to_delete_handle'
        );
        $push_stream_client_property = new ReflectionProperty(PushFilesSender::class, 'push_stream_client');
        $curl_handle_property = new ReflectionProperty(MultipartPushStreamClient::class, 'curl_handle');
        $options = $this->senderOptions($local_docroot, $push_state_directory);
        $sender = $this->startSender($options);
        try {
            $this->takeSenderStepsUntilPhase($sender, 'pushing_paths');
            $planning_result = $this->senderResult($sender);
            $this->assertSame('pushing_paths', $planning_result['phase']);
            clearstatcache(true, $push_state_directory . '/sender.json');
            $state_inode_before_upload = fileinode($push_state_directory . '/sender.json');
            $this->assertIsInt($state_inode_before_upload);

            $sender->next_step();

            $first_file_chunk = $this->senderResult($sender);
            $this->assertSame('pushing_paths', $first_file_chunk['phase']);

            $local_paths_to_push_handle = $local_paths_to_push_handle_property->getValue($sender);
            $local_file_handle = $local_file_handle_property->getValue($sender);
            $this->assertIsResource($local_paths_to_push_handle);
            $this->assertIsResource($local_file_handle);
            $local_file_position = ftell($local_file_handle);
            $this->assertIsInt($local_file_position);
            $local_paths_to_push_position = ftell($local_paths_to_push_handle);
            $this->assertIsInt($local_paths_to_push_position);
            $push_stream_client = $push_stream_client_property->getValue($sender);
            $curl_handle = $curl_handle_property->getValue($push_stream_client);
            $this->assertNotNull($curl_handle);

            $sender->next_step();

            $second_file_chunk = $this->senderResult($sender);
            $this->assertSame('pushing_paths', $second_file_chunk['phase']);
            $this->assertSame($local_paths_to_push_handle, $local_paths_to_push_handle_property->getValue($sender));
            $this->assertSame($local_file_handle, $local_file_handle_property->getValue($sender));
            $this->assertGreaterThan($local_file_position, ftell($local_file_handle));
            $this->assertSame($local_paths_to_push_position, ftell($local_paths_to_push_handle));
            $this->assertSame($curl_handle, $curl_handle_property->getValue($push_stream_client));
            clearstatcache(true, $push_state_directory . '/sender.json');
            $this->assertSame($state_inode_before_upload, fileinode($push_state_directory . '/sender.json'));
            $finished_upload_requests_before_close = $this->countEndpointRequests('push_upload');

        } finally {
            $this->closeSender($sender);
        }
        $this->assertNull($local_paths_to_push_handle_property->getValue($sender));
        $this->assertNull($local_file_handle_property->getValue($sender));
        $this->assertFalse(is_resource($local_paths_to_push_handle));
        $this->assertFalse(is_resource($local_file_handle));
        $this->assertNull($curl_handle_property->getValue($push_stream_client));
        $this->assertSame($finished_upload_requests_before_close, $this->countEndpointRequests('push_upload'));
        clearstatcache(true, $push_state_directory . '/sender.json');
        $this->assertSame($state_inode_before_upload, fileinode($push_state_directory . '/sender.json'));

        $sender = $this->resumeSender($options);
        try {
            $this->takeSenderStepsUntilPhase($sender, 'pushing_deletes');
            $sender->next_step();
            $first_delete_chunk = $this->senderResult($sender);
            $this->assertSame('pushing_deletes', $first_delete_chunk['phase']);
            $local_paths_to_delete_handle = $local_paths_to_delete_handle_property->getValue($sender);
            $this->assertIsResource($local_paths_to_delete_handle);
            $local_paths_to_delete_position = ftell($local_paths_to_delete_handle);
            $this->assertIsInt($local_paths_to_delete_position);

            $sender->next_step();

            $second_delete_chunk = $this->senderResult($sender);
            $this->assertSame('pushing_deletes', $second_delete_chunk['phase']);
            $this->assertSame(
                $local_paths_to_delete_handle,
                $local_paths_to_delete_handle_property->getValue($sender)
            );
            $this->assertGreaterThan(
                $local_paths_to_delete_position,
                ftell($local_paths_to_delete_handle)
            );
        } finally {
            $this->closeSender($sender);
        }
        $this->assertNull($local_paths_to_delete_handle_property->getValue($sender));
        $this->assertFalse(is_resource($local_paths_to_delete_handle));
    }

    /**
     * Cancels an open request before changing the durable phase to removal.
     */
    public function testHighLevelSenderCancelsAnOpenRequestBeforeRemovingAChangedLocalPath(): void
    {
        $local_docroot = $this->root . '/cancel-before-remove-local-docroot';
        mkdir($local_docroot, 0700, true);
        file_put_contents($local_docroot . '/first.txt', 'a');
        file_put_contents($local_docroot . '/second.txt', 'b');
        $push_state_directory = $this->root . '/cancel-before-remove-state';
        $options = $this->senderOptions($local_docroot, $push_state_directory);
        $push_stream_client_property = new ReflectionProperty(PushFilesSender::class, 'push_stream_client');
        $curl_handle_property = new ReflectionProperty(MultipartPushStreamClient::class, 'curl_handle');

        $sender = $this->startSender($options);
        try {
            $this->takeSenderStepsUntilPhase($sender, 'pushing_paths');
            $this->assertSame('pushing_paths', $sender->get_phase());

            $sender->next_step();
            $push_stream_client = $push_stream_client_property->getValue($sender);
            $this->assertNotNull($curl_handle_property->getValue($push_stream_client));

            file_put_contents($local_docroot . '/second.txt', 'changed');
            clearstatcache(true, $local_docroot . '/second.txt');
            $sender->next_step();

            $this->assertSame('removing', $sender->get_phase());
            $this->assertSame('continue', $sender->get_status());
            $this->assertNull($sender->get_reason());
            $this->assertNull($sender->get_detail());
            $this->assertNull($curl_handle_property->getValue($push_stream_client));
            $this->assertTrue($sender->next_step());
            $this->assertSame('discarding_plan', $sender->get_phase());
            $state = $this->loadActiveState($push_state_directory);
            $this->assertIsArray($state);
            $this->assertNull($state['push_plan_cursor']);
            $this->assertDirectoryExists($push_state_directory . '/plan');
            $this->assertFalse($sender->next_step());
            $this->assertSame('restart', $sender->get_status());
            $this->assertSame('local_path_changed', $sender->get_reason());
        } finally {
            $this->closeSender($sender);
        }
    }

    /**
     * Continues from the durable boundary after the caller cancels an open request.
     */
    public function testHighLevelSenderContinuesAfterCancellingAnOpenRequest(): void
    {
        $local_docroot = $this->root . '/cancel-and-continue-local-docroot';
        mkdir($local_docroot, 0700, true);
        $contents = str_repeat('a', 130);
        file_put_contents($local_docroot . '/file.bin', $contents);
        $push_state_directory = $this->root . '/cancel-and-continue-state';
        $options = $this->senderOptions($local_docroot, $push_state_directory);
        $upload_request_stage_property = new ReflectionProperty(PushFilesSender::class, 'upload_request_stage');

        $sender = $this->startSender($options);
        try {
            $this->takeSenderStepsUntilPhase($sender, 'pushing_paths');
            $sender->next_step();
            $this->assertSame('sending_parts', $upload_request_stage_property->getValue($sender));

            $state_before_cancel = $this->loadActiveState($push_state_directory);
            $this->assertIsArray($state_before_cancel);
            $this->assertSame(0, $state_before_cancel['local_paths_to_push_byte_offset']);
            $this->assertSame(1, $this->countEndpointRequests('push_status'));
            $sender->cancel();
            $this->assertSame('closed', $upload_request_stage_property->getValue($sender));
            $this->assertSame('continue', $sender->get_status());
            $this->assertSame('pushing_paths', $sender->get_phase());
            $this->assertTrue($sender->next_step());
            $this->assertSame('sending_parts', $upload_request_stage_property->getValue($sender));
            $this->assertSame(2, $this->countEndpointRequests('push_status'));
            $sender->cancel();
            $this->assertSame('closed', $upload_request_stage_property->getValue($sender));
        } finally {
            $this->closeSender($sender);
        }

        $result = $this->runSender($local_docroot, $push_state_directory);

        $this->assertSame('complete', $result['status']);
        $this->assertSame($contents, file_get_contents($this->docroot . '/file.bin'));
    }

    /**
     * Continues from the last durable boundary after a process dies with a request open.
     */
    public function testHighLevelSenderContinuesAfterProcessDeathWithAnOpenRequest(): void
    {
        if (
            !function_exists('pcntl_fork')
            || !function_exists('posix_kill')
            || !defined('SIGKILL')
        ) {
            $this->markTestSkipped('Open-request process-death coverage requires pcntl and posix.');
        }
        $local_docroot = $this->root . '/killed-request-local-docroot';
        mkdir($local_docroot, 0700, true);
        $contents = str_repeat('k', 130);
        file_put_contents($local_docroot . '/file.bin', $contents);
        $push_state_directory = $this->root . '/killed-request-state';
        $request_open_marker = $this->root . '/request-open';
        $options = $this->senderOptions($local_docroot, $push_state_directory);

        $child = pcntl_fork();
        $this->assertNotSame(-1, $child);
        if ($child === 0) {
            $sender = $this->startSender($options);
            for ($step = 0; $step < 300 && $sender->get_phase() !== 'pushing_paths'; ++$step) {
                if (!$sender->next_step()) {
                    exit(2);
                }
            }
            if ($sender->get_phase() !== 'pushing_paths' || !$sender->next_step()) {
                exit(3);
            }
            $push_stream_client_property = new ReflectionProperty(
                PushFilesSender::class,
                'push_stream_client'
            );
            $curl_handle_property = new ReflectionProperty(
                MultipartPushStreamClient::class,
                'curl_handle'
            );
            $push_stream_client = $push_stream_client_property->getValue($sender);
            if ($curl_handle_property->getValue($push_stream_client) === null) {
                exit(4);
            }
            file_put_contents($request_open_marker, 'open');
            posix_kill(getmypid(), SIGKILL);
            exit(5);
        }

        pcntl_waitpid($child, $child_status);
        $this->assertTrue(pcntl_wifsignaled($child_status));
        $this->assertSame(SIGKILL, pcntl_wtermsig($child_status));
        $this->assertFileExists($request_open_marker);
        $state = $this->loadActiveState($push_state_directory);
        $this->assertIsArray($state);
        $this->assertSame('pushing_paths', $state['phase']);
        $this->assertSame(0, $state['local_paths_to_push_byte_offset']);

        $result = $this->runSender($local_docroot, $push_state_directory);

        $this->assertSame('complete', $result['status']);
        $this->assertSame($contents, file_get_contents($this->docroot . '/file.bin'));
    }

    /**
     * Removes a push session when a local path to push disappears.
     */
    public function testHighLevelSenderRemovesSessionWhenLocalPathToPushDisappears(): void
    {
        $local_docroot = $this->root . '/deleted-local-docroot';
        mkdir($local_docroot, 0700, true);
        file_put_contents($local_docroot . '/large.bin', str_repeat('A', 2000));
        $push_state_directory = $this->root . '/deleted-local-state';

        for ($step = 0; $step < 30; ++$step) {
            $result = $this->nextSenderDurableBoundary($local_docroot, $push_state_directory);
            $this->assertNotSame('failed', $result['status'], (string) json_encode($result));
            $state = $this->loadActiveState($push_state_directory);
            if (is_array($state) && $state['phase'] === 'pushing_paths' && $step >= 2) {
                break;
            }
        }
        $this->assertIsArray($state);
        $push_session_id = $state['push_session_id'];
        unlink($local_docroot . '/large.bin');

        for (; $step < 60; ++$step) {
            $result = $this->nextSenderDurableBoundary($local_docroot, $push_state_directory);
            $this->assertNotSame('failed', $result['status'], (string) json_encode($result));
            if ($result['status'] !== 'continue') {
                break;
            }
        }
        $this->assertSame('restart', $result['status'], (string) json_encode($result));
        $this->assertSame('local_path_changed', $result['reason']);
        $this->assertNull($this->loadActiveState($push_state_directory));
        $this->assertDirectoryDoesNotExist($push_state_directory . '/plan');
        $this->assertFileDoesNotExist($push_state_directory . '/excluded_paths.json');
        $this->assertDirectoryDoesNotExist($this->reprint_directory . '/.reprint/push/' . $push_session_id);
    }

    /**
     * Removes work selected from an older local-file version.
     */
    public function testHighLevelSenderRemovesSessionWhenPlannedFileChangesDuringUpload(): void
    {
        $local_docroot = $this->root . '/changed-planned-file-docroot';
        mkdir($local_docroot, 0700, true);
        file_put_contents($local_docroot . '/large.bin', str_repeat('A', 2000));
        $push_state_directory = $this->root . '/changed-planned-file-state';

        for ($step = 0; $step < 30; ++$step) {
            $result = $this->nextSenderDurableBoundary($local_docroot, $push_state_directory);
            $this->assertNotSame('failed', $result['status'], (string) json_encode($result));
            $state = $this->loadActiveState($push_state_directory);
            if (is_array($state) && $state['phase'] === 'pushing_paths' && $step >= 2) {
                break;
            }
        }
        $this->assertIsArray($state);
        $push_session_id = $state['push_session_id'];

        sleep(1);
        file_put_contents($local_docroot . '/large.bin', str_repeat('B', 2000));
        clearstatcache(true, $local_docroot . '/large.bin');

        $result = $this->nextSenderDurableBoundary($local_docroot, $push_state_directory);
        $this->assertSame('continue', $result['status']);
        $this->assertSame('removing', $result['phase']);
        $this->assertNull($result['reason']);
        $this->assertNull($result['detail']);

        for (; $step < 60; ++$step) {
            $result = $this->nextSenderDurableBoundary($local_docroot, $push_state_directory);
            $this->assertNotSame('failed', $result['status'], (string) json_encode($result));
            if ($result['status'] !== 'continue') {
                break;
            }
        }
        $this->assertSame('restart', $result['status']);
        $this->assertSame('local_path_changed', $result['reason']);
        $this->assertNull($this->loadActiveState($push_state_directory));
        $this->assertDirectoryDoesNotExist($push_state_directory . '/plan');
        $this->assertFileDoesNotExist($push_state_directory . '/excluded_paths.json');
        $this->assertDirectoryDoesNotExist($this->reprint_directory . '/.reprint/push/' . $push_session_id);
    }

    /**
     * Rejects an empty-directory selection after that directory gains a child.
     */
    public function testHighLevelSenderRemovesSessionWhenPlannedEmptyDirectoryChanges(): void
    {
        $local_docroot = $this->root . '/changed-empty-directory-docroot';
        mkdir($local_docroot . '/empty', 0700, true);
        $push_state_directory = $this->root . '/changed-empty-directory-state';
        $options = $this->senderOptions($local_docroot, $push_state_directory);

        $sender = $this->startSender($options);
        try {
            $this->takeSenderStepsUntilPhase($sender, 'pushing_paths');
            $this->assertSame('pushing_paths', $sender->get_phase());
            file_put_contents($local_docroot . '/empty/child.txt', 'new');

            $sender->next_step();

            $result = $this->senderResult($sender);
        } finally {
            $this->closeSender($sender);
        }

        $this->assertSame('continue', $result['status']);
        $this->assertSame('removing', $result['phase']);
        $this->assertNull($result['reason']);
        $this->assertNull($result['detail']);
    }

    /**
     * Removes a push session when a local path changes to an unsupported type.
     */
    public function testHighLevelSenderRemovesSessionWhenLocalPathChangesToUnsupportedType(): void
    {
        if (!function_exists('posix_mkfifo')) {
            $this->markTestSkipped('posix_mkfifo() is unavailable.');
        }

        $local_docroot = $this->root . '/unsupported-local-docroot';
        mkdir($local_docroot, 0700, true);
        file_put_contents($local_docroot . '/value.bin', str_repeat('A', 2000));
        $push_state_directory = $this->root . '/unsupported-local-state';

        for ($step = 0; $step < 30; ++$step) {
            $result = $this->nextSenderDurableBoundary($local_docroot, $push_state_directory);
            $this->assertNotSame('failed', $result['status'], (string) json_encode($result));
            $state = $this->loadActiveState($push_state_directory);
            if (is_array($state) && $state['phase'] === 'pushing_paths' && $step >= 2) {
                break;
            }
        }
        $this->assertIsArray($state);

        unlink($local_docroot . '/value.bin');
        $this->assertTrue(posix_mkfifo($local_docroot . '/value.bin', 0600));

        $result = $this->nextSenderDurableBoundary($local_docroot, $push_state_directory);
        $this->assertSame('continue', $result['status']);
        $this->assertSame('removing', $result['phase']);
        $this->assertNull($result['reason']);
        $this->assertNull($result['detail']);
    }

    /**
     * Applies receiver exclusions without maintaining a second baseline model.
     */
    public function testHighLevelSenderUsesReceiverExclusionsInPushPlan(): void
    {
        $local_docroot = $this->root . '/excluded-local-docroot';
        mkdir($local_docroot . '/preserved', 0700, true);
        file_put_contents($local_docroot . '/preserved/value.txt', 'local-change');
        file_put_contents($local_docroot . '/public.txt', 'public-change');
        $push_state_directory = $this->root . '/excluded-state';

        $result = $this->runSender($local_docroot, $push_state_directory);

        $this->assertSame('complete', $result['status'], (string) json_encode($result));
        $this->assertSame('keep', file_get_contents($this->docroot . '/preserved/value.txt'));
        $this->assertSame('public-change', file_get_contents($this->docroot . '/public.txt'));
        $this->assertDirectoryDoesNotExist($push_state_directory . '/plan');
        $saved_local_index = file_get_contents($this->localIndexFile(dirname($push_state_directory)));
        $this->assertIsString($saved_local_index);
        $this->assertStringContainsString(
            '"path":"' . base64_encode('preserved/value.txt') . '"',
            $saved_local_index,
            'Exclusions suppress remote work but remain in the local index saved after the push.'
        );
    }

    /**
     * Holds the Reprint process lock while open and resumes the last returned boundary.
     */
    public function testHighLevelSenderUsesReprintProcessLockAndResumesAfterClose(): void
    {
        $local_docroot = $this->root . '/locked-local-docroot';
        $push_state_directory = $this->root . '/locked-state';
        mkdir($local_docroot, 0700, true);
        mkdir($push_state_directory, 0700, true);
        $process_lock = new ReprintProcessLock($this->root);
        try {
            try {
                $this->startSender(
                    $this->senderOptions($local_docroot, $push_state_directory)
                );
                $this->fail('Starting a sender must fail while another Reprint process owns the state directory.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString(
                    'Another Reprint process is using the state directory',
                    $exception->getMessage()
                );
            }
        } finally {
            $process_lock->close();
        }

        $options = $this->senderOptions($local_docroot, $push_state_directory);
        $sender = $this->startSender($options);
        try {
            $sender->next_step();
            $first = $this->senderResult($sender);
            $this->takeSenderStepsUntilPhase($sender, 'pushing_paths');
            $second = $this->senderResult($sender);
            $this->assertSame('continue', $first['status']);
            $this->assertSame('continue', $second['status']);
            try {
                $this->resumeSender($options);
                $this->fail('Resuming a sender must fail until the open sender is closed.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString(
                    'Another Reprint process is using the state directory',
                    $exception->getMessage()
                );
            }
        } finally {
            $this->closeSender($sender);
        }
        $state_at_caller_stop = $this->loadActiveState($push_state_directory);
        $this->assertIsArray($state_at_caller_stop);
        $this->assertSame('pushing_paths', $state_at_caller_stop['phase']);

        try {
            $sender->next_step();
            $this->fail('A closed sender must reject another step.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('after close()', $exception->getMessage());
        }

        $resumed_sender = $this->resumeSender($options);
        try {
            $resumed_sender->next_step();
            $result_after_resume = $this->senderResult($resumed_sender);
            $this->assertSame('continue', $result_after_resume['status']);
            $this->assertSame('pushing_deletes', $result_after_resume['phase']);
        } finally {
            $this->closeSender($resumed_sender);
        }

        try {
            $this->startSender($options);
            $this->fail('Starting a sender must not replace unfinished active state.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('unfinished active state exists', $exception->getMessage());
        }

        $this->assertSame(
            'complete',
            $this->runSender($local_docroot, $push_state_directory)['status']
        );
    }

    public function testHighLevelSenderKeepsTheFilesystemRootSlash(): void
    {
        $push_state_directory = $this->root . '/root-source-state';
        $sender = $this->startSender(
            $this->senderOptions('/', $push_state_directory)
        );

        try {
            $filesystem_root_property = new ReflectionProperty(
                PushFilesSender::class,
                'filesystem_root'
            );
            $this->assertSame('/', $filesystem_root_property->getValue($sender));
        } finally {
            $this->closeSender($sender);
        }
    }

    /**
     * Leaves a missing local push state directory absent when there is nothing to resume.
     */
    public function testHighLevelSenderDoesNotCreateStateDirectoryWhenResumeHasNoState(): void
    {
        $local_docroot = $this->root . '/missing-state-local-docroot';
        $push_state_directory = $this->root . '/missing-state';
        mkdir($local_docroot, 0700, true);

        try {
            $this->resumeSender(
                $this->senderOptions($local_docroot, $push_state_directory)
            );
            $this->fail('Resuming without active state must fail.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('without unfinished active state', $exception->getMessage());
        }

        $this->assertDirectoryDoesNotExist($push_state_directory);
    }

    /**
     * Leaves active state for a later command after a request failure.
     */
    public function testHighLevelSenderLeavesRequestFailureForTheNextCommand(): void
    {
        $local_docroot = $this->root . '/retry-local-docroot';
        mkdir($local_docroot, 0700, true);
        file_put_contents($local_docroot . '/value.txt', 'value');
        $push_state_directory = $this->root . '/retry-state';

        for ($step = 0; $step < 20; ++$step) {
            $result = $this->nextSenderDurableBoundary($local_docroot, $push_state_directory);
            $this->assertNotSame('failed', $result['status'], (string) json_encode($result));
            $state = $this->loadActiveState($push_state_directory);
            if (is_array($state) && $state['phase'] === 'pushing_paths') {
                break;
            }
        }
        $this->assertIsArray($state);
        $push_lock = fopen(
            $this->reprint_directory . '/.reprint/push/' . $state['push_session_id'] . '/push.lock',
            'r+b'
        );
        $this->assertIsResource($push_lock);
        $this->assertTrue(flock($push_lock, LOCK_EX | LOCK_NB));
        try {
            $result = $this->nextSenderDurableBoundary($local_docroot, $push_state_directory);
        } finally {
            flock($push_lock, LOCK_UN);
            fclose($push_lock);
        }

        $this->assertSame('failed', $result['status']);
        $this->assertSame('lock_acquisition_failure', $result['reason']);
        $this->assertIsArray($this->loadActiveState($push_state_directory));
        $this->assertSame(
            'complete',
            $this->runSender($local_docroot, $push_state_directory)['status']
        );
    }

    /**
     * Returns in-memory sender state to its durable boundary after an upload request fails.
     */
    public function testHighLevelSenderReturnsToDurableStateAfterUploadRequestFailure(): void
    {
        $local_docroot = $this->root . '/failed-upload-state-local-docroot';
        mkdir($local_docroot, 0700, true);
        file_put_contents($local_docroot . '/first.txt', 'first');
        file_put_contents($local_docroot . '/second.txt', 'second');
        $push_state_directory = $this->root . '/failed-upload-state';
        $sender = $this->startSender(
            $this->senderOptions($local_docroot, $push_state_directory)
        );
        $state_property = new ReflectionProperty(PushFilesSender::class, 'state');

        try {
            $this->takeSenderStepsUntilPhase($sender, 'pushing_paths');
            $this->assertTrue($sender->next_step());
            $this->assertTrue($sender->next_step());

            $durable_state = $this->loadActiveState($push_state_directory);
            $this->assertIsArray($durable_state);
            $this->assertNotSame($durable_state, $state_property->getValue($sender));

            $push_lock = fopen(
                $this->reprint_directory . '/.reprint/push/' . $durable_state['push_session_id'] . '/push.lock',
                'r+b'
            );
            $this->assertIsResource($push_lock);
            $this->assertTrue(flock($push_lock, LOCK_EX | LOCK_NB));
            try {
                $this->assertFalse($sender->next_step());
            } finally {
                flock($push_lock, LOCK_UN);
                fclose($push_lock);
            }

            $this->assertSame('failed', $sender->get_status());
            $this->assertSame('lock_acquisition_failure', $sender->get_reason());
            $this->assertSame($durable_state, $state_property->getValue($sender));
        } finally {
            $this->closeSender($sender);
        }
    }

    /**
     * Treats a complete non-JSON push response as a terminal protocol error.
     */
    public function testHighLevelSenderTreatsMalformedPushResponseAsTerminal(): void
    {
        if (!function_exists('pcntl_fork')) {
            $this->markTestSkipped('Malformed push-response coverage requires pcntl.');
        }
        $listener = stream_socket_server('tcp://127.0.0.1:0', $error_number, $error_message);
        $this->assertNotFalse($listener, $error_message);
        $address = stream_socket_get_name($listener, false);
        $this->assertIsString($address);
        $child = pcntl_fork();
        $this->assertNotSame(-1, $child);
        if ($child === 0) {
            $connection = stream_socket_accept($listener, 3);
            if ($connection === false) {
                exit(2);
            }
            $request_head = '';
            while (strpos($request_head, "\r\n\r\n") === false && !feof($connection)) {
                $piece = fread($connection, 4096);
                if (!is_string($piece) || $piece === '') {
                    break;
                }
                $request_head .= $piece;
            }
            $body = '<html>not a push response</html>';
            fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
            fclose($connection);
            fclose($listener);
            exit(0);
        }

        $local_docroot = $this->root . '/malformed-local-docroot';
        $push_state_directory = $this->root . '/malformed-state';
        mkdir($local_docroot, 0700, true);
        $sender = $this->startSender([
            'filesystem_root' => $local_docroot,
            'document_root' => '/',
            'push_state_directory' => $push_state_directory,
            'remote_reprint_api_url' => 'http://' . $address . '/?reprint-api=1',
            'request_context_headers' => [
                'User-Agent' => 'Reprint/1.0',
                'Accept-Language' => 'en-US,en;q=0.9',
                'Referer' => 'http://127.0.0.1/wp-admin/upload.php',
            ],
            'allow_http' => true,
            'envelope_signer' => new Site_Export_HMAC_Client(self::SECRET),
            'connect_timeout' => 2,
            'response_timeout' => 2,
        ]);
        try {
            $this->assertFalse($sender->next_step());
            $this->assertFalse($sender->next_step());
            $result = $this->senderResult($sender);
        } finally {
            $this->closeSender($sender);
        }
        $this->assertFalse($sender->next_step());
        pcntl_waitpid($child, $status);
        fclose($listener);

        $this->assertSame('failed', $result['status'], (string) json_encode($result));
        $this->assertSame('malformed_response', $result['reason']);
        $this->assertIsArray($this->loadActiveState($push_state_directory));
        $this->assertTrue(pcntl_wifexited($status));
        $this->assertSame(0, pcntl_wexitstatus($status));
    }

    /**
     * Reconciles deletion close and commit after their responses are lost.
     */
    public function testHighLevelSenderRepeatsDeletionAndCommitAfterLostResponses(): void
    {
        file_put_contents($this->docroot . '/delete-after-lost-response.txt', 'old');
        $local_docroot = $this->root . '/lost-response-local-docroot';
        mkdir($local_docroot, 0700, true);
        $local_index_fixture_file = $this->root . '/lost-response-local-index.jsonl';
        $this->writeIndex($local_index_fixture_file, [
            'delete-after-lost-response.txt' => [1, 3, 'file'],
        ]);
        $push_state_directory = $this->root . '/lost-response-state';
        $this->seedLocalIndex($push_state_directory, $local_index_fixture_file);

        for ($step = 0; $step < 30; ++$step) {
            $result = $this->nextSenderDurableBoundary($local_docroot, $push_state_directory);
            $this->assertNotSame('failed', $result['status'], (string) json_encode($result));
            $state = $this->loadActiveState($push_state_directory);
            if (is_array($state) && $state['phase'] === 'pushing_deletes') {
                break;
            }
        }
        $this->assertIsArray($state);
        $deletions = (string) file_get_contents($push_state_directory . '/plan/local_paths_to_delete');
        $this->assertSame("delete-after-lost-response.txt\0", $deletions);
        $boundary = 'reprint-lost-delete-response';
        $delete_body = '--' . $boundary . "\r\n"
            . "X-Chunk-Type: delete-list\r\n"
            . "X-Delete-Offset: 0\r\n"
            . "Content-Type: application/octet-stream\r\n"
            . 'Content-Length: ' . strlen($deletions) . "\r\n\r\n"
            . $deletions . "\r\n"
            . '--' . $boundary . "\r\n"
            . "X-Chunk-Type: delete-list\r\n"
            . 'X-Delete-Offset: ' . strlen($deletions) . "\r\n"
            . "X-Delete-Complete: 1\r\n"
            . "Content-Type: application/octet-stream\r\n"
            . "Content-Length: 0\r\n\r\n\r\n"
            . '--' . $boundary . "--\r\n";
        $this->sendPostAndDiscardResponse(
            $this->remote_reprint_api_url . '&endpoint=push_upload&push_session_id=' . $state['push_session_id'],
            'multipart/mixed; boundary=' . $boundary,
            $delete_body
        );

        for (; $step < 70; ++$step) {
            $result = $this->nextSenderDurableBoundary($local_docroot, $push_state_directory);
            $this->assertNotSame('failed', $result['status'], (string) json_encode($result));
            $state = $this->loadActiveState($push_state_directory);
            if (is_array($state) && $state['phase'] === 'committing') {
                break;
            }
        }
        $this->assertIsArray($state);
        $this->sendPostAndDiscardResponse(
            $this->remote_reprint_api_url . '&endpoint=push_commit&push_session_id=' . $state['push_session_id'],
            null,
            ''
        );

        for (; $step < 140; ++$step) {
            $result = $this->nextSenderDurableBoundary($local_docroot, $push_state_directory);
            $this->assertNotSame('failed', $result['status'], (string) json_encode($result));
            if ($result['status'] !== 'continue') {
                break;
            }
        }
        $this->assertSame('complete', $result['status'], (string) json_encode($result));
        $this->assertFileDoesNotExist($this->docroot . '/delete-after-lost-response.txt');
        $this->assertNull($this->loadActiveState($push_state_directory));
    }

    public function testFilesDiffAndPushLeaveTheActiveLocalSqliteDatabaseBehind(): void
    {
        $filesystem_root = $this->root . '/sqlite-local';
        $state_directory = $this->root . '/sqlite-state';
        mkdir($filesystem_root . '/wp-content/database', 0700, true);
        $database_path = $filesystem_root . '/wp-content/database/custom.sqlite';
        $database = new PDO('sqlite:' . $database_path);
        $database->exec('CREATE TABLE local_data (value TEXT)');
        unset($database);
        foreach (['-wal', '-shm', '-journal', '.reprint-import.lock'] as $suffix) {
            file_put_contents($database_path . $suffix, 'local database companion');
        }
        file_put_contents($filesystem_root . '/theme.css', 'body {}');
        file_put_contents($filesystem_root . '/ordinary.sqlite', 'site content');
        $this->writeFilesPushPreflight($state_directory, '/');
        $client = new ImportClient($this->remote_reprint_api_url, $state_directory, $filesystem_root, ['allow_http' => true]);
        $client->get_state()->set_preflight_record([
            'http_code' => 200,
            'data' => ['runtime' => ['document_root' => '/']],
        ]);
        $client->get_state()->apply->target_engine = 'sqlite';
        $client->get_state()->apply->target_sqlite_path = $database_path;
        $client->save_state();
        file_put_contents(dirname($this->filesPushStateDirectory($state_directory)) . '/local_index.jsonl', '');

        $diff = $this->runFilesDiffCli($filesystem_root, $state_directory);
        $this->assertSame(0, $diff['exit'], $diff['output']);
        $paths = array_column($this->cliJsonLines($diff['stdout']), 'path_b64');
        $this->assertNotContains(base64_encode('wp-content/database/custom.sqlite'), $paths);
        $this->assertContains(base64_encode('ordinary.sqlite'), $paths);
        $push = $this->runFilesPushCli($filesystem_root, $state_directory);
        $this->assertSame(0, $push['exit'], $push['output']);
        $this->assertSame('body {}', file_get_contents($this->docroot . '/theme.css'));
        $this->assertSame('site content', file_get_contents($this->docroot . '/ordinary.sqlite'));
        foreach (['', '-wal', '-shm', '-journal', '.reprint-import.lock'] as $suffix) {
            $this->assertFileDoesNotExist($this->docroot . '/wp-content/database/custom.sqlite' . $suffix);
            $this->assertFileExists($database_path . $suffix);
        }
    }

    public function testCompletedFilesPushWritesTheLocalIndexUsedByFilesDiff(): void
    {
        $local_docroot = $this->root . '/push-diff-local-docroot';
        $state_directory = $this->root . '/push-diff-state';
        mkdir($local_docroot, 0700, true);
        mkdir($state_directory, 0700, true);
        file_put_contents($local_docroot . '/pushed.txt', 'pushed content');

        $push = $this->runFilesPushCli($local_docroot, $state_directory);
        $this->assertSame(0, $push['exit'], $push['output']);
        $push_state_directory = $this->filesPushStateDirectory($state_directory);
        $this->assertFileExists($this->localIndexFile(dirname($push_state_directory)));

        $empty_diff = $this->runFilesDiffCli($local_docroot, $state_directory);
        $this->assertSame(0, $empty_diff['exit'], $empty_diff['output']);
        $report = [
            'type' => 'reprint_report',
            'schema_version' => 1,
            'command' => 'files-diff',
            'status' => 'complete',
            'exit_code' => 0,
            'failed_stage' => null,
            'error' => null,
            'error_code' => null,
        ];
        $this->assertSame([
            [
                'command' => 'files-diff',
                'status' => 'complete',
                'local_paths_to_push' => 0,
                'local_paths_to_delete' => 0,
            ],
            $report,
        ], $this->cliJsonLines($empty_diff['stdout']));

        file_put_contents($local_docroot . '/pushed.txt', 'edited after the push');

        $changed_diff = $this->runFilesDiffCli($local_docroot, $state_directory);
        $this->assertSame(0, $changed_diff['exit'], $changed_diff['output']);
        $changed_stat = lstat($local_docroot . '/pushed.txt');
        $this->assertIsArray($changed_stat);
        $this->assertSame([
            [
                'command' => 'files-diff',
                'action' => 'push',
                'path_b64' => base64_encode('pushed.txt'),
                'type' => 'file',
                'size' => (int) $changed_stat['size'],
                'ctime' => (int) $changed_stat['ctime'],
            ],
            [
                'command' => 'files-diff',
                'status' => 'complete',
                'local_paths_to_push' => 1,
                'local_paths_to_delete' => 0,
            ],
            $report,
        ], $this->cliJsonLines($changed_diff['stdout']));
    }

    /**
     * Runs files-diff with JSONL output for the same remote Reprint API URL
     * and state directory a push CLI used.
     *
     * @return array{exit:int,stdout:string,stderr:string,output:string}
     */
    private function runFilesDiffCli(string $local_docroot, string $state_directory): array
    {
        $process = proc_open(
            [
                PHP_BINARY,
                __DIR__ . '/../packages/reprint-client/bin/reprint-client',
                'files-diff',
                $this->remote_reprint_api_url,
                '--allow-unsafe-http',
                '--state-dir=' . $state_directory,
                '--fs-root=' . $local_docroot,
                '--progress=jsonl',
            ],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
            $this->root
        );
        $this->assertIsResource($process);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        $this->assertIsString($stdout);
        $this->assertIsString($stderr);
        return [
            'exit' => $exit,
            'stdout' => $stdout,
            'stderr' => $stderr,
            'output' => $stdout . $stderr,
        ];
    }

    /** @dataProvider hostPluginRuntimeOptions */
    public function testDefaultPullThenThemePushPreservesHostPlugins(?array $runtime_options, ?string $resume_phase = null): void
    {
        $this->writeDocrootConfiguration([
            'document_root' => $this->docroot,
            'maximum_part_bytes' => 256,
        ]);
        $remote_document_root = (string) realpath($this->docroot);
        $filesystem_root = $this->root . '/pulled-files';
        $state_directory = $this->root . '/pull-push-state';
        $local_document_root = $filesystem_root . $remote_document_root;
        $host_plugin_files = [
            'wp-content/mu-plugins/wpcomsh-loader.php' => '<?php // Host loader',
            'wp-content/mu-plugins/wpcomsh/plugin.php' => '<?php // Host package',
            'wp-content/plugins/pressable-onepress-login/plugin.php' => '<?php // Host sign-on',
        ];
        $theme_document_root_relative_path = 'wp-content/themes/example/style.css';
        $client = $this->writeHostPluginSourceSite(
            $remote_document_root,
            $filesystem_root,
            $state_directory,
            $host_plugin_files + [$theme_document_root_relative_path => 'body { color: red; }']
        );
        $pulled = $this->runFilesPullCli($filesystem_root, $state_directory);
        $this->assertSame(0, $pulled['exit'], $pulled['output']);
        foreach ($host_plugin_files as $document_root_relative_path => $contents) {
            $this->assertFileExists($local_document_root . '/' . $document_root_relative_path);
            $this->assertSame($contents, file_get_contents($local_document_root . '/' . $document_root_relative_path));
        }

        if ($runtime_options !== null) {
            $runtime_command = [
                PHP_BINARY,
                __DIR__ . '/../packages/reprint-client/bin/reprint-client',
                'apply-runtime',
                $this->remote_reprint_api_url,
                '--allow-unsafe-http',
                '--state-dir=' . $state_directory,
                '--fs-root=' . $filesystem_root,
                '--runtime=php-builtin',
                '--output-dir=' . $this->root . '/runtime',
                '--target-engine=mysql',
                '--target-db=local-wordpress',
                '--target-user=local-user',
            ];
            exec(implode(' ', array_map('escapeshellarg', array_merge($runtime_command, $runtime_options))) . ' 2>&1', $runtime_output, $runtime_exit);
            $this->assertSame(0, $runtime_exit, implode("\n", $runtime_output));
            foreach ($host_plugin_files as $document_root_relative_path => $contents) {
                $this->assertFileDoesNotExist($local_document_root . '/' . $document_root_relative_path);
            }
            // Deleting the now-empty parents must not delete their host plugins remotely.
            rmdir($local_document_root . '/wp-content/mu-plugins');
            rmdir($local_document_root . '/wp-content/plugins');
        }

        file_put_contents($local_document_root . '/' . $theme_document_root_relative_path, 'body { color: blue; }');
        $diff = $this->runFilesDiffCli($filesystem_root, $state_directory);
        if ($resume_phase !== null) {
            $runtime_state = json_decode(file_get_contents($client->pull_state_directory . '/state.json'), true, 512, JSON_THROW_ON_ERROR);
            $sender_options = $this->filesPushSenderOptions($filesystem_root, $this->filesPushStateDirectory($state_directory));
            $sender_options['document_root'] = $remote_document_root;
            $sender_options['excluded_paths'] = $runtime_state['apply']['remote_paths_removed_from_local_site'];
            $sender = $this->startSender($sender_options);
            try {
                $this->takeSenderStepsUntilPhase($sender, $resume_phase);
                $sender->cancel();
            } finally {
                $this->closeSender($sender);
            }
            // Runtime cleanup cannot change the exclusions of an unfinished push.
            $repeated_runtime_output = [];
            exec(implode(' ', array_map('escapeshellarg', $runtime_command)) . ' 2>&1', $repeated_runtime_output, $repeated_runtime_exit);
            $this->assertSame(1, $repeated_runtime_exit);
            $this->assertStringContainsString('Finish the interrupted files-push', implode("\n", $repeated_runtime_output));
        }
        $pushed = $this->runFilesPushCli($filesystem_root, $state_directory, [], $remote_document_root);

        $this->assertSame(0, $pushed['exit'], $pushed['output']);
        $this->assertSame(1, $this->lastCliCommandResult($pushed['stdout'])['files_total']);
        $this->assertSame('body { color: blue; }', file_get_contents($remote_document_root . '/' . $theme_document_root_relative_path));
        foreach ($host_plugin_files as $document_root_relative_path => $contents) {
            $this->assertFileExists($remote_document_root . '/' . $document_root_relative_path);
            $this->assertSame($contents, file_get_contents($remote_document_root . '/' . $document_root_relative_path));
        }
        $this->assertSame(0, $diff['exit'], $diff['output']);
        $this->assertSame(1, $this->lastCliCommandResult($diff['stdout'])['local_paths_to_push']);
        $this->assertSame(0, $this->lastCliCommandResult($diff['stdout'])['local_paths_to_delete']);
    }

    public static function hostPluginRuntimeOptions(): array
    {
        return [
            'download only' => [null],
            'default local setup' => [[]],
            'explicit local cleanup' => [['--exclude-host-plugins']],
            'resume before create' => [[], 'creating'],
            'resume before plan' => [[], 'starting_plan'],
            'resume during plan' => [[], 'planning'],
            'resume before upload' => [[], 'pushing_paths'],
        ];
    }

    /** @dataProvider localRemovalsBesideExcludedHostPlugins */
    public function testExcludedHostPluginPullThenPushOfSiblingRemovalPreservesRemoteHostPlugins(bool $remove_parent_directory): void
    {
        $this->writeDocrootConfiguration([
            'document_root' => $this->docroot,
            'maximum_part_bytes' => 256,
        ]);
        $remote_document_root = (string) realpath($this->docroot);
        $filesystem_root = $this->root . '/pulled-files';
        $state_directory = $this->root . '/pull-push-state';
        $local_document_root = $filesystem_root . $remote_document_root;
        $host_plugin_document_root_relative_path = 'wp-content/plugins/pressable-onepress-login/plugin.php';
        $host_plugin_contents = '<?php // Host sign-on';
        $this->writeHostPluginSourceSite(
            $remote_document_root,
            $filesystem_root,
            $state_directory,
            [
                $host_plugin_document_root_relative_path => $host_plugin_contents,
                // The host plugin shares its parent directory with one site plugin.
                'wp-content/plugins/contact-form-7/wp-contact-form-7.php' => '<?php // Contact Form 7',
            ]
        );

        $pulled = $this->runFilesPullCli($filesystem_root, $state_directory, ['--exclude-host-plugins']);

        $this->assertSame(0, $pulled['exit'], $pulled['output']);
        $this->assertFileDoesNotExist($local_document_root . '/' . $host_plugin_document_root_relative_path);
        $this->assertSame(
            [$this->skippedHostPluginNote($remote_document_root, 'wp-content/plugins/pressable-onepress-login')],
            $this->readPathNotes($state_directory)
        );

        // Removing the only local plugin leaves plugins empty.
        unlink($local_document_root . '/wp-content/plugins/contact-form-7/wp-contact-form-7.php');
        rmdir($local_document_root . '/wp-content/plugins/contact-form-7');
        if ($remove_parent_directory) {
            rmdir($local_document_root . '/wp-content/plugins');
        }
        $pushed = $this->runFilesPushCli($filesystem_root, $state_directory, [], $remote_document_root);

        $this->assertSame(0, $pushed['exit'], $pushed['output']);
        $this->assertFileExists($remote_document_root . '/' . $host_plugin_document_root_relative_path);
        $this->assertSame($host_plugin_contents, file_get_contents($remote_document_root . '/' . $host_plugin_document_root_relative_path));
        $this->assertDirectoryDoesNotExist($remote_document_root . '/wp-content/plugins/contact-form-7');
    }

    public static function localRemovalsBesideExcludedHostPlugins(): array
    {
        return [
            'parent directory left empty' => [false],
            'parent directory removed' => [true],
        ];
    }

    /**
     * Files-pull saves its remote index position every 50 parts. With
     * 100-entry parts, 5,000 files of a second host plugin which the index
     * lists after the first put such a save after the first host plugin's
     * part and before the index completes. The second host plugin lives in
     * another parent directory, so its record cannot protect the first.
     *
     * @dataProvider excludedHostPluginPullStops
     */
    public function testExcludedHostPluginPullStoppedDuringIndexThenPushPreservesRemoteHostPlugin(string $stop): void
    {
        if (
            !function_exists('pcntl_fork')
            || !function_exists('posix_kill')
            || !defined('SIGKILL')
        ) {
            $this->markTestSkipped('Files-pull process-death coverage requires pcntl and posix.');
        }
        $this->writeDocrootConfiguration([
            'document_root' => $this->docroot,
            'maximum_part_bytes' => 256,
        ]);
        $remote_document_root = (string) realpath($this->docroot);
        $filesystem_root = $this->root . '/pulled-files';
        $state_directory = $this->root . '/pull-push-state';
        $local_document_root = $filesystem_root . $remote_document_root;
        $host_plugin_directory = 'wp-content/mu-plugins/wpcomsh';
        $host_plugin_document_root_relative_path = $host_plugin_directory . '/plugin.php';
        $host_plugin_contents = '<?php // Host package';
        $this->writeHostPluginSourceSite(
            $remote_document_root,
            $filesystem_root,
            $state_directory,
            [
                $host_plugin_document_root_relative_path => $host_plugin_contents,
                'wp-content/mu-plugins/custom.php' => '<?php // Site MU plugin',
            ]
        );
        // The index lists names in byte order, so plugins follows mu-plugins.
        mkdir($remote_document_root . '/wp-content/plugins/pressable-onepress-login', 0700, true);
        for ($index = 0; $index < 5000; ++$index) {
            touch($remote_document_root . sprintf('/wp-content/plugins/pressable-onepress-login/%04d.php', $index));
        }
        $pull_state_file = dirname($this->filesPushStateDirectory($state_directory)) . '/pull/state.json';

        $child = pcntl_fork();
        $this->assertNotSame(-1, $child);
        if ($child === 0) {
            // The first save of a remote index position before the index
            // completes dies before or after writing the state.
            $stopping_client = new class(
                $this->remote_reprint_api_url,
                $state_directory,
                $filesystem_root,
                ['allow_http' => true]
            ) extends ImportClient {
                public string $stop = '';

                public function save_state(): void
                {
                    $state = $this->get_state();
                    $stops_here = $state->active_resumable_command->current_stage === 'index'
                        && $state->index->cursor !== null;
                    if ($stops_here && $this->stop === 'before_save') {
                        posix_kill(getmypid(), SIGKILL);
                    }
                    parent::save_state();
                    if ($stops_here && $this->stop === 'after_save') {
                        posix_kill(getmypid(), SIGKILL);
                    }
                }
            };
            $stopping_client->stop = $stop;
            ob_start();
            try {
                $stopping_client->run([
                    'command' => 'files-pull',
                    'secret' => self::SECRET,
                    'allow_http' => true,
                    'include_host_plugins' => false,
                    'tuning_config' => [
                        'index_batch_start' => 100,
                        'index_batch_min' => 100,
                        'index_batch_max' => 100,
                    ],
                ]);
            } catch (Throwable $error) {
                exit(3);
            }
            exit(2);
        }
        pcntl_waitpid($child, $child_status);
        $this->assertTrue(pcntl_wifsignaled($child_status), 'files-pull must die during the remote index.');
        $this->assertSame(SIGKILL, pcntl_wtermsig($child_status));
        // Each host plugin's first part wrote its note to the pull index WAL
        // before the first state save, and no WAL batch was applied yet.
        $pull_index_wal_records = array_map(
            static fn(string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            file(dirname($pull_state_file) . '/index.wal', FILE_IGNORE_NEW_LINES) ?: []
        );
        $this->assertSame(
            [
                ['op' => 'note'] + PathNotes::encode($this->skippedHostPluginNote($remote_document_root, $host_plugin_directory)),
                ['op' => 'note'] + PathNotes::encode($this->skippedHostPluginNote($remote_document_root, 'wp-content/plugins/pressable-onepress-login')),
            ],
            $pull_index_wal_records
        );
        $this->assertSame([], $this->readPathNotes($state_directory));
        $saved_state = json_decode( (string) file_get_contents($pull_state_file), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('index', $saved_state['active_resumable_command']['current_stage']);
        if ($stop === 'after_save') {
            // Resume starts after the host plugin's part, so only this saved
            // record keeps the host plugin out of the push.
            $this->assertNotNull($saved_state['index']['cursor']);
            $this->assertContains($host_plugin_directory, $saved_state['apply']['remote_paths_removed_from_local_site']);
        } else {
            // Resume reads the host plugin's part again and records it then.
            $this->assertNull($saved_state['index']['cursor']);
            $this->assertNotContains($host_plugin_directory, $saved_state['apply']['remote_paths_removed_from_local_site']);
        }

        $resumed = $this->runFilesPullCli($filesystem_root, $state_directory, ['--exclude-host-plugins']);

        $this->assertSame(0, $resumed['exit'], $resumed['output']);
        $this->assertFileDoesNotExist($local_document_root . '/' . $host_plugin_document_root_relative_path);
        // Replaying the WAL and, before the save, the part leaves one note
        // per host plugin in local relative path order.
        $this->assertSame(
            [
                $this->skippedHostPluginNote($remote_document_root, $host_plugin_directory),
                $this->skippedHostPluginNote($remote_document_root, 'wp-content/plugins/pressable-onepress-login'),
            ],
            $this->readPathNotes($state_directory)
        );
        // Removing the only local entry leaves mu-plugins empty.
        unlink($local_document_root . '/wp-content/mu-plugins/custom.php');
        $pushed = $this->runFilesPushCli($filesystem_root, $state_directory, [], $remote_document_root);

        $this->assertSame(0, $pushed['exit'], $pushed['output']);
        $this->assertFileExists($remote_document_root . '/' . $host_plugin_document_root_relative_path);
        $this->assertSame($host_plugin_contents, file_get_contents($remote_document_root . '/' . $host_plugin_document_root_relative_path));
        $this->assertFileDoesNotExist($remote_document_root . '/wp-content/mu-plugins/custom.php');
    }

    public static function excludedHostPluginPullStops(): array
    {
        return [
            'stop after saving the host plugin part' => ['after_save'],
            'stop before saving the host plugin part' => ['before_save'],
        ];
    }

    /**
     * The index stage writes path notes before the diff starts. A stop while
     * files-pull switches to the diff, or after the first diff checkpoint,
     * must not let the diff's WAL truncation drop them.
     *
     * The first case delivers the shutdown handler right after the journal
     * closes at the switch, as SIGTERM would. Building the diff checkpoint
     * after setting the diff stage saved the stage with WAL offset 0 there.
     *
     * @dataProvider excludedHostPluginPullStopsAtTheDiff
     */
    public function testExcludedHostPluginNotesSurviveAStopAtTheDiff(string $stop): void
    {
        if (
            !function_exists('pcntl_fork')
            || !function_exists('posix_kill')
            || !defined('SIGKILL')
        ) {
            $this->markTestSkipped('Files-pull process-death coverage requires pcntl and posix.');
        }
        $this->writeDocrootConfiguration([
            'document_root' => $this->docroot,
            'maximum_part_bytes' => 256,
        ]);
        $remote_document_root = (string) realpath($this->docroot);
        $filesystem_root = $this->root . '/pulled-files';
        $state_directory = $this->root . '/pull-push-state';
        $host_plugin_directory = 'wp-content/mu-plugins/wpcomsh';
        // The diff saves a checkpoint after each group of up to 200 paths,
        // so these two site files produce one.
        $this->writeHostPluginSourceSite($remote_document_root, $filesystem_root, $state_directory, [
            $host_plugin_directory . '/plugin.php' => '<?php // Host package',
            'wp-content/uploads/a.txt' => 'upload',
            'wp-content/uploads/b.txt' => 'upload',
        ]);
        $pull_state_directory = dirname($this->filesPushStateDirectory($state_directory)) . '/pull';

        $child = pcntl_fork();
        $this->assertNotSame(-1, $child);
        if ($child === 0) {
            $stopping_client = new class(
                $this->remote_reprint_api_url,
                $state_directory,
                $filesystem_root,
                ['allow_http' => true]
            ) extends ImportClient {
                public bool $stop_after_first_diff_checkpoint = false;

                public function save_state(): void
                {
                    parent::save_state();
                    $state = $this->get_state();
                    if (
                        $this->stop_after_first_diff_checkpoint
                        && $state->active_resumable_command->current_stage === 'diff'
                        && $state->diff->index_diff_cursor !== null
                    ) {
                        posix_kill(getmypid(), SIGKILL);
                    }
                }
            };
            if ($stop === 'signal_while_switching_to_diff') {
                // Files-pull first closes the journal when it switches to the diff.
                $signalling_journal = new class(
                    [$stopping_client, 'audit_log'],
                    $pull_state_directory . '/index.wal',
                    $pull_state_directory . '/remote-index.jsonl',
                    dirname($pull_state_directory) . '/local_index.jsonl',
                    (string) realpath($filesystem_root),
                    $pull_state_directory . '/path-notes.jsonl'
                ) extends PullIndexJournal {
                    /** @var callable():void */
                    public $on_first_close;

                    public function close(): void
                    {
                        parent::close();
                        $on_first_close = $this->on_first_close;
                        $this->on_first_close = null;
                        if ($on_first_close !== null) {
                            $on_first_close();
                        }
                    }
                };
                $signalling_journal->on_first_close = static function () use ($stopping_client): void {
                    $stopping_client->handle_shutdown(SIGTERM);
                };
                ( new ReflectionProperty(ImportClient::class, 'pull_index_journal') )->setValue($stopping_client, $signalling_journal);
            } else {
                $stopping_client->stop_after_first_diff_checkpoint = true;
            }
            ob_start();
            try {
                $stopping_client->run([
                    'command' => 'files-pull',
                    'secret' => self::SECRET,
                    'allow_http' => true,
                    'include_host_plugins' => false,
                ]);
            } catch (Throwable $error) {
                exit(3);
            }
            exit(2);
        }
        pcntl_waitpid($child, $child_status);
        $this->assertTrue(pcntl_wifsignaled($child_status), 'files-pull must die at the diff.');
        $this->assertSame(SIGKILL, pcntl_wtermsig($child_status));
        $this->assertStringContainsString('"op":"note"', (string) file_get_contents($pull_state_directory . '/index.wal'));

        $resumed = $this->runFilesPullCli($filesystem_root, $state_directory, ['--exclude-host-plugins']);

        $this->assertSame(0, $resumed['exit'], $resumed['output']);
        $this->assertSame(
            [$this->skippedHostPluginNote($remote_document_root, $host_plugin_directory)],
            $this->readPathNotes($state_directory)
        );
    }

    public static function excludedHostPluginPullStopsAtTheDiff(): array
    {
        return [
            'signal while switching to the diff' => ['signal_while_switching_to_diff'],
            'stop after the first diff checkpoint' => ['after_first_diff_checkpoint'],
        ];
    }

    /**
     * Host plugins can be a directory, a file, or a link. With `--remap`, the
     * note uses the local relative path where the pull would have placed the
     * item, and keeps the remote absolute path.
     *
     * @dataProvider hostPluginRemapOptions
     */
    public function testExcludingPullNotesFileDirectoryAndLinkHostPlugins(array $remap_options): void
    {
        $this->writeDocrootConfiguration([
            'document_root' => $this->docroot,
            'maximum_part_bytes' => 256,
        ]);
        $remote_document_root = (string) realpath($this->docroot);
        $filesystem_root = $this->root . '/pulled-files';
        $state_directory = $this->root . '/pull-push-state';
        $this->writeHostPluginSourceSite($remote_document_root, $filesystem_root, $state_directory, [
            'wp-content/mu-plugins/wpcomsh-loader.php' => '<?php // Host loader',
            'wp-content/plugins/pressable-onepress-login/plugin.php' => '<?php // Host sign-on',
            'wp-content/hostinger-release/hostinger.php' => '<?php // Host control',
            'wp-content/plugins/contact-form-7/wp-contact-form-7.php' => '<?php // Contact Form 7',
        ]);
        symlink('../hostinger-release', $remote_document_root . '/wp-content/plugins/hostinger');

        $pulled = $this->runFilesPullCli($filesystem_root, $state_directory, array_merge(['--exclude-host-plugins'], $remap_options));

        $this->assertSame(0, $pulled['exit'], $pulled['output']);
        $local_relative_path_prefix = $remap_options === [] ? ltrim($remote_document_root, '/') . '/' : '';
        $this->assertFileExists($filesystem_root . '/' . $local_relative_path_prefix . 'wp-content/plugins/contact-form-7/wp-contact-form-7.php');
        $expected_notes = [];
        foreach (
            [
                'wp-content/mu-plugins/wpcomsh-loader.php' => 'file',
                'wp-content/plugins/hostinger' => 'link',
                'wp-content/plugins/pressable-onepress-login' => 'dir',
            ] as $document_root_relative_path => $remote_type
        ) {
            $expected_notes[] = [
                'local_relative_path' => $local_relative_path_prefix . $document_root_relative_path,
                'remote_absolute_path' => $remote_document_root . '/' . $document_root_relative_path,
                'remote_type' => $remote_type,
                'remote_link_value' => null,
                'stored_as' => PathNotes::STORED_AS_SKIPPED_HOST_PLUGIN,
            ];
        }
        $this->assertSame($expected_notes, $this->readPathNotes($state_directory));
    }

    public static function hostPluginRemapOptions(): array
    {
        return [
            'source layout' => [[]],
            'wp-content remapped to the filesystem root' => [['--remap', ':wp-content:', ':fs-root:/wp-content']],
        ];
    }

    /**
     * Returns the note an excluding files-pull writes for one host plugin
     * directory below the source document root.
     *
     * The filesystem root holds the source tree at its absolute path, so the
     * local relative path is the remote absolute path without its leading slash.
     *
     * @return array<string,string|null>
     */
    private function skippedHostPluginNote(string $remote_document_root, string $document_root_relative_path): array
    {
        $remote_absolute_path = $remote_document_root . '/' . $document_root_relative_path;
        return [
            'local_relative_path' => ltrim($remote_absolute_path, '/'),
            'remote_absolute_path' => $remote_absolute_path,
            'remote_type' => 'dir',
            'remote_link_value' => null,
            'stored_as' => PathNotes::STORED_AS_SKIPPED_HOST_PLUGIN,
        ];
    }

    /** @return list<array<string,string|null>> Notes from pull/path-notes.jsonl in file order. */
    private function readPathNotes(string $state_directory): array
    {
        $path_notes_reader = new PathNotesReader(dirname($this->filesPushStateDirectory($state_directory)) . '/pull/path-notes.jsonl');
        $path_notes = [];
        try {
            $path_notes_reader->open();
            for ($path_note = $path_notes_reader->next_note(); $path_note !== null; $path_note = $path_notes_reader->next_note()) {
                $path_notes[] = $path_note;
            }
        } finally {
            $path_notes_reader->close();
        }
        return $path_notes;
    }

    /**
     * Writes source files and the saved preflight files-pull reads to place
     * host plugins below the source document root.
     *
     * @param array<string,string> $remote_files Contents keyed by document-root-relative path.
     */
    private function writeHostPluginSourceSite(
        string $remote_document_root,
        string $filesystem_root,
        string $state_directory,
        array $remote_files
    ): ImportClient {
        foreach ($remote_files as $document_root_relative_path => $contents) {
            if (!is_dir(dirname($remote_document_root . '/' . $document_root_relative_path))) {
                mkdir(dirname($remote_document_root . '/' . $document_root_relative_path), 0700, true);
            }
            file_put_contents($remote_document_root . '/' . $document_root_relative_path, $contents);
        }
        $client = new ImportClient($this->remote_reprint_api_url, $state_directory, $filesystem_root, ['allow_http' => true]);
        write_current_pull_state($client, [
            'preflight' => [
                'http_code' => 200,
                'data' => [
                    'runtime' => ['document_root' => $remote_document_root],
                    'wp_detect' => ['roots' => [['path' => $remote_document_root]]],
                    'database' => ['wp' => ['paths_urls' => [
                        'abspath' => $remote_document_root . '/',
                        'content_dir' => $remote_document_root . '/wp-content',
                    ]]],
                ],
            ],
        ]);
        return $client;
    }

    /**
     * Runs the production files-pull CLI against the production endpoint router.
     *
     * @param list<string> $extra_options Additional files-pull CLI options.
     * @return array{exit:int,output:string}
     */
    private function runFilesPullCli(string $filesystem_root, string $state_directory, array $extra_options = []): array
    {
        $command = array_merge([
            PHP_BINARY,
            __DIR__ . '/../packages/reprint-client/bin/reprint-client',
            'files-pull',
            $this->remote_reprint_api_url,
            '--allow-unsafe-http',
            '--state-dir=' . $state_directory,
            '--fs-root=' . $filesystem_root,
            '--secret=' . self::SECRET,
        ], $extra_options);
        exec(implode(' ', array_map('escapeshellarg', $command)) . ' 2>&1', $output, $exit_code);
        return [
            'exit' => $exit_code,
            'output' => implode("\n", $output),
        ];
    }

    public function testFilesPushCliPushesFromDocumentRootBelowFilesystemRoot(): void
    {
        $this->writeDocrootConfiguration([
            'document_root' => $this->docroot,
            'maximum_part_bytes' => 64,
        ]);
        $filesystem_root = $this->root . '/cli-filesystem-root';
        $state_directory = $this->root . '/cli-filesystem-root-state';
        $document_root = (string) realpath($this->docroot);
        $local_absolute_document_root = $filesystem_root . $document_root;
        mkdir($local_absolute_document_root, 0700, true);
        file_put_contents($filesystem_root . '/.filesystem-root-only', 'outside document root');
        file_put_contents($local_absolute_document_root . '/newfile.php', "<?php echo 'from filesystem root';");

        $created = $this->runFilesPushCli($filesystem_root, $state_directory, [], $document_root);

        $this->assertSame(0, $created['exit'], $created['output']);
        $this->assertSame(
            'complete',
            $this->lastCliCommandResult($created['stdout'])['status'] ?? null
        );
        $this->assertSame(
            "<?php echo 'from filesystem root';",
            file_get_contents($this->docroot . '/newfile.php')
        );
        $this->assertFileDoesNotExist(
            $this->docroot . $document_root . '/newfile.php'
        );
        $this->assertFileDoesNotExist($this->docroot . '/.filesystem-root-only');

        unlink($local_absolute_document_root . '/newfile.php');
        file_put_contents($local_absolute_document_root . '/replacement.php', "<?php echo 'replacement';");

        $updated = $this->runFilesPushCli($filesystem_root, $state_directory, [], $document_root);

        $this->assertSame(0, $updated['exit'], $updated['output']);
        $this->assertSame(
            'complete',
            $this->lastCliCommandResult($updated['stdout'])['status'] ?? null
        );
        $this->assertFileDoesNotExist($this->docroot . '/newfile.php');
        $this->assertSame(
            "<?php echo 'replacement';",
            file_get_contents($this->docroot . '/replacement.php')
        );
    }

    /** @dataProvider pushCredentials */
    public function testFilesPushCliPushesAndUpdatesACompleteLocalTree(string $credential_source): void
    {
        $this->writeDocrootConfiguration([
            'document_root' => $this->docroot,
            'maximum_part_bytes' => 64,
        ]);
        $local_docroot = $this->root . '/cli-local-docroot';
        $state_directory = $this->root . '/cli-state';
        $this->configurePushCredential($credential_source, $state_directory);
        mkdir($local_docroot . '/nested', 0700, true);
        mkdir($local_docroot . '/empty-directory', 0700, true);
        mkdir($local_docroot . '/preserved', 0700, true);
        $initial_contents = str_repeat('initial-', 40);
        file_put_contents($local_docroot . '/nested/multi-chunk.bin', $initial_contents);
        file_put_contents($local_docroot . '/delete-later.txt', 'delete me later');
        file_put_contents($local_docroot . '/preserved/value.txt', 'must not replace target');
        symlink('nested/multi-chunk.bin', $local_docroot . '/file-link');

        $initial = $this->runFilesPushCli($local_docroot, $state_directory);

        $this->assertSame(0, $initial['exit'], $initial['output']);
        $initial_result = $this->lastCliCommandResult($initial['stdout']);
        $this->assertSame('complete', $initial_result['status'] ?? null);
        $this->assertSame(4, $initial_result['files_done'] ?? null);
        $this->assertSame(4, $initial_result['files_total'] ?? null);
        $push_progress_records = array_values(array_filter(
            $this->cliJsonLines($initial['stdout']),
            static function (array $record): bool {
                return ( $record['type'] ?? null ) === 'push_progress';
            }
        ));
        $this->assertNotEmpty($push_progress_records);
        $upload_progress_records = array_values(array_filter(
            $push_progress_records,
            static function (array $record): bool {
                return ( $record['phase'] ?? null ) === 'pushing_paths';
            }
        ));
        $this->assertNotEmpty($upload_progress_records);
        $this->assertSame(0, $upload_progress_records[0]['files_done'] ?? null);
        $this->assertSame(4, $upload_progress_records[0]['files_total'] ?? null);
        $this->assertSame('Uploading files', $upload_progress_records[0]['message'] ?? null);
        $this->assertSame(1, $upload_progress_records[0]['schema_version'] ?? null);
        $this->assertSame([
            'unit' => 'local_paths',
            'done' => 0,
            'total' => 4,
        ], $upload_progress_records[0]['progress']['items'] ?? null);
        $this->assertSame(0, $upload_progress_records[0]['progress']['bytes']['done'] ?? null);
        $this->assertSame(
            strlen($initial_contents) + strlen('delete me later'),
            $upload_progress_records[0]['progress']['bytes']['total'] ?? null
        );
        $push_state_directory = $this->filesPushStateDirectory($state_directory);
        $this->assertSame($initial_contents, file_get_contents($this->docroot . '/nested/multi-chunk.bin'));
        $this->assertSame('delete me later', file_get_contents($this->docroot . '/delete-later.txt'));
        $this->assertDirectoryExists($this->docroot . '/empty-directory');
        $this->assertTrue(is_link($this->docroot . '/file-link'));
        $this->assertSame('nested/multi-chunk.bin', readlink($this->docroot . '/file-link'));
        $this->assertSame('keep', file_get_contents($this->docroot . '/preserved/value.txt'));
        $this->assertFileExists($this->localIndexFile(dirname($push_state_directory)));
        $this->assertFileDoesNotExist($push_state_directory . '/sender.json');
        $this->assertDirectoryDoesNotExist($push_state_directory . '/plan');
        $this->assertFileExists(
            dirname($push_state_directory) . '/pull/state.json'
        );

        $progress = json_decode(
            (string) file_get_contents($state_directory . '/progress.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $this->assertSame(
            [
                'schema_version',
                'step',
                'steps',
                'command',
                'status',
                'phase',
                'message',
                'progress',
                'error',
                'error_code',
                'reason',
                'detail',
                'ts',
            ],
            array_keys($progress)
        );
        $this->assertSame(1, $progress['schema_version']);
        $this->assertSame('complete', $progress['status']);
        $this->assertSame([
            'unit' => 'local_paths',
            'done' => 4,
            'total' => 4,
        ], $progress['progress']['items']);
        $this->assertNull($progress['progress']['bytes']);
        $this->assertNull($progress['progress']['current_file']);
        $this->assertNull($progress['progress']['current_table']);
        $audit = (string) file_get_contents($state_directory . '/audit.log');
        $this->assertStringNotContainsString(self::SECRET, $audit . $initial['output']);
        $this->assertStringNotContainsString('cursor', $audit . json_encode($progress));
        $files_push_lines = array_values(array_filter(
            preg_split('/\R/', trim($audit)) ?: [],
            static function (string $line): bool {
                return strpos($line, 'files-push') !== false;
            }
        ));
        $this->assertNotEmpty($files_push_lines);
        $this->assertStringContainsString('COMPLETE files-push | phase=completing', $audit);
        preg_match_all('/PHASE files-push .* from=([^ ]+) \| to=([^ ]+)/', $audit, $phase_matches);
        $phase_transitions = array_map(
            static function (string $from, string $to): string {
                return $from . '->' . $to;
            },
            $phase_matches[1],
            $phase_matches[2]
        );
        $this->assertSame($phase_transitions, array_values(array_unique($phase_transitions)));

        $updated_contents = str_repeat('updated-', 50);
        file_put_contents($local_docroot . '/nested/multi-chunk.bin', $updated_contents);
        unlink($local_docroot . '/delete-later.txt');
        file_put_contents($local_docroot . '/added.txt', 'added');

        $updated = $this->runFilesPushCli($local_docroot, $state_directory);

        $this->assertSame(0, $updated['exit'], $updated['output']);
        $this->assertSame('complete', $this->lastCliCommandResult($updated['stdout'])['status'] ?? null);
        $this->assertSame($updated_contents, file_get_contents($this->docroot . '/nested/multi-chunk.bin'));
        $this->assertFileDoesNotExist($this->docroot . '/delete-later.txt');
        $this->assertSame('added', file_get_contents($this->docroot . '/added.txt'));
        $this->assertSame('keep', file_get_contents($this->docroot . '/preserved/value.txt'));
        $this->assertFileExists($this->localIndexFile(dirname($push_state_directory)));
        $this->assertFileDoesNotExist($push_state_directory . '/sender.json');
        $this->assertDirectoryDoesNotExist($push_state_directory . '/plan');
    }

    public function testFilesPushCliCanSelectTerminalOrJsonlProgress(): void
    {
        $this->writeDocrootConfiguration([
            'document_root' => $this->docroot,
            'maximum_part_bytes' => 64,
        ]);
        $local_docroot = $this->root . '/cli-progress-local-docroot';
        $state_directory = $this->root . '/cli-progress-state';
        mkdir($local_docroot, 0700, true);
        file_put_contents($local_docroot . '/value.txt', str_repeat('value-', 40));

        $terminal = $this->runFilesPushCli(
            $local_docroot,
            $state_directory,
            [],
            '/',
            ['--progress=tty']
        );

        $this->assertSame(0, $terminal['exit'], $terminal['output']);
        $this->assertStringContainsString("\r\033[K", $terminal['stdout']);
        $this->assertStringContainsString('15% Indexing', $terminal['stdout']);
        $this->assertStringContainsString('40% Pushing', $terminal['stdout']);
        $this->assertStringContainsString('90% Committing', $terminal['stdout']);
        $this->assertStringContainsString('Files push complete.', $terminal['stdout']);
        $this->assertSame([], $this->cliJsonLines($terminal['stdout']));
        $this->assertSame('', $terminal['stderr']);

        $jsonl = $this->runFilesPushCli(
            $local_docroot,
            $state_directory,
            [],
            '/',
            ['--progress=jsonl']
        );

        $this->assertSame(0, $jsonl['exit'], $jsonl['output']);
        $this->assertStringNotContainsString("\033", $jsonl['stdout']);
        $this->assertStringNotContainsString("\r", $jsonl['stdout']);
        $jsonl_records = [];
        foreach (preg_split('/\R/', trim($jsonl['stdout'])) ?: [] as $line) {
            $record = json_decode($line, true);
            $this->assertIsArray($record, $line);
            $jsonl_records[] = $record;
        }
        $this->assertNotEmpty($jsonl_records);
        $this->assertSame('complete', $jsonl_records[count($jsonl_records) - 1]['status'] ?? null);
        $this->assertSame('', $jsonl['stderr']);
    }

    /** @dataProvider pushCredentials */
    public function testFilesPushCliStopsAtTheCallerDeadlineAndAnotherProcessCompletes(string $credential_source): void
    {
        $local_docroot = $this->root . '/cli-partial-local-docroot';
        $state_directory = $this->root . '/cli-partial-state';
        $this->configurePushCredential($credential_source, $state_directory);
        mkdir($local_docroot, 0700, true);
        file_put_contents($local_docroot . '/value.txt', 'value');
        $push_create_requests = $this->countEndpointRequests('push_create');
        $this->configureEndpointGate('push_create');
        [$process, $pipes] = $this->startFilesPushCli(
            $local_docroot,
            $state_directory,
            ['max_execution_time' => '1']
        );
        $this->waitForPath($this->gate_ready_path);
        usleep(850000);
        $this->releaseEndpointGate();
        $partial = $this->finishFilesPushCli($process, $pipes);
        $this->clearEndpointGate();

        $this->assertSame(2, $partial['exit'], $partial['output']);
        $partial_result = $this->lastCliCommandResult($partial['stdout']);
        $this->assertSame('partial', $partial_result['status'] ?? null);
        $this->assertSame('time_limit', $partial_result['reason'] ?? null);
        $this->assertSame('starting_plan', $partial_result['phase'] ?? null);
        $this->assertSame($push_create_requests + 1, $this->countEndpointRequests('push_create'));
        $this->assertSame(0, $this->countEndpointRequests('push_upload'));
        $partial_audit = (string) file_get_contents($state_directory . '/audit.log');
        $this->assertStringContainsString(
            'PARTIAL files-push | phase=starting_plan | cause=time_limit',
            $partial_audit
        );

        $completed = $this->runFilesPushCli($local_docroot, $state_directory);

        $this->assertSame(0, $completed['exit'], $completed['output']);
        $this->assertSame('complete', $this->lastCliCommandResult($completed['stdout'])['status'] ?? null);
        $this->assertSame('value', file_get_contents($this->docroot . '/value.txt'));
    }

    public function testFilesPushCliFinishesTheActiveStepAfterSigtermAndAnotherProcessCompletes(): void
    {
        if (
            !function_exists('pcntl_signal')
            || !function_exists('posix_kill')
            || !defined('SIGTERM')
        ) {
            $this->markTestSkipped('files-push signal coverage requires PCNTL and POSIX signals.');
        }
        $local_docroot = $this->root . '/cli-signal-local-docroot';
        $state_directory = $this->root . '/cli-signal-state';
        mkdir($local_docroot, 0700, true);
        file_put_contents($local_docroot . '/value.txt', 'signal value');
        $this->configureEndpointGate('push_create');
        [$process, $pipes] = $this->startFilesPushCli($local_docroot, $state_directory);
        $this->waitForPath($this->gate_ready_path);
        $process_status = proc_get_status($process);
        $this->assertTrue($process_status['running']);
        $this->assertTrue(posix_kill($process_status['pid'], SIGTERM));
        usleep(50000);
        $this->releaseEndpointGate();
        $interrupted = $this->finishFilesPushCli($process, $pipes);
        $this->clearEndpointGate();

        $this->assertSame(2, $interrupted['exit'], $interrupted['output']);
        $interrupted_result = $this->lastCliCommandResult($interrupted['stdout']);
        $this->assertSame('interrupted', $interrupted_result['status'] ?? null);
        $this->assertSame('signal', $interrupted_result['reason'] ?? null);
        $this->assertSame('starting_plan', $interrupted_result['phase'] ?? null);
        $interrupted_audit = (string) file_get_contents($state_directory . '/audit.log');
        $this->assertStringContainsString(
            'INTERRUPTED files-push | phase=starting_plan | signal=' . SIGTERM,
            $interrupted_audit
        );

        $completed = $this->runFilesPushCli($local_docroot, $state_directory);

        $this->assertSame(0, $completed['exit'], $completed['output']);
        $this->assertSame('complete', $this->lastCliCommandResult($completed['stdout'])['status'] ?? null);
        $this->assertSame('signal value', file_get_contents($this->docroot . '/value.txt'));
    }

    /** @dataProvider pushCredentials */
    public function testFilesPushCliContinuesAfterItIsKilledDuringAnAcceptedUpload(string $credential_source): void
    {
        if (
            !function_exists('posix_kill')
            || !defined('SIGKILL')
            || !defined('SIGSTOP')
            || !defined('SIGCONT')
        ) {
            $this->markTestSkipped('files-push process-death coverage requires POSIX signals.');
        }
        $this->stopServer($this->server_process, $this->server_pipes);
        [$this->server_process, $this->server_pipes, $this->remote_reprint_api_url] = $this->startServer(16 * 1024 * 1024);
        $this->writeDocrootConfiguration([
            'document_root' => $this->docroot,
            'maximum_part_bytes' => 64,
        ]);
        $local_docroot = $this->root . '/cli-killed-local-docroot';
        $state_directory = $this->root . '/cli-killed-state';
        $this->configurePushCredential($credential_source, $state_directory);
        mkdir($local_docroot, 0700, true);
        $contents = str_repeat('killed upload contents-', 24000);
        file_put_contents($local_docroot . '/large.bin', $contents);
        [$process, $pipes] = $this->startFilesPushCli($local_docroot, $state_directory);
        $accepted_data_path = $this->waitForAcceptedUploadData();
        $this->assertGreaterThan(0, filesize($accepted_data_path));
        $server_status = proc_get_status($this->server_process);
        $cli_status = proc_get_status($process);
        $this->assertTrue($server_status['running']);
        $this->assertTrue($cli_status['running']);
        $server_stopped = false;
        try {
            $this->assertTrue(posix_kill($server_status['pid'], SIGSTOP));
            $server_stopped = true;
            usleep(20000);
            $this->assertTrue(posix_kill($cli_status['pid'], SIGKILL));
            $killed = $this->finishFilesPushCli($process, $pipes);
        } finally {
            if ($server_stopped) {
                posix_kill($server_status['pid'], SIGCONT);
            }
        }

        $this->assertNotSame(0, $killed['exit']);
        $push_state_directory = $this->filesPushStateDirectory($state_directory);
        $active_state = $this->loadActiveState($push_state_directory);
        $this->assertIsArray($active_state);
        $this->waitForPushLockRelease($active_state['push_session_id']);

        $completed = $this->runFilesPushCli($local_docroot, $state_directory);

        $this->assertSame(0, $completed['exit'], $completed['output']);
        $this->assertSame('complete', $this->lastCliCommandResult($completed['stdout'])['status'] ?? null);
        $this->assertSame($contents, file_get_contents($this->docroot . '/large.bin'));
        $this->assertFileDoesNotExist($push_state_directory . '/sender.json');
    }

    public function testFilesPushCliMakesOneFailedAttemptAndALaterProcessCompletes(): void
    {
        $local_docroot = $this->root . '/cli-failed-local-docroot';
        $state_directory = $this->root . '/cli-failed-state';
        mkdir($local_docroot, 0700, true);
        file_put_contents($local_docroot . '/value.txt', 'value after failure');
        $push_state_directory = $this->filesPushStateDirectory($state_directory);
        $sender = $this->startSender(
            $this->filesPushSenderOptions($local_docroot, $push_state_directory)
        );
        try {
            $this->takeSenderStepsUntilPhase($sender, 'pushing_paths');
        } finally {
            $this->closeSender($sender);
        }
        $active_state = $this->loadActiveState($push_state_directory);
        $this->assertIsArray($active_state);
        $push_lock = fopen(
            $this->reprint_directory . '/.reprint/push/' . $active_state['push_session_id'] . '/push.lock',
            'r+b'
        );
        $this->assertIsResource($push_lock);
        $this->assertTrue(flock($push_lock, LOCK_EX | LOCK_NB));
        $status_requests = $this->countEndpointRequests('push_status');
        try {
            $failed = $this->runFilesPushCli($local_docroot, $state_directory);
        } finally {
            flock($push_lock, LOCK_UN);
            fclose($push_lock);
        }

        $this->assertSame(1, $failed['exit'], $failed['output']);
        $failed_result = $this->lastCliCommandResult($failed['stdout']);
        $this->assertSame('failed', $failed_result['status'] ?? null);
        $this->assertSame('lock_acquisition_failure', $failed_result['reason'] ?? null);
        $this->assertSame($status_requests + 1, $this->countEndpointRequests('push_status'));
        $this->assertFileExists($push_state_directory . '/sender.json');
        $failed_audit = (string) file_get_contents($state_directory . '/audit.log');
        $this->assertStringContainsString(
            'FAILED files-push | phase=' . $failed_result['phase']
                . ' | reason=lock_acquisition_failure',
            $failed_audit
        );

        $completed = $this->runFilesPushCli($local_docroot, $state_directory);

        $this->assertSame(0, $completed['exit'], $completed['output']);
        $this->assertSame('complete', $this->lastCliCommandResult($completed['stdout'])['status'] ?? null);
        $this->assertSame('value after failure', file_get_contents($this->docroot . '/value.txt'));
    }

    public function testFilesPushCliLeavesRestartForTheNextProcess(): void
    {
        $local_docroot = $this->root . '/cli-restart-local-docroot';
        $state_directory = $this->root . '/cli-restart-state';
        mkdir($local_docroot, 0700, true);
        file_put_contents($local_docroot . '/value.txt', 'before');
        $push_state_directory = $this->filesPushStateDirectory($state_directory);
        $sender = $this->startSender(
            $this->filesPushSenderOptions($local_docroot, $push_state_directory)
        );
        try {
            $this->takeSenderStepsUntilPhase($sender, 'pushing_paths');
        } finally {
            $this->closeSender($sender);
        }
        file_put_contents($local_docroot . '/value.txt', 'after local change');
        clearstatcache(true, $local_docroot . '/value.txt');
        $push_create_requests = $this->countEndpointRequests('push_create');

        $restart = $this->runFilesPushCli($local_docroot, $state_directory);

        $this->assertSame(2, $restart['exit'], $restart['output']);
        $restart_result = $this->lastCliCommandResult($restart['stdout']);
        $this->assertSame('restart', $restart_result['status'] ?? null);
        $this->assertSame('local_path_changed', $restart_result['reason'] ?? null);
        $this->assertSame($push_create_requests, $this->countEndpointRequests('push_create'));
        $this->assertFileDoesNotExist($push_state_directory . '/sender.json');
        $this->assertDirectoryDoesNotExist($push_state_directory . '/plan');
        $restart_audit = (string) file_get_contents($state_directory . '/audit.log');
        $this->assertStringContainsString(
            'RESTART files-push | phase=' . $restart_result['phase']
                . ' | reason=local_path_changed',
            $restart_audit
        );

        $completed = $this->runFilesPushCli($local_docroot, $state_directory);

        $this->assertSame(0, $completed['exit'], $completed['output']);
        $this->assertSame($push_create_requests + 1, $this->countEndpointRequests('push_create'));
        $this->assertSame('after local change', file_get_contents($this->docroot . '/value.txt'));
    }

    public function testFilesPushCliRequiresAPushGrantForTheSigningKey(): void
    {
        $local_docroot = $this->root . '/key-grant-local-docroot';
        $state_directory = $this->root . '/key-grant-state';
        mkdir($local_docroot, 0700, true);
        file_put_contents($local_docroot . '/remove.txt', 'new');
        $this->configurePushCredential('state key', $state_directory);
        $public_keys_configuration_path = $this->root . '/public-keys.json';
        $entries = json_decode(file_get_contents($public_keys_configuration_path), true, 512, JSON_THROW_ON_ERROR);
        $entries[0]['push'] = false;
        [, $other_public_key] = \WordPress\Reprint\Server\PublicKeyClient::generate_keypair();
        $entries[] = ['public_key' => $other_public_key, 'added_at' => 1700000000, 'push' => true];
        file_put_contents($public_keys_configuration_path, json_encode($entries, JSON_THROW_ON_ERROR));

        // The token and another key may push, but neither grants this key access.
        $denied = $this->runFilesPushCli($local_docroot, $state_directory);
        $this->assertSame(1, $denied['exit'], $denied['output']);
        $this->assertSame('push_disabled', $this->lastCliCommandResult($denied['stdout'])['reason']);
        $this->assertSame('old', file_get_contents($this->docroot . '/remove.txt'));
        $this->assertDirectoryDoesNotExist($this->reprint_directory . '/.reprint/push');

        $entries[0]['push'] = true;
        file_put_contents($public_keys_configuration_path, json_encode($entries, JSON_THROW_ON_ERROR));
        $granted = $this->runFilesPushCli($local_docroot, $state_directory);
        $this->assertSame(0, $granted['exit'], $granted['output']);
        $this->assertSame('complete', $this->lastCliCommandResult($granted['stdout'])['status']);
        $this->assertSame('new', file_get_contents($this->docroot . '/remove.txt'));
    }

    public function testKeyAuthenticatedPushDoesNotAcceptTheOldConnectionToken(): void
    {
        $this->configurePushCredential('state key', $this->root . '/key-token-state');
        $response = $this->requestPushEndpoint(self::SECRET, 'POST', 'push_create', str_repeat('a', 32));

        $this->assertSame(403, $response['http_code'], $response['body']);
        $this->assertSame('requires_key_auth', $response['response']['reason']);
        $this->assertDirectoryDoesNotExist($this->reprint_directory . '/.reprint/push');
        $this->assertSame('old', file_get_contents($this->docroot . '/remove.txt'));
    }

    /** @return array<string,array{0:string}> */
    public static function pushCredentials(): array
    {
        return [
            'connection token' => ['token'],
            'key in state directory' => ['state key'],
            'explicit private key path' => ['explicit key'],
        ];
    }

    /** Configures the stored key and CLI credential used by a real push. */
    private function configurePushCredential(string $credential_source, string $state_directory): void
    {
        if ($credential_source === 'token') {
            return;
        }
        if (!function_exists('openssl_verify')) {
            $this->markTestSkipped('Key-authenticated push requires OpenSSL.');
        }
        $key_path = $credential_source === 'state key'
            ? ImportClient::key_file_path($this->remote_reprint_api_url, $state_directory)
            : $this->root . '/private-key.pem';
        $key = ImportClient::generate_key_file($key_path, false);
        file_put_contents($this->root . '/public-keys.json', json_encode([[
            'public_key' => $key['public_key'],
            'added_at' => 1700000000,
            'push' => true,
        ]], JSON_THROW_ON_ERROR));
        $this->credential_options = $credential_source === 'state key'
            ? []
            : ['--private-key-path=' . $key_path];
    }

    /**
     * Runs the production CLI against the production endpoint router.
     *
     * @param array<string,string> $ini_settings PHP ini values for the subprocess.
     * @param list<string> $extra_options Additional files-push CLI options.
     * @return array{exit:int,stdout:string,stderr:string,output:string}
     */
    private function runFilesPushCli(
        string $filesystem_root,
        string $state_directory,
        array $ini_settings = [],
        string $document_root = '/',
        array $extra_options = []
    ): array {
        [$process, $pipes] = $this->startFilesPushCli(
            $filesystem_root,
            $state_directory,
            $ini_settings,
            $document_root,
            $extra_options
        );
        return $this->finishFilesPushCli($process, $pipes);
    }

    /**
     * Starts a production files-push CLI subprocess.
     *
     * @param array<string,string> $ini_settings PHP ini values for the subprocess.
     * @param list<string> $extra_options Additional files-push CLI options.
     * @return array{0:resource,1:array<int,resource>}
     */
    private function startFilesPushCli(
        string $filesystem_root,
        string $state_directory,
        array $ini_settings = [],
        string $document_root = '/',
        array $extra_options = []
    ): array {
        $this->writeFilesPushPreflight($state_directory, $document_root);

        $command = [PHP_BINARY];
        foreach ($ini_settings as $name => $value) {
            $command[] = '-d';
            $command[] = $name . '=' . $value;
        }
        $command = array_merge($command, [
            __DIR__ . '/../packages/reprint-client/bin/reprint-client',
            'files-push',
            $this->remote_reprint_api_url,
            '--state-dir=' . $state_directory,
            '--fs-root=' . $filesystem_root,
            '--force-http',
        ], $this->credential_options, $extra_options);
        $process = proc_open(
            $command,
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
            $this->root
        );
        $this->assertIsResource($process);
        fclose($pipes[0]);
        unset($pipes[0]);
        return [$process, $pipes];
    }

    private function writeFilesPushPreflight(
        string $state_directory,
        string $document_root
    ): void {
        $pull_state_file = dirname($this->filesPushStateDirectory($state_directory))
            . '/pull/state.json';
        if (is_file($pull_state_file)) {
            return;
        }

        $pull_state_directory = dirname($pull_state_file);
        if (!is_dir($pull_state_directory)) {
            mkdir($pull_state_directory, 0700, true);
        }
        $pull_state = new PullState();
        $pull_state->set_preflight_record([
            'http_code' => 200,
            'data' => [
                'runtime' => [
                    'document_root' => 'base64:' . base64_encode($document_root),
                ],
            ],
        ]);
        file_put_contents(
            $pull_state_file,
            json_encode($pull_state->to_array(), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)
        );
    }

    /**
     * Collects one files-push CLI subprocess result.
     *
     * @param resource $process Running CLI process.
     * @param array<int,resource> $pipes Process output pipes.
     * @return array{exit:int,stdout:string,stderr:string,output:string}
     */
    private function finishFilesPushCli($process, array $pipes): array
    {
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        $this->assertIsString($stdout);
        $this->assertIsString($stderr);
        return [
            'exit' => $exit,
            'stdout' => $stdout,
            'stderr' => $stderr,
            'output' => $stdout . $stderr,
        ];
    }

    /** @return array<string,mixed> */
    private function lastCliCommandResult(string $output): array
    {
        foreach (array_reverse($this->cliJsonLines($output)) as $record) {
            if (( $record['type'] ?? null ) !== 'reprint_report') {
                return $record;
            }
        }
        $this->fail('No command result was found in CLI output: ' . $output);
    }

    /** @return list<array<string,mixed>> */
    private function cliJsonLines(string $output): array
    {
        $records = [];
        foreach (preg_split('/\R/', trim($output)) ?: [] as $line) {
            $decoded = json_decode($line, true);
            if (is_array($decoded)) {
                $records[] = $decoded;
            }
        }
        return $records;
    }

    private function filesPushStateDirectory(string $state_directory): string
    {
        return $state_directory
            . '/remotes/'
            . md5(rtrim($this->remote_reprint_api_url, '?&'))
            . '/push';
    }

    /** @return array<string,mixed> */
    private function filesPushSenderOptions(
        string $filesystem_root,
        string $push_state_directory
    ): array {
        return [
            'filesystem_root' => $filesystem_root,
            'document_root' => '/',
            'push_state_directory' => $push_state_directory,
            'remote_reprint_api_url' => $this->remote_reprint_api_url,
            'request_context_headers' => [
                'User-Agent' => 'Reprint/1.0',
                'Accept-Language' => 'en-US,en;q=0.9',
                'Referer' => 'http://127.0.0.1/wp-admin/upload.php',
            ],
            'allow_http' => true,
            'envelope_signer' => new Site_Export_HMAC_Client(self::SECRET),
            'chunk_bytes' => 4 * 1024 * 1024,
        ];
    }

    private function waitForAcceptedUploadData(): string
    {
        $deadline = microtime(true) + 10;
        do {
            $paths = glob($this->reprint_directory . '/.reprint/push/*/work/inflight.data') ?: [];
            foreach ($paths as $path) {
                clearstatcache(true, $path);
                if (is_file($path) && filesize($path) > 0) {
                    return $path;
                }
            }
            usleep(1000);
        } while (microtime(true) < $deadline);
        $this->fail('The production endpoint did not accept upload bytes before the deadline.');
    }

    private function waitForPushLockRelease(string $push_session_id): void
    {
        $lock_path = $this->reprint_directory
            . '/.reprint/push/' . $push_session_id . '/push.lock';
        $deadline = microtime(true) + 10;
        do {
            $lock = @fopen($lock_path, 'r+b');
            if (is_resource($lock)) {
                if (flock($lock, LOCK_EX | LOCK_NB)) {
                    flock($lock, LOCK_UN);
                    fclose($lock);
                    return;
                }
                fclose($lock);
            }
            usleep(1000);
        } while (microtime(true) < $deadline);
        $this->fail('The production endpoint did not release the push lock before the deadline.');
    }

    private function configureEndpointGate(string $endpoint): void
    {
        @unlink($this->gate_ready_path);
        @unlink($this->gate_release_path);
        file_put_contents($this->gate_endpoint_configuration_path, $endpoint);
    }

    private function releaseEndpointGate(): void
    {
        file_put_contents($this->gate_release_path, 'release');
    }

    private function clearEndpointGate(): void
    {
        file_put_contents($this->gate_endpoint_configuration_path, '');
        @unlink($this->gate_ready_path);
        @unlink($this->gate_release_path);
    }

    private function waitForPath(string $path): void
    {
        $deadline = microtime(true) + 10;
        while (!file_exists($path) && microtime(true) < $deadline) {
            usleep(1000);
        }
        $this->assertFileExists($path);
    }

    /**
     * @return array{http_code:int,response:array<string,mixed>} Decoded raw HTTP response.
     */
    private function sendChunkedUploadRequest(
        string $remote_reprint_api_url,
        string $push_session_id,
        string $boundary,
        string $multipart_body,
        string $trailing_bytes = ''
    ): array {
        $request_url = $remote_reprint_api_url . '&endpoint=push_upload&push_session_id=' . $push_session_id;
        $url = parse_url($request_url);
        $this->assertIsArray($url);
        $this->assertSame('http', $url['scheme'] ?? null);
        $host = (string) ( $url['host'] ?? '' );
        $port = (int) ( $url['port'] ?? 0 );
        $request_target = (string) ( $url['path'] ?? '/' ) . '?' . (string) ( $url['query'] ?? '' );
        $authentication_headers = ( new Site_Export_HMAC_Client(self::SECRET) )->get_envelope_auth_headers('POST', $request_url);
        $request_headers = '';
        foreach ($authentication_headers as $name => $value) {
            $request_headers .= $name . ': ' . $value . "\r\n";
        }
        $socket = stream_socket_client(
            'tcp://' . $host . ':' . $port,
            $connect_error,
            $connect_error_message,
            3
        );
        $this->assertIsResource($socket, $connect_error_message);
        stream_set_timeout($socket, 5);
        $request_head = 'POST ' . $request_target . " HTTP/1.1\r\n"
            . 'Host: ' . $host . ':' . $port . "\r\n"
            . "Transfer-Encoding: chunked\r\n"
            . 'Content-Type: multipart/mixed; boundary=' . $boundary . "\r\n"
            . "Connection: close\r\n"
            . $request_headers
            . "\r\n";
        $chunked_body = dechex(strlen($multipart_body)) . "\r\n"
            . $multipart_body . "\r\n";
        if ($trailing_bytes !== '') {
            $chunked_body .= dechex(strlen($trailing_bytes)) . "\r\n"
                . $trailing_bytes . "\r\n";
        }
        $request = $request_head . $chunked_body . "0\r\n\r\n";
        $request_bytes = strlen($request);
        $written_bytes = 0;
        while ($written_bytes < $request_bytes) {
            $written = fwrite($socket, substr($request, $written_bytes));
            $this->assertNotFalse($written);
            $this->assertGreaterThan(0, $written);
            $written_bytes += $written;
        }
        $raw_response = stream_get_contents($socket);
        fclose($socket);
        $this->assertIsString($raw_response);
        $status_matches = [];
        $this->assertSame(1, preg_match('/^HTTP\/1\.[01] ([0-9]{3}) /', $raw_response, $status_matches));
        $body_offset = strrpos($raw_response, "\r\n\r\n");
        $this->assertIsInt($body_offset);
        $response = json_decode(
            substr($raw_response, $body_offset + 4),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $this->assertIsArray($response);

        return [
            'http_code' => (int) $status_matches[1],
            'response' => $response,
        ];
    }

    /** @return resource */
    private function startLockProcess(string $lock_path) {
        $ready_path = $this->root . '/lock-ready-' . bin2hex(random_bytes(4));
        $script = '$lock = fopen($argv[1], "c+b");'
            . 'if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) { exit(2); }'
            . 'file_put_contents($argv[2], "ready");'
            . 'sleep(30);';
        $process = proc_open(
            [PHP_BINARY, '-r', $script, $lock_path, $ready_path],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($process);
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        $deadline = microtime(true) + 10;
        while (!is_file($ready_path) && microtime(true) < $deadline) {
            usleep(1000);
        }
        $this->assertFileExists($ready_path);
        unlink($ready_path);
        return $process;
    }

    /** @param resource $process */
    private function stopLockProcess($process): void
    {
        @proc_terminate($process, 9);
        proc_close($process);
    }

    /** @return array{0:resource,1:array<int,resource>,2:string} */
    private function startServer(int $post_max_bytes): array
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0', $error_number, $error);
        $this->assertNotFalse($listener, (string) $error);
        $address = stream_socket_get_name($listener, false);
        $this->assertIsString($address);
        fclose($listener);
        $router = realpath(__DIR__ . '/fixtures/push-endpoint-router.php');
        $this->assertNotFalse($router);
        $environment = array_merge($_ENV, [
            'REPRINT_PUSH_TEST_SECRET_CONFIG' => $this->secret_configuration_path,
            'REPRINT_PUSH_TEST_PUBLIC_KEYS_CONFIG' => $this->root . '/public-keys.json',
            'REPRINT_PUSH_TEST_AUTHORIZATION_CONFIG' => $this->push_authorization_configuration_path,
            'REPRINT_PUSH_TEST_MANAGED_PUSH_CONFIG' => $this->managed_push_configuration_path,
            'REPRINT_PUSH_TEST_CUSTOM_AUTH_CONFIG' => $this->custom_auth_configuration_path,
            'REPRINT_PUSH_TEST_ABSPATH' => $this->wordpress_root,
            'REPRINT_PUSH_TEST_DOCROOT_CONFIG' => $this->docroot_configuration_path,
            'REPRINT_PUSH_TEST_DIRECTORY_CONFIG' => $this->reprint_configuration_path,
            'REPRINT_PUSH_TEST_EXCLUDED_PATHS_CONFIG' => $this->excluded_paths_configuration_path,
            'REPRINT_PUSH_TEST_REQUEST_LOG' => $this->root . '/request.log',
            'REPRINT_PUSH_TEST_RESPONSE_CONFIG' => $this->root . '/response-overrides.json',
            'REPRINT_PUSH_TEST_GATE_ENDPOINT_CONFIG' => $this->gate_endpoint_configuration_path,
            'REPRINT_PUSH_TEST_GATE_READY' => $this->gate_ready_path,
            'REPRINT_PUSH_TEST_GATE_RELEASE' => $this->gate_release_path,
        ]);
        $server_log_path = $this->root . '/server-' . $post_max_bytes . '-' . bin2hex(random_bytes(4)) . '.log';
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $server_log_path, 'a'],
            2 => ['file', $server_log_path, 'a'],
        ];
        // PHP enforces post_max_size before the router can disable display_errors,
        // so disable it at startup to exercise the application-controlled JSON
        // 413 path under the documented deployment configuration. PHP or a web
        // server may otherwise reject a request before the endpoint can respond.
        // Send process output to a file so repeated suppressed filesystem
        // notices cannot fill a pipe and block the server response.
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'post_max_size=' . $post_max_bytes, '-S', $address, $router],
            $descriptors,
            $pipes,
            dirname($router),
            $environment
        );
        $this->assertIsResource($process);
        fclose($pipes[0]);
        unset($pipes[0]);
        $deadline = microtime(true) + 5;
        do {
            $connection = @stream_socket_client('tcp://' . $address, $connect_error, $connect_error_message, 0.1);
            if (is_resource($connection)) {
                fclose($connection);
                return [$process, $pipes, 'http://' . $address . '/?reprint-api=1'];
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        $server_log = file_get_contents($server_log_path);
        $this->stopServer($process, $pipes);
        $this->fail('Push endpoint test server did not start: ' . $server_log);
    }

    /**
     * Builds the production sender options used at each lifecycle boundary.
     *
     * @return array<string,mixed> PushFilesSender start or resume options.
     */
    private function senderOptions(
        string $filesystem_root,
        string $push_state_directory
    ): array
    {
        $this->writeDocrootConfiguration([
            'document_root' => $this->docroot,
            'maximum_part_bytes' => 64,
        ]);
        return [
            'filesystem_root' => $filesystem_root,
            'document_root' => '/',
            'push_state_directory' => $push_state_directory,
            'remote_reprint_api_url' => $this->remote_reprint_api_url,
            'request_context_headers' => [
                'User-Agent' => 'Reprint/1.0',
                'Accept-Language' => 'en-US,en;q=0.9',
                'Referer' => 'http://127.0.0.1/wp-admin/upload.php',
            ],
            'allow_http' => true,
            'envelope_signer' => new Site_Export_HMAC_Client(self::SECRET),
            'chunk_bytes' => 64,
            'request_sizer_options' => [
                'floor_bytes' => 2048,
                'start_bytes' => 2048,
                'max_bytes' => 2048,
            ],
            'connect_timeout' => 3,
            'stall_timeout' => 3,
            'response_timeout' => 5,
        ];
    }

    /**
     * Starts a sender and retains its process lock until closeSender().
     *
     * @param array<string,mixed> $options
     */
    private function startSender(array $options): PushFilesSender
    {
        $process_lock = new ReprintProcessLock($this->root);
        try {
            $sender = PushFilesSender::start($options, $process_lock);
        } catch (Throwable $throwable) {
            $process_lock->close();
            throw $throwable;
        }
        $this->sender_process_locks[spl_object_id($sender)] = $process_lock;
        return $sender;
    }

    /**
     * Resumes a sender and retains its process lock until closeSender().
     *
     * @param array<string,mixed> $options
     */
    private function resumeSender(array $options): PushFilesSender
    {
        $process_lock = new ReprintProcessLock($this->root);
        try {
            $sender = PushFilesSender::resume($options, $process_lock);
        } catch (Throwable $throwable) {
            $process_lock->close();
            throw $throwable;
        }
        $this->sender_process_locks[spl_object_id($sender)] = $process_lock;
        return $sender;
    }

    /**
     * Closes a sender and releases its retained process lock.
     */
    private function closeSender(PushFilesSender $sender): void
    {
        $object_id = spl_object_id($sender);
        try {
            $sender->close();
        } finally {
            if (isset($this->sender_process_locks[$object_id])) {
                $this->sender_process_locks[$object_id]->close();
                unset($this->sender_process_locks[$object_id]);
            }
        }
    }

    /**
     * Starts or resumes one sender and stops after its next durable boundary.
     *
     * Multipart steps remain in one open sender until their request is
     * confirmed. Other phases still take exactly one step.
     *
     * @return array<string,mixed> Result at the next durable boundary.
     */
    private function nextSenderDurableBoundary(
        string $local_docroot,
        string $push_state_directory
    ): array {
        $options = $this->senderOptions(
            $local_docroot,
            $push_state_directory
        );
        $sender = is_file($push_state_directory . '/sender.json')
            ? $this->resumeSender($options)
            : $this->startSender($options);
        $upload_request_stage_property = new ReflectionProperty(PushFilesSender::class, 'upload_request_stage');
        try {
            do {
                $sender->next_step();
            } while (
                $sender->get_status() === 'continue'
                && $upload_request_stage_property->getValue($sender) !== 'closed'
            );
            return $this->senderResult($sender);
        } finally {
            if ($sender->get_status() === 'continue') {
                $sender->cancel();
            }
            $this->closeSender($sender);
        }
    }

    /**
     * Reads the current sender outcome for focused assertions.
     *
     * @return array {
     *     Current sender outcome.
     *
     *     @type string      $status Current status.
     *     @type string      $phase  Current or last sender phase.
     *     @type string|null $reason Current classification, if any.
     *     @type string|null $detail Current explanation, if any.
     * }
     * @phpstan-return array{status:string,phase:string,reason:string|null,detail:string|null}
     */
    private function senderResult(PushFilesSender $sender): array
    {
        return [
            'status' => $sender->get_status(),
            'phase' => $sender->get_phase(),
            'reason' => $sender->get_reason(),
            'detail' => $sender->get_detail(),
        ];
    }

    /**
     * Takes bounded sender steps until one requested durable phase is current.
     */
    private function takeSenderStepsUntilPhase(PushFilesSender $sender, string $phase): void
    {
        for ($step = 0; $step < 300; ++$step) {
            if ($sender->get_phase() === $phase) {
                return;
            }
            if (!$sender->next_step()) {
                break;
            }
        }
        $this->fail(
            "The sender reached {$sender->get_phase()} instead of the requested {$phase} phase."
        );
    }

    /**
     * Takes bounded sender steps until its open plan reaches one internal phase.
     */
    private function takeSenderStepsUntilPlanPhase(
        PushFilesSender $sender,
        string $push_state_directory,
        string $phase
    ): void {
        for ($step = 0; $step < 300; ++$step) {
            $cursor = $this->loadPlanPosition($push_state_directory);
            if ($cursor['phase'] === $phase) {
                return;
            }
            if (!$sender->next_step()) {
                break;
            }
        }
        $this->fail("The push plan did not reach its requested {$phase} phase.");
    }

    /** @return array<string,mixed> */
    private function loadPlanPosition(string $push_state_directory): array
    {
        $state = $this->loadActiveState($push_state_directory);
        $this->assertIsArray($state);
        $cursor = $state['push_plan_cursor'];
        $this->assertIsArray($cursor);
        $position = $cursor['position'];
        $this->assertIsArray($position);
        return $position;
    }

    /**
     * Counts completed requests for one endpoint in the local server log.
     */
    private function countEndpointRequests(string $endpoint): int
    {
        $request_log_path = $this->root . '/request.log';
        if (!is_file($request_log_path)) {
            return 0;
        }
        $request_endpoints = file($request_log_path, FILE_IGNORE_NEW_LINES);
        $this->assertIsArray($request_endpoints);
        $request_count = 0;
        foreach ($request_endpoints as $request_endpoint) {
            if ($request_endpoint === $endpoint) {
                ++$request_count;
            }
        }
        return $request_count;
    }

    /**
     * Runs sender steps until the workflow reaches a terminal result.
     *
     * @return array<string,mixed> Terminal sender result.
     */
    private function runSender(
        string $local_docroot,
        string $push_state_directory
    ): array {
        $options = $this->senderOptions(
            $local_docroot,
            $push_state_directory
        );
        $sender = is_file($push_state_directory . '/sender.json')
            ? $this->resumeSender($options)
            : $this->startSender($options);
        try {
            for ($step = 0; $step < 200; ++$step) {
                $has_more_steps = $sender->next_step();
                $result = $this->senderResult($sender);
                $this->assertNotSame('failed', $result['status'], (string) json_encode($result));
                $this->assertSame($result['status'] === 'continue', $has_more_steps);
                if (!$has_more_steps) {
                    return $result;
                }
            }
        } finally {
            $this->closeSender($sender);
        }
        $this->fail('The high-level sender did not reach a terminal result in 200 steps.');
    }

    /**
     * Reads sender.json without adding a production accessor for tests.
     *
     * @return array<string,mixed>|null Decoded active state, or null when absent.
     */
    private function loadActiveState(string $push_state_directory): ?array
    {
        $state_path = $push_state_directory . '/sender.json';
        clearstatcache(true, $state_path);
        if (!is_file($state_path)) {
            return null;
        }
        $json = file_get_contents($state_path);
        $this->assertIsString($json);
        $state = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($state);
        return $state;
    }

    /**
     * Seeds the local index for the remote state directory containing push state.
     */
    private function seedLocalIndex(string $push_state_directory, string $local_index_fixture_file): void
    {
        $remote_state_directory = dirname($push_state_directory);
        if (!is_dir($remote_state_directory)) {
            mkdir($remote_state_directory, 0700, true);
        }
        $this->assertTrue(copy($local_index_fixture_file, $this->localIndexFile($remote_state_directory)));
    }

    private function localIndexFile(string $remote_state_directory): string
    {
        return $remote_state_directory . '/local_index.jsonl';
    }

    /**
     * @param resource|null $process PHP built-in server process.
     * @param array<int,resource> $pipes Open process pipes.
     */
    private function stopServer($process, array $pipes): void
    {
        if (!is_resource($process)) {
            return;
        }
        proc_terminate($process);
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        proc_close($process);
    }

    private function newClient(string $secret, ?string $remote_reprint_api_url = null): MultipartPushStreamClient
    {
        return new MultipartPushStreamClient([
            'remote_reprint_api_url' => $remote_reprint_api_url ?? $this->remote_reprint_api_url,
            'request_context_headers' => [
                'User-Agent' => 'Reprint/1.0',
                'Accept-Language' => 'en-US,en;q=0.9',
                'Referer' => 'http://127.0.0.1/wp-admin/upload.php',
            ],
            'allow_http' => true,
            'envelope_signer' => new Site_Export_HMAC_Client($secret),
            'chunk_bytes' => 4,
            'connect_timeout' => 3,
            'stall_timeout' => 3,
            'response_timeout' => 5,
        ]);
    }

    /** @param array<string,mixed> $configuration Trusted router configuration. */
    private function writeDocrootConfiguration(array $configuration): void
    {
        file_put_contents(
            $this->docroot_configuration_path,
            json_encode($configuration, JSON_THROW_ON_ERROR)
        );
    }

    /** @param list<string> $excluded_paths Raw document-root-relative paths. */
    private function writeExcludedPaths(array $excluded_paths): void
    {
        file_put_contents(
            $this->excluded_paths_configuration_path,
            json_encode(array_map('base64_encode', $excluded_paths), JSON_THROW_ON_ERROR)
        );
    }

    /**
     * @param list<array<string,mixed>> $parts Multipart parts sent in one request.
     * @return array<string,mixed> Classified client result.
     */
    private function sendUploadRequest(MultipartPushStreamClient $client, string $push_session_id, array $parts): array
    {
        $this->assertTrue($client->start_upload_request($push_session_id));
        foreach ($parts as $part) {
            $client->send_part($part);
        }
        return $client->finish_request();
    }

    /**
     * @param array<string,string> $parameters Signed query parameters.
     * @return array{http_code:int,headers:array<string,list<string>>,body:string} Raw HTTP result.
     */
    private function sendPushRequestWithHeaders(string $method, string $endpoint, array $parameters, string $secret): array
    {
        $query = http_build_query(
            array_merge(['endpoint' => $endpoint], $parameters),
            '',
            '&',
            PHP_QUERY_RFC3986
        );
        $url = $this->remote_reprint_api_url . '&' . $query;
        $authentication_headers = ( new Site_Export_HMAC_Client($secret) )->get_envelope_auth_headers($method, $url);
        $request_headers = [];
        foreach ($authentication_headers as $name => $value) {
            $request_headers[] = $name . ': ' . $value;
        }
        $response_headers = [];
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $request_headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADERFUNCTION => static function ($curl_handle, string $line) use (&$response_headers): int {
                $separator = strpos($line, ':');
                if ($separator !== false) {
                    $name = strtolower(trim(substr($line, 0, $separator)));
                    $response_headers[$name][] = trim(substr($line, $separator + 1));
                }
                return strlen($line);
            },
        ]);
        $body = curl_exec($handle);
        $this->assertIsString($body);
        $http_code = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);

        return [
            'http_code' => $http_code,
            'headers' => $response_headers,
            'body' => $body,
        ];
    }

    /** @param array<string,list<string>> $headers Response headers by lowercase name. */
    private function assertNoCacheHeaders(array $headers): void
    {
        $this->assertSame(
            ['no-store, no-cache, must-revalidate, max-age=0'],
            $headers['cache-control'] ?? []
        );
        $this->assertSame(['no-cache'], $headers['pragma'] ?? []);
        $this->assertSame(['0'], $headers['expires'] ?? []);
    }

    /**
     * @return array{http_code:int,body:string,response:array<string,mixed>}
     */
    private function requestPushEndpoint(
        ?string $secret,
        string $method,
        string $endpoint,
        string $push_session_id,
        ?string $body = null,
        ?string $content_type = null
    ): array {
        $url = $this->remote_reprint_api_url
            . '&endpoint=' . rawurlencode($endpoint)
            . '&push_session_id=' . rawurlencode($push_session_id);
        $curl_headers = [];
        if ($content_type !== null) {
            $curl_headers[] = 'Content-Type: ' . $content_type;
        }
        if ($secret !== null) {
            $headers = ( new Site_Export_HMAC_Client($secret) )->get_envelope_auth_headers($method, $url);
            foreach ($headers as $name => $value) {
                $curl_headers[] = $name . ': ' . $value;
            }
        }

        $handle = curl_init($url);
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $curl_headers,
            CURLOPT_RETURNTRANSFER => true,
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($handle, $options);
        $response_body = curl_exec($handle);
        $this->assertIsString($response_body);
        $http_code = curl_getinfo($handle, CURLINFO_HTTP_CODE);

        return [
            'http_code' => $http_code,
            'body' => $response_body,
            'response' => json_decode($response_body, true, 512, JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * Sends one complete signed POST request and discards its response.
     *
     * Closing the socket immediately after the terminating transfer chunk
     * reproduces a sender that cannot know whether the target completed the
     * operation. The caller must reconcile from target state afterward.
     *
     * @param string $url Exact push endpoint URL to authenticate and request.
     * @param string|null $content_type Request Content-Type, or null when the
     *     endpoint has no body format.
     * @param string $body Decoded HTTP entity body.
     */
    private function sendPostAndDiscardResponse(string $url, ?string $content_type, string $body): void
    {
        $target = parse_url($url);
        $this->assertIsArray($target);
        $this->assertIsString($target['host'] ?? null);
        $this->assertIsInt($target['port'] ?? null);
        $authentication_headers = ( new Site_Export_HMAC_Client(self::SECRET) )->get_envelope_auth_headers('POST', $url);
        $connection = stream_socket_client(
            'tcp://' . $target['host'] . ':' . $target['port'],
            $error_number,
            $error_message,
            3
        );
        $this->assertIsResource($connection, $error_message);
        $request = 'POST ' . $target['path'] . '?' . $target['query'] . " HTTP/1.1\r\n"
            . 'Host: ' . $target['host'] . ':' . $target['port'] . "\r\n"
            . "Transfer-Encoding: chunked\r\nConnection: close\r\n";
        if ($content_type !== null) {
            $request .= 'Content-Type: ' . $content_type . "\r\n";
        }
        foreach ($authentication_headers as $header_name => $header_value) {
            $request .= $header_name . ': ' . $header_value . "\r\n";
        }
        $request .= "\r\n";
        if ($body !== '') {
            $request .= dechex(strlen($body)) . "\r\n" . $body . "\r\n";
        }
        $request .= "0\r\n\r\n";
        $this->assertSame(strlen($request), fwrite($connection, $request));
        fclose($connection);
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->removeTree($path . '/' . $entry);
            }
        }
        @rmdir($path);
    }
    /**
     * Writes a path-sorted current index or enriched baseline JSONL.
     *
     * @param array<string,array{0:int,1:int,2:'file'|'dir'|'link',3?:bool}> $entries
     *     Path to `[ctime, size, type, optional directory emptiness]` records.
     */
    private function writeIndex(string $path, array $entries): void
    {
        uksort($entries, 'strcmp');
        $handle = fopen($path, 'wb');
        $this->assertIsResource($handle);
        foreach ($entries as $entry_path => $index_entry) {
            [$ctime, $size, $type] = $index_entry;
            $record = [
                'path' => base64_encode($entry_path),
                'ctime' => $ctime,
                'size' => $size,
                'type' => $type,
            ];
            if (array_key_exists(3, $index_entry)) {
                $record['empty'] = $index_entry[3];
            }
            $line = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            $this->assertSame(strlen($line), fwrite($handle, $line));
        }
        fclose($handle);
    }
}
