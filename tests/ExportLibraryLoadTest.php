<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Verifies that requiring export.php does not authenticate requests
 * or terminate the process — it only registers functions and classes.
 *
 * Tests run in subprocesses because export.php registers shutdown and
 * error handlers at module level.
 */
final class ExportLibraryLoadTest extends TestCase {
    private const EXPORT_PATH = __DIR__ . '/../packages/reprint-server/src/export.php';
    private const AUTOLOAD_PATH = __DIR__ . '/../vendor/autoload.php';

    public function testRequiringExportPhpDoesNotRejectMissingSecretKey(): void
    {
        $script = <<<'PHP'
        $_GET['endpoint'] = 'preflight';
        PHP;

        $result = $this->runExportWith($script);

        $this->assertStringNotContainsString('Invalid secret key', $result['output']);
        $this->assertStringContainsString('endpoint-handlers-loaded', $result['output']);
    }

    public function testRequiringExportPhpDefinesEndpointHandlers(): void
    {
        $result = $this->runExportWith('');

        $this->assertStringContainsString('endpoint-handlers-loaded', $result['output']);
    }

    public function testPreflightOnlyBootstrapsTheConfiguredWordPressRoot(): void
    {
        foreach ([false, true] as $configured) {
            $directory = sys_get_temp_dir() . '/preflight-bootstrap-' . bin2hex(random_bytes(6));
            mkdir($directory . '/chosen', 0700, true);
            mkdir($directory . '/configured', 0700, true);
            file_put_contents($directory . '/chosen/wp-load.php', '<?php file_put_contents(__DIR__ . "/loaded", "chosen");');
            file_put_contents($directory . '/configured/wp-load.php', '<?php file_put_contents(__DIR__ . "/loaded", "configured");');
            // phpcs:disable WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Generates PHP literals for the subprocess.
            $script = "<?php\nrequire " . var_export(realpath(self::AUTOLOAD_PATH), true) . ";\n"
                . 'require ' . var_export(realpath(__DIR__ . '/../lib/sqlite-database-integration/packages/mysql-on-sqlite/src/load.php'), true) . ";\n"
                . 'require ' . var_export(realpath(self::EXPORT_PATH), true) . ";\n"
                . '$directory = ' . var_export($directory, true) . ";\n"
                . ( $configured ? '$configured_root = true;' : '$configured_root = false;' )
                . <<<'PHP'
            define('SQLITE_DB_DROPIN_VERSION', 'test');
            $database = new WP_PDO_MySQL_On_SQLite('mysql-on-sqlite:path=:memory:;dbname=wordpress');
            $database->exec('CREATE TABLE wp_options (option_id bigint PRIMARY KEY, option_name varchar(191), option_value longtext)');
            $GLOBALS['@pdo'] = $database->get_connection()->get_pdo();
            $GLOBALS['wpdb'] = (object) ['dbh' => $database, 'prefix' => 'wp_'];
            if ($configured_root) { define('ABSPATH', $directory . '/configured/'); }
            ob_start();
            $result = endpoint_preflight(['directory' => $directory . '/chosen']);
            ob_end_clean();
            $result = $result['stats'];
            echo json_encode(['connected' => $result['database']['connected'], 'wp' => $result['database']['wp']]);
            PHP;
            // phpcs:enable WordPress.PHP.DevelopmentFunctions.error_log_var_export
            try {
                $result = $this->runPhpCode($script);
                $this->assertSame(0, $result['status'], $result['output']);
                $preflight = json_decode($result['output'], true, 512, JSON_THROW_ON_ERROR);
                $this->assertTrue($preflight['connected'], $result['output']);
                $this->assertFileDoesNotExist($directory . '/chosen/loaded');
                $this->assertSame($configured, $preflight['wp']['wp_load_attempted']);
                $this->assertSame($configured, file_exists($directory . '/configured/loaded'));
            } finally {
                $this->removePath($directory);
            }
        }
    }

    /**
     * @dataProvider wpConfigLayouts
     * @param array<string,string> $files    Relative path => contents, or `link:TARGET` for a symlink.
     * @param string               $abspath  ABSPATH relative to the site directory, as WordPress defines it.
     * @param string|null          $included Relative path of the config PHP has included.
     * @param string|null          $expected Expected wp_config_path relative to the site directory.
     * @param bool                 $database_connects Whether preflight reaches a database.
     */
    public function testPreflightReportsTheWpConfigThatWpLoadLoaded(array $files, string $abspath, ?string $included, ?string $expected, bool $database_connects = true): void
    {
        $directory = sys_get_temp_dir() . '/preflight-wp-config-' . bin2hex(random_bytes(6));
        mkdir($directory, 0700, true);
        $directory = realpath($directory);
        try {
            foreach ($files as $relative_path => $contents) {
                $path = $directory . '/' . $relative_path;
                if (!is_dir(dirname($path))) {
                    mkdir(dirname($path), 0700, true);
                }
                if (strpos($contents, 'link:') === 0) {
                    if (!@symlink(substr($contents, strlen('link:')), $path)) {
                        $this->markTestSkipped('Could not create a symlink.');
                    }
                    continue;
                }
                file_put_contents($path, $contents);
            }
            // phpcs:disable WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Generates PHP literals for the subprocess.
            $script = "<?php\nrequire " . var_export(realpath(self::AUTOLOAD_PATH), true) . ";\n"
                . 'require ' . var_export(realpath(__DIR__ . '/../lib/sqlite-database-integration/packages/mysql-on-sqlite/src/load.php'), true) . ";\n"
                . 'require ' . var_export(realpath(self::EXPORT_PATH), true) . ";\n"
                . ( $database_connects ? <<<'PHP'
            define('SQLITE_DB_DROPIN_VERSION', 'test');
            $database = new WP_PDO_MySQL_On_SQLite('mysql-on-sqlite:path=:memory:;dbname=wordpress');
            $database->exec('CREATE TABLE wp_options (option_id bigint PRIMARY KEY, option_name varchar(191), option_value longtext)');
            $GLOBALS['@pdo'] = $database->get_connection()->get_pdo();
            $GLOBALS['wpdb'] = (object) ['dbh' => $database, 'prefix' => 'wp_'];

            PHP
                // Nothing listens on port 1, so the MySQL connection is refused.
                : <<<'PHP'
            define('DB_HOST', '127.0.0.1:1');
            define('DB_NAME', 'wordpress');
            define('DB_USER', 'wordpress');
            define('DB_PASSWORD', 'wordpress');

            PHP
                )
                . 'define("ABSPATH", ' . var_export($directory . '/' . $abspath . '/', true) . ");\n"
                . ( $included !== null ? 'require ' . var_export($directory . '/' . $included, true) . ";\n" : '' )
                . <<<'PHP'
            ob_start();
            $result = endpoint_preflight(['directory' => ABSPATH]);
            ob_end_clean();
            echo json_encode(
                [
                    'connected' => $result['stats']['database']['connected'],
                    'wp_config_path' => $result['stats']['database']['wp']['wp_config_path'],
                ],
                JSON_UNESCAPED_SLASHES
            );
            PHP;
            // phpcs:enable WordPress.PHP.DevelopmentFunctions.error_log_var_export
            $result = $this->runPhpCode($script);
            $this->assertSame(0, $result['status'], $result['output']);
            $this->assertSame(
                [
                    'connected' => $database_connects,
                    'wp_config_path' => $expected === null ? null : $directory . '/' . $expected,
                ],
                json_decode($result['output'], true, 512, JSON_THROW_ON_ERROR),
                $result['output']
            );
        } finally {
            $this->removePath($directory);
        }
    }

    /** @return array[] Site files, ABSPATH, the included config, the reported config path, and whether the database connects. */
    public static function wpConfigLayouts(): array
    {
        $core = ['wordpress/wp-load.php' => '<?php', 'wordpress/wp-settings.php' => '<?php'];
        return [
            'config in ABSPATH' => [
                $core + ['wordpress/wp-config.php' => '<?php', 'wp-config.php' => '<?php'],
                'wordpress',
                'wordpress/wp-config.php',
                'wordpress/wp-config.php',
            ],
            'config in the parent of ABSPATH' => [
                $core + ['wp-config.php' => '<?php'],
                'wordpress',
                'wp-config.php',
                'wp-config.php',
            ],
            // wp-load.php looks beside ABSPATH as defined, not beside the
            // directory a symlinked ABSPATH resolves to.
            'config beside a symlinked ABSPATH' => [
                [
                    'shared/core/7.1/wp-load.php' => '<?php',
                    'shared/core/7.1/wp-settings.php' => '<?php',
                    'site/wordpress' => 'link:../shared/core/7.1',
                    'site/wp-config.php' => '<?php',
                ],
                'site/wordpress',
                'site/wp-config.php',
                'site/wp-config.php',
            ],
            // PHP includes the file a symlinked config points to, and that
            // file holds the secrets, so it is the one reported.
            'symlinked config' => [
                $core + ['wordpress/wp-config.php' => 'link:../config/wp-config.php', 'config/wp-config.php' => '<?php'],
                'wordpress',
                'wordpress/wp-config.php',
                'config/wp-config.php',
            ],
            'parent that is another installation' => [
                $core + ['wp-config.php' => '<?php', 'wp-settings.php' => '<?php'],
                'wordpress',
                'wp-config.php',
                null,
            ],
            'config that preflight loads through wp-load.php' => [
                ['wordpress/wp-load.php' => '<?php require __DIR__ . "/wp-config.php";', 'wordpress/wp-config.php' => '<?php'],
                'wordpress',
                null,
                'wordpress/wp-config.php',
            ],
            'config in ABSPATH without a database connection' => [
                $core + ['wordpress/wp-config.php' => '<?php'],
                'wordpress',
                'wordpress/wp-config.php',
                'wordpress/wp-config.php',
                false,
            ],
            'config that was not loaded' => [
                $core + ['wordpress/wp-config.php' => '<?php'],
                'wordpress',
                null,
                null,
            ],
        ];
    }

    public function testNormalizePathListKeepsTheFilesystemRoot(): void
    {
        $export_path = realpath(self::EXPORT_PATH);
        $this->assertNotFalse($export_path, 'export.php must exist');

        $result = $this->runPhpCode(
            "<?php\nrequire " . var_export(realpath(self::AUTOLOAD_PATH), true) . ";\n"
            . "require " . var_export($export_path, true) . ";\n"
            . "echo json_encode(normalize_path_list(['/']), JSON_UNESCAPED_SLASHES);\n"
        );

        $this->assertSame(0, $result['status'], $result['output']);
        $this->assertSame('["/"]', trim($result['output']));
    }

    public function testPreflightKeepsFilesystemRootInContentInventory(): void
    {
        $autoload_path = realpath(__DIR__ . '/../vendor/autoload.php');
        $this->assertNotFalse($autoload_path, 'Composer autoloader must exist');
        $export_path = realpath(self::EXPORT_PATH);
        $this->assertNotFalse($export_path, 'export.php must exist');

        $result = $this->runPhpCode(
            "<?php\nrequire " . var_export($autoload_path, true) . ";\n"
            . "require " . var_export($export_path, true) . ";\n"
            . "ob_start();\n"
            . "\$preflight = endpoint_preflight(['directory' => '/']);\n"
            . "ob_end_clean();\n"
            . "echo json_encode(\$preflight['stats']['wp_content']['roots'], JSON_UNESCAPED_SLASHES);\n"
        );

        $this->assertSame(0, $result['status'], $result['output']);
        $roots = json_decode(trim($result['output']), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('/', $roots[0]['root']);
    }

    public function testPreflightReportsImporterIniDirectivesWhenIniGetAllIsDisabled(): void
    {
        $autoload_path = realpath(self::AUTOLOAD_PATH);
        $this->assertNotFalse($autoload_path, 'Composer autoloader must exist');
        $export_path = realpath(self::EXPORT_PATH);
        $this->assertNotFalse($export_path, 'export.php must exist');

        $result = $this->runPhpCode(
            "<?php\nif (function_exists('ini_get_all')) { echo 'ini_get_all-not-disabled'; exit(1); }\n"
            . "require " . var_export($autoload_path, true) . ";\n"
            . "require " . var_export($export_path, true) . ";\n"
            . "ob_start();\n"
            . "\$preflight = endpoint_preflight(['directory' => '/']);\n"
            . "ob_end_clean();\n"
            . "echo json_encode(\$preflight['stats']['runtime']['ini_get_all'], JSON_UNESCAPED_SLASHES);\n",
            ['-d', 'disable_functions=ini_get_all', '-d', 'memory_limit=345M', '-d', 'max_input_vars=1234']
        );

        $this->assertSame(0, $result['status'], $result['output']);
        $ini = json_decode(trim($result['output']), true, 512, JSON_THROW_ON_ERROR);
        $directives = array_keys($ini);
        sort($directives);
        $this->assertSame(
            [
                'auto_append_file',
                'auto_prepend_file',
                'max_execution_time',
                'max_input_time',
                'max_input_vars',
                'memory_limit',
                'post_max_size',
                'upload_max_filesize',
            ],
            $directives
        );
        $this->assertSame('345M', $ini['memory_limit']);
        $this->assertSame('1234', $ini['max_input_vars']);
    }

    public function testPluginRuntimeLoaderSkipsAutoloadAlreadyLoadedThroughSymlinkedPluginDirectory(): void
    {
        $tmp_dir = sys_get_temp_dir() . '/reprint-server-runtime-loader-test-' . uniqid('', true);
        $physical_plugin_directory = $tmp_dir . '/physical-plugin';
        $linked_plugin_directory = $tmp_dir . '/linked-plugin';
        $autoload_path = $physical_plugin_directory . '/vendor/autoload.php';
        $linked_autoload_path = $linked_plugin_directory . '/vendor/autoload.php';
        $compatibility_path = $physical_plugin_directory . '/vendor/wp-php-toolkit/reprint-server/src/compat.php';
        $export_path = $physical_plugin_directory . '/vendor/wp-php-toolkit/reprint-server/src/export.php';
        mkdir(dirname($export_path), 0755, true);
        file_put_contents($autoload_path, "<?php\n");
        file_put_contents($compatibility_path, "<?php\n");
        file_put_contents($export_path, "<?php\n");
        copy(__DIR__ . '/../packages/reprint-server/src/build-features.php', dirname($export_path) . '/build-features.php');

        if (!symlink($physical_plugin_directory, $linked_plugin_directory)) {
            $this->removePath($tmp_dir);
            $this->markTestSkipped('Could not create a plugin directory symlink.');
        }

        $canonical_export_path = realpath($export_path);
        $this->assertNotFalse($canonical_export_path, 'export.php must exist');
        $canonical_autoload_path = realpath($autoload_path);
        $this->assertNotFalse($canonical_autoload_path, 'autoload.php must exist');
        $lib_path = realpath(__DIR__ . '/../reprint-server-wp/lib.php');
        $this->assertNotFalse($lib_path, 'lib.php must exist');
        $linked_autoload_path_encoded = base64_encode($linked_autoload_path);
        $linked_plugin_directory_encoded = base64_encode($linked_plugin_directory . '/');
        $lib_path_encoded = base64_encode($lib_path);

        try {
            $php_code = '<?php' . "\n"
                . 'require_once base64_decode(\'' . $linked_autoload_path_encoded . '\', true);' . "\n"
                . 'define(\'ABSPATH\', __DIR__ . \'/\');' . "\n"
                . 'define(\'WordPress\\Reprint\\Server\\Plugin\\PLUGIN_DIR\', base64_decode(\'' . $linked_plugin_directory_encoded . '\', true));' . "\n"
                . 'require base64_decode(\'' . $lib_path_encoded . '\', true);' . "\n"
                . 'echo \\WordPress\\Reprint\\Server\\Plugin\\load_server_runtime();' . "\n";

            $result = $this->runPhpCode($php_code);

            $this->assertSame(0, $result['status'], $result['output']);
            $this->assertSame($canonical_export_path, trim($result['output']));
        } finally {
            $this->removePath($tmp_dir);
        }
    }

    public function testDirectPluginLibraryLoadKeepsCanonicalAndReleasedSymbols(): void
    {
        $lib_path = realpath(__DIR__ . '/../reprint-server-wp/lib.php');
        $this->assertNotFalse($lib_path, 'lib.php must exist');
        $plugin_directory = dirname($lib_path) . '/';
        $php_code = '<?php' . "\n"
            . 'function plugin_dir_path(string $file): string {' . "\n"
            . '    return base64_decode(\'' . base64_encode($plugin_directory) . '\', true);' . "\n"
            . '}' . "\n"
            . 'define(\'ABSPATH\', __DIR__ . \'/\');' . "\n"
            . '$_GET[\'site-export-api\'] = true;' . "\n"
            . 'require base64_decode(\'' . base64_encode($lib_path) . '\', true);' . "\n"
            . 'echo json_encode([' . "\n"
            . '    \'canonical_function\' => function_exists(\'WordPress\\\\Reprint\\\\Server\\\\Plugin\\\\handle_api_request\'),' . "\n"
            . '    \'released_function\' => function_exists(\'_site_export_handle_api_request\'),' . "\n"
            . '    \'canonical_option\' => constant(\'WordPress\\\\Reprint\\\\Server\\\\Plugin\\\\CONNECTION_TOKEN_OPTION\'),' . "\n"
            . '    \'released_option\' => constant(\'SITE_EXPORT_SECRET_OPTION\'),' . "\n"
            . '    \'canonical_query_added\' => isset($_GET[\'reprint-api\']),' . "\n"
            . '], JSON_THROW_ON_ERROR);' . "\n";

        $result = $this->runPhpCode($php_code);

        $this->assertSame(0, $result['status'], $result['output']);
        $symbols = json_decode(trim($result['output']), true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($symbols['canonical_function']);
        $this->assertTrue($symbols['released_function']);
        $this->assertSame('reprint_server_connection_token', $symbols['canonical_option']);
        $this->assertSame($symbols['canonical_option'], $symbols['released_option']);
        $this->assertFalse($symbols['canonical_query_added']);
    }

    public function testDirectPluginLibraryLoadMigratesLegacyStoredOptions(): void
    {
        $lib_path = realpath(__DIR__ . '/../reprint-server-wp/lib.php');
        $this->assertNotFalse($lib_path, 'lib.php must exist');
        $plugin_directory_encoded = base64_encode(dirname($lib_path) . '/');
        $lib_path_encoded = base64_encode($lib_path);

        // WordPress hook functions are defined so compat.php registers its
        // reprint_server_library_loaded listener, which calls the bootstrap a
        // second time with the canonical constants already in place.
        $php_code = <<<PHP
        <?php
        function plugin_dir_path(string \$file): string {
            return base64_decode('{$plugin_directory_encoded}', true);
        }
        define('ABSPATH', __DIR__ . '/');
        \$GLOBALS['hook_callbacks'] = [];
        \$GLOBALS['stored_options'] = [
            'site_export_secret' => 'legacy-token',
            'site_export_push_authorized_token_fingerprint' => 'legacy-fingerprint',
        ];
        function add_filter(string \$hook_name, \$callback, int \$priority = 10, int \$accepted_args = 1): void {
            \$GLOBALS['hook_callbacks'][\$hook_name][] = \$callback;
        }
        function add_action(string \$hook_name, \$callback, int \$priority = 10, int \$accepted_args = 1): void {
            add_filter(\$hook_name, \$callback, \$priority, \$accepted_args);
        }
        function apply_filters(string \$hook_name, \$value) {
            foreach (\$GLOBALS['hook_callbacks'][\$hook_name] ?? [] as \$callback) {
                \$value = \$callback(\$value);
            }
            return \$value;
        }
        function do_action(string \$hook_name): void {
            foreach (\$GLOBALS['hook_callbacks'][\$hook_name] ?? [] as \$callback) {
                \$callback();
            }
        }
        function get_option(string \$name, \$default = false) {
            return array_key_exists(\$name, \$GLOBALS['stored_options'])
                ? \$GLOBALS['stored_options'][\$name]
                : \$default;
        }
        function update_option(string \$name, \$value, \$autoload = null): bool {
            \$GLOBALS['stored_options'][\$name] = \$value;
            return true;
        }
        function delete_option(string \$name): bool {
            unset(\$GLOBALS['stored_options'][\$name]);
            return true;
        }
        require base64_decode('{$lib_path_encoded}', true);
        echo json_encode(\$GLOBALS['stored_options'], JSON_THROW_ON_ERROR);
        PHP;

        $result = $this->runPhpCode($php_code);

        $this->assertSame(0, $result['status'], $result['output']);
        $stored_options = json_decode(trim($result['output']), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(
            [
                'reprint_server_connection_token' => 'legacy-token',
                'reprint_server_push_authorized_token_fingerprint' => 'legacy-fingerprint',
            ],
            $stored_options
        );
    }

    public function testPluginLibraryDefinesEmbeddingFacadeWithoutRegisteringWordPressHooks(): void
    {
        $lib_path = realpath(__DIR__ . '/../reprint-server-wp/lib.php');
        $this->assertNotFalse($lib_path, 'lib.php must exist');
        $configuration_path = realpath(__DIR__ . '/../reprint-server-wp/wordpress/configuration.php');
        $this->assertNotFalse($configuration_path, 'configuration.php must exist');

        $php_code = <<<'PHP'
        <?php
        define('ABSPATH', __DIR__ . '/');
        $registered_hooks = [];
        function plugin_dir_path($file) {
            return dirname($file) . '/';
        }
        function add_action($hook_name, $callback, $priority = 10, $accepted_args = 1) {
            global $registered_hooks;
            $registered_hooks[] = $hook_name;
        }
        PHP;
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Builds isolated test source.
        $php_code .= "\nrequire " . var_export($lib_path, true) . ";\n";
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Builds isolated test source.
        $php_code .= "require " . var_export($configuration_path, true) . ";\n";
        $php_code .= <<<'PHP'
        echo json_encode([
            'hooks' => $registered_hooks,
            'handler' => function_exists('_site_export_handle_api_request'),
            'canonical_handler' => function_exists('WordPress\\Reprint\\Server\\Plugin\\handle_api_request'),
            'configuration' => function_exists(
                'WordPress\\Reprint\\Server\\Plugin\\get_configuration_state'
            ),
        ]);
        PHP;

        $result = $this->runPhpCode($php_code);

        $this->assertSame(0, $result['status'], $result['output']);
        $state = json_decode(trim($result['output']), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([], $state['hooks']);
        $this->assertTrue($state['handler']);
        $this->assertTrue($state['canonical_handler']);
        $this->assertTrue($state['configuration']);
    }

    public function testCanonicalTestModeLoadsTheCanonicalPluginHookPath(): void
    {
        $tmp_dir = sys_get_temp_dir() . '/reprint-server-test-hook-' . uniqid('', true);
        $canonical_hook_directory = $tmp_dir . '/wp-content/plugins/reprint-server';
        mkdir($canonical_hook_directory, 0755, true);
        file_put_contents(
            $canonical_hook_directory . '/test-hooks.php',
            "<?php function reprint_server_test_hook_marker(): void { echo 'canonical'; }\n"
        );

        $export_path = realpath(self::EXPORT_PATH);
        $this->assertNotFalse($export_path, 'export.php must exist');

        try {
            $php_code = '<?php' . "\n"
                . 'putenv(\'REPRINT_SERVER_TEST_MODE=1\');' . "\n"
                . 'require base64_decode(\'' . base64_encode(realpath(self::AUTOLOAD_PATH)) . '\', true);' . "\n"
                . 'require base64_decode(\'' . base64_encode($export_path) . '\', true);' . "\n"
                . '_e2e_load_test_hooks_if_needed([\'directory\' => base64_decode(\''
                . base64_encode($tmp_dir) . '\', true)]);' . "\n"
                . 'reprint_server_test_hook_marker();' . "\n";

            $result = $this->runPhpCode($php_code);

            $this->assertSame(0, $result['status'], $result['output']);
            $this->assertSame('canonical', trim($result['output']));
        } finally {
            $this->removePath($tmp_dir);
        }
    }

    public function testCompressionProbesKeepFilesystemPathsAndSkipStreamUrls(): void
    {
        $code = '<?php require base64_decode(\'' . base64_encode(self::AUTOLOAD_PATH) . '\');'
            . 'require base64_decode(\'' . base64_encode(self::EXPORT_PATH) . '\');' . <<<'PHP'
        chdir(__DIR__);
        file_put_contents('text.neon', 'services: { example: Example }');
        file_put_contents('binary.neon', "\0binary");
        $archive = new PharData(__DIR__ . '/archive.tar');
        $archive['text.neon'] = 'archive text';
        echo json_encode([
            file_fetch_paths_should_gzip([__DIR__ . '/text.neon']),
            file_fetch_paths_should_gzip(['text.neon']),
            file_fetch_paths_should_gzip(['binary.neon']),
            path_head_looks_like_text('file://' . __DIR__ . '/text.neon'),
            path_head_looks_like_text('phar://' . __DIR__ . '/archive.tar/text.neon'),
        ]);
        PHP;
        $result = $this->runPhpCode($code);
        $this->assertSame(0, $result['status'], $result['output']);
        $this->assertSame([true, true, false, false, false], json_decode(trim($result['output']), true));
    }

    private function runExportWith(string $setup_script): array
    {
        $autoload_path = realpath(self::AUTOLOAD_PATH);
        $this->assertNotFalse($autoload_path, 'Composer autoloader must exist');
        $export_path = realpath(self::EXPORT_PATH);
        $this->assertNotFalse($export_path, 'export.php must exist');

        $php_code = <<<PHP
        <?php
        {$setup_script}
        require '{$autoload_path}';
        require '{$export_path}';
        // If we got here, require() completed without die()ing.
        // Print a marker indicating endpoint functions are defined.
        echo function_exists('endpoint_preflight') ? 'endpoint-handlers-loaded' : 'handlers-missing';
        PHP;

        return ['output' => $this->runPhpCode($php_code)['output']];
    }

    /**
     * @param string[] $php_options PHP CLI options placed before the script, such as `-d` settings.
     * @return array {
     *     PHP runner result.
     *
     *     @type string $output Captured stdout and stderr.
     *     @type int    $status Process exit status.
     * }
     * @phpstan-return array{output:string,status:int}
     */
    private function runPhpCode(string $php_code, array $php_options = []): array
    {
        $tmp_dir = sys_get_temp_dir() . '/export-library-test-' . uniqid();
        mkdir($tmp_dir, 0755, true);

        try {
            file_put_contents($tmp_dir . '/run.php', $php_code);

            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];

            $process = proc_open(
                array_merge([PHP_BINARY], $php_options, [$tmp_dir . '/run.php']),
                $descriptors,
                $pipes,
                $tmp_dir
            );

            if (!is_resource($process)) {
                $this->fail('Failed to spawn PHP subprocess');
            }

            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $status = proc_close($process);

            return [
                'output' => ( $stdout ?: '' ) . ( $stderr ?: '' ),
                'status' => $status,
            ];
        } finally {
            array_map('unlink', glob($tmp_dir . '/*') ?: []);
            rmdir($tmp_dir);
        }
    }

    private function removePath(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
            return;
        }

        if (!is_dir($path)) {
            return;
        }

        $entries = scandir($path);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $this->removePath($path . '/' . $entry);
        }

        rmdir($path);
    }
}
