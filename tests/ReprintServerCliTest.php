<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ReprintServerCliTest extends TestCase {
    /** @dataProvider operationResultProvider */
    public function testOperationResultsBecomeCliResults(string $method, string $result, int $exit_code, string $message): void {
        $report = $this->runCommand($method, ['client-value'], [], '', ['result' => $result]);

        $this->assertSame($exit_code, $report['status'], $report['stderr']);
        $this->assertStringContainsString($message, $exit_code === 0 ? $report['stdout'] : $report['stderr']);
        if ($exit_code !== 0) {
            $this->assertSame('', $report['stdout']);
        }
        $this->assertStringNotContainsString('client-value', $report['stdout'] . $report['stderr']);
    }

    public static function operationResultProvider(): array {
        $cases = [
            ['key_add', 'saved', 0, "0123456789abcdef\n"],
            ['key_add', 'duplicate', 1, 'already enrolled'],
            ['key_add', 'invalid', 1, 'not a usable Migration Token'],
            ['key_add', 'no_openssl', 1, 'OpenSSL extension is missing'],
            ['key_add', 'file_override', 1, 'public-keys.php is active'],
            ['key_remove', 'saved', 0, 'Migration Token removed.'],
            ['key_remove', 'unknown', 1, 'not enrolled'],
            ['key_remove', 'file_override', 1, 'public-keys.php is active'],
            ['token_set', 'saved', 0, 'Connection token saved.'],
            ['token_set', 'unchanged', 0, 'already up to date'],
            ['token_remove', 'saved', 0, 'Connection token removed.'],
            ['token_remove', 'unchanged', 0, 'already removed'],
        ];
        foreach (['key_add', 'key_remove', 'token_set', 'token_generate', 'token_remove'] as $method) {
            $cases[] = [$method, 'storage_failure', 1, 'Failed to'];
        }
        foreach (['key_add', 'key_remove'] as $method) {
            $cases[] = [$method, 'runtime_missing', 1, 'runtime is missing'];
        }
        $cases[] = ['token_set', 'unexpected-result', 1, 'unexpected configuration result'];
        return $cases;
    }

    public function testStatusSelectsOnlyPublicFieldsAndKeepsJsonTypes(): void {
        $report = $this->runCommand('status', [], ['format' => 'json']);

        $this->assertSame(0, $report['status'], $report['stderr']);
        $this->assertSame([
            'api_url' => 'https://example.test/?reprint-api',
            'required_scheme' => 'key',
            'is_configured' => false,
            'has_connection_token' => true,
            'has_public_keys_file' => false,
            'has_connection_token_file' => false,
            'runtime_available' => true,
        ], json_decode($report['stdout'], true));
        $this->assertStringNotContainsString('stored-secret', $report['stdout'] . $report['stderr']);
        $this->assertStringNotContainsString('effective-secret', $report['stdout'] . $report['stderr']);
    }

    public function testStatusCanDiagnoseAMissingRuntimeAndFileManagedToken(): void {
        $report = $this->runCommand('status', [], ['format' => 'json'], '', [
            'runtime' => false,
            'token_file' => true,
            'effective_token' => '',
        ]);
        $state = json_decode($report['stdout'], true);

        $this->assertSame(0, $report['status'], $report['stderr']);
        $this->assertFalse($state['runtime_available']);
        $this->assertTrue($state['has_connection_token_file']);
        $this->assertFalse($state['has_connection_token']);
    }

    public function testStatusTableUsesExplicitBooleanLabels(): void {
        $report = $this->runCommand('status');
        $rows = json_decode($report['stdout'], true)['items'];

        $this->assertContains(['field' => 'is_configured', 'value' => 'no'], $rows);
        $this->assertContains(['field' => 'has_connection_token', 'value' => 'yes'], $rows);
    }

    public function testKeyListExcludesPublicKeysAndFormatsUnknownDatesOnlyForTables(): void {
        $json = $this->runCommand('key_list', [], ['format' => 'json']);
        $this->assertSame([
            ['key_id' => '0123456789abcdef', 'added_at' => 0],
        ], json_decode($json['stdout'], true)['items']);
        $table = $this->runCommand('key_list');
        $this->assertSame([
            ['key_id' => '0123456789abcdef', 'added_at' => 'unknown'],
        ], json_decode($table['stdout'], true)['items']);
    }

    /** @dataProvider runtimeDependentCommandProvider */
    public function testRuntimeDependentCommandsFailCleanly(string $method): void {
        $report = $this->runCommand($method, [], [], '', ['runtime' => false]);

        $this->assertSame(1, $report['status']);
        $this->assertSame('', $report['stdout']);
        $this->assertStringContainsString('runtime is missing', $report['stderr']);
        $this->assertNull($report['mutation']);
    }

    public static function runtimeDependentCommandProvider(): array {
        return [['key_list'], ['token_generate']];
    }

    /** @dataProvider tokenMutationProvider */
    public function testTokenMutationsRefuseFileOverrides(string $method): void {
        $report = $this->runCommand($method, ['new-token'], [], '', ['token_file' => true]);

        $this->assertSame(1, $report['status']);
        $this->assertStringContainsString('secret.php', $report['stderr']);
        $this->assertSame('', $report['stdout']);
        $this->assertNull($report['mutation']);
    }

    public static function tokenMutationProvider(): array {
        return [['token_set'], ['token_generate'], ['token_remove']];
    }

    /** @dataProvider invalidTokenProvider */
    public function testInvalidTokenInputNeverMutatesStorageOrEchoesTheInput(string $token): void {
        $report = $this->runCommand('token_set', [$token]);

        $this->assertSame(1, $report['status']);
        $this->assertSame('', $report['stdout']);
        $this->assertStringContainsString('connection token', $report['stderr']);
        $this->assertNull($report['mutation']);
    }

    public static function invalidTokenProvider(): array {
        return [[''], [' '], ["first\nsecond"], ["first\tsecond"], ["first\0second"], [' padded '], ['<b>token</b>']];
    }

    public function testStdinPreservesMultilineKeysAndRemovesOneTokenLineEnding(): void {
        $public_key = "-----BEGIN PUBLIC KEY-----\nYWJj\n-----END PUBLIC KEY-----\n";
        $key = $this->runCommand('key_add', ['-'], [], $public_key);
        $this->assertSame(['operation' => 'enroll', 'value' => $public_key], $key['mutation']);

        foreach (["\n", "\r\n"] as $line_ending) {
            $token = $this->runCommand('token_set', ['-'], [], 'stdin-token' . $line_ending);
            $this->assertSame(0, $token['status'], $token['stderr']);
            $this->assertSame(['operation' => 'token', 'value' => 'stdin-token'], $token['mutation']);
            $this->assertStringNotContainsString('stdin-token', $token['stdout'] . $token['stderr']);
        }
        $empty = $this->runCommand('token_set', ['-']);
        $this->assertSame(1, $empty['status']);
        $this->assertNull($empty['mutation']);
    }

    public function testGeneratePrintsOnlyTheTokenAfterSuccessfulStorage(): void {
        $report = $this->runCommand('token_generate');
        $token = str_repeat('61', 32);

        $this->assertSame(0, $report['status'], $report['stderr']);
        $this->assertSame($token . "\n", $report['stdout']);
        $this->assertSame(['operation' => 'token', 'value' => $token], $report['mutation']);
        $this->assertSame('', $report['stderr']);
    }

    public function testRandomSourceFailureDoesNotStoreOrPrintAToken(): void {
        $report = $this->runCommand('token_generate', [], [], '', ['random_failure' => true]);

        $this->assertSame(1, $report['status']);
        $this->assertSame('', $report['stdout']);
        $this->assertStringContainsString('random-byte source', $report['stderr']);
        $this->assertNull($report['mutation']);
    }

    public function testStdinReadFailureIsAnExplicitError(): void {
        $report = $this->runCommand('token_set', ['-'], [], '', ['stdin_failure' => true]);

        $this->assertSame(1, $report['status']);
        $this->assertSame('', $report['stdout']);
        $this->assertStringContainsString('Failed to read stdin', $report['stderr']);
        $this->assertNull($report['mutation']);
    }

    /** @dataProvider nonCliRequestProvider */
    public function testPluginDoesNotLoadCommandsOutsideWpCli(bool $define_false): void {
        // phpcs:disable WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Serialize paths as PHP literals for the subprocess.
        $code = 'require ' . var_export(__DIR__ . '/bootstrap.php', true) . ';'
            . 'require ' . var_export(__DIR__ . '/lib/ReprintServerPluginTestCase.php', true) . ';'
            . ( $define_false ? "define('WP_CLI', false);" : '' )
            . 'require ' . var_export(__DIR__ . '/../reprint-server-wp/index.php', true) . ';'
            . 'echo class_exists("WordPress\\\\Reprint\\\\Server\\\\Plugin\\\\CliCommands", false) ? "loaded" : "not-loaded";';
        // phpcs:enable WordPress.PHP.DevelopmentFunctions.error_log_var_export
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1', $output, $status);

        $this->assertSame(0, $status, implode("\n", $output));
        $this->assertSame(['not-loaded'], $output);
    }

    public static function nonCliRequestProvider(): array {
        return [[false], [true]];
    }

    /**
     * @param string[] $arguments Positional command arguments.
     * @param array $options {
     *     Named command arguments.
     *     @type string $format Optional output format.
     * }
     * @param array $settings {
     *     Configuration-operation results supplied by the subprocess fixture.
     *     @type string $result Optional mutation result.
     *     @type bool   $runtime Whether runtime loading succeeds.
     *     @type bool   $token_file Whether the token file exists.
     *     @type string $effective_token Effective token.
     *     @type bool   $random_failure Whether secure randomness fails.
     *     @type bool   $stdin_failure Whether opening stdin fails.
     * }
     * @return array {
     *     Subprocess result.
     *     @type int        $status Process exit code.
     *     @type string     $stdout Standard output.
     *     @type string     $stderr Standard error.
     *     @type array|null $mutation Recorded configuration call, or null.
     * }
     */
    private function runCommand(string $method, array $arguments = [], array $options = [], string $stdin = '', array $settings = []): array {
        $record = tempnam(sys_get_temp_dir(), 'reprint-cli-call-');
        $environment = array_merge(getenv(), [
            'REPRINT_CLI_TEST_INPUT' => json_encode(compact('method', 'arguments', 'options', 'settings')),
            'REPRINT_CLI_TEST_RECORD' => $record,
        ]);
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/reprint-server-cli.php'],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
            null,
            $environment
        );
        if (!is_resource($process)) {
            unlink($record);
            $this->fail('Failed to start the CLI test subprocess.');
        }
        try {
            fwrite($pipes[0], $stdin);
            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $status = proc_close($process);
            $mutation = json_decode(file_get_contents($record), true);
            return compact('stdout', 'stderr', 'status', 'mutation');
        } finally {
            unlink($record);
        }
    }
}
