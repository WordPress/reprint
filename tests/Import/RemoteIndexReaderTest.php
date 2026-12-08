<?php

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Existing importer test namespace.
// phpcs:disable Generic.Classes.OpeningBraceSameLine.BraceOnNewLine -- Match the existing importer test class style.

namespace ImportTests;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../packages/reprint-client/bin/reprint-client';

final class RemoteIndexReaderTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir()
            . '/remote-index-reader-'
            . bin2hex(random_bytes(6));
        mkdir($this->root, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (scandir($this->root) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                unlink($this->root . '/' . $entry);
            }
        }
        rmdir($this->root);
    }

    public function testSequentialReadReturnsDecodedEntriesAndSkipsBlankLines(): void
    {
        $remoteIndexPath = $this->root . '/remote-index.jsonl';
        file_put_contents(
            $remoteIndexPath,
            $this->indexLine('/site/first.txt', 10, 5, 'file')
                . "\n\n"
                . $this->indexLine('/site/second', 20, 0, 'dir')
                . "\n"
        );

        $reader = new \RemoteIndexReader($remoteIndexPath, 'unix');
        $reader->open();

        $this->assertSame(
            [
                'path' => '/site/first.txt',
                'ctime' => 10,
                'size' => 5,
                'type' => 'file',
            ],
            $reader->next_entry()
        );
        $this->assertSame(
            [
                'path' => '/site/second',
                'ctime' => 20,
                'size' => 0,
                'type' => 'dir',
            ],
            $reader->next_entry()
        );
        $this->assertNull($reader->next_entry());
        $reader->close();
    }

    public function testMissingFileIsAnEmptyReaderAtByteOffsetZero(): void
    {
        $reader = new \RemoteIndexReader($this->root . '/missing.jsonl', 'unix');
        $reader->open();

        $this->assertNull($reader->next_entry());
        $this->assertSame(0, $reader->byte_offset());

        $reader->close();
        $reader->close();
    }

    public function testByteOffsetResumeRepeatsAndSkipsNoEntries(): void
    {
        $remoteIndexPath = $this->root . '/remote-index.jsonl';
        file_put_contents(
            $remoteIndexPath,
            $this->indexLine('/site/first.txt', 10, 5, 'file') . "\n"
                . $this->indexLine('/site/second.txt', 20, 6, 'file') . "\n"
                . $this->indexLine('/site/third.txt', 30, 7, 'file') . "\n"
        );

        $firstReader = new \RemoteIndexReader($remoteIndexPath, 'unix');
        $firstReader->open();
        $firstEntry = $firstReader->next_entry();
        $secondEntry = $firstReader->next_entry();
        $byteOffset = $firstReader->byte_offset();
        $firstReader->close();

        $resumedReader = new \RemoteIndexReader($remoteIndexPath, 'unix');
        $resumedReader->open();
        $resumedReader->seek_to_byte_offset($byteOffset);
        $thirdEntry = $resumedReader->next_entry();
        $this->assertNull($resumedReader->next_entry());
        $resumedReader->close();

        $this->assertSame(
            ['/site/first.txt', '/site/second.txt', '/site/third.txt'],
            [
                $firstEntry['path'] ?? null,
                $secondEntry['path'] ?? null,
                $thirdEntry['path'] ?? null,
            ]
        );
    }

    public function testInvalidLineIsConsumedBeforeTheException(): void
    {
        $remoteIndexPath = $this->root . '/remote-index.jsonl';
        file_put_contents(
            $remoteIndexPath,
            "not-json\n"
                . $this->indexLine('/site/valid.txt', 10, 5, 'file')
                . "\n"
        );

        $reader = new \RemoteIndexReader($remoteIndexPath, 'unix');
        $reader->open();
        try {
            $reader->next_entry();
            $this->fail('Expected the invalid index line to throw.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Invalid index line format', $exception->getMessage());
        }

        $this->assertSame(
            '/site/valid.txt',
            $reader->next_entry()['path'] ?? null
        );
        $reader->close();
    }

    public function testLineDecoderRejectsABlankRecord(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid index line format');

        \RemoteIndexReader::decode_index_line("\n", 'unix');
    }

    /** Readers validate with source rules but preserve the bytes that set index order. */
    public function testIndexValidationUsesSourceFormatWithoutChangingSortBytes(): void
    {
        foreach (['unix', 'windows'] as $path_format) {
            $path = '//server/share/photos';
            $entry = \RemoteIndexReader::decode_index_line($this->indexLine($path, 1, 2, 'file'), $path_format);
            $this->assertSame($path, $entry['path']);
        }
        $path = 'D:\\photos';
        $line = $this->indexLine($path, 1, 2, 'file');
        $this->assertSame($path, \RemoteIndexReader::decode_index_line($line, 'windows')['path']);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must be an absolute path');
        \RemoteIndexReader::decode_index_line($line, 'unix');
    }

    /** A link entry decodes its source value; an entry written before link values were saved has none. */
    public function testLinkValueIsDecodedWhenPresentAndUnknownWhenAbsent(): void
    {
        $value = "../../wordpress/plugins/akismet/latest\xff";
        $line = json_encode([
            'path' => base64_encode('/srv/htdocs/wp-content/plugins/akismet'),
            'ctime' => 10,
            'size' => 38,
            'type' => 'link',
            'link_value_b64' => base64_encode($value),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $this->assertSame(
            [
                'path' => '/srv/htdocs/wp-content/plugins/akismet',
                'ctime' => 10,
                'size' => 38,
                'type' => 'link',
                'link_value' => $value,
            ],
            \RemoteIndexReader::decode_index_line($line, 'unix')
        );

        $old_format_entry = \RemoteIndexReader::decode_index_line(
            $this->indexLine('/srv/htdocs/wp-content/plugins/akismet', 10, 38, 'link'),
            'unix'
        );
        $this->assertSame('link', $old_format_entry['type']);
        $this->assertArrayNotHasKey('link_value', $old_format_entry);
    }

    public function testCorruptLinkValueIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid index link value for /site/link');

        \RemoteIndexReader::decode_index_line(
            '{"path":"' . base64_encode('/site/link') . '","ctime":1,"size":1,"type":"link","link_value_b64":"not base64!"}',
            'unix'
        );
    }

    /**
     * The next remote index has no link values. A remote index entry which
     * records one is still unchanged when type, size, and ctime match, so the
     * field never schedules a download by itself.
     */
    public function testLinkValueDoesNotMakeAnUnchangedLinkDiffer(): void
    {
        $remote_index_path = $this->root . '/remote-index.jsonl';
        $next_remote_index_path = $this->root . '/remote-index.next.jsonl';
        file_put_contents($remote_index_path, json_encode([
            'path' => base64_encode('/site/link'),
            'ctime' => 10,
            'size' => 6,
            'type' => 'link',
            'link_value_b64' => base64_encode('target'),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        file_put_contents($next_remote_index_path, json_encode([
            'path' => base64_encode('/site/link'),
            'ctime' => 10,
            'size' => 6,
            'type' => 'link',
            'target' => base64_encode('/site/target'),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

        $index_diff = \FileIndexDiffProcessor::create(
            $remote_index_path,
            $next_remote_index_path,
            static fn(string $line): array => \RemoteIndexReader::decode_index_line($line, 'unix')
        );
        try {
            $this->assertTrue($index_diff->next_path());
            $this->assertSame('/site/link', $index_diff->get_path());
            $this->assertSame('unchanged', $index_diff->get_path_transition());
            $this->assertFalse($index_diff->next_path());
        } finally {
            $index_diff->close();
        }
    }

    private function indexLine(
        string $path,
        int $ctime,
        int $size,
        string $type
    ): string {
        return json_encode([
            'path' => base64_encode($path),
            'ctime' => $ctime,
            'size' => $size,
            'type' => $type,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
