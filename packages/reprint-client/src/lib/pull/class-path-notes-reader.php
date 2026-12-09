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
 * A missing file has no notes. Blank lines are skipped. A local relative path
 * that does not sort after the preceding one throws: the file is written only
 * by PathNotes::merge_sorted_updates(), so it means the file is damaged and a
 * reader must not guess. next_note() also rejects a note kind this client
 * does not know; next_note_line() checks only the paths, for the merge.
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
     * Reads and decodes the next note, checking every field.
     *
     * Use this when acting on a note's kind. A note kind this client does not
     * know throws, so a reader never acts on a note it cannot interpret.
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
        $path_note_line = $this->next_note_line();
        return $path_note_line === null ? null : PathNotes::decode($path_note_line['fields']);
    }

    /**
     * Reads the next note line, checking only its paths and their order.
     *
     * The merge copies notes it does not interpret. A note kind added by a
     * newer client therefore passes through an older client's pull and abort
     * unchanged instead of stopping them.
     *
     * @return array|null {
     *     Note line, or null at the end of the file or for a missing file.
     *
     *     @type string $local_relative_path Decoded local relative path.
     *     @type array  $fields              Decoded JSON fields of the line.
     *     @type string $json_line           The line without its newline.
     * }
     * @throws RuntimeException When a line is not a JSON object, a path field
     *                          is not non-empty base64, or the local relative
     *                          path does not sort after the preceding one.
     */
    public function next_note_line(): ?array
    {
        if (!is_resource($this->path_notes_handle)) {
            return null;
        }
        while (true) {
            $path_note_json_line = fgets($this->path_notes_handle);
            if ($path_note_json_line === false) {
                return null;
            }
            $path_note_json_line = rtrim($path_note_json_line, "\r\n");
            if (trim($path_note_json_line) === '') {
                continue;
            }
            $path_note_fields = json_decode($path_note_json_line, true);
            if (!is_array($path_note_fields)) {
                throw new RuntimeException("Invalid path note line in {$this->path_notes_file}: not a JSON object.");
            }
            $local_relative_path = PathNotes::decode_path_field($path_note_fields, 'local_relative_path_b64');
            PathNotes::decode_path_field($path_note_fields, 'remote_absolute_path_b64');
            if (
                $this->preceding_local_relative_path !== null
                && strcmp($this->preceding_local_relative_path, $local_relative_path) >= 0
            ) {
                throw new RuntimeException(
                    "The path notes file {$this->path_notes_file} is not sorted by local relative path: "
                    . json_encode($local_relative_path, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
                    . ' follows '
                    . json_encode($this->preceding_local_relative_path, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
                    . '.'
                );
            }
            $this->preceding_local_relative_path = $local_relative_path;
            return [
                'local_relative_path' => $local_relative_path,
                'fields' => $path_note_fields,
                'json_line' => $path_note_json_line,
            ];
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
