<?php

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Path note failures are CLI filesystem paths and values, never HTML output.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- Importer classes use unprefixed domain names.
// phpcs:disable Generic.Classes.OpeningBraceSameLine.BraceOnNewLine -- Importer classes place braces on the following line.

/**
 * Encodes, decodes, and merges the lines of `pull/path-notes.jsonl`.
 *
 * The path notes file lists each local path that files-pull stored
 * differently from the source or did not download. A local path without a
 * note is stored as the source has it, through the resolved path mapping.
 * The file is sorted by local relative path bytes, like the local index, so a
 * reader can walk both in one pass.
 *
 * For example, an excluding files-pull leaves out the source's
 * `/srv/htdocs/wp-content/mu-plugins/wpcomsh` directory, which the pull
 * mapping places at `srv/htdocs/wp-content/mu-plugins/wpcomsh` below the
 * filesystem root. Its note is one line (shown on several lines here):
 *
 *     {
 *         "local_relative_path_b64": "c3J2L2h0ZG9jcy93cC1jb250ZW50L211LXBsdWdpbnMvd3Bjb21zaA==",
 *         "remote_absolute_path_b64": "L3Nydi9odGRvY3Mvd3AtY29udGVudC9tdS1wbHVnaW5zL3dwY29tc2g=",
 *         "remote_type": "dir",
 *         "stored_as": "skipped-host-plugin"
 *     }
 *
 * `remote_link_value_b64` appears only when `remote_type` is `link` and the
 * pull knows the source's link value.
 *
 * Files-pull writes notes through the pull index WAL. Applying a WAL batch
 * merges its notes into this file with merge_sorted_updates(), after the
 * remote and local indexes.
 */
final class PathNotes
{
    /** Not downloaded because the files-pull excluded host plugins. */
    public const STORED_AS_SKIPPED_HOST_PLUGIN = 'skipped-host-plugin';

    /** @var list<string> Every `stored_as` value this client writes and reads. */
    private const STORED_AS_VALUES = [
        self::STORED_AS_SKIPPED_HOST_PLUGIN,
    ];

    /** @var list<string> Source path types a note may describe. */
    private const REMOTE_TYPES = ['file', 'dir', 'link'];

    /**
     * Validates one note and returns its JSON fields in file order.
     *
     * @param array $path_note {
     *     Decoded note.
     *
     *     @type string      $local_relative_path  Local path the note is about.
     *     @type string      $remote_absolute_path Source path it stands for.
     *     @type string      $remote_type          `file`, `dir`, or `link` on the source.
     *     @type string|null $remote_link_value    Source link value, or null when
     *                                             unknown or not a link.
     *     @type string      $stored_as            How files-pull stored the path.
     * }
     * @return array {
     *     JSON fields of one note line.
     *
     *     @type string $local_relative_path_b64  Base64 local relative path.
     *     @type string $remote_absolute_path_b64 Base64 remote absolute path.
     *     @type string $remote_type              `file`, `dir`, or `link`.
     *     @type string $remote_link_value_b64    Base64 source link value. Present
     *                                            only for a link with a known value.
     *     @type string $stored_as                How files-pull stored the path.
     * }
     * @throws InvalidArgumentException When a field is empty or not one of the
     *                                  allowed values.
     */
    public static function encode(array $path_note): array
    {
        $local_relative_path = $path_note['local_relative_path'] ?? null;
        $remote_absolute_path = $path_note['remote_absolute_path'] ?? null;
        $remote_type = $path_note['remote_type'] ?? null;
        $remote_link_value = $path_note['remote_link_value'] ?? null;
        $stored_as = $path_note['stored_as'] ?? null;
        if (!is_string($local_relative_path) || $local_relative_path === '') {
            throw new InvalidArgumentException('A path note needs a non-empty local relative path.');
        }
        if (!is_string($remote_absolute_path) || $remote_absolute_path === '') {
            throw new InvalidArgumentException("The path note for {$local_relative_path} needs a non-empty remote absolute path.");
        }
        if (!in_array($remote_type, self::REMOTE_TYPES, true)) {
            throw new InvalidArgumentException(
                "The path note for {$local_relative_path} has remote type " . json_encode($remote_type)
                . '; expected file, dir, or link.'
            );
        }
        $remote_link_value_is_allowed = $remote_link_value === null
            || ( is_string($remote_link_value) && $remote_link_value !== '' && $remote_type === 'link' );
        if (!$remote_link_value_is_allowed) {
            throw new InvalidArgumentException(
                "The path note for {$local_relative_path} has a remote link value, which only a non-empty link value of a remote link may have."
            );
        }
        if (!in_array($stored_as, self::STORED_AS_VALUES, true)) {
            throw new InvalidArgumentException(
                "The path note for {$local_relative_path} has stored_as " . json_encode($stored_as)
                . '; expected one of ' . implode(', ', self::STORED_AS_VALUES) . '.'
            );
        }
        $path_note_fields = [
            'local_relative_path_b64' => base64_encode($local_relative_path),
            'remote_absolute_path_b64' => base64_encode($remote_absolute_path),
            'remote_type' => $remote_type,
        ];
        if ($remote_link_value !== null) {
            $path_note_fields['remote_link_value_b64'] = base64_encode($remote_link_value);
        }
        $path_note_fields['stored_as'] = $stored_as;
        return $path_note_fields;
    }

    /**
     * Decodes and validates the JSON fields of one note.
     *
     * Fields other than the note fields, such as the WAL's `op`, are ignored.
     *
     * @param array $path_note_fields JSON fields as encode() returns them.
     * @return array {
     *     Decoded note.
     *
     *     @type string      $local_relative_path  Local path the note is about.
     *     @type string      $remote_absolute_path Source path it stands for.
     *     @type string      $remote_type          `file`, `dir`, or `link` on the source.
     *     @type string|null $remote_link_value    Source link value, or null.
     *     @type string      $stored_as            How files-pull stored the path.
     * }
     * @throws RuntimeException When a path is not valid base64 or a field is
     *                          not allowed.
     */
    public static function decode(array $path_note_fields): array
    {
        $path_note = [
            'local_relative_path' => self::decode_path_field($path_note_fields, 'local_relative_path_b64'),
            'remote_absolute_path' => self::decode_path_field($path_note_fields, 'remote_absolute_path_b64'),
            'remote_type' => $path_note_fields['remote_type'] ?? null,
            'remote_link_value' => array_key_exists('remote_link_value_b64', $path_note_fields)
                ? self::decode_path_field($path_note_fields, 'remote_link_value_b64')
                : null,
            'stored_as' => $path_note_fields['stored_as'] ?? null,
        ];
        try {
            self::encode($path_note);
        } catch (InvalidArgumentException $error) {
            throw new RuntimeException('Invalid path note: ' . $error->getMessage(), 0, $error);
        }
        return $path_note;
    }

    /**
     * Decodes one base64 field of a note line.
     *
     * @param array  $path_note_fields JSON fields of one note line.
     * @param string $field_name       Field holding a base64 path or link value.
     * @return string Decoded bytes.
     * @throws RuntimeException When the field is missing, not base64, or empty.
     */
    public static function decode_path_field(array $path_note_fields, string $field_name): string
    {
        $encoded_value = $path_note_fields[$field_name] ?? null;
        $decoded_value = is_string($encoded_value) ? base64_decode($encoded_value, true) : false;
        if ($decoded_value === false || $decoded_value === '') {
            throw new RuntimeException(
                "Invalid path note: {$field_name} must be non-empty base64, received " . json_encode($encoded_value) . '.'
            );
        }
        return $decoded_value;
    }

    /**
     * Merges sorted note updates into the path notes file.
     *
     *     path notes file ----\
     *                          +---> replacement path notes file
     *     sorted updates  ----/
     *
     * An update replaces the note at the same local relative path; every
     * other note is kept. The merge checks only the paths and their order and
     * copies each line unchanged, so a note kind written by a newer client
     * survives an older client's pull or abort. Both inputs are read one line
     * at a time, so memory stays bounded by two notes. The replacement is written beside the file
     * and renamed over it, so a stop leaves either the old or the new file.
     * Repeating the merge with the same updates gives the same file.
     *
     * @param string $path_notes_file              `pull/path-notes.jsonl`. A missing
     *                                             file has no notes.
     * @param string $sorted_path_note_updates_file Note lines sorted by local relative
     *                                              path with one line per path.
     * @throws RuntimeException When either input is invalid or unsorted, or the
     *                          replacement cannot be written.
     */
    public static function merge_sorted_updates(string $path_notes_file, string $sorted_path_note_updates_file): void
    {
        $replacement_path_notes_file = $path_notes_file . '.next';
        $path_notes_reader = new PathNotesReader($path_notes_file);
        $path_note_updates_reader = new PathNotesReader($sorted_path_note_updates_file);
        $replacement_path_notes_handle = null;
        try {
            $path_notes_reader->open();
            $path_note_updates_reader->open();
            $replacement_path_notes_handle = fopen($replacement_path_notes_file, 'wb');
            if (!is_resource($replacement_path_notes_handle)) {
                throw new RuntimeException("Failed to open the replacement path notes file: {$replacement_path_notes_file}.");
            }
            $path_note = $path_notes_reader->next_note_line();
            $path_note_update = $path_note_updates_reader->next_note_line();
            while ($path_note !== null || $path_note_update !== null) {
                if ($path_note === null) {
                    $path_comparison = 1;
                } elseif ($path_note_update === null) {
                    $path_comparison = -1;
                } else {
                    $path_comparison = strcmp($path_note['local_relative_path'], $path_note_update['local_relative_path']);
                }
                if ($path_comparison < 0) {
                    $path_note_json_line = $path_note['json_line'] . "\n";
                    $path_note = $path_notes_reader->next_note_line();
                } else {
                    $path_note_json_line = $path_note_update['json_line'] . "\n";
                    $path_note_update = $path_note_updates_reader->next_note_line();
                    if ($path_comparison === 0) {
                        $path_note = $path_notes_reader->next_note_line();
                    }
                }
                if (fwrite($replacement_path_notes_handle, $path_note_json_line) !== strlen($path_note_json_line)) {
                    throw new RuntimeException("Failed to write the replacement path notes file (disk full?): {$replacement_path_notes_file}.");
                }
            }
            if (!fflush($replacement_path_notes_handle) || !fclose($replacement_path_notes_handle)) {
                $replacement_path_notes_handle = null;
                throw new RuntimeException("Failed to flush the replacement path notes file: {$replacement_path_notes_file}.");
            }
            $replacement_path_notes_handle = null;
        } finally {
            $path_notes_reader->close();
            $path_note_updates_reader->close();
            if (is_resource($replacement_path_notes_handle)) {
                fclose($replacement_path_notes_handle);
            }
        }
        if (!rename($replacement_path_notes_file, $path_notes_file)) {
            throw new RuntimeException("Failed to replace the path notes file: {$path_notes_file}.");
        }
    }
}
