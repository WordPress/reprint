<?php

namespace ImportTests;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../packages/reprint-client/bin/reprint-client';

/**
 * --follow-symlinks=<directory> local followed symlinks root: resolving the
 * root, classifying escaping vs in-scope paths, and routing placement.
 */
class FollowedSymlinksRootTest extends TestCase
{
    private $tempDir;
    private $stateDir;
    private $fsRoot;
    private $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir() . '/followed-symlinks-root-' . uniqid();
        $this->stateDir = $this->tempDir . '/state';
        $this->fsRoot = $this->tempDir . '/srv/htdocs';
        mkdir($this->stateDir, 0755, true);
        mkdir($this->fsRoot, 0755, true);
        $this->root = realpath($this->fsRoot);
    }

    protected function tearDown(): void
    {
        $this->rrm($this->tempDir);
        parent::tearDown();
    }

    private function rrm(string $d): void
    {
        if (!is_dir($d)) {
            return;
        }
        foreach (scandir($d) as $i) {
            if ($i === '.' || $i === '..') {
                continue;
            }
            $p = "$d/$i";
            (is_dir($p) && !is_link($p)) ? $this->rrm($p) : unlink($p);
        }
        rmdir($d);
    }

    private function newClient(): \ImportClient
    {
        return new \ImportClient('https://src.example/export.php', $this->stateDir, $this->fsRoot);
    }

    private function newRootClient(): \ImportClient
    {
        return new \ImportClient('https://src.example/export.php', $this->stateDir, '/');
    }

    // ── Resolving the local followed symlinks root (:fs-root: grammar, within-root) ──

    private function resolve(string $raw): string
    {
        $c = $this->newClient();
        return (new \ReflectionClass($c))->getMethod('resolve_local_followed_symlinks_root')->invoke($c, $raw);
    }

    public function testFsRootTokenResolvesUnderRoot(): void
    {
        $this->assertSame($this->root . '/.followed-symlinks-root', $this->resolve(':fs-root:/.followed-symlinks-root'));
    }

    public function testRawAbsoluteWithinRootIsKept(): void
    {
        $this->assertSame($this->root . '/.followed-symlinks-root', $this->resolve($this->root . '/.followed-symlinks-root'));
    }

    public function testFsRootItselfIsAccepted(): void
    {
        // --follow-symlinks=:fs-root: is the identity case (fs-root itself), not an error.
        $this->assertSame($this->root, $this->resolve(':fs-root:'));
    }

    public function testOutsideFsRootIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->resolve('/etc/reprint-bundle');
    }

    public function testRelativeIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->resolve('.followed-symlinks-root');
    }

    // ── "Escaping" classification against the original export scope ──

    private function inScope(array $onlyPrefixes, string $path): bool
    {
        $mapper = new \RemoteToLocalPathMapper(
            $this->root, 'unix',
            $onlyPrefixes,
            [],
            $this->root . '/followed'
        );

        return $mapper->remote_path_to_local_path($path) === $this->root . $path;
    }

    public function testTargetUnderScopeIsInScope(): void
    {
        $this->assertTrue($this->inScope(['/srv/site/wp-content'], '/srv/site/wp-content/plugins/foo'));
    }

    public function testTargetOutsideScopeEscapes(): void
    {
        $this->assertFalse($this->inScope(['/srv/site/wp-content'], '/home/master/shared/foo'));
    }

    // ── Placement routing (local followed symlinks root vs default vs remap) ──

    /**
     * @param string|null $followedSymlinksRootSub Root suffix under fs-root (null = filesystem root).
     * @param array<int,string> $scopePrefixes Original export scope (--include prefixes).
     * @param array<string,string> $remapRules source => absolute target.
     */
    private function placeMapper(?string $followedSymlinksRootSub, array $scopePrefixes, array $remapRules = []): \RemoteToLocalPathMapper
    {
        return new \RemoteToLocalPathMapper(
            $this->root, 'unix',
            $scopePrefixes,
            $remapRules,
            $followedSymlinksRootSub === null
                ? null
                : $this->root . $followedSymlinksRootSub
        );
    }

    public function testEscapingTargetRoutesIntoLocalFollowedSymlinksRoot(): void
    {
        $mapper = $this->placeMapper('/.followed-symlinks-root', ['/var/www/html']);
        $this->assertSame(
            $this->root . '/.followed-symlinks-root/tmp/shared/foo/style.css',
            $mapper->remote_path_to_local_path('/tmp/shared/foo/style.css')
        );
    }

    public function testInScopePathDoesNotUseLocalFollowedSymlinksRoot(): void
    {
        $mapper = $this->placeMapper('/.followed-symlinks-root', ['/var/www/html']);
        $this->assertSame(
            $this->root . '/var/www/html/index.php',
            $mapper->remote_path_to_local_path('/var/www/html/index.php')
        );
    }

    public function testDefaultPlacementWhenNoLocalFollowedSymlinksRoot(): void
    {
        $mapper = $this->placeMapper(null, []);
        $this->assertSame(
            $this->root . '/tmp/shared/foo/style.css',
            $mapper->remote_path_to_local_path('/tmp/shared/foo/style.css')
        );
    }

    public function testFilesystemRootPlacementKeepsOneLeadingSlash(): void
    {
        $mapper = new \RemoteToLocalPathMapper('/', 'unix', []);
        $this->assertSame(
            '/tmp/shared/foo/style.css',
            $mapper->remote_path_to_local_path('/tmp/shared/foo/style.css')
        );

        $mapper = new \RemoteToLocalPathMapper('/', 'unix', ['/var/www/html'], [], '/');
        $this->assertSame(
            '/tmp/shared/foo/style.css',
            $mapper->remote_path_to_local_path('/tmp/shared/foo/style.css')
        );
    }

    // Regression: an escaping root (/shared) that is an ANCESTOR of the scope
    // (/shared/wp-content) must not move the in-scope subtree.
    public function testAncestorEscapingRootLeavesInScopeContentInPlace(): void
    {
        $mapper = $this->placeMapper('/.followed-symlinks-root', ['/shared/wp-content']);
        $this->assertSame(
            $this->root . '/shared/wp-content/plugins/foo.php',
            $mapper->remote_path_to_local_path('/shared/wp-content/plugins/foo.php'),
            'in-scope content must not use the local followed symlinks root'
        );
        $this->assertSame(
            $this->root . '/.followed-symlinks-root/shared/other/bar.php',
            $mapper->remote_path_to_local_path('/shared/other/bar.php'),
            'genuinely escaping content uses the local followed symlinks root'
        );
    }

    // Regression: an explicit --remap rule wins over followed-symlink placement, so file placement
    // and the symlink repoint (which share this seam) agree — no dangling link.
    public function testRemapWinsOverBundle(): void
    {
        $mapper = $this->placeMapper('/.followed-symlinks-root', ['/var/www/html'], ['/escaped' => $this->root . '/x']);
        $this->assertSame(
            $this->root . '/x/foo',
            $mapper->remote_path_to_local_path('/escaped/foo'),
            'remap target wins; the path does not use the local followed symlinks root'
        );
    }

    // ── Local followed symlinks root fingerprint guard ──

    private function assertGuard(\ImportClient $c, ?string $localFollowedSymlinksRoot, ?string $persistedFingerprint): void
    {
        $rc = new \ReflectionClass($c);
        $rc->getProperty('local_followed_symlinks_root')->setValue($c, $localFollowedSymlinksRoot);
        $rc->getProperty('state')->getValue($c)->local_followed_symlinks_root_fingerprint = $persistedFingerprint;
        $rc->getMethod('assert_local_followed_symlinks_root_unchanged')->invoke($c);
    }

    public function testGuardRejectsChangedLocalFollowedSymlinksRoot(): void
    {
        $c = $this->newClient();
        $this->expectException(\RuntimeException::class);
        $this->assertGuard($c, $this->root . '/.bundle-a', hash('sha256', $this->root . '/.bundle-b'));
    }

    public function testGuardAllowsUnchangedLocalFollowedSymlinksRoot(): void
    {
        $c = $this->newClient();
        $this->assertGuard($c, $this->root . '/.bundle-a', hash('sha256', $this->root . '/.bundle-a'));
        $this->addToAssertionCount(1); // no exception == pass
    }

    public function testGuardRejectsDroppingTheLocalFollowedSymlinksRoot(): void
    {
        // A flag-less run after a pull with a local followed symlinks root must error, not silently revert
        // to default placement.
        $c = $this->newClient();
        $this->expectException(\RuntimeException::class);
        $this->assertGuard($c, null, hash('sha256', $this->root . '/.bundle-a'));
    }

    public function testGuardTreatsBareFollowAndFsRootAsEquivalent(): void
    {
        // Bare --follow-symlinks (no explicit root) and --follow-symlinks=:fs-root:
        // fingerprint identically — both place at fs-root.
        $c = $this->newClient();
        $this->assertGuard($c, null, hash('sha256', $this->root));
        $this->assertGuard($c, $this->root, hash('sha256', $this->root));
        $this->addToAssertionCount(1); // no exception == pass
    }

    public function testDefaultFollowedSymlinksRootFingerprintKeepsFilesystemRoot(): void
    {
        $client = $this->newRootClient();
        $fingerprint = (new \ReflectionClass($client))
            ->getMethod('local_followed_symlinks_root_fingerprint')
            ->invoke($client);

        $this->assertSame(hash('sha256', '/'), $fingerprint);
    }

    // ── Repoint routes via remap even when the target is spelled within fs-root ──
    // Overlap case: source docroot == target --fs-root, so an absolute symlink
    // target falls inside fs-root; a non-identity --remap relocates its content.
    // The repoint must follow the content to the remapped location, not keep the
    // verbatim within-fs-root path (which would dangle).
    public function testWithinFsRootTargetRepointsToRemappedLocation(): void
    {
        $c = $this->newClient();
        $rc = new \ReflectionClass($c);
        $rc->getProperty('resolved_path_mappings')->setValue($c, [$this->root . '/wp-content' => $this->root . '/custom']);
        $rc->getProperty('follow_symlinks')->setValue($c, true);
        $target = $this->root . '/wp-content/themes/x'; // realpath-clean, so it is its own cache key
        // Pretend the target subtree was followed + indexed.
        $rc->getProperty('next_remote_index_prefix_cache')->setValue($c, [$target => true]);

        $result = $rc->getMethod('rewrite_symlink_target_for_local_filesystem')->invoke(
            $c,
            '/src/wp-content/plugins/p/link',            // source symlink path
            $this->root . '/wp-content/plugins/p/link',  // local path
            $target                                       // absolute, inside fs-root
        );

        $this->assertNotSame($target, $result, 'must not keep the verbatim within-fs-root target');
        $this->assertStringStartsWith('..', $result, 'repoint is a relative path climbing out of plugins/p');
        $this->assertStringContainsString('custom/themes/x', $result,
            'repoint follows the content to the remapped custom/ location, not the pre-remap wp-content');
    }

    // ── Intermediate symlinks are repointed through the placement seam ──

    public function testWindowsAbsoluteLinkTargetsFollowTheirDownloadedFiles(): void
    {
        foreach (['D:/shared', '\\\\SERVER\\SHARE/shared'] as $target) {
            $client = $this->newClient();
            $reflection = new \ReflectionClass($client);
            $reflection->getMethod('get_state')->invoke($client)->set_preflight_record([
                'data' => ['path_format' => 'windows'],
            ]);
            $reflection->getProperty('follow_symlinks')->setValue($client, true);
            $reflection->getProperty('next_remote_index_prefix_cache')->setValue($client, [$target => true]);
            $result = $reflection->getMethod('rewrite_symlink_target_for_local_filesystem')->invoke(
                $client,
                'D:/site/link',
                $this->root . '/D:/site/link',
                $target
            );
            $expected = $target === 'D:/shared' ? '../shared' : '../../UNC/SERVER/SHARE/shared';
            $this->assertSame($expected, $result);
        }
    }

    /**
     * A Windows source's relative link leaving a remapped directory reaches the
     * unmapped target even when that target was not downloaded.
     */
    public function testWindowsRelativeLinkLeavingARemapReachesTheUnmappedTarget(): void
    {
        $client = $this->newClient();
        $reflection = new \ReflectionClass($client);
        $reflection->getMethod('get_state')->invoke($client)->set_preflight_record([
            'data' => ['path_format' => 'windows'],
        ]);
        $reflection->getProperty('resolved_path_mappings')->setValue($client, ['D:/site/wp-content' => $this->root . '/wp-content']);
        $reflection->getProperty('follow_symlinks')->setValue($client, true);
        $reflection->getProperty('next_remote_index_prefix_cache')->setValue($client, ['D:/wordpress/plugins/akismet' => false]);
        $result = $reflection->getMethod('rewrite_symlink_target_for_local_filesystem')->invoke(
            $client,
            'D:/site/wp-content/plugins/akismet',
            $this->root . '/wp-content/plugins/akismet',
            '..\\..\\..\\wordpress\\plugins\\akismet'
        );
        $this->assertSame('../../D:/wordpress/plugins/akismet', $result);
    }

    public function testIntermediateSymlinkRepointsIntoLocalFollowedSymlinksRoot(): void
    {
        // In-scope intermediate link whose relative target resolves to an
        // escaping location: the raw target would dangle at fs-root/opt/data;
        // it must be repointed to the local followed symlinks root.
        $c = $this->newClient();
        $rc = new \ReflectionClass($c);
        $rc->getProperty('local_followed_symlinks_root')->setValue($c, $this->root . '/.followed-symlinks-root');
        $rc->getProperty('pull_only_files_with_path_prefixes')->setValue($c, ['/src/wp-content']);
        $rc->getProperty('follow_symlinks')->setValue($c, true);
        $rc->getProperty('next_remote_index_prefix_cache')->setValue($c, ['/opt/data' => true]);

        $entry = json_encode([
            'path' => base64_encode('/src/wp-content/data'),
            'target' => base64_encode('../../../opt/data'),
            'type' => 'link',
            'intermediate' => true,
        ]);
        file_put_contents($c->pull_state_directory . '/remote-index.next.jsonl', $entry . "\n");

        $rc->getMethod('recreate_intermediate_symlinks')->invoke($c);

        $link = $this->root . '/src/wp-content/data';
        $this->assertTrue(is_link($link), 'intermediate link is created');
        $this->assertStringContainsString('.followed-symlinks-root/opt/data', readlink($link),
            'target is repointed to the local followed symlinks root, not the raw source spelling');
    }
}
