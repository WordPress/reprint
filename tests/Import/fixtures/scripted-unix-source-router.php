<?php

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Raw multipart protocol bytes, not HTML.
// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- Test router for the client's own requests.

/*
 * Answers file_index and file_fetch for a Unix source described by source.json
 * in the working directory, so a client on any OS can pull a Unix tree with
 * links. Each entry has a path, type (file or link), ctime, and either
 * contents, or the link's value plus the target the exporter puts in the
 * index: its realpath() for a link to a directory, or the stored value with
 * intermediate set for a link found along another link's target. An entry
 * listed under another directory, as the exporter lists intermediate links,
 * names it in listed_under.
 */
$reprint_scripted_source_entries = json_decode(file_get_contents('source.json'), true);
usort(
    $reprint_scripted_source_entries,
    static fn(array $left, array $right): int => strcmp($left['path'], $right['path'])
);

$reprint_scripted_boundary = 'scripted-unix-source';
header('Content-Type: multipart/mixed; boundary=' . $reprint_scripted_boundary);
$reprint_scripted_write_part = static function (array $headers, string $body = '') use ($reprint_scripted_boundary): void {
    echo "--{$reprint_scripted_boundary}\r\nContent-Length: " . strlen($body) . "\r\n";
    foreach ($headers as $name => $value) {
        echo $name . ': ' . $value . "\r\n";
    }
    echo "\r\n" . $body . "\r\n";
};

$reprint_scripted_endpoint = $_GET['endpoint'] ?? '';
if ($reprint_scripted_endpoint === 'file_index') {
    // list_dir names the directory to index; directory names the source roots.
    $reprint_scripted_directories = (array) ( $_POST['list_dir'] ?? $_POST['directory'] ?? [] );
    $reprint_scripted_index = [];
    foreach ($reprint_scripted_source_entries as $reprint_scripted_entry) {
        $reprint_scripted_listed_under = $reprint_scripted_entry['listed_under'] ?? $reprint_scripted_entry['path'];
        $reprint_scripted_selected = false;
        foreach ($reprint_scripted_directories as $reprint_scripted_directory) {
            $reprint_scripted_directory = rtrim($reprint_scripted_directory, '/');
            if ($reprint_scripted_listed_under === $reprint_scripted_directory || strpos($reprint_scripted_listed_under, $reprint_scripted_directory . '/') === 0) {
                $reprint_scripted_selected = true;
            }
        }
        if (!$reprint_scripted_selected) {
            continue;
        }
        $reprint_scripted_item = [
            'path' => base64_encode($reprint_scripted_entry['path']),
            'ctime' => $reprint_scripted_entry['ctime'],
            'size' => $reprint_scripted_entry['type'] === 'file' ? strlen($reprint_scripted_entry['contents']) : ( empty($reprint_scripted_entry['intermediate']) ? strlen($reprint_scripted_entry['value']) : 0 ),
            'type' => $reprint_scripted_entry['type'],
        ];
        if (isset($reprint_scripted_entry['target'])) {
            $reprint_scripted_item['target'] = base64_encode($reprint_scripted_entry['target']);
        }
        if (!empty($reprint_scripted_entry['intermediate'])) {
            $reprint_scripted_item['intermediate'] = true;
        }
        $reprint_scripted_index[] = $reprint_scripted_item;
    }
    $reprint_scripted_write_part(['X-Chunk-Type' => 'index_batch'], json_encode($reprint_scripted_index));
    $reprint_scripted_write_part(['X-Chunk-Type' => 'completion', 'X-Status' => 'complete', 'X-Total-Entries' => count($reprint_scripted_index)]);
} elseif ($reprint_scripted_endpoint === 'file_fetch') {
    $reprint_scripted_requested_paths = [];
    foreach (json_decode(file_get_contents($_FILES['file_list']['tmp_name']), true) as $reprint_scripted_requested) {
        $reprint_scripted_requested_paths[base64_decode($reprint_scripted_requested['path'], true)] = true;
    }
    $reprint_scripted_cursor_reached = !isset($_POST['cursor']);
    $reprint_scripted_files_completed = 0;
    foreach ($reprint_scripted_source_entries as $reprint_scripted_entry) {
        if (!isset($reprint_scripted_requested_paths[$reprint_scripted_entry['path']])) {
            continue;
        }
        $reprint_scripted_cursor = 'path-' . sha1($reprint_scripted_entry['path']);
        if (!$reprint_scripted_cursor_reached) {
            $reprint_scripted_cursor_reached = $reprint_scripted_cursor === $_POST['cursor'];
            continue;
        }
        if ($reprint_scripted_entry['type'] === 'file') {
            $reprint_scripted_write_part([
                'X-Chunk-Type' => 'file',
                'X-File-Path' => base64_encode($reprint_scripted_entry['path']),
                'X-File-Ctime' => $reprint_scripted_entry['ctime'],
                'X-File-Size' => strlen($reprint_scripted_entry['contents']),
                'X-First-Chunk' => 1,
                'X-Last-Chunk' => 1,
                'X-Cursor' => $reprint_scripted_cursor,
            ], $reprint_scripted_entry['contents']);
        } else {
            $reprint_scripted_write_part([
                'X-Chunk-Type' => 'symlink',
                'X-Symlink-Path' => base64_encode($reprint_scripted_entry['path']),
                'X-Symlink-Target' => base64_encode($reprint_scripted_entry['value']),
                'X-Symlink-Ctime' => $reprint_scripted_entry['ctime'],
                'X-Cursor' => $reprint_scripted_cursor,
            ]);
        }
        ++$reprint_scripted_files_completed;
    }
    $reprint_scripted_write_part(['X-Chunk-Type' => 'completion', 'X-Status' => 'complete', 'X-Files-Completed' => $reprint_scripted_files_completed]);
} else {
    $reprint_scripted_write_part(['X-Chunk-Type' => 'error', 'X-Status' => 'failed'], json_encode(['message' => 'Unexpected endpoint ' . $reprint_scripted_endpoint]));
}
echo "--{$reprint_scripted_boundary}--\r\n";
