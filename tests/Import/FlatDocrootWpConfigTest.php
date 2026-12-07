<?php

namespace ImportTests;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../packages/reprint-client/bin/reprint-client';
require_once __DIR__ . '/LinkOrCopyAssertions.php';

/**
 * Verify run_flat_document_root() picks up wp-config.php when it lives
 * in ABSPATH's parent directory (the WordPress one-directory-up convention).
 */
class FlatDocrootWpConfigTest extends TestCase
{
    use LinkOrCopyAssertions;

    private string $tempDir;
    private string $stateDir;
    private string $fsRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir() . '/flat-docroot-wpconfig-' . uniqid();
        $this->stateDir = $this->tempDir . '/state';
        $this->fsRoot = $this->tempDir . '/fs-root';
        mkdir($this->stateDir, 0755, true);
        mkdir($this->fsRoot, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->recursiveDelete($this->tempDir);
        parent::tearDown();
    }

    /**
     * WP Cloud layout: wp-config.php in /srv/htdocs/ (parent of ABSPATH),
     * ABSPATH at /srv/htdocs/wordpress/. Phase 1c should symlink it.
     * The same convention must work for a Windows drive or network share.
     *
     * @dataProvider source_wordpress_roots
     * @param string      $abspath           Source WordPress directory.
     * @param string      $local_parent_path Relative destination of its parent.
     * @param string      $path_format       Format reported by the source preflight.
     * @param string|null $wp_config_path    The config preflight reports, or null for a source that reports none.
     */
    public function testSymlinksWpConfigFromAbspathParent(string $abspath, string $local_parent_path, string $path_format, ?string $wp_config_path = null): void
    {
        if (DIRECTORY_SEPARATOR === '\\' && strpos($local_parent_path, ':') !== false) {
            $this->markTestSkipped('The pulled tree keeps a source drive as a D: directory, which Windows cannot name.');
        }
        // Create the filesystem layout under fsRoot
        $localParent = $this->fsRoot . '/' . $local_parent_path;
        $localAbspath = $localParent . '/wordpress/';
        mkdir($localAbspath, 0755, true);

        // wp-config.php lives in the parent of ABSPATH
        file_put_contents($localParent . '/wp-config.php', '<?php // wp-config from parent');

        // Put a minimal wp-load.php in ABSPATH so the directory isn't empty
        file_put_contents($localAbspath . 'wp-load.php', '<?php // wp-load');

        $this->writeState([
            'preflight' => [
                'data' => [
                    'path_format' => $path_format,
                    'database' => [
                        'wp' => [
                            'table_prefix' => 'wp_',
                            'wp_config_path' => $wp_config_path,
                            'paths_urls' => [
                                'abspath' => $abspath,
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $flattenTo = $this->tempDir . '/flat';
        $client = $this->makeClient();
        $this->loadClientState($client);

        $this->callPrivate($client, 'run_flat_document_root', [
            ['flatten_to' => $flattenTo, 'force' => false],
        ]);

        $wpConfigFlat = $flattenTo . '/wp-config.php';
        $this->assertFileExists($wpConfigFlat, 'wp-config.php should exist in flattened output');
        $this->assertLinkedOrCopied($wpConfigFlat, 'wp-config.php should be a symlink');
        $this->assertStringContainsString(
            'wp-config from parent',
            file_get_contents($wpConfigFlat),
            'wp-config.php should contain the parent directory content',
        );
    }

    /** @return array[] Source ABSPATH, Linux parent path, explicit source format, and the reported config. */
    public static function source_wordpress_roots(): array
    {
        return [
            'Unix' => ['/srv/htdocs/wordpress/', 'srv/htdocs', 'unix'],
            'Windows drive' => ['D:\\Sites\\wordpress/', 'D:/Sites', 'windows'],
            'Windows share' => ['\\\\server\\share\\Sites\\wordpress/', 'UNC/SERVER/SHARE/Sites', 'windows'],
            'Unix, reported by preflight' => ['/srv/htdocs/wordpress/', 'srv/htdocs', 'unix', '/srv/htdocs/wp-config.php'],
            'Windows drive, reported by preflight' => ['D:\\Sites\\wordpress/', 'D:/Sites', 'windows', 'D:\\Sites\\wp-config.php'],
        ];
    }

    /**
     * When wp-config.php exists in BOTH ABSPATH and its parent, the ABSPATH
     * version should win (Phase 1 already placed it).
     */
    public function testDoesNotOverwriteWpConfigAlreadyInAbspath(): void
    {
        $abspath = '/srv/htdocs/wordpress/';
        $parentDir = '/srv/htdocs';

        $localAbspath = $this->fsRoot . $abspath;
        $localParent = $this->fsRoot . $parentDir;
        mkdir($localAbspath, 0755, true);

        // wp-config.php in both locations
        file_put_contents($localParent . '/wp-config.php', '<?php // wp-config from parent');
        file_put_contents($localAbspath . 'wp-config.php', '<?php // wp-config from abspath');
        file_put_contents($localAbspath . 'wp-load.php', '<?php // wp-load');

        $this->writeState([
            'preflight' => [
                'data' => [
                    'database' => [
                        'wp' => [
                            'table_prefix' => 'wp_',
                            'paths_urls' => [
                                'abspath' => $abspath,
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $flattenTo = $this->tempDir . '/flat';
        $client = $this->makeClient();
        $this->loadClientState($client);

        $this->callPrivate($client, 'run_flat_document_root', [
            ['flatten_to' => $flattenTo, 'force' => false],
        ]);

        $wpConfigFlat = $flattenTo . '/wp-config.php';
        $this->assertFileExists($wpConfigFlat);
        $this->assertStringContainsString(
            'wp-config from abspath',
            file_get_contents($wpConfigFlat),
            'ABSPATH wp-config.php should take precedence over parent',
        );
    }

    /**
     * The source has a config in ABSPATH, which WordPress loads, and another
     * in its parent. With the loaded one left out of the pull, the parent's
     * config is not this site's and must not be linked.
     */
    public function testDoesNotLinkTheParentConfigWhenTheSourceLoadsTheOneInAbspath(): void
    {
        $localAbspath = $this->fsRoot . '/srv/htdocs/wordpress/';
        mkdir($localAbspath, 0755, true);
        file_put_contents($this->fsRoot . '/srv/htdocs/wp-config.php', '<?php // another installation');
        file_put_contents($localAbspath . 'wp-load.php', '<?php // wp-load');

        $this->writeState([
            'preflight' => [
                'data' => [
                    'database' => [
                        'wp' => [
                            'table_prefix' => 'wp_',
                            'wp_config_path' => '/srv/htdocs/wordpress/wp-config.php',
                            'paths_urls' => [
                                'abspath' => '/srv/htdocs/wordpress/',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $flattenTo = $this->tempDir . '/flat';
        $client = $this->makeClient();
        $this->loadClientState($client);

        $this->callPrivate($client, 'run_flat_document_root', [
            ['flatten_to' => $flattenTo, 'force' => false],
        ]);

        $this->assertFileExists($flattenTo . '/wp-load.php');
        $this->assertFalse(
            file_exists($flattenTo . '/wp-config.php') || is_link($flattenTo . '/wp-config.php'),
            'The parent directory\'s wp-config.php must not be linked'
        );
    }

    public function testFlattensFilesystemRootAbspath(): void
    {
        mkdir($this->fsRoot . '/wp-admin', 0755, true);
        mkdir($this->fsRoot . '/wp-includes', 0755, true);
        mkdir($this->fsRoot . '/wp-content', 0755, true);
        file_put_contents($this->fsRoot . '/wp-load.php', '<?php // wp-load at root');
        file_put_contents($this->fsRoot . '/wp-content/theme.txt', 'theme');

        $this->writeState([
            'preflight' => [
                'data' => [
                    'database' => [
                        'wp' => [
                            'table_prefix' => 'wp_',
                            'paths_urls' => [
                                'abspath' => '/',
                                'wp_admin_path' => '/wp-admin',
                                'wp_includes_path' => '/wp-includes',
                                'content_dir' => '/wp-content',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $flattenTo = $this->tempDir . '/flat';
        $client = $this->makeClient();
        $this->loadClientState($client);
        $this->callPrivate($client, 'run_flat_document_root', [
            ['flatten_to' => $flattenTo, 'force' => false],
        ]);

        $this->assertLinkedOrCopied($flattenTo . '/wp-load.php');
        $this->assertLinkedOrCopied($flattenTo . '/wp-admin');
        $this->assertLinkedOrCopied($flattenTo . '/wp-includes');
        $this->assertLinkedOrCopied($flattenTo . '/wp-content');
        $this->assertSame('theme', file_get_contents($flattenTo . '/wp-content/theme.txt'));
    }

    public function testASecondRunWithoutForceKeepsItsLinksAndCopies(): void
    {
        $this->writeRootAbspathSite();
        $flattenTo = $this->tempDir . '/flat';

        for ($run = 1; $run <= 2; $run++) {
            $client = $this->makeClient();
            $this->loadClientState($client);
            $this->callPrivate($client, 'run_flat_document_root', [
                ['flatten_to' => $flattenTo, 'force' => false],
            ]);
        }

        $this->assertLinkedOrCopied($flattenTo . '/wp-load.php');
        $this->assertSame('<?php // wp-load at root', file_get_contents($flattenTo . '/wp-load.php'));
    }

    public function testAFileThatDiffersFromItsSourceStopsARunWithoutForce(): void
    {
        $this->writeRootAbspathSite();
        $flattenTo = $this->tempDir . '/flat';
        mkdir($flattenTo, 0755, true);
        file_put_contents($flattenTo . '/wp-load.php', '<?php // edited in the flat layout');

        $client = $this->makeClient();
        $this->loadClientState($client);
        try {
            $this->callPrivate($client, 'run_flat_document_root', [
                ['flatten_to' => $flattenTo, 'force' => false],
            ]);
            $this->fail('A file that differs from its source should stop the run.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('a non-symlink file already exists', $exception->getMessage());
        }
        $this->assertSame('<?php // edited in the flat layout', file_get_contents($flattenTo . '/wp-load.php'));
    }

    // ---- helpers ----

    private function writeRootAbspathSite(): void
    {
        mkdir($this->fsRoot . '/wp-admin', 0755, true);
        mkdir($this->fsRoot . '/wp-includes', 0755, true);
        mkdir($this->fsRoot . '/wp-content', 0755, true);
        file_put_contents($this->fsRoot . '/wp-load.php', '<?php // wp-load at root');
        $this->writeState([
            'preflight' => [
                'data' => [
                    'database' => [
                        'wp' => [
                            'table_prefix' => 'wp_',
                            'paths_urls' => [
                                'abspath' => '/',
                                'wp_admin_path' => '/wp-admin',
                                'wp_includes_path' => '/wp-includes',
                                'content_dir' => '/wp-content',
                            ],
                        ],
                    ],
                ],
            ],
        ]);
    }

    private function writeState(array $state): void
    {
        \write_current_pull_state($this->makeClient(), $state);
    }

    private function makeClient(): \ImportClient
    {
        return new \ImportClient('https://source.example/export.php', $this->stateDir, $this->fsRoot);
    }

    private function loadClientState(\ImportClient $client): void
    {
        $state = $this->callPrivate($client, 'load_state');
        $reflection = new \ReflectionClass($client);
        $property = $reflection->getProperty('state');
        $property->setValue($client, $state);
    }

    private function callPrivate(\ImportClient $client, string $method, array $args = [])
    {
        $reflection = new \ReflectionClass($client);
        $m = $reflection->getMethod($method);
        return $m->invoke($client, ...$args);
    }

    private function recursiveDelete(string $dir): void
    {
        if (!is_dir($dir)) {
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
                $this->recursiveDelete($path);
            }
        }
        rmdir($dir);
    }
}
