<?php

namespace Reprint\Importer;

use RuntimeException;
use WordPress\Reprint\Server\Utils;

require_once __DIR__ . '/external-merge-sort.php';

/**
 * Sort an index file by path and remove duplicate entries.
 *
 * The fast path prepends a hex-encoded sort key to each line, shells out to
 * `sort(1)` with a fixed memory buffer and one worker, then strips the keys.
 * Larger sorts spill to disk beside the index. When exec() is unavailable or
 * the command fails, the fallback uses an external merge sort with bounded
 * memory.
 * Paths may be remote absolute paths or local relative paths.
 *
 * Duplicates arise from overlapping symlink targets that index the same
 * files; they are removed during the final write pass.
 *
 * @param string $path The JSONL index file to sort in place.
 * @return bool True when the index file was sorted or was empty, false when
 *              the index file does not exist.
 */
function sort_index_file(string $path): bool
{
    if (!file_exists($path)) {
        return false;
    }
    if (filesize($path) === 0) {
        return true;
    }

    $parse_index_path = static function (string $line): ?string {
        $line = trim($line);
        if ($line === '') {
            return null;
        }

        $data = json_decode($line, true);
        if (!is_array($data)) {
            throw new RuntimeException('Invalid index line format');
        }

        $path_encoded = $data['path'] ?? '';
        if (!is_string($path_encoded) || $path_encoded === '') {
            throw new RuntimeException('Invalid index path');
        }

        $path = base64_decode($path_encoded, true);
        if ($path === '' || $path === false) {
            throw new RuntimeException('Invalid index path (base64 decode failed)');
        }

        // This sorter also handles local relative names. Check slash-delimited
        // components without treating backslashes or drive-like names as roots.
        Utils::assert_valid_path(
            $path[0] === '/' ? $path : '/' . $path,
            'unix',
            'index path'
        );
        return $path;
    };

    $tmp = $path . '.sorted';

    // Fast path: shell out to `sort` for O(n log n) with a fixed memory buffer.
    // If anything goes wrong, fall through to the pure-PHP external merge sort.
    if (try_exec_sort_index_file($path, $tmp, $parse_index_path)) {
        return true;
    }

    // Pure-PHP fallback: external merge sort. Splits the file into
    // memory-sized chunks, sorts each in memory, then streams a k-way merge.
    // Handles files of any size without exec().
    $sorter = new \ExternalMergeSort(
        $parse_index_path,
        external_merge_sort_chunk_budget(),
        true,
        dirname($path),
    );
    $sorter->sort($path);
    return true;
}

/**
 * Returns how many bytes of lines one ExternalMergeSort chunk may hold.
 *
 * The chunk may use 80% of 60% of the memory left under memory_limit, or of
 * 256 MiB without a limit. ExternalMergeSort counts only line bytes, while
 * PHP needs about four times as much for each line, its sort key, and the
 * array that holds them: three times for long paths, four for short ones.
 *
 * @return int Line bytes per chunk, at least 1 KiB.
 */
function external_merge_sort_chunk_budget(): int
{
    $memory_limit_raw = ini_get('memory_limit');
    $memory_limit = ($memory_limit_raw === '-1' || $memory_limit_raw === '' || $memory_limit_raw === '0')
        ? 0
        : Utils::parse_size($memory_limit_raw);
    $available_memory = $memory_limit > 0
        ? (int) (($memory_limit - memory_get_usage(true)) * 0.6)
        : 256 * 1024 * 1024;
    $php_memory_per_line_byte = 4;
    return max(1024, (int) ($available_memory * 0.8 / $php_memory_per_line_byte));
}

/**
 * Attempt to sort an index file with the system `sort(1)` command.
 *
 * @param string                   $path             The JSONL index file to sort.
 * @param string                   $temporary_output Path to write before replacing $path.
 * @param callable(string):?string $parse_index_path Returns an index path for a JSONL line.
 * @return bool True when the system command sorted and replaced the file.
 */
function try_exec_sort_index_file(
    string $path,
    string $temporary_output,
    callable $parse_index_path
): bool {
    $exec_is_available = function_exists('exec') && !in_array(
        'exec',
        array_map('trim', explode(',', (string) ini_get('disable_functions'))),
        true
    );
    // cmd.exe cannot run `LC_ALL=C sort`, and Windows sort orders differently.
    if (!$exec_is_available || Utils::native_path_format() === 'windows') {
        return false;
    }

    $keyed = $path . '.keyed';
    $sorted_keyed = $path . '.keyed.sorted';
    $input = fopen($path, 'r');
    $output = fopen($keyed, 'w');
    if (!$input || !$output) {
        if ($input) {
            fclose($input);
        }
        if ($output) {
            fclose($output);
        }
        return false;
    }

    while (($line = fgets($input)) !== false) {
        $line = rtrim($line, "\r\n");
        $index_path = $parse_index_path($line);
        if ($index_path === null) {
            continue;
        }
        fwrite($output, bin2hex($index_path) . "\t" . $line . "\n");
    }
    fclose($input);
    fclose($output);

    $command =
        'LC_ALL=C sort -S 32M --parallel=1 -T ' .
        escapeshellarg(dirname($path)) .
        " -t '\t' -k1,1 " .
        escapeshellarg($keyed) .
        ' > ' .
        escapeshellarg($sorted_keyed);
    $command_output = [];
    $command_exit_code = 0;
    exec($command, $command_output, $command_exit_code);
    if ($command_exit_code !== 0) {
        @unlink($keyed);
        @unlink($sorted_keyed);
        return false;
    }

    $sorted_input = fopen($sorted_keyed, 'r');
    $sorted_output = fopen($temporary_output, 'w');
    if (!$sorted_input || !$sorted_output) {
        if ($sorted_input) {
            fclose($sorted_input);
        }
        if ($sorted_output) {
            fclose($sorted_output);
        }
        @unlink($keyed);
        @unlink($sorted_keyed);
        return false;
    }

    $previous_key = null;
    while (($line = fgets($sorted_input)) !== false) {
        $tab_position = strpos($line, "\t");
        if ($tab_position === false) {
            continue;
        }
        $key = substr($line, 0, $tab_position);
        $data = substr($line, $tab_position + 1);
        if ($data === '' || $key === $previous_key) {
            continue;
        }
        $previous_key = $key;
        fwrite($sorted_output, $data);
    }
    fclose($sorted_input);
    fclose($sorted_output);
    @unlink($keyed);
    @unlink($sorted_keyed);
    if (!rename($temporary_output, $path)) {
        throw new RuntimeException('Failed to replace sorted index file');
    }
    return true;
}

/**
 * Sort a JSONL file of index updates by path, keeping the last update for
 * each path.
 *
 * The pull index WAL lists updates in completion order, while the index
 * merges walk both inputs in path order. Updates to one path keep their WAL
 * order through the sort, so the surviving line is the one written last.
 *
 * @param string $path       The JSONL update file to sort in place.
 * @param string $path_field Name of the field which holds the base64 path.
 */
function sort_index_updates_keeping_last(string $path, string $path_field): void
{
    $keyed = $path . '.keyed';
    $input = fopen($path, 'r');
    $output = fopen($keyed, 'w');
    if (!$input || !$output) {
        throw new RuntimeException("Failed to prepare the index updates in {$path} for sorting.");
    }
    $sequence = 0;
    while (($line = fgets($input)) !== false) {
        $line = rtrim($line, "\r\n");
        if ($line === '') {
            continue;
        }
        $update_path = base64_decode((string) (json_decode($line, true)[$path_field] ?? ''), true);
        if (!is_string($update_path) || $update_path === '') {
            throw new RuntimeException("Invalid index update path in {$path}.");
        }
        // A space sorts before every hex digit, so a path sorts before the
        // paths it prefixes, matching strcmp() on the raw path bytes.
        fwrite($output, bin2hex($update_path) . ' ' . sprintf('%020d', $sequence++) . "\t" . $line . "\n");
    }
    fclose($input);
    fclose($output);

    $sorter = new \ExternalMergeSort(
        static fn(string $line): string => substr($line, 0, (int) strpos($line, "\t")),
        external_merge_sort_chunk_budget(),
        false,
        dirname($path),
    );
    $sorter->sort($keyed);

    $input = fopen($keyed, 'r');
    $output = fopen($path, 'w');
    if (!$input || !$output) {
        throw new RuntimeException("Failed to write the sorted index updates to {$path}.");
    }
    $pending_path_key = null;
    $pending_line = null;
    while (($line = fgets($input)) !== false) {
        $path_key = substr($line, 0, (int) strpos($line, ' '));
        if ($pending_line !== null && $path_key !== $pending_path_key) {
            fwrite($output, $pending_line);
        }
        $pending_path_key = $path_key;
        $pending_line = substr($line, (int) strpos($line, "\t") + 1);
    }
    if ($pending_line !== null) {
        fwrite($output, $pending_line);
    }
    fclose($input);
    fclose($output);
    @unlink($keyed);
}
