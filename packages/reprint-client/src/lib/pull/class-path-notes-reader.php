<?php

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Path note failures are CLI filesystem paths and values, never HTML output.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- Importer classes use unprefixed domain names.
// phpcs:disable Generic.Classes.OpeningBraceSameLine.BraceOnNewLine -- Importer classes place braces on the following line.

/**
 * Reads `pull/path-notes.jsonl` one note at a time in local relative path order.
 *
 * The reader keeps one open handle and the preceding local relative path, so
 * a caller can walk the notes beside the local index in a single pass without
 * loading either file. PathNotes documents the line format.
 *
 *     $path_notes_reader = new PathNotesReader($path_notes_file);
 *     try {
 *         $path_notes_reader->open();
 *         while (($path_note = $path_notes_reader->next_note()) !== null) {
 *             // $path_note['local_relative_path'] grows with every call.
 *         }
 *     } finally {
 *         $path_notes_reader->close();
 *     }
 *
 * A missing file has no notes. Blank lines are skipped. A line that is not a
 * valid note, or a local relative path that does not sort after the preceding
 * one, throws: the file is written only by PathNotes::merge_sorted_updates(),
 * so either means the file is damaged and a reader must not guess.
 */
final class PathNotesReader
{
    /** @var string Path notes file read by this object. */
    private string $path_notes_file;

    /** @var resource|null Open file handle, or null before open() and for a missing file. */
    private $path_notes_handle = null;

    /** @var string|null Local relative path of the note returned last. */
    private ?string $preceding_local_relative_path = null;

    /**
     * Configures the file path without opening it.
     *
     * @param string $path_notes_file Path to a path notes JSONL file.
     */
    public function __construct(string $path_notes_file)
    {
        $this->path_notes_file = $path_notes_file;
    }

    /**
     * Opens the file, treating a missing file as one without notes.
     *
     * A repeated call keeps the current handle and position.
     *
     * @throws RuntimeException When the file exists but cannot be opened.
     */
    public function open(): void
    {
        if (is_resource($this->path_notes_handle) || !file_exists($this->path_notes_file)) {
            return;
        }
        $path_notes_handle = fopen($this->path_notes_file, 'rb');
        if (!is_resource($path_notes_handle)) {
            throw new RuntimeException("Failed to open the path notes file: {$this->path_notes_file}.");
        }
        $this->path_notes_handle = $path_notes_handle;
    }

    /**
     * Reads and decodes the next note.
     *
     * @return array|null {
     *     Decoded note, or null at the end of the file or for a missing file.
     *
     *     @type string      $local_relative_path  Local path the note is about.
     *     @type string      $remote_absolute_path Source path it stands for.
     *     @type string      $remote_type          `file`, `dir`, or `link` on the source.
     *     @type string|null $remote_link_value    Source link value, or null.
     *     @type string      $stored_as            How files-pull stored the path.
     * }
     * @throws RuntimeException When a line is not a valid note or its local
     *                          relative path does not sort after the preceding one.
     */
    public function next_note(): ?array
    {
        if (!is_resource($this->path_notes_handle)) {
            return null;
        }
        while (true) {
            $path_note_json_line = fgets($this->path_notes_handle);
            if ($path_note_json_line === false) {
                return null;
            }
            if (trim($path_note_json_line) === '') {
                continue;
            }
            $path_note_fields = json_decode($path_note_json_line, true);
            if (!is_array($path_note_fields)) {
                throw new RuntimeException("Invalid path note line in {$this->path_notes_file}: not a JSON object.");
            }
            $path_note = PathNotes::decode($path_note_fields);
            if (
                $this->preceding_local_relative_path !== null
                && strcmp($this->preceding_local_relative_path, $path_note['local_relative_path']) >= 0
            ) {
                throw new RuntimeException(
                    "The path notes file {$this->path_notes_file} is not sorted by local relative path: "
                    . json_encode($path_note['local_relative_path'], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
                    . ' follows '
                    . json_encode($this->preceding_local_relative_path, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
                    . '.'
                );
            }
            $this->preceding_local_relative_path = $path_note['local_relative_path'];
            return $path_note;
        }
    }

    /**
     * Idempotently closes the open handle.
     */
    public function close(): void
    {
        if (is_resource($this->path_notes_handle)) {
            fclose($this->path_notes_handle);
        }
        $this->path_notes_handle = null;
    }
}
