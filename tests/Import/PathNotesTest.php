<?php

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Existing importer test namespace.
// phpcs:disable Generic.Classes.OpeningBraceSameLine.BraceOnNewLine -- Match the existing importer test class style.

namespace ImportTests;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../packages/reprint-client/bin/reprint-client';

final class PathNotesTest extends TestCase
{
    private string $root;
    private string $pathNotesFile;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/path-notes-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0700, true);
        $this->pathNotesFile = $this->root . '/path-notes.jsonl';
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->root);
    }

    public function testMissingFileHasNoNotes(): void
    {
        $this->assertSame([], $this->readAllNotes($this->pathNotesFile));
    }

    public function testNoteLineUsesBase64PathsAndOmitsAnUnknownLinkValue(): void
    {
        $this->assertSame(
            '{"local_relative_path_b64":"' . base64_encode('wp-content/mu-plugins/wpcomsh')
            . '","remote_absolute_path_b64":"' . base64_encode('/srv/htdocs/wp-content/mu-plugins/wpcomsh')
            . '","remote_type":"dir","stored_as":"skipped-host-plugin"}',
            json_encode(
                \PathNotes::encode($this->note('wp-content/mu-plugins/wpcomsh', 'dir')),
                JSON_UNESCAPED_SLASHES
            )
        );
        $linkNote = $this->note('wp-content/plugins/akismet', 'link', '/wordpress/plugins/akismet/latest');
        $this->assertSame(
            base64_encode('/wordpress/plugins/akismet/latest'),
            \PathNotes::encode($linkNote)['remote_link_value_b64']
        );
        $this->assertSame($linkNote, \PathNotes::decode(\PathNotes::encode($linkNote)));
    }

    /** @dataProvider invalidNotes */
    public function testInvalidNoteIsRejected(array $pathNote, string $expectedMessage): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);
        \PathNotes::encode($pathNote);
    }

    /** @return array<string,array{array<string,mixed>,string}> */
    public static function invalidNotes(): array
    {
        $note = [
            'local_relative_path' => 'wp-content/plugins/host',
            'remote_absolute_path' => '/srv/wp-content/plugins/host',
            'remote_type' => 'dir',
            'remote_link_value' => null,
            'stored_as' => 'skipped-host-plugin',
        ];
        return [
            'empty local relative path' => [['local_relative_path' => ''] + $note, 'non-empty local relative path'],
            'unknown remote type' => [['remote_type' => 'other'] + $note, 'remote type "other"'],
            'link value on a directory' => [['remote_link_value' => '../host'] + $note, 'remote link value'],
            'unknown stored_as' => [['stored_as' => 'flattened-later'] + $note, 'stored_as "flattened-later"'],
        ];
    }

    public function testMergeKeepsNotesSortedAndReplacesANoteAtTheSamePath(): void
    {
        $this->writeNotes($this->pathNotesFile, [
            $this->note('a/host', 'dir'),
            $this->note('c/host', 'dir'),
        ]);
        $updatesFile = $this->root . '/updates.jsonl';
        $this->writeNotes($updatesFile, [
            $this->note('b/host.php', 'file'),
            $this->note('c/host', 'link', '../shared/host'),
            $this->note('d/host', 'dir'),
        ]);

        \PathNotes::merge_sorted_updates($this->pathNotesFile, $updatesFile);

        $this->assertSame(
            [
                $this->note('a/host', 'dir'),
                $this->note('b/host.php', 'file'),
                $this->note('c/host', 'link', '../shared/host'),
                $this->note('d/host', 'dir'),
            ],
            $this->readAllNotes($this->pathNotesFile)
        );
        $this->assertFileDoesNotExist($this->pathNotesFile . '.next');
    }

    /**
     * The local index compares raw path bytes, so `plugins-old/host` precedes
     * `plugins/host`: `-` (0x2D) sorts before `/` (0x2F).
     */
    public function testMergeSortsLikeTheLocalIndexByRawPathBytes(): void
    {
        $updatesFile = $this->root . '/updates.jsonl';
        $this->writeNotes($updatesFile, [
            $this->note('plugins-old/host', 'dir'),
            $this->note('plugins/host', 'dir'),
        ]);

        \PathNotes::merge_sorted_updates($this->pathNotesFile, $updatesFile);

        $this->assertSame(
            ['plugins-old/host', 'plugins/host'],
            array_column($this->readAllNotes($this->pathNotesFile), 'local_relative_path')
        );
    }

    /**
     * A newer client may write a note kind this client does not know. The
     * merge keeps such a line byte for byte, so this client's pull and abort
     * still work; only next_note(), which acts on the kind, rejects it.
     */
    public function testMergeCopiesNoteKindsThisClientDoesNotKnowUnchanged(): void
    {
        $unknownNoteLine = '{"local_relative_path_b64":"' . base64_encode('b/host')
            . '","remote_absolute_path_b64":"' . base64_encode('/srv/htdocs/b/host')
            . '","remote_type":"socket","stored_as":"flattened-later","copied_from_b64":"' . base64_encode('/elsewhere') . '"}';
        file_put_contents($this->pathNotesFile, $unknownNoteLine . "\n");
        $updatesFile = $this->root . '/updates.jsonl';
        $this->writeNotes($updatesFile, [$this->note('a/host', 'dir'), $this->note('c/host', 'dir')]);

        \PathNotes::merge_sorted_updates($this->pathNotesFile, $updatesFile);

        $mergedLines = file($this->pathNotesFile, FILE_IGNORE_NEW_LINES);
        $this->assertIsArray($mergedLines);
        $this->assertSame($unknownNoteLine, $mergedLines[1]);
        $this->assertCount(3, $mergedLines);
        $pathNotesReader = new \PathNotesReader($this->pathNotesFile);
        try {
            $pathNotesReader->open();
            $this->assertSame($this->note('a/host', 'dir'), $pathNotesReader->next_note());
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('remote type "socket"');
            $pathNotesReader->next_note();
        } finally {
            $pathNotesReader->close();
        }
    }

    public function testMergeRejectsANoteLineWithoutALocalRelativePath(): void
    {
        file_put_contents($this->pathNotesFile, '{"remote_absolute_path_b64":"' . base64_encode('/srv/host') . '","stored_as":"future"}' . "\n");
        $updatesFile = $this->root . '/updates.jsonl';
        $this->writeNotes($updatesFile, [$this->note('a/host', 'dir')]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('local_relative_path_b64 must be non-empty base64');
        \PathNotes::merge_sorted_updates($this->pathNotesFile, $updatesFile);
    }

    public function testReaderRejectsAnUnsortedFile(): void
    {
        $this->writeNotes($this->pathNotesFile, [
            $this->note('b/host', 'dir'),
            $this->note('a/host', 'dir'),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('is not sorted by local relative path: "a/host" follows "b/host"');
        $this->readAllNotes($this->pathNotesFile);
    }

    /**
     * The reader decodes one line per call: a damaged line later in the file
     * does not stop the notes before it from being read.
     */
    public function testReaderDecodesOneLineAtATime(): void
    {
        $this->writeNotes($this->pathNotesFile, [$this->note('a/host', 'dir')]);
        file_put_contents($this->pathNotesFile, "not json\n", FILE_APPEND);
        $pathNotesReader = new \PathNotesReader($this->pathNotesFile);
        try {
            $pathNotesReader->open();
            $this->assertSame($this->note('a/host', 'dir'), $pathNotesReader->next_note());
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('not a JSON object');
            $pathNotesReader->next_note();
        } finally {
            $pathNotesReader->close();
        }
    }

    /**
     * Reading and merging tens of thousands of notes keeps memory to a few
     * notes, far below the size of either file.
     */
    public function testReaderAndMergeStreamLargeFiles(): void
    {
        $noteCount = 40000;
        $handle = fopen($this->pathNotesFile, 'wb');
        $this->assertIsResource($handle);
        for ($index = 0; $index < $noteCount; ++$index) {
            fwrite($handle, json_encode(\PathNotes::encode($this->note(sprintf('plugins/%06d/host', $index), 'dir')), JSON_UNESCAPED_SLASHES) . "\n");
        }
        fclose($handle);
        $updatesFile = $this->root . '/updates.jsonl';
        $this->writeNotes($updatesFile, [$this->note('plugins/020000/host', 'link', '../shared/host')]);
        $this->assertGreaterThan(4 * 1024 * 1024, filesize($this->pathNotesFile));

        $baselineMemory = memory_get_usage();
        \PathNotes::merge_sorted_updates($this->pathNotesFile, $updatesFile);
        $pathNotesReader = new \PathNotesReader($this->pathNotesFile);
        $notesRead = 0;
        $highestMemory = memory_get_usage();
        $replacedNote = null;
        try {
            $pathNotesReader->open();
            for ($pathNote = $pathNotesReader->next_note(); $pathNote !== null; $pathNote = $pathNotesReader->next_note()) {
                if ($pathNote['local_relative_path'] === 'plugins/020000/host') {
                    $replacedNote = $pathNote;
                }
                ++$notesRead;
                $highestMemory = max($highestMemory, memory_get_usage());
            }
        } finally {
            $pathNotesReader->close();
        }

        $this->assertSame($noteCount, $notesRead);
        $this->assertSame($this->note('plugins/020000/host', 'link', '../shared/host'), $replacedNote);
        $this->assertLessThan(256 * 1024, $highestMemory - $baselineMemory);
    }

    /** @return array<string,string|null> */
    private function note(string $localRelativePath, string $remoteType, ?string $remoteLinkValue = null): array
    {
        return [
            'local_relative_path' => $localRelativePath,
            'remote_absolute_path' => '/srv/htdocs/' . $localRelativePath,
            'remote_type' => $remoteType,
            'remote_link_value' => $remoteLinkValue,
            'stored_as' => \PathNotes::STORED_AS_SKIPPED_HOST_PLUGIN,
        ];
    }

    /** @param list<array<string,string|null>> $pathNotes */
    private function writeNotes(string $file, array $pathNotes): void
    {
        $lines = '';
        foreach ($pathNotes as $pathNote) {
            $lines .= json_encode(\PathNotes::encode($pathNote), JSON_UNESCAPED_SLASHES) . "\n";
        }
        file_put_contents($file, $lines);
    }

    /** @return list<array<string,string|null>> */
    private function readAllNotes(string $file): array
    {
        $pathNotesReader = new \PathNotesReader($file);
        $pathNotes = [];
        try {
            $pathNotesReader->open();
            for ($pathNote = $pathNotesReader->next_note(); $pathNote !== null; $pathNote = $pathNotesReader->next_note()) {
                $pathNotes[] = $pathNote;
            }
        } finally {
            $pathNotesReader->close();
        }
        return $pathNotes;
    }
}
