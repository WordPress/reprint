#!/usr/bin/env php
<?php
/**
 * Reprint client for export.php.
 *
 * Downloads SQL and files from a remote export.php script, with support for:
 * - Resumable downloads using cursors
 * - Streaming multipart parsing (no buffering)
 * - Progress reporting via JSON lines to stdout
 * - Three-phase pull: files, SQL, then file deltas
 */

use WordPress\DataLiberation\URL\CSSURLProcessor;
use WordPress\DataLiberation\URL\WPURL;
use Reprint\Importer\CurlTimeoutException;
use Reprint\Importer\Database\DatabaseConnection;
use Reprint\Importer\Database\MysqliDatabaseConnection;
use Reprint\Importer\Database\PdoDatabaseConnection;
use Reprint\Importer\DatabaseUrlRewriteProcessor;
use Reprint\Importer\MyIsamAutoIncrementStatementRewriter;
use Reprint\Importer\NullableSpatialColumnStatementRewriter;
use Reprint\Importer\PostProcess;
use Reprint\Importer\PreserveLocalSkipException;
use Reprint\Importer\ProgressReporter;
use Reprint\Importer\Pull\PullFailureReportedException;
use Reprint\Importer\RetryLaterException;
use Reprint\Importer\SpatialSridGuard;
use Reprint\Importer\MultisiteTarget;
use Reprint\Importer\State\DatabaseApplyCommandState;
use Reprint\Importer\State\DatabaseUrlRewriteCommandState;
use Reprint\Importer\State\DatabaseTableIndexState;
use Reprint\Importer\State\FetchListProgressState;
use Reprint\Importer\State\FileDiffProgressState;
use Reprint\Importer\State\FilesPullSummaryState;
use Reprint\Importer\State\RemoteFileIndexCursorState;
use Reprint\Importer\StreamingContext;
use Reprint\Importer\TransientInterruptionException;
use Reprint\Importer\Tuning\AdaptiveTuner;

use WordPress\Reprint\Server\DatabasePush;
use WordPress\Reprint\Server\FileIndexProcessor;
use WordPress\Reprint\Server\Utils;

use function Reprint\Importer\apply_curl_ca_bundle;
use function Reprint\Importer\apply_curl_proxy_from_environment;
use function Reprint\Importer\apply_zipwp_access_cookie;
use function Reprint\Importer\register_sqlite_function;
use function Reprint\Importer\resolve_sqlite_integration_path;
use function Reprint\Importer\resolve_sqlite_integration_plugin_path;
use function Reprint\Importer\sort_index_file;
use function Reprint\Importer\unsupported_media_type_error_detail;
use function Reprint\Importer\is_older_plugin_authentication_refusal;
use function Reprint\Importer\older_plugin_authentication_error_detail;
use function Reprint\Importer\windows_unstorable_path_reason;
use function Reprint\Importer\wordpress_admin_referer;
use function Reprint\Importer\write_file_index_processor_entry_to_local_index;
use function Reprint\Importer\write_local_index_entry;
use function WordPress\Filesystem\wp_join_unix_paths;
use function WordPress\Filesystem\wp_unix_path_segments;
use function Reprint\Importer\merge_local_index_mutations;
use function Reprint\Importer\write_local_index_update;

error_reporting(E_ALL);
ini_set("display_errors", "stderr");
ini_set("display_startup_errors", 1);

// Load composer autoloader for wp-php-toolkit dependencies
foreach ([
    __DIR__ . '/../../../vendor/autoload.php',
    __DIR__ . '/../../../autoload.php',
    __DIR__ . '/../vendor/autoload.php',
] as $autoloader) {
    if (file_exists($autoloader)) {
        require_once $autoloader;
        break;
    }
}

// Load vendored MySQL query stream (from sqlite-database-integration PR #264)
require_once __DIR__ . '/lib/mysql-query-stream/load.php';

// Load WordPress function stubs (needed by wp-php-toolkit outside WordPress)
require_once __DIR__ . '/lib/wp-stubs.php';

// Streaming protocol parsers.
require_once __DIR__ . '/lib/protocol/class-multipart-stream-parser.php';
require_once __DIR__ . '/lib/protocol/class-json-array-stream-parser.php';

// Adaptive request sizing and pacing.
require_once __DIR__ . '/lib/tuning/class-adaptive-tuner.php';

// Target database connections used by database import and rewrite commands.
require_once __DIR__ . '/lib/database/load.php';

// Load URL rewriting components
require_once __DIR__ . '/lib/url-rewrite/load.php';

// Load host analyzers (produce a runtime manifest from preflight data)
require_once __DIR__ . '/lib/host/load.php';
require_once __DIR__ . '/lib/class-multisite-target.php';
require_once __DIR__ . '/lib/class-local-link.php';

// Load target runtime appliers (consume a runtime manifest, write server config)
require_once __DIR__ . '/lib/target-runtime/load.php';

require_once __DIR__ . '/lib/post-process/class-post-process.php';

require_once __DIR__ . '/lib/merge/load.php';

require_once __DIR__ . '/lib/sort-index-file.php';
require_once __DIR__ . '/lib/local-index-update-functions.php';
require_once __DIR__ . '/lib/index/class-file-index-diff-processor.php';
require_once __DIR__ . '/lib/class-reprint-process-lock.php';

// Terminal progress rendering (spinner, progress lines, lifecycle messages)
require_once __DIR__ . '/lib/terminal-progress/class-terminal-progress.php';

// Typed state objects for the persisted pull state.
require_once __DIR__ . '/lib/state/load.php';

// Adaptive sizing for push request bodies
require_once __DIR__ . '/lib/upload/class-push-request-sizer.php';
require_once __DIR__ . '/lib/upload/class-multipart-push-stream-client.php';
require_once __DIR__ . '/lib/push/class-push-plan.php';
require_once __DIR__ . '/lib/push/class-push-files-sender.php';

// Import command execution and its supporting symbols.
require_once __DIR__ . '/lib/import/load.php';

// High-level pull commands — orchestrate lower-level commands into pipelines
require_once __DIR__ . '/lib/pull/class-pull.php';

// Pull index reader and the WAL for completed files-pull mutations.
require_once __DIR__ . '/lib/pull/class-remote-index-reader.php';
require_once __DIR__ . '/lib/pull/class-remote-to-local-path-mapper.php';
require_once __DIR__ . '/lib/pull/class-mapped-remote-index-builder.php';
require_once __DIR__ . '/lib/pull/class-pull-index-journal.php';

/**
 * The wire-protocol version this importer speaks.
 *
 * The export plugin and importer report this value during preflight so a
 * mismatched deployment fails before any content is transferred.
 *
 * Bump this whenever a change to the wire protocol (cursor encoding,
 * multipart structure, header names, endpoint parameters, response format)
 * would break an older export plugin.
 */
define('PULL_PROTOCOL_VERSION', 3);

register_shutdown_function(function () {
    $error = error_get_last();
    if ($error === null) {
        return;
    }
    $fatal_types = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR;
    if (!($error['type'] & $fatal_types)) {
        return;
    }
    $json = json_encode([
        "error" => "Fatal: {$error['message']}",
        "file" => $error['file'],
        "line" => $error['line'],
        "type" => $error['type'],
    ]);
    if ($json === false) {
        $json = '{"error":"Fatal PHP error","file":"' . addslashes($error['file']) . '"}';
    }
    fwrite(STDERR, $json . "\n");
});

class ImportClient
{
    /**
     * Entries WordPress core ships directly in ABSPATH. wp-config-sample.php
     * is core; wp-config.php belongs to the site.
     */
    private const WP_CORE_ROOT_ENTRIES = [
        "wp-admin",
        "wp-includes",
        "index.php",
        "license.txt",
        "readme.html",
        "wp-activate.php",
        "wp-blog-header.php",
        "wp-comments-post.php",
        "wp-config-sample.php",
        "wp-cron.php",
        "wp-links-opml.php",
        "wp-load.php",
        "wp-login.php",
        "wp-mail.php",
        "wp-settings.php",
        "wp-signup.php",
        "wp-trackback.php",
        "xmlrpc.php",
    ];


    /** Commands executed by ImportClient. */
    public const COMMANDS = [
        "pull",
        "pull-files",
        "pull-db",
        "files-pull",
        "files-diff",
        "files-push",
        "files-index",
        "files-stats",
        "files-list",
        "db-pull",
        "db-push",
        "db-index",
        "db-apply",
        "db-rewrite-urls",
        "pull-metadata",
        "preflight",
        "preflight-assert",
        "flat-docroot",
        "merge-wp-content",
        "apply-runtime",
        "keygen",
    ];

    /**
     * Commands for which run() resolves the credential that signs its requests.
     * files-push and db-push leave run() earlier and resolve theirs through
     * build_envelope_signer().
     */
    public const REMOTE_COMMANDS = [
        'pull', 'pull-files', 'pull-db', 'files-pull', 'files-index', 'db-pull', 'db-index', 'preflight',
    ];

    /** pull generated a key and stopped so it can be enrolled; not a failure, not a success. */
    public const EXIT_CODE_ENROLLMENT_NEEDED = 4;

    /** Private key file name inside the remote state directory. */
    public const KEY_FILE_NAME = 'key.pem';

    /** Progress output modes accepted by every command. */
    public const PROGRESS_OUTPUT_MODES = ['auto', 'tty', 'jsonl', 'compact'];

    private const SAVE_STATE_EVERY_N_CHUNKS = 50;
    /** File body bytes a pull may receive before it saves its fetch cursor again. */
    private const SAVE_FETCH_CURSOR_EVERY_N_BYTES = 16 * 1024 * 1024;
    private const STATE_PATH_ENCODING_PREFIX = "base64:";
    private const DATABASE_IMPORT_POSITION_TABLE_PREFIX = "__reprint_db_pull_progress_";
    // Change this UUID whenever the progress-table schema changes.
    private const DATABASE_IMPORT_POSITION_TABLE =
        self::DATABASE_IMPORT_POSITION_TABLE_PREFIX . "49acb118-a97a-45c7-814d-8e670db7f6b4";
    private const DATABASE_IMPORT_SPATIAL_STAGING_TABLE =
        self::DATABASE_IMPORT_POSITION_TABLE_PREFIX . "spatial";
    private const SQL_GROUP_MARKER = "-- REPRINT SQL GROUP 82d10e87-ec1b-4aa2-a522-963dc82b6bb1 ";

    /**
     * Maximum number of consecutive temporary request failures with no cursor
     * progress before the importer asks its caller to retry later, except HTTP 429.
     */
    private const MAX_CONSECUTIVE_INTERRUPTED_RESPONSES = 3;

    /** HTTP 429 fallback waits; one final request follows the last wait. */
    private const RATE_LIMIT_RETRY_DELAYS = [5, 10, 15];

    /** Do not hold a migration process for hours on a host's Retry-After. */
    private const MAX_RETRY_WAIT_SECONDS = 30;

    /** Maximum response header bytes retained for failed request audit logging. */
    private const MAX_AUDIT_RESPONSE_HEADER_BYTES = 65536;

    /**
     * cURL error numbers that can be temporary, often meaning the peer cut the transfer short.
     * We can attempt some retries from these errors before giving up.
     */
    private const TRANSIENT_CURL_ERROR_NUMBERS = [
        // Transfer- and socket-level; reachable over any HTTP version.
        18, // CURLE_PARTIAL_FILE — transfer shorter or longer than announced
        52, // CURLE_GOT_NOTHING  — empty response
        55, // CURLE_SEND_ERROR   — peer reset while the request body was uploading
        56, // CURLE_RECV_ERROR   — connection reset / receive failure
        61, // CURLE_BAD_CONTENT_ENCODING — invalid compressed response body
        // HTTP/2 framing layer; reachable only when h2 is negotiated.
        16, // CURLE_HTTP2        — HTTP/2 connection framing error (GOAWAY)
        92, // CURLE_HTTP2_STREAM — HTTP/2 stream reset by the server (RST_STREAM)
        // HTTP/3 framing layer. Inert until something opts into h3
        95, // CURLE_HTTP3        — HTTP/3 layer error
    ];

    /** HTTP statuses which may indicate a transient HTTP error. */
    private const POTENTIALLY_TRANSIENT_HTTP_STATUS_CODES = [
        400, // Bad Request
        408, // Request Timeout
        413, // Content Too Large (adaptive tuner will adjust)
        418, // Observed when an upstream bot filter replaced a Reprint response
        421, // Misdirected Request (retry opens a fresh cURL handle)
        425, // Too Early
        429, // Too Many Requests
        500, // Internal Server Error
        502, // Bad Gateway
        503, // Service Unavailable
        504, // Gateway Timeout
        508, // Shared hosts also use this for temporary resource limits.
        // Non-standard reverse-proxy origin failures, most often from Cloudflare.
        520, // Unknown origin response
        521, // Origin refused the connection
        522, // Origin connection timed out
        523, // Origin could not be reached
        524, // Origin response timed out
    ];

    /** @var string Remote Reprint API URL. */
    public $remote_reprint_api_url;

    /** @var array<string,string> Request-context headers shared by pull and push. */
    private $request_context_headers = [];

    /** @var string Caller-selected state directory for this filesystem root. */
    public $state_dir;

    /** @var string Pull state directory for this remote Reprint API URL. */
    public $pull_state_directory;

    /** @var string Resolved filesystem root where the remote filesystem is reconstructed. */
    public $filesystem_root;

    /** @var string Pull state file which persists command, cursor, and stage across invocations. */
    private $pull_state_file;

    /** @var ProgressReporter File-pull counters, screen snapshots, JSONL output and write throttling. */
    private ProgressReporter $progress_reporter;

    /** @var string Retained filesystem-root snapshot for this remote state directory. */
    private $local_index_file;

    /** @var string Remote index for pull operations accounted for in the filesystem root. */
    private $remote_index_file;

    /**
     * @var string Path to pull/index.wal — the append-only write-ahead
     * log for completed files-pull mutations. Applied batches are cleared, but
     * the file remains until the lifecycle completes or is aborted.
     */
    private $pull_index_wal_path;

    /** @var PullIndexJournal Owns pull/index.wal and applies its records to both indexes. */
    private $pull_index_journal;

    /**
     * @var string Next remote index file pull/remote-index.next.jsonl, including
     * directory `empty` fields when available.
     */
    private $next_remote_index_file;

    /** @var string Current remote index sorted by mapped local relative path. */
    private $mapped_remote_index_file;

    /** @var string Path to pull/fetch-list.jsonl — files to download, computed by comparing the next remote index with the remote index. */
    private $fetch_list_file;

    /** @var string Path to the replacement fetch list built during mirror planning. */
    private $fetch_list_replacement_file;

    /** @var string Path to audit.log — append-only log of every operation for debugging. */
    private $audit_log_file;

    /**
     * @var resource|null Open append handle for audit.log. A pull writes a few
     * lines per file, and opening the log for each line cost Windows about
     * 0.4 ms each, or 8 seconds for 5,000 files.
     */
    private $audit_log_handle = null;

    /** @var string|null Path that $audit_log_handle has open. */
    private ?string $audit_log_handle_path = null;

    /** @var ReprintProcessLock|null Lock that run() holds for this state directory. */
    private ?ReprintProcessLock $process_lock = null;

    /**
     * @var bool True once release_state_directory() has handed the state
     * directory to other processes. Later state, progress and audit writes
     * are skipped, because another command may now own the directory.
     */
    private bool $state_directory_released = false;

    /** @var string Path to pull/volatile-files.json — files the server marks as frequently-changing. */
    private $volatile_files_file;

    /** @var string Path to pull/deferred-symlinks.jsonl — Windows links whose targets had not arrived. */
    private $deferred_symlinks_file;

    /** @var bool When true, emit detailed operation logs to stdout. Set via --verbose. */
    private $verbose_mode = false;

    /** @var bool Whether the current progress stream is a TTY. */
    private $is_tty;

    /** @var string Progress output mode for this invocation: auto, tty, jsonl, or compact. */
    private $progress_output_mode = 'auto';

    /** @var PullState Persistent pull state loaded from / saved to $pull_state_file. */
    private PullState $state;

    /** @var bool Set to true by SIGTERM/SIGINT handler to finish the current chunk and exit cleanly. */
    private $shutdown_requested = false;

    /** @var int|null First signal asking files-push to stop after its active sender step. */
    private $files_push_stop_signal = null;

    /**
     * @var bool When true, tell the server to follow symlinks that point outside
     * the document root (expanding them into real files). Enabled by default,
     * disable with --no-follow-symlinks. Persisted in state so it survives
     * across invocations.
     */
    private $follow_symlinks = true;

    /**
     * @var string|null Local root for content reached through escaping symlinks,
     * nested by the source path. null keeps the default: each followed path is
     * placed at its source path underneath --fs-root.
     *
     * Usage: --follow-symlinks=<dir>
     */
    private $local_followed_symlinks_root = null;

    /** @var array|null Cached result of get_export_directories(). */
    private $export_directories_cache = null;

    /** @var string `mirror` or `catch-up`. */
    private $files_pull_mode = "catch-up";

    /**
     * @var string Controls behavior when the filesystem root is non-empty at pull start.
     *
     * 'error' (default): throw an error if the filesystem root is non-empty.
     * 'preserve-local': preserve existing files, symlinks, and directories in the
     * filesystem root instead of overwriting them; non-writable directories are skipped
     * gracefully and logged to the audit log.
     *
     * On the first sync, existing filesystem root content is left untouched — any file,
     * symlink, or directory that already exists at a path the remote tries to write
     * is skipped and never added to the remote index.
     *
     * On subsequent delta syncs, preserved paths survive because the importer compares
     * the next remote index only with paths it previously added to the remote index.
     * A preserved local path was never added to that baseline, so its absence from the
     * next remote index cannot schedule it for deletion.
     *
     * Set via --on-fs-root-nonempty, persisted in state so it survives across invocations.
     */
    private $fs_root_nonempty_behavior = 'error';

    /**
     * Selects a path-filter preset for files-pull.
     *
     *   "none"             — download everything (default)
     *   "essential-files"  — skip uploads, download only code/config/themes/plugins
     *   "skipped-earlier"  — download only uploads
     *
     * The presets are translated into the same include and exclude path
     * prefixes used by --include and --exclude. Set via --filter=<value> and
     * persisted in state so it survives across resume cycles within the same
     * run.
     */
    private $filter = "none";

    /** @var string|null Extra remote directory to include in the export (--extra-directory). */
    private $extra_directory = null;

    /**
     * @var array<string,string> Resolved path mappings from remote absolute
     * paths to local absolute paths. Both sides are absolute. Empty means
     * the identity mapping beneath the filesystem root.
     */
    private $resolved_path_mappings = [];

    /** @var RemoteToLocalPathMapper|null Resolved pull mapping for the current invocation. */
    private $remote_to_local_path_mapper = null;

    /**
     * @var array<int,string> Resolved `--include` file paths: a list of real source
     * absolute path prefixes the files-pull command is restricted to. Empty = full sync
     * (every detected root).
     */
    private $pull_only_files_with_path_prefixes = [];

    /**
     * @var string|null ABSPATH when `--include=:wp-core:` is used, otherwise null.
     * The server indexes all of ABSPATH, but only its core entries are pulled
     * unless another include selects them.
     */
    private $pull_wp_core_abspath = null;

    /**
     * @var array<int,string> With `--include=:wp-core:`, the include prefixes
     * selected in full: the other includes plus wp-admin and wp-includes.
     * Unused without :wp-core:.
     */
    private $pull_only_files_with_path_prefixes_selected_in_full = [];

    /**
     * @var array<int,string> With `--include=:wp-core:`, the resolved wp-admin
     * and wp-includes directories. Unused without :wp-core:.
     */
    private $pull_wp_core_directory_prefixes = [];

    /**
     * @var array<int,string> Resolved `--exclude` file paths: a list of real
     * source absolute path prefixes omitted from files-pull.
     */
    private $pull_excluded_files_with_path_prefixes = [];

    /**
     * @var string|null ABSPATH when `--exclude=:wp-core:` is used, otherwise
     * null. wp-admin and wp-includes join the exclude prefixes; the core
     * entries directly under ABSPATH are excluded by name.
     */
    private $pull_excluded_wp_core_abspath = null;

    /**
     * Plugins, MU plugins, and drop-ins omitted from this import.
     *
     * @var array<int, array{
     *     source_path: string|null,
     *     local_path: string,
     *     regular_plugin_directory: string|null
     * }>
     */
    private $excluded_plugins = [];

    /** @var string[]|null Memoized get_selected_paths_pulled_before() result. */
    private $selected_paths_pulled_before = null;

    /** @var AdaptiveTuner|null Adjusts request pacing based on server response times and errors. */
    private $tuner = null;

    /** @var Site_Export_HMAC_Client|null Signs requests when HMAC auth is configured. */
    private $hmac_client = null;

    /** @var \WordPress\Reprint\Server\PublicKeyClient|null */
    private $public_key_client = null;

    /** @var array Resolved credential: scheme plus its material. See resolve_credential(). */
    private $credential = ['scheme' => null];

    /** @var string `<state-dir>/remotes/<md5>` for this remote. */
    private $remote_state_directory = '';

    /**
     * @var int|null Target max_allowed_packet ceiling sent to the exporter.
     * Passed to the server so it can split SQL statements to fit within this limit.
     */
    private $max_allowed_packet = null;

    /** @var int|null Last curl error number, for retry/diagnostic logic. */
    private $last_curl_errno = null;

    /** @var int|null HTTP status received with the last streaming failure. */
    private $last_http_code = null;

    /** @var string|null Retry-After from the current HTTP response. */
    private $last_retry_after = null;

    /** @var bool Whether the last curl request timed out. */
    private $last_curl_timeout = false;

    /** @var string|null Machine-readable HTTP, cURL, or preflight error code for reporting. */
    public $last_error_code = null;

    /** @var array{string|null, string|null}|null Last command and stage printed in compact mode. */
    private ?array $last_compact_stage = null;
    /** Item and byte counters at the last compact update or stage change. */
    private array $last_compact_counters = [];
    /** Monotonic seconds at the last compact update or stage change. */
    private float $last_compact_progress_time = 0;

    /** @var array<string,mixed> Final outcome and error details for the current invocation, independent of progress throttling. */
    public array $command_report_details = [];

    /** @var TerminalProgress Renders progress and lifecycle output to the terminal. */
    private TerminalProgress $progress;

    /** @var Pull Orchestrates high-level pull pipelines. */
    private Pull $pull;

    /** @var int Cumulative count of index entries written (survives retries). */
    private $next_remote_index_entries_counted = 0;

    /**
     * Memoized lookups for "does next remote index contain this path or any descendant path?"
     * keyed by normalized absolute path.
     *
     * @var array<string,bool>
     */
    private $next_remote_index_prefix_cache = [];

    /**
     * Links a pull wrote, which preserve-local may create content through.
     *
     * Keyed by link path with its parent directory resolved; the value is the
     * link value. Filled as this process creates links, or finds a link that
     * the remote index records as pulled and that has the value this pull
     * would write. Intermediate links are visited in path order, so a parent
     * link is known before the links below it. A resumed process starts empty
     * and relies on the remote index records again.
     *
     * @var array<string,string>
     */
    private $links_written_by_pull = [];

    /** @var int|null Current step in a multi-step pipeline (1-indexed). Set via --step. */
    private $pipeline_step = null;

    /** @var int|null Total number of pipeline steps. Set via --steps. */
    private $pipeline_steps = null;

    /** @var string SQL output mode: 'file' (default), 'stdout', or 'mysql'. */
    private $sql_output_mode = 'file';

    /** @var string|null MySQL host for --sql-output=mysql. */
    private $mysql_host;

    /** @var int|null MySQL port for --sql-output=mysql. */
    private $mysql_port;

    /** @var string|null MySQL user for --sql-output=mysql. */
    private $mysql_user;

    /** @var string|null MySQL password for --sql-output=mysql. */
    private $mysql_password;

    /** @var string|null MySQL database for --sql-output=mysql. */
    private $mysql_database;

    /** @var resource File descriptor for progress output — STDOUT normally, STDERR in stdout mode. */
    private $progress_fd;

    /**
     * @var int Process exit code. 0 = pull complete, 2 = partial progress
     * (caller should invoke again to continue).
     */
    public $exit_code = 0;

    /** @var bool Whether HTTPS certificate checks are disabled for this client. */
    private bool $insecure = false;

    /**
     * @param array $options { Optional client settings. Unknown keys are ignored.
     *     @type bool        $insecure                        Allow HTTP and skip HTTPS certificate checks. Also enabled by REPRINT_INSECURE_TLS=1.
     *     @type bool        $allow_http                      Permit an HTTP remote Reprint API URL. Default false.
     *     @type string|null $signal_handling_command         Command whose signal handlers to register. Default null.
     *     @type string|null $selected_remote_state_directory Remote state directory override. Default null.
     * }
     * @phpstan-param array{
     *     insecure?: bool,
     *     allow_http?: bool,
     *     signal_handling_command?: string|null,
     *     selected_remote_state_directory?: string|null
     * } $options
     */
    public function __construct(
        string $remote_reprint_api_url,
        string $state_dir,
        string $filesystem_root,
        array $options = []
    )
    {
        $insecure = array_key_exists('insecure', $options) ? $options['insecure'] : false;
        $allow_http = array_key_exists('allow_http', $options) ? $options['allow_http'] : false;
        $signal_handling_command = $options['signal_handling_command'] ?? null;
        $selected_remote_state_directory = $options['selected_remote_state_directory'] ?? null;

        // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Reports CLI/library option types, not HTML.
        if (!is_bool($insecure)) {
            throw new InvalidArgumentException('The insecure option must be a boolean; received ' . gettype($insecure) . '.');
        }
        if (!is_bool($allow_http)) {
            throw new InvalidArgumentException('The allow_http option must be a boolean; received ' . gettype($allow_http) . '.');
        }
        if ($signal_handling_command !== null && !is_string($signal_handling_command)) {
            throw new InvalidArgumentException('The signal_handling_command option must be a string or null; received ' . gettype($signal_handling_command) . '.');
        }
        if ($selected_remote_state_directory !== null && !is_string($selected_remote_state_directory)) {
            throw new InvalidArgumentException('The selected_remote_state_directory option must be a string or null; received ' . gettype($selected_remote_state_directory) . '.');
        }
        // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

        // Register the command's signal behavior before constructor work can
        // create state or receive a signal under another command's policy.
        if (function_exists("pcntl_signal")) {
            // Enable async signals (PHP 7.1+) so signals work during blocking operations
            if (function_exists("pcntl_async_signals")) {
                pcntl_async_signals(true);
            }
            if ($signal_handling_command === 'files-push') {
                $this->enable_files_push_signal_handling();
            } elseif ($signal_handling_command === 'db-rewrite-urls') {
                pcntl_signal(SIGINT, [$this, 'handle_database_url_rewrite_shutdown']);
                pcntl_signal(SIGTERM, [$this, 'handle_database_url_rewrite_shutdown']);
            } elseif (!in_array($signal_handling_command, ['files-diff', 'post-process', 'db-push'], true)) {
                // files-diff, post-process, and db-push must not save the pull command's
                // state from a shutdown handler; default signal behavior ends them.
                pcntl_signal(SIGINT, [$this, "handle_shutdown"]);
                pcntl_signal(SIGTERM, [$this, "handle_shutdown"]);
            }
        }

        $this->insecure = $insecure || '1' === getenv('REPRINT_INSECURE_TLS');
        self::validate_remote_reprint_api_url($remote_reprint_api_url, $allow_http || $this->insecure);
        $this->remote_reprint_api_url = $remote_reprint_api_url;
        // Some WAFs reject automated requests without User-Agent or Referer.
        // Accept-Language supplies the browser-language context managed hosts
        // ask users to configure when diagnosing request-header blocks. These
        // headers do not authenticate the request.
        $this->request_context_headers = [
            'User-Agent' => self::DEFAULT_USER_AGENT,
            'Accept-Language' => 'en-US,en;q=0.9',
        ];
        $referer = wordpress_admin_referer($this->remote_reprint_api_url);
        if ($referer !== null) {
            $this->request_context_headers['Referer'] = $referer;
        }
        $this->state_dir = Utils::trim_right_slash($state_dir, Utils::native_path_format());
        $this->filesystem_root = Utils::trim_right_slash($filesystem_root, Utils::native_path_format());
        $remote_state_directory = $selected_remote_state_directory === null
            ? self::remote_state_directory_path(
                $this->remote_reprint_api_url,
                $this->state_dir
            )
            : Utils::trim_right_slash($selected_remote_state_directory, Utils::native_path_format());
        $this->remote_state_directory = $remote_state_directory;
        $this->pull_state_directory = wp_join_unix_paths($remote_state_directory, "pull");
        $this->local_index_file = wp_join_unix_paths($remote_state_directory, "local_index.jsonl");
        $this->pull_state_file = wp_join_unix_paths($this->pull_state_directory, "state.json");
        $this->remote_index_file = wp_join_unix_paths($this->pull_state_directory, "remote-index.jsonl");
        $this->pull_index_wal_path =
            wp_join_unix_paths($this->pull_state_directory, "index.wal");
        $this->next_remote_index_file =
            wp_join_unix_paths($this->pull_state_directory, "remote-index.next.jsonl");
        $this->mapped_remote_index_file =
            wp_join_unix_paths($this->pull_state_directory, "remote-index.local-map.jsonl");
        $this->fetch_list_file =
            wp_join_unix_paths($this->pull_state_directory, "fetch-list.jsonl");
        $this->fetch_list_replacement_file =
            wp_join_unix_paths($this->pull_state_directory, "fetch-list.jsonl.new");
        $this->audit_log_file = wp_join_unix_paths($this->state_dir, "audit.log");
        $this->volatile_files_file = wp_join_unix_paths($this->pull_state_directory, "volatile-files.json");
        $this->deferred_symlinks_file = wp_join_unix_paths($this->pull_state_directory, "deferred-symlinks.jsonl");
        $this->progress_reporter = new ProgressReporter(
            wp_join_unix_paths($this->state_dir, "progress.json")
        );

        // Detect TTY for progress display and terminal colors. In stdout mode
        // this is re-evaluated against STDERR in run() once the output mode is
        // known.
        $this->is_tty = reprint_stream_is_terminal(STDOUT);
        $this->progress_fd = STDOUT;
        $this->progress = new TerminalProgress($this->is_tty, $this->progress_fd);
        $this->pull = new Pull($this, $this->progress);

        // Create directories
        if (!is_dir($this->pull_state_directory)) {
            if (!mkdir($this->pull_state_directory, 0700, true)) {
                throw new RuntimeException("Failed to create directory: {$this->pull_state_directory}");
            }
        }
        if (!is_dir($this->filesystem_root)) {
            if (!mkdir($this->filesystem_root, 0755, true)) {
                throw new RuntimeException("Failed to create directory: {$this->filesystem_root}");
            }
        }

        $resolved_local_filesystem_root = realpath($this->filesystem_root);
        if ($resolved_local_filesystem_root === false) {
            throw new RuntimeException(
                "Failed to resolve filesystem root path: {$this->filesystem_root}",
            );
        }
        // Windows realpath() returns backslashes; local paths built from the
        // root use the forward-slash spelling of normalize_path().
        $this->filesystem_root = Utils::trim_right_slash($resolved_local_filesystem_root, Utils::native_path_format());

        $this->pull_index_journal = new PullIndexJournal(
            [$this, "audit_log"],
            $this->pull_index_wal_path,
            $this->remote_index_file,
            $this->local_index_file,
            $this->filesystem_root
        );

        $this->state = new PullState();
    }

    /**
     * Refuses a remote Reprint API URL that no command can use.
     *
     * A URL such as example.com/?reprint-api makes cURL guess HTTP. Require
     * an explicit HTTP or HTTPS scheme before creating state or making requests.
     *
     * For example, appending &endpoint=preflight to /?reprint-api#section
     * puts the endpoint after #, where cURL treats it as a URL fragment and
     * never sends it. The server would receive /?reprint-api with no endpoint.
     * Reject fragments before creating state, for pull and push alike.
     *
     * @param string $remote_reprint_api_url Remote Reprint API URL as supplied.
     * @param bool   $allow_http             Whether an unencrypted http:// URL is accepted.
     * @throws InvalidArgumentException When the URL lacks an HTTP(S) prefix, uses HTTP without permission, or contains a fragment.
     */
    public static function validate_remote_reprint_api_url(string $remote_reprint_api_url, bool $allow_http): void
    {
        // Local-only commands can select saved state without a remote URL.
        if ($remote_reprint_api_url === '') {
            return;
        }
        if (
            strncasecmp($remote_reprint_api_url, 'https://', 8) !== 0
            && strncasecmp($remote_reprint_api_url, 'http://', 7) !== 0
        ) {
            throw new InvalidArgumentException(
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The scheme describes rejected CLI input, never HTML output.
                'The remote Reprint API URL must start with https:// or http://; observed scheme ' .
                json_encode(parse_url($remote_reprint_api_url, PHP_URL_SCHEME)) . '. ' .
                'Provide a full URL such as https://example.com/?reprint-api.'
            );
        }
        if (!$allow_http && strncasecmp($remote_reprint_api_url, 'http://', 7) === 0) {
            throw new InvalidArgumentException(
                'The remote Reprint API URL you provided uses HTTP. '
                . 'HTTP is unencrypted, so transferring a site over it can expose its data, including passwords, to eavesdropping. '
                . 'Provide an HTTPS URL, or pass --insecure to accept this risk.'
            );
        }
        if (strpos($remote_reprint_api_url, '#') !== false) {
            $masked_remote_reprint_api_url = self::mask_url_credentials($remote_reprint_api_url);
            throw new InvalidArgumentException(
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI option error, not HTML.
                'The remote Reprint API URL must not contain a fragment: ' . $masked_remote_reprint_api_url . '. ' .
                'Remove # and everything after it. URL fragments are not sent to the server; ' .
                'the endpoint Reprint appends there would not reach the server either.'
            );
        }
    }

    /**
     * Return the number of entries in the remote index.
     */
    public function remote_index_entry_count(): int
    {
        if (!is_file($this->remote_index_file)) {
            return 0;
        }
        $remote_index_file_handle = fopen($this->remote_index_file, "r");
        if (!$remote_index_file_handle) {
            return 0;
        }
        $remote_index_entry_count = 0;
        while (fgets($remote_index_file_handle) !== false) {
            $remote_index_entry_count++;
        }
        fclose($remote_index_file_handle);
        return $remote_index_entry_count;
    }

    /**
     * Log to audit file (always) and optionally to console.
     *
     * @param string $message Message to log
     * @param bool $to_console Whether to also output to console (respects verbose mode)
     */
    public function audit_log(string $message, bool $to_console = true): void
    {
        $timestamp = date("Y-m-d H:i:s");
        $log_line = "[{$timestamp}] {$message}\n";

        if (!$this->state_directory_released && $this->audit_log_handle_path !== $this->audit_log_file) {
            // New logs start private; tighten older logs before appending.
            $previous_umask = umask(0077);
            try {
                if (is_file($this->audit_log_file) && !chmod($this->audit_log_file, 0600)) {
                    throw new RuntimeException("Failed to set audit log permissions: {$this->audit_log_file}");
                }
                // If the log cannot be opened, this line is lost and the next line tries again.
                $this->audit_log_handle = fopen($this->audit_log_file, 'ab') ?: null;
                $this->audit_log_handle_path = $this->audit_log_handle ? $this->audit_log_file : null;
            } finally {
                umask($previous_umask);
            }
        }
        if ($this->audit_log_handle) {
            fwrite($this->audit_log_handle, $log_line);
        }

        // Output to console if verbose mode or if explicitly requested
        if ($to_console && $this->verbose_mode) {
            fwrite($this->progress_fd, "[{$timestamp}] " . TerminalProgress::escape_text($message) . "\n");
        }
    }

    /** Mark a pull pipeline stage as completed in state. */
    public function mark_pull_stage_complete(string $stage, string $pipeline = 'pull', array $stage_sequence = []): void
    {
        $this->get_state()->pull_pipeline->started_by_command = $pipeline;
        $this->get_state()->pull_pipeline->last_completed_stage = $stage;
        if ($stage_sequence !== []) {
            $this->get_state()->pull_pipeline->stage_sequence = $stage_sequence;
        }
        $this->save_state();
    }

    /** Mark the pull pipeline as fully complete in state. */
    public function mark_pull_complete(string $pipeline = 'pull'): void
    {
        $this->get_state()->pull_pipeline->started_by_command = $pipeline;
        $this->get_state()->pull_pipeline->has_completed_once = true;
        $this->get_state()->active_resumable_command->completion_state = 'complete';
        $this->save_state();
    }

    /**
     * Resolve file-selection options after preflight is available.
     */
    public function prepare_files_pull_options(array $options, bool $assert_remap = true): void
    {
        $remap_raw = $options["remap"] ?? [];
        if (!empty($remap_raw)) {
            $this->resolved_path_mappings = $this->resolve_remap($remap_raw);
        }

        $include_raw = $options["include"] ?? $options["only"] ?? [];
        if (is_string($include_raw)) {
            $include_raw = [$include_raw];
        }
        $excluded_raw = $options["exclude"] ?? [];
        if (is_string($excluded_raw)) {
            $excluded_raw = [$excluded_raw];
        }

        if ($this->filter === "essential-files") {
            $excluded_raw[] = ":wp-uploads:";
        } elseif ($this->filter === "skipped-earlier") {
            $include_raw[] = ":wp-uploads:";
        }

        foreach (["include" => $include_raw, "exclude" => $excluded_raw] as $option_name => $raw_sources) {
            foreach ($raw_sources as $raw_source) {
                if (!is_string($raw_source) || strpos($raw_source, ":wp-core:") !== 0) {
                    continue;
                }
                if ($raw_source !== ":wp-core:") {
                    throw new InvalidArgumentException(
                        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI option error, not HTML.
                        ":wp-core: selects WordPress core as a whole and cannot be followed by a path; received --{$option_name}={$raw_source}."
                    );
                }
            }
        }

        $this->pull_only_files_with_path_prefixes = [];
        $this->pull_wp_core_abspath = null;
        $this->pull_only_files_with_path_prefixes_selected_in_full = [];
        $this->pull_wp_core_directory_prefixes = [];
        $this->pull_excluded_files_with_path_prefixes = [];
        $this->pull_excluded_wp_core_abspath = null;
        $without_wp_core = static function (array $raw_sources): array {
            return array_values(array_filter(
                $raw_sources,
                static function ($raw_source): bool {
                    return $raw_source !== ":wp-core:";
                }
            ));
        };
        $include_raw_without_wp_core = $without_wp_core($include_raw);
        $excluded_raw_without_wp_core = $without_wp_core($excluded_raw);
        $includes_wp_core = count($include_raw_without_wp_core) !== count($include_raw);
        $excludes_wp_core = count($excluded_raw_without_wp_core) !== count($excluded_raw);
        if ($includes_wp_core && $excludes_wp_core) {
            throw new InvalidArgumentException(
                ":wp-core: cannot be both included and excluded; received --include=:wp-core: and --exclude=:wp-core:."
            );
        }
        if ($includes_wp_core || $excludes_wp_core) {
            $abspath = $this->remote_path_tokens()["abspath"];
            if ($abspath === null) {
                throw new InvalidArgumentException(
                    "Cannot resolve token \":wp-core:\": ABSPATH is not available in preflight data. Run preflight first."
                );
            }
            $state = $this->get_state();
            $wp_admin_path = $this->clean_preflight_path($state->get('preflight.database.wp.paths_urls.wp_admin_path'))
                ?? wp_join_unix_paths($abspath, "wp-admin");
            $wp_includes_path = $this->clean_preflight_path($state->get('preflight.database.wp.paths_urls.wp_includes_path'))
                ?? wp_join_unix_paths($abspath, "wp-includes");
            if ($excludes_wp_core) {
                // Exclusions are applied by the client, so the server indexes
                // core as usual. wp-admin and wp-includes are ordinary prefixes;
                // is_selected_for_pulling() excludes the entries directly under
                // ABSPATH by name.
                $excluded_raw = array_merge($excluded_raw_without_wp_core, [$wp_admin_path, $wp_includes_path]);
                $this->pull_excluded_wp_core_abspath = $abspath;
            } else {
                $this->pull_only_files_with_path_prefixes_selected_in_full = $this->resolve_remote_paths(
                    array_merge($include_raw_without_wp_core, [$wp_admin_path, $wp_includes_path]),
                    "include"
                );
                $this->pull_wp_core_directory_prefixes = $this->resolve_remote_paths(
                    [$wp_admin_path, $wp_includes_path],
                    "include"
                );
                // The server indexes ABSPATH whole; is_selected_for_pulling()
                // pulls only its core entries.
                $this->pull_wp_core_abspath = $abspath;
                $this->pull_only_files_with_path_prefixes = $this->resolve_remote_paths(
                    array_merge($this->pull_only_files_with_path_prefixes_selected_in_full, [$abspath]),
                    "include"
                );
            }
        }
        if (!$includes_wp_core && !empty($include_raw)) {
            $this->pull_only_files_with_path_prefixes =
                $this->resolve_remote_paths($include_raw, "include");
        }
        if (!empty($excluded_raw)) {
            $this->pull_excluded_files_with_path_prefixes =
                $this->resolve_remote_paths($excluded_raw, "exclude");
        }
        $this->excluded_plugins = $this->get_excluded_plugins();

        if ($assert_remap) {
            $this->assert_resolved_path_mappings_consistent();
            $this->resolve_new_site_url_option($options);
            $url_mapping = [];
            foreach ($options['rewrite_url'] ?? [] as [$source_url, $target_url]) {
                $url_mapping[$source_url] = $target_url;
            }
            ksort($url_mapping, SORT_STRING);
            $saved_mapping = $this->get_state()->css_url_mapping;
            if ($saved_mapping !== null && $url_mapping !== [] && $saved_mapping !== $url_mapping) {
                throw new RuntimeException(
                    'Cannot change CSS URL mappings while reusing the remote file index. '
                    . 'Use the original URL mappings, or a new --state-dir and empty --fs-root.'
                );
            }
            if ($saved_mapping === null) {
                if ($url_mapping !== [] && is_file($this->remote_index_file) && filesize($this->remote_index_file) > 0) {
                    throw new RuntimeException(
                        'CSS URL rewriting requires a fresh file download. '
                        . 'Use a new --state-dir and empty --fs-root.'
                    );
                }
                $this->get_state()->css_url_mapping = $url_mapping;
                $this->save_state();
            }
        }

        $this->remote_to_local_path_mapper = null;
    }

    /**
     * Log the executed command and full argv to the audit log.
     * Called from the CLI entry point before run() so the invocation
     * is captured even if run() throws early.
     *
     * @param string       $command Normalized CLI command name.
     * @param list<string> $argv    Raw command arguments.
     */
    public function audit_log_argv(string $command, array $argv): void
    {
        // Mask the positional remote URL to avoid logging secrets embedded in query strings.
        $masked = $argv;
        if (isset($masked[2]) && strpos($masked[2], '-') !== 0) {
            $masked[2] = self::mask_url_credentials($masked[2]);
        }
        foreach ($masked as $argument_index => $argument) {
            if (!is_string($argument)) {
                continue;
            }
            if (strpos($argument, '--secret=') === 0) {
                $masked[$argument_index] = '--secret=***';
            }
            if (strpos($argument, '--source-pass=') === 0) {
                $masked[$argument_index] = '--source-pass=***';
            }
            if (strpos($argument, '--target-pass=') === 0) {
                $masked[$argument_index] = '--target-pass=***';
            }
            if (strpos($argument, '--mysql-password=') === 0) {
                $masked[$argument_index] = '--mysql-password=***';
            }
        }
        $this->audit_log(
            "COMMAND | {$command} | argv=" . implode(' ', $masked),
            false
        );
    }

    /**
     * Load the volatile files tracker from disk.
     *
     * @return array<string, int> Map of path => change count
     */
    private function load_volatile_files(): array
    {
        if (!file_exists($this->volatile_files_file)) {
            return [];
        }
        $json = file_get_contents($this->volatile_files_file);
        if ($json === false) {
            return [];
        }
        $data = json_decode($json, true);
        return is_array($data) ? $data : [];
    }

    /**
     * Save the volatile files tracker to disk.
     * Deletes the file if the array is empty.
     */
    private function save_volatile_files(array $files): void
    {
        if (empty($files)) {
            if (file_exists($this->volatile_files_file)) {
                @unlink($this->volatile_files_file);
            }
            return;
        }
        $json = json_encode($files, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return; // Don't corrupt the file
        }
        file_put_contents($this->volatile_files_file, $json . "\n");
    }

    /**
     * Record that a file changed during streaming.
     * Increments the change counter for the given path.
     */
    private function record_volatile_file(string $path): void
    {
        $files = $this->load_volatile_files();
        $count = ($files[$path] ?? 0) + 1;
        $files[$path] = $count;
        $this->save_volatile_files($files);
        $this->audit_log("VOLATILE | path={$path} | count={$count}");
    }

    /**
     * Clear a file from the volatile tracker after a successful download.
     */
    private function clear_volatile_file(string $path): void
    {
        $files = $this->load_volatile_files();
        if (!isset($files[$path])) {
            return;
        }
        unset($files[$path]);
        $this->save_volatile_files($files);
        $this->audit_log("VOLATILE CLEARED | path={$path}");
    }

    /**
     * Report volatile files to the user at sync completion.
     */
    private function report_volatile_files(): void
    {
        $files = $this->load_volatile_files();
        if (empty($files)) {
            return;
        }

        $count = count($files);
        $this->audit_log(
            sprintf("VOLATILE SUMMARY | %d file(s) changed during sync", $count),
            true,
        );

        $this->progress->show_lifecycle_line("{$count} file(s) changed during sync and need re-syncing (run files-pull again):\n");

        foreach ($files as $path => $changes) {
            $suffix = $changes >= 3
                ? " (changed {$changes} times — may be too volatile to sync)"
                : " (changed {$changes} time" . ($changes > 1 ? "s" : "") . ")";
            $this->audit_log("  VOLATILE FILE | path={$path} | count={$changes}");
            $this->progress->show_lifecycle_line("  " . TerminalProgress::escape_text($path) . "{$suffix}\n");
        }

        $this->output_progress(
            [
                "type" => "volatile_files",
                "files" => $files,
                "count" => $count,
                "message" => "{$count} file(s) changed during sync and need re-syncing (run files-pull again)",
            ],
            true,
        );
    }

    /**
     * Emit a preserve-local skip event to both TTY progress line and JSONL.
     */
    private function emit_skip_progress(string $path): void
    {
        $this->progress->show_progress_line("[skip] " . $this->display_path($path));
        $this->output_progress([
            "type" => "skip",
            "path" => $path,
            "message" => "[skip] " . $path,
        ], true);
    }

    /**
     * Runs one Reprint command while holding the state directory's process lock.
     *
     * CLI callers pass the lock acquired before local push state setup and
     * audit logging.
     * Direct callers may omit it; this method then acquires the lock before
     * reading or writing command state. A supplied lock remains caller-owned.
     *
     * @param array $options Options:
     *   - command: Required. One of the entries in self::COMMANDS.
     *   - abort: Optional. Clear state for the command and exit immediately
     *   - verbose: Optional. Enable verbose output
     *   - progress: Optional progress output mode: auto, tty, jsonl, or compact
     * @param ReprintProcessLock|null $process_lock Optional lock already held
     *                                               for this state directory.
     */
    public function run(
        array $options = [],
        ?ReprintProcessLock $process_lock = null
    ): void
    {
        $lock_acquired_by_run = $process_lock === null;
        $process_lock = $process_lock ?? new ReprintProcessLock($this->state_dir);
        if (!$process_lock->is_held()) {
            throw new InvalidArgumentException(
                'ImportClient requires a held Reprint process lock.'
            );
        }
        // This command owns the state directory again, even if an earlier
        // pull on this client handed it to a server.
        $this->process_lock = $process_lock;
        $this->state_directory_released = false;
        try {
            $this->run_command($options, $process_lock);
        } finally {
            // The client may outlive the command or run another one, so the
            // lock is held only while this command runs.
            $this->process_lock = null;
            if ($lock_acquired_by_run) {
                $process_lock->close();
            }
        }
    }

    /**
     * Runs one command for run() while the caller holds the process lock.
     *
     * @param array              $options      Options documented on run().
     * @param ReprintProcessLock $process_lock Lock held for this state directory.
     */
    private function run_command(array $options, ReprintProcessLock $process_lock): void
    {
        $this->verbose_mode = $options["verbose"] ?? false;
        $this->progress->set_verbose_mode($this->verbose_mode);
        $this->follow_symlinks = $options["follow_symlinks"] ?? true;
        $this->extra_directory = $options["extra_directory"] ?? null;
        if (isset($options["fs_root_nonempty_behavior"])) {
            $this->fs_root_nonempty_behavior = $options["fs_root_nonempty_behavior"];
            if (!in_array($this->fs_root_nonempty_behavior, ['error', 'preserve-local'])) {
                throw new InvalidArgumentException(
                    "Invalid --on-fs-root-nonempty value: {$this->fs_root_nonempty_behavior}. " .
                        "Valid values: error, preserve-local",
                );
            }
        }
        $command = $options["command"] ?? null;

        // Map accepted command aliases to the canonical command names.
        static $command_aliases = [
            "files-sync" => "files-pull",
            "db-sync" => "db-pull",
            "flat-document-root" => "flat-docroot",
            "flatten-docroot" => "flat-docroot",
            "import-metadata" => "pull-metadata",
        ];
        if ($command && isset($command_aliases[$command])) {
            $command = $command_aliases[$command];
        }

        $abort = $options["abort"] ?? false;
        $this->pipeline_step = $options["pipeline_step"] ?? null;
        $this->pipeline_steps = $options["pipeline_steps"] ?? null;

        if (!$command) {
            throw new InvalidArgumentException(
                "Command is required. Valid commands: " . implode(", ", self::COMMANDS),
            );
        }

        if (!in_array($command, self::COMMANDS, true)) {
            throw new InvalidArgumentException(
                "Invalid command: {$command}. Valid commands: " . implode(", ", self::COMMANDS),
            );
        }

        $progress_output_mode = $options['progress'] ?? 'auto';
        if (
            !is_string($progress_output_mode)
            || !in_array($progress_output_mode, self::PROGRESS_OUTPUT_MODES, true)
        ) {
            $invalid_progress_output_mode = is_string($progress_output_mode)
                ? $progress_output_mode
                : gettype($progress_output_mode);
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI option errors are not HTML.
            throw new InvalidArgumentException(
                "Invalid --progress value: {$invalid_progress_output_mode}. Valid values: "
                . implode(', ', self::PROGRESS_OUTPUT_MODES)
            );
        }
        if ($this->verbose_mode && $progress_output_mode !== 'auto') {
            throw new InvalidArgumentException(
                "{$command} does not accept --verbose with --progress={$progress_output_mode}. "
                . 'Use --progress=auto with --verbose.'
            );
        }
        // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        $this->progress_output_mode = $progress_output_mode;
        $this->last_compact_stage = null;
        $this->last_compact_counters = [];
        $this->last_compact_progress_time = 0;
        $this->progress->set_terminal_output_enabled($this->uses_terminal_progress());

        // Local runtime cleanup is recorded in pull state. Read it for diff
        // exclusions as well as push; neither command changes the pull selection.
        if ($command === "files-diff") {
            if (is_file($this->pull_index_wal_path)) {
                throw new RuntimeException(
                    "Finish or abort the interrupted files-pull before running files-diff."
                );
            }
            $this->state = $this->load_state();
            $this->run_files_diff($options);
            return;
        }
        if ($command === "db-push") {
            $this->state = $this->load_state_with_request_context();
            $this->run_db_push($options);
            return;
        }
        if ($command === "files-push") {
            if ($abort) {
                $options['insecure'] = $this->insecure;
                $context = $options['files_push_context'] ?? self::prepare_files_push_context(
                    $this->remote_reprint_api_url,
                    $this->state_dir,
                    $this->filesystem_root,
                    $options
                );
                $push_state_directory = $context['push_state_directory'];
                // Local abort does not read sender JSON or contact the target.
                // Keep the completed local index and all pull state unchanged.
                $this->remove_local_plan_directory(wp_join_unix_paths($push_state_directory, 'plan'));
                foreach (['excluded_paths.json', 'excluded_paths.json.tmp', 'sender.json.tmp', 'sender.json'] as $state_file) {
                    $state_path = wp_join_unix_paths($push_state_directory, $state_file);
                    if (is_file($state_path) && !unlink($state_path)) {
                        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Reports a local cleanup path to the CLI, not HTML.
                        throw new RuntimeException('Failed to remove local files-push state: ' . $state_path . '.');
                    }
                }
                $this->audit_log('ABORT files-push | Local sender state and plan cleared.');
                $this->progress->show_lifecycle_line("Local files-push state cleared; target unchanged.\n");
                $this->output_progress(['status' => 'aborted', 'message' => 'Local files-push state cleared; target unchanged.']);
                return;
            }
            if (is_file($this->pull_index_wal_path)) {
                throw new RuntimeException(
                    "Finish or abort the interrupted files-pull before running files-push."
                );
            }
            // files-push reads preflight to locate the remote document root,
            // but its lifecycle never writes pull state.
            $this->state = $this->load_state_with_request_context();
            $this->require_preflight();
            $this->run_files_push($options, $process_lock);
            return;
        }

        if (array_key_exists("include_host_plugins", $options) && !is_bool($options["include_host_plugins"])) {
            throw new InvalidArgumentException(
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Reports a CLI/library option type, not HTML.
                "include_host_plugins must be a boolean; received " . gettype($options["include_host_plugins"]) . "."
            );
        }

        // High-level pulls persist resume state before they enter the stage
        // runner. Reject invalid options first so a typo does not leave behind
        // state that looks like an interrupted pull.
        if (in_array($command, ["pull", "pull-db"], true)) {
            $this->pull->assert_options_valid_before_state_write($command, $options);
        }

        $this->state = $this->load_state_with_request_context();

        // Resolve the credential before any option is saved to state: a run
        // that stops here must not change what the next run does.
        // --abort clears local state and never signs a request.
        $signs_remote_requests = !$abort && in_array($command, self::REMOTE_COMMANDS, true);
        $this->initialize_credential($signs_remote_requests, $options);

        // A remote command with no credential never sends a request. Every
        // remote command signs with the same key.pem, but only pull and keygen
        // create one: pull does it here so a first run ends with the key to
        // enroll, and every other command says which keygen command to run.
        if ($signs_remote_requests && $this->credential['scheme'] === null) {
            if ($command === 'pull') {
                $generated = self::generate_key_file(
                    self::key_file_path($this->remote_reprint_api_url, $this->state_dir),
                    false
                );
                $enrollment_instructions = self::format_enrollment_instructions($generated, true, true);
                // Only the terminal presentation prints the text. JSONL and
                // compact output stay parseable: the command report below
                // carries the key and the same text in its message field.
                $this->progress->print_line($enrollment_instructions);
                if ($this->verbose_mode) {
                    // Verbose terminal output shows JSONL records and no command report.
                    $this->output_progress(['status' => 'enrollment_needed', 'message' => $enrollment_instructions], true);
                }
                // The command report would otherwise call this stop an error with no message.
                $this->command_report_details = [
                    'status' => 'enrollment_needed',
                    'message' => $enrollment_instructions,
                    'key_id' => $generated['key_id'],
                    'key_path' => $generated['path'],
                    'public_key' => $generated['public_key'],
                ];
                $this->exit_code = self::EXIT_CODE_ENROLLMENT_NEEDED;
                return;
            }
            throw new InvalidArgumentException(
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI guidance with local paths, never HTML.
                self::no_credential_message($this->remote_reprint_api_url, $this->state_dir)
            );
        }

        // Exit 3 ends one retry cycle. A later CLI run gets a fresh allowance
        // after at least three failures, including a process stopped during
        // the third HTTP 429 wait.
        if (
            $this->state->consecutive_interrupted_responses >=
            self::MAX_CONSECUTIVE_INTERRUPTED_RESPONSES
        ) {
            $this->state->consecutive_interrupted_responses = 0;
            $this->save_state();
        }

        if ($command === "pull-metadata") {
            $this->run_pull_metadata();
            return;
        }

        /**
         * Keep file selection and db-apply on the same saved setting.
         * apply-runtime selects cleanup for its invocation, independently.
         * Changing the saved choice mid-pull would combine an index built with
         * one exclusion list with db-apply using another. Check both the command
         * and the pipeline: files-pull can be complete while db-apply is pending.
         * --abort allows a new choice for the next run.
         */
        if (
            $command !== "apply-runtime"
            && isset($options["include_host_plugins"])
            && $options["include_host_plugins"] !== $this->get_state()->include_host_plugins
        ) {
            $checkpoint = $this->get_state()->active_resumable_command;
            $pipeline = $this->get_state()->pull_pipeline;
            if (
                !$abort
                && (
                    ( $checkpoint->command_name !== null && $checkpoint->completion_state !== "complete" )
                    || (
                        $pipeline->started_by_command !== null
                        && $pipeline->stage_sequence !== []
                        && $pipeline->last_completed_stage !== end($pipeline->stage_sequence)
                    )
                )
            ) {
                throw new RuntimeException(
                    "Cannot change --include-host-plugins/--exclude-host-plugins while a pull is in progress. " .
                    "Finish the current pull or use --abort first."
                );
            }
            $this->get_state()->include_host_plugins = $options["include_host_plugins"];
            $this->save_state();
        }

        if (in_array($command, ["pull", "pull-files", "files-pull"], true)) {
            $requested_files_pull_mode = $options["files_pull_mode"] ?? null;
            if (
                $requested_files_pull_mode !== null
                && !in_array($requested_files_pull_mode, ["mirror", "catch-up"], true)
            ) {
                throw new InvalidArgumentException(
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI option value, never HTML.
                    "Invalid --mode value: {$requested_files_pull_mode}. Valid values: mirror, catch-up"
                );
            }
            $saved_files_pull_mode = $this->get_state()->files_pull_mode;
            if (
                !$abort
                && $requested_files_pull_mode !== null
                && $requested_files_pull_mode !== $saved_files_pull_mode
                && $this->get_state()->active_resumable_command->command_name === "files-pull"
            ) {
                throw new RuntimeException(
                    "Cannot change --mode after files-pull starts. Use --abort first."
                );
            }
            $this->files_pull_mode =
                $requested_files_pull_mode ?? $saved_files_pull_mode;

            // The constructor has created the state directory. Resolve that
            // existing path before interpreting parent segments around aliases.
            $absolute_state_directory = realpath($this->state_dir);
            if ($absolute_state_directory === false) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Local filesystem path shown as CLI text, not HTML.
                throw new RuntimeException("Failed to resolve state directory: {$this->state_dir}");
            }
            if (
                !$abort
                && Utils::relative_path_under(
                    Utils::normalize_path_separators($absolute_state_directory, Utils::native_path_format()),
                    Utils::normalize_path_separators($this->filesystem_root, Utils::native_path_format())
                ) !== null
            ) {
                throw new InvalidArgumentException(
                    "File pulls require --state-dir to be outside --fs-root."
                );
            }
            $this->get_state()->files_pull_mode = $this->files_pull_mode;
        }

        // Persist follow_symlinks in state so it survives across invocations.
        // If explicitly set on CLI, store it.  Otherwise, restore from persisted state.
        if (isset($options["follow_symlinks"])) {
            $this->get_state()->follow_symlinks = $this->follow_symlinks;
            $this->save_state();
        } elseif (isset($this->get_state()->follow_symlinks)) {
            $this->follow_symlinks = $this->get_state()->follow_symlinks;
        }

        if (isset($options["local_followed_symlinks_root"])) {
            $this->local_followed_symlinks_root = $this->resolve_local_followed_symlinks_root($options["local_followed_symlinks_root"]);
            $this->follow_symlinks = true;
            $this->get_state()->follow_symlinks = true;
            $this->save_state();
        }

        // Persist fs_root_nonempty_behavior in state so it survives across invocations.
        // 'preserve-local' preserves existing local files instead of overwriting
        // them, and gracefully skips non-writable directories.
        if (isset($options["fs_root_nonempty_behavior"])) {
            $this->get_state()->fs_root_nonempty_behavior = $this->fs_root_nonempty_behavior;
            $this->save_state();
        } else {
            $this->fs_root_nonempty_behavior = $this->get_state()->fs_root_nonempty_behavior ?? 'error';
        }

        // Persist the path-filter preset in state so it survives across resume cycles.
        //
        //   --filter=none             download everything (default)
        //   --filter=essential-files   skip uploads, download code/config/themes/plugins
        //   --filter=skipped-earlier   download only uploads
        //
        // Changing the filter mid-flight is not allowed.  The user must either
        // start fresh (--abort) or finish the current sync before switching.
        if (isset($options["filter"])) {
            $next = $options["filter"];
            if (
                in_array($command, ["pull", "pull-files"], true) &&
                !in_array($next, ["none", "essential-files"], true)
            ) {
                throw new InvalidArgumentException(
                    "Invalid --filter value for {$command}: {$next}. " .
                        "Valid values: none, essential-files",
                );
            }
            $prev = $this->get_state()->filter ?? null;
            $status = $this->get_state()->active_resumable_command->completion_state ?? null;
            $is_mid_flight =
                $prev !== null &&
                $prev !== $next &&
                $status !== null &&
                $status !== "complete";
            if ($is_mid_flight) {
                throw new RuntimeException(
                    "Cannot change --filter from '{$prev}' to '{$next}' while a sync is in progress. " .
                        "Finish the current sync or use --abort to start over.",
                );
            }
            if ($prev !== null && $prev !== $next && $status === "complete") {
                // A completed path selection can be followed by a different
                // selection as a fresh delta against the shared remote index.
                $this->clear_files_pull_progress();
            }
            $this->filter = $next;
            $this->get_state()->filter = $this->filter;
            $this->save_state();
        } elseif (isset($this->get_state()->filter)) {
            $this->filter = $this->get_state()->filter;
        }

        // Persist a configured packet ceiling across resume invocations.
        // Direct MySQL output queries the live target when none was configured.
        if (isset($options["max_allowed_packet"])) {
            $this->max_allowed_packet = (int) $options["max_allowed_packet"];
            $this->get_state()->max_allowed_packet = $this->max_allowed_packet;
            $this->save_state();
        } elseif (isset($this->get_state()->max_allowed_packet)) {
            $this->max_allowed_packet = (int) $this->get_state()->max_allowed_packet;
        }

        if (in_array($command, ["pull", "pull-db"], true)) {
            $options["sql_output"] = "file";
        }

        // Persist sql_output_mode in state so it survives across resume invocations.
        // The password is NOT persisted — it must be supplied on every run (or via
        // the MYSQL_PASSWORD environment variable).
        if (isset($options["sql_output"])) {
            $mode = $options["sql_output"];
            if (!in_array($mode, ["file", "stdout", "mysql"])) {
                throw new InvalidArgumentException(
                    "Invalid --sql-output mode: {$mode}. Valid modes: file, stdout, mysql",
                );
            }
            $this->sql_output_mode = $mode;
            $this->get_state()->sql_output = $mode;
        } elseif (isset($this->get_state()->sql_output)) {
            $this->sql_output_mode = $this->get_state()->sql_output;
        }

        // In stdout mode, SQL goes to STDOUT, so progress/status output must
        // go to STDERR to keep the streams separate.
        if ($this->sql_output_mode === "stdout") {
            $this->progress_fd = STDERR;
            $this->is_tty = reprint_stream_is_terminal(STDERR);
            $this->progress->set_progress_fd($this->progress_fd);
            $this->progress->set_terminal_output_enabled($this->uses_terminal_progress());
        }

        // MySQL connection parameters for --sql-output=mysql.
        if (isset($options["mysql_host"])) {
            $this->mysql_host = $options["mysql_host"];
            $this->get_state()->mysql_host = $this->mysql_host;
        } elseif (isset($this->get_state()->mysql_host)) {
            $this->mysql_host = $this->get_state()->mysql_host;
        }

        if (isset($options["mysql_port"])) {
            $this->mysql_port = (int) $options["mysql_port"];
            $this->get_state()->mysql_port = $this->mysql_port;
        } elseif (isset($this->get_state()->mysql_port)) {
            $this->mysql_port = (int) $this->get_state()->mysql_port;
        }

        if (isset($options["mysql_user"])) {
            $this->mysql_user = $options["mysql_user"];
            $this->get_state()->mysql_user = $this->mysql_user;
        } elseif (isset($this->get_state()->mysql_user)) {
            $this->mysql_user = $this->get_state()->mysql_user;
        }

        if (isset($options["mysql_database"])) {
            $this->mysql_database = $options["mysql_database"];
            $this->get_state()->mysql_database = $this->mysql_database;
        } elseif (isset($this->get_state()->mysql_database)) {
            $this->mysql_database = $this->get_state()->mysql_database;
        }

        $this->save_state();

        // Password is never persisted — must be supplied each run or via env.
        if (isset($options["mysql_password"])) {
            $this->mysql_password = $options["mysql_password"];
        } elseif (getenv("MYSQL_PASSWORD") !== false) {
            $this->mysql_password = getenv("MYSQL_PASSWORD");
        }

        // Validate mysql mode requirements.
        if ($this->sql_output_mode === "mysql" && empty($this->mysql_database)) {
            throw new InvalidArgumentException(
                "--mysql-database is required when using --sql-output=mysql",
            );
        }

        $this->initialize_tuner($options);
        // Pull-like commands orchestrate preflight and lower-level stages
        // internally, so they run before the normal command dispatch.
        if (in_array($command, ["pull", "pull-files", "pull-db"], true)) {
            if ($abort) {
                $this->pull->abort($command);
                return;
            }
            try {
                switch ($command) {
                    case "pull":
                        $this->pull->run($options);
                        break;
                    case "pull-files":
                        $this->pull->run_pull_files($options);
                        break;
                    case "pull-db":
                        $this->pull->run_pull_db($options);
                        break;
                }
            } catch (\Exception $e) {
                if ($e instanceof PullFailureReportedException) {
                    $previous = $e->getPrevious();
                    if ($previous instanceof \Exception) {
                        throw $previous;
                    }
                    throw $e;
                }
                $this->output_progress([
                    "status" => "error",
                    "error" => $e->getMessage(),
                    "error_code" => $this->last_error_code,
                    "message" => "Error: " . $e->getMessage(),
                ]);
                $this->write_progress_file($e->getMessage());
                throw $e;
            }
            if ($command === 'pull' && $this->credential['scheme'] === 'key' && ( $this->credential['source'] ?? '' ) === 'state') {
                $key_message =
                    "Key for this site: {$this->credential['path']}\n"
                    . "Deleting the state directory destroys it, so the enrolled Migration Token stops working; Tools > Reprint Server can also remove that Migration Token.";
                // The plain terminal presentation drops JSONL records, so it
                // gets the same text once, below the pull summary.
                $this->progress->print_line("\033[2m{$key_message}\033[0m\n");
                $this->output_progress(['status' => 'info', 'message' => $key_message], true);
            }
            return;
        }

        // preflight fetches a new report; preflight-assert reads the saved one.
        // Both leave the CLI to append a command report, including on exit 3.
        if ($command === "preflight") {
            try {
                $this->run_preflight();
            } catch (RetryLaterException $e) {
                $this->output_progress([
                    "status" => "error",
                    "error" => $e->getMessage(),
                    "error_code" => $this->last_error_code,
                    "message" => "Error: " . $e->getMessage(),
                ] + $this->get_error_details($e), true);
                $this->write_progress_file($e->getMessage());
                throw $e;
            }
            $this->run_preflight_report();
            return;
        }

        if ($command === "preflight-assert") {
            $this->run_preflight_assert();
            return;
        }

        if ($command === "files-list") {
            $this->run_files_list($options["path"] ?? ":wp-content:");
            return;
        }
        if ($command === "files-stats") {
            $this->run_files_stats();
            return;
        }
        if ($command === "flat-docroot") {
            $this->run_flat_document_root($options);
            return;
        }
        if ($command === "merge-wp-content") {
            $this->run_merge_wp_content($options);
            return;
        }
        if ($command === "apply-runtime") {
            $this->run_apply_runtime($options);
            return;
        }
        if ($command === "db-apply") {
            if ($abort) {
                $this->handle_abort($command);
                return;
            }
            try {
                $this->run_db_apply($options);
                $final_status = $this->get_state()->active_resumable_command->completion_state ?? "complete";
                $this->output_progress(["status" => $final_status, "message" => "db-apply {$final_status}"]);
                if ($final_status === "partial") {
                    $this->exit_code = 2;
                }
            } catch (Exception $e) {
                $this->output_progress([
                    "status" => "error",
                    "error" => $e->getMessage(),
                    "error_code" => $this->last_error_code,
                    "message" => "Error: " . $e->getMessage(),
                ]);
                $this->write_progress_file($e->getMessage());
                throw $e;
            }
            return;
        }
        if ($command === "db-rewrite-urls") {
            if ($abort) {
                $this->handle_abort($command);
                return;
            }
            try {
                $this->run_db_rewrite_urls($options);
                $final_status = $this->get_state()->active_resumable_command->completion_state ?? "complete";
                $this->output_progress([
                    "status" => $final_status,
                    "message" => "db-rewrite-urls {$final_status}",
                ]);
                if ($final_status === "partial") {
                    $this->exit_code = 2;
                }
            } catch (Exception $e) {
                $this->output_progress([
                    "status" => "error",
                    "error" => $e->getMessage(),
                    "message" => "Error: " . $e->getMessage(),
                ]);
                $this->write_progress_file($e->getMessage());
                throw $e;
            }
            return;
        }

        // All other commands require a prior preflight run.
        $this->require_preflight();

        if (in_array($command, ["files-pull", "files-index"], true)) {
            $this->prepare_files_pull_options($options, $command === "files-pull" && !$abort);
        }

        // Handle --abort: clear state for the command and exit immediately.
        // To abort a sync, run `<command> --abort` (clears state), then
        // run `<command>` again (starts fresh).
        if ($abort) {
            // @TODO: Co-locate abort for each command with the run_*() method
            //        for that command.
            $this->handle_abort($command);
            return;
        }

        // Dispatch to appropriate command handler
        try {
            switch ($command) {
                case "files-pull":
                    $this->run_files_pull();
                    break;

                case "files-index":
                    $this->run_files_index();
                    break;

                case "db-pull":
                    $this->run_db_sync();
                    break;
                case "db-index":
                    $this->run_db_index();
                    break;
            }

            $final_status = $this->get_state()->active_resumable_command->completion_state ?? "complete";
            $this->output_progress(["status" => $final_status, "message" => "{$command} {$final_status}"]);

            // Exit code 2 signals "partial progress, call me again" so
            // runner scripts can loop on $? without reading the state file.
            if ($final_status === "partial") {
                $this->exit_code = 2;
            }
        } catch (Exception $e) {
            $this->output_progress([
                "status" => "error",
                "error" => $e->getMessage(),
                "error_code" => $this->last_error_code,
                "message" => "Error: " . $e->getMessage(),
            ] + $this->get_error_details($e));
            $this->write_progress_file($e->getMessage());
            throw $e;
        }
    }

    // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- These exceptions contain CLI filesystem paths, never HTML output.
    /**
     * Reports changes between the filesystem root and its local index.
     *
     * files-diff makes no network request. It runs one complete PushPlan
     * against the local index, then
     * streams the finished push and delete lists from the beginning. Every run
     * reports the whole diff, so an interrupted report needs no resume state:
     * running the command again prints the complete report.
     *
     * @param array $options {
     *     Parsed files-diff options.
     *
     *     @type string $files_diff_push_state_directory Local push state directory resolved by the CLI entry point.
     *     @type string $progress                       Effective output mode: `tty` or `jsonl`.
     * }
     * @phpstan-param array<string,mixed> $options
     */
    private function run_files_diff(array $options): void
    {
        $progress_mode = $this->uses_terminal_progress() ? 'tty' : 'jsonl';
        $push_state_directory = $options['files_diff_push_state_directory'] ?? self::resolve_push_state_directory(
            $this->remote_reprint_api_url,
            $this->state_dir,
            $this->filesystem_root,
            'files-diff'
        );
        if (!is_string($push_state_directory)) {
            throw new InvalidArgumentException('files-diff requires its resolved local push state directory.');
        }

        $missing_local_index_message =
            'files-diff requires <remote-state-directory>/local_index.jsonl. '
            . 'files-pull writes it from completed local mutations; files-push '
            . 'writes it after the target finishes applying the push. Use the same '
            . 'remote Reprint API URL and state directory.';

        $plan_directory = wp_join_unix_paths($push_state_directory, 'files-diff-plan');
        try {
            if (!is_file($this->local_index_file)) {
                throw new RuntimeException($missing_local_index_message);
            }

            // Build the complete local-only plan from scratch without target
            // exclusions. An interrupted files-diff discards it and runs it again.
            $this->remove_local_plan_directory($plan_directory);
            if (!mkdir($plan_directory, 0755, true)) {
                throw new RuntimeException('Failed to create the local plan directory: ' . $plan_directory . '.');
            }
            // files-diff covers the whole filesystem root, so prepend the
            // remote document root to the runtime's document-root-relative paths.
            $excluded_paths = [];
            $document_root = $this->get_state()->preflight_record()['data']['runtime']['document_root'] ?? '/';
            foreach ($this->get_state()->apply->remote_paths_removed_from_local_site as $document_root_relative_path) {
                $excluded_paths[] = base64_encode(ltrim(wp_join_unix_paths($document_root, $document_root_relative_path), '/'));
            }
            foreach ($this->local_sqlite_artifact_paths() as $local_absolute_path) {
                $local_relative_path = Utils::relative_path_under($local_absolute_path, $this->filesystem_root);
                if ($local_relative_path !== null) {
                    $excluded_paths[] = base64_encode($local_relative_path);
                }
            }
            $excluded_paths_path = wp_join_unix_paths($plan_directory, 'local_exclusions.json');
            if (file_put_contents($excluded_paths_path, json_encode($excluded_paths, JSON_THROW_ON_ERROR)) === false) {
                throw new RuntimeException('Failed to write local exclusions: ' . $excluded_paths_path . '.');
            }
            $plan = PushPlan::start(
                $plan_directory,
                $this->filesystem_root,
                $this->local_index_file,
                $excluded_paths_path
            );
            try {
                while ($plan->next_step()) {
                    continue;
                }
            } finally {
                $plan->close();
            }

            $type_by_plan_type = [
                'file' => 'file',
                'directory' => 'dir',
                'symlink' => 'link',
            ];
            $red = $progress_mode === 'tty' ? "\033[31m" : '';
            $reset = $red === '' ? '' : "\033[0m";
            $local_paths_to_push_count = 0;
            foreach (
                $this->read_planned_local_paths_to_push($plan->get_local_paths_to_push_path())
                as $entry
            ) {
                if ($progress_mode === 'jsonl') {
                    $line = json_encode([
                        'command' => 'files-diff',
                        'action' => 'push',
                        'path_b64' => $entry['path'],
                        'type' => $type_by_plan_type[$entry['type']],
                        'size' => $entry['size'],
                        'ctime' => $entry['ctime'],
                    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
                } else {
                    $local_path_to_push = base64_decode($entry['path'], true);
                    if ($local_path_to_push === false) {
                        throw new RuntimeException('Failed to decode a path in the completed local paths-to-push list.');
                    }
                    $line = $red
                        . 'modified: '
                        . $this->format_files_diff_path($local_path_to_push)
                        . $reset
                        . "\n";
                }
                if (fwrite($this->progress_fd, $line) !== strlen($line)) {
                    throw new RuntimeException('Failed to write the files-diff result.');
                }
                ++$local_paths_to_push_count;
            }

            $local_paths_to_delete_count = 0;
            foreach (
                $this->read_planned_local_paths_to_delete($plan->get_local_paths_to_delete_path())
                as $local_path_to_delete
            ) {
                $line = $progress_mode === 'jsonl'
                    ? json_encode([
                        'command' => 'files-diff',
                        'action' => 'delete',
                        'path_b64' => base64_encode($local_path_to_delete),
                    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n"
                    : $red
                        . 'deleted: '
                        . $this->format_files_diff_path($local_path_to_delete)
                        . $reset
                        . "\n";
                if (fwrite($this->progress_fd, $line) !== strlen($line)) {
                    throw new RuntimeException('Failed to write the files-diff result.');
                }
                ++$local_paths_to_delete_count;
            }

            if ($progress_mode === 'jsonl') {
                $line = json_encode([
                    'command' => 'files-diff',
                    'status' => 'complete',
                    'local_paths_to_push' => $local_paths_to_push_count,
                    'local_paths_to_delete' => $local_paths_to_delete_count,
                ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
                if (fwrite($this->progress_fd, $line) !== strlen($line)) {
                    throw new RuntimeException('Failed to write the files-diff result.');
                }
            }
            if (!fflush($this->progress_fd)) {
                throw new RuntimeException('Failed to flush the files-diff result.');
            }
        } finally {
            $this->remove_local_plan_directory($plan_directory);
        }
    }

    /**
     * Quotes a local path the way Git quotes names containing unsafe bytes.
     */
    private function format_files_diff_path(string $local_path): string
    {
        $quoted_path = '';
        $requires_quotes = false;
        static $escape_sequences = [
            "\x07" => '\\a',
            "\x08" => '\\b',
            "\t" => '\\t',
            "\n" => '\\n',
            "\v" => '\\v',
            "\f" => '\\f',
            "\r" => '\\r',
            '"' => '\\"',
            '\\' => '\\\\',
        ];
        $local_path_bytes = strlen($local_path);
        for ($byte_offset = 0; $byte_offset < $local_path_bytes; ++$byte_offset) {
            $byte = $local_path[$byte_offset];
            if (isset($escape_sequences[$byte])) {
                $quoted_path .= $escape_sequences[$byte];
                $requires_quotes = true;
                continue;
            }
            $byte_value = ord($byte);
            if ($byte_value < 32 || $byte_value > 126) {
                $quoted_path .= sprintf('\\%03o', $byte_value);
                $requires_quotes = true;
                continue;
            }
            $quoted_path .= $byte;
        }
        return $requires_quotes ? '"' . $quoted_path . '"' : $local_path;
    }

    /**
     * Reads the completed local paths-to-push list.
     *
     * @param string $local_paths_to_push_path Completed plan-owned JSONL path list.
     * @return Generator Completed plan entries.
     * @phpstan-return Generator<int,array{path:string,type:'file'|'directory'|'symlink',size:int,ctime:int},mixed,void>
     */
    private function read_planned_local_paths_to_push(string $local_paths_to_push_path): Generator
    {
        $local_paths_to_push_handle = fopen($local_paths_to_push_path, 'rb');
        if (!is_resource($local_paths_to_push_handle)) {
            throw new RuntimeException('Failed to open the completed local paths-to-push list.');
        }
        try {
            while (true) {
                $line = fgets($local_paths_to_push_handle);
                if ($line === false) {
                    if (!feof($local_paths_to_push_handle)) {
                        throw new RuntimeException('Failed to read the completed local paths-to-push list.');
                    }
                    return;
                }
                // The plan wrote this list moments ago in this process; its
                // entry schema is trusted, like every other plan consumer.
                /** @var array{path:string,type:'file'|'directory'|'symlink',size:int,ctime:int} $entry */
                $entry = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                yield $entry;
            }
        } finally {
            fclose($local_paths_to_push_handle);
        }
    }

    /**
     * Reads the completed local paths-to-delete list.
     *
     * @param string $local_paths_to_delete_path Completed plan-owned NUL-delimited path list.
     * @return Generator Completed local paths to delete.
     * @phpstan-return Generator<int,string,mixed,void>
     */
    private function read_planned_local_paths_to_delete(string $local_paths_to_delete_path): Generator
    {
        $local_paths_to_delete_handle = fopen($local_paths_to_delete_path, 'rb');
        if (!is_resource($local_paths_to_delete_handle)) {
            throw new RuntimeException('Failed to open the completed local paths-to-delete list.');
        }
        try {
            while (true) {
                $local_path_to_delete = stream_get_line($local_paths_to_delete_handle, 1048576, "\0");
                if ($local_path_to_delete === false) {
                    if (!feof($local_paths_to_delete_handle)) {
                        throw new RuntimeException('Failed to read the completed local paths-to-delete list.');
                    }
                    return;
                }
                yield $local_path_to_delete;
            }
        } finally {
            fclose($local_paths_to_delete_handle);
        }
    }

    /** Removes one completed or discarded local plan and confirms every removal. */
    private function remove_local_plan_directory(string $plan_directory): void
    {
        if (!is_dir($plan_directory)) {
            return;
        }
        $plan_files = scandir($plan_directory);
        if ($plan_files === false) {
            throw new RuntimeException('Failed to read the local plan directory: ' . $plan_directory . '.');
        }
        foreach ($plan_files as $plan_file) {
            if ($plan_file === '.' || $plan_file === '..') {
                continue;
            }
            $plan_file_path = wp_join_unix_paths($plan_directory, $plan_file);
            if (!is_file($plan_file_path) || !unlink($plan_file_path)) {
                throw new RuntimeException('Failed to remove a local plan file: ' . $plan_file_path . '.');
            }
        }
        if (!rmdir($plan_directory)) {
            throw new RuntimeException('Failed to remove the local plan directory: ' . $plan_directory . '.');
        }
    }
    // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

    /**
     * Runs one caller-bounded files-push lifecycle.
     *
     * One open sender performs at most one step per loop turn. A planned stop
     * cancels any open multipart request before close() releases sender
     * resources. The caller retains the Reprint process lock throughout.
     * Terminal sender outcomes are reported without retrying or opening a
     * replacement; this process never opens a second sender.
     *
     * @param array $options {
     *     Parsed files-push options and context.
     *
     *     @type string $secret             HMAC connection token.
     *     @type bool   $allow_http         Whether the operator allowed a plain-HTTP target.
     *     @type string $progress           Progress output mode: auto, tty, jsonl, or compact.
     *     @type array  $files_push_context Optional context already validated by the CLI entry point.
     * }
     * @param ReprintProcessLock $process_lock Lock held for the command's state directory.
     * @phpstan-param array<string,mixed> $options
     */
    private function run_files_push(
        array $options,
        ReprintProcessLock $process_lock
    ): void
    {
        $options['insecure'] = $this->insecure;
        $started_at = hrtime(true) / 1000000000;
        $context = $options['files_push_context'] ?? self::prepare_files_push_context(
            $this->remote_reprint_api_url,
            $this->state_dir,
            $this->filesystem_root,
            $options
        );
        if (!is_array($context)) {
            throw new InvalidArgumentException('files-push requires its validated command context.');
        }
        $document_root = $this->get_state()->get('preflight.runtime.document_root');
        if ($document_root === '' || $document_root[0] !== '/') {
            throw new RuntimeException(
                "Preflight did not report an absolute document root. Run 'preflight' or 'preflight-assert' again."
            );
        }

        $this->enable_files_push_signal_handling();

        if (!class_exists('Site_Export_HMAC_Client')) {
            throw new RuntimeException(
                'Streaming exporter runtime not found. Run composer install before using --secret or --private-key-path.'
            );
        }

        $chunk_bytes = 4 * 1024 * 1024;
        $max_execution_seconds = (int) ini_get('max_execution_time');
        $memory_limit_value = trim( (string) ini_get('memory_limit') );
        $memory_limit_bytes = $memory_limit_value === '' || $memory_limit_value === '-1'
            ? -1
            : Utils::parse_size($memory_limit_value);
        $excluded_paths = $this->get_state()->apply->remote_paths_removed_from_local_site;
        $local_document_root = $this->path_mapper()->remote_path_to_local_path($document_root);
        foreach ($this->local_sqlite_artifact_paths() as $local_absolute_path) {
            $document_root_relative_path = Utils::relative_path_under($local_absolute_path, $local_document_root);
            if ($document_root_relative_path !== null) {
                $excluded_paths[] = $document_root_relative_path;
            }
        }
        $sender_options = [
            'filesystem_root' => $context['filesystem_root'],
            'document_root' => $document_root,
            'push_state_directory' => $context['push_state_directory'],
            'remote_reprint_api_url' => $context['remote_reprint_api_url'],
            'request_context_headers' => $this->request_context_headers,
            'envelope_signer' => self::build_envelope_signer(
                $options,
                $this->remote_reprint_api_url,
                $this->state_dir,
                $this->remote_state_directory
            ),
            'allow_http' => $options['allow_http'] ?? false,
            'insecure' => $this->insecure,
            'chunk_bytes' => $chunk_bytes,
            'excluded_paths' => $excluded_paths,
        ];

        $resuming = is_file(wp_join_unix_paths($context['push_state_directory'], 'sender.json'));
        $sender = $resuming
            ? PushFilesSender::resume($sender_options, $process_lock)
            : PushFilesSender::start($sender_options, $process_lock);
        $status = null;
        $reason = null;
        $detail = null;
        $reported_progress = $sender->get_progress();
        $sender_progress = $reported_progress;
        $phase = $reported_progress['phase'];
        $previous_phase = $phase;

        try {
            $this->audit_log(
                ( $resuming ? 'RESUME' : 'START' )
                    . " files-push | phase={$phase}",
                false
            );
            $this->report_files_push_progress($reported_progress, true);

            while ($sender->get_status() === 'continue') {
                if ($this->files_push_stop_signal !== null) {
                    $status = 'interrupted';
                    $reason = 'signal';
                    $detail = 'Received signal ' . $this->files_push_stop_signal . '.';
                    break;
                }

                $stop_cause = self::files_push_stop_cause(
                    hrtime(true) / 1000000000 - $started_at,
                    memory_get_usage(true),
                    $max_execution_seconds,
                    $memory_limit_bytes,
                    $chunk_bytes
                );
                if ($stop_cause !== null) {
                    $status = 'partial';
                    $reason = $stop_cause;
                    break;
                }

                $has_next_sender_step = $sender->next_step();
                $sender_progress = $sender->get_progress();
                $phase = $sender_progress['phase'];
                $phase_changed = $phase !== $previous_phase;
                if ($phase_changed) {
                    $this->audit_log(
                        "PHASE files-push | from={$previous_phase} | to={$phase}",
                        false
                    );
                    $previous_phase = $phase;
                }
                if ($sender_progress !== $reported_progress) {
                    $this->report_files_push_progress($sender_progress, $phase_changed);
                    $reported_progress = $sender_progress;
                }
                if (!$has_next_sender_step) {
                    break;
                }
            }

            if ($sender->get_status() !== 'continue') {
                $status = $sender->get_status();
                $reason = $sender->get_reason();
                $detail = $sender->get_detail();
            }
        } catch (\Throwable $throwable) {
            $status = 'error';
            $reason = 'unexpected_error';
            $detail = $throwable->getMessage();
        } finally {
            if ($sender->get_status() === 'continue') {
                try {
                    $sender->cancel();
                } catch (\Throwable $throwable) {
                    $status = 'error';
                    $reason = 'unexpected_error';
                    $detail = ( $detail === null ? '' : $detail . ' ' )
                        . 'Could not cancel the active sender request: '
                        . $throwable->getMessage();
                }
            }
            $sender_progress = $sender->get_progress();
            $phase = $sender_progress['phase'];
            try {
                $sender->close();
            } catch (\Throwable $throwable) {
                $status = 'error';
                $reason = 'unexpected_error';
                $detail = ( $detail === null ? '' : $detail . ' ' )
                    . 'Could not close the sender lifecycle: '
                    . $throwable->getMessage();
            }
        }

        if ($status === null) {
            $status = 'error';
            $reason = 'unexpected_error';
            $detail = 'The files-push sender stopped without an outcome.';
        }

        switch ($status) {
            case 'complete':
                $audit_line = "COMPLETE files-push | phase={$phase}";
                $message = 'Files push complete.';
                $this->exit_code = 0;
                break;
            case 'partial':
                $audit_line = "PARTIAL files-push | phase={$phase} | cause={$reason}";
                $message = 'Files push paused at a durable boundary; run the same command again to continue.';
                $this->exit_code = 2;
                break;
            case 'interrupted':
                $audit_line = "INTERRUPTED files-push | phase={$phase} | signal={$this->files_push_stop_signal}";
                $message = 'Files push was interrupted at a durable boundary; run the same command again to continue.';
                $this->exit_code = 2;
                break;
            case 'restart':
                $audit_line = "RESTART files-push | phase={$phase} | reason={$reason}";
                $message = 'Files push must restart; the next run will build a fresh plan.';
                $this->exit_code = 2;
                break;
            case 'failed':
                $audit_line = "FAILED files-push | phase={$phase} | reason={$reason}";
                $message = $detail === null ? 'Files push failed.' : 'Files push failed: ' . $detail;
                $this->exit_code = 1;
                break;
            case 'error':
            default:
                $audit_line = "ERROR files-push | phase={$phase} | reason={$reason}";
                $message = $detail === null ? 'Files push stopped with an error.' : 'Files push stopped with an error: ' . $detail;
                $this->exit_code = 1;
                break;
        }

        $this->audit_log($audit_line, false);
        $result = [
            'command' => 'files-push',
            'status' => $status,
            'phase' => $phase,
            'message' => $message,
        ];
        if ($reason !== null) {
            $result['reason'] = $reason;
        }
        if ($detail !== null) {
            $result['detail'] = $detail;
        }
        foreach (['files_done', 'files_total'] as $progress_field) {
            if (isset($sender_progress[$progress_field])) {
                $result[$progress_field] = $sender_progress[$progress_field];
            }
        }
        $progress_details = $this->files_push_progress_details($sender_progress);
        $result['schema_version'] = ProgressReporter::SCHEMA_VERSION;
        $result['progress'] = $progress_details;

        // Write the files-push progress snapshot without consulting pull state.
        $this->progress_reporter->update($result + [
            'step' => $this->pipeline_step,
            'steps' => $this->pipeline_steps,
        ], $result);
        $this->progress_reporter->write_file(true);

        $this->command_report_details = array_intersect_key($result, array_flip(['status', 'reason', 'detail']));
        if (in_array($status, ['failed', 'error'], true)) {
            $this->command_report_details['error'] = $message;
        }

        // Emit the final JSON line after any preceding progress records.
        if ($this->uses_terminal_progress() && !$this->verbose_mode) {
            $this->progress->clear_progress_line();
            $this->progress->show_lifecycle_line(TerminalProgress::escape_text($result['message']) . "\n");
            return;
        }
        $result_json = json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE);
        if ($result_json === false) {
            $result_json = '{"command":"files-push","status":"error","message":"Could not encode the files-push result."}';
        }
        @fwrite($this->progress_fd, $result_json . "\n");
        @flush();
    }

    /** Returns whether progress uses the interactive terminal presentation. */
    private function uses_terminal_progress(): bool
    {
        return $this->progress_output_mode === 'tty'
            || ( $this->progress_output_mode === 'auto' && $this->is_tty );
    }

    /**
     * Local database files belong to db-push, not the filesystem comparison.
     *
     * @return string[] Local absolute paths of the active SQLite database and its companions.
     */
    private function local_sqlite_artifact_paths(): array
    {
        $apply = $this->get_state()->apply;
        if ($apply->target_engine !== 'sqlite' || $apply->target_sqlite_path === null) {
            return [];
        }
        $database_path = Utils::realpath_with_missing_tail($apply->target_sqlite_path);
        $paths = [];
        foreach (['', '-wal', '-shm', '-journal', '.reprint-import.lock'] as $suffix) {
            $paths[] = $database_path . $suffix;
        }
        return $paths;
    }

    /**
     * Reports one files-push progress snapshot.
     *
     * @param array $sender_progress {
     *     Progress through the sender lifecycle.
     *
     *     @type string $phase                     Current sender phase.
     *     @type string $planning_phase            Current PushPlan phase. Present while planning.
     *     @type int    $index_bytes_done          Index bytes consumed. Present while diffing indexes.
     *     @type int    $index_bytes_total         Combined index size. Present while diffing indexes.
     *     @type int    $files_done                Target-confirmed local paths. Present after planning.
     *     @type int    $files_total               Total local paths selected by the plan. Present after planning.
     *     @type int    $file_bytes_done           Target-confirmed file bytes. Present while pushing local paths.
     *     @type int    $file_bytes_total          File bytes selected by the plan. Present while pushing local paths.
     *     @type int    $deleted_paths_bytes_done  Target-confirmed deletion-list bytes. Present while pushing deletions.
     *     @type int    $deleted_paths_bytes_total Total deletion-list bytes. Present while pushing deletions.
     * }
     * @param bool $force_output Whether to bypass the JSONL progress throttle.
     * @phpstan-param array{phase:string,planning_phase?:string,index_bytes_done?:int,index_bytes_total?:int,files_done?:int,files_total?:int,file_bytes_done?:int,file_bytes_total?:int,deleted_paths_bytes_done?:int,deleted_paths_bytes_total?:int} $sender_progress
     */
    private function report_files_push_progress(
        array $sender_progress,
        bool $force_output
    ): void {
        if ($this->uses_terminal_progress() && !$this->verbose_mode) {
            // Indexing and commit have no bounded total. Their milestones divide
            // the bar around the byte-bounded diff and deletion stages and the
            // exact target-confirmed local-path stage.
            switch ($sender_progress['phase']) {
                case 'creating':
                case 'finishing_previous_commit':
                    $terminal_label = 'Preparing';
                    $terminal_fraction = 0.0;
                    break;
                case 'starting_plan':
                    $terminal_label = 'Indexing';
                    $terminal_fraction = 0.15;
                    break;
                case 'planning':
                    $terminal_label = 'Indexing';
                    switch ($sender_progress['planning_phase'] ?? null) {
                        case 'starting_diff':
                            $terminal_fraction = 0.2;
                            break;
                        case 'diffing':
                            $stage_fraction = isset(
                                $sender_progress['index_bytes_done'],
                                $sender_progress['index_bytes_total']
                            )
                                ? $this->files_push_stage_fraction(
                                    $sender_progress['index_bytes_done'],
                                    $sender_progress['index_bytes_total']
                                )
                                : 0.0;
                            $terminal_fraction = 0.2 + 0.2 * $stage_fraction;
                            break;
                        case 'complete':
                            $terminal_fraction = 0.4;
                            break;
                        case 'indexing':
                        default:
                            $terminal_fraction = 0.15;
                            break;
                    }
                    break;
                case 'pushing_paths':
                    $terminal_label = 'Pushing';
                    if (
                        isset($sender_progress['file_bytes_done'], $sender_progress['file_bytes_total'])
                        && $sender_progress['file_bytes_total'] > 0
                    ) {
                        $terminal_label .= ' — ' . $this->format_bytes($sender_progress['file_bytes_done'])
                            . ' / ' . $this->format_bytes($sender_progress['file_bytes_total']);
                    }
                    $stage_fraction = isset($sender_progress['files_done'], $sender_progress['files_total'])
                        ? $this->files_push_stage_fraction(
                            $sender_progress['files_done'],
                            $sender_progress['files_total']
                        )
                        : 0.0;
                    $terminal_fraction = 0.4 + 0.4 * $stage_fraction;
                    break;
                case 'pushing_deletes':
                    $terminal_label = 'Pushing deletions';
                    $stage_fraction = isset(
                        $sender_progress['deleted_paths_bytes_done'],
                        $sender_progress['deleted_paths_bytes_total']
                    )
                        ? $this->files_push_stage_fraction(
                            $sender_progress['deleted_paths_bytes_done'],
                            $sender_progress['deleted_paths_bytes_total']
                        )
                        : 0.0;
                    $terminal_fraction = 0.8 + 0.1 * $stage_fraction;
                    break;
                case 'committing':
                    $terminal_label = 'Committing';
                    $terminal_fraction = 0.9;
                    break;
                case 'saving_local_index':
                    $terminal_label = 'Saving index';
                    $terminal_fraction = 0.97;
                    break;
                case 'completing':
                case 'removing':
                case 'discarding_plan':
                    $terminal_label = 'Finishing';
                    $terminal_fraction = 0.99;
                    break;
                default:
                    $terminal_label = 'Preparing';
                    $terminal_fraction = 0.0;
                    break;
            }
            $terminal_message = $this->progress->render_progress_bar(
                $terminal_label,
                $terminal_fraction
            );
            $this->progress->show_progress_line($terminal_message);
        }

        $phase = $sender_progress['phase'];
        switch ($phase) {
            case 'creating':
                $message = 'Starting files push';
                break;
            case 'starting_plan':
            case 'planning':
                $message = 'Planning file changes';
                break;
            case 'pushing_paths':
                $message = 'Uploading files';
                break;
            case 'pushing_deletes':
                $message = 'Uploading deleted paths';
                break;
            case 'finishing_previous_commit':
                $message = 'Finishing previous push commit';
                break;
            case 'committing':
                $message = 'Applying file changes';
                break;
            case 'saving_local_index':
                $message = 'Saving local index';
                break;
            case 'completing':
                $message = 'Finishing files push';
                break;
            case 'removing':
                $message = 'Removing changed push session';
                break;
            case 'discarding_plan':
                $message = 'Discarding changed push plan';
                break;
            default:
                $message = 'Running files push';
                break;
        }

        $progress_record = [
            'type' => 'push_progress',
            'schema_version' => ProgressReporter::SCHEMA_VERSION,
            'command' => 'files-push',
            'status' => 'in_progress',
            'phase' => $phase,
            'message' => $message,
            'progress' => $this->files_push_progress_details($sender_progress),
        ];
        foreach (['files_done', 'files_total'] as $progress_field) {
            if (isset($sender_progress[$progress_field])) {
                $progress_record[$progress_field] = $sender_progress[$progress_field];
            }
        }
        $this->output_progress($progress_record, $force_output);
    }

    /**
     * Returns progress-screen counters from one files-push sender snapshot.
     *
     * @param array<string,mixed> $sender_progress Progress through the sender lifecycle.
     * @return array {
     *     Stable progress-screen counters.
     *
     *     @type array|null $items        Target-confirmed local-path count and planned total.
     *     @type array|null $bytes        Target-confirmed file bytes and planned total.
     *     @type array|null $current_file Current file progress. Always null for files-push.
     *     @type array|null $current_table Current table progress. Always null for files-push.
     * }
     */
    private function files_push_progress_details(array $sender_progress): array
    {
        $progress = ProgressReporter::EMPTY_DETAILS;
        if (isset($sender_progress['files_done'], $sender_progress['files_total'])) {
            $progress['items'] = [
                'unit' => 'local_paths',
                'done' => $sender_progress['files_done'],
                'total' => $sender_progress['files_total'],
            ];
        }
        if (
            $sender_progress['phase'] === 'planning'
            && isset($sender_progress['index_bytes_done'], $sender_progress['index_bytes_total'])
        ) {
            $progress['bytes'] = [
                'done' => $sender_progress['index_bytes_done'],
                'total' => $sender_progress['index_bytes_total'],
            ];
        } elseif (
            $sender_progress['phase'] === 'pushing_deletes'
            && isset(
                $sender_progress['deleted_paths_bytes_done'],
                $sender_progress['deleted_paths_bytes_total']
            )
        ) {
            $progress['bytes'] = [
                'done' => $sender_progress['deleted_paths_bytes_done'],
                'total' => $sender_progress['deleted_paths_bytes_total'],
            ];
        } elseif (isset($sender_progress['file_bytes_done'], $sender_progress['file_bytes_total'])) {
            $progress['bytes'] = [
                'done' => $sender_progress['file_bytes_done'],
                'total' => $sender_progress['file_bytes_total'],
            ];
        }
        return $progress;
    }

    /**
     * Returns a bounded fraction for one files-push stage.
     */
    private function files_push_stage_fraction(int $done, int $total): float
    {
        if ($total === 0) {
            return 1.0;
        }
        return max(0.0, min(1.0, $done / $total));
    }

    // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- These exceptions are CLI text, not HTML.
    /**
     * Validates files-push inputs and derives its local push state directory.
     *
     * @param array $options {
     *     Parsed files-push options.
     *
     *     @type bool   $abort      Clear local sender state without requiring a credential.
     *     @type string $secret     HMAC connection token.
     *     @type bool   $insecure   Allow HTTP and skip HTTPS certificate checks.
     *     @type bool   $allow_http Whether the operator allowed a plain-HTTP target.
     * }
     * @phpstan-param array<string,mixed> $options
     * @return array {
     *     Validated files-push command context.
     *
     *     @type string $remote_reprint_api_url Remote Reprint API URL.
     *     @type string $filesystem_root  Resolved filesystem root being sent.
     *     @type string $push_state_directory Local push state directory.
     * }
     * @phpstan-return array{remote_reprint_api_url:string,filesystem_root:string,push_state_directory:string}
     */
    public static function prepare_files_push_context(
        string $remote_reprint_api_url,
        string $state_dir,
        string $filesystem_root,
        array $options
    ): array {
        if (empty($options['abort'])) {
            $credential = self::resolve_credential(
                $options,
                self::remote_state_directory_path($remote_reprint_api_url, $state_dir)
            );
            if ($credential['scheme'] === null) {
                throw new InvalidArgumentException(self::no_credential_message($remote_reprint_api_url, $state_dir));
            }
        }
        if (preg_match('/(?:\?|&)SECRET_KEY(?:=|&|$)/', $remote_reprint_api_url) === 1) {
            throw new InvalidArgumentException(
                'files-push does not accept SECRET_KEY in the remote Reprint API URL; pass --secret=TOKEN.'
            );
        }

        $allow_http = $options['allow_http'] ?? false;
        if ( ( $options['insecure'] ?? false ) === true || '1' === getenv('REPRINT_INSECURE_TLS')) {
            $allow_http = true;
        }
        self::validate_remote_reprint_api_url(
            $remote_reprint_api_url,
            $allow_http
        );
        $push_state_directory = self::resolve_push_state_directory(
            $remote_reprint_api_url,
            $state_dir,
            $filesystem_root,
            'files-push'
        );
        $masked_remote_reprint_api_url =
            self::mask_url_credentials($remote_reprint_api_url);
        $scheme = strtolower( (string) parse_url($remote_reprint_api_url, PHP_URL_SCHEME) );
        if ($scheme !== 'https' && !( $scheme === 'http' && $allow_http === true )) {
            throw new InvalidArgumentException(
                'The files-push remote Reprint API URL must use HTTPS: ' . $masked_remote_reprint_api_url
                . '. Pass --insecure only for a remote Reprint API URL you trust.'
            );
        }
        $resolved_local_filesystem_root = realpath($filesystem_root);
        if ($resolved_local_filesystem_root === false) {
            throw new InvalidArgumentException(
                'The filesystem root does not exist or is not a directory: ' . $filesystem_root . '.'
            );
        }
        return [
            'remote_reprint_api_url' => rtrim($remote_reprint_api_url, '?&'),
            'filesystem_root' => Utils::trim_right_slash($resolved_local_filesystem_root, Utils::native_path_format()),
            'push_state_directory' => $push_state_directory,
        ];
    }

    /**
     * Resolves the local push state directory for a remote Reprint API URL.
     *
     * This method deliberately does not require a secret or HTTPS. files-diff
     * identifies the pull source by URL but makes no network request.
     *
     * @param string $command Command name used in error messages.
     */
    public static function resolve_push_state_directory(
        string $remote_reprint_api_url,
        string $state_dir,
        string $filesystem_root,
        string $command
    ): string {
        $masked_remote_reprint_api_url =
            self::mask_url_credentials($remote_reprint_api_url);
        $remote_reprint_api_url_user = parse_url($remote_reprint_api_url, PHP_URL_USER);
        $remote_reprint_api_url_password = parse_url($remote_reprint_api_url, PHP_URL_PASS);
        if (is_string($remote_reprint_api_url_user) || is_string($remote_reprint_api_url_password)) {
            throw new InvalidArgumentException(
                'The ' . $command . ' remote Reprint API URL must not contain URL user-info: ' . $masked_remote_reprint_api_url . '.'
            );
        }
        if (LocalLink::is_link($filesystem_root)) {
            throw new InvalidArgumentException('The filesystem root must not be a symlink: ' . $filesystem_root . '.');
        }
        if (!is_dir($filesystem_root)) {
            throw new InvalidArgumentException(
                'The filesystem root does not exist or is not a directory: ' . $filesystem_root . '.'
            );
        }
        $resolved_local_filesystem_root = realpath($filesystem_root);
        if ($resolved_local_filesystem_root === false) {
            throw new InvalidArgumentException(
                'The filesystem root does not exist or is not a directory: ' . $filesystem_root . '.'
            );
        }
        $resolved_local_filesystem_root = Utils::trim_right_slash($resolved_local_filesystem_root, Utils::native_path_format());
        // Resolve an absolute physical path even when its final components do not exist.
        $remote_state_directory = self::remote_state_directory_path(
            $remote_reprint_api_url,
            $state_dir
        );
        $push_state_directory = wp_join_unix_paths($remote_state_directory, 'push');
        if (!Utils::is_absolute_path($push_state_directory, Utils::native_path_format())) {
            $working_directory = getcwd();
            if ($working_directory === false) {
                throw new RuntimeException('Could not resolve the current working directory.');
            }
            $push_state_directory = wp_join_unix_paths($working_directory, $push_state_directory);
        }
        $push_state_directory = Utils::realpath_with_missing_tail(
            $push_state_directory
        );
        if (Utils::path_is_same_as_or_descendant_of($push_state_directory, $resolved_local_filesystem_root)) {
            throw new InvalidArgumentException(
                'The local push state directory ' . $push_state_directory
                . ' must be outside the filesystem root ' . $resolved_local_filesystem_root . '.'
            );
        }

        return $push_state_directory;
    }

    /** Returns `<state-dir>/remotes/<md5-of-trimmed-remote-reprint-api-url>`. */
    public static function remote_state_directory_path(
        string $remote_reprint_api_url,
        string $state_dir
    ): string {
        return wp_join_unix_paths(
            Utils::trim_right_slash($state_dir, Utils::native_path_format()),
            'remotes',
            md5(rtrim($remote_reprint_api_url, '?&'))
        );
    }

    /** Returns `<remote state dir>/key.pem` for a remote. */
    public static function key_file_path(string $remote_reprint_api_url, string $state_dir): string
    {
        return wp_join_unix_paths(self::remote_state_directory_path($remote_reprint_api_url, $state_dir), self::KEY_FILE_NAME);
    }

    /**
     * Generates a keypair and writes the private half to $path, with mode
     * 0600 where the file system supports modes.
     *
     * @return array {
     *     @type string $path       Where the private key was written.
     *     @type string $public_key The one-line public key to enroll on the site.
     *     @type string $key_id     Fingerprint of the public key.
     * }
     * @throws RuntimeException When the file exists and $force is false, or on a write failure.
     */
    public static function generate_key_file(string $path, bool $force): array
    {
        if (file_exists($path) && !$force) {
            throw new RuntimeException(
                "A key already exists at {$path}. It may still be enrolled and in use. Pass --force to replace it."
            );
        }
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException("Could not create {$directory}.");
        }
        [$private_key_pem, $public_key] = \WordPress\Reprint\Server\PublicKeyClient::generate_keypair();
        // Write a fresh sibling file and rename it over the target. Rewriting
        // an existing file in place keeps its old mode until chmod runs and
        // follows a symlink; a new file is 0600 from its first byte and the
        // rename replaces a link entry instead of writing through it.
        $temporary_path = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
        $previous_umask = umask(0077);
        try {
            $written_bytes = file_put_contents($temporary_path, $private_key_pem);
        } finally {
            umask($previous_umask);
        }
        if ($written_bytes !== strlen($private_key_pem)) {
            if (file_exists($temporary_path)) {
                unlink($temporary_path);
            }
            throw new RuntimeException("Could not write the private key to {$path}.");
        }
        // A default ACL on the directory can override the umask, so ask for
        // 0600 again. Some mounts ignore modes altogether, such as a Windows
        // drive under WSL or vfat. The rest of the state directory is no
        // better protected there, so the key is written regardless.
        @chmod($temporary_path, 0600);
        if (!rename($temporary_path, $path)) {
            unlink($temporary_path);
            throw new RuntimeException("Could not write the private key to {$path}.");
        }
        return [
            'path' => $path,
            'public_key' => $public_key,
            'key_id' => \WordPress\Reprint\Server\Utils::public_key_fingerprint($public_key),
        ];
    }

    /**
     * The text keygen prints, and pull prints when it generated a key itself.
     *
     * @param array $generated {
     *     The result of generate_key_file().
     *     @type string $path       Where the private key was written.
     *     @type string $public_key The one-line public key to enroll on the site.
     *     @type string $key_id     Fingerprint of the public key.
     * }
     * @param bool $generated_by_pull  True when pull generated it and stopped.
     * @param bool $stored_in_state    True when the file is where every later command will find it.
     */
    public static function format_enrollment_instructions(array $generated, bool $generated_by_pull, bool $stored_in_state): string
    {
        $lines = [];
        if ($generated_by_pull) {
            $lines[] = 'No credential found for this site. Generated one:';
        } else {
            $lines[] = 'Generated a key for this site:';
        }
        $lines[] = '';
        $lines[] = '  Migration Token ID: ' . $generated['key_id'];
        $lines[] = '  Stored at:          ' . $generated['path'];
        $lines[] = '';
        $lines[] = 'Enroll this Migration Token on the site under Tools → Reprint Server,';
        if ($generated_by_pull) {
            $lines[] = 'then run the same command again:';
        } elseif ($stored_in_state) {
            $lines[] = 'then run any reprint command against this site; the key is found automatically:';
        } else {
            $lines[] = 'then pass --private-key-path=' . escapeshellarg($generated['path']) . ' to every reprint command:';
        }
        $lines[] = '';
        // The key sits at the start of its own line so a whole-line copy
        // carries no leading whitespace into the enrollment form.
        $lines[] = $generated['public_key'];
        $lines[] = '';
        return implode("\n", $lines);
    }

    /**
     * Resolves which credential a command uses. First match wins:
     *   1. --secret           → HMAC
     *   2. --private-key-path → key from that file
     *   3. key.pem in the remote state directory → key from there
     *   4. nothing
     *
     * @param array<string,mixed> $options                Parsed CLI options.
     * @param string              $remote_state_directory `<state-dir>/remotes/<md5>`.
     * @return array{scheme:string|null,secret?:string,private_key_pem?:string,path?:string,source?:string}
     * @throws InvalidArgumentException On an empty flag value, conflicting flags, or an unusable key file.
     */
    public static function resolve_credential(array $options, string $remote_state_directory): array
    {
        // The option parser stores `--secret=` as '' and an absent flag as
        // null or no key. An empty value is a present, invalid option: falling
        // through to key generation would hide an unset shell variable.
        if (isset($options['secret']) && $options['secret'] === '') {
            throw new InvalidArgumentException('--secret was given without a value.');
        }
        if (isset($options['private_key_path']) && $options['private_key_path'] === '') {
            throw new InvalidArgumentException('--private-key-path was given without a value.');
        }
        $secret = isset($options['secret']) && is_string($options['secret']) ? $options['secret'] : null;
        $flag_path = isset($options['private_key_path']) && is_string($options['private_key_path']) ? $options['private_key_path'] : null;
        if ($secret !== null && $flag_path !== null) {
            throw new InvalidArgumentException('--secret and --private-key-path cannot be combined. Pass one credential.');
        }
        if ($secret !== null) {
            return ['scheme' => 'hmac', 'secret' => $secret];
        }
        if ($flag_path !== null) {
            return ['scheme' => 'key', 'private_key_pem' => self::read_private_key_file($flag_path), 'path' => $flag_path, 'source' => 'flag'];
        }
        $state_path = wp_join_unix_paths($remote_state_directory, self::KEY_FILE_NAME);
        if (is_file($state_path)) {
            return ['scheme' => 'key', 'private_key_pem' => self::read_private_key_file($state_path), 'path' => $state_path, 'source' => 'state'];
        }
        return ['scheme' => null];
    }

    /**
     * Reads a private key file.
     *
     * @throws InvalidArgumentException When unreadable or empty.
     */
    private static function read_private_key_file(string $path): string
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new InvalidArgumentException("The private key at {$path} could not be read.");
        }
        $contents = file_get_contents($path);
        if ($contents === false || trim($contents) === '') {
            throw new InvalidArgumentException("The private key at {$path} is empty.");
        }
        return $contents;
    }

    /**
     * Opens the key a resolved credential read, naming its file on failure.
     *
     * @param array $credential {
     *     A resolve_credential() result whose scheme is 'key'.
     *
     *     @type string $private_key_pem Contents of the key file.
     *     @type string $path            The key file.
     * }
     * @throws InvalidArgumentException When the file does not hold an RSA private key.
     */
    private static function public_key_client_for_credential(array $credential): \WordPress\Reprint\Server\PublicKeyClient
    {
        try {
            return new \WordPress\Reprint\Server\PublicKeyClient($credential['private_key_pem']);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidArgumentException(
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI error naming a local file, never HTML.
                "The private key at {$credential['path']} could not be used: " . $exception->getMessage()
            );
        }
    }

    /** The sentence every remote command throws when it finds no credential. */
    private static function no_credential_message(string $remote_reprint_api_url, string $state_dir): string
    {
        return 'No credential for this site. Run `' . self::keygen_command($remote_reprint_api_url, $state_dir) . '` '
            . 'and enroll the printed Migration Token, or pass --secret=TOKEN.';
    }

    /**
     * The keygen command line for a remote, quoted so it can be pasted into a
     * shell: the default API URL ends in `?`, a glob character, and some carry
     * `&` in their query.
     */
    private static function keygen_command(string $remote_reprint_api_url, string $state_dir): string
    {
        return 'reprint keygen ' . escapeshellarg($remote_reprint_api_url) . ' --state-dir=' . escapeshellarg($state_dir);
    }

    /**
     * Builds the signer files-push and db-push hand to their stream client, from the same resolution every command uses.
     *
     * @param array  $options                Parsed CLI options; reads `secret` and `private_key`.
     * @param string $remote_reprint_api_url Remote Reprint API URL, named in the no-credential message.
     * @param string $state_dir              `--state-dir`, named in the no-credential message.
     * @param string $remote_state_directory `<state-dir>/remotes/<md5>` searched for key.pem.
     */
    private static function build_envelope_signer(
        array $options,
        string $remote_reprint_api_url,
        string $state_dir,
        string $remote_state_directory
    ): \WordPress\Reprint\Server\EnvelopeSigner {
        $credential = self::resolve_credential($options, $remote_state_directory);
        if ($credential['scheme'] === 'hmac') {
            return new \Site_Export_HMAC_Client($credential['secret']);
        }
        if ($credential['scheme'] === 'key') {
            return self::public_key_client_for_credential($credential);
        }
        throw new InvalidArgumentException(self::no_credential_message($remote_reprint_api_url, $state_dir));
    }
    // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

    /**
     * Returns why another sender step must not begin, or null when admitted.
     */
    public static function files_push_stop_cause(
        float $elapsed_seconds,
        int $allocated_bytes,
        int $max_execution_seconds,
        int $memory_limit_bytes,
        int $chunk_bytes
    ): ?string {
        if ($max_execution_seconds > 0 && $elapsed_seconds >= $max_execution_seconds * 0.8) {
            return 'time_limit';
        }
        if (
            $memory_limit_bytes !== -1
            && $allocated_bytes + $chunk_bytes >= $memory_limit_bytes * 0.8
        ) {
            return 'memory_limit';
        }
        return null;
    }

    /**
     * Handles a first files-push signal without interrupting its active step.
     */
    public function handle_files_push_shutdown(int $signal): void
    {
        if ($this->files_push_stop_signal === null) {
            $this->files_push_stop_signal = $signal;
            return;
        }
        if (function_exists('posix_kill') && function_exists('posix_getpid')) {
            posix_kill(posix_getpid(), SIGKILL);
        }
        die("\nForced exit.\n");
    }

    /** Stops after the active database record step reaches its durable cursor. */
    // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- PHP passes the signal number to handlers.
    public function handle_database_url_rewrite_shutdown(int $signal): void
    {
        if (!$this->shutdown_requested) {
            $this->shutdown_requested = true;
            return;
        }
        if (function_exists('posix_kill') && function_exists('posix_getpid')) {
            posix_kill(posix_getpid(), SIGKILL);
        }
        die("\nForced exit.\n");
    }

    /** Installs the files-push first-signal stop behavior when PCNTL exists. */
    public function enable_files_push_signal_handling(): void
    {
        if (function_exists('pcntl_signal')) {
            pcntl_signal(SIGINT, [$this, 'handle_files_push_shutdown']);
            pcntl_signal(SIGTERM, [$this, 'handle_files_push_shutdown']);
        }
    }

    /** Masks URL credentials without changing the URL used for requests or local state paths. */
    private static function mask_url_credentials(string $url): string
    {
        $masked = preg_replace(
            '~^([a-z][a-z0-9+.-]*://)[^/?#]*@~i',
            '$1***@',
            $url
        );
        $masked = is_string($masked) ? $masked : $url;
        return preg_replace('/SECRET_KEY=[^&\s]+/', 'SECRET_KEY=***', $masked) ?? $masked;
    }

    /**
     * Handle --abort for any command: clear relevant state and exit.
     *
     * Each command has its own set of files and state fields that need clearing.
     * After clearing, we save state and return — the caller exits without
     * running the actual sync. The user then runs the command again to start fresh.
     */
    private function handle_abort(string $command): void
    {
        switch ($command) {
            case "files-pull":
                $this->clear_files_pull_progress();
                break;

            case "files-index":
                $this->audit_log(
                    "RESTART | Clearing files-index state",
                    true,
                );
                $this->get_state()->active_resumable_command->command_name = "files-index";
                $this->get_state()->active_resumable_command->completion_state = null;
                $this->get_state()->active_resumable_command->current_stage = null;
                $this->get_state()->index = new RemoteFileIndexCursorState();
                if (file_exists($this->next_remote_index_file)) {
                    @unlink($this->next_remote_index_file);
                    $this->audit_log("FILE DELETE | {$this->next_remote_index_file}");
                }
                $this->save_state();
                break;

            case "db-pull":
                $this->audit_log(
                    "RESTART | Clearing db-pull state",
                    true,
                );
                $this->reset_state();
                $this->save_state();

                if ($this->sql_output_mode === "file") {
                    $sql_file = wp_join_unix_paths($this->state_dir, "db.sql");
                    if (file_exists($sql_file)) {
                        unlink($sql_file);
                        $this->audit_log(
                            "FILE DELETE | {$sql_file} | abort db-pull",
                        );
                    }
                }
                $session_setup_file = wp_join_unix_paths(
                    $this->state_dir,
                    "db-session-setup.sql",
                );
                if (file_exists($session_setup_file)) {
                    unlink($session_setup_file);
                    $this->audit_log(
                        "FILE DELETE | {$session_setup_file} | abort db-pull",
                    );
                }
                $tables_file = wp_join_unix_paths($this->state_dir, "db-tables.jsonl");
                if (file_exists($tables_file)) {
                    unlink($tables_file);
                    $this->audit_log(
                        "FILE DELETE | {$tables_file} | abort db-pull",
                    );
                }
                break;

            case "db-index":
                $this->audit_log(
                    "RESTART | Clearing db-index state",
                    true,
                );
                $this->reset_state();
                $this->save_state();

                $tables_file = wp_join_unix_paths($this->state_dir, "db-tables.jsonl");
                if (file_exists($tables_file)) {
                    unlink($tables_file);
                    $this->audit_log(
                        "FILE DELETE | {$tables_file} | abort db-index",
                    );
                }
                break;

            case "db-apply":
                $this->audit_log(
                    "RESTART | Clearing db-apply state",
                    true,
                );
                $this->reset_state();
                $this->save_state();
                break;

            case "db-rewrite-urls":
                $active_command = $this->get_state()->active_resumable_command;
                if (
                    $active_command->command_name !== null
                    && $active_command->command_name !== 'db-rewrite-urls'
                    && $active_command->completion_state !== 'complete'
                ) {
                    throw new RuntimeException(
                        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI error, never HTML.
                        "Cannot abort db-rewrite-urls while {$active_command->command_name} is incomplete."
                    );
                }
                $this->audit_log(
                    "RESTART | Clearing db-rewrite-urls state",
                    true,
                );
                $this->get_state()->active_resumable_command =
                    new \Reprint\Importer\State\ResumableCommandCheckpointState();
                $this->get_state()->database_url_rewrite = new DatabaseUrlRewriteCommandState();
                $this->save_state();
                break;
        }

        $this->progress->show_lifecycle_line("State cleared for {$command}.\n");

        $this->output_progress(["status" => "aborted", "message" => "State cleared for {$command}."]);
    }

    /**
     * Clear sync progress and transient files while keeping the remote index
     * and downloaded files, so the next files-pull computes a delta.
     */
    public function clear_files_pull_progress(): void
    {
        $this->audit_log(
            "RESTART | Clearing files-pull progress (keeping remote index and files)",
            true,
        );
        $this->reset_state();

        if (file_exists($this->next_remote_index_file)) {
            @unlink($this->next_remote_index_file);
            $this->audit_log("FILE DELETE | {$this->next_remote_index_file}");
        }
        foreach (
            [$this->mapped_remote_index_file, $this->fetch_list_replacement_file, $this->deferred_symlinks_file, $this->deferred_symlinks_file . ".remaining"]
            as $mirror_work_file
        ) {
            if (file_exists($mirror_work_file)) {
                @unlink($mirror_work_file);
                $this->audit_log("FILE DELETE | {$mirror_work_file}");
            }
        }
        $this->remove_local_plan_directory(
            wp_join_unix_paths($this->pull_state_directory, "mirror-plan")
        );
        if (file_exists($this->fetch_list_file)) {
            @unlink($this->fetch_list_file);
            $this->audit_log("FILE DELETE | {$this->fetch_list_file}");
        }
        if (file_exists($this->volatile_files_file)) {
            @unlink($this->volatile_files_file);
            $this->audit_log("FILE DELETE | {$this->volatile_files_file}");
        }
        $this->get_state()->index = new RemoteFileIndexCursorState();
        $this->get_state()->fetch = new FetchListProgressState();

        // Applying the WAL replaces the remote index read by the diff cursor.
        // Save the cleared cursor first. If applying the WAL stops partway, the
        // next run starts with the cleared cursor and applies the WAL again.
        $this->save_state();
        $this->pull_index_journal->apply_pending_records($this->get_state()->remote_path_format());
        $this->pull_index_journal->remove_empty_wal();
    }

    /**
     * Bound the file_fetch request body by what preflight reported.
     */
    private function apply_reported_request_body_limit(): void
    {
        if (!$this->tuner instanceof AdaptiveTuner) {
            return;
        }

        $this->tuner->apply_reported_request_body_limit(
            "file_fetch",
            (int) (
                (int) $this->get_state()->get('preflight.limits.max_request_bytes') * 0.8
            ),
        );
    }

    /**
     * Initialize adaptive tuning from CLI options and persisted state.
     */
    private function initialize_tuner(array $options): void
    {
        $config = $this->get_state()->tuning->config ?? [];
        $state = $this->get_state()->tuning->state ?? [];
        $cli_config = $options["tuning_config"] ?? [];

        $config = array_merge($config, $cli_config);

        $this->tuner = new AdaptiveTuner($config, $state);
        $this->apply_reported_request_body_limit();
        $this->get_state()->tuning->config = $this->tuner->get_config();
        $this->get_state()->tuning->state = $this->tuner->get_state();

        $this->audit_log(
            "TUNER CONFIG | " . json_encode($this->get_state()->tuning->config),
            false,
        );
    }

    /**
     * Resolve the credential once and build the one client that signs every request.
     *
     * An invocation that never signs a request leaves the credential
     * unresolved: a key file it would never use must not stop it.
     *
     * @param bool  $signs_remote_requests Whether this invocation sends signed requests.
     * @param array $options               Parsed CLI options; reads `secret` and `private_key`.
     */
    private function initialize_credential(bool $signs_remote_requests, array $options): void
    {
        // Resolve the credential once: --secret, then --private-key-path, then
        // key.pem in the remote state directory. Every request signs with
        // whichever client this produced; nothing later re-decides.
        $this->hmac_client = null;
        $this->public_key_client = null;
        $this->credential = ['scheme' => null];
        if (!$signs_remote_requests) {
            return;
        }
        $this->credential = self::resolve_credential($options, $this->remote_state_directory);
        if ($this->credential['scheme'] === 'hmac') {
            if (!class_exists('Site_Export_HMAC_Client')) {
                throw new RuntimeException('Streaming exporter runtime not found. Run composer install before using --secret.');
            }
            $this->hmac_client = new \Site_Export_HMAC_Client($this->credential['secret']);
        } elseif ($this->credential['scheme'] === 'key') {
            if (!class_exists(\WordPress\Reprint\Server\PublicKeyClient::class)) {
                throw new RuntimeException('Streaming exporter runtime not found. Run composer install before using --private-key-path.');
            }
            $this->public_key_client = self::public_key_client_for_credential($this->credential);
        }
    }

    /**
     * Run a cheap preflight check to record exporter environment details.
     */
    public function run_preflight(): void
    {
        ["url" => $url, "params" => $post_data] = $this->build_request("preflight", null);
        $this->audit_log("PREFLIGHT REQUEST | " . self::mask_url_credentials($url), false);

        // Try each User-Agent until one gets a JSON response or Reprint
        // itself refuses the request.
        // Some WAFs block certain UAs (e.g. browser UAs with custom auth
        // headers), so we cycle through candidates and remember the winner.
        // A refusal from Reprint means the UA got through, and another UA
        // cannot change Reprint's answer.
        $result = null;
        $payload = null;
        $user_agents = array_values(array_unique(array_merge(
            [
                $this->request_context_headers['User-Agent'],
                self::DEFAULT_USER_AGENT,
            ],
            self::ALTERNATE_USER_AGENTS
        )));
        foreach ($user_agents as $ua) {
            $this->get_state()->user_agent = $ua;
            $this->request_context_headers['User-Agent'] = $ua;
            do {
                $result = $this->fetch_json($url, $post_data);
                if (
                    !in_array($result['http_code'], [429, 503, 508], true)
                    || $result['error_code'] === 'CLOUDFLARE_CHALLENGE'
                    || !$this->is_potentially_transient_http_error($result['http_code'], $result['body'] ?? '')
                ) {
                    break;
                }

                // A host limit is not a User-Agent refusal. Keep the same
                // request, and replace any older successful report before
                // waiting so an interrupted preflight cannot leave it usable.
                $this->get_state()->set_preflight_record([
                    'timestamp' => time(),
                    'url' => $url,
                    'http_code' => $result['http_code'],
                    'elapsed' => $result['elapsed'],
                    'ok' => null,
                    'data' => null,
                    'error' => $result['error'],
                    'error_code' => $result['error_code'],
                    'response_body_preview' => substr($result['body'] ?? '', 0, 200),
                ]);
                $this->assert_can_retry_after_interrupted_response(
                    'preflight',
                    null,
                    null,
                    new TransientInterruptionException($result['error']),
                );
            } while (true);
            if ($result['ok'] && $result['http_code'] === 200) {
                $this->get_state()->consecutive_interrupted_responses = 0;
            }
            $payload = $result["json"] ?? null;
            if ($payload !== null || self::is_reprint_error_response($result["http_code"], $result["body"])) {
                $this->audit_log("USER-AGENT OK | {$ua}", false);
                break;
            }
            $this->audit_log("USER-AGENT BLOCKED | {$ua}", false);
        }

        // Some hosts, including Hostinger, replace the site's domain in responses
        // so links and assets work on a preview domain before DNS points at the
        // host. The stored WordPress home URL stays unchanged, but this rewriting
        // can also change our JSON. For home=https://example.com:8443/blog, compare
        // example.com (the hostname, without scheme, port, or path), not the full
        // site URL, with the decoded server copy. Hostinger's plain-domain
        // replacement leaves the base64 value unchanged.
        $preflight_error = null;
        $wordpress = null;
        if (is_array($payload)) {
            $wordpress = $payload["database"]["wp"] ?? null;
        }
        if (
            is_array($wordpress)
            && array_key_exists("home_domain_b64", $wordpress)
            && $wordpress["home_domain_b64"] !== null
        ) {
            $encoded_domain = $wordpress["home_domain_b64"];
            $home = $wordpress["home"] ?? null;
            $plain_domain = is_string($home) ? parse_url($home, PHP_URL_HOST) : null;
            $decoded_domain = is_string($encoded_domain)
                ? base64_decode($encoded_domain, true)
                : false;
            if (!is_string($plain_domain) || $plain_domain === "") {
                $preflight_error = "The preflight response contains a WordPress home URL without a valid domain: "
                    . json_encode($home) . ".";
            } elseif ($decoded_domain === false || $decoded_domain === "") {
                $preflight_error = "The preflight response contains an invalid base64 WordPress home domain: "
                    . json_encode($encoded_domain) . ".";
            } elseif ($plain_domain !== $decoded_domain) {
                $preflight_error = "The preflight response changed the site domain from "
                    . "'{$decoded_domain}' to '{$plain_domain}'. A host response filter likely rewrote the response body.";
            }
        }
        if ($preflight_error === null && !empty($wordpress['multisite']['enabled'])) {
            $preflight_error = $this->get_multisite_preflight_error($wordpress['multisite']['selection'] ?? null);
        }
        if ($preflight_error !== null && is_array($payload)) {
            // Keep the response available for diagnosis, but mark it failed so
            // pulls stop instead of using rejected source metadata.
            $payload["ok"] = false;
            $payload["error"] = $preflight_error;
        }

        $nested_site_paths_file = null;
        if ($preflight_error === null && !empty($wordpress['multisite']['enabled'])
            && isset($wordpress['multisite']['selection']['nested_site_paths'])) {
            // Progress saves must not encode and write a million paths again.
            // Publish this immutable list before the small preflight record.
            // A stopped write leaves the preceding preflight/list pair usable;
            // a later preflight with different paths gets a different file.
            $paths_json = json_encode($wordpress['multisite']['selection']['nested_site_paths'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $nested_site_paths_file = 'multisite-paths-' . hash('sha256', $paths_json) . '.json';
            $path = wp_join_unix_paths($this->pull_state_directory, $nested_site_paths_file);
            if (!is_file($path)) {
                if (file_put_contents($path . '.tmp', $paths_json) !== strlen($paths_json) || !rename($path . '.tmp', $path)) {
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI filesystem error, not HTML.
                    throw new RuntimeException('Cannot save multisite child paths to ' . $path . '.');
                }
            }
            unset($paths_json, $wordpress, $result['json'], $result['body']);
            unset($payload['database']['wp']['multisite']['selection']['nested_site_paths']);
        }

        $entry = [
            "timestamp" => time(),
            "url" => $url,
            "http_code" => (int) ($result["http_code"] ?? 0),
            "elapsed" => (float) ($result["elapsed"] ?? 0),
            "ok" => is_array($payload) ? ($payload["ok"] ?? null) : null,
            "data" => $payload,
            "nested_site_paths_file" => $nested_site_paths_file,
            "error" => $preflight_error ?? $result["error"] ?? null,
            "error_code" => $preflight_error !== null ? "PREFLIGHT_FAILED" : ( $result["error_code"] ?? null ),
            "response_body_preview" => $payload === null && isset($result["body"])
                ? substr((string) $result["body"], 0, 200)
                : null,
        ];

        $this->get_state()->set_preflight_record($entry);

        // Store WordPress version at the top level for easy access
        $wp_version = $payload["database"]["wp"]["wp_version"] ?? null;
        if (is_string($wp_version) && $wp_version !== "") {
            $this->get_state()->version = $wp_version;
        }

        // Store the remote protocol version for the preflight assertion.
        if (isset($payload["protocol_version"])) {
            $this->get_state()->remote_protocol_version = (int) $payload["protocol_version"];
        } else {
            $this->get_state()->remote_protocol_version = null;
        }

        if ($preflight_error !== null) {
            $this->save_state();
            $this->audit_log(
                "PREFLIGHT RESULT | " . json_encode($entry),
                false,
            );
            return;
        }

        // Detect webhost environment from preflight data.
        // The host analyzers score based on preflight signals. We also
        // check the filesystem root for a __wp__ symlink as a fallback
        // when the remote preflight didn't report enough filesystem data.
        $detected_webhost = is_array($payload) ? detect_host($payload) : 'other';
        if (
            $detected_webhost === 'other'
            && LocalLink::is_link(wp_join_unix_paths($this->filesystem_root, '__wp__'))
        ) {
            $detected_webhost = 'wpcloud';
        }
        $this->get_state()->webhost = $detected_webhost;
        $this->audit_log("WEBHOST DETECTED | {$detected_webhost}", true);

        $this->save_state();

        $this->audit_log(
            "PREFLIGHT RESULT | " . json_encode($entry),
            false,
        );

        foreach ($payload["wp_content"]["unavailable_paths_b64"] ?? [] as $encoded_path) {
            $path = is_string($encoded_path) ? base64_decode($encoded_path, true) : false;
            if ($path === false || $path === "") {
                continue;
            }
            $message = "The remote server could not inspect {$path}. Its contents may be missing from the pull.";
            $this->audit_log("PREFLIGHT WARNING | {$message}", true);
            $this->progress->print_line("Warning: {$message}\n");
            $this->output_progress([
                "type" => "warning",
                "phase" => "preflight",
                "path" => $path,
                "message" => $message,
            ], true);
        }

        // Log non-standard WordPress directory layouts for awareness
        $paths = $payload["database"]["wp"]["paths_urls"] ?? null;
        if (is_array($paths)) {
            $abspath = $this->clean_preflight_path($paths["abspath"] ?? null);
            $content_dir = $this->clean_preflight_path($paths["content_dir"] ?? null);
            $uploads_basedir = $this->clean_preflight_path(
                $paths["uploads"]["basedir"] ?? null,
            );
            if (
                $abspath !== null &&
                $content_dir !== null &&
                $content_dir !== wp_join_unix_paths($abspath, "wp-content")
            ) {
                $this->audit_log(
                    "NON-STANDARD LAYOUT | wp-content is at {$content_dir} " .
                        "(expected {$abspath}/wp-content)",
                );
            }
            if (
                $content_dir !== null &&
                $uploads_basedir !== null &&
                !Utils::path_is_same_as_or_descendant_of($uploads_basedir, $content_dir)
            ) {
                $this->audit_log(
                    "NON-STANDARD LAYOUT | uploads at {$uploads_basedir} " .
                        "is outside wp-content ({$content_dir})",
                );
            }
        }

        $this->fetch_runtime_files();

        $this->apply_reported_request_body_limit();
    }

    /**
     * Check selected-site metadata at the HTTP response boundary, before saving
     * it as a usable preflight. Old sources without nested_site_paths still
     * work, but cannot protect child-site links below the selected URL base.
     *
     * @param mixed $selection Decoded database.wp.multisite.selection from JSON.
     * @return string|null The first invalid field, or null when the response is usable.
     */
    private function get_multisite_preflight_error($selection): ?string
    {
        if (!is_array($selection)) {
            return 'The preflight response lacks a multisite selection object. Update the remote Reprint Server.';
        }
        foreach (['site_id', 'network_id'] as $field) {
            $value = $selection[$field] ?? null;
            // JSON IDs must be integers, not floats or strings that PHP can cast.
            if (!is_int($value) || $value < 1) {
                return 'The preflight multisite ' . $field . ' must be a positive integer; received ' . json_encode($value) . '.';
            }
        }
        $prefix = $selection['base_prefix'] ?? null;
        // This is WordPress's wpdb::set_prefix() alphabet, not MySQL's identifier
        // grammar. It also excludes SQL quote bytes before table names are built.
        if (!is_string($prefix) || preg_match('/\A[A-Za-z0-9_]+\z/', $prefix) !== 1) {
            return 'The preflight multisite base_prefix must contain only ASCII letters, digits and underscores; received ' . json_encode($prefix) . '.';
        }
        foreach (['home_url', 'site_url', 'content_url', 'uploads_url', 'network_content_url'] as $field) {
            $value = $selection[$field] ?? null;
            $url = is_string($value) ? WPURL::parse($value) : false;
            // Keep the source spelling: it must match URLs in the dump.
            // WHATWG also accepts https:example.test; source bases need ://.
            if (!$url || !in_array($url->protocol, ['http:', 'https:'], true)
                || stripos($value, $url->protocol . '//') !== 0
                || $url->username !== '' || $url->password !== ''
                || strpbrk($url->href, '?#') !== false) {
                return 'The preflight multisite ' . $field . ' must contain HTTP(S) URLs without credentials, queries or fragments; received ' . json_encode($value) . '.';
            }
        }
        if (array_key_exists('nested_site_paths', $selection)) {
            if (!is_array($selection['nested_site_paths'])) {
                return 'The preflight multisite nested_site_paths must be an object of source origins and path lists.';
            }
            foreach ($selection['nested_site_paths'] as $origin => $paths) {
                $url = is_string($origin) ? WPURL::parse($origin) : false;
                if (!$url || !in_array($url->protocol, ['http:', 'https:'], true)
                    || stripos($origin, $url->protocol . '//') !== 0
                    || $url->username !== '' || $url->password !== '' || $url->pathname !== '/'
                    || strpbrk($url->href, '?#') !== false || !is_array($paths)) {
                    return 'The preflight multisite nested_site_paths requires an HTTP(S) origin and a path list; received origin ' . json_encode($origin) . '.';
                }
                foreach ($paths as $path) {
                    if (!is_string($path) || $path === '' || $path[0] !== '/') {
                        return 'Each preflight multisite nested_site_paths entry must start with /; received ' . json_encode($path) . '.';
                    }
                }
            }
        }
        return null;
    }

    /**
     * Download auto_prepend_file and auto_append_file scripts into
     * state_dir/runtime_files/.
     *
     * Called on every preflight: the directory is wiped and recreated
     * so it always reflects the current server state.  Download
     * failures are tolerated since the scripts may live on paths not
     * accessible to the web server process.
     */
    private function fetch_runtime_files(): void
    {
        $runtime_dir = wp_join_unix_paths($this->state_dir, "runtime_files");

        // Always wipe and recreate so the directory reflects current state.
        if (is_dir($runtime_dir)) {
            Utils::remove_without_following_links($runtime_dir);
            $this->audit_log("RUNTIME FILES | deleted {$runtime_dir}");
        }

        $ini_all = $this->get_state()->get('preflight.runtime.ini_get_all');
        $files = [];
        foreach (["auto_prepend_file", "auto_append_file"] as $key) {
            $path = $ini_all[$key] ?? "";
            if (is_string($path) && $path !== "") {
                $files[] = $path;
            }
        }
        $files = array_values(array_unique($files));

        if (empty($files)) {
            $this->audit_log("RUNTIME FILES | no prepend/append scripts to download");
            return;
        }

        mkdir($runtime_dir, 0755, true);

        $this->audit_log(
            "RUNTIME FILES | downloading " . count($files) . " script(s): " .
                implode(", ", $files),
        );

        $downloaded = $this->fetch_files_into($runtime_dir, $files);
        $this->audit_log("RUNTIME FILES | downloaded {$downloaded}/" . count($files) . " script(s)");
    }

    /**
     * Download a list of remote absolute paths into $path,
     * preserving their directory structure.
     *
     * Issues one file_fetch request per parent directory so that an
     * inaccessible directory doesn't block the others. Download failures
     * are logged as non-fatal; invalid received paths stop the caller.
     *
     * @return int Number of files successfully downloaded.
     */
    private function fetch_files_into(string $path, array $files): int
    {
        $by_dir = [];
        foreach ($files as $f) {
            $parent = dirname($f);
            if ($parent !== "" && $parent !== ".") {
                $by_dir[Utils::trim_right_slash($parent, $this->get_state()->remote_path_format())][] = $f;
            }
        }

        $downloaded = 0;

        foreach ($by_dir as $directory => $dir_files) {
            $tmp = tempnam(sys_get_temp_dir(), "fetch-into-");
            if ($tmp === false) {
                continue;
            }
            $encoded_files = [];
            foreach ($dir_files as $remote_absolute_path) {
                $encoded_files[] = [
                    "path" => base64_encode($remote_absolute_path),
                ];
            }
            file_put_contents(
                $tmp,
                json_encode($encoded_files, JSON_UNESCAPED_SLASHES)
            );

            $post_data = [
                "file_list" => new \CURLFile($tmp, "application/json", "file_list"),
            ];
            ["url" => $url, "params" => $request_params] = $this->build_request("file_fetch", null, ["directory" => [$directory]]);
            $post_data = array_merge($request_params, $post_data);

            $context = new StreamingContext();
            $context->file_handle = null;
            $context->file_path = null;
            $context->file_ctime = null;

            $context->on_chunk = function ($chunk) use ($path, $dir_files, $context, &$downloaded) {
                $chunk_type = $chunk["headers"]["x-chunk-type"] ?? "";

                if ($chunk_type === "file") {
                    $raw = $chunk["headers"]["x-file-path"] ?? "";
                    $remote_absolute_path = base64_decode($raw, true);
                    if ($remote_absolute_path === false || $remote_absolute_path === "") {
                        return;
                    }

                    if (!in_array($remote_absolute_path, $dir_files, true)) {
                        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception is logged as CLI text.
                        throw new \RuntimeException("The source returned an unrequested runtime file: {$remote_absolute_path}");
                    }

                    $is_first = ($chunk["headers"]["x-first-chunk"] ?? "0") === "1";
                    $is_last = ($chunk["headers"]["x-last-chunk"] ?? "0") === "1";
                    $local_absolute_path = wp_join_unix_paths($path, $remote_absolute_path);

                    if ($is_first) {
                        if ($context->file_handle) {
                            fclose($context->file_handle);
                            $context->file_handle = null;
                        }
                        $dir = dirname($local_absolute_path);
                        if (!is_dir($dir)) {
                            @mkdir($dir, 0755, true);
                        }
                        $context->file_handle = @fopen($local_absolute_path, "wb");
                        $context->file_path = $local_absolute_path;
                    }

                    if ($context->file_handle && isset($chunk["body"])) {
                        fwrite($context->file_handle, $chunk["body"]);
                    }

                    if ($is_last && $context->file_handle) {
                        fclose($context->file_handle);
                        $context->file_handle = null;
                        $downloaded++;
                        $this->audit_log("Saved {$remote_absolute_path} → {$local_absolute_path}");
                    }
                } elseif ($chunk_type === "error") {
                    $body = json_decode($chunk["body"] ?? "{}", true);
                    $error_path = isset($body["path"]) ? base64_decode($body["path"]) : "unknown";
                    $this->audit_log("Fetch error for {$error_path}: " . ($body["message"] ?? "unknown"));
                } elseif ($chunk_type === "completion") {
                    $context->saw_completion = true;
                }
            };

            try {
                $this->fetch_streaming($url, $context, $post_data, "file_fetch");
            } catch (\RuntimeException $e) {
                $this->audit_log(
                    "Fetch failed for directory {$directory} (non-fatal): " .
                        substr($e->getMessage(), 0, 200),
                );
            } finally {
                @unlink($tmp);

                if ($context->file_handle) {
                    fclose($context->file_handle);
                }
            }
        }

        return $downloaded;
    }

    /**
     * Assert that a preflight has already been run and stored in state.
     * Commands which use saved source data must reject a failed report. Local
     * SQL commands can run without preflight, but cannot use a rejected report.
     */
    private function require_preflight(): void
    {
        $entry = $this->get_state()->preflight_record();
        if (!is_array($entry) || empty($entry["data"])) {
            throw new RuntimeException(
                "No preflight data found. Run 'preflight' or 'preflight-assert' first.",
            );
        }
        if (!empty($entry["error"])) {
            // The client rejected this response; keep it for diagnosis, not downloads.
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI error, never HTML.
            throw new RuntimeException($entry["error"]);
        }
    }

    /**
     * Command: preflight
     *
     * Prints the full preflight response as one JSON line to stdout.
     * The preflight itself already ran in run_preflight() — this just
     * outputs the stored result.
     */
    private function run_preflight_report(): void
    {
        $entry = $this->get_state()->preflight_record();
        if ($entry === null) {
            throw new RuntimeException("No preflight data available.");
        }
        $error = $this->get_preflight_error();
        $this->last_error_code = $error['code'] ?? null;
        $entry["status"] = $error === null ? "complete" : "error";
        $entry["error"] = $error['message'] ?? null;
        $entry["error_code"] = $this->last_error_code;
        $entry["message"] = $error === null ? "Preflight passed." : "Error: " . $error['message'];
        $this->command_report_details = $error === null ? [] : array_intersect_key($entry, array_flip(['error', 'error_code', 'http_code']));
        // @TODO: Store paths as base64 strings, not raw strings, since paths can contain arbitrary bytes
        echo json_encode($entry, JSON_UNESCAPED_SLASHES) . "\n";
        $this->write_progress_file($entry["error"]);
        $this->exit_code = $error === null ? 0 : 1;
    }

    /**
     * Command: preflight-assert
     *
     * Inspects the preflight response (already fetched by run_preflight())
     * and sets exit code 0 if migration looks feasible, code 1 if not.
     * Prints a human-readable pass/fail summary in terminal mode or one
     * structured result in JSONL mode.
     */
    private function run_preflight_assert(): void
    {
        $entry = $this->get_state()->preflight_record();
        $data = $entry["data"] ?? null;
        $error = $this->get_preflight_error();
        $checks = [];
        $all_pass = $error === null;

        // 1. Server responded OK
        $http_ok = ($entry["http_code"] ?? 0) === 200;
        $checks[] = [
            "label" => "Server responded",
            "pass" => $http_ok,
            "detail" => $http_ok
                ? "HTTP 200"
                : ( $error['message'] ?? "HTTP " . ( $entry["http_code"] ?? "no response" ) ),
        ];
        if (!$http_ok) {
            $all_pass = false;
        }

        // 2. Top-level ok flag
        $top_ok = is_array($data) && !empty($data["ok"]);
        $checks[] = [
            "label" => "Preflight OK",
            "pass" => $top_ok,
            "detail" => $top_ok
                ? "passed"
                : ( $error['message'] ?? $data["error"] ?? "preflight not ok" ),
        ];
        if (!$top_ok) {
            $all_pass = false;
        }

        // 3. Protocol version
        $remote_ver = $this->get_state()->remote_protocol_version ?? null;
        if ($remote_ver === null) {
            $proto_ok = false;
            $proto_detail = "Remote export plugin does not report a protocol version. Update the export plugin.";
        } elseif ($remote_ver < PULL_PROTOCOL_VERSION) {
            $proto_ok = false;
            $proto_detail = "Remote protocol v{$remote_ver} does not match client protocol v" . PULL_PROTOCOL_VERSION . ". Update the export plugin.";
        } elseif ($remote_ver > PULL_PROTOCOL_VERSION) {
            $proto_ok = false;
            $proto_detail = "Remote protocol v{$remote_ver} does not match client protocol v" . PULL_PROTOCOL_VERSION . ". Update the Reprint client.";
        } else {
            $proto_ok = true;
            $proto_detail = "remote v{$remote_ver}, client v" . PULL_PROTOCOL_VERSION;
        }
        $checks[] = [
            "label" => "Protocol compatible",
            "pass" => $proto_ok,
            "detail" => $proto_detail,
        ];
        if (!$proto_ok) {
            $all_pass = false;
        }

        // 4. Filesystem accessible
        $fs = $data["filesystem"] ?? null;
        $fs_ok = is_array($fs) && !empty($fs["ok"]);
        $checks[] = [
            "label" => "Filesystem accessible",
            "pass" => $fs_ok,
            "detail" => $fs_ok
                ? "directories readable"
                : ($fs["error"] ?? "filesystem check failed"),
        ];
        if (!$fs_ok) {
            $all_pass = false;
        }

        // 5. Database accessible
        $db = $data["database"] ?? null;
        $db_ok = is_array($db) && !empty($db["connected"]);
        $checks[] = [
            "label" => "Database accessible",
            "pass" => $db_ok,
            "detail" => $db_ok
                ? ($db["version"] ?? "connected")
                : ($db["error"] ?? "database check failed"),
        ];
        if (!$db_ok) {
            $all_pass = false;
        }

        // 6. Response streaming won't be double-compressed
        $limits = $data["limits"] ?? null;
        $stream_ok = true;
        if (is_array($limits) && isset($limits["zlib_output_compression_can_be_disabled"])) {
            $stream_ok = $limits["zlib_output_compression_can_be_disabled"] !== false;
        }
        $checks[] = [
            "label" => "Response streaming won't be double-compressed",
            "pass" => $stream_ok,
            "detail" => $stream_ok
                ? "zlib.output_compression can be disabled"
                : "zlib.output_compression is on and cannot be disabled",
        ];
        if (!$stream_ok) {
            $all_pass = false;
        }

        // We do not check for any encoding issues here. We'll move over
        // the entire database as it is.

        // Print the terminal summary or emit one structured result.
        $human_summary = "";
        $failed_checks = [];
        foreach ($checks as $check) {
            $icon = $check["pass"] ? "PASS" : "FAIL";
            $human_summary .= "[{$icon}] " . TerminalProgress::escape_text($check["label"] . ": " . $check["detail"]) . "\n";
            if (!$check["pass"]) {
                $failed_checks[] = "{$check["label"]}: {$check["detail"]}";
            }
        }
        if (!$all_pass && $error === null) {
            $error = ['code' => 'PREFLIGHT_FAILED', 'message' => implode("\n", $failed_checks)];
        }
        $this->last_error_code = $error['code'] ?? null;

        $message = $all_pass
            ? "Migration looks feasible."
            : "Error: " . $error['message'];
        $human_summary .= "\n" . TerminalProgress::escape_text($message) . "\n";
        $this->progress->show_lifecycle_line($human_summary);
        $this->output_progress([
            "type" => "preflight_assertion",
            "command" => "preflight-assert",
            "status" => $all_pass ? "complete" : "error",
            "checks" => $checks,
            "error" => $error['message'] ?? null,
            "error_code" => $this->last_error_code,
            "message" => $message,
        ], true);

        $this->write_progress_file($error['message'] ?? null);
        $this->exit_code = $all_pass ? 0 : 1;
    }

    /**
     * Read the failure from the saved report without changing its raw data.
     *
     * The saved error also rejects low-level downloads. Do not store display-only
     * database check failures there: files-pull can run without a database.
     *
     * @return array|null { Failure details, or null when the preflight passed.
     *     @type string $code    Machine-readable failure code.
     *     @type string $message Failure detail for display.
     * }
     */
    public function get_preflight_error(): ?array
    {
        $entry = $this->get_state()->preflight_record();
        if ($entry === null) {
            return ['code' => 'PREFLIGHT_REQUIRED', 'message' => "No preflight data found. Run 'preflight' first."];
        }
        if ( ( $entry["http_code"] ?? 0 ) !== 200 ) {
            $diagnosis = $this->diagnose_http_error(
                $entry["http_code"] ?? 0,
                $entry["response_body_preview"] ?? null,
                null,
                Utils::endpoint_url($this->remote_reprint_api_url, 'preflight')
            );
            return [
                'code' => $entry["error_code"] ?? $diagnosis['code'],
                'message' => $entry["error"] ?? $diagnosis['message'],
            ];
        }
        if (!empty($entry["error"])) {
            return ['code' => $entry["error_code"] ?? 'PREFLIGHT_FAILED', 'message' => $entry["error"]];
        }
        $data = $entry["data"] ?? null;
        if (!is_array($data) || !array_key_exists("ok", $data)) {
            return [
                'code' => 'INVALID_PREFLIGHT_RESPONSE',
                'message' => "The remote server returned HTTP 200 without a preflight JSON object containing an 'ok' field.",
            ];
        }
        if (!empty($data["ok"])) {
            return null;
        }
        return [
            'code' => 'PREFLIGHT_FAILED',
            'message' => $data["error"] ?? $data["filesystem"]["error"] ?? $data["database"]["error"]
                ?? "The remote server reported that preflight did not pass (ok=false).",
        ];
    }

    /**
     * Build request params for an endpoint using the adaptive tuner.
     */
    private function get_tuned_params(string $endpoint): array
    {
        if (!$this->tuner instanceof AdaptiveTuner) {
            return [];
        }
        $params = $this->tuner->get_request_params($endpoint);
        if ($endpoint === "sql_chunk") {
            /**
             * Ask the exporter to omit source rows that should not enter the local clone.
             *
             * The protocol is intentionally data-shaped instead of exporter-defined
             * tokens: table_name_without_prefix is resolved against the remote site's table prefix,
             * column is matched against the source table metadata, and value_base64 lets
             * the exporter compare binary bytes without interpolating the raw
             * value into SQL. _edit_lock is ephemeral editor session state and would
             * otherwise create stale "being edited" notices in the pulled site.
             */
            $params["skip_rows"] = [
                [
                    "table_name_without_prefix" => "postmeta",
                    "column" => "meta_key",
                    "value_base64" => base64_encode("_edit_lock"),
                ],
            ];

            // Tell the server about the target max_allowed_packet so it can
            // cap SQL statements to a size the target can actually apply.
            if ($this->max_allowed_packet !== null) {
                $params["max_allowed_packet"] = $this->max_allowed_packet;
            }
        }
        if (!empty($params)) {
            $this->audit_log(
                "TUNER REQUEST | endpoint={$endpoint} | params=" .
                    json_encode($params),
                false,
            );
        }
        return $params;
    }

    private function handle_tuner_error(string $endpoint, array $error): void
    {
        if (!$this->tuner instanceof AdaptiveTuner) {
            return;
        }

        $decision = $this->tuner->tune_after_error($endpoint, $error);
        $log = [
            "TUNER ERROR",
            "endpoint={$endpoint}",
            "decision={$decision["decision"]}",
            "http_code=" . (int) ($decision["http_code"] ?? 0),
            "timeout=" . (!empty($decision["timeout"]) ? "yes" : "no"),
            "curl_errno=" . (int) ($decision["curl_errno"] ?? 0),
            "error_backoff_remaining=" .
                (int) ($decision["error_backoff_remaining"] ?? 0),
        ];
        if (!empty($decision["size_key"])) {
            $log[] =
                $decision["size_key"] . "=" . (int) ($decision["size_value"] ?? 0);
        }
        $this->audit_log(implode(" | ", $log), false);
    }

    /**
     * Record request metrics, apply tuning decisions, and sleep if needed.
     */
    private function finalize_tuned_request(
        string $endpoint,
        float $wall_time,
        array $response_stats
    ): void {
        if (!$this->tuner instanceof AdaptiveTuner) {
            return;
        }

        $decision = $this->tuner->tune_after_response($endpoint, [
            "wall_time" => $wall_time,
            "server_time" => $response_stats["server_time"] ?? null,
            "status" => $response_stats["status"] ?? null,
            "bytes_processed" => $response_stats["bytes_processed"] ?? null,
            "entries_processed" => $response_stats["entries_processed"] ?? null,
            "sql_bytes" => $response_stats["sql_bytes"] ?? null,
            "ttfb" => $response_stats["ttfb"] ?? null,
            "total_time" => $response_stats["total_time"] ?? null,
            "memory_used" => $response_stats["memory_used"] ?? null,
            "memory_limit" => $response_stats["memory_limit"] ?? null,
        ]);

        $log = [
            "TUNER RESULT",
            "endpoint={$endpoint}",
            "decision={$decision["decision"]}",
            "status=" . ($decision["status"] ?? "unknown"),
            "elapsed=" . sprintf("%.3f", $decision["elapsed"] ?? 0) . "s",
            "server_time=" .
                sprintf("%.3f", (float) ($decision["server_time"] ?? 0)) .
                "s",
            "wall_time=" .
                sprintf("%.3f", (float) ($decision["wall_time"] ?? 0)) .
                "s",
        ];

        if (isset($decision["work_done"]) && $decision["work_done"] !== null) {
            $log[] = "work=" . (int) $decision["work_done"];
        }
        if (isset($decision["throughput"]) && $decision["throughput"] !== null) {
            $log[] =
                "throughput=" . sprintf("%.2f", $decision["throughput"]);
        }
        if (isset($decision["throughput_ema"]) && $decision["throughput_ema"] !== null) {
            $log[] = "ema=" . sprintf("%.2f", $decision["throughput_ema"]);
        }
        if (isset($decision["throughput_ratio"]) && $decision["throughput_ratio"] !== null) {
            $log[] =
                "ratio=" . sprintf("%.2f", (float) $decision["throughput_ratio"]);
        }
        if (!empty($decision["size_key"])) {
            $log[] =
                $decision["size_key"] . "=" . (int) ($decision["size_value"] ?? 0);
        }
        if (isset($decision["error_backoff_remaining"])) {
            $log[] =
                "error_backoff=" . (int) $decision["error_backoff_remaining"];
        }
        $log[] = "duty=" . sprintf("%.2f", $decision["duty"] ?? 0);
        $log[] =
            "sleep=" .
            sprintf("%.2f", $decision["sleep_seconds"] ?? 0) .
            "s";
        $this->audit_log(implode(" | ", $log), false);

        $sleep = (float) ($decision["sleep_seconds"] ?? 0);
        if ($sleep > 0) {
            usleep((int) round($sleep * 1_000_000));
        }
    }

    /**
     * Command: files-pull
     *
     * Unified file synchronization that auto-detects initial vs delta mode:
     * - No prior completed files-pull → initial mode (index all, fetch all)
     * - Prior completed files-pull → delta mode (re-index, diff, fetch changes)
     * - In-progress files-pull → resume from saved state
     *
     * Both modes share the same pipeline: index → diff → fetch. Partial source
     * responses and temporary request failures continue in this process while
     * PHP has memory headroom.
     * Otherwise the saved partial state leaves exit code 2 for the next process.
     * Three consecutive temporary request failures without cursor progress end
     * the process with exit code 3; HTTP 429 allows four attempts.
     */
    public function run_files_pull(): void
    {
        do {
            $this->run_files_pull_until_complete_or_partial_response();
        } while (
            $this->get_state()->active_resumable_command->completion_state === "partial"
            && !$this->shutdown_requested
            && $this->has_memory_for_another_files_pull_request()
        );
    }

    /** Runs files-pull until it completes or receives a partial source response. */
    private function run_files_pull_until_complete_or_partial_response(): void
    {
        $sender_state_path = wp_join_unix_paths(
            dirname($this->pull_state_directory),
            "push",
            "sender.json"
        );
        if (is_file($sender_state_path)) {
            throw new RuntimeException(
                "Finish the unfinished files-push before running files-pull."
            );
        }

        $active_resumable_command =
            $this->get_state()->active_resumable_command;
        $state_command = $active_resumable_command->command_name ?? null;

        $current_status =
            $state_command === "files-pull"
                ? $active_resumable_command->completion_state ?? null
                : null;
        $has_progress =
            $state_command === "files-pull" &&
            $current_status !== null &&
            $current_status !== "complete";

        $resuming_diff =
            $has_progress
            && $active_resumable_command->current_stage === "diff";
        if (!$resuming_diff) {
            $this->pull_index_journal->apply_pending_records($this->get_state()->remote_path_format());
        }
        $this->assert_files_pull_path_selection_unchanged_while_resuming($has_progress);
        $this->assert_local_followed_symlinks_root_unchanged();

        // Already completed.
        if ($current_status === "complete") {
            $this->pull_index_journal->remove_empty_wal();
            $remote_index_entry_count = $this->remote_index_entry_count();
            $this->progress->clear_progress_line();

            $this->audit_log(
                sprintf("files-pull already complete: %d remote index entries", $remote_index_entry_count),
                true,
            );

            $this->progress->show_lifecycle_line("files-pull already complete: {$remote_index_entry_count} remote index entries\n");
            $this->progress->show_lifecycle_line("To re-sync, run with --abort first to clear state.\n");
            $this->output_progress([
                "type" => "lifecycle",
                "event" => "already_complete",
                "command" => "files-pull",
                "files_indexed" => $remote_index_entry_count,
                "message" => "files-pull already complete: {$remote_index_entry_count} remote index entries",
            ], true);
            return;
        }

        // Filter out "." and ".." explicitly: standard PHP scandir() returns them,
        // but WASM PHP (WordPress Playground) does not, so a `count <= 2` shortcut
        // would mis-classify directories with one or two real entries as empty.
        $is_empty = !is_dir($this->filesystem_root) || count(array_diff(
            scandir($this->filesystem_root) ?: [],
            [".", ".."]
        )) === 0;

        // A remote index from a prior completed sync means the next run is a delta:
        // create the next remote index, compare it with the remote index, and fetch
        // only changes.
        $is_delta =
            file_exists($this->remote_index_file) &&
            filesize($this->remote_index_file) > 0;

        // Resuming an in-progress sync
        if ($has_progress) {
            // Keep the current batch counters across requests in this invocation.
            // They reset only when the batch completes or is rebuilt in
            // fetch_files_from_list(). Resetting them on entry would make the
            // progress counter dip between pull retries.
            $remote_index_entry_count = $this->remote_index_entry_count();


            $stage = $this->get_state()->active_resumable_command->current_stage ?? "index";
            $this->audit_log(
                sprintf(
                    "RESUME files-pull | stage=%s | remote_index_entries=%d",
                    $stage,
                    $remote_index_entry_count,
                ),
                true,
            );

            $this->progress->show_lifecycle_line("Resuming files-pull\n");
            $this->progress->show_lifecycle_line("  Stage: {$stage}\n");
            $this->progress->show_lifecycle_line("  Remote index entries: {$remote_index_entry_count}\n");
            $this->output_progress([
                "type" => "lifecycle",
                "event" => "resuming",
                "command" => "files-pull",
                "stage" => $stage,
                "index_size" => $remote_index_entry_count,
                "message" => "Resuming files-pull (stage: {$stage}, remote index entries: {$remote_index_entry_count})",
            ], true);
        } else {
            // Starting fresh — validate that the filesystem root is empty.
            // A delta sync ($is_delta) naturally has a non-empty filesystem root
            // because we put those files there during the initial sync.
            if (
                $this->files_pull_mode === "catch-up"
                && !$is_empty
                && !$is_delta
                && $this->fs_root_nonempty_behavior === 'error'
            ) {
                throw new RuntimeException(
                    "Filesystem root is not empty and no cursor found. " .
                        "Either clear the filesystem root, use --abort flag, or use --on-fs-root-nonempty=preserve-local to sync while preserving the existing content.",
                );
            }

            // The empty WAL blocks files-diff and files-push before the first
            // pull checkpoint can make this lifecycle resumable.
            $this->pull_index_journal->open();
            $this->get_state()->active_resumable_command->command_name = "files-pull";
            $this->get_state()->active_resumable_command->completion_state = "in_progress";
            $this->get_state()->active_resumable_command->current_stage = "index";
            $this->get_state()->files_pull_path_selection_fingerprint =
                $this->files_pull_path_selection_fingerprint();
            // Recorded before any core is downloaded, so a pull that is
            // interrupted and aborted still leaves a record of its core.
            if ($this->pull_wp_core_abspath !== null) {
                $wp_core_entry = $this->current_wp_core_entry();
                if (!in_array($wp_core_entry, $this->get_state()->wp_core_in_filesystem_root, true)) {
                    $this->get_state()->wp_core_in_filesystem_root[] = $wp_core_entry;
                }
            }
            $this->get_state()->diff = new FileDiffProgressState();
            $this->get_state()->index = new RemoteFileIndexCursorState();
            $this->get_state()->fetch = new FetchListProgressState();
            $this->get_state()->files_pull_summary = new FilesPullSummaryState();
            $this->progress_reporter->reset_file_counters();
            $this->save_state();

            if ($is_delta) {
                $remote_index_entry_count = $this->remote_index_entry_count();

                $this->audit_log(
                    "START files-pull (delta) | remote_index_entries={$remote_index_entry_count}",
                    true,
                );

                $this->progress->show_lifecycle_line("Starting files-pull (delta)\n");
                $this->progress->show_lifecycle_line("  Remote index entries: {$remote_index_entry_count}\n");
                $this->progress->show_lifecycle_line("  Stage: index\n");
                $this->output_progress([
                    "type" => "lifecycle",
                    "event" => "starting",
                    "command" => "files-pull",
                    "delta" => true,
                    "index_size" => $remote_index_entry_count,
                    "message" => "Indexing files",
                ], true);
            } else {
                $this->audit_log(
                    "START files-pull ({$this->fs_root_nonempty_behavior} mode, ".($is_empty ? 'empty directory' : 'non-empty directory').")",
                    true,
                );

                $this->progress->show_lifecycle_line("Starting files-pull\n");
                $this->output_progress([
                    "type" => "lifecycle",
                    "event" => "starting",
                    "command" => "files-pull",
                    "message" => "Indexing files",
                ], true);
            }
        }

        $this->get_state()->active_resumable_command->command_name = "files-pull";
        $this->get_state()->active_resumable_command->completion_state = "in_progress";
        $this->save_state();

        $stage = $this->get_state()->active_resumable_command->current_stage ?? "index";
        if ($stage !== "diff") {
            $this->pull_index_journal->open();
        }

        $starting_diff_stage = false;
        if ($stage === "index") {
            $complete = $this->fetch_next_remote_index();
            if (!$complete) {
                $this->get_state()->active_resumable_command->completion_state = "partial";
                $this->save_state();
                return;
            }
            if ($this->follow_symlinks) {
                $this->discover_symlink_targets();
                if ($this->shutdown_requested) {
                    $this->get_state()->active_resumable_command->completion_state = "partial";
                    $this->save_state();
                    return;
                }
            }
            $this->sort_next_remote_index_file();
            if ($this->files_pull_mode === "mirror") {
                $stage = "local-index";
                $this->get_state()->active_resumable_command->current_stage = $stage;
                $this->pull_index_journal->close();
                $this->save_state();
            } else {
                $starting_diff_stage = true;
            }
        }

        if ($stage === "local-index") {
            $this->output_progress([
                "type" => "lifecycle",
                "event" => "stage",
                "command" => "files-pull",
                "stage" => "local-index",
                "message" => "Indexing local files",
            ], true);
            $this->ensure_local_index_exists();
            MappedRemoteIndexBuilder::build([
                "remote_index_file" => $this->next_remote_index_file,
                "mapped_remote_index_file" => $this->mapped_remote_index_file,
                "filesystem_root" => $this->filesystem_root,
                "path_mapper" => $this->path_mapper(),
                "excluded_remote_absolute_path_prefixes" =>
                    $this->pull_excluded_files_with_path_prefixes,
            ]);
            $this->build_files_pull_mirror_local_changes();
            $starting_diff_stage = true;
        }

        if ($starting_diff_stage) {
            $this->get_state()->active_resumable_command->current_stage = "diff";
            $this->get_state()->diff = new FileDiffProgressState();
            $this->pull_index_journal->close();
            if (file_exists($this->fetch_list_file)) {
                @unlink($this->fetch_list_file);
                $this->audit_log(
                    "FILE DELETE | {$this->fetch_list_file} | clearing before diff stage",
                );
            }
            $this->save_state();
            $stage = "diff";
        }

        $starting_mirror_stage = false;
        $starting_fetch_stage = false;
        if ($stage === "diff") {
            $this->output_progress([
                "type" => "lifecycle",
                "event" => "stage",
                "command" => "files-pull",
                "stage" => "diff",
                "message" => "Comparing file indexes",
            ], true);
            $complete = $this->compare_remote_indexes_and_build_fetch_list();
            if (!$complete) {
                $this->get_state()->active_resumable_command->completion_state = "partial";
                $this->save_state();
                return;
            }

            if ($this->files_pull_mode === "mirror") {
                $stage = "mirror";
                $this->get_state()->active_resumable_command->current_stage = $stage;
                $this->save_state();
                $starting_mirror_stage = true;
            } else {
                $starting_fetch_stage = true;
            }
        }

        if ($stage === "mirror") {
            $this->output_progress([
                "type" => "lifecycle",
                "event" => "stage",
                "command" => "files-pull",
                "stage" => "mirror",
                "message" => "Planning local file changes",
            ], true);
            if ($starting_mirror_stage) {
                $this->pull_index_journal->open();
            }
            $this->build_files_pull_mirror_fetch_list();
            $this->pull_index_journal->flush();
            $starting_fetch_stage = true;
        }

        if ($starting_fetch_stage) {
            $has_files_to_fetch =
                file_exists($this->fetch_list_file) &&
                filesize($this->fetch_list_file) > 0;
            $stage = "fetch";
            $this->get_state()->active_resumable_command->current_stage = $stage;
            // Save the fetch stage before applying the WAL. From this stage,
            // startup applies any pending WAL before it resumes the fetch list.
            $this->save_state();
            $this->pull_index_journal->apply_pending_records($this->get_state()->remote_path_format());
            $this->remove_local_plan_directory(
                wp_join_unix_paths($this->pull_state_directory, "mirror-plan")
            );

            // In pull mode, finalize the scanning line with a checkmark
            // and start the download progress on a fresh line.
            if ($has_files_to_fetch && $this->progress->is_mode('pipeline')) {
                $green = "\033[32m";
                $dim = "\033[2m";
                $r = "\033[0m";
                $scanned = number_format($this->next_remote_index_entries_counted);
                $this->progress->clear_progress_line();
                $this->progress->print_line("  {$green}✓{$r} Scanned {$dim}— {$scanned} entries{$r}\n");
                $total = $this->count_newlines($this->fetch_list_file);
                $this->progress->set_active_label(null);
                $this->progress->show_progress_line(
                    "Downloading — 0 / " . number_format($total) . " files"
                );
            }

            if (!$has_files_to_fetch && file_exists($this->fetch_list_file)) {
                @unlink($this->fetch_list_file);
                $this->audit_log(
                    "FILE DELETE | {$this->fetch_list_file} | no files to fetch",
                );
            }
        }

        if ($stage === "fetch") {
            $this->output_progress([
                "type" => "lifecycle",
                "event" => "stage",
                "command" => "files-pull",
                "stage" => "fetch",
                "message" => "Downloading files",
            ], true);
            $complete = $this->fetch_files_from_list($this->fetch_list_file);
            if (!$complete) {
                $this->get_state()->active_resumable_command->completion_state = "partial";
                $this->save_state();
                return;
            }
            $this->get_state()->fetch = new FetchListProgressState();

            if (file_exists($this->fetch_list_file)) {
                @unlink($this->fetch_list_file);
                $this->audit_log(
                    "FILE DELETE | {$this->fetch_list_file} | fetch complete",
                );
            }

        }

        // Recreate intermediate path symlinks so the full symlink chain
        // works locally.  The server discovers these (e.g. /srv/wordpress
        // -> /wordpress) and includes them in the next remote index.
        if ($this->follow_symlinks) {
            $this->recreate_intermediate_symlinks();
        }
        $this->create_deferred_symlinks();
        $this->pull_index_journal->apply_pending_records($this->get_state()->remote_path_format());
        $this->repoint_pulled_junctions();

        $this->ensure_local_index_exists();
        if ($this->pull_wp_core_abspath !== null) {
            // Earlier core leaves its directories behind: its ABSPATH, or
            // the versioned directory holding wp-admin and wp-includes when
            // they live outside ABSPATH. rmdir() removes one only once
            // nothing is left in it.
            $earlier_local_core_directories = [];
            foreach ($this->earlier_wp_core_entries(true) as $earlier_local_wp_core) {
                foreach ($earlier_local_wp_core["path_prefixes"] as $earlier_local_core_directory) {
                    $earlier_local_core_directories[] = dirname($earlier_local_core_directory);
                }
                $earlier_local_core_directories[] = $earlier_local_wp_core["abspath"];
            }
            foreach (array_unique($earlier_local_core_directories) as $earlier_local_core_directory) {
                if (
                    is_dir($earlier_local_core_directory)
                    && !LocalLink::is_link($earlier_local_core_directory)
                    && @rmdir($earlier_local_core_directory)
                ) {
                    $this->audit_log("Deleted empty earlier core directory: {$earlier_local_core_directory}", false);
                }
            }
            $this->get_state()->wp_core_in_filesystem_root = [$this->current_wp_core_entry()];
        }
        $this->get_state()->active_resumable_command->completion_state = "complete";
        $this->get_state()->active_resumable_command->current_stage = null;
        $this->save_state();
        $this->pull_index_journal->remove_empty_wal();

        $this->progress->clear_progress_line();
        $remote_index_entry_count = $this->remote_index_entry_count();
        $label = $is_delta ? "files-pull (delta)" : "files-pull";

        $this->audit_log(
            sprintf("%s complete: %d remote index entries", $label, $remote_index_entry_count),
            true,
        );

        $this->progress->show_lifecycle_line("{$label} complete: {$remote_index_entry_count} remote index entries\n");
        $this->progress->show_lifecycle_line("Audit log: {$this->audit_log_file}\n");
        $progress = $this->progress_reporter->get_file_details();
        $this->output_progress([
            "type" => "lifecycle",
            "event" => "complete",
            "command" => "files-pull",
            "delta" => $is_delta,
            "files_indexed" => $remote_index_entry_count,
            "audit_log" => $this->audit_log_file,
            "message" => "{$label} complete: {$remote_index_entry_count} remote index entries",
            "progress" => $progress,
        ], true);

        $this->report_volatile_files();
    }

    /**
     * The next request starts only while at least one fifth of PHP's memory
     * limit remains available. An unlimited PHP memory limit has no local
     * memory boundary.
     */
    private function has_memory_for_another_files_pull_request(): bool
    {
        $memory_limit_value = trim( (string) ini_get('memory_limit') );
        $memory_limit_bytes = $memory_limit_value === '' || $memory_limit_value === '-1'
            ? -1
            : Utils::parse_size($memory_limit_value);

        return $memory_limit_bytes === -1
            || memory_get_usage(true) < $memory_limit_bytes * 0.8;
    }

    /** Saves the local-before to local-now changes before remote work begins. */
    private function build_files_pull_mirror_local_changes(): void
    {
        $plan_directory = wp_join_unix_paths(
            $this->pull_state_directory,
            "mirror-plan"
        );
        $this->remove_local_plan_directory($plan_directory);
        if (!mkdir($plan_directory, 0755, true)) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI filesystem path, never HTML output.
            throw new RuntimeException(
                "Failed to create the mirror plan directory: {$plan_directory}."
            );
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }
        $fresh_local_index_file = wp_join_unix_paths(
            $plan_directory,
            "fresh-local-index.jsonl"
        );
        $fresh_local_index_handle = fopen($fresh_local_index_file, "wb");
        if (!is_resource($fresh_local_index_handle)) {
            throw new RuntimeException("Failed to create the fresh local index.");
        }
        $filesystem_root_record = [
            "requested_path" => $this->filesystem_root,
            "resolved_path" => $this->filesystem_root,
            "type" => "directory",
        ];
        $file_index_processor = FileIndexProcessor::start(
            [$filesystem_root_record],
            $filesystem_root_record,
            false,
            $plan_directory
        );
        try {
            while ($file_index_processor->next_index_step()) {
                $status = $file_index_processor->get_step_status();
                if ($status === FileIndexProcessor::STATUS_DIRECTORY_ERROR) {
                    $error = $file_index_processor->get_directory_error();
                    throw new RuntimeException(
                        $error["message"] . ": " . base64_encode($error["path"]) . "."
                    );
                }
                if ($status === FileIndexProcessor::STATUS_INDEXED) {
                    foreach ($file_index_processor->get_index_entries() as $entry) {
                        write_file_index_processor_entry_to_local_index(
                            $fresh_local_index_handle,
                            $entry,
                            $this->filesystem_root
                        );
                    }
                }
            }
            if (!fflush($fresh_local_index_handle)) {
                throw new RuntimeException("Failed to flush the fresh local index.");
            }
        } finally {
            $file_index_processor->close();
            fclose($fresh_local_index_handle);
        }
        if (!sort_index_file($fresh_local_index_file)) {
            throw new RuntimeException("Failed to sort the fresh local index.");
        }

        $changed_local_paths_file = wp_join_unix_paths(
            $plan_directory,
            "changed-local-paths.jsonl"
        );
        $changed_local_paths_handle = fopen($changed_local_paths_file, "wb");
        if (!is_resource($changed_local_paths_handle)) {
            throw new RuntimeException("Failed to create the changed local paths index.");
        }
        $local_index_diff = FileIndexDiffProcessor::create(
            $this->local_index_file,
            $fresh_local_index_file
        );
        try {
            while ($local_index_diff->next_path()) {
                if ($local_index_diff->get_path_transition() === "unchanged") {
                    continue;
                }
                if (
                    $this->fs_root_nonempty_behavior === "preserve-local"
                    && $local_index_diff->get_entry_in_old_index() === null
                ) {
                    continue;
                }
                $entry = $local_index_diff->get_entry_in_new_index()
                    ?? $local_index_diff->get_entry_in_old_index();
                if ($entry === null) {
                    throw new LogicException("A changed local path has no local index entry.");
                }
                write_local_index_entry($changed_local_paths_handle, $entry);
            }
            if (!fflush($changed_local_paths_handle)) {
                throw new RuntimeException("Failed to flush the changed local paths index.");
            }
        } finally {
            $local_index_diff->close();
            fclose($changed_local_paths_handle);
        }
    }

    /** Adds the saved local changes to the completed remote-diff fetch list. */
    private function build_files_pull_mirror_fetch_list(): void
    {
        $plan_directory = wp_join_unix_paths($this->pull_state_directory, "mirror-plan");
        $changed_local_paths_file = wp_join_unix_paths(
            $plan_directory,
            "changed-local-paths.jsonl"
        );
        if (file_exists($this->fetch_list_file)) {
            if (!copy($this->fetch_list_file, $this->fetch_list_replacement_file)) {
                throw new RuntimeException("Failed to copy the remote-diff fetch list.");
            }
        } elseif (file_put_contents($this->fetch_list_replacement_file, "") !== 0) {
            throw new RuntimeException("Failed to create the replacement fetch list.");
        }

        $fetch_list_replacement_file_handle = fopen(
            $this->fetch_list_replacement_file,
            "ab"
        );
        if (!is_resource($fetch_list_replacement_file_handle)) {
            throw new RuntimeException("Failed to open the replacement fetch list.");
        }
        $decode_mapped_entry = static function (string $line): array {
            return MappedRemoteIndexBuilder::decode_index_line($line);
        };
        $changed_path_diff = FileIndexDiffProcessor::create(
            $changed_local_paths_file,
            $this->mapped_remote_index_file,
            null,
            $decode_mapped_entry
        );
        $included_local_absolute_path_prefixes =
            $this->path_mapper()->remote_path_prefixes_to_local_path_prefixes(
                $this->pull_wp_core_abspath === null
                    ? $this->pull_only_files_with_path_prefixes
                    : $this->pull_only_files_with_path_prefixes_selected_in_full
            );
        $local_wp_core_abspath = $this->pull_wp_core_abspath === null
            ? null
            : $this->path_mapper()->remote_path_to_local_path($this->pull_wp_core_abspath);
        $excluded_local_absolute_path_prefixes =
            $this->path_mapper()->remote_path_prefixes_to_local_path_prefixes(
                $this->pull_excluded_files_with_path_prefixes
            );
        $excluded_local_wp_core_abspath = $this->pull_excluded_wp_core_abspath === null
            ? null
            : $this->path_mapper()->remote_path_to_local_path($this->pull_excluded_wp_core_abspath);
        $earlier_local_wp_core_entries = $this->earlier_wp_core_entries(true);
        try {
            while ($changed_path_diff->next_path()) {
                $local_entry = $changed_path_diff->get_entry_in_old_index();
                if ($local_entry === null) {
                    continue;
                }
                $local_relative_path = $local_entry["path"];
                $remote_entry = $changed_path_diff->get_entry_in_new_index();
                if ($remote_entry !== null) {
                    /** @var array{copy_source_path:string,type:string,size?:int} $remote_entry */
                    // Intermediate symlinks are neither fetched nor removed
                    // here. recreate_intermediate_symlinks() owns them, and
                    // deleting one would break the chain until it runs.
                    if (!empty($remote_entry["intermediate"])) {
                        continue;
                    }
                    if (
                        !$this->is_selected_for_pulling(
                            $remote_entry["copy_source_path"],
                            true,
                            $remote_entry["type"]
                        )
                    ) {
                        continue;
                    }
                    $this->append_to_fetch_list(
                        $remote_entry["copy_source_path"],
                        $remote_entry["type"],
                        (int) ( $remote_entry["size"] ?? 0 ),
                        $fetch_list_replacement_file_handle
                    );
                    continue;
                }

                $local_absolute_path = wp_join_unix_paths(
                    $this->filesystem_root,
                    $local_relative_path
                );
                if (
                    $this->local_path_is_default_skipped(
                        $local_absolute_path,
                        $local_relative_path,
                        $local_entry["type"]
                    )
                    || !(
                        $this->is_selected_for_pulling(
                            $local_absolute_path,
                            false,
                            $local_entry["type"],
                            $included_local_absolute_path_prefixes,
                            $excluded_local_absolute_path_prefixes,
                            $local_wp_core_abspath,
                            $excluded_local_wp_core_abspath
                        )
                        || $this->is_earlier_wp_core_path(
                            $local_absolute_path,
                            $local_entry["type"],
                            $earlier_local_wp_core_entries,
                            $excluded_local_absolute_path_prefixes
                        )
                    )
                ) {
                    continue;
                }

                if (
                    !$this->remove_local_absolute_path_without_following_symlinks(
                        $local_absolute_path
                    )
                ) {
                    throw new RuntimeException(
                        "Failed to remove a local path absent from the current remote index."
                    );
                }
                $this->pull_index_journal->record_local_deletion(
                    $local_absolute_path,
                    $local_entry["type"]
                );
                $local_parent_path = dirname($local_absolute_path);
                while (
                    $local_parent_path !== $this->filesystem_root
                    && @rmdir($local_parent_path)
                ) {
                    $local_parent_path = dirname($local_parent_path);
                }
            }
            if (!fflush($fetch_list_replacement_file_handle)) {
                throw new RuntimeException("Failed to flush the replacement fetch list.");
            }
        } finally {
            $changed_path_diff->close();
            fclose($fetch_list_replacement_file_handle);
        }

        if (!sort_index_file($this->fetch_list_replacement_file)) {
            throw new RuntimeException("Failed to sort the replacement fetch list.");
        }
        if (!rename($this->fetch_list_replacement_file, $this->fetch_list_file)) {
            throw new RuntimeException("Failed to replace the fetch list.");
        }
    }

    /**
     * Checks whether a local path is omitted from the remote index by default.
     *
     * The file index omits generated backup archives, logs, caches, temporary
     * files, version-control metadata, OS metadata, and editor scratch files.
     * A remap may place one of those paths under a different local name, so
     * this checks both the path relative to --fs-root and every matching remote
     * path before allowing its removal.
     */
    private function local_path_is_default_skipped(
        string $local_absolute_path,
        string $local_relative_path,
        string $local_path_type
    ): bool {
        $candidate_paths = [$local_relative_path];
        foreach ($this->resolved_path_mappings as $remote_prefix => $local_prefix) {
            $remainder = Utils::path_remainder_under(
                $local_absolute_path,
                $local_prefix
            );
            if ($remainder !== null) {
                $candidate_paths[] = wp_join_unix_paths(
                    $remote_prefix,
                    $remainder
                );
            }
        }
        $path_is_file = $local_path_type === "file";
        foreach ($candidate_paths as $candidate_path) {
            if (
                FileIndexProcessor::path_is_default_skipped(
                    $candidate_path,
                    $path_is_file
                )
            ) {
                return true;
            }
        }
        return false;
    }

    /** Creates an empty local index when files-pull recorded no local paths. */
    private function ensure_local_index_exists(): void
    {
        if (is_file($this->local_index_file)) {
            return;
        }
        if (file_put_contents($this->local_index_file, "") === false) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI filesystem path, never HTML output.
            throw new RuntimeException(
                "Failed to create the empty local index: {$this->local_index_file}."
            );
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }
    }

    /**
     * Command: files-index
     *
     * Rules:
     * - Streams the full next remote index (DFS across directories) until complete
     * - If already completed: require --abort flag
     * - If abort flag: clear next remote index file and index cursor
     */
    private function run_files_index(): void
    {
        $state_command = $this->get_state()->active_resumable_command->command_name ?? null;
        $current_status =
            $state_command === "files-index"
                ? $this->get_state()->active_resumable_command->completion_state ?? null
                : null;

        if ($current_status === "complete") {
            throw new RuntimeException(
                "files-index already completed. Use --abort flag to start over.",
            );
        }

        if ($current_status === null) {
            $this->get_state()->active_resumable_command->command_name = "files-index";
            $this->get_state()->active_resumable_command->completion_state = "in_progress";
            $this->get_state()->active_resumable_command->current_stage = "index";
            $this->save_state();
            $this->audit_log("START files-index", true);
            $this->progress->show_lifecycle_line("Starting files-index\n");
            $this->output_progress([
                "type" => "lifecycle",
                "event" => "starting",
                "command" => "files-index",
                "message" => "Starting files-index",
            ], true);
        } else {
            $this->get_state()->active_resumable_command->completion_state = "in_progress";
            $cursor = $this->get_state()->index->cursor ?? null;
            $this->audit_log(
                sprintf(
                    "RESUME files-index | cursor=%s",
                    $cursor ? substr($cursor, 0, 20) . "..." : "none",
                ),
                true,
            );
            $this->progress->show_lifecycle_line("Resuming files-index\n");
            $this->output_progress([
                "type" => "lifecycle",
                "event" => "resuming",
                "command" => "files-index",
                "message" => "Resuming files-index",
            ], true);
        }

        $this->get_state()->active_resumable_command->command_name = "files-index";
        $this->save_state();

        $attempts = 0;
        $last_cursor = $this->get_state()->index->cursor ?? null;
        while (true) {
            $complete = $this->fetch_next_remote_index();
            if ($complete) {
                break;
            }

            if ($this->shutdown_requested) {
                $this->get_state()->active_resumable_command->completion_state = "partial";
                $this->save_state();
                return;
            }

            $current_cursor = $this->get_state()->index->cursor ?? null;
            if (
                $current_cursor === $last_cursor
                && $this->get_state()->consecutive_interrupted_responses === 0
            ) {
                throw new RuntimeException(
                    "files-index made no progress (cursor unchanged)",
                );
            }
            $last_cursor = $current_cursor;

            $attempts++;
            if ($attempts > 100000) {
                throw new RuntimeException(
                    "files-index exceeded maximum attempts",
                );
            }
        }

        // Follow symlinks: discover symlink targets outside known roots and
        // index them as additional directories.  Repeats until no new targets
        // are found, with cycle detection via realpath.
        if ($this->follow_symlinks) {
            $this->discover_symlink_targets();
        }

        $this->sort_next_remote_index_file();
        $this->get_state()->active_resumable_command->completion_state = "complete";
        $this->get_state()->active_resumable_command->current_stage = null;
        $this->save_state();

        $next_remote_index_entry_count = 0;
        if (file_exists($this->next_remote_index_file)) {
            $next_remote_index_file_handle = fopen($this->next_remote_index_file, "r");
            if ($next_remote_index_file_handle) {
                while (fgets($next_remote_index_file_handle) !== false) {
                    $next_remote_index_entry_count++;
                }
                fclose($next_remote_index_file_handle);
            }
        }
        $this->audit_log(
            sprintf("files-index complete: %d entries indexed", $next_remote_index_entry_count),
            true,
        );

        $this->progress->show_lifecycle_line(
            "files-index complete: {$next_remote_index_entry_count} entries indexed\n"
        );
        $this->progress->show_lifecycle_line("Next remote index: {$this->next_remote_index_file}\n");
        $this->progress->show_lifecycle_line("Audit log: {$this->audit_log_file}\n");
        $this->output_progress([
            "type" => "lifecycle",
            "event" => "complete",
            "command" => "files-index",
            "entries_indexed" => $next_remote_index_entry_count,
            "next_remote_index_file" => $this->next_remote_index_file,
            "audit_log" => $this->audit_log_file,
            "message" => "files-index complete: {$next_remote_index_entry_count} entries indexed",
        ], true);
    }

    /**
     * Recursively discover directories that need indexing beyond the primary
     * export roots.
     *
     * Scans the next remote index for symlink entries with a "target" field,
     * resolves relative targets to absolute paths, and indexes each target
     * directory. Repeats until the queue is drained, with cycle detection.
     */
    private function discover_symlink_targets(): void
    {
        // Seed "already covered" from the dirs actually enumerated this run (the
        // --include prefixes when scoped), not the full preflight roots — otherwise a
        // narrow --include skips a target under a root but outside its scope.
        $roots = $this->get_export_directories();

        // Collect all indexed directory real paths for containment checks
        $visited = [];
        foreach ($roots as $root) {
            $visited[$root] = true;
        }

        $queue = $this->extract_symlink_directories_from_next_remote_index($visited);

        while (!empty($queue)) {
            $dir = array_shift($queue);
            if (isset($visited[$dir])) {
                continue;
            }
            // Skip if this directory is a subdirectory of an already-visited path,
            // since those files were already included in the parent's index.
            if (Utils::path_is_same_as_or_descendant_of($dir, array_keys($visited))) {
                $this->audit_log(
                    "FOLLOW SYMLINK SKIP | {$dir} already covered by a visited parent",
                    true,
                );
                continue;
            }
            $visited[$dir] = true;

            $this->audit_log(
                "FOLLOW SYMLINK | indexing remote directory: {$dir}",
                true,
            );
            $this->progress->show_lifecycle_line("Following symlink target: " . TerminalProgress::escape_text($dir) . "\n");
            $this->output_progress([
                "type" => "symlink_follow",
                "directory" => $dir,
                "message" => "Following symlink target: {$dir}",
            ], true);

            // Reset the index cursor so fetch_next_remote_index starts fresh
            // for this directory, but appends to the existing index file.
            // Note we are not losing the previous cursor position. This code
            // runs only after the previous directory was fully indexed so
            // we won't need any prior cursor information again.
            $this->get_state()->index->cursor = null;
            $this->save_state();

            $attempts = 0;
            $last_cursor = null;
            while (true) {
                try {
                $complete = $this->fetch_next_remote_index($dir);
                } catch (RuntimeException $e) {
                    // We won't be able to follow every symlink. If
                    // the response seems like the remote server rejecting
                    // our attempt to index this directory, log a warning
                    // and skip to the next directory instead of crashing.
                    $msg = $e->getMessage();
                    if (
                        strpos($msg, "HTTP error 4") !== false ||
                        strpos($msg, "dir_outside_root") !== false ||
                        strpos($msg, "outside of allowed roots") !== false
                    ) {
                        $this->audit_log(
                            "FOLLOW SYMLINK SKIP | server rejected {$dir}: " .
                                substr($msg, 0, 200),
                            true,
                        );
                        $this->progress->show_lifecycle_line("  Skipped (server rejected): " . TerminalProgress::escape_text($dir) . "\n");
                        $this->output_progress([
                            "type" => "symlink_follow_rejected",
                            "directory" => $dir,
                            "message" => "Skipped (server rejected): {$dir}",
                        ], true);
                        continue 2;
                    }

                    // Still throw all the other errors.
                    throw $e;
                }
                if ($complete) {
                    break;
                }

                if ($this->shutdown_requested) {
                    return;
                }

                $current_cursor = $this->get_state()->index->cursor ?? null;
                if (
                    $current_cursor === $last_cursor
                    && $this->get_state()->consecutive_interrupted_responses === 0
                ) {
                    throw new RuntimeException(
                        "files-index (symlink follow) made no progress (cursor unchanged)",
                    );
                }
                $last_cursor = $current_cursor;

                $attempts++;
                if ($attempts > 10_000) {
                    // @TODO: Consider a configurable maximum attempts for really large sites that
                    //        require more than 10,000 requests to index.
                    throw new RuntimeException(
                        "files-index (symlink follow) exceeded maximum attempts",
                    );
                }
            }

            // Scan newly added entries for more symlink targets
            $new_targets = $this->extract_symlink_directories_from_next_remote_index($visited);
            foreach ($new_targets as $target) {
                if (!isset($visited[$target])) {
                    $queue[] = $target;
                }
            }
        }
    }

    /**
     * Scan the next remote index file for symlink entries whose targets are
     * directories not already in $visited.  Returns an array of real paths.
     *
     * Skips entries marked as "intermediate" — those are path-component
     * symlinks (e.g. /srv/wordpress -> /wordpress) emitted by the server's
     * discover_path_symlinks() for local recreation only, not for indexing.
     *
     * With `--include=:wp-core:`, ABSPATH is indexed whole, so only selected
     * symlinks are followed. A target under ABSPATH is already indexed and
     * is pulled only if the selection covers it; a target that contains
     * ABSPATH is skipped, because indexing it would select wp-config.php and
     * every other site file next to core.
     */
    private function extract_symlink_directories_from_next_remote_index(array $visited): array
    {
        $symlink_targets = [];
        if (!file_exists($this->next_remote_index_file)) {
            return $symlink_targets;
        }
        $next_remote_index_file_handle = fopen($this->next_remote_index_file, "r");
        if (!$next_remote_index_file_handle) {
            return $symlink_targets;
        }

        $wp_core_abspath = $this->pull_wp_core_abspath;
        while (($next_remote_index_json_line = fgets($next_remote_index_file_handle)) !== false) {
            $next_remote_index_entry = json_decode($next_remote_index_json_line, true);
            if (!is_array($next_remote_index_entry)) {
                continue;
            }
            if (($next_remote_index_entry["type"] ?? "") !== "link") {
                continue;
            }
            if (!empty($next_remote_index_entry["intermediate"])) {
                continue;
            }
            $symlink_target_encoded = $next_remote_index_entry["target"] ?? null;
            if (!is_string($symlink_target_encoded) || $symlink_target_encoded === "") {
                continue;
            }
            $symlink_target = base64_decode($symlink_target_encoded);
            if ($symlink_target === false || $symlink_target === "") {
                continue;
            }

            if ($wp_core_abspath !== null) {
                $path_encoded = $next_remote_index_entry["path"] ?? null;
                $symlink_path = is_string($path_encoded) ? base64_decode($path_encoded, true) : false;
                if (!is_string($symlink_path) || $symlink_path === "") {
                    continue;
                }
                $symlink_path = Utils::normalize_path_separators($symlink_path, $this->get_state()->remote_path_format());
                if (!$this->is_selected_for_pulling($symlink_path, true, "link")) {
                    continue;
                }
                if (Utils::path_is_descendant_of($wp_core_abspath, $symlink_target)) {
                    $this->audit_log(
                        "FOLLOW SYMLINK SKIP | {$symlink_path} targets {$symlink_target}, which contains ABSPATH; :wp-core: selects only core there",
                        true,
                    );
                    continue;
                }
            }

            // If we've seen this symlink target already, we can move on
            // to the next one.
            if (isset($visited[$symlink_target])) {
                continue;
            }

            // Check containment: skip if already under a visited root
            if (Utils::path_is_same_as_or_descendant_of($symlink_target, array_keys($visited))) {
                continue;
            }

            $symlink_targets[] = $symlink_target;
        }
        fclose($next_remote_index_file_handle);

        return array_values(array_unique($symlink_targets));
    }

    /**
     * Recreate intermediate symlinks discovered by the server's
     * discover_path_symlinks() function.
     *
     * When following symlinks, the server walks each target path component by
     * component and emits index entries for any intermediate symlinks it finds.
     * For example, if /srv/wordpress is a symlink to /wordpress, the server
     * emits an index entry with path=/srv/wordpress, target=/wordpress,
     * type=link, intermediate=true.
     *
     * Since the server indexes everything under realpath()-resolved paths,
     * the files are already downloaded to the local location (e.g.
     * filesystem root/wordpress/...).  We just need to create the symlink
     * (e.g. filesystem root/srv/wordpress -> /wordpress) so the directory
     * layout matches the server. Excluded intermediate paths are not recreated.
     * Neither are links whose targets have no selected index entries and do not
     * exist locally, as happens when the plugin which led to them was excluded.
     */
    private function recreate_intermediate_symlinks(): void
    {
        if (!file_exists($this->next_remote_index_file)) {
            return;
        }

        $next_remote_index_file_handle = fopen($this->next_remote_index_file, "r");
        if (!$next_remote_index_file_handle) {
            return;
        }
        // Both indexes are sorted by path, so one forward reader over the
        // remote index answers "did an earlier pull record this link?" for
        // every intermediate link in a single pass.
        $remote_index_reader = new RemoteIndexReader($this->remote_index_file, $this->get_state()->remote_path_format());
        $created = 0;
        try {
            $remote_index_reader->open();
            $remote_index_entry = $remote_index_reader->next_entry();

            while (($next_remote_index_json_line = fgets($next_remote_index_file_handle)) !== false) {
                $next_remote_index_entry = json_decode($next_remote_index_json_line, true);
                if (!is_array($next_remote_index_entry)) {
                    continue;
                }
                if (($next_remote_index_entry["type"] ?? "") !== "link") {
                    continue;
                }
                if (empty($next_remote_index_entry["intermediate"])) {
                    continue;
                }
                $symlink_target_encoded = $next_remote_index_entry["target"] ?? null;
                if (!is_string($symlink_target_encoded) || $symlink_target_encoded === "") {
                    continue;
                }
                $path_encoded = $next_remote_index_entry["path"] ?? null;
                if (!is_string($path_encoded) || $path_encoded === "") {
                    continue;
                }

                /**
                 * base64_decode second parameter is a `strict` flag. It rejects the entire
                 * input if it contains any bytes that are not produced by base64_encode().
                 *
                 * @see https://www.php.net/base64_decode
                 */
                $remote_absolute_path = base64_decode($path_encoded, true);
                $symlink_target = base64_decode($symlink_target_encoded, true);
                if (
                    $remote_absolute_path === false ||
                    $remote_absolute_path === "" ||
                    $symlink_target === false ||
                    $symlink_target === ""
                ) {
                    continue;
                }

                if (!$this->is_selected_for_pulling($remote_absolute_path, true, "link")) {
                    $this->audit_log(
                        "INTERMEDIATE SYMLINK SKIP: {$remote_absolute_path} is excluded from this pull",
                        false,
                    );
                    continue;
                }

                try {
                    $local_absolute_path = $this->path_mapper()->remote_path_to_local_path(
                        $remote_absolute_path
                    );
                } catch (RuntimeException $e) {
                    $this->audit_log(
                        "INTERMEDIATE SYMLINK SKIP: invalid path {$remote_absolute_path}: " . $e->getMessage(),
                        true,
                    );
                    continue;
                }

                $remote_absolute_target = Utils::resolve_symlink_target_path(
                    $remote_absolute_path,
                    $symlink_target,
                    $this->get_state()->remote_path_format()
                );

                // Repoint through the same seam regular symlink chunks use, so the
                // link targets wherever the content actually landed (filesystem root,
                // remapped, or placed under the local followed symlinks root) instead of the raw source spelling.
                $symlink_target = $this->rewrite_symlink_target_for_local_filesystem(
                    $remote_absolute_path,
                    $local_absolute_path,
                    $symlink_target
                );

                // Validate that the symlink target doesn't escape the filesystem root.
                $root = $this->filesystem_root;
                try {
                    // An in-root target does not mean the link's parent is in-root.
                    // A local alias can point out to a shared directory and back in.
                    $this->assert_local_path_within_root(dirname($local_absolute_path));
                    $this->assert_symlink_target_within_root(
                        dirname($local_absolute_path),
                        $symlink_target,
                        $root
                    );
                } catch (RuntimeException $e) {
                    $this->audit_log(
                        "INTERMEDIATE SYMLINK SKIP: " . $e->getMessage(),
                        true,
                    );
                    continue;
                }

                // Excluding the plugin link can leave intermediate entries without
                // the target subtree. A target below an earlier intermediate link
                // can still exist locally under an alias absent from the index.
                $local_absolute_target = Utils::resolve_symlink_target_path(
                    $local_absolute_path,
                    $symlink_target,
                    Utils::native_path_format()
                );
                if (
                    !$this->next_remote_index_contains_remote_absolute_path_prefix($remote_absolute_target)
                    && !file_exists($local_absolute_target)
                ) {
                    $this->audit_log(
                        "INTERMEDIATE SYMLINK SKIP: {$remote_absolute_path} target was not downloaded: {$remote_absolute_target}",
                        false,
                    );
                    continue;
                }

                // These links are recreated after file fetching, outside its
                // preserve-local checks. Apply the same rule before changing paths:
                // a link where an earlier pull recorded a link is one Reprint created.
                while ($remote_index_entry !== null && strcmp($remote_index_entry["path"], $remote_absolute_path) < 0) {
                    $remote_index_entry = $remote_index_reader->next_entry();
                }
                $remote_index_records_pulled_link = $remote_index_entry !== null
                    && $remote_index_entry["path"] === $remote_absolute_path
                    && $remote_index_entry["type"] === "link";

                // Already correct — skip. A recorded one is the pull's, so
                // later links below it may be created through it.
                if (LocalLink::has_value($local_absolute_path, $symlink_target)) {
                    if ($remote_index_records_pulled_link) {
                        $this->remember_link_a_pull_wrote($local_absolute_path, $symlink_target);
                    }
                    continue;
                }

                $replaces_recorded_link = $this->fs_root_nonempty_behavior === 'preserve-local'
                    && LocalLink::is_link($local_absolute_path)
                    && !$this->path_traverses_symlink_no_pull_wrote(dirname($local_absolute_path))
                    && $remote_index_records_pulled_link;
                $skip_reason = $replaces_recorded_link ? null : $this->should_skip_for_preserve_local($remote_absolute_path);
                if ($skip_reason !== null) {
                    $this->audit_log($skip_reason, true);
                    $this->emit_skip_progress($remote_absolute_path);
                    continue;
                }

                // Create parent directory
                $parent = dirname($local_absolute_path);
                if (!is_dir($parent)) {
                    try {
                        $this->create_directory_if_missing($parent);
                    } catch (RuntimeException $e) {
                        $this->audit_log(
                            "INTERMEDIATE SYMLINK SKIP: failed to prepare parent for {$remote_absolute_path}: " .
                                $e->getMessage(),
                            true,
                        );
                        continue;
                    }
                }

                // Remove stale symlink if present
                if (LocalLink::is_link($local_absolute_path)) {
                    Utils::remove_symlink($local_absolute_path);
                }

                // Don't overwrite a real directory — that shouldn't exist for
                // an intermediate symlink path, and if it does something else
                // is wrong.
                if (file_exists($local_absolute_path)) {
                    $this->audit_log(
                        "INTERMEDIATE SYMLINK SKIP: {$remote_absolute_path} already exists as a real file/dir",
                        true,
                    );
                    continue;
                }

                if (LocalLink::create_symlink($symlink_target, $local_absolute_path)) {
                    $created++;
                    $this->remember_link_a_pull_wrote($local_absolute_path, $symlink_target);
                    $this->pull_index_journal->record_remote_upsert(
                        $remote_absolute_path,
                        (int) ($next_remote_index_entry["ctime"] ?? 0),
                        (int) ($next_remote_index_entry["size"] ?? 0),
                        "link",
                        $local_absolute_path
                    );
                    $this->audit_log(
                        "INTERMEDIATE SYMLINK: {$remote_absolute_path} -> {$symlink_target}",
                        false,
                    );
                } else {
                    $this->audit_log(
                        "Failed to create intermediate symlink: {$remote_absolute_path} -> {$symlink_target}",
                        true,
                    );
                }
            }
        } finally {
            fclose($next_remote_index_file_handle);
            $remote_index_reader->close();
        }

        if ($created > 0) {
            $this->audit_log(
                "Recreated {$created} intermediate symlink(s)",
                false,
            );
        }
    }

    /**
     * Points each junction a pull created at the directory its source link reaches now.
     *
     * A Windows account that may not create symlinks gets a junction to the
     * directory at the end of a link's chain, such as WP Cloud's
     * `plugins/jetpack -> srv/wordpress/plugins/jetpack/latest -> 16.5-beta`.
     * When the source moves a link in that chain, such as `latest` to a new
     * version, the pull updates `latest`, but the junctions that reached the
     * old version through it are not sent again. The next remote index
     * names each source link's target: the source's realpath() for a link to
     * a directory, or the stored value for an intermediate link. Its local
     * location, with every local link along it followed, is where the
     * junction belongs.
     *
     * Only junctions at paths where the remote index records a pulled link
     * are changed, so a junction the user created stays as it is. A target
     * that is missing locally or resolves outside the filesystem root leaves
     * the junction unchanged. Both indexes are sorted by path, so one
     * forward pass over each covers every link.
     */
    private function repoint_pulled_junctions(): void
    {
        if (Utils::native_path_format() !== 'windows' || !file_exists($this->next_remote_index_file)) {
            return;
        }
        $next_remote_index_file_handle = fopen($this->next_remote_index_file, "r");
        if (!$next_remote_index_file_handle) {
            return;
        }
        $remote_path_format = $this->get_state()->remote_path_format();
        $remote_index_reader = new RemoteIndexReader($this->remote_index_file, $remote_path_format);
        $root = Utils::normalize_path_separators($this->filesystem_root, Utils::native_path_format());
        try {
            $remote_index_reader->open();
            $remote_index_entry = $remote_index_reader->next_entry();
            while (true) {
                $next_remote_index_json_line = fgets($next_remote_index_file_handle);
                if ($next_remote_index_json_line === false) {
                    break;
                }
                $next_remote_index_entry = json_decode($next_remote_index_json_line, true);
                if (!is_array($next_remote_index_entry) || ( $next_remote_index_entry["type"] ?? "" ) !== "link") {
                    continue;
                }
                $remote_absolute_path = base64_decode( (string) ( $next_remote_index_entry["path"] ?? "" ), true);
                $source_link_target = base64_decode( (string) ( $next_remote_index_entry["target"] ?? "" ), true);
                if (!is_string($remote_absolute_path) || $remote_absolute_path === "" || !is_string($source_link_target) || $source_link_target === "") {
                    continue;
                }
                while ($remote_index_entry !== null && strcmp($remote_index_entry["path"], $remote_absolute_path) < 0) {
                    $remote_index_entry = $remote_index_reader->next_entry();
                }
                if (
                    $remote_index_entry === null
                    || $remote_index_entry["path"] !== $remote_absolute_path
                    || $remote_index_entry["type"] !== "link"
                ) {
                    continue;
                }
                try {
                    $local_absolute_path = $this->path_mapper()->remote_path_to_local_path($remote_absolute_path);
                    if (!LocalLink::is_junction($local_absolute_path)) {
                        continue;
                    }
                    $this->assert_local_path_within_root(dirname($local_absolute_path));
                    $local_target = $this->path_mapper()->remote_path_to_local_path(
                        Utils::resolve_symlink_target_path($remote_absolute_path, $source_link_target, $remote_path_format)
                    );
                } catch (RuntimeException $e) {
                    $this->audit_log("JUNCTION KEPT | {$remote_absolute_path} | " . $e->getMessage(), false);
                    continue;
                }
                $final_directory = LocalLink::final_directory($local_target);
                if ($final_directory === null || !Utils::path_is_same_as_or_descendant_of($final_directory, $root)) {
                    continue;
                }
                $current_target = @readlink($local_absolute_path);
                if ($current_target !== false && LocalLink::final_directory($current_target) === $final_directory) {
                    continue;
                }
                if (
                    $this->fs_root_nonempty_behavior === 'preserve-local'
                    && $this->path_traverses_symlink_no_pull_wrote(dirname($local_absolute_path))
                ) {
                    $this->audit_log("PRESERVE-LOCAL skip junction (symlink in path): {$remote_absolute_path}", true);
                    continue;
                }
                if (!Utils::remove_symlink($local_absolute_path) || !LocalLink::create_junction($final_directory, $local_absolute_path)) {
                    $this->audit_log("Failed to repoint junction: {$local_absolute_path} -> {$final_directory}", true);
                    continue;
                }
                $this->audit_log("JUNCTION REPOINT | {$remote_absolute_path} | {$current_target} -> {$final_directory}", false);
            }
        } finally {
            fclose($next_remote_index_file_handle);
            $remote_index_reader->close();
        }
    }

    /**
     * Command: db-pull
     *
     * Rules:
     * - Stream next portion of SQL from last saved cursor
     * - If already completed and db.sql exists: require --abort flag
     * - If db.sql missing but state says complete: warn and require --abort flag
     * - Otherwise: error
     */
    public function run_db_sync(): void
    {
        if ($this->sql_output_mode === 'mysql'
            && !empty($this->get_state()->preflight_record()['data']['database']['wp']['multisite']['selection'])) {
            throw new InvalidArgumentException(
                'A selected multisite export does not support --sql-output=mysql. '
                . 'Use pull-db with a MySQL target and --new-site-url.'
            );
        }
        $state_command = $this->get_state()->active_resumable_command->command_name ?? null;
        $sql_file = wp_join_unix_paths($this->state_dir, "db.sql");

        $has_progress =
            $state_command === "db-pull" &&
            in_array(
                $this->get_state()->active_resumable_command->completion_state ?? null,
                ["in_progress", "partial"],
                true,
            );
        $current_status =
            $state_command === "db-pull"
                ? $this->get_state()->active_resumable_command->completion_state ?? null
                : null;

        // Check if already completed
        if ($current_status === "complete") {
            if ($this->sql_output_mode === "file") {
                $sql_exists = file_exists($sql_file);
                if ($sql_exists) {
                    throw new RuntimeException(
                        "db-pull already completed and db.sql exists. Use --abort flag to start over.",
                    );
                } else {
                    throw new RuntimeException(
                        "db-pull marked complete but db.sql is missing. Use --abort flag to re-sync.",
                    );
                }
            } else {
                throw new RuntimeException(
                    "db-pull already completed. Use --abort flag to start over.",
                );
            }
        }

        if ($has_progress) {
            $stage = $this->get_state()->active_resumable_command->current_stage ?? "db-index";
            $this->get_state()->active_resumable_command->completion_state = "in_progress";
            $position_summary = $this->sql_output_mode === "mysql" && $stage === "sql"
                ? "stored in MySQL target"
                : (
                    !empty($this->get_state()->active_resumable_command->remote_cursor)
                        ? substr($this->get_state()->active_resumable_command->remote_cursor, 0, 20) . "..."
                        : "none"
                );
            $this->audit_log(
                sprintf(
                    "RESUME db-pull | stage=%s | position=%s",
                    $stage,
                    $position_summary,
                ),
                true,
            );

            $this->progress->show_lifecycle_line("Resuming db-pull (stage: {$stage})\n");
            $this->output_progress([
                "type" => "lifecycle",
                "event" => "resuming",
                "command" => "db-pull",
                "stage" => $stage,
                "message" => "Resuming db-pull (stage: {$stage})",
            ], true);
        } else {
            // Starting fresh
            $this->get_state()->active_resumable_command->command_name = "db-pull";
            $this->get_state()->active_resumable_command->completion_state = "in_progress";
            $this->get_state()->active_resumable_command->remote_cursor = null;
            $this->get_state()->active_resumable_command->current_stage = "db-index";
            $this->get_state()->diff = new FileDiffProgressState();
            $this->get_state()->db_index = new DatabaseTableIndexState();
            $this->save_state();

            $this->audit_log("START db-pull", true);

            $this->progress->show_lifecycle_line("Starting db-pull\n");
            $this->output_progress([
                "type" => "lifecycle",
                "event" => "starting",
                "command" => "db-pull",
                "message" => "Starting db-pull",
            ], true);
        }

        $this->get_state()->active_resumable_command->command_name = "db-pull";
        $this->save_state();

        // Stage 1: db-index (table metadata for progress estimation)
        $stage = $this->get_state()->active_resumable_command->current_stage ?? "db-index";
        if ($stage === "db-index") {
            $this->output_progress([
                "status" => "starting",
                "phase" => "db-index",
                "message" => "Downloading table metadata",
            ]);

            // Whole-network table sizes do not estimate this selected site's rows.
            if (empty($this->get_state()->preflight_record()['data']['database']['wp']['multisite']['selection'])) {
                $this->fetch_database_index();
            }

            $tables = (int) ($this->get_state()->db_index->tables ?? 0);
            $this->audit_log(
                sprintf("db-pull db-index stage complete: %d tables", $tables),
            );

            // Transition to sql stage
            $stage = $this->sql_output_mode === "mysql" ? "mysql-start" : "sql";
            $this->get_state()->active_resumable_command->current_stage = $stage;
            $this->get_state()->active_resumable_command->remote_cursor = null;
            $this->save_state();
        }

        // Stage 2: SQL dump download
        $this->output_progress([
            "status" => "starting",
            "phase" => "sql",
            "message" => "Downloading SQL dump",
        ]);

        $this->fetch_sql($stage === "mysql-start");

        // Mark as complete
        $this->get_state()->active_resumable_command->completion_state = "complete";
        $this->save_state();

        $this->audit_log("db-pull complete", true);

        $this->progress->show_lifecycle_line("db-pull complete\n");
        if ($this->sql_output_mode === "file") {
            $this->progress->show_lifecycle_line("SQL file: {$sql_file}\n");
        } elseif ($this->sql_output_mode === "stdout") {
            $this->progress->show_lifecycle_line("SQL written to stdout\n");
        } elseif ($this->sql_output_mode === "mysql") {
            $this->progress->show_lifecycle_line("SQL applied to {$this->mysql_database}\n");
        }
        $this->progress->show_lifecycle_line("Audit log: {$this->audit_log_file}\n");
        $db_sync_complete = [
            "type" => "lifecycle",
            "event" => "complete",
            "command" => "db-pull",
            "sql_output_mode" => $this->sql_output_mode,
            "audit_log" => $this->audit_log_file,
            "message" => "db-pull complete",
        ];
        if ($this->sql_output_mode === "file") {
            $db_sync_complete["sql_file"] = $sql_file;
        }
        $this->output_progress($db_sync_complete, true);
    }

    /**
     * Print file index statistics: total indexed files and their size,
     * plus pending downloads and their size.
     *
     * Reads pull/remote-index.next.jsonl for all indexed files and
     * pull/fetch-list.jsonl for files not yet downloaded.
     */
    private function run_files_stats(): void
    {
        $next_remote_index_file = $this->next_remote_index_file;
        $fetch_list = $this->fetch_list_file;

        // Single pass over the next remote index to build a path→size map.
        // Duplicates (from overlapping symlink targets) are collapsed
        // automatically because later entries overwrite earlier ones in
        // the map, so the counts we derive are always deduplicated.
        $size_by_path = [];

        $next_remote_index_reader = new RemoteIndexReader($next_remote_index_file, $this->get_state()->remote_path_format());
        try {
            $next_remote_index_reader->open();
        } catch (RuntimeException $exception) {
            $next_remote_index_reader = null;
        }
        if ($next_remote_index_reader !== null) {
            while (($next_remote_index_entry = $next_remote_index_reader->next_entry()) !== null) {
                $size_by_path[$next_remote_index_entry["path"]] = $next_remote_index_entry["size"];
            }
            $next_remote_index_reader->close();
        }

        $indexed_count = count($size_by_path);
        $indexed_bytes = array_sum($size_by_path);

        // Walk the fetch list to count pending files. The fetch
        // list only stores paths, so look up sizes from the map above.
        // Files before the fetch byte offset have already been downloaded.
        $pending_count = 0;
        $pending_bytes = 0;

        // Count pending in the main fetch list
        $fetch_offset = $this->get_state()->fetch->offset ?? 0;
        if (is_file($fetch_list)) {
            $handle = fopen($fetch_list, "r");
            if ($handle) {
                // Seek past already-downloaded entries. The fetch offset
                // is the byte position where the next batch starts, so
                // everything before it has been fetched.
                if ($fetch_offset > 0) {
                    fseek($handle, $fetch_offset);
                }
                while (($line = fgets($handle)) !== false) {
                    $line = trim($line);
                    if ($line === "") {
                        continue;
                    }
                    $data = json_decode($line, true);
                    if (!is_array($data)) {
                        continue;
                    }
                    $path_encoded = $data["path"] ?? "";
                    $path = base64_decode($path_encoded, true);
                    if ($path === false || $path === "") {
                        continue;
                    }
                    $pending_count++;
                    $pending_bytes += $size_by_path[$path] ?? 0;
                }
                fclose($handle);
            }
        }

        $result = [
            "indexed" => [
                "files" => $indexed_count,
                "bytes" => $indexed_bytes,
            ],
            "pending" => [
                "files" => $pending_count,
                "bytes" => $pending_bytes,
            ],
        ];
        echo json_encode($result, JSON_PRETTY_PRINT) . "\n";
    }

    /**
     * Lists one remote directory from the saved index without network calls.
     */
    private function run_files_list(string $path): void
    {
        $index_file = is_file($this->next_remote_index_file)
            ? $this->next_remote_index_file
            : $this->remote_index_file;
        if (!is_file($index_file)) {
            throw new RuntimeException("No remote index exists; run files-index first.");
        }

        $remote_path_format = $this->get_state()->remote_path_format();
        $directory = $this->resolve_token_path($path, $this->remote_path_tokens(), $remote_path_format);
        $inside_root = false;
        foreach ($this->get_export_directories() as $root) {
            if (Utils::path_is_same_as_or_descendant_of($directory, $root)) {
                $inside_root = true;
                break;
            }
        }
        if (!$inside_root) {
            throw new RuntimeException("Path \"{$path}\" resolves outside the indexed roots: {$directory}");
        }

        // As in files-stats, later entries replace earlier entries for a path.
        // Keep only paths in the requested directory, not the complete index.
        $entries_by_path = [];
        $directory_type = null;
        $reader = new RemoteIndexReader($index_file, $remote_path_format);
        $reader->open();
        try {
            while (($entry = $reader->next_entry()) !== null) {
                if ($entry["path"] === $directory) {
                    $directory_type = $entry["type"];
                } elseif (Utils::path_is_descendant_of($entry["path"], $directory)) {
                    $entries_by_path[$entry["path"]] = $entry;
                }
            }
        } finally {
            $reader->close();
        }
        if (($directory_type !== null && $directory_type !== "dir")
            || ($directory_type === null && $entries_by_path === [])) {
            throw new RuntimeException("Path \"{$path}\" does not name a directory in the remote index: {$directory}");
        }

        $children = [];
        $prefix = rtrim(Utils::normalize_path_separators($directory, $remote_path_format), "/") . "/";
        foreach ($entries_by_path as $entry) {
            $relative_path = substr(Utils::normalize_path_separators($entry["path"], $remote_path_format), strlen($prefix));
            $name = explode("/", $relative_path, 2)[0];
            $is_direct_child = $relative_path === $name;
            if (!isset($children[$name])) {
                $children[$name] = ["name" => $name, "type" => "dir", "size" => 0, "files" => 0];
            }
            if ($is_direct_child && $entry["type"] !== "dir") {
                $children[$name] = ["name" => $name, "type" => $entry["type"], "size" => $entry["size"]];
            } elseif ($entry["type"] === "file" && $children[$name]["type"] === "dir") {
                $children[$name]["size"] += $entry["size"];
                $children[$name]["files"]++;
            }
        }
        ksort($children, SORT_STRING);
        echo json_encode(["path" => $path, "entries" => array_values($children)], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * Prints host-facing pull metadata without mutating state.
     */
    private function run_pull_metadata(): void
    {
        echo json_encode(
            $this->build_pull_metadata(),
            JSON_UNESCAPED_SLASHES
        ) . "\n";
    }

    /**
     * Builds the small metadata contract exposed to host integrations.
     *
     * `hasCompletedOnce` is derived from Reprint-owned pull state so
     * callers do not need to persist a parallel flag that could drift.
     *
     * @return array {
     *     Pull metadata for host integrations.
     *
     *     @type bool  $hasCompletedOnce Whether the pull pipeline has completed
     *                                   at least once.
     *     @type bool  $hasLocalIndex     Whether a nonempty local index exists.
     *     @type bool  $hasSkippedFiles   Whether files deferred by the pull
     *                                   remain. Current pulls do not defer
     *                                   files, so this is always false.
     *     @type mixed $pullStage        Last completed pull stage.
     *     @type array|null $key {
     *         The key.pem in the remote state directory, which remote
     *         commands sign with when given no --secret or
     *         --private-key-path. Null when no key is stored.
     *
     *         @type string $id        Fingerprint the site lists the key under.
     *         @type string $path      Private key file.
     *         @type string $publicKey One-line public key to enroll on the site.
     *     }
     *     @type array $sourceSite {
     *         Source-site values reported by preflight.
     *
     *         @type string|null $homeUrl                 WordPress home URL.
     *         @type string|null $siteUrl                 WordPress site URL.
     *         @type string|null $tablePrefix             WordPress database
     *                                                    table prefix from preflight
     *                                                    (the selected site's prefix on multisite).
     *         @type array|null  $multisite {
     *             Selected network site, or null when no site was selected.
     *
     *             @type int    $siteId     Selected site ID.
     *             @type string $basePrefix Network prefix used by the user tables.
     *             @type string $sitePrefix Prefix used by the selected site's tables.
     *         }
     *         @type string|null $wordpressDatabaseCharset Charset used by
     *                                                     WordPress.
     *         @type string|null $serverDatabaseCharset   Database server's
     *                                                    default charset.
     *         @type string|null $contentDirectory        Remote WordPress
     *                                                    content directory.
     *         @type string|null $wordpressAbsolutePath   Remote WordPress
     *                                                    ABSPATH.
     *         @type string|null $wordpressVersion        WordPress version
     *                                                    the source runs.
     *         @type string[]    $wordpressRoots          WordPress roots
     *                                                    detected remotely.
     *         @type string[]    $extraDirectories        Remote directories
     *                                                    needed by the runtime.
     *     }
     * }
     * @phpstan-return array{
     *     hasCompletedOnce: bool,
     *     hasLocalIndex: bool,
     *     hasSkippedFiles: bool,
     *     pullStage: mixed,
     *     key: array{id: string, path: string, publicKey: string}|null,
     *     sourceSite: array{
     *         homeUrl: string|null,
     *         siteUrl: string|null,
     *         tablePrefix: string|null,
     *         multisite: array{siteId: int, basePrefix: string, sitePrefix: string}|null,
     *         wordpressDatabaseCharset: string|null,
     *         serverDatabaseCharset: string|null,
     *         contentDirectory: string|null,
     *         wordpressAbsolutePath: string|null,
     *         wordpressVersion: string|null,
     *         wordpressRoots: string[],
     *         extraDirectories: string[]
     *     }
     * }
     */
    private function build_pull_metadata(): array
    {
        $state = $this->get_state();
        $pull = $state->pull_pipeline;
        $preflight_record = $state->preflight_record() ?? [];
        $preflight_data = $preflight_record["data"] ?? [];
        $database = $preflight_data["database"] ?? [];
        $wordpress = $database["wp"] ?? [];
        $paths_urls = $wordpress["paths_urls"] ?? [];
        $selection = $wordpress["multisite"]["selection"] ?? null;
        $runtime_manifest = runtime_manifest_for($preflight_data);
        // With no options, credential resolution finds only the stored key.
        $stored_key = self::resolve_credential([], $this->remote_state_directory);
        $key = null;
        if ($stored_key['scheme'] === 'key') {
            $public_key_client = self::public_key_client_for_credential($stored_key);
            $key = [
                "id" => $public_key_client->get_key_id(),
                "path" => $stored_key['path'],
                "publicKey" => $public_key_client->get_public_key(),
            ];
        }

        return [
            "hasCompletedOnce" => $pull->has_completed_once,
            "hasLocalIndex" =>
                is_file($this->local_index_file) &&
                filesize($this->local_index_file) > 0,
            "hasSkippedFiles" => false,
            "pullStage" => $pull->last_completed_stage,
            "key" => $key,
            "sourceSite" => [
                "homeUrl" => $wordpress["home"] ?? null,
                "siteUrl" => $wordpress["siteurl"] ?? null,
                "tablePrefix" => $wordpress["table_prefix"] ?? null,
                "multisite" => is_array($selection) ? [
                    "siteId" => $selection["site_id"],
                    "basePrefix" => $selection["base_prefix"],
                    "sitePrefix" => MultisiteTarget::get_site_table_prefix(
                        $selection["base_prefix"],
                        $selection["site_id"]
                    ),
                ] : null,
                "wordpressDatabaseCharset" => $wordpress["wpdb_charset"] ?? null,
                "serverDatabaseCharset" => $database["server_charset"] ?? null,
                "contentDirectory" => $paths_urls["content_dir"] ?? null,
                "wordpressAbsolutePath" => $paths_urls["abspath"] ?? null,
                "wordpressVersion" => is_string($wordpress["wp_version"] ?? null) ? $wordpress["wp_version"] : null,
                "wordpressRoots" => array_column(
                    $preflight_data["wp_detect"]["roots"] ?? [],
                    "path"
                ),
                "extraDirectories" => $runtime_manifest->extra_directories,
            ],
        ];
    }

    /**
     * Format a byte count into a human-readable string.
     */
    private function format_bytes(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return sprintf("%.1f GB", $bytes / 1073741824);
        }
        if ($bytes >= 1048576) {
            return sprintf("%.1f MB", $bytes / 1048576);
        }
        if ($bytes >= 1024) {
            return sprintf("%.1f KB", $bytes / 1024);
        }
        return "{$bytes} B";
    }

    /**
     * Generate a runtime manifest for the pulled site.
     *
     * Reads the detected webhost from state (set during preflight), runs the
     * appropriate host analyzer to produce a runtime manifest, then applies
     * it using the chosen runtime applier. The manifest captures what the
     * remote site needs (constants, INI directives, error handlers);
     * the applier writes the files the target server needs to fulfill those
     * requirements.
     *
     * The local document root is --fs-root + the remote site's document_root
     * prefix (from preflight). For example, if the remote document_root is
     * /srv/htdocs and --fs-root is ./files, the local document root is
     * ./files/srv/htdocs. If the site was flattened with flat-docroot,
     * pass the flattened directory as --fs-root directly and the prefix
     * is not applied.
     */
    public function run_apply_runtime(array $options): void
    {
        $runtime = $options["runtime"] ?? null;
        if (empty($runtime)) {
            throw new InvalidArgumentException(
                "apply-runtime requires --runtime=RUNTIME."
            );
        }

        $output_dir = $options["output_dir"] ?? null;
        if (empty($output_dir)) {
            throw new InvalidArgumentException(
                "apply-runtime requires --output-dir=DIR to write runtime configuration files"
            );
        }

        // Load state to get preflight data and detected webhost.
        $entry = $this->get_state()->preflight_record();
        if (!is_array($entry) || empty($entry["data"])) {
            throw new RuntimeException(
                "apply-runtime requires a prior preflight run. " .
                "Run 'preflight' first to capture the remote site's environment."
            );
        }

        $this->require_preflight();
        $preflight_data = $entry["data"];
        $selection = $preflight_data['database']['wp']['multisite']['selection'] ?? null;
        if (is_array($selection)
            && !isset($this->get_state()->apply->rewrite_url[rtrim($selection['home_url'], '/')])) {
            throw new InvalidArgumentException('Run db-apply with --new-site-url before apply-runtime for a selected network site.');
        }
        $webhost = $this->get_state()->webhost ?? "other";

        // Resolve the target database up front, with the rest of the option
        // checks, so a bad --target-* value fails before the output directory
        // is created. The target is either stated on the command line or read
        // from what db-apply connected to.
        // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- These exceptions contain CLI option values and filesystem paths, never HTML output.
        $stated_engine = $options["target_engine"] ?? null;
        if ($stated_engine === null || $stated_engine === "") {
            $target_flags = [
                "target_db" => "--target-db",
                "target_sqlite_path" => "--target-sqlite-path",
                "target_host" => "--target-host",
                "target_port" => "--target-port",
                "target_user" => "--target-user",
                "target_pass" => "--target-pass",
            ];
            foreach ($target_flags as $option_key => $flag) {
                $value = $options[$option_key] ?? null;
                if ($value === null || $value === "") {
                    continue;
                }
                throw new InvalidArgumentException(
                    "apply-runtime received {$flag} without --target-engine. " .
                    "Add --target-engine=mysql or --target-engine=sqlite to state the database target.",
                );
            }
        }

        $target = $this->resolve_database_target(
            $options,
            $this->get_local_site_database_target(),
            null,
            "apply-runtime",
        );

        // DB_DIR reaches runtime.php verbatim, so absolutize a stated path
        // here; a relative one would resolve against the server's working
        // directory. A recorded path is used as-is — flat-docroot may have
        // moved the tree since db-apply saved it, and apply-runtime without a
        // new path accepts that.
        $stated_sqlite_path = $options["target_sqlite_path"] ?? null;
        if (
            $target["engine"] === "sqlite"
            && $stated_sqlite_path !== null
            && $stated_sqlite_path !== ""
        ) {
            $stated_sqlite_path = (string) $stated_sqlite_path;
            $directory = dirname($stated_sqlite_path);
            $absolute_directory = is_dir($directory) ? realpath($directory) : false;
            if ($absolute_directory === false) {
                throw new InvalidArgumentException(
                    "The directory for --target-sqlite-path={$stated_sqlite_path} does not exist: {$directory}. " .
                    "Create it first; the database file itself is created on the first request.",
                );
            }
            $target["sqlite_path"] = wp_join_unix_paths(
                $absolute_directory,
                basename($stated_sqlite_path),
            );
        }
        // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

        // Resolve the local document root from either --flat-document-root
        // (used as-is) or --fs-root (prefixed with the remote document_root).
        // Mutual exclusion is already enforced at the CLI level.
        $flat_document_root = $options["flat_document_root"] ?? null;

        if (!empty($flat_document_root)) {
            // --flat-document-root: used directly as the web root.
            $raw_local_document_root = Utils::trim_right_slash($flat_document_root, Utils::native_path_format());
        } else {
            // --fs-root: the raw download directory. The remote site's
            // document_root tells us where the web root lived on the
            // source server. Use the same path mapping as the file pull,
            // including Windows share roots and explicit remaps.
            $remote_doc_root = $this->clean_preflight_path(
                $preflight_data["runtime"]["document_root"] ?? null,
            );

            if ($remote_doc_root !== null) {
                $raw_local_document_root = $this->path_mapper()->remote_path_to_local_path($remote_doc_root);
            } else {
                $raw_local_document_root = $this->filesystem_root;
            }

            if (!is_dir($raw_local_document_root)) {
                throw new RuntimeException(
                    "Local document root does not exist: {$raw_local_document_root}\n" .
                    "The remote document_root was: {$remote_doc_root}\n" .
                    "If you used flat-docroot, pass the flattened directory " .
                    "with --flat-document-root instead of --fs-root."
                );
            }
        }

        // Resolve to absolute paths so generated files work from any cwd.
        $abs_output_dir = realpath($output_dir) ?: $output_dir;
        $local_document_root = realpath($raw_local_document_root) ?: $raw_local_document_root;

        if (!is_dir($abs_output_dir)) {
            if (!mkdir($abs_output_dir, 0755, true)) {
                throw new RuntimeException(
                    "Failed to create output directory: {$abs_output_dir}"
                );
            }
            $abs_output_dir = realpath($abs_output_dir);
        }

        $excluded_local_paths = ( $options['include_host_plugins'] ?? false ) ? [] : $this->get_local_hosting_plugin_paths_to_remove();

        // Step 1: Build the runtime manifest from preflight data.
        $manifest = runtime_manifest_for($preflight_data);
        $this->maybe_enable_remote_upload_proxy($manifest, $preflight_data);

        // Step 1b: Add the target database settings.
        // It decides the DB_* constants and, for SQLite targets, the database
        // integration plugin setup.
        $target_engine = $target["engine"];
        if ($target_engine === "mysql") {
            $manifest->constants["DB_NAME"] = $target["db"];
            $manifest->constants["DB_USER"] = $target["user"];
            $manifest->constants["DB_PASSWORD"] = $target["pass"];
            $host_value = $target["host"];
            if ($target["port"] !== 3306) {
                $host_value .= ":" . $target["port"];
            }
            $manifest->constants["DB_HOST"] = $host_value;
            // runtime.php defines DB_* before wp-config.php loads, which
            // causes "Constant already defined" warnings. Flag this so the
            // generated runtime.php installs a handler to suppress them.
            $manifest->has_db_constants = true;
        } elseif ($target_engine === "sqlite") {
            $sqlite_path = $target["sqlite_path"];
            $manifest->constants["DB_NAME"] = $target["db"];
            // The SQLite integration still requires a non-empty DB_NAME
            // for its MySQL information-schema emulation, even though the
            // physical database location comes from DB_DIR/DB_FILE.
            $manifest->has_db_constants = true;
            if ($sqlite_path !== null) {
                $db_dir = rtrim(dirname($sqlite_path), '/') . '/';
                $db_file = basename($sqlite_path);
            } else {
                $db_dir = '{fs-root}/wp-content/database/';
                $db_file = '.ht.sqlite';
            }
            $manifest->sqlite = [
                'plugin_source' => resolve_sqlite_integration_plugin_path(),
                'plugin_dir' => '',  // resolved after copy_sqlite_plugin()
                'db_dir' => $db_dir,
                'db_file' => $db_file,
            ];
        }

        $this->audit_log("APPLY-RUNTIME | analyzed preflight (source={$manifest->source}, webhost={$webhost})");

        $multisite_target = $this->get_multisite_target();

        // Resolve host and port for the target server. If not provided on
        // the CLI, derive from the first URL rewrite target (saved by
        // db-apply). This way the dev server listens on the same address
        // the database was rewritten to.
        $host = $options["host"] ?? null;
        $port = $options["port"] ?? null;
        if ($host === null || $port === null) {
            $rewrite_map = $this->get_state()->apply->rewrite_url ?? [];
            $first_target = $multisite_target !== null
                ? $multisite_target->get_site_url()
                : ( !empty($rewrite_map) ? reset($rewrite_map) : null );
            if (is_string($first_target)) {
                $parsed = parse_url($first_target);
                if ($host === null) {
                    $host = $parsed["host"] ?? null;
                }
                if ($port === null && isset($parsed["port"])) {
                    $port = $parsed["port"];
                }
            }
        }

        // Resolve the path to WordPress's index.php. On standard hosts it
        // lives in the filesystem root. On WPCloud the ABSPATH is a different
        // directory (e.g. /wordpress/core/X.Y.Z). Resolve that source path
        // through the same mapper used to download the files.
        $paths_urls = $preflight_data["database"]["wp"]["paths_urls"] ?? [];
        $abspath = $this->clean_preflight_path($paths_urls["abspath"] ?? null);
        if (!empty($flat_document_root)) {
            // Flattened layout: index.php is at the top level.
            $wordpress_index_php = wp_join_unix_paths($local_document_root, 'index.php');
        } elseif ($abspath !== null) {
            // Raw download: map ABSPATH from the source, not relative to the
            // local document root, which may be a different source directory.
            $wordpress_index_php = realpath(
                $this->path_mapper()->remote_path_to_local_path(wp_join_unix_paths($abspath, 'index.php'))
            ) ?: '';
        } else {
            $wordpress_index_php = wp_join_unix_paths($local_document_root, 'index.php');
        }

        if ($multisite_target !== null) {
            if ($wordpress_index_php === '') {
                throw new InvalidArgumentException('The selected multisite runtime requires its imported WordPress files.');
            }
            // flat-docroot may link core files to the raw download. Without an
            // explicit ABSPATH, wp-load.php looks beside that link's target,
            // where the source wp-config.php was deliberately not copied.
            $manifest->constants['ABSPATH'] = dirname($wordpress_index_php) . '/';
            $config_path = dirname($wordpress_index_php) . '/wp-config.php';
            $config = $multisite_target->get_wp_config($target);
            if (file_put_contents($config_path . '.reprint-tmp', $config) !== strlen($config)
                || !rename($config_path . '.reprint-tmp', $config_path)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI filesystem error, not HTML.
                throw new RuntimeException('Could not write the target single-site configuration: ' . $config_path);
            }
        }

        // Step 2: Runtime applier writes server-specific config files.
        $applier = runtime_applier_for($runtime);
        $applier_options = [];
        if ($wordpress_index_php !== '') {
            $applier_options['wordpress_index_php'] = $wordpress_index_php;
        }
        if ($host !== null) {
            $applier_options['host'] = $host;
        }
        if ($port !== null) {
            $applier_options['port'] = (int) $port;
        }
        // Step 2b: For SQLite targets, copy the integration plugin into the
        // output directory BEFORE the applier runs, so generate_runtime_php()
        // can embed the resolved plugin path in the lazy-loader code.
        if ($manifest->sqlite !== null) {
            $copied_plugin = copy_sqlite_plugin(
                $manifest->sqlite['plugin_source'],
                $abs_output_dir,
            );
            // Replace the source path with the copied-to path so the
            // generated runtime.php points to the output directory.
            $manifest->sqlite['plugin_dir'] = $copied_plugin;
            // Resolve {fs-root} in db_dir now that we have the real path.
            $manifest->sqlite['db_dir'] = resolve_runtime_placeholders(
                $manifest->sqlite['db_dir'],
                $local_document_root,
            );
        }

        $summary = $applier->apply($manifest, $local_document_root, $abs_output_dir, $applier_options);

        if ($manifest->sqlite !== null) {
            $summary[] = "Copied sqlite-database-integration to {$abs_output_dir}/sqlite-database-integration";
        }

        foreach ($this->record_push_exclusions_and_remove_local_paths($excluded_local_paths, $local_document_root) as $rel_path) {
            $summary[] = "Removed source-host path: {$rel_path}";
            $this->audit_log("APPLY-RUNTIME | removed {$rel_path} (source-host)");
        }

        foreach ($summary as $line) {
            $this->audit_log("APPLY-RUNTIME | {$line}");
        }

        // Read the structured start config if the applier wrote one.
        // Playground CLI writes start.json with mount paths as seen by
        // this PHP process — callers (e.g. Studio) map them to host paths.
        $start_config_path = wp_join_unix_paths($abs_output_dir, 'start.json');
        $start_config = null;
        if (file_exists($start_config_path)) {
            $start_config = json_decode(file_get_contents($start_config_path), true);
        }

        // Output the summary and runtime details as structured JSON for callers,
        // or print the human-readable terminal summary.
        $this->output_progress([
            "status" => "complete",
            "command" => "apply-runtime",
            "runtime" => $runtime,
            "webhost" => $webhost,
            "webhost_source" => $manifest->source,
            "target_engine" => $target_engine,
            "paths_removed" => $excluded_local_paths,
            "extra_directories" => $manifest->extra_directories,
            "start_config" => $start_config,
            "message" => "apply-runtime complete (runtime: {$runtime})",
        ]);

        $human_summary = "\nRuntime: {$runtime}\nSource host: " . TerminalProgress::escape_text($webhost) . "\n";
        if ($target_engine !== null) {
            $human_summary .= "Target database: {$target_engine}\n";
        }
        $human_summary .= "\n";
        foreach ($summary as $line) {
            $human_summary .= TerminalProgress::escape_text($line) . "\n";
        }
        $this->progress->show_lifecycle_line($human_summary);
    }

    /**
     * Remove local hosting-plugin files using saved preflight, without loading WordPress.
     * The caller holds the state directory's ReprintProcessLock for this task.
     *
     * @param string $local_document_root Local site root with the standard wp-content layout.
     * @return string[] Paths removed, relative to the local site root.
     */
    public function remove_local_hosting_plugin_files(string $local_document_root): array
    {
        $this->state = $this->load_state();
        $removed_paths = $this->record_push_exclusions_and_remove_local_paths($this->get_local_hosting_plugin_paths_to_remove(), $local_document_root);
        foreach ($removed_paths as $path) {
            $this->audit_log("POST-PROCESS | removed {$path} (source-host)");
        }
        return $removed_paths;
    }

    /** @return string[] Hosting-plugin paths relative to the local site root. */
    private function get_local_hosting_plugin_paths_to_remove(): array
    {
        $this->require_preflight();
        $paths = array_column(excluded_plugins($this->get_state()->preflight_record()['data']), 'local_path');
        if ($paths !== []) {
            $this->assert_no_unfinished_files_push_or_files_pull();
        }
        return $paths;
    }

    /** Do not change push exclusions or remove local files during unfinished files-push or files-pull. */
    private function assert_no_unfinished_files_push_or_files_pull(): void
    {
        $push_state_directory = wp_join_unix_paths(dirname($this->pull_state_directory), 'push');
        if (is_file(wp_join_unix_paths($push_state_directory, 'sender.json'))) {
            throw new RuntimeException('Finish the interrupted files-push before applying local runtime cleanup.');
        }
        if (is_file($this->pull_index_wal_path)) {
            throw new RuntimeException('Finish or abort the interrupted files-pull before applying local runtime cleanup.');
        }
    }

    /**
     * Record push exclusions before removing local files and directories.
     *
     * @param string[] $excluded_local_paths Paths relative to the local site root.
     * @param string   $local_document_root  Local site root with the standard wp-content layout.
     * @return string[] Paths removed, relative to the local site root.
     */
    private function record_push_exclusions_and_remove_local_paths(array $excluded_local_paths, string $local_document_root): array
    {
        // A previous import or pre-existing local tree may already contain an
        // excluded plugin. File download filtering cannot remove that copy.
        // Save exclusions before the first removal: a stopped setup must not
        // turn its completed removals into source-host deletions on the next push.
        // A later opt-out does not restore files removed by an earlier setup.
        $this->get_state()->apply->remote_paths_removed_from_local_site = array_values(array_unique(array_merge(
            $this->get_state()->apply->remote_paths_removed_from_local_site,
            $excluded_local_paths
        )));
        $this->save_state();
        $removed_paths = [];
        foreach ($excluded_local_paths as $relative_path) {
            $local_absolute_path = wp_join_unix_paths($local_document_root, $relative_path);
            if (!file_exists($local_absolute_path) && !LocalLink::is_link($local_absolute_path)) {
                continue;
            }
            Utils::remove_without_following_links($local_absolute_path);
            $removed_paths[] = $relative_path;
        }
        return $removed_paths;
    }

    // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- These exceptions contain CLI option values and filesystem paths, never HTML output.
    /**
     * Resolve command options and recorded state into one database target.
     *
     * Options fill missing values from matching recorded state. A different
     * explicitly stated engine ignores the recorded target entirely.
     *
     * @param array<string,mixed> $options Command options.
     * @param array $recorded_target {
     *     Previously recorded database target.
     *
     *     @type string|null $engine      mysql, sqlite, or null.
     *     @type string      $db          MySQL database or SQLite logical database name.
     *     @type string|null $sqlite_path SQLite database path.
     *     @type string      $host        MySQL host.
     *     @type int         $port        MySQL port.
     *     @type string      $user        MySQL user.
     *     @type string      $pass        MySQL password.
     * }
     * @param string|null $default_engine Engine used when neither options nor state specify one.
     * @param string      $command        Command name used in errors.
     * @return array<string,mixed> Canonical database target.
     */
    private function resolve_database_target(
        array $options,
        array $recorded_target,
        ?string $default_engine,
        string $command
    ): array {
        $stated_engine = $options["target_engine"] ?? null;
        $engine_was_stated = $stated_engine !== null && $stated_engine !== "";

        if ($engine_was_stated) {
            $engine = strtolower((string) $stated_engine);
            if (!in_array($engine, ["mysql", "sqlite"], true)) {
                throw new InvalidArgumentException(
                    "Invalid --target-engine value: {$stated_engine}. Valid engines: mysql, sqlite.",
                );
            }
            if (($recorded_target["engine"] ?? null) !== $engine) {
                $recorded_target = [];
            }
        } else {
            $engine = $recorded_target["engine"] ?? $default_engine;
        }

        if ($engine === null) {
            return ["engine" => null];
        }

        $option_then_recorded = static function ($option_value, $recorded_value, $default_value) {
            foreach ([$option_value, $recorded_value] as $candidate) {
                if ($candidate !== null && $candidate !== "") {
                    return $candidate;
                }
            }
            return $default_value;
        };

        if ($engine === "sqlite") {
            $sqlite_path = $option_then_recorded(
                $options["target_sqlite_path"] ?? null,
                $recorded_target["sqlite_path"] ?? null,
                null,
            );
            if ($sqlite_path === "") {
                $sqlite_path = null;
            }
            // db-apply records this path for apply-runtime, and SQLite
            // Database Integration 3.1 rejects a relative database path at
            // runtime. Resolve a relative option against the caller's
            // working directory, where they typed it.
            $stated_sqlite_path = $options["target_sqlite_path"] ?? null;
            if (
                $sqlite_path !== null
                && $sqlite_path === $stated_sqlite_path
                && !Utils::is_absolute_path( (string) $sqlite_path, Utils::native_path_format())
            ) {
                $sqlite_path = Utils::normalize_path(
                    getcwd() . DIRECTORY_SEPARATOR . $sqlite_path,
                    Utils::native_path_format()
                );
            }

            return [
                "engine" => "sqlite",
                "db" => (string) $option_then_recorded(
                    $options["target_db"] ?? null,
                    $recorded_target["db"] ?? null,
                    "sqlite_database",
                ),
                "sqlite_path" => $sqlite_path === null ? null : (string) $sqlite_path,
            ];
        }

        $target = [
            "engine" => "mysql",
            "db" => (string) $option_then_recorded(
                $options["target_db"] ?? null,
                $recorded_target["db"] ?? null,
                "",
            ),
            "host" => (string) $option_then_recorded(
                $options["target_host"] ?? null,
                $recorded_target["host"] ?? null,
                "127.0.0.1",
            ),
            "port" => (int) $option_then_recorded(
                $options["target_port"] ?? null,
                $recorded_target["port"] ?? null,
                3306,
            ),
            "user" => (string) $option_then_recorded(
                $options["target_user"] ?? null,
                $recorded_target["user"] ?? null,
                "",
            ),
            "pass" => (string) $option_then_recorded(
                $options["target_pass"] ?? null,
                $recorded_target["pass"] ?? null,
                "",
            ),
        ];

        if ($default_engine !== null || $engine_was_stated) {
            foreach (["user" => "--target-user", "db" => "--target-db"] as $field => $flag) {
                if ($target[$field] === "") {
                    throw new InvalidArgumentException(
                        "{$command} with --target-engine=mysql requires {$flag}: " .
                        "neither the command line nor the recorded database target supplied one.",
                    );
                }
            }
        }

        return $target;
    }

    /**
     * Return the local site database target recorded by db-apply.
     *
     * @return array {
     *     Recorded database target.
     *
     *     @type string|null $engine      mysql, sqlite, or null.
     *     @type string      $db          MySQL database or SQLite logical database name.
     *     @type string|null $sqlite_path SQLite database path.
     *     @type string      $host        MySQL host.
     *     @type int         $port        MySQL port.
     *     @type string      $user        MySQL user.
     *     @type string      $pass        MySQL password.
     * }
     */
    private function get_local_site_database_target(): array
    {
        $apply_state = $this->get_state()->apply;
        if ($apply_state->target_engine === null) {
            return ["engine" => null];
        }

        if ($apply_state->target_engine === "sqlite") {
            return [
                "engine" => "sqlite",
                "db" => $apply_state->target_db,
                "sqlite_path" => $apply_state->target_sqlite_path,
            ];
        }

        return [
            "engine" => "mysql",
            "db" => $apply_state->target_db,
            "host" => $apply_state->target_host,
            "port" => $apply_state->target_port,
            "user" => $apply_state->target_user,
            "pass" => $apply_state->target_pass,
        ];
    }

    // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

    /**
     * Enable the temporary remote upload proxy when uploads may still be
     * missing locally.
     *
     * The proxy is active in two cases:
     * - files-pull is still incomplete
     * - the essential-files preset is active
     */
    private function maybe_enable_remote_upload_proxy(RuntimeManifest $manifest, array $preflight_data): void
    {
        if (!$this->should_enable_remote_upload_proxy()) {
            return;
        }

        $base_url = $this->get_remote_upload_proxy_base_url($preflight_data);
        if ($base_url === null) {
            $this->audit_log(
                "APPLY-RUNTIME | remote upload proxy skipped (no source uploads URL available)",
                true,
            );
            return;
        }

        $manifest->constants["REPRINT_REMOTE_UPLOAD_PROXY_BASE_URL"] = $base_url;
        $pull_state_directory =
            realpath($this->pull_state_directory)
            ?: $this->pull_state_directory;
        $manifest->constants["REPRINT_PULL_STATE_FILE"] = wp_join_unix_paths(
            Utils::trim_right_slash($pull_state_directory, Utils::native_path_format()),
            "state.json"
        );
        $manifest->routes[] = [
            "handler" => "remote-upload-proxy",
            "path_pattern" => "/wp-content/uploads/.*",
            "condition" => "file_not_found",
            "description" => "Proxy missing uploads from the remote site until files-pull completes",
        ];
        $this->audit_log(
            "APPLY-RUNTIME | enabled remote upload proxy ({$base_url})",
            true,
        );
    }

    /**
     * Decide whether runtime should proxy missing uploads from the source.
     *
     * Once files-pull is fully complete under another preset, the proxy is
     * disabled so requests are served only from local files.
     */
    private function should_enable_remote_upload_proxy(): bool
    {
        if ($this->get_state()->filter === "essential-files") {
            return true;
        }

        if (($this->get_state()->active_resumable_command->command_name ?? null) !== "files-pull") {
            return false;
        }

        $status = $this->get_state()->active_resumable_command->completion_state ?? null;
        return $status !== null && $status !== "complete";
    }

    /**
     * Resolve the source uploads base URL used by the temporary runtime proxy.
     */
    private function get_remote_upload_proxy_base_url(array $preflight_data): ?string
    {
        $paths_urls = $preflight_data["database"]["wp"]["paths_urls"] ?? [];
        $uploads_baseurl = $paths_urls["uploads"]["baseurl"] ?? null;
        if (is_string($uploads_baseurl) && $uploads_baseurl !== "") {
            return rtrim($uploads_baseurl, "/");
        }

        $site_urls = [
            $paths_urls["home_url"] ?? null,
            $paths_urls["site_url"] ?? null,
            $preflight_data["database"]["wp"]["home"] ?? null,
            $preflight_data["database"]["wp"]["siteurl"] ?? null,
        ];
        foreach ($site_urls as $site_url) {
            if (is_string($site_url) && $site_url !== "") {
                return rtrim($site_url, "/") . "/wp-content/uploads";
            }
        }

        return null;
    }

    // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- These exceptions carry CLI option values and filesystem paths, never HTML output.
    /** Move source-only wp-content entries into the pulled tree. */
    public function run_merge_wp_content(array $options): void
    {
        $from = $options["from"] ?? null;
        if (empty($from)) {
            throw new InvalidArgumentException(
                "merge-wp-content requires --from=DIR, the wp-content directory to merge in.",
            );
        }
        // Keep a lexical absolute path because --from may not exist yet.
        $from = Utils::trim_right_slash($from, Utils::native_path_format());
        if (!Utils::is_absolute_path($from, Utils::native_path_format())) {
            $from = Utils::normalize_path(wp_join_unix_paths(getcwd(), $from), Utils::native_path_format());
        }
        // A WordPress root passed by mistake would move wp-admin, wp-includes
        // and wp-config.php into the pulled wp-content.
        if (is_file(wp_join_unix_paths($from, "wp-load.php"))
            || is_dir(wp_join_unix_paths($from, "wp-includes"))
        ) {
            throw new InvalidArgumentException(
                "--from must name a wp-content directory, but {$from} is a WordPress root. " .
                    "Pass the content directory inside it.",
            );
        }

        $this->require_preflight();
        $this->assert_file_pull_completed();
        // Resolve before the first path_mapper() call, which caches the rules.
        $this->resolved_path_mappings = $this->resolve_remap($options["remap"] ?? []);
        $this->assert_merge_remap_matches_file_pull($options["remap"] ?? []);
        $state = $this->get_state();

        // WP_CONTENT_DIR defaults to ABSPATH/wp-content.
        $content_dir = $this->clean_preflight_path(
            $state->get('preflight.database.wp.paths_urls.content_dir')
        );
        if ($content_dir === null) {
            $abspath = $this->clean_preflight_path(
                $state->get('preflight.database.wp.paths_urls.abspath')
            );
            if ($abspath === null) {
                throw new RuntimeException(
                    "Cannot determine where wp-content lives from preflight data. " .
                        "Run preflight first to detect the WordPress installation.",
                );
            }
            $content_dir = wp_join_unix_paths($abspath, "wp-content");
        }

        $destination_wp_content = $this->path_mapper()->remote_path_to_local_path($content_dir);
        $source_wp_content = $from;

        $component_destinations = [];
        foreach ([
            "plugins" => 'preflight.database.wp.paths_urls.plugins_dir',
            "mu-plugins" => 'preflight.database.wp.paths_urls.mu_plugins_dir',
            "uploads" => 'preflight.database.wp.paths_urls.uploads.basedir',
        ] as $conventional_name => $preflight_path) {
            $component_dir = $this->clean_preflight_path($state->get($preflight_path));
            if ($component_dir !== null) {
                $component_destinations[$conventional_name] = $this->path_mapper()->remote_path_to_local_path($component_dir);
            }
        }

        // Guard only a real source directory. A flattened one resolves to the
        // destination, and the merge below already does nothing with it.
        if (!LocalLink::is_link($source_wp_content) && is_dir($source_wp_content)) {
            foreach (array_merge([$destination_wp_content], array_values($component_destinations)) as $destination) {
                $this->assert_merge_paths_do_not_overlap($source_wp_content, $destination);
            }
        }

        $this->audit_log(
            "MERGE-WP-CONTENT | {$source_wp_content} -> {$destination_wp_content}",
        );
        $merger = new WpContentMerger(
            $source_wp_content,
            $destination_wp_content,
            $component_destinations,
            function (string $line): void {
                $this->audit_log("MERGE-WP-CONTENT | {$line}");
            }
        );
        $moved = $merger->merge();

        $this->audit_log(
            "MERGE-WP-CONTENT | Complete: {$moved} moved",
            true,
        );

        $result = [
            "status" => "complete",
            "from" => $source_wp_content,
            "to" => $destination_wp_content,
            "fs_root" => $this->filesystem_root,
            "content_dir" => $content_dir,
            "moved" => $moved,
        ];
        if (!$this->progress->is_mode('pipeline')) {
            fwrite($this->progress_fd, json_encode($result) . "\n");
        }
        $this->output_progress(array_merge(["type" => "merge_wp_content_complete"], $result));
    }

    /** Refuse to merge until files-pull has completed. */
    private function assert_file_pull_completed(): void
    {
        if (is_file($this->pull_index_wal_path)) {
            throw new RuntimeException(
                "Finish or abort the interrupted files-pull before running merge-wp-content.",
            );
        }
        if (!is_file($this->local_index_file)) {
            throw new RuntimeException(
                "merge-wp-content requires a completed file pull: {$this->local_index_file} " .
                    "does not exist yet. Run files-pull first.",
            );
        }
    }

    /**
     * Refuse --remap rules other than those the completed files-pull used.
     *
     * The local index places each remote path where those rules put it, so
     * other rules would merge into a wp-content the pull never wrote. State
     * keeps only a fingerprint of the paths the pull's rules resolved to, so
     * an error can show the pairs this command received but not the pull's.
     *
     * @param array<int,array{0:string,1:string}> $remap_raw --remap SOURCE TARGET pairs as received.
     */
    private function assert_merge_remap_matches_file_pull(array $remap_raw): void
    {
        $pull_fingerprint = $this->get_state()->resolved_path_mappings_fingerprint;
        if ($pull_fingerprint === $this->resolved_path_mappings_fingerprint($this->resolved_path_mappings)) {
            return;
        }

        if ($remap_raw === []) {
            throw new InvalidArgumentException(
                "merge-wp-content received no --remap, but the completed files-pull used --remap rules. " .
                    "Pass the --remap SOURCE TARGET pairs given to files-pull.",
            );
        }
        $received_pairs = implode(" ", array_map(
            static function (array $pair): string {
                return "--remap {$pair[0]} {$pair[1]}";
            },
            $remap_raw,
        ));
        if ($pull_fingerprint === $this->resolved_path_mappings_fingerprint([])) {
            throw new InvalidArgumentException(
                "merge-wp-content received {$received_pairs}, but the completed files-pull used no --remap rules. " .
                    "Run merge-wp-content without --remap.",
            );
        }
        throw new InvalidArgumentException(
            "merge-wp-content received {$received_pairs} with --fs-root at {$this->filesystem_root}, " .
                "and these rules resolve to different paths than the completed files-pull's rules did. " .
                "Pass the --remap pairs and --fs-root given to files-pull. If the source site's paths " .
                "have changed since that pull, pull again with a new --state-dir.",
        );
    }

    /** Refuse overlapping source and destination paths. */
    private function assert_merge_paths_do_not_overlap(
        string $source_wp_content,
        string $destination
    ): void {
        $resolved_source = Utils::realpath_with_missing_tail($source_wp_content);
        $resolved_destination = Utils::realpath_with_missing_tail($destination);
        if (
            !Utils::path_is_same_as_or_descendant_of($resolved_source, $resolved_destination)
            && !Utils::path_is_same_as_or_descendant_of($resolved_destination, $resolved_source)
        ) {
            return;
        }
        throw new InvalidArgumentException(
            "merge-wp-content cannot merge {$source_wp_content} into {$destination}: " .
                "they resolve to {$resolved_source} and {$resolved_destination}, " .
                "so one holds the other.",
        );
    }
    // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

    /**
     * Command: flat-docroot
     *
     * Creates a directory at the specified --flatten-to path that mirrors
     * a vanilla WordPress installation layout by symlinking entries from
     * the filesystem root, or copying WordPress core with --core-files=copy.
     * --core-files=use-existing uses the core already at --flatten-to.
     * Uses preflight data (paths_urls) to determine
     * where each WordPress component actually lives, rather than blindly
     * scanning filesystem root top-level entries.
     *
     * This is essential when the remote site uses a non-standard layout
     * (e.g. WP Cloud with ABSPATH=/srv/htdocs and WP_CONTENT_DIR=/tmp/__wp__/wp-content)
     * and the target needs a conventional wp-admin/, wp-includes/,
     * wp-content/, wp-load.php structure.
     *
     * The command is idempotent: re-running refreshes all symlinks and
     * brings copied core back in line with the pulled core.
     * If a path that should be a symlink is a regular file/directory,
     * the command stops with an error unless --force is specified.
     */
    public function run_flat_document_root(array $options): void
    {
        $flatten_to = $options["flatten_to"] ?? null;
        if (empty($flatten_to)) {
            throw new InvalidArgumentException(
                "flat-docroot requires --flatten-to=PATH",
            );
        }

        $flatten_to = Utils::trim_right_slash($flatten_to, Utils::native_path_format());
        $force = $options["force"] ?? false;
        $core_files = $options["core_files"] ?? "link";
        if (!in_array($core_files, ["link", "copy", "use-existing"], true)) {
            throw new InvalidArgumentException(
                "Invalid --core-files value: {$core_files}. Expected link, copy or use-existing.",
            );
        }
        $copy_core_files = $core_files === "copy";
        $use_existing_core_files = $core_files === "use-existing";

        // Ensure the filesystem root exists
        if (!is_dir($this->filesystem_root)) {
            throw new RuntimeException(
                "Fs root does not exist: {$this->filesystem_root}",
            );
        }

        // Require preflight data so we know where WP components live
        $this->require_preflight();
        $state = $this->get_state();

        // Extract WordPress directory paths from preflight
        $abspath = $this->clean_preflight_path($state->get('preflight.database.wp.paths_urls.abspath'));
        $wp_admin_path = $this->clean_preflight_path($state->get('preflight.database.wp.paths_urls.wp_admin_path'));
        $wp_includes_path = $this->clean_preflight_path($state->get('preflight.database.wp.paths_urls.wp_includes_path'));
        $content_dir = $this->clean_preflight_path($state->get('preflight.database.wp.paths_urls.content_dir'));
        $plugins_dir = $this->clean_preflight_path($state->get('preflight.database.wp.paths_urls.plugins_dir'));
        $mu_plugins_dir = $this->clean_preflight_path($state->get('preflight.database.wp.paths_urls.mu_plugins_dir'));
        $uploads_basedir = $this->clean_preflight_path($state->get('preflight.database.wp.paths_urls.uploads.basedir'));

        // Fall back to wp_detect roots if abspath not available
        if ($abspath === null) {
            $roots = $state->get('preflight.wp_detect.roots');
            if (!empty($roots)) {
                $abspath = $this->clean_preflight_path( $roots[0]["path"] ?? null);
            }
        }

        if ($abspath === null) {
            throw new RuntimeException(
                "Cannot determine WordPress ABSPATH from preflight data. " .
                    "Run preflight first to detect the WordPress installation.",
            );
        }

        // Map remote absolute paths to local absolute paths within filesystem root
        $local_abspath = $this->path_mapper()->remote_path_to_local_path($abspath);

        $local_wp_admin = $wp_admin_path !== null
            ? $this->path_mapper()->remote_path_to_local_path($wp_admin_path)
            : null;
        $local_wp_includes = $wp_includes_path !== null
            ? $this->path_mapper()->remote_path_to_local_path($wp_includes_path)
            : null;
        $local_content_dir = $content_dir !== null
            ? $this->path_mapper()->remote_path_to_local_path($content_dir)
            : null;
        $local_plugins_dir = $plugins_dir !== null
            ? $this->path_mapper()->remote_path_to_local_path($plugins_dir)
            : null;
        $local_mu_plugins_dir = $mu_plugins_dir !== null
            ? $this->path_mapper()->remote_path_to_local_path($mu_plugins_dir)
            : null;
        $local_uploads_basedir = $uploads_basedir !== null
            ? $this->path_mapper()->remote_path_to_local_path($uploads_basedir)
            : null;

        // Determine which components are "detached" — located outside
        // their conventional parent directory on the source server.
        // wp-admin and wp-includes are detached when their resolved path
        // differs from the ABSPATH/wp-admin or ABSPATH/wp-includes path
        // (e.g. WP Cloud where they live behind __wp__/).
        $wp_admin_detached = $wp_admin_path !== null
            && $wp_admin_path !== wp_join_unix_paths($abspath, "wp-admin");
        $wp_includes_detached = $wp_includes_path !== null
            && $wp_includes_path !== wp_join_unix_paths($abspath, "wp-includes");
        $content_detached = $content_dir !== null
            && !Utils::path_is_descendant_of($content_dir, $abspath);
        $plugins_detached = $plugins_dir !== null
            && $content_dir !== null
            && !Utils::path_is_descendant_of($plugins_dir, $content_dir);
        $mu_plugins_detached = $mu_plugins_dir !== null
            && $content_dir !== null
            && !Utils::path_is_descendant_of($mu_plugins_dir, $content_dir);
        $uploads_detached = $uploads_basedir !== null
            && $content_dir !== null
            && !Utils::path_is_descendant_of($uploads_basedir, $content_dir);

        // A pull that leaves core out may not create ABSPATH at all, as on
        // WP Cloud where ABSPATH holds only core. Using the existing core needs
        // nothing from it, as long as wp-content lives elsewhere.
        $abspath_was_pulled = is_dir($local_abspath);
        $abspath_is_optional = $use_existing_core_files && $content_detached;
        if (!$abspath_was_pulled && !$abspath_is_optional) {
            throw new RuntimeException(
                "WordPress ABSPATH directory not found in filesystem root: {$local_abspath} " .
                    "(remote ABSPATH: {$abspath}). Has the file sync completed?",
            );
        }

        // If any sub-component is detached from content_dir, we need to
        // "explode" wp-content into a real directory with individual symlinks
        // rather than symlinking the content_dir wholesale.
        $need_exploded_content =
            $plugins_detached || $mu_plugins_detached || $uploads_detached;

        // Create the target directory if it doesn't exist
        if (!is_dir($flatten_to)) {
            if (!mkdir($flatten_to, 0755, true)) {
                throw new RuntimeException(
                    "Failed to create flatten-to directory: {$flatten_to}",
                );
            }
            $this->audit_log(
                "FLAT-DOCUMENT-ROOT | Created directory: {$flatten_to}",
            );
        }

        // Link mode refuses this through its existing-file check. Copying
        // would instead overwrite pulled files and delete those it treats as
        // stale, so the next pull would see them as local changes.
        if ($copy_core_files) {
            $path_format = Utils::native_path_format();
            $resolved_flatten_to = Utils::normalize_path_separators(realpath($flatten_to), $path_format);
            $resolved_filesystem_root = Utils::normalize_path_separators(realpath($this->filesystem_root), $path_format);
            if (Utils::path_is_same_as_or_descendant_of($resolved_flatten_to, $resolved_filesystem_root)) {
                throw new InvalidArgumentException(
                    "--core-files=copy cannot flatten inside --fs-root: {$flatten_to}",
                );
            }
        }

        $this->audit_log(
            sprintf(
                "FLAT-DOCUMENT-ROOT | abspath=%s wp_admin=%s wp_includes=%s " .
                    "content_dir=%s content_detached=%s " .
                    "plugins_detached=%s mu_plugins_detached=%s uploads_detached=%s",
                $abspath,
                $wp_admin_path ?? "(from abspath)",
                $wp_includes_path ?? "(from abspath)",
                $content_dir ?? "(not set)",
                $content_detached ? "yes" : "no",
                $plugins_detached ? "yes" : "no",
                $mu_plugins_detached ? "yes" : "no",
                $uploads_detached ? "yes" : "no",
            ),
        );

        $created = 0;
        $refreshed = 0;
        $forced = 0;
        $copied = 0;
        // Copy mode places wp-includes/version.php after all other core.
        $deferred_core_files = [];

        // Determine what to skip from ABSPATH enumeration.
        // Components with known detached locations are handled separately.
        $skip_from_abspath = [];
        if ($content_detached || $need_exploded_content) {
            $skip_from_abspath["wp-content"] = true;
        }
        if ($wp_admin_detached) {
            $skip_from_abspath["wp-admin"] = true;
        }
        if ($wp_includes_detached) {
            $skip_from_abspath["wp-includes"] = true;
        }

        // Phase 1: Symlink all entries from ABSPATH into flatten-to, or copy
        // the core entries among them with --core-files=copy, or leave the
        // target's core entries alone with --core-files=use-existing.
        // This covers core files (index.php, wp-load.php, wp-config.php, etc.)
        // and wp-admin/wp-includes when they're directly under ABSPATH.
        $entries = $abspath_was_pulled ? @scandir($local_abspath) : [];
        if ($entries === false) {
            throw new RuntimeException(
                "Failed to scan ABSPATH directory: {$local_abspath}",
            );
        }

        foreach ($entries as $entry) {
            if ($entry === "." || $entry === "..") {
                continue;
            }
            if (isset($skip_from_abspath[$entry])) {
                $this->audit_log(
                    "FLAT-DOCUMENT-ROOT | Skipping '{$entry}' from ABSPATH " .
                        "(will be sourced from resolved location)",
                );
                continue;
            }

            if ($use_existing_core_files && self::is_wp_core_entry($entry)) {
                $this->audit_log("FLAT-DOCUMENT-ROOT | Using existing core entry: " . wp_join_unix_paths($flatten_to, $entry));
                continue;
            }
            $source = wp_join_unix_paths($local_abspath, $entry);
            $target = wp_join_unix_paths($flatten_to, $entry);
            // A core entry that is itself a symlink on the source stays a
            // link, as in link mode.
            if ($copy_core_files && self::is_wp_core_entry($entry) && !LocalLink::is_link($source)) {
                $this->flatten_place_copy($source, $target, $copied, $deferred_core_files);
                continue;
            }
            $this->flatten_place_symlink(
                $source,
                $target,
                $force,
                $created,
                $refreshed,
                $forced,
            );
        }

        // Phase 1b: Symlink or copy detached wp-admin and wp-includes from their
        // resolved physical locations (e.g. /wordpress/wp-admin on WP Cloud).
        $detached_core_directories = [];
        if (!$use_existing_core_files && $wp_admin_detached && $local_wp_admin !== null && is_dir($local_wp_admin)) {
            $detached_core_directories["wp-admin"] = $local_wp_admin;
        }
        if (!$use_existing_core_files && $wp_includes_detached && $local_wp_includes !== null && is_dir($local_wp_includes)) {
            $detached_core_directories["wp-includes"] = $local_wp_includes;
        }
        foreach ($detached_core_directories as $entry => $source) {
            $target = wp_join_unix_paths($flatten_to, $entry);
            if ($copy_core_files) {
                $this->flatten_place_copy($source, $target, $copied, $deferred_core_files);
                continue;
            }
            $this->flatten_place_symlink(
                $source,
                $target,
                $force,
                $created,
                $refreshed,
                $forced,
            );
        }

        foreach ($deferred_core_files as $source => $target) {
            $this->flatten_copy_core_tree($source, $target);
        }

        // Phase 1c: Symlink wp-config.php from ABSPATH's parent directory.
        // WordPress allows wp-config.php one directory above ABSPATH —
        // wp-load.php checks dirname(ABSPATH) as a fallback. On WP Cloud
        // the typical layout is /srv/htdocs/wp-config.php with ABSPATH at
        // /srv/htdocs/wordpress/, so Phase 1's ABSPATH scan won't find it.
        $wp_config_in_flatten = wp_join_unix_paths($flatten_to, "wp-config.php");
        if (!file_exists($wp_config_in_flatten)) {
            // PHP's dirname() on Windows turns the Unix root into a backslash.
            $parent_of_abspath = Utils::normalize_path(
                wp_join_unix_paths($abspath, ".."),
                $this->get_state()->remote_path_format()
            );
            $local_parent_wp_config = $this->path_mapper()->remote_path_to_local_path(
                wp_join_unix_paths($parent_of_abspath, "wp-config.php")
            );
            if (file_exists($local_parent_wp_config)) {
                $this->flatten_place_symlink(
                    $local_parent_wp_config,
                    $wp_config_in_flatten,
                    $force,
                    $created,
                    $refreshed,
                    $forced,
                );
                $this->audit_log(
                    "FLAT-DOCUMENT-ROOT | Symlinked wp-config.php from ABSPATH parent: " .
                        wp_join_unix_paths($parent_of_abspath, "wp-config.php"),
                );
            }
        }


        // Phase 2: Handle wp-content when it's outside ABSPATH
        if ($need_exploded_content && $local_content_dir !== null) {
            // wp-content must be a real directory because some sub-components
            // (plugins, mu-plugins, or uploads) live outside content_dir.
            $wp_content_target = wp_join_unix_paths($flatten_to, "wp-content");
            $this->flatten_ensure_real_directory(
                $wp_content_target,
                $force,
                $forced,
            );

            // Symlink all entries from content_dir into the real wp-content dir
            if (is_dir($local_content_dir)) {
                $content_entries = @scandir($local_content_dir) ?: [];
                // Determine which sub-entries to skip (will be overridden)
                $skip_from_content = [];
                if ($plugins_detached) {
                    $skip_from_content["plugins"] = true;
                }
                if ($mu_plugins_detached) {
                    $skip_from_content["mu-plugins"] = true;
                }
                if ($uploads_detached) {
                    $skip_from_content["uploads"] = true;
                }

                foreach ($content_entries as $entry) {
                    if ($entry === "." || $entry === "..") {
                        continue;
                    }
                    if (isset($skip_from_content[$entry])) {
                        continue;
                    }
                    $source = wp_join_unix_paths($local_content_dir, $entry);
                    $target = wp_join_unix_paths($wp_content_target, $entry);
                    $this->flatten_place_symlink(
                        $source,
                        $target,
                        $force,
                        $created,
                        $refreshed,
                        $forced,
                    );
                }
            }

            // Symlink detached sub-components into wp-content
            if ($plugins_detached && is_dir($local_plugins_dir)) {
                $target = wp_join_unix_paths($wp_content_target, "plugins");
                $this->flatten_place_symlink(
                    $local_plugins_dir,
                    $target,
                    $force,
                    $created,
                    $refreshed,
                    $forced,
                );
            }
            if ($mu_plugins_detached && is_dir($local_mu_plugins_dir)) {
                $target = wp_join_unix_paths($wp_content_target, "mu-plugins");
                $this->flatten_place_symlink(
                    $local_mu_plugins_dir,
                    $target,
                    $force,
                    $created,
                    $refreshed,
                    $forced,
                );
            }
            if ($uploads_detached && is_dir($local_uploads_basedir)) {
                $target = wp_join_unix_paths($wp_content_target, "uploads");
                $this->flatten_place_symlink(
                    $local_uploads_basedir,
                    $target,
                    $force,
                    $created,
                    $refreshed,
                    $forced,
                );
            }
        } elseif ($content_detached && $local_content_dir !== null) {
            // Content dir is outside ABSPATH but sub-components are inside it.
            // Simple case: just symlink the whole content_dir as wp-content.
            if (is_dir($local_content_dir)) {
                $target = wp_join_unix_paths($flatten_to, "wp-content");
                $this->flatten_place_symlink(
                    $local_content_dir,
                    $target,
                    $force,
                    $created,
                    $refreshed,
                    $forced,
                );
            } else {
                $this->audit_log(
                    "FLAT-DOCUMENT-ROOT | Warning: content_dir not found in filesystem root: " .
                        "{$local_content_dir} (remote: {$content_dir})",
                    true,
                );
            }
        }

        $this->audit_log(
            sprintf(
                "FLAT-DOCUMENT-ROOT | Complete: %d created, %d refreshed, %d force-replaced, %d core entries copied",
                $created,
                $refreshed,
                $forced,
                $copied,
            ),
            true,
        );

        $result = [
            "status" => "complete",
            "flatten_to" => $flatten_to,
            "fs_root" => $this->filesystem_root,
            "abspath" => $abspath,
            "wp_admin_path" => $wp_admin_path,
            "wp_includes_path" => $wp_includes_path,
            "content_dir" => $content_dir,
            "content_detached" => $content_detached,
            "created" => $created,
            "refreshed" => $refreshed,
            "force_replaced" => $forced,
            "core_files" => $core_files,
            "core_entries_copied" => $copied,
        ];
        if (!$this->progress->is_mode('pipeline')) {
            fwrite($this->progress_fd, json_encode($result) . "\n");
        }
        $this->output_progress(array_merge(["type" => "flat_docroot_complete"], $result));
    }

    /**
     * Clean a path value from preflight data.
     *
     * Blank and non-string values become null. Other paths lose trailing
     * slashes, except that the filesystem root remains `/` rather than an
     * empty path.
     */
    private function clean_preflight_path($value): ?string
    {
        if (!is_string($value) || trim($value) === "") {
            return null;
        }
        return Utils::trim_right_slash($value, $this->get_state()->remote_path_format());
    }

    /**
     * Create or refresh a symlink at $target pointing to $source.
     * Handles conflicts (existing non-symlinks) based on --force flag.
     *
     * The symlink value is computed as a relative path from the symlink's
     * parent directory to the source, so it works regardless of CWD and
     * survives directory moves.
     */
    private function flatten_place_symlink(
        string $source,
        string $target,
        bool $force,
        int &$created,
        int &$refreshed,
        int &$forced
    ): void {
        // Resolve both paths to absolute so we can compute a correct
        // relative symlink value.  The source may not have a realpath()
        // (e.g. broken symlink), but its parent directory should exist.
        $abs_source = realpath($source);
        if ($abs_source === false) {
            // Source itself may be a symlink or not exist yet — try
            // resolving the parent and appending the basename.
            $parent_real = realpath(dirname($source));
            if ($parent_real === false) {
                throw new RuntimeException(
                    "Cannot resolve source path for symlink: {$source}",
                );
            }
            $abs_source = wp_join_unix_paths($parent_real, basename($source));
        }

        // The target's parent must exist (we create flatten-to before calling this).
        $target_parent_real = realpath(dirname($target));
        if ($target_parent_real === false) {
            throw new RuntimeException(
                "Cannot resolve target parent directory: " . dirname($target),
            );
        }

        $link_value = LocalLink::link_value($target_parent_real, $abs_source);

        // If the target is already a symlink, check if it resolves to the
        // same place. Refresh if not, skip if already correct.
        if (LocalLink::is_link($target)) {
            if (LocalLink::has_value($target, $link_value)) {
                $refreshed++;
                return;
            }
            // Points elsewhere — remove and recreate
            $current_link_target = @readlink($target);
            Utils::remove_without_following_links($target);
            $this->audit_log(
                "FLAT-DOCUMENT-ROOT | Refreshed symlink: {$target} (was -> {$current_link_target})",
            );
            if (!LocalLink::create_symlink($link_value, $target)) {
                throw new RuntimeException(
                    "Failed to create symlink: {$target} -> {$link_value}",
                );
            }
            $refreshed++;
            return;
        }

        // A Windows account that may not create symlinks gets a copy in place
        // of a file symlink. An identical copy is already in place; a copy
        // that differs may hold a local edit, so it conflicts like any file.
        // --force replaces every file, so an account that may create symlinks
        // turns copied core back into links.
        if (!$force && LocalLink::has_value($target, $link_value)) {
            ++$refreshed;
            return;
        }

        // If something exists at the target path that is not a symlink,
        // this is a conflict.
        if (file_exists($target)) {
            if (!$force) {
                throw new RuntimeException(
                    "Cannot create symlink at {$target}: a non-symlink " .
                        (is_dir($target) ? "directory" : "file") .
                        " already exists. Use --force to remove it and replace with a symlink.",
                );
            }

            $type = is_dir($target) ? "directory" : "file";
            $this->audit_log(
                "FLAT-DOCUMENT-ROOT FORCE | Removing conflicting {$type}: {$target}",
                true,
            );

            Utils::remove_without_following_links($target);
            $forced++;
        }

        // Create the symlink
        if (!LocalLink::create_symlink($link_value, $target)) {
            throw new RuntimeException(
                "Failed to create symlink: {$target} -> {$link_value}",
            );
        }
        if (is_file($target) && !is_link($target)) {
            $this->audit_log(
                "FLAT-DOCUMENT-ROOT | Copied {$abs_source} to {$target}: this Windows account cannot create symlinks",
            );
        } else {
            $this->audit_log(
                "FLAT-DOCUMENT-ROOT | Created symlink: {$target} -> {$link_value}",
            );
        }
        $created++;
    }

    /**
     * Whether a top-level ABSPATH entry is WordPress core.
     *
     * --include=:wp-core: pulls these entries and leaves the other ABSPATH
     * entries alone. With --core-files=copy, core entries are copied into the flattened
     * site and every other entry stays linked. The hosting platform decides
     * which core version a site runs, so local edits to core never need to
     * reach the filesystem root. Site files that share ABSPATH with core on
     * standard hosts (.htaccess, robots.txt, wp-config.php, wp-content) must
     * stay linked so their edits do.
     *
     * The names are listed rather than matched by pattern: sites put their
     * own wp-*.php files next to core, such as a wp-salt.php that
     * wp-config.php requires.
     */
    private static function is_wp_core_entry(string $entry): bool
    {
        return in_array($entry, self::WP_CORE_ROOT_ENTRIES, true);
    }

    /**
     * Bring $target in line with the core entry at $source.
     *
     * Like the WordPress core updater, this overwrites in place, so an
     * interrupted run can leave core versions mixed. The next run repairs
     * that, because every run compares all of core with the pulled tree.
     *
     * wp-includes/version.php is left out and added to $deferred_files, for
     * the caller to copy once the rest of core is in place. Until then the
     * target reports its previous version, so a caller that compares
     * versions to decide whether core needs copying never mistakes a
     * partial copy for a complete one.
     *
     * @param array<string, string> $deferred_files Target paths keyed by source path.
     */
    private function flatten_place_copy(string $source, string $target, int &$copied, array &$deferred_files): void
    {
        $version_file = null;
        if (basename($target) === "wp-includes") {
            $version_file = wp_join_unix_paths($target, "version.php");
            $deferred_files[wp_join_unix_paths($source, "version.php")] = $version_file;
        }
        $this->flatten_copy_core_tree($source, $target, $version_file);
        $this->audit_log("FLAT-DOCUMENT-ROOT | Copied core entry: {$target}");
        ++$copied;
    }

    /**
     * Recursively copy a core file or directory over $destination.
     *
     * Files with the source's size and mtime are skipped, so a run with
     * unchanged core writes nothing. Anything in a copied directory that
     * the source does not have is removed.
     *
     * WordPress core contains no symlinks. Following one could copy files
     * from outside core or loop on a cycle, so a symlink stops the copy.
     *
     * $skipped_destination, if set, is neither copied nor removed.
     */
    private function flatten_copy_core_tree(
        string $source,
        string $destination,
        ?string $skipped_destination = null
    ): void {
        if ($destination === $skipped_destination) {
            return;
        }
        if (LocalLink::is_link($source)) {
            throw new RuntimeException(
                "Cannot copy core: found a symlink inside WordPress core at {$source}",
            );
        }

        // copy() writes through a symlink, which would change the pulled
        // tree when the link comes from an earlier --core-files=link run.
        $source_is_directory = is_dir($source);
        if (LocalLink::is_link($destination)
            || (file_exists($destination) && is_dir($destination) !== $source_is_directory)
        ) {
            Utils::remove_without_following_links($destination);
        }

        if (!$source_is_directory) {
            if (is_file($destination)
                && filesize($destination) === filesize($source)
                && filemtime($destination) === filemtime($source)
            ) {
                return;
            }
            // The mtime is set last, so a file cut short by an interrupted
            // copy never matches the source on the next run.
            if (!copy($source, $destination) || !touch($destination, filemtime($source))) {
                throw new RuntimeException(
                    "Failed to copy core file: {$source} to {$destination}",
                );
            }
            return;
        }

        if (!is_dir($destination) && !mkdir($destination, 0755)) {
            throw new RuntimeException(
                "Failed to create core directory copy: {$destination}",
            );
        }
        $source_entries = @scandir($source);
        $destination_entries = @scandir($destination);
        if ($source_entries === false || $destination_entries === false) {
            throw new RuntimeException("Failed to scan core directories: {$source}, {$destination}");
        }
        // Remove first. On a case-insensitive filesystem, copying Foo.php
        // writes into an existing foo.php, which would then look stale.
        foreach (array_diff($destination_entries, $source_entries) as $entry) {
            Utils::remove_without_following_links(wp_join_unix_paths($destination, $entry));
        }
        foreach (array_diff($source_entries, [".", ".."]) as $entry) {
            $this->flatten_copy_core_tree(
                wp_join_unix_paths($source, $entry),
                wp_join_unix_paths($destination, $entry),
                $skipped_destination,
            );
        }
    }

    /**
     * Ensure a path is a real directory (not a symlink).
     * If it's a symlink, remove it (or error without --force).
     * If it doesn't exist, create it.
     */
    private function flatten_ensure_real_directory(
        string $path,
        bool $force,
        int &$forced
    ): void {
        if (LocalLink::is_link($path)) {
            if (!$force) {
                throw new RuntimeException(
                    "Cannot create real directory at {$path}: a symlink already " .
                        "exists. Use --force to remove it.",
                );
            }
            $this->audit_log(
                "FLAT-DOCUMENT-ROOT FORCE | Replacing symlink with real directory: {$path}",
                true,
            );
            Utils::remove_without_following_links($path);
            $forced++;
        }

        if (!is_dir($path)) {
            if (!mkdir($path, 0755, true)) {
                throw new RuntimeException(
                    "Failed to create directory: {$path}",
                );
            }
            $this->audit_log(
                "FLAT-DOCUMENT-ROOT | Created directory: {$path}",
            );
        }
    }

    // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI errors are never HTML.
    /**
     * Stages a complete local database, or explicitly commits/cleans a staged push.
     *
     * @param array<string,mixed> $options Parsed db-push command options.
     */
    public function run_db_push(array $options): void
    {
        require_once __DIR__ . '/lib/database-push/class-database-push-processor.php';
        if (strpos($this->remote_reprint_api_url, 'SECRET_KEY=') !== false
            || parse_url($this->remote_reprint_api_url, PHP_URL_USER) !== null
            || parse_url($this->remote_reprint_api_url, PHP_URL_PASS) !== null) {
            throw new InvalidArgumentException('db-push takes its credential from --secret or --private-key-path, never from the URL.');
        }
        if (count(array_filter([$options['commit'] ?? null, $options['cleanup'] ?? null, $options['abort'] ?? null])) > 1) {
            throw new InvalidArgumentException('db-push accepts only one of --commit, --cleanup, or --abort.');
        }
        if (array_key_exists('commit', $options) && !preg_match('/^[a-f0-9]{64}$/D', $options['commit'])) {
            throw new InvalidArgumentException('db-push --commit requires the 64-character review token from staging.');
        }
        if (array_key_exists('source_dsn', $options) && $options['source_dsn'] === '') {
            throw new InvalidArgumentException('db-push --source-dsn must not be empty.');
        }
        $json_flags = JSON_UNESCAPED_SLASHES | ( $this->progress_output_mode === 'jsonl' ? 0 : JSON_PRETTY_PRINT );
        $state_dir = dirname($this->pull_state_directory) . '/push/database';
        $saved = is_file($state_dir . '/state.json') ? json_decode(file_get_contents($state_dir . '/state.json'), true) : [];
        $transport = new MultipartPushStreamClient([
            'remote_reprint_api_url' => $this->remote_reprint_api_url,
            'allow_http' => $options['allow_http'] ?? false,
            'insecure' => $this->insecure,
            'envelope_signer' => self::build_envelope_signer(
                $options,
                $this->remote_reprint_api_url,
                $this->state_dir,
                $this->remote_state_directory
            ),
            'request_context_headers' => $this->request_context_headers,
            'request_sizer' => new PushRequestSizer([], $saved['request_sizer'] ?? []),
        ]);
        try {
            if (!empty($options['commit']) || !empty($options['cleanup']) || !empty($options['abort'])) {
                if (empty($saved['push_session_id'])) {
                    throw new RuntimeException('Stage a database with db-push before committing or cleaning it.');
                }
                $parameters = ['push_session_id' => $saved['push_session_id']];
                $endpoint = !empty($options['abort']) ? 'push_db_discard' : 'push_db_cleanup';
                if (!empty($options['commit'])) {
                    if (empty($options['writers_stopped'])) {
                        throw new InvalidArgumentException('Before --commit, stop and drain web requests, cron, queues, and other writers; then pass --writers-stopped.');
                    }
                    $parameters['review'] = $options['commit'];
                    $parameters['writers_stopped'] = 'yes';
                    $endpoint = 'push_db_commit';
                }
                do {
                    $result = $transport->send_push_request('POST', $endpoint, $parameters, ['accepted']);
                    if ($result['status'] !== 'complete') {
                        throw new RuntimeException($result['detail'] ?? 'Database push control request failed.');
                    }
                    $response = $result['response'];
                } while ($endpoint !== 'push_db_commit' && !in_array($response['phase'], ['complete', 'discarded'], true));
                echo json_encode($response, $json_flags) . "\n";
                return;
            }
            $source = [
                'dsn' => $options['source_dsn'] ?? '',
                'user' => $options['source_user'] ?? '',
                'pass' => $options['source_pass'] ?? '',
            ];
            if ($source['dsn'] === '') {
                $target = $this->get_local_site_database_target();
                if (!in_array($target['engine'], ['mysql', 'sqlite'], true)) {
                    throw new InvalidArgumentException('db-push requires a recorded local database or --source-dsn.');
                }
                if ($target['engine'] === 'sqlite') {
                    $source['dsn'] = 'mysql-on-sqlite:path=' . $this->escape_pdo_dsn_value($target['sqlite_path']) . ';dbname=' . $this->escape_pdo_dsn_value($target['db']);
                } else {
                    $source = [
                        'dsn' => 'mysql:host=' . $target['host'] . ';port=' . $target['port'] . ';dbname=' . $target['db'] . ';charset=utf8mb4',
                        'user' => $target['user'],
                        'pass' => $target['pass'],
                    ];
                }
            }
            $url_mapping = [];
            foreach ($options['rewrite_url'] ?? [] as [$local_url, $hosted_url]) {
                $url_mapping[$local_url] = $hosted_url;
            }
            $factory = is_file($state_dir . '/state.json') ? 'resume' : 'start';
            $processor = DatabasePushProcessor::$factory($transport, $state_dir, $source, $options['table_prefix'] ?? 'wp_', $url_mapping, $options['include_table'] ?? []);
            try {
                // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedWhile -- The processor performs the work; the command owns the whole-operation loop.
                while ($processor->next_step()) {
                    // The command owns the whole-operation loop. Each processor
                    // step prepares one record, sends one chunk, or changes phase.
                }
                echo json_encode($processor->get_status(), $json_flags) . "\n";
            } finally {
                $processor->close();
            }
        } finally {
            $transport->close();
        }
    }

    /** Rewrite URL-bearing values in an existing database one record at a time. */
    public function run_db_rewrite_urls(array $options): void
    {
        $this->resolve_new_site_url_option($options);
        $url_mapping = [];
        if (!empty($options['rewrite_url'])) {
            foreach ($options['rewrite_url'] as [$source_url, $target_url]) {
                $url_mapping[$source_url] = $target_url;
            }
        }

        $active_command = $this->get_state()->active_resumable_command;
        if (
            $active_command->command_name !== null
            && $active_command->command_name !== 'db-rewrite-urls'
            && $active_command->completion_state !== 'complete'
        ) {
            throw new RuntimeException(
                "Finish or abort the incomplete {$active_command->command_name} command "
                . 'before running db-rewrite-urls.'
            );
        }
        $current_status = $active_command->command_name === 'db-rewrite-urls'
            ? $active_command->completion_state
            : null;
        if ($current_status === 'complete') {
            throw new RuntimeException(
                'db-rewrite-urls already completed. Use --abort to start another lifecycle.'
            );
        }

        $rewrite_state = $this->get_state()->database_url_rewrite;
        $is_resume = in_array($current_status, ['in_progress', 'partial'], true);

        $local_site_database_target = $this->get_local_site_database_target();
        $recorded_target = $is_resume ? ( $rewrite_state->target ?? [] ) : $local_site_database_target;
        if ($is_resume && ($recorded_target['engine'] ?? null) === 'mysql') {
            $local_site_database_identity = $local_site_database_target;
            unset($local_site_database_identity['pass']);
            if ($local_site_database_identity === $recorded_target) {
                $recorded_target['pass'] = $local_site_database_target['pass'];
            }
        }

        if ($is_resume) {
            if ($url_mapping === []) {
                $url_mapping = $rewrite_state->rewrite_url ?? [];
            } elseif ($url_mapping !== $rewrite_state->rewrite_url) {
                throw new RuntimeException(
                    'Cannot change --rewrite-url while db-rewrite-urls is incomplete. '
                    . 'Finish it or use --abort.'
                );
            }
        } elseif ($url_mapping === []) {
            throw new InvalidArgumentException(
                'db-rewrite-urls requires --rewrite-url FROM TO or --new-site-url=URL.'
            );
        }
        if ($url_mapping === []) {
            throw new RuntimeException(
                'The saved db-rewrite-urls lifecycle has no URL mapping. Use --abort.'
            );
        }

        $target = $this->resolve_database_target(
            $options,
            $recorded_target,
            'mysql',
            'db-rewrite-urls'
        );
        if ($target['engine'] === 'sqlite') {
            $target_path = $target['sqlite_path'];
            $resolved_target_path = is_string($target_path) ? realpath($target_path) : false;
            if ($resolved_target_path === false || !is_file($resolved_target_path)) {
                throw new InvalidArgumentException(
                    'db-rewrite-urls requires an existing live SQLite database: '
                    . (string) $target_path
                );
            }
            $target['sqlite_path'] = $resolved_target_path;
        }

        $target_identity = $target;
        unset($target_identity['pass']);

        if ($is_resume) {
            if ($target_identity !== $rewrite_state->target) {
                throw new RuntimeException(
                    'Cannot change the target database while db-rewrite-urls is incomplete. '
                    . 'Reconnect to the original database or use --abort.'
                );
            }
        }

        [$database, $connection_label] = $this->create_target_database_connection($target, false);

        $active_command->completion_state = 'in_progress';
        if (!$is_resume) {
            $rewrite_state = new DatabaseUrlRewriteCommandState();
            $rewrite_state->rewrite_url = $url_mapping;
            $rewrite_state->target = $target_identity;
            $this->get_state()->database_url_rewrite = $rewrite_state;
            $active_command->command_name = 'db-rewrite-urls';
            $active_command->current_stage = 'database-records';
            $this->save_state();
        }

        $statement_rewriter = new SqlStatementRewriter(
            new StructuredDataUrlRewriter($url_mapping),
            $this->get_state()->get('preflight.database.wp.table_prefix'),
        );

        $cursor = null;
        if ($rewrite_state->cursor !== null) {
            $cursor = json_decode($rewrite_state->cursor, true);
            if (!is_array($cursor)) {
                throw new RuntimeException(
                    'The saved db-rewrite-urls record cursor is invalid. Use --abort.'
                );
            }
        }
        $processor = new DatabaseUrlRewriteProcessor(
            $database,
            $statement_rewriter,
            $cursor
        );

        $lifecycle_event = $is_resume ? 'resuming' : 'starting';
        $this->audit_log(
            strtoupper($lifecycle_event) . " db-rewrite-urls | {$connection_label}",
            true
        );
        $this->output_progress([
            'type' => 'lifecycle',
            'event' => $lifecycle_event,
            'command' => 'db-rewrite-urls',
            'records_processed' => $rewrite_state->records_processed,
            'records_changed' => $rewrite_state->records_changed,
            'message' => ucfirst($lifecycle_event) . ' db-rewrite-urls',
            'progress' => $this->database_rewrite_progress_details(
                $rewrite_state->records_processed
            ),
        ], true);

        while (true) {
            if (function_exists('pcntl_signal_dispatch')) {
                pcntl_signal_dispatch();
            }
            if ($this->shutdown_requested) {
                break;
            }

            $has_more_steps = $processor->next_step();
            $progress = $processor->get_progress();
            $encoded_cursor = json_encode($processor->get_cursor());
            if ($encoded_cursor === false) {
                throw new RuntimeException(
                    'Failed to encode the db-rewrite-urls record cursor: '
                    . json_last_error_msg()
                );
            }

            $rewrite_state->cursor = $encoded_cursor;
            $rewrite_state->records_processed = $progress['records_processed'];
            $rewrite_state->records_changed = $progress['records_changed'];
            $rewrite_state->tables_started = $progress['tables_started'];
            $rewrite_state->current_table = $progress['current_table'];
            $this->save_state();

            if ($progress['skipped_table'] !== null) {
                $skip_message = sprintf(
                    'Skipping %s because it has no primary key.',
                    $progress['skipped_table']
                );
                $this->audit_log($skip_message, false);
                $this->output_progress([
                    'type' => 'warning',
                    'phase' => 'database-records',
                    'reason' => 'missing_primary_key',
                    'table' => $progress['skipped_table'],
                    'message' => $skip_message,
                ], true);
                $this->progress->clear_progress_line();
                $this->progress->show_lifecycle_line(TerminalProgress::escape_text($skip_message) . "\n");
            }

            $message = sprintf(
                '%s records checked, %s changed',
                number_format($rewrite_state->records_processed),
                number_format($rewrite_state->records_changed)
            );
            $this->output_progress([
                'phase' => 'database-records',
                'records_processed' => $rewrite_state->records_processed,
                'records_changed' => $rewrite_state->records_changed,
                'tables_started' => $rewrite_state->tables_started,
                'current_table' => $rewrite_state->current_table,
                'message' => $message,
                'progress' => $this->database_rewrite_progress_details(
                    $rewrite_state->records_processed
                ),
            ]);
            $this->progress->show_progress_line($message);

            if (!$has_more_steps) {
                break;
            }
        }

        if ($this->shutdown_requested) {
            $active_command->completion_state = 'partial';
            $status = 'partial';
        } else {
            $active_command->completion_state = 'complete';
            $status = 'complete';
        }
        $this->save_state();

        $message = sprintf(
            'db-rewrite-urls %s (%d records checked, %d changed)',
            $status,
            $rewrite_state->records_processed,
            $rewrite_state->records_changed
        );
        $this->audit_log($message, true);
        $this->output_progress([
            'status' => $status,
            'phase' => 'database-records',
            'records_processed' => $rewrite_state->records_processed,
            'records_changed' => $rewrite_state->records_changed,
            'tables_started' => $rewrite_state->tables_started,
            'current_table' => $rewrite_state->current_table,
            'message' => $message,
            'progress' => $this->database_rewrite_progress_details(
                $rewrite_state->records_processed
            ),
        ], true);
        $this->progress->clear_progress_line();
        $this->progress->show_lifecycle_line($message . "\n");
        $database->close();
    }

    /** Returns progress-screen counters for database record rewriting. */
    private function database_rewrite_progress_details(
        int $records_processed
    ): array {
        $progress = ProgressReporter::EMPTY_DETAILS;
        $progress['items'] = [
            'unit' => 'records',
            'done' => $records_processed,
            'total' => null,
        ];
        return $progress;
    }
    // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

    /**
     * Check any saved preflight report, then expand --new-site-url mappings.
     *
     * A selected network site uses its reported home and asset bases, with its
     * home first so relative HTML links resolve against the selected site.
     * Single-site exports append HTTP and HTTPS mappings for the API origin
     * and use the new URL verbatim.
     *
     * @param array $options {
     *     CLI options, updated in place; unrelated keys are left alone.
     *     @type string  $new_site_url Optional destination URL.
     *     @type array[] $rewrite_url  Optional [source URL, target URL] pairs.
     * }
     */
    private function resolve_new_site_url_option(array &$options): void
    {
        // Local SQL commands also support offline files without preflight.
        // If a report exists, reject its saved error before using source data,
        // even when the caller supplies --rewrite-url instead of --new-site-url.
        if ($this->get_state()->preflight_record() !== null) {
            $this->require_preflight();
        }
        if (!array_key_exists('new_site_url', $options)) {
            return;
        }

        $selection = $this->get_state()->preflight_record()['data']['database']['wp']['multisite']['selection'] ?? null;
        if (is_array($selection)) {
            $options['new_site_url'] = $this->parse_multisite_target_url($options['new_site_url'], '--new-site-url');
            $target = new MultisiteTarget(
                $selection,
                $options['new_site_url']
            );
            // The first source base resolves relative HTML links. Keep the
            // selected home first: an extra CDN rule must not make about/page
            // relative to that CDN. Generated rules still win duplicate keys.
            $mapping = $target->get_url_mapping() + array_column($options['rewrite_url'] ?? [], 1, 0);
            $options['rewrite_url'] = [];
            foreach ($mapping as $source_url => $target_url) {
                $options['rewrite_url'][] = [$source_url, $target_url];
            }
            return;
        }

        $parsed_url = parse_url($this->remote_reprint_api_url);
        if (!$parsed_url || !isset($parsed_url['scheme'], $parsed_url['host'])) {
            if ($this->remote_reprint_api_url === '') {
                throw new InvalidArgumentException(
                    '--new-site-url requires a positional remote Reprint API URL. '
                    . 'Use --rewrite-url FROM TO when no remote URL is available.'
                );
            }
            throw new InvalidArgumentException(
                "--new-site-url requires a valid export URL to derive the remote site origin.",
            );
        }

        $host_with_port = $parsed_url['host'];
        if (!empty($parsed_url['port'])) {
            $host_with_port .= ':' . $parsed_url['port'];
        }

        if (!isset($options["rewrite_url"])) {
            $options["rewrite_url"] = [];
        }

        // Rewrite both http:// and https:// variants of the old origin
        // to the new URL verbatim, so we catch references stored with
        // either scheme in the database.
        $new_url = $options["new_site_url"];
        $options["rewrite_url"][] = ['https://' . $host_with_port, $new_url];
        $options["rewrite_url"][] = ['http://' . $host_with_port, $new_url];
    }

    /**
     * Parse a user-supplied destination before building mappings or saving apply
     * choices. Use the same toolkit parser as structured URL rewriting: 127.1,
     * 2130706433 and 0x7f000001 all name 127.0.0.1, and IDNs become ASCII hosts.
     *
     * @param mixed  $value Raw command-option value.
     * @param string $option CLI option to name in an error.
     * @return string HTTP(S) origin used by both WordPress and the URL mappings.
     */
    private function parse_multisite_target_url($value, string $option): string
    {
        $url = is_string($value) ? WPURL::parse($value) : false;
        if (!$url || !in_array($url->protocol, ['http:', 'https:'], true)
            || $url->username !== '' || $url->password !== '' || $url->pathname !== '/'
            || strpbrk($url->href, '?#') !== false || $url->port === '0') {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI option error, not HTML.
            throw new InvalidArgumentException($option . ' requires an HTTP(S) origin without credentials, a path, query or fragment, and a port from 1 to 65535; received ' . json_encode($value) . '.');
        }
        return $url->origin;
    }

    private function escape_pdo_dsn_value(string $value): string
    {
        return str_replace(';', ';;', $value);
    }

    private function create_sqlite_target_pdo(string $target_path, string $target_db): PDO
    {
        if (!extension_loaded("pdo_sqlite")) {
            throw new RuntimeException(
                "SQLite target support requires the pdo_sqlite extension.",
            );
        }

        // The bundled loader require_onces a fixed set of class files
        // relative to its own dirname. When the host already loaded a
        // different copy of those same classes (notably WordPress
        // Playground's auto_prepend), each class declaration would throw
        // a fatal "name already in use". Skip the loader entirely when the
        // host's copy is already in memory — both trees expose the same
        // public class names, so the existing instance is fine.
        $driver_loader = resolve_sqlite_integration_path("/packages/mysql-on-sqlite/src/load.php");
        if (
            class_exists("WP_MySQL_On_SQLite", false) &&
            class_exists("WP_Parser_Grammar", false)
        ) {
            $driver_loader = null;
        }

        if ($target_path !== ':memory:') {
            $target_dir = dirname($target_path);
            if ($target_dir !== '' && $target_dir !== '.' && !is_dir($target_dir)) {
                if (!mkdir($target_dir, 0777, true) && !is_dir($target_dir)) {
                    throw new RuntimeException(
                        "Cannot create SQLite directory: {$target_dir}",
                    );
                }
            }
        }

        if ($driver_loader !== null) { require_once $driver_loader; }

        $dsn = sprintf(
            "mysql-on-sqlite:path=%s;dbname=%s",
            $this->escape_pdo_dsn_value($target_path),
            $this->escape_pdo_dsn_value($target_db),
        );

        try {
            $pdo = new WP_MySQL_On_SQLite($dsn, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
        } catch (PDOException $e) {
            throw new RuntimeException(
                "Cannot connect to target SQLite database: " . $e->getMessage(),
                0,
                $e,
            );
        }

        // SQL dumps from MySQLDumpProducer encode every value as
        // FROM_BASE64('...'), and deactivate_host_plugins() reuses the same
        // encoding for its UPDATE — so the SQLite connection needs both.
        $sqlite_pdo = $pdo->get_connection()->get_pdo();
        register_sqlite_function($sqlite_pdo, 'FROM_BASE64', function ($data) {
            if ($data === null) {
                return null;
            }
            return base64_decode($data);
        });
        register_sqlite_function($sqlite_pdo, 'TO_BASE64', function ($data) {
            if ($data === null) {
                return null;
            }
            return base64_encode($data);
        });

        return $pdo;
    }

    /**
     * @param array $target {
     *     Resolved database target.
     *
     *     @type string      $engine      mysql or sqlite.
     *     @type string      $db          MySQL database or SQLite logical database name.
     *     @type string|null $sqlite_path SQLite database path.
     *     @type string      $host        MySQL host.
     *     @type int         $port        MySQL port.
     *     @type string      $user        MySQL user.
     *     @type string      $pass        MySQL password.
     * }
     * @param bool        $save_runtime_target Whether to save the target for apply-runtime.
     * @param string|null $import_command      Command which needs the target import lock and cursor table.
     * @return array {
     *     Target database connection details.
     *
     *     @type DatabaseConnection $0 Target database connection.
     *     @type string             $1 Human-readable connection label.
     * }
     */
    private function create_target_database_connection(
        array $target,
        bool $save_runtime_target = true,
        ?string $import_command = null
    ): array
    {
        $target_engine = $target["engine"];

        if ($target_engine === "sqlite") {
            $target_path = $target["sqlite_path"];
            $target_db = $target["db"];

            if (!$target_path) {
                $content_dir = $this->clean_preflight_path(
                    $this->get_state()->get(
                        'preflight.database.wp.paths_urls.content_dir'
                    ),
                );
                if ($content_dir === null) {
                    throw new InvalidArgumentException(
                        "--target-sqlite-path option is required but was missing.",
                    );
                }
                $target_path = $this->path_mapper()->remote_path_to_local_path(
                    wp_join_unix_paths($content_dir, 'database', '.ht.sqlite')
                );
                $this->audit_log(
                    "DB-APPLY | defaulting SQLite path to: {$target_path}"
                );
                $this->progress->show_lifecycle_line("SQLite path: " . TerminalProgress::escape_text($target_path) . "\n");
            }

            if ($save_runtime_target) {
                // Persist target database configuration for apply-runtime.
                $this->get_state()->apply->target_engine = "sqlite";
                $this->get_state()->apply->target_db = $target_db;
                $this->get_state()->apply->target_sqlite_path = $target_path;
            }

            /** @var WP_MySQL_On_SQLite $pdo */
            $pdo = $this->create_sqlite_target_pdo($target_path, $target_db);
            $sqlite_pdo = $pdo->get_connection()->get_pdo();
            if ($import_command === 'db-apply') {
                // These are connection-local db-apply hints. The driver already sets
                // the journal and synchronous modes (WAL and NORMAL since SQLite
                // Database Integration 3.0). Leave those and locking alone because
                // they alter durability or observable database state.
                $sqlite_pdo->exec('PRAGMA temp_store = MEMORY');
                $sqlite_pdo->exec('PRAGMA cache_size = -32768');
                $this->audit_log(
                    'SQLite db-apply PRAGMAs | temp_store=MEMORY | cache_size=32768 KiB',
                    false,
                );
            }
            $database = new PdoDatabaseConnection($pdo, $sqlite_pdo);
            if ($import_command !== null) {
                $database->lock_sqlite_database();
                $this->create_database_import_position_table($database);
            }

            return [
                $database,
                sprintf(
                    "engine=sqlite path=%s db=%s",
                    $target_path,
                    $target_db,
                ),
            ];
        }

        $target_host = $target["host"];
        $target_port = $target["port"];
        $target_user = $target["user"];
        $target_pass = $target["pass"];
        $target_db = $target["db"];

        if ($save_runtime_target) {
            // Persist target database configuration for apply-runtime.
            $this->get_state()->apply->target_engine = "mysql";
            $this->get_state()->apply->target_db = $target_db;
            $this->get_state()->apply->target_host = $target_host;
            $this->get_state()->apply->target_port = $target_port;
            $this->get_state()->apply->target_user = $target_user;
            $this->get_state()->apply->target_pass = $target_pass;
        }

        $mysql_host = $target_host;
        $mysql_socket = null;
        $port_or_socket = null;
        // WordPress also permits DB_HOST as host:port or host:/socket. An
        // explicit direct-output --mysql-port still wins over host:port.
        // Split only known suffixes; other colons belong to a bare IPv6 address.
        if (preg_match('/^\[([^\]]+)\](?::(\d+|\/.*))?$/D', $mysql_host, $matches)) {
            $mysql_host = $matches[1];
            $port_or_socket = $matches[2] ?? null;
        } elseif (preg_match('/^([^:]+):(\d+|\/.*)$/D', $mysql_host, $matches)) {
            $mysql_host = $matches[1];
            $port_or_socket = $matches[2];
        }
        if ($port_or_socket !== null) {
            if (isset($port_or_socket[0]) && $port_or_socket[0] === '/') {
                $mysql_socket = $port_or_socket;
            } elseif (!empty($target['use_host_port'])) {
                $target_port = (int) $port_or_socket;
            }
        }

        $mysqli = new mysqli(
            $mysql_host,
            $target_user,
            $target_pass,
            $target_db,
            $target_port,
            $mysql_socket,
        );
        if ($mysqli->connect_error) {
            throw new RuntimeException(
                'Cannot connect to target MySQL database: ' . $mysqli->connect_error,
            );
        }
        if (!$mysqli->set_charset('utf8mb4')) {
            throw new RuntimeException(
                'Cannot use utf8mb4 for the target MySQL database: ' . $mysqli->error,
            );
        }

        $database = new MysqliDatabaseConnection($mysqli);
        if ($import_command !== null) {
            $this->lock_database_import_target($database, $target_db, $import_command);
            $this->create_database_import_position_table($database);
        }

        return [
            $database,
            sprintf(
                "engine=mysql host=%s port=%d db=%s user=%s",
                $target_host,
                $target_port,
                $target_db,
                $target_user,
            ),
        ];
    }

    // =========================================================================
    // db-apply: Apply SQL dump to a target MySQL database with URL rewriting
    // =========================================================================

    /**
     * Command: db-apply
     *
     * Reads db.sql, optionally rewrites URLs, and executes statements against
     * a target database. MySQL and SQLite both save the next SQL group inside
     * the target database before the group is considered complete.
     *
     */
    public function run_db_apply(array $options): void
    {
        $sql_file = wp_join_unix_paths($this->state_dir, "db.sql");
        $session_setup_file = wp_join_unix_paths(
            $this->state_dir,
            "db-session-setup.sql",
        );
        if (!file_exists($sql_file)) {
            throw new RuntimeException(
                "db.sql not found in {$this->state_dir}. Run db-pull first.",
            );
        }

        // If --new-site-url is provided, derive the source origin from the
        // export URL and add an implicit --rewrite-url mapping.
        $this->resolve_new_site_url_option($options);

        // Parse URL mapping
        $url_mapping = [];
        if (!empty($options["rewrite_url"])) {
            foreach ($options["rewrite_url"] as [$source_url, $target_url]) {
                $url_mapping[$source_url] = $target_url;
            }
        }

        // Check state for resume
        $state_command = $this->get_state()->active_resumable_command->command_name ?? null;
        $current_status = $state_command === "db-apply" ? ($this->get_state()->active_resumable_command->completion_state ?? null) : null;

        if ($current_status === "complete") {
            throw new RuntimeException(
                "db-apply already completed. Use --abort flag to re-run.",
            );
        }

        $current_stage = $this->get_state()->active_resumable_command->current_stage;
        $has_unfinished_apply = in_array(
            $current_status,
            ["in_progress", "partial"],
            true,
        );
        if (
            $has_unfinished_apply
            && !in_array(
                $current_stage,
                ["database-start", "sql", "database-cleanup"],
                true,
            )
        ) {
            throw new RuntimeException(
                "Cannot continue db-apply because its saved stage is not supported by this " .
                "Reprint version. Run db-apply --abort to start again.",
            );
        }

        $target = $this->resolve_database_target(
            $options,
            $this->get_local_site_database_target(),
            'mysql',
            'db-apply'
        );

        $apply_state = $this->get_state()->apply;
        $is_resume = $has_unfinished_apply
            && in_array($current_stage, ["sql", "database-cleanup"], true);

        // A resumed apply keeps its URL replacements when the CLI omits them.
        // A fresh apply must not inherit replacements from an older lifecycle.
        if ($is_resume && empty($url_mapping) && !empty($apply_state->rewrite_url)) {
            $url_mapping = $apply_state->rewrite_url;
        }

        $selection = $this->get_state()->preflight_record()['data']['database']['wp']['multisite']['selection'] ?? null;
        $site_admin = $options['site_admin'] ?? ( $has_unfinished_apply ? $apply_state->site_admin : null );
        if (is_array($selection)) {
            if ($site_admin !== null && (!is_string($site_admin) || $site_admin === '')) {
                throw new InvalidArgumentException('--site-admin must name an imported user; received ' . json_encode($site_admin) . '.');
            }
            $home_url = rtrim($selection['home_url'], '/');
            $url_mapping[$home_url] = $this->parse_multisite_target_url($url_mapping[$home_url] ?? '', '--rewrite-url');
            if ($is_resume && $site_admin !== $apply_state->site_admin) {
                throw new InvalidArgumentException('Cannot change --site-admin while resuming db-apply.');
            }
            if ($is_resume) {
                // A resume in another database would run the selected-site
                // cleanup against tables this apply never imported.
                $target_fields = $target['engine'] === 'sqlite'
                    ? ['engine', 'db', 'sqlite_path'] : ['engine', 'host', 'port', 'db'];
                foreach ($target_fields as $field) {
                    if ($target[$field] !== $apply_state->{'target_' . $field}) {
                        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI option values, not HTML.
                        throw new InvalidArgumentException('Cannot change --target-' . str_replace('_', '-', $field) . ' while resuming a selected multisite apply; requested ' . $target[$field] . '.');
                    }
                }
                if ($url_mapping !== $apply_state->rewrite_url) {
                    throw new InvalidArgumentException('Cannot change URL replacements while resuming a selected multisite apply.');
                }
            }
        }

        if ($is_resume) {
            $this->get_state()->active_resumable_command->completion_state = "in_progress";
            $resume_message = "Resuming db-apply from the position saved in the target database";
            $this->audit_log(
                "RESUME db-apply | position stored in target database",
                true,
            );
            $this->progress->show_lifecycle_line($resume_message . "\n");
            $resume_progress = [
                "type" => "lifecycle",
                "event" => "resuming",
                "command" => "db-apply",
                "message" => $resume_message,
            ];
            $this->output_progress($resume_progress, true);
        } else {
            $this->get_state()->active_resumable_command->command_name = "db-apply";
            $this->get_state()->active_resumable_command->completion_state = "in_progress";
            $this->get_state()->active_resumable_command->current_stage = "database-start";
            $this->get_state()->active_resumable_command->remote_cursor = null;
            $this->get_state()->apply = new DatabaseApplyCommandState();
            $this->get_state()->apply->remote_paths_removed_from_local_site = $apply_state->remote_paths_removed_from_local_site;
            $this->get_state()->apply->site_admin = $site_admin;
            $this->get_state()->apply->nested_site_paths_file = $this->get_state()->preflight_record()['nested_site_paths_file'] ?? null;
            if (!empty($url_mapping)) {
                $this->get_state()->apply->rewrite_url = $url_mapping;
            }
            if ($target["engine"] === "mysql") {
                $this->get_state()->apply->target_engine = "mysql";
                $this->get_state()->apply->target_db = $target["db"];
                $this->get_state()->apply->target_host = $target["host"];
                $this->get_state()->apply->target_port = $target["port"];
                $this->get_state()->apply->target_user = $target["user"];
                $this->get_state()->apply->target_pass = $target["pass"];
            } else {
                $this->get_state()->apply->target_engine = "sqlite";
                $this->get_state()->apply->target_db = $target["db"];
                $this->get_state()->apply->target_sqlite_path = $target["sqlite_path"];
            }
            $this->save_state();

            $this->audit_log("START db-apply", true);
            $this->progress->show_lifecycle_line("Starting db-apply\n");
            $this->output_progress([
                "type" => "lifecycle",
                "event" => "starting",
                "command" => "db-apply",
                "message" => "Starting db-apply",
            ], true);
        }

        // Set up SQL statement rewriter if we have URL mappings
        $stmt_rewriter = null;
        if (!empty($url_mapping)) {
            $table_prefix = $this->get_state()->get('preflight.database.wp.table_prefix');
            $stmt_rewriter = new SqlStatementRewriter(
                new StructuredDataUrlRewriter(
                    $url_mapping,
                    // A domain-based network can have no child paths. Select the
                    // multisite parser from preflight, not from the list's size.
                    is_array($selection) ? $this->load_multisite_nested_site_paths() : null
                ),
                $table_prefix,
            );
            $this->audit_log(
                sprintf(
                    "URL MAPPING | %d mapping(s): %s",
                    count($url_mapping),
                    implode(", ", array_map(
                        fn($from, $to) => "{$from} => {$to}",
                        array_keys($url_mapping),
                        array_values($url_mapping),
                    )),
                ),
                false,
            );
        }

        $this->apply_database_dump_file(
            $sql_file,
            $session_setup_file,
            $target,
            $stmt_rewriter,
            $is_resume,
            $url_mapping,
            $options,
        );
    }

    /**
     * Applies exporter SQL groups through one target-confirmed import flow.
     *
     * @param array $target {
     *     Resolved database target.
     *
     *     @type string      $engine      mysql or sqlite.
     *     @type string      $db          MySQL database or SQLite logical database name.
     *     @type string|null $sqlite_path SQLite database path.
     *     @type string      $host        MySQL host.
     *     @type int         $port        MySQL port.
     *     @type string      $user        MySQL user.
     *     @type string      $pass        MySQL password.
     * }
     * @param array $url_mapping Effective URL replacements for this apply.
     * @param array $options Command options used by the post-import plugin cleanup.
     */
    private function apply_database_dump_file(
        string $sql_file,
        string $session_setup_file,
        array $target,
        ?SqlStatementRewriter $stmt_rewriter,
        bool $is_resume,
        array $url_mapping,
        array $options
    ): void {
        $encoded_url_mapping = json_encode($url_mapping);
        if ($encoded_url_mapping === false) {
            throw new RuntimeException("Cannot encode the db-apply URL replacements.");
        }
        $source_hash = hash(
            "sha256",
            "db.sql\n" . $this->remote_reprint_api_url . "\n" . $encoded_url_mapping,
        );

        $target_engine = $target["engine"];
        [$connection, $connection_label] = $this->create_target_database_connection(
            $target,
            true,
            'db-apply',
        );
        $spatial_srid_guard = $target_engine === 'mysql'
            ? new SpatialSridGuard(
                $connection,
                (string) ( $this->get_state()->get('preflight.database.version') ?? '' ),
                $this->source_uses_spatial_reference_definitions(),
                $connection_label,
            )
            : null;
        $sql_handle = fopen($sql_file, "r");
        if (!$sql_handle) {
            $connection->close();
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- File path is CLI text.
            throw new RuntimeException("Cannot open SQL file: {$sql_file}");
        }

        $sql_file_size = filesize($sql_file);
        if (!is_int($sql_file_size)) {
            fclose($sql_handle);
            $connection->close();
            throw new RuntimeException("Cannot read the size of db.sql.");
        }

        $byte_offset = 0;
        $statements_executed = 0;
        try {
            if (
                $is_resume
                && $this->get_state()->active_resumable_command->current_stage === "database-cleanup"
            ) {
                $this->finish_database_dump_file_apply($connection, $options);
                return;
            }

            if (!$is_resume) {
                $this->reset_database_import_position($connection);
                $this->get_state()->active_resumable_command->current_stage = "sql";
                $this->get_state()->active_resumable_command->remote_cursor = null;
            } else {
                $target_position = $this->read_database_import_position(
                    $connection,
                    $source_hash,
                    "db-apply",
                );
                if ($target_position !== null) {
                    $byte_offset = $target_position["file_byte_offset"];
                    $statements_executed = $this->get_state()->apply->statements_executed;
                    if ($byte_offset === null) {
                        throw new RuntimeException(
                            "The target database has no db.sql byte offset for this db-apply. " .
                            "Run db-apply --abort to start again.",
                        );
                    }
                    if ($byte_offset < 0 || $byte_offset > $sql_file_size) {
                        throw new RuntimeException(
                            "The target database saved db.sql byte offset {$byte_offset}, " .
                            "but the file contains {$sql_file_size} bytes. Run db-pull again.",
                        );
                    }
                    if ($target_engine === 'mysql') {
                        $this->assert_mysql_import_can_repeat_next_group(
                            $connection,
                            $target_position["source_cursor"],
                            "db-apply",
                        );
                    }
                }
            }

            $this->get_state()->apply->statements_executed = $statements_executed;
            $this->save_state();

            // Seeking past the dump header skips its SQL mode and checks, which
            // both MySQL and the SQLite driver keep per connection.
            if ($byte_offset > 0) {
                $session_setup_sql = @file_get_contents($session_setup_file);
                if ($session_setup_sql === false || trim($session_setup_sql) === "") {
                    throw new RuntimeException(
                        "db-apply cannot continue because db-session-setup.sql is missing or empty. " .
                        "Run db-pull again to create a complete dump.",
                    );
                }
                // The SQLite driver runs one statement per call.
                $query_stream = new \WP_MySQL_FastQueryStream();
                $query_stream->append_sql($session_setup_sql);
                $query_stream->mark_input_complete();
                while ($query_stream->next_query()) {
                    $connection->exec($query_stream->get_query());
                }
                $this->audit_log(
                    "DB-APPLY | ran saved session setup after reconnect",
                    true,
                );
            }

            if ($byte_offset > 0 && fseek($sql_handle, $byte_offset) !== 0) {
                throw new RuntimeException(
                    "db-apply cannot seek db.sql to its saved byte offset {$byte_offset}.",
                );
            }

            $this->audit_log(
                "CONNECTED | {$connection_label}",
                false,
            );
            $this->output_progress([
                "status" => "starting",
                "phase" => "db-apply",
                "message" => "Applying SQL",
                "progress" => $this->database_apply_progress_details(
                    $statements_executed,
                    $byte_offset,
                    $sql_file_size
                ),
            ]);

            while (true) {
                if (function_exists("pcntl_signal_dispatch")) {
                    pcntl_signal_dispatch();
                }
                if ($this->shutdown_requested) {
                    break;
                }

                $group = $this->read_next_sql_group($sql_handle);
                if ($group === null) {
                    break;
                }

                $group_statement_count = $this->execute_database_import_group(
                    $connection,
                    $group["sql"],
                    $source_hash,
                    $group["exporter_cursor"],
                    $group["byte_offset"],
                    $target_engine,
                    $stmt_rewriter,
                    $spatial_srid_guard,
                );

                $statements_executed += $group_statement_count;
                $byte_offset = $group["byte_offset"];
                // The target already contains the cursor and db.sql byte offset.
                // The local statement count is only progress information.
                $this->get_state()->apply->statements_executed = $statements_executed;
                $this->save_state();

                $apply_fraction = $sql_file_size > 0
                    ? $byte_offset / $sql_file_size
                    : null;
                $progress_message = number_format($statements_executed) . " statements";
                $this->output_progress([
                    "phase" => "db-apply",
                    "statements_executed" => $statements_executed,
                    "bytes_read" => $byte_offset,
                    "bytes_total" => $sql_file_size,
                    "pct" => $apply_fraction === null ? 0 : round($apply_fraction * 100, 1),
                    "message" => "Applying SQL",
                    "progress" => $this->database_apply_progress_details(
                        $statements_executed,
                        $byte_offset,
                        $sql_file_size
                    ),
                ]);
                $this->progress->show_progress_line($progress_message, $apply_fraction);
            }

            if ($this->shutdown_requested) {
                $this->get_state()->active_resumable_command->completion_state = "partial";
                $this->save_state();
                $this->audit_log(
                    "PARTIAL db-apply | {$statements_executed} statements executed",
                    true,
                );
                $this->output_progress([
                    "status" => "partial",
                    "phase" => "db-apply",
                    "statements_executed" => $statements_executed,
                    "message" => "db-apply partial: {$statements_executed} statements executed",
                    "progress" => $this->database_apply_progress_details(
                        $statements_executed,
                        $byte_offset,
                        $sql_file_size
                    ),
                ], true);
                return;
            }

            // Save this stage before removing the target cursor. If cleanup is
            // interrupted, the next process repeats cleanup instead of SQL.
            $this->get_state()->active_resumable_command->current_stage = "database-cleanup";
            $this->save_state();
            $this->finish_database_dump_file_apply($connection, $options);
        } finally {
            fclose($sql_handle);
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            $connection->close();
        }
    }

    /**
     * Finishes idempotent target cleanup after every SQL group is committed.
     *
     * @param DatabaseConnection $connection Open target connection.
     * @param array $options Command options used by plugin cleanup.
     */
    private function finish_database_dump_file_apply(
        DatabaseConnection $connection,
        array $options
    ): void {
        // Network activations must enter active_plugins before host exclusions
        // are applied, including when cleanup resumes after process death.
        $multisite_target = $this->get_multisite_target();
        if ($multisite_target !== null) {
            $multisite_target->configure_database($connection, $this->get_state()->apply->site_admin);
        }

        // Remove excluded regular plugins from active_plugins now, while the
        // database connection is still open. Their files are omitted from the
        // download, and any older local copy is removed during apply-runtime.
        // We skip deactivate_plugins() because WordPress has not booted and the
        // excluded plugin code may already be absent.
        $deactivated = $this->deactivate_host_plugins($connection);
        foreach ($deactivated as $basename) {
            $this->audit_log("DB-APPLY | deactivated plugin {$basename} (source-host)");
        }

        // Drop plugins whose URL builders break when the site URL has a non-/
        // path segment, such as WordPress Playground's /scope:<slug>/ scope.
        $deactivated = $this->deactivate_path_incompatible_plugins(
            $connection,
            (string) ( $options["new_site_url"] ?? "" ),
        );
        foreach ($deactivated as $basename) {
            $this->audit_log("DB-APPLY | deactivated plugin {$basename} (path-incompatible siteurl)");
        }

        // Theme roots and directory sizes describe the source filesystem;
        // URL routes and update checks may describe code omitted locally.
        // Let WordPress rebuild them without changing the selected stylesheet,
        // template, permalink structure, or other site settings.
        // Use the reported prefix rather than guessing wp_ for a non-WordPress dump.
        $table_prefix = $this->get_state()->preflight_record()['data']['database']['wp']['table_prefix'] ?? null;
        if (is_string($table_prefix) && $table_prefix !== '') {
            $options_table_name = $table_prefix . 'options';
            $options_table_exists = false;
            $tables = $connection->query('SHOW TABLES');
            $table_name = $tables->fetchColumn();
            while ($table_name !== false) {
                if ($table_name === $options_table_name) {
                    $options_table_exists = true;
                    break;
                }
                $table_name = $tables->fetchColumn();
            }
            $tables->closeCursor();
            if ($options_table_exists) {
                $options_table = DatabasePush::identifier($options_table_name);
                if (!$connection->inTransaction()) {
                    $connection->beginTransaction();
                }
                $connection->exec(
                    "DELETE FROM {$options_table} WHERE option_name IN ("
                    . "'stylesheet_root', 'template_root', 'rewrite_rules', "
                    . "'_site_transient_theme_roots', '_site_transient_timeout_theme_roots', "
                    . "'_site_transient_update_core', '_site_transient_timeout_update_core', "
                    . "'_site_transient_update_plugins', '_site_transient_timeout_update_plugins', "
                    . "'_site_transient_update_themes', '_site_transient_timeout_update_themes', "
                    . "'_transient_dirsize_cache', '_transient_timeout_dirsize_cache')"
                );
                // MySQL dump setup disables autocommit. Persist cleanup before
                // marking db-apply complete; the DELETE is safe to repeat.
                $connection->commit();
            }
        }

        $this->remove_database_import_position_table($connection);

        $statements_executed = $this->get_state()->apply->statements_executed;
        $this->get_state()->active_resumable_command->completion_state = "complete";
        $this->save_state();
        $this->audit_log(
            "db-apply complete | {$statements_executed} statements executed",
            true,
        );
        $sql_file_size = (int) filesize(
            wp_join_unix_paths($this->state_dir, "db.sql")
        );
        $this->output_progress([
            "status" => "complete",
            "phase" => "db-apply",
            "statements_executed" => $statements_executed,
            "message" => "db-apply complete ({$statements_executed} statements executed)",
            "progress" => $this->database_apply_progress_details(
                $statements_executed,
                $sql_file_size,
                $sql_file_size
            ),
        ]);
        if (!$this->progress->is_mode("pipeline")) {
            // Clear the progress line before printing the final message.
            $this->progress->clear_progress_line();
        }
        $this->progress->show_lifecycle_line(
            "db-apply complete ({$statements_executed} statements executed)\n",
        );
    }

    /**
     * Load child-site paths once when opening a database rewrite operation.
     * Progress records retain the file name, not this list. A new PHP process
     * reads the same saved list on resume, without asking WordPress again.
     *
     * @return array<string, string[]> Source HTTP(S) origin => child-site paths.
     */
    private function load_multisite_nested_site_paths(): array
    {
        $filename = $this->get_state()->apply->nested_site_paths_file;
        if ($filename === null) {
            return [];
        }
        $path = wp_join_unix_paths($this->pull_state_directory, $filename);
        $json = file_get_contents($path);
        if ($json === false) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI filesystem error, not HTML.
            throw new RuntimeException('Cannot read the saved multisite child paths at ' . $path . '.');
        }
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    /** Reconstructs the target from persisted apply choices, including cleanup resumes. */
    private function get_multisite_target(): ?MultisiteTarget
    {
        $selection = $this->get_state()->preflight_record()['data']['database']['wp']['multisite']['selection'] ?? null;
        if (!is_array($selection)) {
            return null;
        }
        $apply = $this->get_state()->apply;
        return new MultisiteTarget(
            $selection,
            $apply->rewrite_url[rtrim($selection['home_url'], '/')]
        );
    }

    /** Returns progress-screen counters for the SQL apply phase. */
    private function database_apply_progress_details(
        int $statements_executed,
        int $bytes_read,
        int $bytes_total
    ): array {
        $progress = ProgressReporter::EMPTY_DETAILS;
        $progress['items'] = [
            'unit' => 'statements',
            'done' => $statements_executed,
            'total' => null,
        ];
        $progress['bytes'] = [
            'done' => $bytes_read,
            'total' => $bytes_total,
        ];
        return $progress;
    }

    /**
     * Executes one complete exporter group and saves its next position in the target.
     *
     * @param DatabaseConnection $connection Open target connection.
     * @param string             $target_engine mysql or sqlite.
     * @return int Number of SQL statements executed.
     */
    private function execute_database_import_group(
        DatabaseConnection $connection,
        string $sql,
        string $source_hash,
        string $next_cursor,
        ?int $next_file_byte_offset,
        string $target_engine,
        ?SqlStatementRewriter $stmt_rewriter = null,
        ?SpatialSridGuard $spatial_srid_guard = null
    ): int {
        $nullable_spatial_column_rewriter = new NullableSpatialColumnStatementRewriter(
            $connection
        );
        if ($target_engine === 'mysql') {
            $myisam_auto_increment_rewriter = new MyIsamAutoIncrementStatementRewriter($connection);
            $query_stream = new \WP_MySQL_FastQueryStream();
            $query_stream->append_sql($sql);
            $query_stream->mark_input_complete();
            $statement_count = 0;
            while ($query_stream->next_query()) {
                $query = $query_stream->get_query();
                if ($spatial_srid_guard !== null) {
                    $spatial_srid_guard->assert_statement_supported($query);
                }
                $query = $nullable_spatial_column_rewriter->rewrite($query) ?? $query;
                $rewritten = $myisam_auto_increment_rewriter->rewrite($query);
                if ($rewritten !== null) {
                    $query = $rewritten['sql'];
                    $this->audit_log($rewritten['message'], false);
                    $this->output_progress([
                        'type' => 'warning',
                        'phase' => 'sql',
                        'reason' => 'auto_increment_index_added',
                        'table' => $rewritten['table'],
                        'column' => $rewritten['column'],
                        'message' => $rewritten['message'],
                    ], true);
                    $this->progress->clear_progress_line();
                    $this->progress->print_line(TerminalProgress::escape_text($rewritten['message']) . "\n");
                }
                if ($stmt_rewriter !== null) {
                    $query = $stmt_rewriter->rewrite($query);
                }
                // A source's full-text parser (for example, MySQL's ngram) may not
                // exist on the target. Keep the index, omit unavailable parser
                // clauses, and warn callers because default parsing can change searches.
                if (stripos($query, 'PARSER') !== false) {
                    $tokens = ( new \WP_MySQL_Lexer($query) )->remaining_tokens();
                    if (
                        ( $tokens[0]->id ?? null ) === \WP_MySQL_Lexer::CREATE_SYMBOL
                        && ( $tokens[1]->id ?? null ) === \WP_MySQL_Lexer::TABLE_SYMBOL
                    ) {
                        $table_name = $tokens[2]->get_value();
                        $index_name = null;
                        $omitted_bytes = 0;
                        foreach ($tokens as $token_index => $token) {
                            if ($token->id === \WP_MySQL_Lexer::FULLTEXT_SYMBOL) {
                                $index_name_position = $token_index + 1;
                                if (in_array($tokens[$index_name_position]->id, [
                                    \WP_MySQL_Lexer::KEY_SYMBOL,
                                    \WP_MySQL_Lexer::INDEX_SYMBOL,
                                ], true)) {
                                    ++$index_name_position;
                                }
                                $index_name = $tokens[$index_name_position]->get_value();
                            }
                            if (
                                $token->id !== \WP_MySQL_Lexer::WITH_SYMBOL
                                || ( $tokens[$token_index + 1]->id ?? null ) !== \WP_MySQL_Lexer::PARSER_SYMBOL
                                || !isset($tokens[$token_index + 2])
                            ) {
                                continue;
                            }
                            $parser_token = $tokens[$token_index + 2];
                            $parser_name = $parser_token->get_value();
                            $parser_result = $connection->query(
                                "SELECT PLUGIN_NAME FROM INFORMATION_SCHEMA.PLUGINS " .
                                "WHERE PLUGIN_NAME = ? AND PLUGIN_TYPE = 'FTPARSER' AND PLUGIN_STATUS = 'ACTIVE'",
                                [$parser_name]
                            );
                            $parser_is_available = $parser_result->fetchColumn() !== false;
                            $parser_result->closeCursor();
                            if ($parser_is_available) {
                                continue;
                            }

                            // Token offsets refer to the original query, including executable
                            // comment wrappers. Leave those wrappers and the index intact.
                            $clause_bytes = $parser_token->start + $parser_token->length - $token->start;
                            $query = substr_replace($query, '', $token->start - $omitted_bytes, $clause_bytes);
                            $omitted_bytes += $clause_bytes;
                            $message = "The target has no active full-text parser '{$parser_name}'. " .
                                "Omitting it from index '{$index_name}' on table '{$table_name}' and using the default parser; " .
                                "search matches and ranking may change.";
                            $this->audit_log($message, false);
                            $this->output_progress([
                                'type' => 'warning',
                                'phase' => 'sql',
                                'reason' => 'unsupported_fulltext_parser',
                                'table' => $table_name,
                                'index' => $index_name,
                                'parser' => $parser_name,
                                'message' => $message,
                            ], true);
                            $this->progress->clear_progress_line();
                            $this->progress->print_line(TerminalProgress::escape_text($message) . "\n");
                        }
                    }
                }
                // The exporter applies its packet-size cap to each statement.
                // Keep each MySQL command within that cap even when one
                // resumable group contains several complete statements.
                $connection->exec($query);
                ++$statement_count;
            }
            if ($statement_count === 0) {
                throw new RuntimeException(
                    "db.sql contains an SQL group with no complete statement. Run db-pull again.",
                );
            }
            $this->save_database_import_position(
                $connection,
                $source_hash,
                $next_cursor,
                $next_file_byte_offset,
            );
            $connection->commit();
            return $statement_count;
        }

        $connection->beginTransaction();
        try {
            // The fast parser falls back to the lexer-based parser if one
            // complete group contains input its fast scanner cannot handle.
            $query_stream = new \WP_MySQL_FastQueryStream();
            $query_stream->append_sql($sql);
            $query_stream->mark_input_complete();
            $statement_count = 0;
            while ($query_stream->next_query()) {
                $query = $query_stream->get_query();
                $query = $nullable_spatial_column_rewriter->rewrite($query) ?? $query;
                $executed_query = $query;
                try {
                    $this->execute_db_apply_query(
                        $connection,
                        $query,
                        $stmt_rewriter,
                        $executed_query,
                    );
                } catch (PDOException $error) {
                    throw new RuntimeException(
                        "SQL execution error at statement " . ( $statement_count + 1 ) . ": " .
                        $error->getMessage() . " | query=" . substr($executed_query, 0, 200),
                        0,
                        $error,
                    );
                }
                ++$statement_count;
            }
            if ($statement_count === 0) {
                throw new RuntimeException(
                    "db.sql contains an SQL group with no complete statement. Run db-pull again.",
                );
            }

            // A dump footer may contain COMMIT. Open a new transaction for the
            // position update when that statement closed the group's transaction.
            if (!$connection->inTransaction()) {
                $connection->beginTransaction();
            }
            $this->save_database_import_position(
                $connection,
                $source_hash,
                $next_cursor,
                $next_file_byte_offset,
            );
            $connection->commit();
            return $statement_count;
        } catch (Throwable $error) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $error;
        }
    }

    /**
     * Reads one complete exporter SQL group and its cursor from db.sql.
     *
     * @param resource $sql_handle Open db.sql handle.
     * @return array|null {
     *     The next SQL group, or null at the end of the file.
     *
     *     @type string $sql             SQL to execute.
     *     @type int    $byte_offset     First byte after the group marker.
     *     @type string $exporter_cursor Cursor after the group.
     * }
     */
    private function read_next_sql_group($sql_handle): ?array
    {
        $sql = "";
        while (true) {
            $line = fgets($sql_handle);
            if ($line === false) {
                break;
            }
            if (strpos($line, self::SQL_GROUP_MARKER) === 0) {
                $exporter_cursor = trim(substr($line, strlen(self::SQL_GROUP_MARKER)));
                $decoded_cursor = base64_decode($exporter_cursor, true);
                if (
                    $exporter_cursor === ""
                    || $decoded_cursor === false
                    || !is_array(json_decode($decoded_cursor, true))
                ) {
                    throw new RuntimeException(
                        "db.sql contains an invalid SQL group cursor. Run db-pull again.",
                    );
                }
                $byte_offset = ftell($sql_handle);
                if (!is_int($byte_offset)) {
                    throw new RuntimeException("Cannot read the current byte offset in db.sql.");
                }
                return [
                    "sql" => $sql,
                    "byte_offset" => $byte_offset,
                    "exporter_cursor" => $exporter_cursor,
                ];
            }
            $sql .= $line;
        }

        if ($sql !== "") {
            throw new RuntimeException(
                "db.sql ends without an SQL group cursor. Run db-pull again to download a complete dump.",
            );
        }
        return null;
    }

    private function execute_db_apply_query(
        DatabaseConnection $connection,
        string $query,
        ?SqlStatementRewriter $stmt_rewriter,
        string &$executed_query
    ): void {
        $executed_query = $query;

        $prepared_insert = $stmt_rewriter !== null
            ? $stmt_rewriter->build_sqlite_prepared_insert($query)
            : SQLitePreparedInsertBuilder::build($query);

        if ($prepared_insert !== null) {
            $executed_query = $prepared_insert['sql'];
            $connection->execute($prepared_insert['sql'], $prepared_insert['params']);
            return;
        }

        if ($stmt_rewriter !== null) {
            $executed_query = $stmt_rewriter->rewrite($query);
        }

        // Discovery-only exporter groups contain DO 0 so their cursors can be
        // committed without changing target rows. SQLite's translator rejects
        // DO; SELECT evaluates the same expression and exec discards its result.
        $lexer = new \WP_MySQL_Lexer($executed_query);
        if ($lexer->next_token() && $lexer->get_token()->id === \WP_MySQL_Lexer::DO_SYMBOL) {
            $executed_query = substr_replace($executed_query, 'SELECT', $lexer->get_token()->start, 2);
        }
        $connection->exec($executed_query);
    }

    /**
     * Deactivate source-host plugins in the target database.
     *
     * Uses the regular plugin directory names calculated from preflight and
     * removes matching basenames from active_plugins. Runs at the end of
     * db-apply while the target connection is still open.
     *
     * @return string[]  Plugin basenames actually removed.
     */
    private function deactivate_host_plugins(DatabaseConnection $database): array
    {
        $plugin_dirs = [];
        foreach ($this->get_excluded_plugins() as $excluded_plugin) {
            if ($excluded_plugin['regular_plugin_directory'] !== null) {
                $plugin_dirs[] = $excluded_plugin['regular_plugin_directory'];
            }
        }

        return $this->deactivate_plugins_by_dir($database, $plugin_dirs, "source-host");
    }

    /**
     * Use the same saved host-plugin policy for download and db-apply.
     *
     * @return array[] { Excluded paths, or an empty list when host plugins are included.
     *
     *     @type string|null $source_path              Absolute source path, when preflight reports its directory.
     *     @type string      $local_path               Path relative to the local WordPress root.
     *     @type string|null $regular_plugin_directory Directory to deactivate, or null for MU plugins and drop-ins.
     * }
     */
    private function get_excluded_plugins(): array
    {
        if ($this->get_state()->include_host_plugins) {
            return [];
        }
        return excluded_plugins($this->get_state()->preflight_record()["data"] ?? []);
    }

    /**
     * Deactivate plugins whose URL builders break when the new site URL
     * has a non-/ path segment.
     *
     * page-optimize's concat-css/js builds asset URLs by concatenating
     * `$siteurl . $path`, which produces doubled prefixes (e.g.
     * `/scope:abc/scope:abc/wp-content/...`) when `$siteurl` already
     * carries a path component like WordPress Playground's
     * `/scope:<slug>/` iframe scope.
     *
     * wpcomsh has the same shape but lives under mu-plugins. The host-plugin
     * list removes it before WordPress boots unless apply-runtime receives
     * --include-host-plugins and leaves that cleanup to the caller.
     *
     * Skipped when the new site URL is empty or has no path beyond `/`.
     *
     * @return string[]  Plugin basenames actually removed.
     */
    private function deactivate_path_incompatible_plugins(
        DatabaseConnection $database,
        string $new_site_url
    ): array
    {
        if ($new_site_url === "") {
            return [];
        }
        $path = parse_url($new_site_url, PHP_URL_PATH);
        if ($path === null || $path === "" || $path === "/") {
            return [];
        }

        return $this->deactivate_plugins_by_dir(
            $database,
            ['page-optimize'],
            "path-incompatible siteurl",
        );
    }

    /**
     * Remove plugin entries whose basename starts with one of $plugin_dirs
     * from the `active_plugins` option in the target database.
     *
     * Requires the database to support `FROM_BASE64()` — native on MySQL 5.6+,
     * registered on SQLite by create_sqlite_target_pdo().
     *
     * @param string[] $plugin_dirs  Plugin directory names to match against
     *                               each `active_plugins` entry's basename.
     * @param string   $reason       Short label used in audit log messages.
     * @return string[]              Plugin basenames actually removed.
     */
    private function deactivate_plugins_by_dir(
        DatabaseConnection $database,
        array $plugin_dirs,
        string $reason
    ): array
    {
        if (empty($plugin_dirs)) {
            return [];
        }

        $table_prefix = $this->get_state()->get('preflight.database.wp.table_prefix');
        $options_table_name = $table_prefix . 'options';
        $options_table_exists = false;
        $tables = $database->query('SHOW TABLES');
        while (( $table_name = $tables->fetchColumn() ) !== false) {
            if ($table_name === $options_table_name) {
                $options_table_exists = true;
                break;
            }
        }
        $tables->closeCursor();
        if (!$options_table_exists) {
            return [];
        }

        // Quote the table name to prevent SQL injection from a crafted prefix.
        $options_table = '`' . str_replace('`', '``', $options_table_name) . '`';

        $row = $database->query(
            "SELECT option_value FROM {$options_table} WHERE option_name = 'active_plugins'"
        )->fetch(PDO::FETCH_ASSOC);
        if (!$row || !isset($row['option_value'])) {
            return [];
        }

        // Use PhpSerializationProcessor to iterate string values safely —
        // no unserialize(), no risk of arbitrary object instantiation.
        $serialized = $row['option_value'];
        $processor = new \PhpSerializationProcessor($serialized);
        if ($processor->is_malformed()) {
            return [];
        }

        // Partition active_plugins entries against the directory list.
        $deactivated_plugins = [];
        $retained_plugins = [];
        while ($processor->next_value()) {
            $basename = $processor->get_value();
            $is_match = Utils::path_is_descendant_of($basename, $plugin_dirs);
            if ($is_match) {
                $deactivated_plugins[] = $basename;
            } else {
                $retained_plugins[] = $basename;
            }
        }

        if (empty($deactivated_plugins)) {
            $this->audit_log("DB-APPLY | no {$reason} plugins found in active_plugins");
            return [];
        }

        // FROM_BASE64 carries the new value into SQL — base64 is
        // [A-Za-z0-9+/=], so the literal can't carry SQL-special characters
        // regardless of what a plugin basename contains.
        $encoded_value = base64_encode(serialize(array_values($retained_plugins)));
        if (!$database->inTransaction()) {
            $database->beginTransaction();
        }
        $database->exec(
            "UPDATE {$options_table} SET option_value = FROM_BASE64('{$encoded_value}') WHERE option_name = 'active_plugins'"
        );
        // MySQL dump setup leaves autocommit off, while SQLite starts this
        // transaction above. Commit the update before saving completion.
        $database->commit();

        $this->audit_log(
            "DB-APPLY | updated active_plugins (" .
            count($deactivated_plugins) . " {$reason} plugin(s) removed)",
        );

        return $deactivated_plugins;
    }

    /**
     * Command: db-index
     *
     * Streams table metadata (name/rows/size) for planning and diagnostics.
     */
    private function run_db_index(): void
    {
        $state_command = $this->get_state()->active_resumable_command->command_name ?? null;
        $tables_file = wp_join_unix_paths($this->state_dir, "db-tables.jsonl");

        $has_cursor =
            $state_command === "db-index" &&
            !empty($this->get_state()->active_resumable_command->remote_cursor ?? null);
        $current_status =
            $state_command === "db-index"
                ? $this->get_state()->active_resumable_command->completion_state ?? null
                : null;
        $tables_exists = file_exists($tables_file);

        if ($current_status === "complete") {
            if ($tables_exists) {
                throw new RuntimeException(
                    "db-index already completed and db-tables.jsonl exists. Use --abort flag to start over.",
                );
            } else {
                throw new RuntimeException(
                    "db-index marked complete but db-tables.jsonl is missing. Use --abort flag to re-run.",
                );
            }
        }

        if (!$has_cursor) {
            $this->get_state()->active_resumable_command->command_name = "db-index";
            $this->get_state()->active_resumable_command->completion_state = "in_progress";
            $this->get_state()->active_resumable_command->remote_cursor = null;
            $this->get_state()->active_resumable_command->current_stage = null;
            $this->get_state()->diff = new FileDiffProgressState();
            $this->get_state()->db_index = new DatabaseTableIndexState();
            $this->save_state();

            $this->audit_log("START db-index", true);
            $this->progress->show_lifecycle_line("Starting db-index\n");
            $this->output_progress([
                "type" => "lifecycle",
                "event" => "starting",
                "command" => "db-index",
                "message" => "Starting db-index",
            ], true);
        } else {
            $this->get_state()->active_resumable_command->completion_state = "in_progress";
            $this->audit_log(
                sprintf(
                    "RESUME db-index | cursor=%s",
                    substr($this->get_state()->active_resumable_command->remote_cursor, 0, 20) . "...",
                ),
                true,
            );
            $this->progress->show_lifecycle_line("Resuming db-index\n");
            $this->output_progress([
                "type" => "lifecycle",
                "event" => "resuming",
                "command" => "db-index",
                "message" => "Resuming db-index",
            ], true);
        }

        $this->get_state()->active_resumable_command->command_name = "db-index";
        $this->save_state();

        $this->fetch_database_index();
        $this->get_state()->active_resumable_command->completion_state = "complete";
        $this->save_state();

        $tables = (int) ($this->get_state()->db_index->tables ?? 0);
        $this->audit_log(
            sprintf("db-index complete: %d tables", $tables),
            true,
        );

        $this->progress->show_lifecycle_line("db-index complete: {$tables} tables\n");
        $this->progress->show_lifecycle_line("Table stats: {$tables_file}\n");
        $this->progress->show_lifecycle_line("Audit log: {$this->audit_log_file}\n");
        $this->output_progress([
            "type" => "lifecycle",
            "event" => "complete",
            "command" => "db-index",
            "tables" => $tables,
            "tables_file" => $tables_file,
            "audit_log" => $this->audit_log_file,
            "message" => "db-index complete: {$tables} tables",
        ], true);
    }

    /**
     * Download file content for a prepared file list (file_fetch).
     *
     * @param array|null $post_data Optional POST data
     * @param string|null $cursor Cursor for resumption within the current batch
     */
    private function fetch_file_batch(
        ?array $post_data,
        ?string $cursor
    ): bool {
        $fetch_state = $this->get_state()->fetch;
        $cursor = $cursor ?? $fetch_state->cursor;
        $complete = false;
        $chunks_since_save = 0;
        $file_bytes_since_save = 0;
        $saved_cursor_is_inside_file = $this->get_state()->current_file !== null;

        // Crash recovery: if we have a tracked file that's larger than expected,
        // truncate it. This happens if we crashed after writing but before saving
        // the new cursor, so we'll re-fetch the same data.
        $tracked_file = $this->get_state()->current_file ?? null;
        $tracked_bytes = $this->get_state()->current_file_bytes ?? null;
        if ($tracked_file !== null && $tracked_bytes !== null && file_exists($tracked_file)) {
            $this->assert_local_path_within_root(dirname($tracked_file));
            $this->assert_local_path_within_root($tracked_file);
            $actual_size = filesize($tracked_file);
            if ($actual_size > $tracked_bytes) {
                $this->audit_log(
                    sprintf(
                        "CRASH RECOVERY | Truncating %s from %d to %d bytes",
                        $tracked_file,
                        $actual_size,
                        $tracked_bytes,
                    ),
                    true,
                );
                $handle = fopen($tracked_file, "r+");
                if ($handle) {
                    ftruncate($handle, $tracked_bytes);
                    fclose($handle);
                }
            }
        }

        $params = $this->get_tuned_params("file_fetch");
        $fetch_directories = $this->get_root_directories_from_preflight();
        if (!empty($fetch_directories)) {
            $params["directory"] = $fetch_directories;
        }
        ["url" => $url, "params" => $request_params] = $this->build_request("file_fetch", $cursor, $params);
        $post_data = array_merge($request_params, $post_data ?? []);
        $this->audit_log("Downloading file fetch from " . self::mask_url_credentials($url));
        $this->audit_log("POST data: " . json_encode($post_data));

        $context = new StreamingContext();
        $context->file_handle = null;
        $context->file_path = null;
        $context->file_ctime = null;
        // Prepare the same replacement rules for every CSS file in this request.
        // Longer source paths win: /assets must match before the site-wide rule.
        foreach ($this->get_state()->css_url_mapping ?? [] as $source => $target) {
            $source_url = WPURL::parse($source);
            $target_url = WPURL::parse($target);
            foreach ([$source_url, $target_url] as $mapping_url) {
                if ($mapping_url === false || !in_array($mapping_url->protocol, ['http:', 'https:'], true)
                    || $mapping_url->username !== '' || $mapping_url->password !== '' || $mapping_url->search !== '' || $mapping_url->hash !== '') {
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- URL values are CLI error text, not HTML.
                    throw new InvalidArgumentException('CSS URL bases must be HTTP(S) addresses without credentials, query, or fragment: ' . $source . ' => ' . $target);
                }
            }
            foreach ([$source_url->protocol, ''] as $scheme) {
                $origin = $scheme . '//' . $source_url->host;
                $context->css_url_replacements[] = [
                    'origin' => $origin,
                    'prefix' => $origin . rtrim($source_url->pathname, '/'),
                    'target' => ( $scheme === '' ? '' : $target_url->protocol ) . '//' . $target_url->host . rtrim($target_url->pathname, '/'),
                    'position' => count($context->css_url_replacements),
                ];
            }
        }
        usort($context->css_url_replacements, static function (array $first, array $second): int {
            return ( strlen($second['prefix']) <=> strlen($first['prefix']) ) ?: ( $first['position'] <=> $second['position'] );
        });

        // Resume recovery: if a file was partially downloaded in a previous
        // request, re-open it in append mode so continuation chunks (where
        // is_first=false) can still be written.  Without this, the context
        // starts with file_handle=null and non-first chunks are silently dropped.
        if ($tracked_file !== null && $tracked_bytes !== null && file_exists($tracked_file)) {
            $context->file_handle = fopen($tracked_file, "ab");
            if ($context->file_handle) {
                $context->file_path = $tracked_file;
                $context->file_bytes_written = $tracked_bytes;
                if ($this->get_state()->current_css_cursor !== null) {
                    $context->css_url_rewriter = CSSURLProcessor::create_for_streaming(
                        base64_decode($this->get_state()->current_css_cursor['pending_input_b64']),
                        $this->get_state()->current_css_cursor['parser_cursor']
                    );
                }
                $this->audit_log(
                    sprintf(
                        "RESUME FILE | Re-opened %s at %d bytes for continued download",
                        $tracked_file,
                        $tracked_bytes,
                    ),
                    true,
                );
            }
        }

        $context->on_chunk = function ($chunk) use (
            &$cursor,
            &$complete,
            &$chunks_since_save,
            &$file_bytes_since_save,
            &$saved_cursor_is_inside_file,
            $context
        ) {
            if ($this->shutdown_requested) {
                throw new RuntimeException("Shutdown requested");
            }

            if (function_exists("pcntl_signal_dispatch")) {
                pcntl_signal_dispatch();
            }

            // One multipart part can arrive in several body callbacks. Its
            // source cursor already points past the part while some body bytes
            // are still unwritten, so only is_streaming_close can checkpoint it.
            // Capture the path before handle_file_chunk() can close the file and
            // clear it. Read the byte count afterward: finishing a CSS file also
            // writes the rewriter's retained tail, which belongs in that count.
            // The completed part is flushed before its checkpoint is saved.
            $is_streaming_body = !empty($chunk["is_streaming_body"]);
            $is_streaming_close = !empty($chunk["is_streaming_close"]);
            $file_path_at_completed_part = null;
            if (
                $is_streaming_close
                && $context->file_handle
                && $context->file_path
            ) {
                if (!fflush($context->file_handle)) {
                    throw new RuntimeException(
                        'Failed to flush the pulled file before saving its fetch cursor.'
                    );
                }
                $file_path_at_completed_part = $context->file_path;
            }

            $chunk_type = $chunk["headers"]["x-chunk-type"] ?? "";

            if ($chunk_type === "metadata") {
                $this->handle_metadata_chunk($chunk);
            } elseif ($chunk_type === "file") {
                $this->handle_file_chunk($chunk, $context);
            } elseif ($chunk_type === "directory") {
                $this->handle_directory_chunk($chunk);
                $this->progress_reporter->complete_path(0);
            } elseif ($chunk_type === "symlink") {
                $this->handle_symlink_chunk($chunk);
                $this->progress_reporter->complete_path(0);
            } elseif ($chunk_type === "missing") {
                $path = base64_decode($chunk["headers"]["x-file-path"] ?? "");
                if ($path) {
                    $this->audit_log("Missing on server: {$path}", true);
                }
                $this->progress_reporter->complete_path(0);
                // @TODO: Cleanup the local file that we may have started downloading.
            } elseif ($chunk_type === "error") {
                $this->handle_error_chunk($chunk, "files", $context);
            } elseif ($chunk_type === "progress") {
                $this->handle_progress($chunk, "files");
            } elseif ($chunk_type === "completion") {
                $complete =
                    ($chunk["headers"]["x-status"] ?? "") === "complete";
                $context->saw_completion = true;
                $context->response_stats = [
                    "status" => $chunk["headers"]["x-status"] ?? null,
                    "bytes_processed" =>
                        isset($chunk["headers"]["x-bytes-processed"])
                            ? (int) $chunk["headers"]["x-bytes-processed"]
                            : null,
                    "server_time" =>
                        isset($chunk["headers"]["x-time-elapsed"])
                            ? (float) $chunk["headers"]["x-time-elapsed"]
                            : null,
                    "memory_used" =>
                        isset($chunk["headers"]["x-memory-used"])
                            ? (int) $chunk["headers"]["x-memory-used"]
                            : null,
                    "memory_limit" =>
                        isset($chunk["headers"]["x-memory-limit"])
                            ? (int) $chunk["headers"]["x-memory-limit"]
                            : null,
                ];
                $this->output_progress(
                    [
                        "phase" => "files",
                        "status" => $chunk["headers"]["x-status"] ?? "unknown",
                        "files_completed" =>
                            (int) ($chunk["headers"]["x-files-completed"] ?? 0),
                        "bytes_processed" =>
                            (int) ($chunk["headers"]["x-bytes-processed"] ?? 0),
                    ],
                    true,
                );
            }

            /**
             * Saves the fetch cursor only after the multipart part is complete.
             *
             * One file chunk travels as one multipart part, whose body may
             * arrive across several streaming callbacks. Each callback writes
             * its bytes to the local file immediately. Until the parser receives
             * the closing boundary, those bytes may be only a prefix of the file
             * chunk. The part cursor points past the complete chunk, so saving it
             * early would make resume skip the missing suffix.
             *
             * On the closing callback, flush the file and pull index WAL
             * before storing the cursor in pull/state.json. If the response
             * stops first, state retains the preceding cursor; resume truncates
             * the later bytes and requests the multipart part again.
             *
             * Not every complete part is saved. On Windows, each save creates
             * and renames a file, which cost more than the download for a
             * site of small files. A save follows 50 parts, 16 MiB of file
             * bodies, or any part of a file that spans several parts. A
             * stopped process therefore repeats fewer parts and bytes than
             * those limits, plus the part it was receiving. A part that ends
             * inside a file is always saved, so a resumed pull continues
             * that file. Every later file restarts from its first part, and
             * its WAL record replaces the earlier one.
             */
            if ($chunk_type === "file") {
                $file_bytes_since_save += strlen($chunk["body"] ?? "");
            }
            if (!$is_streaming_body) {
                if (isset($chunk["headers"]["x-cursor"])) {
                    $cursor = $chunk["headers"]["x-cursor"];
                }
                $chunks_since_save++;
                $part_ends_inside_file = $chunk_type === "file"
                    && ( $chunk["headers"]["x-last-chunk"] ?? "0" ) !== "1";
                // Finishing a file clears its open-file state. If the saved
                // cursor is still inside that file, a later save, such as on
                // Ctrl-C, would pair that cursor with no open file. Save the
                // part that finishes it instead.
                if (
                    $part_ends_inside_file
                    || $saved_cursor_is_inside_file
                    || $chunks_since_save >= self::SAVE_STATE_EVERY_N_CHUNKS
                    || $file_bytes_since_save >= self::SAVE_FETCH_CURSOR_EVERY_N_BYTES
                ) {
                    if ($file_path_at_completed_part !== null) {
                        $this->get_state()->current_file =
                            $file_path_at_completed_part;
                        $this->get_state()->current_file_bytes =
                            $context->file_bytes_written;
                    } elseif ($context->file_handle && $context->file_path) {
                        // Flush to ensure bytes are on disk before saving state.
                        if (!fflush($context->file_handle)) {
                            throw new RuntimeException(
                                'Failed to flush the pulled file before saving its fetch cursor.'
                            );
                        }
                        // Track the current file for crash recovery.
                        $this->get_state()->current_file = $context->file_path;
                        $this->get_state()->current_file_bytes = $context->file_bytes_written;
                    } else {
                        $this->get_state()->current_file = null;
                        $this->get_state()->current_file_bytes = null;
                    }
                    $this->get_state()->current_css_cursor = $this->get_css_download_state($context->css_url_rewriter);
                    $this->pull_index_journal->flush();
                    $this->get_state()->fetch->cursor = $cursor;
                    $this->progress_reporter->checkpoint_file_progress($this->get_state()->fetch);
                    $this->save_state();
                    $chunks_since_save = 0;
                    $file_bytes_since_save = 0;
                    $saved_cursor_is_inside_file = $part_ends_inside_file;
                }
            }
        };

        $cursor_before = $cursor;
        $request_start = microtime(true);
        try {
            $this->fetch_streaming(
                $url,
                $context,
                $post_data,
                "file_fetch",
            );
        } catch (TransientInterruptionException $e) {
            // A streaming body may have written bytes for a multipart part
            // whose cursor is not durable yet. Keep the cursor of the last
            // complete part; the next invocation truncates any later bytes
            // before resuming.
            //
            // A part that ends inside a file is saved at once, so a complete
            // part newer than the saved cursor ended at a file boundary.
            // Finishing a file clears its open-file state, so a retry from the
            // older saved cursor could not reopen that file to finish it.
            if ($cursor !== $this->get_state()->fetch->cursor) {
                $this->get_state()->fetch->cursor = $cursor;
                $this->get_state()->current_file = null;
                $this->get_state()->current_file_bytes = null;
                $this->get_state()->current_css_cursor = null;
                $this->progress_reporter->checkpoint_file_progress($this->get_state()->fetch);
            }
            $durable_cursor = $this->get_state()->fetch->cursor;
            $this->progress_reporter->restore_file_progress($this->get_state()->fetch);
            if ($context->file_handle) {
                fflush($context->file_handle);
                fclose($context->file_handle);
                $context->file_handle = null;
            }
            $this->pull_index_journal->apply_pending_records($this->get_state()->remote_path_format());
            $this->get_state()->active_resumable_command->completion_state = "partial";
            $this->assert_can_retry_after_interrupted_response(
                "file_fetch",
                $cursor_before,
                $durable_cursor,
                $e,
            );
            return false;
        }
        $this->get_state()->consecutive_interrupted_responses = 0;
        $wall_time = microtime(true) - $request_start;

        $this->finalize_tuned_request(
            "file_fetch",
            $wall_time,
            $context->response_stats ?? [],
        );
        $this->get_state()->fetch->cursor = $cursor;
        $this->progress_reporter->checkpoint_file_progress($this->get_state()->fetch);
        $this->pull_index_journal->apply_pending_records($this->get_state()->remote_path_format());
        // Update file tracking: track in-progress file, or clear if complete/no active file
        if ($context->file_handle && $context->file_path) {
            if (!fflush($context->file_handle)) {
                throw new RuntimeException(
                    'Failed to flush the pulled file before saving its fetch cursor.'
                );
            }
            $this->get_state()->current_file = $context->file_path;
            $this->get_state()->current_file_bytes = $context->file_bytes_written;
            $this->get_state()->current_css_cursor = $this->get_css_download_state($context->css_url_rewriter);
        } else {
            $this->get_state()->current_file = null;
            $this->get_state()->current_file_bytes = null;
            $this->get_state()->current_css_cursor = null;
        }
        $this->save_state();

        return $complete;
    }

    /**
     * Saves the CSS parser and the source bytes before the next HTTP part.
     *
     * A part can end after `url(https://old.exa`. The server cursor resumes
     * after that part, while the CSS cursor resumes before its unfinished
     * token. Keep those source bytes separately so the next process can
     * supply them before appending the next HTTP part. Completed CSS has
     * already been flushed; get_updated_css() contains only unprocessed bytes.
     *
     * @param CSSURLProcessor|null $processor Current file parser, or null for a raw download.
     * @return array|null {
     *     State saved with the completed part and output byte count.
     *     @type string $parser_cursor     Opaque DataLiberation parser cursor.
     *     @type string $pending_input_b64 Unfinished source bytes, base64 encoded for JSON.
     * }
     * @phpstan-return array{parser_cursor:string,pending_input_b64:string}|null
     */
    private function get_css_download_state(?CSSURLProcessor $processor): ?array
    {
        if ($processor === null) {
            return null;
        }
        return [
            'parser_cursor' => $processor->get_reentrancy_cursor(),
            'pending_input_b64' => base64_encode($processor->get_updated_css()),
        ];
    }

    /**
     * Download the next remote index stream and write to disk.
     */
    private function fetch_next_remote_index(?string $list_dir_override = null): bool
    {
        $cursor = $this->get_state()->index->cursor;

        $roots = $this->get_root_directories_from_preflight();
        if (empty($roots)) {
            throw new RuntimeException(
                "No root directories found. Either add directory[]=... to the " .
                    "export URL, or run preflight first so directories can be auto-detected.",
            );
        }

        // A Windows client cannot store some names that a Unix source allows.
        // Leaving them out of the index means they are never downloaded.
        $check_windows_names = Utils::native_path_format() === "windows"
            && $this->get_state()->remote_path_format() === "unix";

        $next_remote_index_file_mode = file_exists($this->next_remote_index_file) ? "a" : "w";
        if ($next_remote_index_file_mode === "w") {
            $this->audit_log(
                "FILE CREATE | {$this->next_remote_index_file} | downloading next remote index from the beginning",
            );
        } else {
            $this->audit_log(
                "FILE APPEND | {$this->next_remote_index_file} | resuming next remote index download",
            );
        }
        $next_remote_index_file_handle = fopen($this->next_remote_index_file, "c+b");
        if (!$next_remote_index_file_handle) {
            throw new RuntimeException("Failed to open next remote index file");
        }

        $index_state = $this->get_state()->index;
        $file_size = fstat($next_remote_index_file_handle)["size"];
        if ($index_state->bytes_written === null) {
            // Older checkpoints lack a byte offset. Adopt their current file
            // size before this client starts streaming more entries.
            $index_state->bytes_written = $file_size;
            $this->save_state();
        }
        if ($index_state->bytes_written > $file_size) {
            fclose($next_remote_index_file_handle);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Local checkpoint error rendered as CLI text.
            throw new RuntimeException("Cannot resume index at byte {$index_state->bytes_written}: the local file has only {$file_size} bytes.");
        }
        // A process can die after writing entries but before their part closes.
        // Re-read that source part rather than append behind its unfinished tail.
        if (!ftruncate($next_remote_index_file_handle, $index_state->bytes_written)
            || fseek($next_remote_index_file_handle, $index_state->bytes_written) !== 0) {
            fclose($next_remote_index_file_handle);
            throw new RuntimeException("Cannot restore the next remote index to its saved byte offset.");
        }
        // Initialize the index counter from the existing file so resume
        // shows a monotonically increasing count. Discard unconfirmed bytes first.
        if ($this->next_remote_index_entries_counted === 0) {
            $this->next_remote_index_entries_counted = $this->count_newlines($this->next_remote_index_file);
        }
        $confirmed_entries_count = $this->next_remote_index_entries_counted;
        $next_remote_index_is_complete = false;
        $chunks_since_save = 0;

        $export_dirs = $this->get_export_directories();
        $params = $this->get_tuned_params("file_index");

        if ($cursor === null) {
            $start = $roots[0];
            if (!empty($this->pull_only_files_with_path_prefixes)) {
                // With --include, get_export_directories() returns only the resolved
                // file path prefixes, and those become the request's directory[]
                // allowlist. The exporter rejects list_dir unless it is inside
                // that allowlist, so $roots[0] may no longer be valid. Start from
                // the first --include file path prefix; the exporter still traverses
                // the remaining directory[] entries.
                $start = $export_dirs[0] ?? $roots[0];
            }

            $params["list_dir"] = $list_dir_override ?? $start;
        }
        if ($this->follow_symlinks) {
            $params["follow_symlinks"] = "1";
        }
        // Always send directory[] to the server when we have export dirs.
        // Without this parameter, the server falls back to ABSPATH as the
        // scan root. On managed hosts like wp.com Atomic, ABSPATH points to
        // a shared WordPress core directory (e.g. /wordpress/core/6.9.4/)
        // rather than the site's document root, so the scan would miss
        // wp-content entirely (no plugins, themes, or uploads).
        if (!empty($export_dirs)) {
            $params["directory"] = $export_dirs;
        }
        $paths_pulled_before = $this->get_selected_paths_pulled_before();
        if ($paths_pulled_before !== []) {
            $params["pulled_before"] = $paths_pulled_before;
        }
        ["url" => $url, "params" => $post_data] = $this->build_request("file_index", $cursor, $params);
        $context = new StreamingContext();
        // files-push rejects a document root which does not start with "/",
        // so only such a root yields push exclusions for host plugins.
        $remote_document_root = $this->get_state()->get('preflight.runtime.document_root');
        $remote_document_root = $remote_document_root !== '' && $remote_document_root[0] === '/' ? $remote_document_root : null;

        $context->on_chunk = function ($chunk) use (
            &$cursor,
            &$next_remote_index_is_complete,
            &$chunks_since_save,
            $next_remote_index_file_handle,
            $index_state,
            &$confirmed_entries_count,
            $context,
            $check_windows_names,
            $remote_document_root
        ) {
            if ($this->shutdown_requested) {
                throw new RuntimeException("Shutdown requested");
            }

            if (function_exists("pcntl_signal_dispatch")) {
                pcntl_signal_dispatch();
            }

            $is_streaming_body = !empty($chunk["is_streaming_body"]);
            $chunk_type = $chunk["headers"]["x-chunk-type"] ?? "";

            if ($chunk_type === "index_batch") {
                $items = array_key_exists("index_entry", $chunk)
                    ? [$chunk["index_entry"]]
                    : [];
                foreach ($items as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $path_encoded = $item["path"] ?? "";
                    if (!is_string($path_encoded) || $path_encoded === "") {
                        throw new RuntimeException(
                            "Invalid index batch item: missing path",
                        );
                    }
                    $path = base64_decode($path_encoded, true);
                    if ($path === "" || $path === false) {
                        throw new RuntimeException(
                            "Invalid index batch item: path base64 decode failed",
                        );
                    }
                    foreach ($this->excluded_plugins as $excluded_plugin) {
                        $excluded_source_path = $excluded_plugin['source_path'];
                        if (
                            $excluded_source_path !== null
                            && Utils::path_is_same_as_or_descendant_of($path, $excluded_source_path)
                        ) {
                            // The local index never lists this host plugin, so
                            // emptying or removing its parent directory locally
                            // would make files-push delete or replace the
                            // remote parent with the host plugin inside it.
                            // Record it as apply-runtime records its removals.
                            // The state save which stores a cursor past this
                            // part also stores the path; a stop before that
                            // save replays the part.
                            $document_root_relative_path = $remote_document_root === null
                                ? null
                                : Utils::relative_path_under($excluded_source_path, $remote_document_root);
                            $apply_state = $this->get_state()->apply;
                            if (
                                $document_root_relative_path !== null
                                && $document_root_relative_path !== ''
                                && !in_array($document_root_relative_path, $apply_state->remote_paths_removed_from_local_site, true)
                            ) {
                                $apply_state->remote_paths_removed_from_local_site[] = $document_root_relative_path;
                            }
                            continue 2;
                        }
                    }
                    $windows_unstorable_reason = $check_windows_names ? windows_unstorable_path_reason($path) : null;
                    if ($windows_unstorable_reason !== null) {
                        $quoted_path = json_encode($path, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                        $this->audit_log("WINDOWS UNSTORABLE NAME | skipped {$quoted_path}: {$windows_unstorable_reason}", true);
                        continue;
                    }
                    $ctime = (int) ($item["ctime"] ?? 0);
                    $size = (int) ($item["size"] ?? 0);
                    $type = (string) ($item["type"] ?? "file");

                    $next_remote_index_entry = [
                        "path" => base64_encode($path),
                        "ctime" => $ctime,
                        "size" => $size,
                        "type" => $type,
                    ];
                    if (isset($item["target"]) && is_string($item["target"]) && $item["target"] !== "") {
                        $next_remote_index_entry["target"] = $item["target"]; // already base64-encoded
                    }
                    if (!empty($item["intermediate"])) {
                        $next_remote_index_entry["intermediate"] = true;
                    }
                    if (array_key_exists("empty", $item) && !is_bool($item["empty"])) {
                        throw new RuntimeException(
                            "Invalid index batch item: empty must be a boolean, received "
                            . json_encode($item["empty"]),
                        );
                    }
                    if (isset($item["empty"])) {
                        $next_remote_index_entry["empty"] = $item["empty"];
                    }
                    $next_remote_index_json_line = json_encode(
                        $next_remote_index_entry,
                        JSON_UNESCAPED_SLASHES,
                    );
                    if ($next_remote_index_json_line === false) {
                        continue;
                    }
                    $next_remote_index_bytes_written = fwrite(
                        $next_remote_index_file_handle,
                        $next_remote_index_json_line . "\n"
                    );
                    if ($next_remote_index_bytes_written !== strlen($next_remote_index_json_line) + 1) {
                        throw new RuntimeException("Failed to write to next remote index file (disk full?)");
                    }
                    $this->next_remote_index_entries_counted++;
                }
                if ($is_streaming_body) {
                    return;
                }
                if ($this->next_remote_index_entries_counted > 0) {
                    $this->progress->show_progress_line(
                        "Scanning remote files — " .
                        number_format($this->next_remote_index_entries_counted) . " scanned"
                    );
                } else {
                    $this->progress->show_progress_line("Scanning remote files");
                }
            } elseif ($chunk_type === "progress") {
                $this->handle_progress($chunk, "index");
            } elseif ($chunk_type === "metadata") {
                $this->handle_metadata_chunk($chunk);
            } elseif ($chunk_type === "completion") {
                $next_remote_index_is_complete =
                    ($chunk["headers"]["x-status"] ?? "") === "complete";
                $context->saw_completion = true;
                $context->response_stats = [
                    "status" => $chunk["headers"]["x-status"] ?? null,
                    "entries_processed" =>
                        isset($chunk["headers"]["x-total-entries"])
                            ? (int) $chunk["headers"]["x-total-entries"]
                            : null,
                    "server_time" =>
                        isset($chunk["headers"]["x-time-elapsed"])
                            ? (float) $chunk["headers"]["x-time-elapsed"]
                            : null,
                    "memory_used" =>
                        isset($chunk["headers"]["x-memory-used"])
                            ? (int) $chunk["headers"]["x-memory-used"]
                            : null,
                    "memory_limit" =>
                        isset($chunk["headers"]["x-memory-limit"])
                            ? (int) $chunk["headers"]["x-memory-limit"]
                            : null,
                ];
            } elseif ($chunk_type === "error") {
                try {
                    $this->handle_error_chunk($chunk, "index", $context);
                } catch (RuntimeException $e) {
                    // The exporter flushes completed batches before a fatal
                    // error. Keep those entries when a later command resumes.
                    $cursor = $chunk["headers"]["x-cursor"] ?? $cursor;
                    $index_state->cursor = $cursor;
                    $this->save_state();
                    throw $e;
                }
            }
            if (!$is_streaming_body) {
                if (!fflush($next_remote_index_file_handle)) {
                    throw new RuntimeException("Cannot flush the next remote index before saving its cursor.");
                }
                $byte_offset = ftell($next_remote_index_file_handle);
                if ($byte_offset === false) {
                    throw new RuntimeException("Cannot read the next remote index byte offset after completing a part.");
                }
                $index_state->bytes_written = $byte_offset;
                $confirmed_entries_count = $this->next_remote_index_entries_counted;
                $cursor = $chunk["headers"]["x-cursor"] ?? $cursor;
                $index_state->cursor = $cursor;
                if (++$chunks_since_save >= self::SAVE_STATE_EVERY_N_CHUNKS) {
                    $this->save_state();
                    $chunks_since_save = 0;
                }
            }
        };

        $cursor_before = $cursor;
        $request_start = microtime(true);
        $interrupted = false;
        try {
            $this->fetch_streaming($url, $context, $post_data, "file_index");
        } catch (TransientInterruptionException $e) {
            $this->get_state()->index->cursor = $cursor;
            $this->get_state()->active_resumable_command->completion_state = "partial";
            $this->assert_can_retry_after_interrupted_response(
                "file_index",
                $cursor_before,
                $cursor,
                $e,
            );
            $interrupted = true;
        } finally {
            // Keep complete parts, but remove entries from an interrupted or
            // malformed part. A new process makes the same check when opening.
            $this->next_remote_index_entries_counted = $confirmed_entries_count;
            $truncated = ftruncate($next_remote_index_file_handle, $index_state->bytes_written);
            fclose($next_remote_index_file_handle);
            if (!$truncated) {
                throw new RuntimeException("Cannot discard the unfinished next remote index tail.");
            }
        }
        if ($interrupted) {
            return false;
        }
        $this->get_state()->consecutive_interrupted_responses = 0;
        $wall_time = microtime(true) - $request_start;
        $this->finalize_tuned_request(
            "file_index",
            $wall_time,
            $context->response_stats ?? [],
        );

        $this->get_state()->index->cursor = $next_remote_index_is_complete ? null : $cursor;
        $this->save_state();

        return $next_remote_index_is_complete;
    }

    /**
     * Compare the next remote index with the remote index and build the fetch list.
     */
    private function compare_remote_indexes_and_build_fetch_list(): bool
    {
        if (!file_exists($this->next_remote_index_file)) {
            throw new RuntimeException("Next remote index file not found");
        }

        $file_diff_progress_state = $this->get_state()->diff;
        $remote_path_format = $this->get_state()->remote_path_format();
        $index_diff = FileIndexDiffProcessor::resume(
            $this->remote_index_file,
            $this->next_remote_index_file,
            $file_diff_progress_state->index_diff_cursor,
            static function (string $line) use ($remote_path_format): array {
                return RemoteIndexReader::decode_index_line($line, $remote_path_format);
            }
        );
        $fetch_list_file_handle = null;
        try {
            $fetch_list_file_handle = fopen($this->fetch_list_file, "c+b");
            $fetch_list_file_stat = is_resource($fetch_list_file_handle)
                ? fstat($fetch_list_file_handle)
                : false;
            if (
                !is_resource($fetch_list_file_handle)
                || $file_diff_progress_state->fetch_list_byte_offset < 0
                || $fetch_list_file_stat === false
                || $file_diff_progress_state->fetch_list_byte_offset
                    > $fetch_list_file_stat["size"]
                || !ftruncate(
                    $fetch_list_file_handle,
                    $file_diff_progress_state->fetch_list_byte_offset
                )
                || fseek(
                    $fetch_list_file_handle,
                    $file_diff_progress_state->fetch_list_byte_offset
                ) !== 0
            ) {
                throw new RuntimeException("Failed to resume the fetch list.");
            }
            $this->pull_index_journal->open_and_truncate_to_saved_byte_offset(
                $file_diff_progress_state->pull_index_wal_byte_offset
            );

            if ($file_diff_progress_state->fetch_list_byte_offset === 0) {
                $this->audit_log(
                    "FILE CREATE | {$this->fetch_list_file} | building fetch list",
                );
            } else {
                $this->audit_log(
                    "FILE APPEND | {$this->fetch_list_file} | resuming fetch list build",
                );
            }

            $export_directories = $this->get_export_directories();
            $has_path = $index_diff->next_path();
            while ($has_path) {
                $paths_processed = 0;
                while ($has_path && $paths_processed < 200) {
                    if (function_exists("pcntl_signal_dispatch")) {
                        pcntl_signal_dispatch();
                    }
                    if ($this->shutdown_requested) {
                        break;
                    }

                    $remote_absolute_path = $index_diff->get_path();
                    $transition = $index_diff->get_path_transition();
                    if ($transition === "deleted") {
                        $remote_path_type =
                            $index_diff->get_path_type_in_old_index();
                        // This getter is nullable for `added` transitions. A
                        // null here means the diff contradicts `deleted`.
                        if ($remote_path_type === null) {
                            throw new LogicException(
                                "Deleted remote index path is absent from the prior remote index: {$remote_absolute_path}"
                            );
                        }
                        // The remote index is a union across files-pull path
                        // selections. Keep paths outside this run's selection.
                        $remote_deletion_root = null;
                        $earlier_wp_core_entries = $this->earlier_wp_core_entries(false);
                        if (
                            $this->is_selected_for_pulling(
                                $remote_absolute_path,
                                false,
                                $remote_path_type
                            )
                        ) {
                            $remote_deletion_root =
                                $this->derive_remote_deletion_root_from_sparse_index(
                                    $remote_absolute_path,
                                    $index_diff->get_preceding_path_in_new_index(),
                                    $index_diff->get_following_path_in_new_index(),
                                    $export_directories
                                );
                        } elseif (
                            $this->is_earlier_wp_core_path(
                                $remote_absolute_path,
                                $remote_path_type,
                                $earlier_wp_core_entries,
                                $this->pull_excluded_files_with_path_prefixes
                            )
                        ) {
                            // This path belongs to core that an earlier pull
                            // downloaded, for example from
                            // /wordpress/core/7.1.4 before the site moved to
                            // 7.1.5. Only that core may be removed. The old
                            // ABSPATH can also hold site files, such as
                            // wp-config.php, that must stay.
                            //
                            // For other paths, the deletion root may climb to a
                            // parent directory that has nothing left in the new
                            // index. That climb normally stops at this pull's
                            // export directories, but the old ABSPATH is not
                            // one of them. Left unchecked, the climb would
                            // remove the whole old ABSPATH.
                            $earlier_wp_core_directories = array_merge(
                                ...array_column($earlier_wp_core_entries, "path_prefixes")
                            );
                            $is_in_earlier_wp_core_directory = Utils::path_is_same_as_or_descendant_of(
                                $remote_absolute_path,
                                $earlier_wp_core_directories
                            );
                            if ($is_in_earlier_wp_core_directory) {
                                // Inside the old wp-admin or wp-includes: the
                                // climb may go up to that directory, no further.
                                $remote_deletion_root = $this->derive_remote_deletion_root_from_sparse_index(
                                    $remote_absolute_path,
                                    $index_diff->get_preceding_path_in_new_index(),
                                    $index_diff->get_following_path_in_new_index(),
                                    $earlier_wp_core_directories
                                );
                            } else {
                                // A core file directly in the old ABSPATH, such
                                // as wp-load.php: remove just that file.
                                $remote_deletion_root = $remote_absolute_path;
                            }
                        }
                        if ($remote_deletion_root !== null) {
                            $local_absolute_path =
                                $this->remove_remote_path_locally(
                                    $remote_deletion_root
                                );
                            if ($local_absolute_path === null) {
                                $this->pull_index_journal->record_remote_invalidation(
                                    $remote_absolute_path
                                );
                            } else {
                                $removed_local_path_type =
                                    $remote_deletion_root === $remote_absolute_path
                                        ? $remote_path_type
                                        : "dir";
                                $this->pull_index_journal->record_successful_deletion(
                                    $remote_absolute_path,
                                    $local_absolute_path,
                                    $removed_local_path_type
                                );
                            }
                        }
                    } elseif ($transition !== "unchanged") {
                        // `$next_remote_entry` is the entry for
                        // `$remote_absolute_path`, so its `type` and
                        // `intermediate` fields describe that path.
                        $next_remote_entry =
                            $index_diff->get_entry_in_new_index();
                        $remote_path_type = $next_remote_entry["type"] ?? null;
                        if ($remote_path_type === null) {
                            throw new LogicException(
                                "Remote index path is absent from the next remote index: {$remote_absolute_path}"
                            );
                        }
                        // Intermediate symlinks are recreated from the next
                        // remote index once fetching finishes, never fetched as
                        // symlink chunks. See recreate_intermediate_symlinks().
                        if (
                            empty($next_remote_entry["intermediate"])
                            && $this->is_selected_for_pulling(
                                $remote_absolute_path,
                                true,
                                $remote_path_type
                            )
                        ) {
                            // Preserve-local protects only paths which no earlier
                            // files-pull recorded in the remote index.
                            $preserve_local_skip_reason = $transition === "added"
                                ? $this->should_skip_for_preserve_local(
                                    $remote_absolute_path
                                )
                                : null;
                            if ($preserve_local_skip_reason) {
                                $this->audit_log(
                                    $preserve_local_skip_reason,
                                    true
                                );
                                $this->emit_skip_progress($remote_absolute_path);
                            } else {
                                $this->append_to_fetch_list(
                                    $remote_absolute_path,
                                    $remote_path_type,
                                    (int) ( $next_remote_entry["size"] ?? 0 ),
                                    $fetch_list_file_handle
                                );
                            }
                        }
                    }

                    $has_path = $index_diff->next_path();
                    ++$paths_processed;
                }

                if ($paths_processed === 0) {
                    break;
                }
                if (!fflush($fetch_list_file_handle)) {
                    throw new RuntimeException(
                        "Failed to flush the fetch list."
                    );
                }
                $this->pull_index_journal->flush();
                $fetch_list_byte_offset = ftell(
                    $fetch_list_file_handle
                );
                if (!is_int($fetch_list_byte_offset)) {
                    throw new RuntimeException(
                        "Failed to read the fetch-list byte offset."
                    );
                }
                // Build the three positions in a new object, then replace the
                // saved checkpoint in one assignment. An async signal can save
                // either complete checkpoint.
                $next_file_diff_progress_state = new FileDiffProgressState();
                $next_file_diff_progress_state->index_diff_cursor =
                    $index_diff->get_cursor();
                $next_file_diff_progress_state->fetch_list_byte_offset =
                    $fetch_list_byte_offset;
                $next_file_diff_progress_state->pull_index_wal_byte_offset =
                    $this->pull_index_journal->byte_offset();
                $this->get_state()->diff = $next_file_diff_progress_state;
                $this->save_state();
                if ($paths_processed === 200) {
                    $this->progress->tick_spinner();
                }
            }
        } finally {
            $index_diff->close();
            if (is_resource($fetch_list_file_handle)) {
                fclose($fetch_list_file_handle);
            }
            $this->pull_index_journal->close();
        }

        return !$has_path;
    }

    /**
     * Count newlines in a file using buffered reads.  Much faster than
     * fgets() on large JSONL files because it never allocates per-line
     * strings — just scans raw bytes in 64 KB chunks.
     *
     * @param string $file       Path to the file.
     * @param int    $up_to_byte Stop after this byte offset (-1 = entire file).
     */
    private function count_newlines(string $file, int $up_to_byte = -1): int
    {
        if (!is_file($file)) {
            return 0;
        }
        $handle = fopen($file, "r");
        if (!$handle) {
            return 0;
        }
        $count = 0;
        $chunk_size = 65536;
        $remaining = $up_to_byte >= 0 ? $up_to_byte : PHP_INT_MAX;
        while ($remaining > 0 && !feof($handle)) {
            $data = fread($handle, min($chunk_size, $remaining));
            if ($data === false || $data === '') {
                break;
            }
            $count += substr_count($data, "\n");
            $remaining -= strlen($data);
        }
        fclose($handle);
        return $count;
    }

    /**
     * Byte budget for the JSON path list uploaded to file_fetch.
     */
    private function fetch_request_body_budget(): int
    {
        $budget = $this->tuner instanceof AdaptiveTuner
            ? $this->tuner->get_request_body_budget("file_fetch")
            : null;

        if ($budget !== null) {
            return $budget;
        }

        // Fallback for callers that have not initialized the tuner.
        $max_request = $this->get_state()->get('preflight.limits.max_request_bytes');
        return (int) max(
            256 * 1024,
            min(AdaptiveTuner::REQUEST_BODY_HARD_CAP_BYTES, (int) ($max_request * 0.8)),
        );
    }

    /**
     * Download files from a prepared list.
     *
     * @param string $list_file Path to the JSONL fetch list to process.
     */
    private function fetch_files_from_list(string $list_file): bool
    {
        if (!file_exists($list_file)) {
            return true;
        }

        if (filesize($list_file) === 0) {
            return true;
        }

        // Compute totals once, reconstructing completed paths from the saved cursor.
        $this->progress_reporter->load_file_list($list_file, $this->get_state()->fetch);
        $fetch_state = $this->get_state()->fetch;
        $batch_file = $fetch_state->batch_file;
        $batch_offset = $fetch_state->offset;
        $next_offset = $fetch_state->next_offset;
        $cursor = $fetch_state->cursor;

        $batch_entries = $fetch_state->batch_entries;

        // Reset the batch if the request body budget has dropped below this batch's list size.
        if (
            $batch_file !== null
            && file_exists($batch_file)
            && filesize($batch_file) > $this->fetch_request_body_budget()
        ) {
            @unlink($batch_file);
            $this->audit_log(
                "FILE DELETE | {$batch_file} | larger than the request body budget",
            );
            $batch_file = null;

            // Clear this batch's progress tracking, as it's going to be rebuilt & restarted.
            $this->get_state()->current_file = null;
            $this->get_state()->current_file_bytes = null;
            $this->get_state()->current_css_cursor = null;
        }

        if ($batch_file === null || !file_exists($batch_file)) {
            // A process may stop after removing a completed batch but before saving its next offset.
            $this->progress_reporter->restart_file_batch();
            $batch = $this->prepare_fetch_batch($list_file, $batch_offset);
            if ($batch === null) {
                return true;
            }
            $batch_file = $batch["file"];
            $batch_offset = $batch["offset"];
            $next_offset = $batch["next_offset"];
            $batch_entries = $batch["entries"];
            $cursor = null;
            $fetch_state->offset = $batch_offset;
            $fetch_state->next_offset = $next_offset;
            $fetch_state->batch_file = $batch_file;
            $fetch_state->batch_entries = $batch_entries;
            $fetch_state->cursor = null;
            $this->progress_reporter->checkpoint_file_progress($fetch_state);
            $this->save_state();
        }

        $post_data = [
            "file_list" => new CURLFile(
                $batch_file,
                "application/json",
                "file-list.json",
            ),
        ];

        $complete = $this->fetch_file_batch($post_data, $cursor);
        if (!$complete) {
            return false;
        }

        if (file_exists($batch_file)) {
            @unlink($batch_file);
            $this->audit_log("FILE DELETE | {$batch_file} | fetch batch complete");
        }

        $this->progress_reporter->complete_file_batch($batch_entries);
        $this->get_state()->files_pull_summary->files_pulled += $batch_entries;

        $fetch_state->offset = $next_offset;
        $fetch_state->next_offset = $next_offset;
        $fetch_state->batch_file = null;
        $fetch_state->batch_entries = 0;
        $fetch_state->cursor = null;
        $this->progress_reporter->checkpoint_file_progress($fetch_state);
        $this->save_state();

        return $next_offset >= filesize($list_file);
    }

    /**
     * Builds a JSON batch file listing the next set of paths to download.
     *
     * Reads from the fetch list (pull/fetch-list.jsonl) starting at
     * $offset, accumulating paths into a JSON array until the batch reaches the
     * budget from fetch_request_body_budget().  Always includes at least one
     * path, even if it alone exceeds the budget.
     *
     * The batch file is written to a temp file and intended to be uploaded as
     * the request body for the file_fetch endpoint.
     *
     * @param string $list_file Path to the JSONL fetch list.
     * @param int    $offset    Byte offset into the fetch list file.
     * @return array|null {
     *     Prepared fetch batch, or null if no paths remain.
     *
     *     @type string $file        Temporary batch file path.
     *     @type int    $offset      Byte offset where the batch began.
     *     @type int    $next_offset Byte offset for the next batch.
     *     @type int    $entries     Number of entries in the batch.
     * }
     * @phpstan-return array{file: string, offset: int, next_offset: int, entries: int}|null
     */
    private function prepare_fetch_batch(string $list_file, int $offset): ?array
    {
        $limit = $this->fetch_request_body_budget();

        // Open the fetch list and seek to where the previous batch left off.
        $handle = fopen($list_file, "r");
        if (!$handle) {
            throw new RuntimeException("Failed to open fetch list file");
        }

        if ($offset > 0) {
            fseek($handle, $offset);
        }

        // The output is a temp file containing a JSON array of encoded path
        // records. Paths are arbitrary bytes and cannot appear directly in JSON.
        // These records are uploaded in the file_fetch multipart body.
        $tmp = tempnam(sys_get_temp_dir(), "file-fetch-");
        if ($tmp === false) {
            fclose($handle);
            throw new RuntimeException("Failed to create fetch batch file");
        }
        $out = fopen($tmp, "w");
        if (!$out) {
            fclose($handle);
            @unlink($tmp);
            throw new RuntimeException("Failed to open fetch batch file");
        }

        // Read lines from the fetch list (one JSON entry per line) and
        // accumulate them into the JSON array until we approach the size limit.
        // Each fetch-list entry is a JSON object whose path is base64 encoded.
        $bytes = 0;
        $entries = 0;
        $first = true;
        fwrite($out, "[");
        $bytes = 1;
        while (true) {
            // Remember where this line started so we can rewind if the
            // entry doesn't fit in the current batch.
            $line_start = ftell($handle);
            $line = fgets($handle);
            if ($line === false) {
                break;
            }
            $line = trim($line);
            if ($line === "") {
                continue;
            }
            $decoded = json_decode($line, true);
            if (
                !is_array($decoded)
                || !isset($decoded["path"])
                || !is_string($decoded["path"])
                || $decoded["path"] === ""
            ) {
                continue;
            }
            $json_entry = json_encode(
                ["path" => $this->encode_request_base64($decoded["path"])],
                JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            );
            $prefix = $first ? "" : ",";
            $chunk = $prefix . $json_entry;
            $needed = $bytes + strlen($chunk) + 1; // +1 for closing bracket

            // Would this entry push us over the limit?
            if (!$first && $needed > $limit) {
                // Rewind to the start of this line so the next batch picks it up.
                fseek($handle, $line_start);
                break;
            }
            if ($first && $needed > $limit) {
                // Still write at least one entry even if it exceeds the limit,
                // otherwise we'd loop forever on a single long path.
                if (fwrite($out, $chunk) === false) {
                    throw new RuntimeException("Failed to write fetch batch file (disk full?)");
                }
                $bytes += strlen($chunk);
                $entries++;
                $first = false;
                break;
            }

            if (fwrite($out, $chunk) === false) {
                throw new RuntimeException("Failed to write fetch batch file (disk full?)");
            }
            $bytes += strlen($chunk);
            $entries++;
            $first = false;
        }
        fwrite($out, "]");
        $bytes += 1;

        $next_offset = ftell($handle);
        fclose($handle);
        fclose($out);

        // An empty batch (just "[]") means we've exhausted the fetch list.
        if ($bytes <= 2) {
            @unlink($tmp);
            return null;
        }

        return [
            "file" => $tmp,
            "offset" => $offset,
            "next_offset" => $next_offset,
            "entries" => $entries,
        ];
    }

    /**
     * Append a path to the fetch list file.
     */
    private function append_to_fetch_list(
        string $remote_absolute_path,
        string $remote_path_type,
        int $remote_file_size,
        $fetch_list_file_handle
    ): void
    {
        $fetch_list_json_line = json_encode(
            [
                "path" => base64_encode($remote_absolute_path),
                "size" => $remote_path_type === 'file' ? $remote_file_size : 0,
            ],
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        ) . "\n";
        if (
            fwrite($fetch_list_file_handle, $fetch_list_json_line)
            !== strlen($fetch_list_json_line)
        ) {
            throw new RuntimeException("Failed to write to the fetch list.");
        }
        $this->audit_log(
            "Added to the fetch list: {$remote_absolute_path}",
            false,
        );
    }

    /**
     * Removes a remote deletion root from the mapped local filesystem.
     *
     * @return string|null The mapped local absolute path when it is absent
     *                     after this call, or null when it could not be removed.
     */
    private function remove_remote_path_locally(
        string $remote_deletion_root
    ): ?string {
        if ($remote_deletion_root === "") {
            return null;
        }
        try {
            $local_absolute_path = $this->path_mapper()->remote_path_to_local_path(
                $remote_deletion_root
            );
            // Unlinking a leaf symlink is fine; traversing an external parent is not.
            $this->assert_local_path_within_root(dirname($local_absolute_path));
        } catch (RuntimeException $e) {
            $this->audit_log(
                "Security: refusing to delete invalid path '{$remote_deletion_root}': " . $e->getMessage(),
                true,
            );
            return null;
        }
        if (!file_exists($local_absolute_path) && !LocalLink::is_link($local_absolute_path)) {
            return $local_absolute_path;
        }

        if ($this->remove_local_absolute_path_without_following_symlinks($local_absolute_path)) {
            $this->audit_log("Deleted: {$remote_deletion_root}", false);
            return $local_absolute_path;
        }

        $this->audit_log("Failed to delete: {$remote_deletion_root}", true);
        return null;
    }

    /**
     * Derives the shallowest missing remote path that can be deleted locally.
     *
     * Whenever a path stored in the locally saved remote index is missing from the
     * currently downloaded remote index, we must figure out the blast radius. What
     * exactly was deleted on the remote server? This function answers that
     * question based on the:
     *
     * * original missing path
     * * the nearest path before it in the new index, if any
     * * the nearest path after it in the new index, if any
     * * the list of directories this pull asked the server to index
     *
     * For example:
     *
     *     Saved index:
     *         /srv/site/wp-config.php
     *         /srv/site/wp-content/index.php
     *         /srv/site/wp-content/test.php
     *         /srv/site/wp-settings.php
     *
     *     Newly downloaded index:
     *         /srv/site/wp-config.php
     *         /srv/site/wp-settings.php
     *
     * When we notice `/srv/site/wp-content/index.php` is not in the new index,
     * this function is called with:
     *
     *     derive_remote_deletion_root_from_sparse_index(
     *         missing_remote_path: "/srv/site/wp-content/index.php",
     *         nearest_existing_path_before: "/srv/site/wp-config.php",
     *         nearest_existing_path_after: "/srv/site/wp-settings.php"
     *     )
     *     // returns "/srv/site/wp-content"
     *
     * The neighboring paths show that `/srv` and `/srv/site` still contain files,
     * but neither path is within `/srv/site/wp-content`.
     *
     * However, a path can also be missing because this pull never asked about it.
     * Run with `--only /srv/site/wp-config.php`, the pull sends that one path, so
     * deleting the file leaves the new index empty and there are no neighbors to
     * reason from. Nothing then shows that `/srv` and `/srv/site` still hold
     * files, and the climb would return `/srv` and delete everything under it.
     *
     * $export_directories stops that. The climb never rises above the export
     * directory holding the missing path, because the new index describes what
     * lies under those directories and says nothing about their parents. An
     * empty list stops nothing.
     *
     * @param string      $missing_remote_path           Previously recorded path that is now missing.
     * @param string|null $nearest_existing_path_before  Nearest existing path before the missing path, if any.
     * @param string|null $nearest_existing_path_after   Nearest existing path after the missing path, if any.
     * @param string[]    $export_directories            get_export_directories(): what this pull asked the server to index.
     *
     * @return string The shallowest missing parent, or the original path when every parent still contains an entry.
     */
    private function derive_remote_deletion_root_from_sparse_index(
        string $missing_remote_path,
        ?string $nearest_existing_path_before,
        ?string $nearest_existing_path_after,
        array $export_directories
    ): string {
        // Use an invalid path that cannot match any validated remote path so
        // both comparisons below always receive strings.
        if (null === $nearest_existing_path_before) {
            $nearest_existing_path_before = "/\0/";
        }
        if (null === $nearest_existing_path_after) {
            $nearest_existing_path_after = "/\0/";
        }
        $missing_remote_path_components = wp_unix_path_segments($missing_remote_path);
        $remote_parent_components = [];
        $remote_parent_component_count = count($missing_remote_path_components) - 1;
        // With --follow-symlinks the pull also indexes wherever a link inside an
        // export directory points, and that can be anywhere on the remote machine.
        // No export directory sits above such a path, and nothing here can tell
        // where its tree starts, so only a path that does sit under one stops early.
        // Stopping the rest early would leave a deleted target tree half removed,
        // its emptied directories still on disk.
        $stop_at_export_directory = $export_directories !== []
            && Utils::path_is_same_as_or_descendant_of($missing_remote_path, $export_directories);
        // Find the shallowest parent absent from both neighboring entries.
        for ($component_index = 0; $component_index < $remote_parent_component_count; ++$component_index) {
            $remote_parent_components[] = $missing_remote_path_components[$component_index];
            $path_prefix = wp_join_unix_paths("/", ...$remote_parent_components);
            // A parent above every export directory proves nothing: the next remote
            // index never covered it, so its absence does not confirm deletion.
            if (
                $stop_at_export_directory
                && !Utils::path_is_same_as_or_descendant_of($path_prefix, $export_directories)
            ) {
                continue;
            }
            if (
                !Utils::path_is_same_as_or_descendant_of(
                    $nearest_existing_path_before,
                    $path_prefix,
                )
                && !Utils::path_is_same_as_or_descendant_of(
                    $nearest_existing_path_after,
                    $path_prefix,
                )
            ) {
                return $path_prefix;
            }
        }
        // Every parent still has an entry in the new index, so only the
        // original missing entry should be deleted.
        return $missing_remote_path;
    }

    /**
     * Remove a local absolute path recursively without traversing symlink targets.
     *
     * @return bool Whether nothing remains; the audit log records why otherwise.
     */
    private function remove_local_absolute_path_without_following_symlinks(
        string $local_absolute_path
    ): bool {
        // A trailing slash makes is_link() inspect a directory link's target.
        $local_absolute_path = Utils::trim_right_slash($local_absolute_path, Utils::native_path_format());
        if (!LocalLink::is_link($local_absolute_path) && is_dir($local_absolute_path)) {
            $this->assert_local_path_within_root($local_absolute_path);
        }
        try {
            Utils::remove_without_following_links($local_absolute_path);
        } catch (RuntimeException $removal_failure) {
            $this->audit_log($removal_failure->getMessage(), true);
            return false;
        }
        return true;
    }

    /**
     * Download SQL from remote.
     *
     * @param bool $starts_mysql_output Whether to clear an older target position before reading SQL.
     */
    private function fetch_sql(bool $starts_mysql_output = false): void
    {
        $cursor = $this->get_state()->active_resumable_command->remote_cursor ?? null;
        $complete = false;
        $mode = $this->sql_output_mode;

        // ── Set up write strategy based on output mode ──────────────

        $sql_handle = null;
        $mysql_conn = null;
        $spatial_srid_guard = null;
        $sql_bytes_written = 0;
        $sql_buffer = "";
        $session_setup_file = wp_join_unix_paths(
            $this->state_dir,
            "db-session-setup.sql",
        );

        if ($mode === "file") {
            $sql_file = wp_join_unix_paths($this->state_dir, "db.sql");

            // Crash recovery: if SQL file is larger than expected, truncate it.
            // This happens if we crashed after writing but before saving the new cursor.
            $tracked_bytes = $this->get_state()->sql_bytes ?? null;
            if ($tracked_bytes !== null && file_exists($sql_file)) {
                $actual_size = filesize($sql_file);
                if ($actual_size > $tracked_bytes) {
                    $this->audit_log(
                        sprintf(
                            "CRASH RECOVERY | Truncating db.sql from %d to %d bytes",
                            $actual_size,
                            $tracked_bytes,
                        ),
                        true,
                    );
                    $handle = fopen($sql_file, "r+");
                    if ($handle) {
                        ftruncate($handle, $tracked_bytes);
                        fclose($handle);
                    }
                }
            }

            $sql_bytes_written = file_exists($sql_file) ? filesize($sql_file) : 0;

            // Open in write mode if no cursor (starting fresh), append mode if resuming
            $sql_handle = fopen($sql_file, $cursor ? "a" : "w");
            if (!$sql_handle) {
                throw new RuntimeException("Cannot open SQL file: {$sql_file}");
            }

        } elseif ($mode === "stdout") {
            $sql_bytes_written = $this->get_state()->sql_bytes ?? 0;

        } elseif ($mode === "mysql") {
            $sql_bytes_written = $this->get_state()->sql_bytes ?? 0;
            $mysql_target = [
                "engine" => "mysql",
                "host" => $this->mysql_host ?? "127.0.0.1",
                "port" => $this->mysql_port ?? 3306,
                "user" => $this->mysql_user ?? "root",
                "pass" => $this->mysql_password ?? "",
                "db" => $this->mysql_database,
                "use_host_port" => $this->mysql_port === null,
            ];
            [$mysql_conn, $mysql_connection_label] = $this->create_target_database_connection(
                $mysql_target,
                false,
                'db-pull',
            );
            if ($this->max_allowed_packet === null) {
                $packet_result = $mysql_conn->query(
                    "SELECT @@max_allowed_packet AS max_allowed_packet"
                );
                $this->max_allowed_packet = (int) $packet_result->fetchColumn();
                $packet_result->closeCursor();
            }
            $spatial_srid_guard = new SpatialSridGuard(
                $mysql_conn,
                (string) ( $this->get_state()->get('preflight.database.version') ?? '' ),
                $this->source_uses_spatial_reference_definitions(),
                $mysql_connection_label,
            );
            if ($starts_mysql_output) {
                // Keep the mysql-start stage until the old target position is gone.
                // If this process stops before save_state(), the next process
                // deletes that position again instead of treating it as current.
                $this->reset_database_import_position($mysql_conn);
                $cursor = null;
                $this->get_state()->active_resumable_command->current_stage = "sql";
                $this->get_state()->active_resumable_command->remote_cursor = null;
                $this->save_state();
            } else {
                $target_position = $this->read_database_import_position(
                    $mysql_conn,
                    hash("sha256", $this->remote_reprint_api_url),
                    "db-pull",
                );
                $cursor = $target_position["source_cursor"] ?? null;
                if ($cursor !== null) {
                    $this->assert_mysql_import_can_repeat_next_group(
                        $mysql_conn,
                        $cursor,
                        "db-pull",
                    );
                }
            }
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

            if ($cursor !== null) {
                $session_setup_sql = @file_get_contents($session_setup_file);
                if ($session_setup_sql === false || trim($session_setup_sql) === "") {
                    throw new RuntimeException(
                        "Cannot continue db-pull because db-session-setup.sql is missing or empty. " .
                        "Run db-pull --abort and start again.",
                    );
                }
                $mysql_conn->exec($session_setup_sql);
                $this->audit_log(
                    "SQL OUTPUT mysql | ran saved session setup after reconnect",
                    true,
                );
            }

            $this->get_state()->active_resumable_command->remote_cursor = null;
            $this->save_state();

            $this->audit_log(
                "SQL OUTPUT mysql | connected via multi_query(): " .
                "{$mysql_target['user']}@{$mysql_target['host']}:{$mysql_target['port']}/{$mysql_target['db']}",
                true,
            );
        }

        // Count SQL statements during download for db-apply progress reporting.
        $query_stream = class_exists('WP_MySQL_Naive_Query_Stream')
            ? new \WP_MySQL_Naive_Query_Stream()
            : null;
        $sql_stats_file = wp_join_unix_paths($this->pull_state_directory, "sql-stats.json");
        $sql_statements_counted = (int) ($this->get_state()->sql_statements_counted ?? 0);

        // Log current progress at start of request
        $has_cursor = $cursor !== null;
        $this->audit_log(
            sprintf(
                "START SQL REQUEST | mode=%s | cursor=%s | bytes_written=%s",
                $mode,
                $has_cursor ? "YES" : "NO",
                number_format($sql_bytes_written) . " bytes",
            ),
            false,
        );

        $durable_mysql_cursor = $cursor;
        $caught_exception = null;
        $buffer_not_flushed = "";
        $chunks_since_save = 0;
        try {
            if ($mode === "mysql") {
                $this->audit_log(
                    "SKIPPING SOURCE TABLES IF PRESENT | " . self::DATABASE_IMPORT_POSITION_TABLE_PREFIX . "*",
                    true,
                );
            }
            while (!$complete) {
                $params = $this->get_tuned_params("sql_chunk");
                $params["skip_tables"] = [self::DATABASE_IMPORT_POSITION_TABLE];
                ["url" => $url, "params" => $post_data] = $this->build_request("sql_chunk", $cursor, $params);

                $context = new StreamingContext();
                $remote_sql_error = null;
                $context->on_chunk = function ($chunk) use (
                    $mode,
                    &$cursor,
                    &$complete,
                    &$sql_handle,
                    $mysql_conn,
                    &$sql_buffer,
                    $spatial_srid_guard,
                    $session_setup_file,
                    &$sql_bytes_written,
                    $context,
                    $query_stream,
                    &$sql_statements_counted,
                    &$chunks_since_save,
                    &$remote_sql_error,
                    &$durable_mysql_cursor
                ) {
                    // Check if shutdown was requested
                    if ($this->shutdown_requested) {
                        throw new RuntimeException("Shutdown requested");
                    }

                    // Allow signal handlers to run
                    if (function_exists("pcntl_signal_dispatch")) {
                        pcntl_signal_dispatch();
                    }

                    $chunk_type = $chunk["headers"]["x-chunk-type"] ?? "";
                    if ($chunk_type === "sql_session_setup") {
                        $session_setup_sql = $chunk["body"];
                        $session_setup_tmp_file = $session_setup_file . ".tmp";
                        $written = file_put_contents(
                            $session_setup_tmp_file,
                            $session_setup_sql,
                        );
                        if (
                            $written !== strlen($session_setup_sql)
                            || !rename($session_setup_tmp_file, $session_setup_file)
                        ) {
                            throw new RuntimeException(
                                "Cannot save MySQL session setup to db-session-setup.sql",
                            );
                        }
                        return;
                    }

                    $cursor = $chunk["headers"]["x-cursor"] ?? $cursor;

                    if ($chunk_type === "sql") {
                        $query_complete = ($chunk["headers"]["x-query-complete"] ?? "1") === "1";
                        $data = $chunk["body"];

                        switch ($mode) {
                            case "file":
                                $bytes = fwrite($sql_handle, $data);
                                if ($bytes === false || $bytes !== strlen($data)) {
                                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Byte counts are CLI text.
                                    throw new RuntimeException(
                                        "SQL write failed: wrote " . ($bytes === false ? "0" : $bytes) .
                                        "/" . strlen($data) . " bytes (disk full?)"
                                    );
                                }
                                $sql_bytes_written += $bytes;
                                if ($query_complete) {
                                    if ($cursor === null) {
                                        throw new RuntimeException(
                                            "The source returned a complete SQL group without a cursor.",
                                        );
                                    }
                                    // Preserve the same groups which direct MySQL
                                    // output executes. The comment is harmless SQL;
                                    // db-apply gets the next byte offset and
                                    // exporter cursor from it.
                                    $marker = "\n" . self::SQL_GROUP_MARKER . $cursor . "\n";
                                    $marker_bytes = fwrite($sql_handle, $marker);
                                    if ($marker_bytes === false || $marker_bytes !== strlen($marker)) {
                                        // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Byte counts are CLI text.
                                        throw new RuntimeException(
                                            "SQL marker write failed: wrote " .
                                            ($marker_bytes === false ? "0" : $marker_bytes) .
                                            "/" . strlen($marker) . " bytes (disk full?)"
                                        );
                                        // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
                                    }
                                    $sql_bytes_written += $marker_bytes;
                                }
                                break;

                            case "stdout":
                                $bytes = @fwrite(STDOUT, $data);
                                if ($bytes === false) {
                                    // Broken pipe — save state and exit cleanly so the
                                    // pipe reader (e.g. `mysql`) can finish on its own.
                                    $this->save_state();
                                    $this->write_progress_file();
                                    exit(0);
                                }
                                $sql_bytes_written += $bytes;
                                break;

                            case "mysql":
                                $sql_buffer .= $data;
                                $sql_bytes_written += strlen($data);

                                if ($query_complete) {
                                    if ($cursor === null) {
                                        throw new RuntimeException(
                                            "The source returned a complete SQL group without a cursor.",
                                        );
                                    }
                                    $this->execute_database_import_group(
                                        $mysql_conn,
                                        $sql_buffer,
                                        hash("sha256", $this->remote_reprint_api_url),
                                        $cursor,
                                        null,
                                        'mysql',
                                        null,
                                        $spatial_srid_guard,
                                    );
                                    $durable_mysql_cursor = $cursor;
                                    $sql_buffer = "";
                                }
                                break;
                        }

                        // Save local progress every 50 SQL parts, but only after
                        // this part's file bytes or target transaction. Direct
                        // MySQL keeps its resume position only in the target.
                        ++$chunks_since_save;
                        if (
                            $chunks_since_save >= self::SAVE_STATE_EVERY_N_CHUNKS
                            && $sql_buffer === ""
                        ) {
                            if ($sql_handle && !fflush($sql_handle)) {
                                throw new RuntimeException(
                                    "Cannot flush db.sql before saving its cursor.",
                                );
                            }
                            $this->get_state()->active_resumable_command->remote_cursor =
                                $mode === "mysql" ? null : $cursor;
                            $this->get_state()->sql_bytes = $sql_bytes_written;
                            $this->get_state()->sql_statements_counted = $sql_statements_counted;
                            $this->save_state();
                            $chunks_since_save = 0;
                        }

                        if ($query_stream) {
                            $query_stream->append_sql($data);
                            $this->count_complete_queries(
                                $query_stream,
                                $sql_statements_counted,
                            );
                        }
                        // Show download progress on the TTY progress line.
                        // The bytes accumulate across chunks and requests.
                        // Include estimated total from db-index when available,
                        // but only if the estimate is larger than what we've
                        // already downloaded — INFORMATION_SCHEMA estimates
                        // can be wildly off (e.g. 7 KB for a 22 MB dump).
                        $db_bytes_est = (int) ($this->get_state()->db_index->bytes ?? 0);
                        $est_is_useful = $db_bytes_est > $sql_bytes_written;
                        $sql_fraction = $est_is_useful
                            ? $sql_bytes_written / $db_bytes_est
                            : null;
                        $sql_progress = $this->format_bytes($sql_bytes_written);
                        if ($est_is_useful) {
                            $sql_progress .= " / " . $this->format_bytes($db_bytes_est);
                        }
                        $this->progress->show_progress_line($sql_progress, $sql_fraction);
                        $this->output_progress([
                            'command' => 'db-pull',
                            'phase' => 'sql',
                            'message' => 'Downloading SQL dump',
                            'progress' => $this->database_pull_progress_details(
                                $cursor,
                                $sql_bytes_written
                            ),
                        ]);

                    } elseif ($chunk_type === "progress") {
                        $this->handle_progress($chunk, "sql");
                    } elseif ($chunk_type === "completion") {
                        $complete =
                            ($chunk["headers"]["x-status"] ?? "") ===
                            "complete";
                        $context->saw_completion = true;
                        $context->response_stats = [
                            "status" => $chunk["headers"]["x-status"] ?? null,
                            "sql_bytes" =>
                                isset($chunk["headers"]["x-sql-bytes"])
                                    ? (int) $chunk["headers"]["x-sql-bytes"]
                                    : null,
                            "server_time" =>
                                isset($chunk["headers"]["x-time-elapsed"])
                                    ? (float) $chunk["headers"]["x-time-elapsed"]
                                    : null,
                            "memory_used" =>
                                isset($chunk["headers"]["x-memory-used"])
                                    ? (int) $chunk["headers"]["x-memory-used"]
                                    : null,
                            "memory_limit" =>
                                isset($chunk["headers"]["x-memory-limit"])
                                    ? (int) $chunk["headers"]["x-memory-limit"]
                                    : null,
                        ];
                        $this->output_progress(
                            [
                                "phase" => "sql",
                                "status" =>
                                    $chunk["headers"]["x-status"] ?? "unknown",
                                "batches_processed" =>
                                    (int) ($chunk["headers"][
                                        "x-batches-processed"
                                    ] ?? 0),
                            ],
                            true,
                        );
                    } elseif ($chunk_type === "error") {
                        $this->handle_error_chunk($chunk, "sql", $context);
                        $error_data = json_decode($chunk["body"] ?? "", true);
                        $remote_sql_error = is_array($error_data) &&
                            is_string($error_data["message"] ?? null) &&
                            $error_data["message"] !== ""
                                ? $error_data["message"]
                                : "The source returned a database export error without a message.";
                    }
                };

                $cursor_before = $mode === "mysql" ? $durable_mysql_cursor : $cursor;
                $request_start = microtime(true);
                try {
                    $this->fetch_streaming($url, $context, $post_data, "sql_chunk");
                } catch (TransientInterruptionException $e) {
                    if ($remote_sql_error !== null) {
                        throw new RuntimeException(
                            "The source could not export the database: {$remote_sql_error}",
                        );
                    }
                    // The source may stop after complete SQL parts but before
                    // completion. File/stdout output can retain complete parts.
                    // MySQL can retain only committed groups: sql_buffer may
                    // contain an unfinished group which the next process must
                    // request again from the target's saved position.
                    if ($sql_handle && !fflush($sql_handle)) {
                        throw new RuntimeException("Cannot flush db.sql before saving its cursor.");
                    }
                    $this->get_state()->active_resumable_command->remote_cursor =
                        $mode === "mysql" ? null : $cursor;
                    $this->get_state()->sql_bytes = $sql_bytes_written;
                    $this->get_state()->sql_statements_counted = $sql_statements_counted;
                    $this->get_state()->active_resumable_command->completion_state = "partial";
                    $this->assert_can_retry_after_interrupted_response(
                        "sql_chunk",
                        $cursor_before,
                        $mode === "mysql" ? $durable_mysql_cursor : $cursor,
                        $e,
                    );
                    $retry_log = "SQL RETRY | requesting again from the durable cursor | mode={$mode}";
                    if ($sql_buffer !== "") {
                        $retry_log .= " | buffered_sql=" . strlen($sql_buffer) . " bytes";
                    }
                    $this->audit_log($retry_log, true);
                    continue;
                }
                if ($remote_sql_error !== null) {
                    throw new RuntimeException(
                        "The source could not export the database: {$remote_sql_error}",
                    );
                }
                $this->get_state()->consecutive_interrupted_responses = 0;
                $wall_time = microtime(true) - $request_start;
                $this->finalize_tuned_request(
                    "sql_chunk",
                    $wall_time,
                    $context->response_stats ?? [],
                );

                // Save the file cursor, or only progress for direct MySQL output.
                if ($sql_handle && !fflush($sql_handle)) {
                    throw new RuntimeException(
                        "Cannot flush db.sql before saving its cursor.",
                    );
                }

                $this->get_state()->active_resumable_command->remote_cursor =
                    $mode === "mysql" ? null : $cursor;
                // Clear sql_bytes when complete, otherwise save current position
                $this->get_state()->sql_bytes = $complete ? null : $sql_bytes_written;
                $this->save_state();
            }

            // Count any statement completed by the end of the download.
            if ($query_stream) {
                $query_stream->mark_input_complete();
                $this->count_complete_queries(
                    $query_stream,
                    $sql_statements_counted,
                );

                // Save statement count for db-apply progress reporting
                if ($sql_statements_counted > 0) {
                    file_put_contents(
                        $sql_stats_file,
                        json_encode(["statements_total" => $sql_statements_counted]) . "\n",
                    );
                    $this->audit_log(
                        sprintf(
                            "SQL STATS | %d statements counted during download",
                            $sql_statements_counted,
                        ),
                        false,
                    );
                }
            }
        } catch (\Throwable $e) {
            $caught_exception = $e;
            throw $e;
        } finally {
            if ($sql_handle) {
                fclose($sql_handle);
            }
            if ($mysql_conn) {
                $pending = $sql_buffer;
                $mysql_conn->close();
                $mysql_conn = null;
                if ($pending !== "") {
                    if ($caught_exception !== null) {
                        $this->audit_log(
                            "DISCARDED INCOMPLETE SQL | " . strlen($pending) .
                            " bytes | the next process will request them again from the saved target position",
                            true,
                        );
                    } else {
                        $buffer_not_flushed = $pending;
                    }
                }
            }
        }

        if ($buffer_not_flushed !== "") {
            throw new RuntimeException(
                "Buffered SQL was never executed (" . strlen($buffer_not_flushed) .
                " bytes) — incomplete export?"
            );
        }
    }

    /**
     * Builds database-download counters from the exporter cursor without reading an index.
     *
     * @param string|null $cursor Base64-encoded exporter cursor.
     * @param int         $sql_bytes_written SQL bytes written by this pull.
     * @return array<string,mixed> Stable progress-screen details.
     */
    private function database_pull_progress_details(
        ?string $cursor,
        int $sql_bytes_written
    ): array {
        $progress = ProgressReporter::EMPTY_DETAILS;
        $progress['bytes'] = [
            'done' => $sql_bytes_written,
            // INFORMATION_SCHEMA only supplies a rough estimate,
            // so machine output does not present it as a total.
            'total' => null,
        ];

        $cursor_json = $cursor === null ? false : base64_decode($cursor, true);
        $cursor_data = $cursor_json === false ? null : json_decode($cursor_json, true);
        $database_progress = is_array($cursor_data)
            ? ( $cursor_data['progress'] ?? null )
            : null;
        $tables = is_array($database_progress)
            ? ( $database_progress['tables'] ?? null )
            : null;
        if (
            is_array($tables)
            && isset($tables['done'], $tables['total'])
            && is_numeric($tables['done'])
            && is_numeric($tables['total'])
        ) {
            $progress['items'] = [
                'unit' => 'tables',
                'done' => (int) $tables['done'],
                'total' => (int) $tables['total'],
            ];
        }

        $current_table = is_array($database_progress)
            ? ( $database_progress['current_table'] ?? null )
            : null;
        if (
            !is_array($current_table)
            || !is_string($current_table['name'] ?? null)
            || !is_numeric($current_table['rows_done'] ?? null)
        ) {
            return $progress;
        }

        $progress['current_table'] = [
            'name' => $current_table['name'],
            'rows_done' => (int) $current_table['rows_done'],
            'rows_total' => isset($current_table['rows_total']) && is_numeric($current_table['rows_total'])
                ? (int) $current_table['rows_total']
                : null,
            'rows_total_is_estimate' => true,
        ];
        return $progress;
    }

    private function source_uses_spatial_reference_definitions(): ?bool
    {
        $value = $this->get_state()->get(
            'preflight.database.uses_spatial_reference_definitions'
        );
        if ($value === null || is_bool($value)) {
            return $value;
        }
        throw new RuntimeException(
            'Source preflight returned an invalid spatial reference rule mode.'
        );
    }

    private function lock_database_import_target(
        DatabaseConnection $database,
        string $database_name,
        string $command
    ): void {
        // A query may keep running in MySQL briefly after its PHP process is
        // killed. The next process waits here before reading or changing the
        // saved cursor, so the two processes cannot write at the same time.
        $lock_name = "reprint-db-pull-" . substr(
            hash("sha256", $database_name),
            0,
            40,
        );
        $lock_result = $database->query(
            'SELECT GET_LOCK(?, 60)',
            [$lock_name]
        );
        $lock_acquired = $lock_result->fetchColumn();
        $lock_result->closeCursor();
        if ((int) $lock_acquired !== 1) {
            throw new RuntimeException(
                "Another {$command} process is still writing to the target. Try again after it stops.",
            );
        }
    }

    private function create_database_import_position_table(DatabaseConnection $database): void
    {
        $table = self::DATABASE_IMPORT_POSITION_TABLE;
        $create_table_sql = "CREATE TABLE IF NOT EXISTS `{$table}` (" .
            "`id` TINYINT UNSIGNED NOT NULL PRIMARY KEY," .
            "`source_hash` CHAR(64) CHARACTER SET ascii NOT NULL," .
            "`source_cursor` MEDIUMTEXT NOT NULL," .
            "`file_byte_offset` BIGINT UNSIGNED NULL" .
            ") ENGINE=InnoDB";
        $database->exec($create_table_sql);
    }

    /**
     * Removes the target cursor before a new database import starts.
     *
     * @param DatabaseConnection $database Open target connection.
     */
    private function reset_database_import_position(DatabaseConnection $database): void
    {
        $table = self::DATABASE_IMPORT_POSITION_TABLE;
        $spatial_staging_table = self::DATABASE_IMPORT_SPATIAL_STAGING_TABLE;
        $database->exec("DROP TABLE IF EXISTS `{$spatial_staging_table}`");
        $query = "DELETE FROM `{$table}` WHERE `id` = 1";
        $database->exec($query);
    }

    /**
     * Reads the position saved after the last complete SQL group.
     *
     * @param DatabaseConnection $database Open target connection.
     *
     * @return array|null {
     *     The saved position, or null before the first committed group.
     *
     *     @type string   $source_cursor    Exporter cursor after the group.
     *     @type int|null $file_byte_offset First db.sql byte after the group marker.
     * }
     */
    private function read_database_import_position(
        DatabaseConnection $database,
        string $source_hash,
        string $command
    ): ?array {
        $table = self::DATABASE_IMPORT_POSITION_TABLE;
        // No row means this target has not committed an SQL group for the
        // current import yet, so its reader starts from the beginning.
        $query = "SELECT `source_hash`, `source_cursor`, `file_byte_offset` " .
            "FROM `{$table}` WHERE `id` = 1";
        $result = $database->query($query);
        $row = $result->fetch(PDO::FETCH_ASSOC);
        $result->closeCursor();
        if (!$row) {
            return null;
        }
        // A different source hash describes different SQL. Its cursor cannot
        // tell either the HTTP reader or db.sql reader where to continue.
        if (!hash_equals($source_hash, $row["source_hash"])) {
            throw new RuntimeException(
                "The target contains an unfinished import from different SQL. " .
                "Finish that import or run {$command} --abort before starting this one.",
            );
        }

        $file_byte_offset = null;
        if ($row["file_byte_offset"] !== null) {
            $file_byte_offset = filter_var($row["file_byte_offset"], FILTER_VALIDATE_INT);
            if ($file_byte_offset === false || $file_byte_offset < 0) {
                throw new RuntimeException(
                    "The target database contains an invalid db.sql byte offset for {$command}. " .
                    "Run {$command} --abort to start again.",
                );
            }
        }
        return [
            "source_cursor" => $row["source_cursor"],
            "file_byte_offset" => $file_byte_offset,
        ];
    }

    /**
     * Saves the next SQL-group position inside the target transaction.
     *
     * @param DatabaseConnection $database Open target connection.
     */
    private function save_database_import_position(
        DatabaseConnection $database,
        string $source_hash,
        string $next_cursor,
        ?int $next_file_byte_offset
    ): void {
        $table = self::DATABASE_IMPORT_POSITION_TABLE;
        $database->execute(
            "REPLACE INTO `{$table}` " .
            "(`id`, `source_hash`, `source_cursor`, `file_byte_offset`) VALUES (1, ?, ?, ?)",
            [$source_hash, $next_cursor, $next_file_byte_offset],
        );
    }

    private function remove_database_import_position_table(DatabaseConnection $database): void
    {
        $table = self::DATABASE_IMPORT_POSITION_TABLE;
        $query = "DROP TABLE IF EXISTS `{$table}`";
        $database->exec($query);
    }

    /** Checks whether a stopped MySQL import can safely repeat its next SQL group. */
    private function assert_mysql_import_can_repeat_next_group(
        DatabaseConnection $database,
        string $exporter_cursor,
        string $command
    ): void {
        // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- MySQL errors and table names are CLI text, not HTML.
        // The cursor is base64-encoded JSON produced by the exporter. We need
        // its current table to decide whether an interrupted query can be run again.
        $cursor_json = base64_decode($exporter_cursor, true);
        $cursor_data = $cursor_json === false ? null : json_decode($cursor_json, true);
        if (!is_array($cursor_data)) {
            throw new RuntimeException(
                "MySQL contains a {$command} position that Reprint cannot read. " .
                "Run {$command} --abort to start again."
            );
        }

        if (($cursor_data["state"] ?? null) === "next_table") {
            // The previous table is finished. The next group replaces the next
            // table, so it cannot repeat an INSERT in the previous MyISAM table.
            return;
        }

        $current_table = $cursor_data["current_table"] ?? null;
        if ($current_table === null) {
            // This cursor sits outside a table's row stream, so there cannot be
            // a partly applied INSERT for a table to inspect.
            return;
        }
        if (!is_string($current_table) || $current_table === "") {
            throw new RuntimeException(
                "MySQL contains a {$command} position with an invalid table name. " .
                "Run {$command} --abort to start again."
            );
        }

        // The saved cursor comes before any SQL that was still running when
        // the process stopped. Check the target table before repeating that SQL.
        $table_result = $database->query(
            "SELECT `TABLES`.`TABLE_TYPE` AS `table_type`, " .
            "`TABLES`.`ENGINE` AS `engine`, `ENGINES`.`TRANSACTIONS` AS `supports_transactions` " .
            "FROM `INFORMATION_SCHEMA`.`TABLES` AS `TABLES` " .
            "LEFT JOIN `INFORMATION_SCHEMA`.`ENGINES` AS `ENGINES` " .
            "ON `ENGINES`.`ENGINE` = `TABLES`.`ENGINE` " .
            "WHERE `TABLES`.`TABLE_SCHEMA` = DATABASE() " .
            "AND BINARY `TABLES`.`TABLE_NAME` = BINARY ?",
            [$current_table]
        );
        $table = $table_result->fetch(PDO::FETCH_ASSOC);
        $table_result->closeCursor();
        if ($table === false) {
            throw new RuntimeException(
                "Cannot continue {$command} because target table `{$current_table}` is missing. " .
                "Run {$command} --abort to rebuild the target."
            );
        }
        $engine = $table['engine'];
        if ($table['table_type'] === "VIEW" || $table['supports_transactions'] === "YES") {
            // InnoDB rolls back an interrupted statement, so repeating it
            // starts from the same rows that existed at the saved cursor. Views
            // do not need the non-transactional table key check below.
            return;
        }

        if ( ( $cursor_data["state"] ?? null ) === "stage_oversized_spatial" ) {
            // No INSERT for this source row has been emitted in this phase.
            // Only the transactional helper table has changed. Each chunk has
            // its own primary key, so replay replaces it instead of appending it.
            return;
        }

        // Large text and binary values append pieces directly to the target
        // row. A non-transactional table may keep one piece, so repeating that
        // UPDATE could append those bytes twice. Spatial pieces go into a
        // separate staging rows keyed by chunk number, and the final
        // INSERT reads the complete value and is safe to repeat.
        $has_direct_oversized_update = false;
        foreach ($cursor_data["oversized_queue"] ?? [] as $oversized_value) {
            if (
                !is_array($oversized_value) ||
                !array_key_exists("spatial_staging_id", $oversized_value)
            ) {
                $has_direct_oversized_update = true;
                break;
            }
        }
        if ($has_direct_oversized_update) {
            throw new RuntimeException(
                "Cannot continue {$command} in target table `{$current_table}` because {$engine} may have " .
                "already appended part of a large value. Run {$command} --abort to rebuild the target."
            );
        }

        // MyISAM may keep the first rows from an interrupted INSERT. The dump's
        // ON DUPLICATE KEY no-op makes repeating those rows safe only when a
        // non-null unique key can identify them.
        $key_result = $database->query(
            "SELECT `STATISTICS`.`INDEX_NAME` " .
            "FROM `INFORMATION_SCHEMA`.`STATISTICS` AS `STATISTICS` " .
            "INNER JOIN `INFORMATION_SCHEMA`.`COLUMNS` AS `COLUMNS` " .
            "ON `COLUMNS`.`TABLE_SCHEMA` = `STATISTICS`.`TABLE_SCHEMA` " .
            "AND `COLUMNS`.`TABLE_NAME` = `STATISTICS`.`TABLE_NAME` " .
            "AND `COLUMNS`.`COLUMN_NAME` = `STATISTICS`.`COLUMN_NAME` " .
            "WHERE `STATISTICS`.`TABLE_SCHEMA` = DATABASE() " .
            "AND BINARY `STATISTICS`.`TABLE_NAME` = BINARY ? " .
            "AND `STATISTICS`.`NON_UNIQUE` = 0 " .
            "GROUP BY `STATISTICS`.`INDEX_NAME` " .
            "HAVING SUM(`COLUMNS`.`IS_NULLABLE` = 'YES') = 0 LIMIT 1",
            [$current_table]
        );
        $has_replay_key = $key_result->fetchColumn() !== false;
        $key_result->closeCursor();
        if (!$has_replay_key) {
            throw new RuntimeException(
                "Cannot continue {$command} in target table `{$current_table}` because {$engine} may have " .
                "kept some rows from an interrupted INSERT, and the table has no non-null unique key " .
                "that can identify them. Run {$command} --abort to rebuild the target."
            );
        }

        // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
    }

    /** Count complete SQL queries waiting in the stream. */
    private function count_complete_queries(
        \WP_MySQL_Naive_Query_Stream $query_stream,
        int &$sql_statements_counted
    ): void {
        while ($query_stream->next_query()) {
            $sql_statements_counted++;
        }
    }

    /**
     * Download table stats from the db_index endpoint.
     */
    private function fetch_database_index(): void
    {
        $cursor = $this->get_state()->active_resumable_command->remote_cursor ?? null;
        $complete = false;
        $tables_file = wp_join_unix_paths($this->state_dir, "db-tables.jsonl");

        $stats = $this->get_state()->db_index;
        $tables_written = $stats->tables;
        $rows_estimated = $stats->rows_estimated;
        $bytes_written = $stats->bytes;

        if ($bytes_written > 0 && file_exists($tables_file)) {
            $actual_size = filesize($tables_file);
            if ($actual_size > $bytes_written) {
                $this->audit_log(
                    sprintf(
                        "CRASH RECOVERY | Truncating db-tables.jsonl from %d to %d bytes",
                        $actual_size,
                        $bytes_written,
                    ),
                    true,
                );
                $handle = fopen($tables_file, "r+");
                if ($handle) {
                    ftruncate($handle, $bytes_written);
                    fclose($handle);
                }
            }
        }

        $handle = fopen($tables_file, $cursor ? "a" : "w");
        if (!$handle) {
            throw new RuntimeException("Cannot open table stats file: {$tables_file}");
        }

        try {
            while (!$complete) {
                $params = [
                    "tables_per_batch" => 1000,
                ];
                ["url" => $url, "params" => $post_data] = $this->build_request("db_index", $cursor, $params);

                $context = new StreamingContext();
                $context->on_chunk = function ($chunk) use (
                    &$cursor,
                    &$complete,
                    &$tables_written,
                    &$rows_estimated,
                    &$bytes_written,
                    $handle,
                    $context
                ) {
                    if ($this->shutdown_requested) {
                        throw new RuntimeException("Shutdown requested");
                    }
                    if (function_exists("pcntl_signal_dispatch")) {
                        pcntl_signal_dispatch();
                    }

                    $cursor = $chunk["headers"]["x-cursor"] ?? $cursor;

                    $chunk_type = $chunk["headers"]["x-chunk-type"] ?? "";
                    if ($chunk_type === "table_stats") {
                        $data = json_decode($chunk["body"], true);
                        if (is_array($data)) {
                            foreach ($data as $row) {
                                $line = json_encode($row) . "\n";
                                $bytes = fwrite($handle, $line);
                                if ($bytes === false || $bytes !== strlen($line)) {
                                    throw new RuntimeException(
                                        "Table stats write failed: wrote " . ($bytes === false ? "0" : $bytes) .
                                        "/" . strlen($line) . " bytes (disk full?)"
                                    );
                                }
                                $bytes_written += $bytes;
                                $tables_written++;
                                if (
                                    isset($row["rows"]) &&
                                    is_numeric($row["rows"])
                                ) {
                                    $rows_estimated += (int) $row["rows"];
                                }
                            }
                        }
                    } elseif ($chunk_type === "progress") {
                        $this->handle_progress($chunk, "db-index");
                    } elseif ($chunk_type === "completion") {
                        $complete =
                            ($chunk["headers"]["x-status"] ?? "") ===
                            "complete";
                        $context->saw_completion = true;
                        $context->response_stats = [
                            "status" => $chunk["headers"]["x-status"] ?? null,
                            "tables_processed" =>
                                isset($chunk["headers"]["x-tables-processed"])
                                    ? (int) $chunk["headers"]["x-tables-processed"]
                                    : null,
                            "rows_estimated" =>
                                isset($chunk["headers"]["x-rows-estimated"])
                                    ? (int) $chunk["headers"]["x-rows-estimated"]
                                    : null,
                            "server_time" =>
                                isset($chunk["headers"]["x-time-elapsed"])
                                    ? (float) $chunk["headers"]["x-time-elapsed"]
                                    : null,
                            "memory_used" =>
                                isset($chunk["headers"]["x-memory-used"])
                                    ? (int) $chunk["headers"]["x-memory-used"]
                                    : null,
                            "memory_limit" =>
                                isset($chunk["headers"]["x-memory-limit"])
                                    ? (int) $chunk["headers"]["x-memory-limit"]
                                    : null,
                        ];
                        $this->output_progress(
                            [
                                "phase" => "db-index",
                                "status" =>
                                    $chunk["headers"]["x-status"] ?? "unknown",
                                "tables_processed" =>
                                    (int) ($chunk["headers"][
                                        "x-tables-processed"
                                    ] ?? 0),
                            ],
                            true,
                        );
                    } elseif ($chunk_type === "error") {
                        $this->handle_error_chunk($chunk, "db-index", $context);
                    }
                };

                $cursor_before = $cursor;
                $request_start = microtime(true);
                try {
                    $this->fetch_streaming(
                        $url,
                        $context,
                        $post_data,
                        "db_index",
                    );
                } catch (TransientInterruptionException $e) {
                    fflush($handle);
                    $this->get_state()->active_resumable_command->remote_cursor = $cursor;
                    $this->get_state()->db_index->file = $tables_file;
                    $this->get_state()->db_index->tables = $tables_written;
                    $this->get_state()->db_index->rows_estimated = $rows_estimated;
                    $this->get_state()->db_index->bytes = $bytes_written;
                    $this->get_state()->db_index->updated_at = (string) time();
                    $this->get_state()->active_resumable_command->completion_state = "partial";
                    $this->assert_can_retry_after_interrupted_response(
                        "db_index",
                        $cursor_before,
                        $cursor,
                        $e,
                    );
                    continue;
                }
                $this->get_state()->consecutive_interrupted_responses = 0;
                $wall_time = microtime(true) - $request_start;
                $this->finalize_tuned_request(
                    "db_index",
                    $wall_time,
                    $context->response_stats ?? [],
                );

                fflush($handle);
                $this->get_state()->active_resumable_command->remote_cursor = $cursor;
                $this->get_state()->db_index->file = $tables_file;
                $this->get_state()->db_index->tables = $tables_written;
                $this->get_state()->db_index->rows_estimated = $rows_estimated;
                $this->get_state()->db_index->bytes = $bytes_written;
                $this->get_state()->db_index->updated_at = (string) time();
                $this->save_state();
            }
        } finally {
            fclose($handle);
        }
    }


    /**
     * Assert that a symlink target resolves to a path within $root.
     *
     * For absolute targets, the target itself must be under $root. On
     * Windows, a target that starts with a separator but names no drive is
     * absolute on the link's drive or share.
     * For relative targets, the resolved path (parent dir + target) must be
     * under $root. Resolve existing links before applying ".." segments,
     * without creating missing components. Dangling links are resolved through
     * their stored targets. Existing link loops are refused.
     *
     * @throws RuntimeException if the target escapes the root.
     */
    private function assert_symlink_target_within_root(
        string $symlink_parent_dir,
        string $target,
        string $root
    ): void {
        $path_format = Utils::native_path_format();
        if (Utils::is_absolute_path($target, $path_format)) {
            $absolute_target = $target;
        } elseif ($path_format === 'windows' && in_array(substr($target, 0, 1), ['/', '\\'], true)) {
            // Windows reads a target that starts with a separator, such as a
            // Unix source's /srv/file, from the root of the link's drive or share.
            $link_parent = Utils::normalize_path_separators($symlink_parent_dir, $path_format);
            $absolute_target = ( Utils::windows_share_root($link_parent) ?? substr($link_parent, 0, 2) ) . $target;
        } else {
            $absolute_target = wp_join_unix_paths($symlink_parent_dir, $target);
        }
        $resolved = $this->resolve_local_path_with_missing_tail($absolute_target);
        $root = Utils::normalize_path_separators($root, $path_format);

        if (!Utils::path_is_same_as_or_descendant_of($resolved, $root)) {
            throw new RuntimeException(
                "Security: symlink target escapes filesystem root: {$target} " .
                "(resolves to {$resolved}, root is {$root})"
            );
        }
    }

    /**
     * Rewrite a remote symlink target for the local filesystem when possible.
     *
     * Handles both absolute and relative targets (relative ones are resolved
     * against the symlink's source directory). A target whose subtree was
     * followed and indexed is repointed to where the pull places it. Any other
     * target keeps its original spelling, except a relative one that a --remap
     * rule moved away from its link: that is repointed to the target's mapped
     * location, which is always inside the filesystem root.
     *
     * Example:
     *
     * remote site:
     *
     *   /srv/source-site/
     *   `-- wp-content/
     *       `-- themes/
     *           `-- indice -> /tmp/e2e-shared-themes/pub/indice
     *
     *   /tmp/e2e-shared-themes/pub/indice/
     *   |-- style.css
     *   `-- index.php
     *
     * Local pull state:
     *
     *   <state-dir>/filesystem root/
     *   |-- tmp/e2e-shared-themes/pub/indice/
     *   |   |-- style.css
     *   |   `-- index.php
     *   `-- srv/source-site/
     *       `-- wp-content/themes/
     *
     * Without this mapping, the symlink would point at /tmp/e2e-shared-themes/pub/indice
     * (which does not exist on the local machine, or worse, exists with unrelated content).
     * With this mapping, the symlink is rewritten to a relative path that resolves to the
     * local copy under filesystem root.
     */
    private function rewrite_symlink_target_for_local_filesystem(
        string $remote_absolute_path,
        string $local_absolute_path,
        string $target
    ): string {
        // Resolve to a remote absolute path (relative targets are based on
        // the source symlink's remote directory).
        $remote_path_format = $this->get_state()->remote_path_format();
        $remote_absolute_target = Utils::resolve_symlink_target_path($remote_absolute_path, $target, $remote_path_format);

        // Rewrite every target whose subtree was followed and indexed. Other
        // targets keep their original (portable) spelling unless the value is
        // relative and a --remap rule moved the link away from its target.
        $target_was_followed = $this->follow_symlinks
            && $this->next_remote_index_contains_remote_absolute_path_prefix($remote_absolute_target);
        $normalized_target = Utils::normalize_path_separators($target, $remote_path_format);
        if (
            !$target_was_followed
            && (
                Utils::is_absolute_path($normalized_target, $remote_path_format)
                || Utils::str_starts_with($normalized_target, '/')
                || (
                    !$this->path_mapper()->has_resolved_path_mapping_for($remote_absolute_path)
                    && !$this->path_mapper()->has_resolved_path_mapping_for($remote_absolute_target)
                )
            )
        ) {
            return LocalLink::native_link_value($target, $local_absolute_path);
        }

        // Repoint to where the target's content is placed by the same pull
        // mapping used for file chunks, so the symlink does not dangle.
        $local_absolute_target = $this->path_mapper()->remote_path_to_local_path($remote_absolute_target);

        // A rule that places the target at the link's own path, or below it,
        // would turn the link into a loop that breaks every later write
        // there. Keep the source value, as a pull without the rewrite does.
        if (Utils::path_is_same_as_or_descendant_of($local_absolute_target, $local_absolute_path)) {
            $this->audit_log(
                "SYMLINK TARGET REMAP SKIP | {$remote_absolute_path}: {$target} maps to the link's own path {$local_absolute_target}",
                false,
            );
            return LocalLink::native_link_value($target, $local_absolute_path);
        }

        if (!$target_was_followed) {
            // The source value still works when the rule moved the link and
            // its target together, as for a link to a sibling directory.
            $local_path_format = Utils::native_path_format();
            $local_target_of_source_value = Utils::normalize_path(
                wp_join_unix_paths(dirname($local_absolute_path), $normalized_target),
                $local_path_format
            );
            if ($local_target_of_source_value === Utils::normalize_path($local_absolute_target, $local_path_format)) {
                return LocalLink::native_link_value($target, $local_absolute_path);
            }
        }

        $local_link_value = LocalLink::link_value(dirname($local_absolute_path), $local_absolute_target);
        $this->audit_log(
            "SYMLINK TARGET REMAP | {$remote_absolute_path}: {$target} -> {$local_link_value}"
                . ( $target_was_followed ? "" : " | --remap moved the link or its target" ),
            false,
        );

        return $local_link_value;
    }

    /**
     * Checks whether pull/remote-index.jsonl records a link that an earlier pull wrote at a remote path.
     *
     * The pull journal records a link only after creating it locally (or,
     * on Windows without the symlink privilege, its junction or file copy),
     * so such a record means Reprint created the local entry. A file record
     * does not cover a local link someone else put there since, and a
     * directory skipped by preserve-local is recorded too. Scans the
     * path-sorted index up to the first later path. handle_symlink_chunk()
     * calls it only for a link whose local value differs from the source;
     * recreate_intermediate_symlinks() walks the remote index alongside the
     * next remote index instead.
     */
    private function remote_index_records_pulled_link(string $remote_absolute_path): bool
    {
        $remote_index_reader = new RemoteIndexReader($this->remote_index_file, $this->get_state()->remote_path_format());
        try {
            $remote_index_reader->open();
            while (true) {
                $remote_index_entry = $remote_index_reader->next_entry();
                if ($remote_index_entry === null) {
                    return false;
                }
                $path_comparison = strcmp($remote_index_entry["path"], $remote_absolute_path);
                if ($path_comparison >= 0) {
                    return $path_comparison === 0 && $remote_index_entry["type"] === "link";
                }
            }
        } finally {
            $remote_index_reader->close();
        }
    }

    /**
     * Checks whether the next remote index contains a selected remote absolute path
     * or one of its selected descendants. Runs a memoized O(N) scan of pull/remote-index.next.jsonl.
     */
    private function next_remote_index_contains_remote_absolute_path_prefix(
        string $remote_absolute_path
    ): bool {
        $remote_absolute_path = Utils::normalize_path($remote_absolute_path, $this->get_state()->remote_path_format());

        if (isset($this->next_remote_index_prefix_cache[$remote_absolute_path])) {
            return $this->next_remote_index_prefix_cache[$remote_absolute_path];
        }

        $next_remote_index_reader = new RemoteIndexReader(
            $this->next_remote_index_file,
            $this->get_state()->remote_path_format()
        );
        try {
            $next_remote_index_reader->open();
        } catch (RuntimeException $exception) {
            $this->next_remote_index_prefix_cache[$remote_absolute_path] = false;
            return false;
        }

        $path_prefix_found = false;
        while (true) {
            try {
                $next_remote_index_entry = $next_remote_index_reader->next_entry();
            } catch (RuntimeException $e) {
                continue;
            }
            if ($next_remote_index_entry === null) {
                break;
            }
            $next_remote_index_entry_path = $next_remote_index_entry["path"];
            if (
                Utils::path_is_same_as_or_descendant_of($next_remote_index_entry_path, $remote_absolute_path)
                && $this->is_selected_for_pulling($next_remote_index_entry_path, true, $next_remote_index_entry["type"])
            ) {
                $path_prefix_found = true;
                break;
            }
        }
        $next_remote_index_reader->close();

        $this->next_remote_index_prefix_cache[$remote_absolute_path] = $path_prefix_found;
        return $path_prefix_found;
    }

    /**
     * Refuse to reuse a remote index with different --remap rules.
     *
     * The remote index stores remote absolute paths. Local writes/deletes derive their
     * local absolute paths from the current remap rules, so changing those rules while the
     * same index is still in use can point future updates at the wrong path.
     */
    private function assert_resolved_path_mappings_consistent(): void
    {
        $fingerprint = $this->resolved_path_mappings_fingerprint($this->resolved_path_mappings);
        $previous = $this->get_state()->resolved_path_mappings_fingerprint ?? null;

        $has_remote_index =
            file_exists($this->remote_index_file) &&
            filesize($this->remote_index_file) > 0;
        if ($previous === null && $has_remote_index && !empty($this->resolved_path_mappings)) {
            throw new RuntimeException(
                "Cannot use --remap with an existing remote index that was created before remap tracking. " .
                    "Use a new --state-dir or clear the existing remote index first.",
            );
        }

        if ($previous !== null && $previous !== $fingerprint) {
            throw new RuntimeException(
                "Cannot change --remap rules while reusing the same remote index. " .
                    "Use the original --remap rules, or use a new --state-dir for a fresh files-pull.",
            );
        }

        if ($previous === null) {
            $this->get_state()->resolved_path_mappings_fingerprint = $fingerprint;
            $this->save_state();
        }
    }

    /**
     * Stable fingerprint for the resolved path mappings.
     *
     * Rule order does not matter: remap matching chooses the deepest source
     * path, not the first matching rule.
     *
     * @param array<string,string> $rules Source path => target path, from resolve_remap().
     */
    private function resolved_path_mappings_fingerprint(array $rules): string
    {
        ksort($rules, SORT_STRING);
        return hash("sha256", json_encode($rules, JSON_UNESCAPED_SLASHES));
    }

    /**
     * Refuse to resume a files-pull after changing its path selection.
     *
     * --include determines the next remote index traversal. --exclude and the
     * excluded plugin source paths determine which index entries are retained.
     * Keep all three fixed for the complete in-progress lifecycle rather than
     * allowing a resumed stage to cross a path-selection boundary. Completed
     * runs may use a different selection because the remote index is
     * intentionally a union across them.
     */
    private function assert_files_pull_path_selection_unchanged_while_resuming(bool $has_progress): void
    {
        if (!$has_progress) {
            return;
        }

        $fingerprint = $this->files_pull_path_selection_fingerprint();
        $previous = $this->get_state()->files_pull_path_selection_fingerprint;

        if ($previous !== $fingerprint) {
            throw new RuntimeException(
                "Cannot resume files-pull because its file path selection changed. " .
                    "Use --abort to start a new files-pull.",
            );
        }
    }

    /**
     * Stable fingerprint for the resolved file path selection.
     *
     * Included-prefix order is significant because it determines the first
     * list_dir used to start the traversal. Excluded-prefix order is not, so
     * it is normalized before hashing.
     */
    private function files_pull_path_selection_fingerprint(): string
    {
        $excluded_path_prefixes = $this->pull_excluded_files_with_path_prefixes;
        sort($excluded_path_prefixes, SORT_STRING);
        $excluded_plugin_source_paths = array_values(array_filter(
            array_column($this->excluded_plugins, 'source_path'),
            'is_string',
        ));
        sort($excluded_plugin_source_paths, SORT_STRING);

        $selection = [
            "only_path_prefixes" => $this->pull_only_files_with_path_prefixes,
            "excluded_path_prefixes" => $excluded_path_prefixes,
            "excluded_plugin_source_paths" => $excluded_plugin_source_paths,
        ];
        // Added only with :wp-core:, so fingerprints saved before it existed
        // still match. Both selections can index the same roots.
        if ($this->pull_wp_core_abspath !== null) {
            $selection["wp_core_abspath"] = $this->pull_wp_core_abspath;
            $selection["only_path_prefixes_selected_in_full"] =
                $this->pull_only_files_with_path_prefixes_selected_in_full;
        }
        // Likewise only with --exclude=:wp-core:. wp-admin and wp-includes
        // are already among the excluded prefixes.
        if ($this->pull_excluded_wp_core_abspath !== null) {
            $selection["excluded_wp_core_abspath"] = $this->pull_excluded_wp_core_abspath;
        }

        return hash(
            "sha256",
            json_encode($selection, JSON_UNESCAPED_SLASHES),
        );
    }

    /**
     * Refuse to run files-pull after the local followed symlinks root changed.
     * Placement of followed content is bound to it, so changing it
     * mid-state would split content across two layouts. Recorded on the first
     * run, compared on every run after; --abort resets it.
     */
    private function assert_local_followed_symlinks_root_unchanged(): void
    {
        $fingerprint = $this->local_followed_symlinks_root_fingerprint();
        $previous = $this->get_state()->local_followed_symlinks_root_fingerprint ?? null;

        if ($previous !== null && $previous !== $fingerprint) {
            throw new RuntimeException(
                "Cannot change the local followed symlinks root for an existing files-pull. " .
                    "Use the original value, or use --abort to start a new files-pull.",
            );
        }

        if ($previous === null) {
            $this->get_state()->local_followed_symlinks_root_fingerprint = $fingerprint;
            $this->save_state();
        }
    }

    /**
     * Fingerprint of the effective local followed symlinks root. No explicit root
     * (and bare --follow-symlinks) fingerprints as filesystem root, which is the
     * equivalent placement — so switching between those spellings is allowed.
     */
    private function local_followed_symlinks_root_fingerprint(): string
    {
        $effective = $this->local_followed_symlinks_root ?? $this->filesystem_root;
        return hash("sha256", $effective);
    }

    /**
     * Resolve the --follow-symlinks=<dir> local followed symlinks root.
     *
     * Uses the same target grammar as --remap targets: a :fs-root: path or a raw
     * absolute path, which must resolve within --fs-root.
     */
    private function resolve_local_followed_symlinks_root(string $raw): string
    {
        $filesystem_root = $this->filesystem_root;
        $directory = $this->resolve_token_path($raw, ["fs-root" => $filesystem_root], Utils::native_path_format());

        if (!Utils::path_is_same_as_or_descendant_of($directory, $filesystem_root)) {
            throw new InvalidArgumentException(
                "--follow-symlinks local followed symlinks root \"{$directory}\" resolves outside --fs-root ({$filesystem_root}); " .
                    "it must stay within the destination root",
            );
        }

        return $directory;
    }

    /**
     * Build the remap rules from raw SOURCE TARGET arguments and preflight data.
     *
     * Each argument is a template string of `:token:` substitutions and/or a raw absolute path.
     * Source arguments resolve against the remote site's WordPress path tokens.
     * Target arguments resolve under --fs-root and must stay within it.
     * Each rule is a full source path => full local target path (both absolute).
     *
     * @param array<int,array{0:string,1:string}> $remap_raw Raw SOURCE/TARGET mappings.
     * @return array<string,string> Source path => target path (both absolute).
     */
    private function resolve_remap(array $remap_raw): array
    {
        $filesystem_root = $this->filesystem_root;

        $source_tokens = $this->remote_path_tokens();
        $target_tokens = ["fs-root" => $filesystem_root];

        $rules = [];
        $wp_content_target = null;
        foreach ($remap_raw as [$source_raw, $target_raw]) {
            $source = $this->resolve_token_path($source_raw, $source_tokens, $this->get_state()->remote_path_format());
            $target = $this->resolve_token_path($target_raw, $target_tokens, Utils::native_path_format());

            if (!Utils::path_is_same_as_or_descendant_of($target, $filesystem_root)) {
                throw new InvalidArgumentException(
                    "--remap target \"{$target}\" resolves outside --fs-root ({$filesystem_root}); " .
                        "targets must stay within the destination root",
                );
            }

            $rules[$source] = $target;
            if ($source === $source_tokens["wp-content"]) {
                $wp_content_target = $target;
            }
        }

        // When remapping wp-content, also remap plugins, mu-plugins, and uploads
        // directories that live outside WP_CONTENT_DIR. Skip any directory that already
        // has its own explicit --remap rule.
        if ($wp_content_target !== null) {
            foreach ($this->content_directories_outside_wp_content($source_tokens) as $name => $source) {
                if (!isset($rules[$source])) {
                    $rules[$source] = wp_join_unix_paths($wp_content_target, $name);
                }
            }
        }

        return $rules;
    }

    /**
     * Find plugins, mu-plugins, and uploads directories that WordPress reports
     * outside WP_CONTENT_DIR.
     *
     * When wp-content is selected by a file path option or --remap, these
     * directories are not covered by WP_CONTENT_DIR itself, so callers need
     * to handle them separately.
     * Unknown paths are omitted because both WP_CONTENT_DIR and the directory path
     * are needed to decide whether the directory lives outside WP_CONTENT_DIR.
     *
     * @param array<string,string|null> $source_tokens From remote_path_tokens().
     * @return array<string,string> Directory name => absolute remote path, for
     *                              directories outside WP_CONTENT_DIR only.
     */
    private function content_directories_outside_wp_content(array $source_tokens): array
    {
        $content = $source_tokens["wp-content"];
        if ($content === null) {
            return [];
        }

        $directories = [];
        foreach (["wp-plugins" => "plugins", "wp-mu-plugins" => "mu-plugins", "wp-uploads" => "uploads"] as $token => $name) {
            $source = $source_tokens[$token];
            if ($source !== null && !Utils::path_is_same_as_or_descendant_of($source, $content)) {
                $directories[$name] = $source;
            }
        }

        return $directories;
    }

    /**
     * Resolves :token:-based path locators into absolute paths on the remote site.
     *
     * For example, when `:wp-plugins:` maps to `/htdocs/wp-content/plugins`:
     *
     *     $prefixes = $this->resolve_remote_paths(
     *         [':wp-plugins:', ':wp-plugins:/woocommerce', '/var/custom/data'],
     *         'only'
     *     );
     *
     *     // Returns ['/htdocs/wp-content/plugins', '/var/custom/data'].
     *
     * @param array<int,string> $raw_sources Raw SOURCE values from the CLI.
     * @param string            $option_name CLI option name used in errors.
     * @return array<int,string> Absolute remote path prefixes (deduped).
     */
    private function resolve_remote_paths(
        array $raw_sources,
        string $option_name
    ): array
    {
        $source_tokens = $this->remote_path_tokens();

        $prefixes = [];
        foreach ($raw_sources as $src) {
            if ($src === "") {
                throw new InvalidArgumentException(
                    "--{$option_name} source cannot be empty"
                );
            }

            $resolved = $this->resolve_token_path($src, $source_tokens, $this->get_state()->remote_path_format());
            $prefixes[$resolved] = true;

            // Selecting content_dir also selects any plugins, mu-plugins, or
            // uploads directory outside WP_CONTENT_DIR.
            if ($resolved === $source_tokens["wp-content"]) {
                foreach ($this->content_directories_outside_wp_content($source_tokens) as $source) {
                    $prefixes[$source] = true;
                }
            }
        }

        // Drop any prefix already covered by a broader one (for example,
        // wp-content and wp-content/plugins).
        $sources = array_keys($prefixes);
        $minimal = [];
        foreach ($sources as $path) {
            $covered = false;

            foreach ($sources as $other) {
                if (Utils::path_is_descendant_of($path, $other)) {
                    $covered = true;
                    break;
                }
            }

            if (!$covered) {
                $minimal[] = $path;
            }
        }

        return $minimal;
    }

    /**
     * Returns the selected paths an earlier pull of this site already saw.
     *
     * The server rejects a path in the `file_index` request's `directory`
     * parameter when that path does not exist, which is what should happen for a
     * typo like `--only /var/www/htmll`. But a selected path can also be absent
     * because the source deleted it, and the pull should then remove it locally
     * rather than fail.
     *
     * Those two cases look identical to the server, so the client adds this list
     * to the same request as its `pulled_before` parameter. For a path named there
     * the server neither raises an error nor emits any index entry: the response
     * simply says nothing about it, and the diff reads that silence as a deletion.
     * A path absent from the list still raises an error.
     *
     * The saved remote index holds the paths earlier pulls already accounted for.
     * Matching a selection against it has to accept a descendant, not just the
     * path itself: a directory with contents has no entry of its own there, since
     * its descendants already imply it. Only an empty or unreadable directory is
     * listed in its own right.
     *
     * @return string[] Selected paths present in the saved remote index.
     */
    private function get_selected_paths_pulled_before(): array
    {
        if ($this->selected_paths_pulled_before !== null) {
            return $this->selected_paths_pulled_before;
        }
        if ($this->pull_only_files_with_path_prefixes === [] || !is_file($this->remote_index_file)) {
            $this->selected_paths_pulled_before = [];
            return $this->selected_paths_pulled_before;
        }
        $remaining = array_fill_keys($this->pull_only_files_with_path_prefixes, true);
        $handle = fopen($this->remote_index_file, 'r');
        if (!is_resource($handle)) {
            throw new RuntimeException("Failed to open the saved remote index for selected paths.");
        }
        try {
            while ($remaining !== [] && ($line = fgets($handle)) !== false) {
                $entry = json_decode($line, true);
                if (!is_array($entry) || !isset($entry['path']) || !is_string($entry['path'])) {
                    continue;
                }
                $path = base64_decode($entry['path'], true);
                if ($path === false) {
                    continue;
                }
                // The index lists a directory root's contents rather than the root
                // entry, so an exact match would never track a selected directory
                // and its later deletion would be rejected instead of synced.
                foreach (array_keys($remaining) as $selected_root) {
                    if (Utils::path_is_same_as_or_descendant_of($path, $selected_root)) {
                        unset($remaining[$selected_root]);
                    }
                }
            }
        } finally {
            fclose($handle);
        }
        $this->selected_paths_pulled_before = array_values(array_diff(
            $this->pull_only_files_with_path_prefixes,
            array_keys($remaining)
        ));
        return $this->selected_paths_pulled_before;
    }

    /**
     * The record of this pull's core, for wp_core_in_filesystem_root.
     *
     * @return array {
     *     Core selected by --include=:wp-core:.
     *     @type string   $abspath       Source ABSPATH.
     *     @type string[] $path_prefixes Source wp-admin and wp-includes directories.
     * }
     */
    private function current_wp_core_entry(): array
    {
        return [
            "abspath" => $this->pull_wp_core_abspath,
            "path_prefixes" => $this->pull_wp_core_directory_prefixes,
        ];
    }

    /**
     * With `--include=:wp-core:`, the core that earlier pulls with :wp-core:
     * may have placed in the filesystem root, so this pull can remove the
     * parts the source no longer has. Empty without :wp-core: in this pull,
     * which leaves earlier core alone.
     *
     * @param bool $in_local_coordinates Map the paths to local paths.
     * @return array[] Entries shaped like current_wp_core_entry(), in remote
     *                 or local paths.
     */
    private function earlier_wp_core_entries(bool $in_local_coordinates): array
    {
        if ($this->pull_wp_core_abspath === null) {
            return [];
        }
        $entries = $this->get_state()->wp_core_in_filesystem_root;
        if (!$in_local_coordinates) {
            return $entries;
        }
        return array_map(
            function (array $entry): array {
                return [
                    "abspath" => $this->path_mapper()->remote_path_to_local_path($entry["abspath"]),
                    "path_prefixes" => $this->path_mapper()->remote_path_prefixes_to_local_path_prefixes(
                        $entry["path_prefixes"]
                    ),
                ];
            },
            $entries
        );
    }

    /**
     * Whether a path absent from the current remote index belongs to core an
     * earlier pull may have placed. Such a path is removed even when this
     * pull's selection no longer covers it, as with an old versioned ABSPATH
     * after a core upgrade. Exclusions still win.
     *
     * @param array[]  $earlier_wp_core_entries From earlier_wp_core_entries(),
     *                                          in the path's coordinates.
     * @param string[] $excluded_path_prefixes  Exclude prefixes in the path's
     *                                          coordinates.
     */
    private function is_earlier_wp_core_path(
        string $path,
        string $path_type,
        array $earlier_wp_core_entries,
        array $excluded_path_prefixes
    ): bool {
        foreach ($earlier_wp_core_entries as $earlier_wp_core_entry) {
            // :wp-core: is included in this pull, so it is not also excluded.
            if (
                $this->is_selected_for_pulling(
                    $path,
                    false,
                    $path_type,
                    $earlier_wp_core_entry["path_prefixes"],
                    $excluded_path_prefixes,
                    $earlier_wp_core_entry["abspath"],
                    null
                )
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Checks whether a remote or local path passes --include and --exclude.
     *
     * The server has already applied --include to current remote index entries,
     * including followed symlink targets outside an include prefix. Locally
     * discovered paths still need that include check. Mirror supplies local
     * prefixes for those paths because remapping has changed their coordinates.
     * An included directory root itself is not selected because the current
     * remote index lists its contents, not the root entry. Exclusions always
     * win.
     *
     * With --include=:wp-core:, the server indexes all of ABSPATH, so remote
     * index entries under ABSPATH get the include check too. Directly under
     * ABSPATH, only core entries are selected, unless another include selects
     * the path.
     *
     * With --exclude=:wp-core:, the core entries directly under ABSPATH are
     * excluded by name; wp-admin and wp-includes are ordinary exclude prefixes.
     *
     * @param string $path Remote or local absolute path to check.
     * @param bool $is_next_remote_index_entry Whether the server already applied
     *                                         the include filter to this path.
     * @param string $path_type Type recorded for the path in its index.
     * @param list<string>|null $included_path_prefixes Include prefixes in the
     *                                                   path's coordinates, or
     *                                                   null for the remote prefixes.
     * @param list<string>|null $excluded_path_prefixes Exclude prefixes in the
     *                                                   path's coordinates, or
     *                                                   null for the remote prefixes.
     * @param string|null $wp_core_abspath ABSPATH selected by :wp-core: in the
     *                                     path's coordinates. Read only when
     *                                     $included_path_prefixes is given;
     *                                     null there means no :wp-core:.
     * @param string|null $excluded_wp_core_abspath ABSPATH excluded by
     *                                              :wp-core: in the path's
     *                                              coordinates. Read only when
     *                                              $excluded_path_prefixes is
     *                                              given.
     */
    private function is_selected_for_pulling(
        string $path,
        bool $is_next_remote_index_entry,
        string $path_type,
        ?array $included_path_prefixes = null,
        ?array $excluded_path_prefixes = null,
        ?string $wp_core_abspath = null,
        ?string $excluded_wp_core_abspath = null
    ): bool
    {
        if ($included_path_prefixes === null) {
            $wp_core_abspath = $this->pull_wp_core_abspath;
            $included_path_prefixes = $wp_core_abspath === null
                ? $this->pull_only_files_with_path_prefixes
                : $this->pull_only_files_with_path_prefixes_selected_in_full;
        }
        if ($excluded_path_prefixes === null) {
            $excluded_path_prefixes = $this->pull_excluded_files_with_path_prefixes;
            $excluded_wp_core_abspath = $this->pull_excluded_wp_core_abspath;
        }
        $remainder_under_wp_core_abspath = $wp_core_abspath === null
            ? null
            : Utils::path_remainder_under($path, $wp_core_abspath);
        if (!$is_next_remote_index_entry || $remainder_under_wp_core_abspath !== null) {
            $selected = empty($included_path_prefixes) && $wp_core_abspath === null;
            if ($wp_core_abspath !== null && self::is_wp_core_entry_directly_under($path, $path_type, $wp_core_abspath)) {
                $selected = true;
            }

            foreach ($included_path_prefixes as $included_path_prefix) {
                $remainder = Utils::path_remainder_under(
                    $path,
                    $included_path_prefix
                );
                if ($remainder === "") {
                    // A directory selection applies to entries beneath the
                    // selected path. A file or link selection also applies to
                    // its exact entry.
                    $selected = $path_type !== "dir";
                    break;
                }
                if ($remainder !== null) {
                    $selected = true;
                    break;
                }
            }

            if (!$selected) {
                return false;
            }
        }

        if (
            $excluded_wp_core_abspath !== null
            && self::is_wp_core_entry_directly_under($path, $path_type, $excluded_wp_core_abspath)
        ) {
            return false;
        }
        foreach ($excluded_path_prefixes as $excluded_path_prefix) {
            if (
                Utils::path_remainder_under($path, $excluded_path_prefix)
                !== null
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether $path is a WordPress core entry directly under $abspath, such as
     * ABSPATH/wp-load.php. Directories are never core entries here; wp-admin
     * and wp-includes are selected or excluded as prefixes instead.
     */
    private static function is_wp_core_entry_directly_under(string $path, string $path_type, string $abspath): bool
    {
        $remainder = Utils::path_remainder_under($path, $abspath);
        // The remainder is "/name" with no further separator.
        return $remainder !== null
            && $remainder !== ""
            && strpos($remainder, "/", 1) === false
            && $path_type !== "dir"
            && self::is_wp_core_entry(substr($remainder, 1));
    }

    /**
     * Remote site's real paths from preflight data, as remap/path-selection token
     * name => absolute path (wp-content, wp-plugins, wp-mu-plugins, wp-uploads,
     * abspath).
     *
     * Plugins, mu-plugins, and uploads fall back to their conventional locations
     * under WP_CONTENT_DIR when WP_CONTENT_DIR is known. This is a pure
     * data-gatherer: any entry may be null when preflight lacks it (no
     * content_dir, abspath undetermined).
     */
    private function remote_path_tokens(): array
    {
        $state = $this->get_state();

        $content_dir = $this->clean_preflight_path($state->get('preflight.database.wp.paths_urls.content_dir'));

        $abspath = $this->clean_preflight_path($state->get('preflight.database.wp.paths_urls.abspath'));
        if ($abspath === null) {
            $roots = $state->get('preflight.wp_detect.roots');
            $abspath = $this->clean_preflight_path( $roots[0]["path"] ?? null);
        }

        $plugins_dir = $this->clean_preflight_path($state->get('preflight.database.wp.paths_urls.plugins_dir'));
        $mu_plugins_dir = $this->clean_preflight_path($state->get('preflight.database.wp.paths_urls.mu_plugins_dir'));
        $uploads_dir = $this->clean_preflight_path($state->get('preflight.database.wp.paths_urls.uploads.basedir'));

        // If preflight did not report a directory path, use its conventional
        // location under WP_CONTENT_DIR when WP_CONTENT_DIR is known.
        if ($content_dir !== null) {
            $plugins_dir = $plugins_dir ?? wp_join_unix_paths( $content_dir, "plugins" );
            $mu_plugins_dir = $mu_plugins_dir ?? wp_join_unix_paths( $content_dir, "mu-plugins" );
            $uploads_dir = $uploads_dir ?? wp_join_unix_paths( $content_dir, "uploads" );
        }

        return [
            "abspath" => $abspath,
            "wp-content" => $content_dir,
            "wp-plugins" => $plugins_dir,
            "wp-mu-plugins" => $mu_plugins_dir,
            "wp-uploads" => $uploads_dir,
        ];
    }

    /**
     * Resolve a --remap/--include/--exclude path argument into an absolute path.
     *
     * Substitutes a known leading `:token:` (see the token tables in
     * resolve_remap and resolve_remote_paths) with its
     * value, then trims trailing slashes. The result must be a valid absolute
     * path with no `.`/`..` segments; a relative path or an unknown token (left
     * unsubstituted) fails that check. Referencing a token whose value is
     * unavailable in preflight is a distinct, clear error.
     *
     * @param string $raw The raw argument.
     * @param string $path_format Source format for remote inputs, native format for local inputs.
     * @param array<string,string|null> $tokens Token name => value (null = unavailable).
     */
    private function resolve_token_path(string $raw, array $tokens, string $path_format): string
    {
        $resolved = $raw;
        foreach ($tokens as $name => $value) {
            $token = ":{$name}:";
            $token_offset = strpos($resolved, $token);
            if ($token_offset === false) {
                continue;
            }

            if ($token_offset !== 0 || strpos($resolved, $token, strlen($token)) !== false) {
                throw new InvalidArgumentException(
                    "token \"{$token}\" must appear only at the beginning of the path"
                );
            }

            if ($value === null) {
                throw new InvalidArgumentException(
                    "Cannot resolve token \"{$token}\": not available in preflight data. Run preflight first."
                );
            }

            $resolved = $value . substr($resolved, strlen($token));
        }

        if ($resolved !== "") {
            $resolved = Utils::trim_right_slash($resolved, $path_format);
        }
        Utils::assert_valid_path($resolved, $path_format, "path \"{$raw}\"");

        return $resolved;
    }

    /** Returns the resolved path mapper for the current files-pull options. */
    private function path_mapper(): RemoteToLocalPathMapper
    {
        if ($this->remote_to_local_path_mapper === null) {
            $this->remote_to_local_path_mapper = new RemoteToLocalPathMapper(
                $this->filesystem_root,
                $this->get_state()->remote_path_format(),
                $this->get_export_directories(),
                $this->resolved_path_mappings,
                $this->local_followed_symlinks_root
            );
        }

        return $this->remote_to_local_path_mapper;
    }


    /**
     * Handle a metadata chunk from multipart response.
     */
    private function handle_metadata_chunk(array $chunk): void {
        $headers = $chunk["headers"];
        $filesystem_root = base64_decode($headers["x-filesystem-root"] ?? "", true);

        if ($filesystem_root) {
            $this->audit_log("Filesystem root: {$filesystem_root}", false);
        }
    }

    /**
     * Handle a file chunk from multipart response.
     */
    private function handle_file_chunk(
        array $chunk,
        StreamingContext $context
    ): void {
        $headers = $chunk["headers"];
        $raw_header = $headers["x-file-path"] ?? "";
        $path = base64_decode($raw_header, true);
        $is_first = ($headers["x-first-chunk"] ?? "0") === "1";
        $is_last = ($headers["x-last-chunk"] ?? "0") === "1";
        $file_size = (int) ($headers["x-file-size"] ?? 0);

        if ($path === false || $path === "") {
            if ($raw_header !== "") {
                $this->audit_log(
                    "Warning: base64_decode failed for x-file-path header: " .
                        substr($raw_header, 0, 100),
                    true,
                );
            }
            return;
        }

        $local_absolute_path = $this->path_mapper()->remote_path_to_local_path($path);
        // Skipped bodies do no local work. A new first chunk still needs its
        // own parent check even when the previous file was skipped. Later
        // chunks of an open file write through its handle, so a changed parent
        // cannot redirect them. The close re-checks the path before touch().
        $writes_to_open_handle = !$is_first
            && $context->file_handle
            && $context->file_path === $local_absolute_path;
        if (( $is_first || !$context->skip_current_file ) && !$writes_to_open_handle) {
            try {
                $this->assert_local_path_within_root(dirname($local_absolute_path));
            } catch (RuntimeException $error) {
                if ($this->fs_root_nonempty_behavior !== 'preserve-local') {
                    throw $error;
                }
                $this->skip_file_chunk($context, $path, $is_last, 'PRESERVE-LOCAL: ' . $error->getMessage());
                return;
            }
        }
        if ($is_first || $context->remote_file_path === null) {
            $context->remote_file_path = $path;
            $context->remote_file_size = $file_size;
            if (!$is_first) {
                // A resumed handle has no ctime yet; the continuation part supplies it.
                $context->file_ctime = (int) ($headers["x-file-ctime"] ?? 0);
            }
        }

        // Open file on first chunk
        if ($is_first) {
            // Reset skip flag for each new file
            $context->skip_current_file = false;

            // Regular files selected by the diff may be delta updates. Links,
            // directories, and symlinked parents still belong to the local layout.
            if ($this->fs_root_nonempty_behavior === 'preserve-local'
                && ( !is_file($local_absolute_path) || LocalLink::is_link($local_absolute_path)
                    || $this->path_traverses_symlink_no_pull_wrote(dirname($local_absolute_path)) )) {
                $skip_reason = $this->should_skip_for_preserve_local($path);
                if ($skip_reason !== null) {
                    $this->skip_file_chunk($context, $path, $is_last, $skip_reason);
                    return;
                }
            }

            if (
                (file_exists($local_absolute_path) || LocalLink::is_link($local_absolute_path)) &&
                (!is_file($local_absolute_path) || LocalLink::is_link($local_absolute_path))
            ) {
                if (
                    !$this->remove_local_absolute_path_without_following_symlinks(
                        $local_absolute_path
                    )
                ) {
                    throw new RuntimeException(
                        "Failed to replace path with file: {$path}",
                    );
                }
            }

            // Check if file exists locally
            $exists_locally = file_exists($local_absolute_path);
            $local_size = $exists_locally ? filesize($local_absolute_path) : 0;

            // Log file pull with useful context
            $this->audit_log(
                sprintf(
                    "File: %s (remote_size=%d, ctime=%d, local_exists=%s, local_size=%d)",
                    $path,
                    $file_size,
                    (int) ($headers["x-file-ctime"] ?? 0),
                    $exists_locally ? "yes" : "no",
                    $local_size,
                ),
                false,
            );
        }

        // Skip body/close for files being preserved
        if ($context->skip_current_file) {
            if ($is_last) {
                $this->progress_reporter->complete_path(0);
            }
            return;
        }

        // Open file handle on first chunk
        if ($is_first) {
            // Close previous file if any
            if ($context->file_handle) {
                fclose($context->file_handle);
                if ($context->file_ctime && $context->file_path) {
                    // Later parts may have redirected the retained pathname.
                    $this->assert_local_path_within_root($context->file_path);
                    touch($context->file_path, $context->file_ctime);
                }
            }

            // Create parent directory if needed
            $dir = dirname($local_absolute_path);
            if (!is_dir($dir)) {
                // Check if any component of the path exists as a file and remove it
                try {
                    $this->create_directory_if_missing($dir);
                } catch (PreserveLocalSkipException $e) {
                    $this->skip_file_chunk($context, $path, $is_last, $e->getMessage());
                    return;
                }
            }

            // Open new file
            $context->file_handle = fopen($local_absolute_path, "wb");
            if (!$context->file_handle) {
                $error = error_get_last();
                throw new RuntimeException(
                    "Failed to open file for writing: {$local_absolute_path}\n" .
                        "Parent directory: {$dir}\n" .
                        "Directory exists: " .
                        (is_dir($dir) ? "yes" : "no") .
                        "\n" .
                        "Error: " .
                        ($error["message"] ?? "unknown"),
                );
            }
            $context->file_path = $local_absolute_path;
            $context->file_bytes_written = 0;  // Reset byte counter for new file
            $context->css_url_rewriter = null;
            if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'css' && $this->get_state()->css_url_mapping) {
                $context->css_url_rewriter = CSSURLProcessor::create_for_streaming();
            }
        }

        // Resume reopens the local file without its source ctime. Each part
        // repeats that metadata, so recover it here before recording the file
        // in the pull index journal; the local write time is not a substitute.
        if ($context->file_handle && isset($headers['x-file-ctime'])) {
            $context->file_ctime = (int) $headers['x-file-ctime'];
        }

        // Write body data if present
        if (( isset($chunk["body"]) && $chunk["body"] !== "" ) || ( $is_last && $context->css_url_rewriter !== null )) {
            if ($context->file_handle) {
                $data = $chunk["body"] ?? '';
                try {
                    $processor = $context->css_url_rewriter;
                    if ($processor !== null) {
                        $processor->append_bytes($data);
                        if ($is_last) {
                            $processor->input_finished();
                        }
                        while ($processor->next_url()) {
                            if (!$processor->is_data_uri()) {
                                $url = $processor->get_raw_url();
                                foreach ($context->css_url_replacements as $replacement) {
                                    $prefix = $replacement['prefix'];
                                    $origin_bytes = strlen($replacement['origin']);
                                    // Hosts ignore case, paths do not. Require a path boundary
                                    // so /blog does not rewrite /blogger or another host's suffix.
                                    if (strlen($url) < strlen($prefix)
                                        || strncasecmp($url, $replacement['origin'], $origin_bytes) !== 0
                                        || substr($url, $origin_bytes, strlen($prefix) - $origin_bytes) !== substr($prefix, $origin_bytes)
                                        || (strlen($url) > strlen($prefix) && strpos('/?#', $url[strlen($prefix)]) === false)) {
                                        continue;
                                    }
                                    $processor->set_raw_url($replacement['target'] . substr($url, strlen($prefix)));
                                    break;
                                }
                            }
                            // Write each completed URL before another replacement can grow
                            // the output buffer. An unfinished token stays in the parser.
                            $this->write_file_chunk($context, $processor->flush_processed_css());
                        }
                        $data = $processor->flush_processed_css();
                    }
                    $this->write_file_chunk($context, $data);
                } catch (RuntimeException $error) {
                    if ($context->css_url_rewriter !== null) {
                        throw new RuntimeException("Cannot rewrite CSS file {$context->file_path}: " . $error->getMessage(), 0, $error);
                    }
                    throw $error;
                }
            }
        }

        // Close on last chunk
        if ($is_last && $context->file_handle) {
            fclose($context->file_handle);

            // Set file modification time
            if ($context->file_ctime && $context->file_path) {
                $this->assert_local_path_within_root($context->file_path);
                touch($context->file_path, $context->file_ctime);
            }

            // Index update (JSON lines)
            $final_size = file_exists($context->file_path)
                ? filesize($context->file_path)
                : 0;

            $file_changed = ($headers["x-file-changed"] ?? "0") === "1";

            if ($context->file_ctime && !$file_changed) {
                $this->pull_index_journal->record_remote_upsert(
                    $path,
                    $context->file_ctime,
                    $file_size,
                    "file",
                    $context->file_path,
                );
                $this->clear_volatile_file($path);
                $this->audit_log(
                    sprintf("  Indexed (wrote %d bytes)", $final_size),
                    false,
                );
            } elseif ($file_changed) {
                $this->audit_log(
                    "  File changed during stream; index not updated",
                    true,
                );
            }

            // A passed path counts even when its bytes cannot be kept.
            $this->progress_reporter->complete_path(
                $context->file_ctime && !$file_changed ? $context->file_bytes_written : 0
            );

            $context->file_handle = null;
            $context->file_path = null;
            $context->file_ctime = null;
            $context->css_url_rewriter = null;
            $context->remote_file_path = null;
            $context->remote_file_size = null;
            // Leave file_bytes_written intact for the outer part callback to
            // checkpoint, including the final CSS tail. This file is closed,
            // so it no longer needs an active-file resume cursor.
            $this->get_state()->current_file = null;
            $this->get_state()->current_file_bytes = null;
            $this->get_state()->current_css_cursor = null;
        }

        $file_progress = $this->files_pull_progress_record($context, $path, $file_size);
        $files_done = $file_progress['progress']['items']['done'];
        $files_total = $file_progress['progress']['items']['total'];
        $file_bytes_total = $file_progress['progress']['bytes']['total'] ?? null;
        // Include the open file's bytes and redraw after each chunk, not just when a file starts.
        $file_fraction = $file_bytes_total !== null && $file_bytes_total > 0
            ? $file_progress['progress']['bytes']['done'] / $file_bytes_total
            : null;
        $file_progress_message = $files_total !== null
            ? sprintf("Downloading — %s / %s files", number_format($files_done), number_format($files_total))
            : sprintf("Downloading — %s files", number_format($files_done));
        $this->progress->show_progress_line($file_progress_message, $file_fraction);
        $this->output_progress($file_progress);
    }

    /**
     * Keeps a skipped file's bodies out of the local download and progress bytes.
     *
     * @param StreamingContext $context Current request's skip and remote-file fields.
     * @param string $path Remote absolute path being skipped.
     * @param bool $is_last Whether the source marked this as its last file chunk.
     * @param string $reason Local condition reported by the parent or directory check.
     */
    private function skip_file_chunk(StreamingContext $context, string $path, bool $is_last, string $reason): void
    {
        $context->skip_current_file = true;
        $context->remote_file_path = null;
        $context->remote_file_size = null;
        if ($is_last) {
            $this->progress_reporter->complete_path(0);
        }
        $this->audit_log($reason, true);
        $this->emit_skip_progress($path);
    }

    /**
     * Builds one file-download record with stable progress-screen counters.
     *
     * @return array<string,mixed> JSONL progress record.
     */
    private function files_pull_progress_record(
        StreamingContext $context,
        ?string $event_path = null,
        ?int $event_size = null
    ): array {
        $progress = $this->progress_reporter->get_file_details($context);
        $files_done = $progress['items']['done'];
        $files_total = $progress['items']['total'];

        $record = [
            'type' => 'file_progress',
            'command' => 'files-pull',
            'phase' => 'fetch',
            'files_done' => $files_done,
            'message' => 'Downloading files',
            'progress' => $progress,
        ];
        if ($files_total !== null) {
            $record['files_total'] = $files_total;
        }
        if ($event_path !== null) {
            $record['path'] = $event_path;
        }
        if ($event_size !== null) {
            $record['size'] = $event_size;
        }
        return $record;
    }

    /**
     * Writes one output string and counts only bytes accepted by the file handle.
     *
     * The count is saved with the source cursor after a complete HTTP part.
     * A short write fails the run; resume uses the preceding saved offsets.
     *
     * @param StreamingContext $context Open file and its written byte count.
     * @param string           $bytes   Raw file bytes or completed, edited CSS.
     */
    private function write_file_chunk(StreamingContext $context, string $bytes): void
    {
        $written = fwrite($context->file_handle, $bytes);
        if ($written === false || $written !== strlen($bytes)) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Paths and byte counts are CLI error text.
            throw new RuntimeException(
                "Write failed for {$context->file_path}: wrote " .
                ( $written === false ? "0" : $written ) . "/" . strlen($bytes) .
                " bytes (disk full?)"
            );
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }
        $context->file_bytes_written += $written;
    }

    /**
     * Build a short display path for progress messages: strip leading slash,
     * truncate from the left when too long, and display control bytes as text.
     */
    private function display_path(string $path): string
    {
        $rel = ltrim($path, "/");
        $max = 60;
        if (strlen($rel) > $max) {
            $rel = "..." . substr($rel, -($max - 3));
        }
        return TerminalProgress::escape_text($rel);
    }

    /**
     * In preserve-local mode, returns why a remote path must not be written locally.
     *
     * Something already exists at the local path, its directory is not
     * writable, or a component of that directory is a symlink that no pull
     * wrote. Such a symlink's contents belong to shared hosting infrastructure
     * and must not be modified.
     *
     * @param string $remote_absolute_path Remote path about to be written.
     * @return string|null Audit message for the skip, or null to write.
     */
    private function should_skip_for_preserve_local(string $remote_absolute_path): ?string
    {
        if ($this->fs_root_nonempty_behavior !== 'preserve-local') {
            return null;
        }

        $local_absolute_path = $this->path_mapper()->remote_path_to_local_path(
            $remote_absolute_path
        );

        // Skip if anything already exists at this path — regular file, symlink
        // (even to a file), or directory.  This preserves hosting symlinks like
        // wp-load.php -> __wp__/wp-load.php and drop-in symlinks like
        // object-cache.php -> ../../wordpress/drop-ins/...
        if (file_exists($local_absolute_path) || LocalLink::is_link($local_absolute_path)) {
            return "PRESERVE-LOCAL skip file (exists): {$remote_absolute_path}";
        }

        // Skip if parent directory is not writable or if any directory component
        // in the path is a symlink that no pull wrote.  We never create new files
        // through such symlinks — the symlink and its target contents are shared
        // hosting infrastructure.
        $dir = dirname($local_absolute_path);
        if (is_dir($dir) && !is_writable($dir)) {
            return "PRESERVE-LOCAL skip file (dir not writable): {$remote_absolute_path}";
        }
        if ($this->path_traverses_symlink_no_pull_wrote($dir)) {
            return "PRESERVE-LOCAL skip file (symlink in path): {$remote_absolute_path}";
        }

        return null;
    }

    /**
     * Checks whether a local directory is reached through a link that no pull wrote.
     *
     * Preserve-local never creates content through such a link: it and its
     * target belong to the host, like shared plugin and core directories. A
     * link this process wrote, or found recorded as pulled with the value it
     * would write, is followed instead, and the walk continues from its
     * target. That target must lie under the filesystem root, so a followed
     * link never leads a write outside it. For example, on WP Cloud the pull writes
     * `srv/wordpress -> ../wordpress` and then
     * `srv/wordpress/plugins/akismet/latest`.
     *
     * @param string $local_directory Local directory that would receive the write.
     */
    private function path_traverses_symlink_no_pull_wrote(string $local_directory): bool
    {
        $path_format = Utils::native_path_format();
        $root = Utils::normalize_path_separators($this->filesystem_root, $path_format);
        $relative = Utils::relative_path_under(Utils::normalize_path_separators($local_directory, $path_format), $root);
        if ($relative === null || $relative === "") {
            return false;
        }

        $remaining_parts = explode("/", $relative);
        $current = $root;
        $links_followed = 0;
        while ($remaining_parts !== []) {
            $part = array_shift($remaining_parts);
            if ($part === "") {
                continue;
            }
            $current = wp_join_unix_paths($current, $part);
            if (LocalLink::is_link($current)) {
                // 40 matches the Linux limit on links followed in one lookup.
                $link_value = $this->links_written_by_pull[$this->resolved_link_key($current)] ?? null;
                if ($link_value === null || ++$links_followed > 40) {
                    return true;
                }
                $relative_target = Utils::relative_path_under(
                    Utils::resolve_symlink_target_path($current, $link_value, $path_format),
                    $root
                );
                if ($relative_target === null) {
                    return true;
                }
                $remaining_parts = array_merge(explode("/", $relative_target), $remaining_parts);
                $current = $root;
                continue;
            }
            if (!file_exists($current)) {
                break;
            }
        }
        return false;
    }

    /**
     * Remembers a link this pull wrote, or found with the value it would write.
     *
     * @param string $local_link_path  Local path of the link.
     * @param string $local_link_value Value the link has.
     */
    private function remember_link_a_pull_wrote(string $local_link_path, string $local_link_value): void
    {
        $this->links_written_by_pull[$this->resolved_link_key($local_link_path)] = $local_link_value;
    }

    /**
     * Spells a local link path with its parent directory resolved.
     *
     * The same link can be reached through another link, such as
     * `srv/wordpress/plugins` and `wordpress/plugins`, so links are compared
     * by this spelling.
     *
     * @param string $local_link_path Local path of a link, which need not exist.
     */
    private function resolved_link_key(string $local_link_path): string
    {
        return wp_join_unix_paths(
            $this->resolve_local_path_with_missing_tail(dirname($local_link_path)),
            basename($local_link_path)
        );
    }

    /**
     * Create a directory path when missing, removing blockers.
     *
     * @param string $dir Directory path to create
     * @throws RuntimeException if directory cannot be created or is outside allowed path
     */
    private function create_directory_if_missing(string $dir): void
    {
        // Security: Ensure path is under the filesystem root
        $real_filesystem_root = $this->filesystem_root;

        // Resolve the nearest existing ancestor while retaining any missing tail.
        $resolved_directory = Utils::realpath_with_missing_tail($dir);
        if (!Utils::path_is_same_as_or_descendant_of($resolved_directory, $real_filesystem_root)) {
            // In preserve-local mode, a path that resolves outside the
            // filesystem root is expected when a directory like wp-content/plugins
            // is symlinked to a shared hosting location.  Skip gracefully
            // instead of treating it as a security violation.
            if ($this->fs_root_nonempty_behavior === 'preserve-local') {
                throw new PreserveLocalSkipException(
                    "PRESERVE-LOCAL: path resolves outside filesystem root via symlink: {$dir}",
                );
            }
            throw new RuntimeException(
                "Security: Refusing to create directory outside filesystem root: {$dir}",
            );
        }

        if (is_dir($dir) && !LocalLink::is_link($dir)) {
            if ($this->fs_root_nonempty_behavior === 'preserve-local' && !is_writable($dir)) {
                throw new PreserveLocalSkipException(
                    "PRESERVE-LOCAL: directory not writable: {$dir}",
                );
            }
            return;
        }

        $relative = Utils::relative_path_under($dir, $real_filesystem_root);
        if ($relative === null) {
            throw new RuntimeException(
                "Security: Refusing to create directory outside filesystem root: {$dir}",
            );
        }

        if ($relative === "") {
            return;
        }

        $current = $real_filesystem_root;
        foreach (explode("/", $relative) as $part) {
            if ($part === "") {
                continue;
            }
            $current = wp_join_unix_paths($current, $part);

            if (LocalLink::is_link($current) && $this->fs_root_nonempty_behavior === 'preserve-local') {
                // Never create directories through a symlink no pull wrote —
                // the symlink and its target contents are shared hosting
                // infrastructure that must not be modified. A link a pull
                // wrote leads to a directory under the filesystem root.
                if ($this->path_traverses_symlink_no_pull_wrote($current)) {
                    throw new PreserveLocalSkipException(
                        "PRESERVE-LOCAL: symlink in directory path: {$current}",
                    );
                }
            } elseif (LocalLink::is_link($current)) {
                $this->audit_log(
                    "Removing symlink blocking directory: {$current}",
                    true,
                );
                Utils::remove_without_following_links($current);
                // Clear cached realpath so the subsequent realpath() check
                // sees the new directory instead of the removed symlink.
                clearstatcache(true, $current);
            }

            // Remove file if blocking directory creation
            if (is_file($current)) {
                if ($this->fs_root_nonempty_behavior === 'preserve-local') {
                    throw new PreserveLocalSkipException(
                        "PRESERVE-LOCAL: file blocks directory creation: {$current}",
                    );
                }
                $this->audit_log(
                    "Removing file blocking directory: {$current}",
                    true,
                );
                if (!unlink($current)) {
                    throw new RuntimeException(
                        "Failed to remove file blocking directory: {$current}",
                    );
                }
            }

            // Create directory if it doesn't exist
            if (is_dir($current)) {
                if ($this->fs_root_nonempty_behavior === 'preserve-local' && !is_writable($current)) {
                    throw new PreserveLocalSkipException(
                        "PRESERVE-LOCAL: directory not writable: {$current}",
                    );
                }
            } elseif (!mkdir($current, 0755) && !is_dir($current)) {
                throw new RuntimeException(
                    "Failed to create directory: {$current}\n" .
                        "Error: " .
                        (error_get_last()["message"] ?? "unknown"),
                );
            }

            $resolved = realpath($current);
            if ($resolved === false || !Utils::path_is_same_as_or_descendant_of(Utils::normalize_path($resolved, Utils::native_path_format()), $real_filesystem_root)) {
                throw new RuntimeException(
                    "Security: Refusing to create directory outside filesystem root: {$current}",
                );
            }
        }
    }

    /**
     * Handle a directory chunk (create empty directory).
     */
    private function handle_directory_chunk(array $chunk): void
    {
        $headers = $chunk["headers"];
        $raw_header = $headers["x-directory-path"] ?? "";
        $remote_absolute_path = base64_decode($raw_header, true);
        $ctime = (int) ($headers["x-directory-ctime"] ?? 0);

        if ($remote_absolute_path === false || $remote_absolute_path === "") {
            if ($raw_header !== "") {
                $this->audit_log(
                    "Warning: base64_decode failed for x-directory-path header: " .
                        substr($raw_header, 0, 100),
                    true,
                );
            }
            return;
        }

        $local_absolute_path = $this->path_mapper()->remote_path_to_local_path(
            $remote_absolute_path
        );

        // In preserve-local mode, if the directory already exists (as a real
        // directory or via a symlink to a directory), keep it as-is.
        // Also skip if the path, or any parent component, is a symlink that
        // no pull wrote — we never create new directories through those.
        if ($this->fs_root_nonempty_behavior === 'preserve-local') {
            if (is_dir($local_absolute_path)) {
                $this->audit_log("PRESERVE-LOCAL skip directory (exists): {$remote_absolute_path}", true);
                $this->emit_skip_progress($remote_absolute_path);
                if ($ctime > 0) {
                    $this->pull_index_journal->record_remote_upsert($remote_absolute_path, $ctime, 0, "dir");
                }
                return;
            }
            if (
                LocalLink::is_link($local_absolute_path)
                || $this->path_traverses_symlink_no_pull_wrote(dirname($local_absolute_path))
            ) {
                $this->audit_log("PRESERVE-LOCAL skip directory (symlink in path): {$remote_absolute_path}", true);
                $this->emit_skip_progress($remote_absolute_path);
                if ($ctime > 0) {
                    $this->pull_index_journal->record_remote_upsert($remote_absolute_path, $ctime, 0, "dir");
                }
                return;
            }
        }

        // An existing root directory needs no parent creation or replacement.
        // Check the root itself; its parent is deliberately outside the pull tree.
        $path_format = Utils::native_path_format();
        $is_existing_root_directory = Utils::normalize_path_separators($local_absolute_path, $path_format)
            === Utils::normalize_path_separators($this->filesystem_root, $path_format)
            && is_dir($local_absolute_path) && !LocalLink::is_link($local_absolute_path);
        $this->assert_local_path_within_root(
            $is_existing_root_directory ? $local_absolute_path : dirname($local_absolute_path)
        );

        if (
            (file_exists($local_absolute_path) || LocalLink::is_link($local_absolute_path)) &&
            (!is_dir($local_absolute_path) || LocalLink::is_link($local_absolute_path))
        ) {
            if (
                !$this->remove_local_absolute_path_without_following_symlinks($local_absolute_path)
            ) {
                throw new RuntimeException(
                    "Failed to replace path with directory: {$remote_absolute_path}",
                );
            }
        }

        // Create directory, removing any files that block the path
        try {
            $this->create_directory_if_missing($local_absolute_path);
        } catch (PreserveLocalSkipException $e) {
            $this->audit_log($e->getMessage(), true);
            $this->emit_skip_progress($remote_absolute_path);
            return;
        }

        $this->audit_log("Directory: {$remote_absolute_path}", false);

        if ($ctime > 0) {
            $this->pull_index_journal->record_remote_upsert(
                $remote_absolute_path,
                $ctime,
                0,
                "dir",
                $local_absolute_path
            );
        }
    }

    /**
     * Recreates a symlink from the export stream in the local filesystem.
     *
     * Decodes the base64-encoded path and target from the chunk headers,
     * validates that the target stays within the filesystem root (preventing
     * directory traversal), then creates the symlink.  Failures are logged
     * to the audit log and reported as symlink_error progress events — they
     * do not halt the pull.
     *
     * @param array $chunk Multipart chunk with x-symlink-path, x-symlink-target,
     *                     and x-symlink-ctime headers (all base64-encoded).
     */
    private function handle_symlink_chunk(array $chunk): void
    {
        $headers = $chunk["headers"];
        $raw_path = $headers["x-symlink-path"] ?? "";
        $path = base64_decode($raw_path, true);
        $target = base64_decode($headers["x-symlink-target"] ?? "", true);
        $ctime = (int) ($headers["x-symlink-ctime"] ?? 0);

        // Skip if path or target is missing/empty
        if ($path === false || $path === "" || $target === false || $target === "") {
            if ($raw_path !== "" && ($path === false || $path === "")) {
                $this->audit_log(
                    "Warning: base64_decode failed for x-symlink-path header: " .
                        substr($raw_path, 0, 100),
                    true,
                );
            }
            return;
        }

        $local_absolute_path = $this->path_mapper()->remote_path_to_local_path($path);
        $target_for_local = $this->rewrite_symlink_target_for_local_filesystem(
            $path,
            $local_absolute_path,
            $target,
        );

        // In preserve-local mode, keep whatever already exists at the symlink
        // path unless it is a link where an earlier pull recorded a link: then
        // it is one Reprint wrote, and it follows the source like a changed
        // file does. On Windows a file copy may stand in for a file link, so
        // a regular file counts there too; directories never count. The
        // remote index, not the fetch list, decides, because the source may
        // send a part nobody requested. Also skip if any parent component is
        // a symlink that no pull wrote — we never create new content through
        // those.
        if ($this->fs_root_nonempty_behavior === 'preserve-local') {
            if (file_exists($local_absolute_path) || LocalLink::is_link($local_absolute_path)) {
                if (LocalLink::has_value($local_absolute_path, $target_for_local)) {
                    // A link an earlier pull created still records the
                    // source's old ctime, or size 0 from older versions, so
                    // record the source's current ctime and lstat() size (the
                    // length of the value) or the next pull fetches it again.
                    // A link no pull recorded is never adopted this way.
                    if ($ctime > 0 && $this->remote_index_records_pulled_link($path)) {
                        $this->pull_index_journal->record_remote_upsert($path, $ctime, strlen($target), "link", $local_absolute_path);
                        $this->remember_link_a_pull_wrote($local_absolute_path, $target_for_local);
                        $this->audit_log("Symlink unchanged: {$path} -> {$target_for_local}", false);
                        $this->output_progress([
                            "type" => "symlink",
                            "path" => $path,
                            "target" => $target_for_local,
                            "message" => "Symlink: {$path} -> {$target}",
                        ]);
                        return;
                    }
                    $this->audit_log("PRESERVE-LOCAL skip symlink (unchanged): {$path} -> {$target}", false);
                    $this->emit_skip_progress($path);
                    return;
                }
                $local_path_may_be_pulled_link = LocalLink::is_link($local_absolute_path)
                    || ( Utils::native_path_format() === 'windows' && is_file($local_absolute_path) );
                if (!$local_path_may_be_pulled_link || !$this->remote_index_records_pulled_link($path)) {
                    $this->audit_log("PRESERVE-LOCAL skip symlink (path exists): {$path} -> {$target}", true);
                    $this->emit_skip_progress($path);
                    return;
                }
            }
            if ($this->path_traverses_symlink_no_pull_wrote(dirname($local_absolute_path))) {
                $this->audit_log("PRESERVE-LOCAL skip symlink (symlink in path): {$path} -> {$target}", true);
                $this->emit_skip_progress($path);
                return;
            }
        }

        // Validate that the symlink target doesn't escape the filesystem root.
        $root = $this->filesystem_root;
        try {
            $this->assert_local_path_within_root(dirname($local_absolute_path));
            $this->assert_symlink_target_within_root(
                dirname($local_absolute_path),
                $target_for_local,
                $root
            );
        } catch (RuntimeException $e) {
            $this->audit_log($e->getMessage(), true);
            $this->output_progress([
                "type" => "symlink_error",
                "path" => $path,
                "target" => $target_for_local,
                "error" => $e->getMessage(),
                "message" => "Symlink error: {$path} -> {$target}",
            ]);
            return;
        }

        // Remove existing file/symlink if present
        if (file_exists($local_absolute_path) || LocalLink::is_link($local_absolute_path)) {
            if (
                !$this->remove_local_absolute_path_without_following_symlinks($local_absolute_path)
            ) {
                $this->audit_log(
                    "Failed to remove existing path for symlink: {$local_absolute_path}",
                    true,
                );
                $this->output_progress([
                    "type" => "symlink_error",
                    "path" => $path,
                    "target" => $target_for_local,
                    "error" => "Failed to replace existing path",
                    "message" => "Symlink error: {$path} -> {$target}",
                ]);
                return;
            }
        }

        // Create parent directory
        $dir = dirname($local_absolute_path);
        if (!is_dir($dir)) {
            try {
                $this->create_directory_if_missing($dir);
            } catch (PreserveLocalSkipException $e) {
                $this->audit_log($e->getMessage(), true);
                $this->emit_skip_progress($path);
                return;
            } catch (RuntimeException $e) {
                // Log error and skip this symlink
                $this->audit_log(
                    "Failed to create directory for symlink: {$dir}",
                    true,
                );
                $this->output_progress([
                    "type" => "symlink_error",
                    "path" => $path,
                    "target" => $target_for_local,
                    "error" => "Failed to create parent directory",
                    "message" => "Symlink error: {$path} -> {$target}",
                ]);
                return;
            }
        }

        // Windows PHP links only to an existing target. Sources send a link
        // and its target in any order, so create this one after the fetch.
        if (!LocalLink::can_create_symlink_before_target() && !LocalLink::target_exists($target_for_local, $local_absolute_path)) {
            $this->defer_symlink($path, $target_for_local, $target, $ctime);
            return;
        }

        $this->place_symlink($path, $local_absolute_path, $target_for_local, $target, $ctime);
    }

    /**
     * Creates one pulled symlink and records it, or reports why it was skipped.
     *
     * @param string $remote_absolute_path Remote path of the link.
     * @param string $local_absolute_path  Local path of the link.
     * @param string $local_link_value     Link value for the local filesystem.
     * @param string $source_link_value    Link value the source sent, for progress messages.
     * @param int    $ctime                Source ctime of the link, or 0.
     */
    private function place_symlink(
        string $remote_absolute_path,
        string $local_absolute_path,
        string $local_link_value,
        string $source_link_value,
        int $ctime
    ): void {
        if (!LocalLink::create_symlink($local_link_value, $local_absolute_path)) {
            $this->audit_log(
                "Failed to create symlink: {$local_absolute_path} -> {$local_link_value}",
                true,
            );
            $this->output_progress([
                "type" => "symlink_error",
                "path" => $remote_absolute_path,
                "target" => $local_link_value,
                "error" => "Failed to create symlink",
                "message" => "Symlink error: {$remote_absolute_path} -> {$source_link_value}",
            ]);
            return;
        }

        $this->remember_link_a_pull_wrote($local_absolute_path, $local_link_value);

        // touch() follows the link, changes its target's mtime, and can create
        // an empty file where a later intermediate symlink needs to go. Keep
        // the source ctime only in the journal; it cannot be set with touch().

        if (LocalLink::is_junction($local_absolute_path)) {
            $junction_target = @readlink($local_absolute_path);
            $this->audit_log("Symlink: {$remote_absolute_path} -> {$local_link_value} | created as a junction to {$junction_target}", false);
        } elseif (!LocalLink::is_link($local_absolute_path)) {
            $this->audit_log(
                "Symlink copied: {$remote_absolute_path} -> {$local_link_value} | this Windows account cannot create symlinks, so the file is a copy of its target as of this pull",
                false,
            );
        } else {
            $this->audit_log("Symlink: {$remote_absolute_path} -> {$local_link_value}", false);
        }

        if ($ctime > 0) {
            $this->pull_index_journal->record_remote_upsert(
                $remote_absolute_path,
                $ctime,
                0,
                "link",
                $local_absolute_path
            );
        }

        $this->output_progress([
            "type" => "symlink",
            "path" => $remote_absolute_path,
            "target" => $local_link_value,
            "message" => "Symlink: {$remote_absolute_path} -> {$source_link_value}",
        ]);
    }

    // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI errors are never HTML.
    /**
     * Records a symlink part to create once the fetch has completed.
     *
     * The line is written before the part counts as handled, so a resumed
     * fetch that replays the part appends it again; creating it twice is a no-op.
     *
     * @param string $remote_absolute_path Remote path of the link.
     * @param string $local_link_value     Link value for the local filesystem.
     * @param string $source_link_value    Link value the source sent, for progress messages.
     * @param int    $ctime                Source ctime of the link, or 0.
     */
    private function defer_symlink(string $remote_absolute_path, string $local_link_value, string $source_link_value, int $ctime): void
    {
        $deferred_symlink = Utils::json_encode_or_throw([
            "path" => base64_encode($remote_absolute_path),
            "target" => base64_encode($local_link_value),
            "source_target" => base64_encode($source_link_value),
            "ctime" => $ctime,
        ]) . "\n";
        if (@file_put_contents($this->deferred_symlinks_file, $deferred_symlink, FILE_APPEND | LOCK_EX) !== strlen($deferred_symlink)) {
            $php_error = error_get_last()['message'] ?? 'PHP reported no reason';
            throw new RuntimeException("Could not append a deferred symlink to {$this->deferred_symlinks_file}: {$php_error}");
        }
        $this->audit_log("SYMLINK DEFERRED | {$remote_absolute_path} -> {$local_link_value} | target not yet downloaded", false);
    }

    /**
     * Creates the symlinks deferred during the fetch, then forgets them.
     *
     * Every downloaded target exists by now, but a deferred link can target
     * another deferred link listed after it. Each pass creates the links whose
     * targets exist and carries the rest to the next pass. Once a pass creates
     * none, the last pass reports the rest like any other link this client
     * cannot create: their targets lie outside the pulled selection.
     * Repeating a pass after an interruption skips links that already have
     * their value.
     */
    private function create_deferred_symlinks(): void
    {
        $remaining_symlinks_file = $this->deferred_symlinks_file . ".remaining";
        $create_links_to_missing_targets = false;
        while (file_exists($this->deferred_symlinks_file)) {
            $deferred_symlinks_handle = @fopen($this->deferred_symlinks_file, "r");
            $remaining_symlinks_handle = @fopen($remaining_symlinks_file, "w");
            if ($deferred_symlinks_handle === false || $remaining_symlinks_handle === false) {
                $php_error = error_get_last()['message'] ?? 'PHP reported no reason';
                throw new RuntimeException("Could not open {$this->deferred_symlinks_file} and {$remaining_symlinks_file} for the deferred symlink pass: {$php_error}");
            }
            $created_links = 0;
            $remaining_links = 0;
            $line_number = 0;
            while (true) {
                $deferred_symlink_line = fgets($deferred_symlinks_handle);
                if ($deferred_symlink_line === false) {
                    break;
                }
                ++$line_number;
                $deferred_symlink = json_decode($deferred_symlink_line, true);
                foreach (["path", "target", "source_target"] as $base64_field) {
                    if (!is_array($deferred_symlink) || !is_string($deferred_symlink[$base64_field] ?? null) || !is_string(base64_decode($deferred_symlink[$base64_field], true))) {
                        throw new RuntimeException("Deferred symlink line {$line_number} in {$this->deferred_symlinks_file} must have a base64 string \"{$base64_field}\"; observed: " . substr($deferred_symlink_line, 0, 200));
                    }
                }
                if (!is_int($deferred_symlink["ctime"] ?? null)) {
                    throw new RuntimeException("Deferred symlink line {$line_number} in {$this->deferred_symlinks_file} must have an integer \"ctime\"; observed: " . substr($deferred_symlink_line, 0, 200));
                }
                $remote_absolute_path = base64_decode($deferred_symlink["path"], true);
                $local_link_value = base64_decode($deferred_symlink["target"], true);
                $local_absolute_path = $this->path_mapper()->remote_path_to_local_path($remote_absolute_path);
                if (LocalLink::has_value($local_absolute_path, $local_link_value)) {
                    continue;
                }
                if (file_exists($local_absolute_path) || LocalLink::is_link($local_absolute_path)) {
                    $this->audit_log("SYMLINK DEFERRED SKIP | {$remote_absolute_path} | a later part placed another entry there", true);
                    continue;
                }
                if (!$create_links_to_missing_targets && !LocalLink::target_exists($local_link_value, $local_absolute_path)) {
                    if (fwrite($remaining_symlinks_handle, $deferred_symlink_line) !== strlen($deferred_symlink_line)) {
                        $php_error = error_get_last()['message'] ?? 'PHP reported no reason';
                        throw new RuntimeException("Could not write to {$remaining_symlinks_file}: {$php_error}");
                    }
                    ++$remaining_links;
                    continue;
                }
                $this->place_symlink(
                    $remote_absolute_path,
                    $local_absolute_path,
                    $local_link_value,
                    base64_decode($deferred_symlink["source_target"], true),
                    $deferred_symlink["ctime"]
                );
                ++$created_links;
            }
            fclose($deferred_symlinks_handle);
            fclose($remaining_symlinks_handle);
            if ($remaining_links === 0) {
                @unlink($remaining_symlinks_file);
                @unlink($this->deferred_symlinks_file);
                $this->audit_log("FILE DELETE | {$this->deferred_symlinks_file} | deferred symlinks created");
                return;
            }
            if (!@rename($remaining_symlinks_file, $this->deferred_symlinks_file)) {
                $php_error = error_get_last()['message'] ?? 'PHP reported no reason';
                throw new RuntimeException("Could not replace {$this->deferred_symlinks_file} with {$remaining_symlinks_file}: {$php_error}");
            }
            $create_links_to_missing_targets = $created_links === 0;
        }
    }
    // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

    // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Local path errors are CLI text, not HTML.
    /**
     * Refuses a local path which resolves outside the filesystem root.
     *
     * Check parents before replacements and the complete retained path before
     * timestamp changes. Earlier source parts may have changed either path.
     *
     * @param string $local_absolute_path Local path or parent about to be used.
     * @throws RuntimeException When resolution fails or the path is outside the root.
     */
    private function assert_local_path_within_root(string $local_absolute_path): void
    {
        $resolved_path = $this->resolve_local_path_with_missing_tail($local_absolute_path);
        $root = Utils::normalize_path_separators($this->filesystem_root, Utils::native_path_format());
        if (!Utils::path_is_same_as_or_descendant_of($resolved_path, $root)) {
            throw new RuntimeException(
                "Refusing to change path outside filesystem root: {$local_absolute_path} " .
                "(resolves to {$resolved_path})"
            );
        }
    }

    /** Resolves links before parent segments, including links beyond a missing component. */
    private function resolve_local_path_with_missing_tail(string $absolute_path): string
    {
        // The constructor resolved the filesystem root with realpath(), so
        // no component up to and including the root is a link.
        return LocalLink::resolve_links($absolute_path, $this->filesystem_root);
    }

    // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

    /**
     * Reports a source error and invalidates selected file-fetch work.
     *
     * @param array $chunk {
     *     Source multipart error part.
     *     @type string $body JSON with error_type, base64 path, and message.
     * }
     * @param string $phase Client phase consuming the error.
     * @param StreamingContext $context Open request's current local file.
     */
    private function handle_error_chunk(
        array $chunk,
        string $phase,
        StreamingContext $context
    ): void {
        $body = $chunk["body"] ?? "";
        $data = json_decode($body, true);
        if (!$data) {
            $this->audit_log(
                "REMOTE ERROR | phase={$phase} | raw (JSON decode failed): " .
                    substr($body, 0, 500),
                true,
            );
            return;
        }

        $error_type = $data["error_type"] ?? "unknown";
        $encoded_path = $data["path"] ?? "";
        $path = "";
        if ($encoded_path !== "") {
            $this->assert_valid_received_path($encoded_path, "remote error path");
            /** @var string $path Validation above checked the base64 path and source format. */
            $path = base64_decode($encoded_path, true);
            $path = Utils::normalize_path_separators($path, $this->get_state()->remote_path_format());
        }
        $message = $data["message"] ?? "Error";

        $this->audit_log(
            "REMOTE ERROR | phase={$phase} | type={$error_type} | path={$path} | message={$message}",
            true,
        );

        $is_file_error = in_array(
            $error_type,
            ["file_changed", "file_missing", "file_open", "file_read"],
            true,
        );
        if ($phase === "files" && $path !== "" && $is_file_error) {
            $selected = $this->is_selected_for_pulling($path, false, "file");
            if (!$selected && $this->follow_symlinks) {
                // Followed targets can be selected outside an include prefix.
                $selected = $this->next_remote_index_contains_remote_absolute_path_prefix($path);
            }
            if (!$selected) {
                $this->audit_log("Skipped file error outside the pull selection: {$path}", true);
                return;
            }
            $local_absolute_path = $this->path_mapper()->remote_path_to_local_path($path);
            try {
                // A missing-file error may refer to a vanished local file.
                // Check its parent even when the file itself no longer exists.
                $this->assert_local_path_within_root(dirname($local_absolute_path));
            } catch (RuntimeException $error) {
                $this->audit_log('Skipped file error cleanup: ' . $error->getMessage(), true);
                return;
            }
            $context->remote_file_path = null;
            $context->remote_file_size = null;
            if ($context->file_handle && $context->file_path === $local_absolute_path) {
                fclose($context->file_handle);
                $context->file_handle = null;
                $context->file_path = null;
                $context->file_ctime = null;
                $context->file_bytes_written = 0;
            }

            if (file_exists($local_absolute_path) || LocalLink::is_link($local_absolute_path)) {
                @unlink($local_absolute_path);
            }
            $this->pull_index_journal->record_remote_invalidation($path);

            if ($error_type === "file_changed") {
                $this->record_volatile_file($path);
            }
        }

        // Path errors finish that fetch entry. Request errors have no path.
        if ($phase === "files" && $path !== "") {
            $this->progress_reporter->complete_path(0);
        }

        $error_progress_message = "Remote error: {$error_type} " . ($path !== "" ? $path : "");
        $this->progress->show_progress_line(TerminalProgress::escape_text($error_progress_message));
        $this->output_progress(
            [
                "type" => "error",
                "phase" => $phase,
                "error_type" => $error_type,
                "path" => $path,
                "error_message" => $message,
                "message" => $error_progress_message,
            ],
            true,
        );
        if (in_array($phase, ["index", "files"], true) && $error_type === "exception") {
            // A source exception cannot become another partial fetch forever.
            // For example, Windows PHP may be unable to read a stored link target.
            // Stop at the saved cursor so the user can correct the source first.
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Remote error rendered as CLI text, not HTML.
            throw new RuntimeException("Remote {$phase} failed: {$message}");
        }
    }

    /**
     * Emit source progress separately from client stages and command results.
     * Source counters describe its current file, not completed local work.
     *
     * @param array $chunk {
     *     Multipart progress part.
     *     @type string $body JSON supplied by the source server.
     * }
     * @param string $phase Client phase consuming this part.
     */
    private function handle_progress(array $chunk, string $phase): void
    {
        $data = json_decode($chunk["body"] ?? "", true);
        if (!is_array($data) || $data === []) {
            return;
        }

        $record = ["type" => "remote_progress", "phase" => $phase];
        if (isset($data["message"]) && is_string($data["message"])) {
            $record["remote_message"] = $data["message"];
        }
        $current_file = $data["current_file"] ?? [];
        if (is_array($current_file)) {
            foreach (["size" => "file_bytes_total", "bytes_read" => "file_bytes_read"] as $source_key => $counter_key) {
                $value = $current_file[$source_key] ?? null;
                if (is_int($value) && $value >= 0) {
                    $record["remote_counters"][$counter_key] = $value;
                }
            }
        }
        $this->output_progress($record);
    }

    /**
     * Put the endpoint in the query of the supplied URL and every other client-generated parameter in the body.
     *
     * @param array $params Endpoint-specific pull options, including tuning,
     *                      path selections, table selections, and row filters.
     * @return array {
     *     @type string $url    API URL with the endpoint appended to its query.
     *     @type array  $params Options to send in the POST body.
     * }
     */
    private function build_request(
        string $endpoint,
        ?string $cursor,
        array $params = []
    ): array {
        unset($params['endpoint']);
        $preflight_record = $this->get_state()->preflight_record();
        // Preflight keeps the legacy path parameters so a new client can learn
        // which path encoding an older server supports before using it.
        $server_supports_base64_paths = $endpoint !== 'preflight' && (
            !empty($preflight_record['data']['capabilities']['rot13_base64_request_values'])
            || !empty($preflight_record['data']['capabilities']['base64_path_parameters'])
        );
        if ($server_supports_base64_paths) {
            foreach (["directory", "list_dir", "pulled_before"] as $parameter) {
                if (!array_key_exists($parameter, $params)) {
                    continue;
                }
                $paths = is_array($params[$parameter]) ? $params[$parameter] : [$params[$parameter]];
                foreach ($paths as $key => $path) {
                    $encoded_path = base64_encode($path);
                    $paths[$key] = $this->encode_request_base64($encoded_path);
                }
                $params[$parameter] = is_array($params[$parameter]) ? $paths : reset($paths);
            }
        }
        // Keep the source export protocol value accepted by existing servers.
        // It selects one source site; the target boots as single-site WordPress.
        $params["multisite_mode"] = "one-site-network-v1";
        if ($endpoint === "sql_chunk" && $this->sql_output_mode === "mysql") {
            // Portable dumps may later go into SQLite, which stores SET labels.
            // Only direct MySQL output can import masks without a label converter.
            // Older servers ignore this parameter and continue sending labels.
            $params["set_value_format"] = "unsigned";
        }
        if ($cursor !== null) {
            $params["cursor"] = $this->encode_request_base64($cursor);
        }
        return ['url' => Utils::endpoint_url($this->remote_reprint_api_url, $endpoint), 'params' => $params];
    }

    /**
     * Extract root directories from preflight wp_detect data.
     * Falls back to this when the URL doesn't contain directory[] params.
     */
    private function get_root_directories_from_preflight(): array
    {
        $roots = $this->get_state()->get('preflight.wp_detect.roots');
        if (empty($roots)) {
            return [];
        }
        $dirs = [];
        foreach ($roots as $root) {
            $path = $this->clean_preflight_path($root["path"] ?? null);
            if ($path !== null) {
                $dirs[] = $path;
            }
        }
        $dirs = array_values(array_unique($dirs));
        if (!empty($dirs)) {
            $this->audit_log(
                "DIRECTORY AUTO-DETECT | from preflight wp_detect.roots: " .
                    implode(", ", $dirs),
            );
        }
        return $dirs;
    }

    /**
     * Build the list of directories the server should traverse.
     *
     * Starts from the wp_detect roots (ABSPATH, etc.) and adds
     * WP_CONTENT_DIR and document_root when they live outside those
     * roots. On managed hosts like wp.com Atomic, these are on
     * separate paths (e.g. /srv/htdocs/wp-content and /srv/htdocs
     * vs /wordpress/core/6.9.4) so the server won't discover them
     * by traversing ABSPATH alone.
     */
    private function get_export_directories(): array
    {
        // Memoized: The inputs (include, remap, preflight) are all set before
        // the first caller and never change mid-run, so cache on first use.
        if ($this->export_directories_cache !== null) {
            return $this->export_directories_cache;
        }

        // With --include, files-pull should enumerate only the selected source path
        // prefixes. Do not add the default roots, remap sources, document root, or
        // auto-prepend/append directories below.
        if (!empty($this->pull_only_files_with_path_prefixes)) {
            $this->export_directories_cache = $this->pull_only_files_with_path_prefixes;
            return $this->export_directories_cache;
        }

        $dirs = $this->get_root_directories_from_preflight();
        if (empty($dirs)) {
            $this->export_directories_cache = [];
            return $this->export_directories_cache;
        }

        $state = $this->get_state();

        // Collect extra paths that may live outside the wp_detect roots.
        $extra_paths = [
            "document_root" => $this->clean_preflight_path(
                $state->get('preflight.runtime.document_root')
            ),
            "content_dir" => $this->clean_preflight_path(
                $state->get('preflight.database.wp.paths_urls.content_dir')
            ),
        ];

        if ($this->extra_directory !== null && $this->extra_directory !== "") {
            $extra_paths["extra_directory"] = Utils::trim_right_slash($this->extra_directory, $this->get_state()->remote_path_format());
        }

        // Ensure every --remap source is enumerated — including plugins or
        // uploads directories that live outside the WordPress roots and so
        // wouldn't be discovered by traversal alone.
        $remap_index = 0;
        foreach (array_keys($this->resolved_path_mappings) as $source) {
            $extra_paths["remap_source_{$remap_index}"] = $source;
            $remap_index++;
        }

        // auto_prepend_file / auto_append_file may point to directories
        // outside the WordPress roots (e.g. /scripts/env.php on Atomic).
        // Include those directories so the remote exporter traverses them.
        $ini_all = $state->get('preflight.runtime.ini_get_all');
        foreach (["auto_prepend_file", "auto_append_file"] as $ini_key) {
            $ini_path = $ini_all[$ini_key] ?? "";
            if (is_string($ini_path) && Utils::is_absolute_path($ini_path, $state->remote_path_format())) {
                // dirname() runs on the client. Convert source separators first
                // so D:\scripts\env.php yields D:/scripts on a Unix client.
                $ini_path = Utils::normalize_path_separators($ini_path, $state->remote_path_format());
                $ini_dir = Utils::trim_right_slash(dirname($ini_path) . '/', $state->remote_path_format());
                if ($ini_dir !== "/") {
                    $extra_paths[$ini_key] = $ini_dir;
                }
            }
        }

        foreach ($extra_paths as $label => $path) {
            if ($path === null || $path === "") {
                continue;
            }
            // Check if this path is already covered by an existing dir.
            if (!Utils::path_is_same_as_or_descendant_of($path, $dirs)) {
                $dirs[] = $path;
                $this->audit_log(
                    "DIRECTORY AUTO-DETECT | adding {$label} outside roots: " .
                        $path,
                );
            }
        }

        $this->export_directories_cache = $dirs;
        return $this->export_directories_cache;
    }

    /**
     * Sort the next remote index before a command reads it.
     */
    private function sort_next_remote_index_file(): void
    {
        if (sort_index_file($this->next_remote_index_file)) {
            return;
        }

        throw new RuntimeException(
            "Cannot sort the next remote index because it does not exist: {$this->next_remote_index_file}",
        );
    }

    /**
     * Authentication headers for curl ("Name: value"), or [] with no credential.
     *
     * @param string $method HTTP method of the request being built.
     * @param string $url    Full request URL, endpoint included.
     */
    private function get_auth_headers(string $method, string $url): array
    {
        if ($this->public_key_client !== null) {
            return $this->public_key_client->get_curl_headers($method, $url);
        }
        if ($this->hmac_client !== null) {
            return $this->hmac_client->get_curl_headers($method, $url);
        }
        return [];
    }

    /**
     * Reset request error state at the start of each HTTP request.
     */
    private function reset_request_error_state(): void
    {
        $this->last_curl_errno = null;
        $this->last_http_code = null;
        $this->last_retry_after = null;
        $this->last_curl_timeout = false;
        $this->last_error_code = null;
    }

    /** Honest non-browser User-Agent used when no saved choice exists. */
    private const DEFAULT_USER_AGENT = "Reprint/1.0";

    /**
     * Browser User-Agent candidates retained for preflight fallback.
     * Some WAFs block browser UAs that carry custom auth headers, so the
     * honest non-browser identity remains the default when none is saved.
     */
    private const ALTERNATE_USER_AGENTS = [
        "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36",
        "Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:132.0) Gecko/20100101 Firefox/132.0",
    ];

    private function get_base_headers(string $accept): array
    {
        $headers = $this->request_context_headers;
        $headers['Accept'] = $accept;
        $headers['Accept-Encoding'] = 'gzip, deflate';
        $headers['Cache-Control'] = 'no-cache';
        $headers['Pragma'] = 'no-cache';
        $headers['Connection'] = 'keep-alive';

        $header_lines = [];
        foreach ($headers as $name => $value) {
            $header_lines[] = "{$name}: {$value}";
        }

        return $header_lines;
    }

    /**
     * Build the multipart chunk handler callback shared by both parser
     * creation sites inside fetch_streaming.
     *
     * File parts are forwarded as body data arrives so large files are written
     * to disk incrementally. Index arrays likewise emit one entry at a time;
     * only the complete event may advance their cursor. Other parts still hold
     * their SQL or metadata body until complete.
     */
    private function make_chunk_handler(
        StreamingContext $context,
        &$current_chunk
    ): callable {
        return function ($event) use ($context, &$current_chunk) {
            $headers = $event["headers"];
            if (!$current_chunk) {
                // Entry paths must be checked even when this caller ignores
                // the part. Symlink targets are different: ../ may be valid
                // there, and the symlink handler checks the resolved target.
                foreach ([
                    "x-file-path", "x-directory-path", "x-symlink-path",
                    "x-index-path", "x-filesystem-root",
                ] as $path_header) {
                    if (isset($headers[$path_header]) && $headers[$path_header] !== "") {
                        $this->assert_valid_received_path($headers[$path_header], $path_header);
                    }
                }
            }

            if ($event["type"] === "body") {
                $chunk_type = $headers["x-chunk-type"] ?? "";
                if ($chunk_type === "index_batch") {
                    if (!$current_chunk) {
                        $current_chunk = [
                            "headers" => $headers,
                            "index_parser" => new \Reprint\Importer\Protocol\JsonArrayStreamParser(
                                function ($entry) use ($context, $headers): void {
                                    // Check batch paths even when this caller ignores index entries.
                                    if (is_array($entry) && isset($entry["path"]) && $entry["path"] !== "") {
                                        $this->assert_valid_received_path($entry["path"], "index batch path");
                                    }
                                    if ($context->on_chunk) {
                                        ( $context->on_chunk )([
                                            "headers" => $headers,
                                            "body" => "",
                                            "index_entry" => $entry,
                                            "is_streaming_body" => true,
                                        ]);
                                    }
                                }
                            ),
                        ];
                    }
                    $current_chunk["index_parser"]->feed($event["data"]);
                    return;
                }
                if ($chunk_type === "file") {
                    if (!$current_chunk) {
                        $current_chunk = [
                            "headers" => $headers,
                            "body_streamed" => true,
                            "started" => false,
                        ];
                    }

                    if ($context->on_chunk) {
                        $stream_headers = $headers;
                        if (!empty($current_chunk["started"])) {
                            $stream_headers["x-first-chunk"] = "0";
                        }
                        // The parser emits a separate complete event after the
                        // last body bytes, so close/index the file from there.
                        $stream_headers["x-last-chunk"] = "0";
                        ($context->on_chunk)([
                            "headers" => $stream_headers,
                            "body" => $event["data"],
                            // Suppresses state saves while a streamed file
                            // part body is still being written.
                            "is_streaming_body" => true,
                        ]);
                    }
                    $current_chunk["started"] = true;
                    return;
                }

                if (!$current_chunk) {
                    $current_chunk = [
                        "headers" => $headers,
                        "body" => $event["data"],
                    ];
                } else {
                    $current_chunk["body"] =
                        ($current_chunk["body"] ?? "") .
                        $event["data"];
                }
            } elseif ($event["type"] === "complete") {
                $chunk_type = $headers["x-chunk-type"] ?? "";
                if (isset($current_chunk["index_parser"])) {
                    $current_chunk["index_parser"]->finish();
                    $current_chunk = ["headers" => $headers, "body" => ""];
                }
                if ($chunk_type === "error") {
                    $error = json_decode($current_chunk["body"] ?? "", true);
                    if (is_array($error) && isset($error["path"]) && $error["path"] !== "") {
                        try {
                            $this->assert_valid_received_path($error["path"], "remote error path");
                        } catch (\InvalidArgumentException $exception) {
                            $this->audit_log('Skipped remote error: ' . $exception->getMessage(), true);
                            // The following part must start fresh after an ignored error.
                            $current_chunk = null;
                            return;
                        }
                    }
                }
                if ($chunk_type === "file" && !empty($current_chunk["body_streamed"])) {
                    if ($context->on_chunk) {
                        $close_headers = $headers;
                        $close_headers["x-first-chunk"] = "0";
                        ($context->on_chunk)([
                            "headers" => $close_headers,
                            "body" => "",
                            // Forces a save at every streamed file-part
                            // boundary, even if the periodic counter has not
                            // reached SAVE_STATE_EVERY_N_CHUNKS.
                            "is_streaming_close" => true,
                        ]);
                    }
                } elseif ($current_chunk) {
                    // Chunk complete - emit to handler
                    if ($context->on_chunk) {
                        ($context->on_chunk)(
                            $current_chunk,
                        );
                    }
                } elseif ($headers) {
                    // No body data - emit just headers
                    if ($context->on_chunk) {
                        ($context->on_chunk)([
                            "headers" =>
                                $headers,
                            "body" => "",
                        ]);
                    }
                }
                $current_chunk = null;
            }
        };
    }

    /**
     * Validate one base64-encoded entry path under source and client separators before dispatch.
     *
     * @param mixed  $encoded_path Path field received in a header or JSON body.
     * @param string $label        Name of the received path field.
     */
    private function assert_valid_received_path($encoded_path, string $label): void
    {
        $path = is_string($encoded_path) ? base64_decode($encoded_path, true) : false;
        if ($path === false) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Protocol validation error rendered as CLI text.
            throw new \InvalidArgumentException("{$label} must contain a base64-encoded path; received " . json_encode($encoded_path, JSON_INVALID_UTF8_SUBSTITUTE));
        }
        // Runtime-file requests also come from the source's preflight response,
        // so matching a request does not replace path validation.
        $remote_path_format = $this->get_state()->remote_path_format();
        Utils::assert_valid_path($path, $remote_path_format, $label);
        // Backslashes in Unix names become separators on Windows clients.
        // Check those components too, without changing the received name.
        if ($remote_path_format === 'unix' && Utils::native_path_format() === 'windows') {
            Utils::assert_valid_path(str_replace('\\', '/', $path), 'unix', "{$label} on this client");
        }
    }

    /**
     * Check for cURL errors after curl_exec and record the error code and timeout state.
     *
     * @throws CurlTimeoutException          When the request times out.
     * @throws TransientInterruptionException When the response ends early.
     * @throws RuntimeException              For every other cURL error.
     */
    private function check_curl_error($ch): void
    {
        $error_number = curl_errno($ch);
        if (!$error_number) {
            return;
        }

        $error_message = curl_error($ch);
        $protocol = self::describe_curl_http_version(
            (int) curl_getinfo($ch, CURLINFO_HTTP_VERSION),
        );
        $timeout_error_number = defined("CURLE_OPERATION_TIMEDOUT")
            ? CURLE_OPERATION_TIMEDOUT
            : 28;

        $this->last_error_code = "CURL_ERROR";
        $this->last_curl_errno = $error_number;
        $this->last_curl_timeout = $error_number === $timeout_error_number;

        if ($this->last_curl_timeout) {
            throw new CurlTimeoutException(
                "cURL error over {$protocol}: {$error_message}",
            );
        }

        if (in_array($error_number, self::TRANSIENT_CURL_ERROR_NUMBERS, true)) {
            throw new TransientInterruptionException(
                "cURL error ({$error_number}) over {$protocol}: {$error_message}",
            );
        }

        throw new RuntimeException(
            "cURL error ({$error_number}) over {$protocol}: {$error_message}",
        );
    }

    /**
     * Render a CURLINFO_HTTP_VERSION value as the wire protocol name.
     *
     * An error number alone does not say which protocol a request negotiated,
     * which is what makes a transport failure hard to diagnose after the fact.
     * Naming the protocol in the error puts it in the operator's log.
     *
     * These are libcurl's runtime values, not PHP's constant names, so they are
     * matched as literals: CURL_HTTP_VERSION_3 does not exist on the PHP 7.4
     * this package supports, and naming it would fatal on any PHP that predates
     * it while libcurl still reports 30 for an h3 transfer.
     *
     * @param int $http_version Value from curl_getinfo(CURLINFO_HTTP_VERSION).
     */
    private static function describe_curl_http_version(int $http_version): string
    {
        switch ($http_version) {
            case 1: // CURL_HTTP_VERSION_1_0
                return "HTTP/1.0";
            case 2: // CURL_HTTP_VERSION_1_1
                return "HTTP/1.1";
            case 3: // CURL_HTTP_VERSION_2_0
                return "HTTP/2";
            case 30: // CURL_HTTP_VERSION_3
                return "HTTP/3";
            default:
                // CURL_HTTP_VERSION_NONE — the connection failed before a
                // protocol was negotiated, or the value is from a newer curl.
                return "unnegotiated HTTP version";
        }
    }

    /** Whether the next request is the last immediate retry before exit 3. */
    private function is_next_request_final_retry_attempt(): bool
    {
        // The current failure has not been counted yet.
        $failures = $this->get_state()->consecutive_interrupted_responses + 1;

        return $this->get_interrupted_response_limit() - $failures <= 1;
    }

    /**
     * Record one interrupted request after its durable cursor has been saved
     * in command state. Reprint retries while the failure count remains below
     * the limit. Reaching the limit asks the caller to try the command later.
     *
     * A durable cursor advance resets the no-progress count, even if the
     * response later failed. Different temporary errors share the count.
     *
     * @param string                         $phase         Endpoint whose request failed.
     * @param ?string                        $cursor_before Durable cursor at request start.
     * @param ?string                        $cursor_after  Last durable cursor after the request.
     * @param TransientInterruptionException $exception     Original request failure.
     */
    protected function assert_can_retry_after_interrupted_response(
        string $phase,
        ?string $cursor_before,
        ?string $cursor_after,
        TransientInterruptionException $exception
    ): void {
        if ($cursor_after !== null && $cursor_after !== $cursor_before) {
            $this->get_state()->consecutive_interrupted_responses = 0;
        } else {
            $this->get_state()->consecutive_interrupted_responses++;
        }
        $this->save_state();
        $count = $this->get_state()->consecutive_interrupted_responses;
        $failure_limit = $this->get_interrupted_response_limit();
        $this->audit_log(
            "TEMPORARY REQUEST FAILURE | {$phase} | " .
                "consecutive_failures_without_progress={$count}/" .
                $failure_limit .
                " | cursor_moved=" .
                ($cursor_after !== $cursor_before ? "yes" : "no") .
                " | " . $exception->getMessage(),
            true,
        );

        if ($count >= $failure_limit) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The remote failure is rendered only as CLI text.
            throw new RetryLaterException(
                "The remote request failed {$count} consecutive times " .
                "without cursor progress during {$phase}. Try the command again later. " .
                "Last failure: " . $exception->getMessage(),
                0,
                $exception,
            );
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        $retry_after_seconds = null;
        if ($this->last_retry_after !== null) {
            if (ctype_digit($this->last_retry_after)) {
                $retry_after_seconds = (int) $this->last_retry_after;
            } else {
                // HTTP dates include the two obsolete formats hosts may still send.
                foreach (['D, d M Y H:i:s \\G\\M\\T', 'l, d-M-y H:i:s \\G\\M\\T', 'D M j H:i:s Y'] as $format) {
                    $retry_at = DateTimeImmutable::createFromFormat($format, $this->last_retry_after, new DateTimeZone('GMT'));
                    $date_errors = DateTimeImmutable::getLastErrors();
                    if ($retry_at !== false && ( $date_errors === false || ( $date_errors['warning_count'] === 0 && $date_errors['error_count'] === 0 ) )) {
                        $retry_after_seconds = (int) max(0, ceil($retry_at->getTimestamp() - microtime(true)));
                        break;
                    }
                }
            }
        }
        if ($retry_after_seconds === null && $this->last_http_code === 429) {
            // A host may omit Retry-After. Try brief waits, then let the caller
            // schedule a later run if a longer host block remains in place.
            $retry_after_seconds = self::RATE_LIMIT_RETRY_DELAYS[max(0, $count - 1)];
        }
        if ($retry_after_seconds === null || $retry_after_seconds === 0) {
            return;
        }
        $retry_after_seconds = min($retry_after_seconds, self::MAX_RETRY_WAIT_SECONDS);

        $seconds_label = $retry_after_seconds === 1 ? 'second' : 'seconds';
        $message = $exception->getMessage() . "\nWaiting {$retry_after_seconds} {$seconds_label} before retrying {$phase}.";
        $this->audit_log("HTTP RETRY | {$phase} | Retry-After: " . ( $this->last_retry_after ?? '(absent)' ) . " | {$message}", true);
        $this->progress->clear_progress_line();
        $this->progress->print_line($message . "\n");
        $this->output_progress([
            'type' => 'lifecycle',
            'event' => 'retry',
            'http_code' => $this->last_http_code,
            'error_code' => $this->last_error_code,
            'retry_after_seconds' => $retry_after_seconds,
            'message' => $message,
        ], true);

        // The cursor was saved above. Stopping during the wait leaves it usable.
        $retry_deadline = hrtime(true) / 1e9 + $retry_after_seconds;
        $last_heartbeat = hrtime(true) / 1e9;
        $remaining_seconds = $retry_after_seconds;
        while ($remaining_seconds > 0) {
            usleep( (int) min(1000000, ceil($remaining_seconds * 1000000)) );
            $this->progress->tick_spinner();
            $now = hrtime(true) / 1e9;
            if ($now - $last_heartbeat >= 10) {
                $this->output_progress(['heartbeat' => true, 'message' => $message], true);
                $last_heartbeat = $now;
            }
            $remaining_seconds = $retry_deadline - $now;
        }
    }

    /** Allow one final HTTP 429 attempt after all fallback waits. */
    private function get_interrupted_response_limit(): int
    {
        return $this->last_http_code === 429
            ? count(self::RATE_LIMIT_RETRY_DELAYS) + 1
            : self::MAX_CONSECUTIVE_INTERRUPTED_RESPONSES;
    }

    /**
     * Details shared by the progress error and final CLI error JSON records.
     *
     * @param Throwable $exception Failure being reported, not a previous cause.
     * @return array {
     *     @type string $exception                             Reported exception class.
     *     @type int    $http_code                             HTTP status when received with the failure. Otherwise omitted.
     *     @type int    $curl_errno                            Nonzero cURL error number. Otherwise omitted.
     *     @type int    $consecutive_failures_without_progress Consecutive stalled requests when the retry-later limit is reached.
     * }
     */
    public function get_error_details(Throwable $exception): array
    {
        $details = ['exception' => get_class($exception)];
        if ($this->last_http_code > 0) {
            $details['http_code'] = $this->last_http_code;
        }
        if ($this->last_curl_errno > 0) {
            $details['curl_errno'] = $this->last_curl_errno;
        }
        if ($exception instanceof RetryLaterException) {
            $details['consecutive_failures_without_progress'] =
                $this->get_state()->consecutive_interrupted_responses;
        }
        return $details;
    }

    /**
     * Diagnose an HTTP error and return a user-friendly message with
     * actionable advice. Used by fetch_json() and fetch_streaming() to
     * turn opaque "HTTP 403" messages into something a non-expert can
     * act on.
     *
     * Returns ['message' => ..., 'code' => ...].
     *
     * @param int         $http_code    HTTP status code (0 for connection failures).
     * @param string|null $body         Response body (may be HTML, JSON, or empty).
     * @param string|null $redirect_url The Location header / CURLINFO_REDIRECT_URL for 3xx responses.
     * @param string|null $request_url  Full URL of the diagnosed request, endpoint included. A
     *                                  signature mismatch names its signed target. Without it
     *                                  the message names the API URL.
     * @param array<string, string> $response_headers Final response headers keyed by lowercase name.
     *                                               Repeated names keep their last value.
     */
    private function diagnose_http_error(int $http_code, ?string $body, ?string $redirect_url = null, ?string $request_url = null, array $response_headers = []): array
    {
        if ( ( $response_headers['cf-mitigated'] ?? null ) === 'challenge' ) {
            return [
                'code' => 'CLOUDFLARE_CHALLENGE',
                'message' =>
                    "Cloudflare blocked the request with a browser challenge (HTTP {$http_code}). " .
                    "Reprint cannot complete browser challenges.\n\n" .
                    "Ask the site administrator to disable the challenge for POST requests to the " .
                    "Reprint API URL or allowlist this machine's IP address, then try again.",
            ];
        }

        $body = ($body !== null && $body !== false) ? $body : '';
        $signed_request_target = Site_Export_HMAC_Client::request_target($request_url ?? $this->remote_reprint_api_url);

        $decoded = json_decode($body, true);
        $server_msg = is_array($decoded) ? ($decoded['error'] ?? null) : null;
        $server_reason = is_array($decoded) && isset($decoded['reason']) && is_string($decoded['reason']) ? $decoded['reason'] : null;

        $looks_like_html = !is_array($decoded) && $body !== '' && (
            stripos($body, '<html') !== false ||
            stripos($body, '<!doctype') !== false ||
            Utils::str_starts_with($body, '<')
        );
        $looks_like_wordfence_block_page = $looks_like_html &&
            stripos($body, 'Your access to this site has been limited') !== false &&
            stripos($body, 'Generated by Wordfence') !== false;

        // ── Redirects ────────────────────────────────────────────
        if ($http_code >= 300 && $http_code < 400) {
            $msg = $redirect_url
                ? "Wrong URL. The server redirected to {$redirect_url} " .
                  "(HTTP {$http_code}).\n\n" .
                  "Reprint does not follow redirects to avoid silently " .
                  "connecting to the wrong server. Retry with the target " .
                  "URL above."
                : "Wrong URL. The server returned a redirect (HTTP {$http_code}) " .
                  "instead of the export API.\n\n" .
                  "Reprint does not follow redirects. Check whether the site " .
                  "uses http vs https or www vs non-www and retry with the " .
                  "canonical URL.";
            return ['code' => 'REDIRECT', 'message' => $msg];
        }

        // ── Authentication / authorization ───────────────────────
        // 503 not_configured and no_keys_enrolled are auth answers too: the
        // site is in a state where no credential of the kind we sent can succeed.
        $is_auth_refusal = $http_code === 401 || $http_code === 403;
        $is_unconfigured_site = $http_code === 503
            && in_array($server_reason, ['not_configured', 'no_keys_enrolled'], true);
        if ($is_auth_refusal || $is_unconfigured_site) {
            $using_key = $this->public_key_client !== null;
            $key_hint = '';
            if ($using_key) {
                $key_hint = "\n\nYour Migration Token (ID " . $this->public_key_client->get_key_id() . "):\n\n  "
                    . $this->public_key_client->get_public_key();
            }

            // Older plugins verify this client's key signatures, so only a
            // token request can be refused for the plugin's age.
            if (
                $this->hmac_client !== null
                && is_older_plugin_authentication_refusal($http_code, $decoded)
            ) {
                return [
                    'code' => 'AUTH_PLUGIN_OUTDATED',
                    'message' => older_plugin_authentication_error_detail(),
                ];
            }
            // Before public-key authentication was added, plugins required
            // X-Auth-Content-Hash for token requests. Key requests lack that
            // header, so those plugins return an authentication error without
            // a reason code. Updating the plugin adds key verification.
            if (
                $using_key
                && $server_reason === null
                && is_older_plugin_authentication_refusal($http_code, $decoded)
            ) {
                return [
                    'code' => 'AUTH_KEY_UNSUPPORTED',
                    'message' =>
                        "The site rejected the key signature without a reason code, which an older " .
                        "Reprint Server plugin does when it does not understand key authentication.\n\n" .
                        "Update the Reprint Server plugin.",
                ];
            }
            if ($server_reason === 'client_update_required') {
                return [
                    'code' => 'AUTH_VERSION_MISMATCH',
                    'message' => is_string($server_msg) ? $server_msg : 'The site uses another Reprint authentication version.',
                ];
            }

            // This client sent X-Auth-Key-Id, so a key host that asks for a
            // key never received it.
            if ($server_reason === 'requires_key_auth' && $using_key) {
                return [
                    'code' => 'AUTH_HEADERS_STRIPPED',
                    'message' =>
                        "Authentication headers were stripped. The site did not receive the " .
                        "X-Auth-Key-Id header this client sent.\n\n" .
                        "A proxy, CDN, or security plugin is removing custom " .
                        "HTTP headers before they reach WordPress.",
                ];
            }
            if ($server_reason === 'requires_key_auth') {
                return [
                    'code' => 'AUTH_REQUIRES_KEY',
                    'message' =>
                        "This site's host has OpenSSL, so it accepts key authentication only; " .
                        "connection tokens are not accepted there.\n\n" .
                        "Run `" . self::keygen_command($this->remote_reprint_api_url, $this->state_dir) . "` " .
                        "(or `reprint pull` with no --secret) and enroll the printed Migration Token under Tools > Reprint Server, " .
                        "then run the command again without --secret.",
                ];
            }
            if ($server_reason === 'requires_token_auth') {
                // Older plugins without OpenSSL check the previous token
                // signature format. Update them before switching from a key
                // to this client's token signatures.
                $token_advice = is_older_plugin_authentication_refusal($http_code, $decoded)
                    ? "Update the Reprint Server plugin, then pass --secret=TOKEN " .
                        "using the connection token configured under Tools > Reprint Server."
                    : "Pass --secret=TOKEN using the connection token configured under Tools > Reprint Server.";
                return [
                    'code' => 'AUTH_REQUIRES_TOKEN',
                    'message' =>
                        "This site's PHP cannot verify Migration Tokens because OpenSSL is unavailable. " .
                        "Reprint therefore requires the site's connection token.\n\n" .
                        $token_advice,
                ];
            }
            if ($server_reason === 'no_keys_enrolled') {
                if ($using_key) {
                    $not_configured_message =
                        "This site requires key authentication but has no keys enrolled. " .
                        "Enroll this Migration Token under Tools > Reprint Server." . $key_hint;
                } else {
                    // A key host keeps a stored token but never accepts it, so
                    // setting a token there would change nothing.
                    $not_configured_message =
                        "This site's host requires key authentication and has no keys enrolled. " .
                        "The connection token you passed is not accepted there.\n\n" .
                        "Run `" . self::keygen_command($this->remote_reprint_api_url, $this->state_dir) . "` " .
                        "(or `reprint pull` with no --secret) and enroll the printed Migration Token under Tools > Reprint Server, " .
                        "then run the command again without --secret.";
                }
                return ['code' => 'AUTH_NOT_CONFIGURED', 'message' => $not_configured_message];
            }
            if ($server_reason === 'not_configured') {
                // A missing or broken token, a broken secret.php, or a host
                // configuration error: only the site's message says which.
                $not_configured_message = is_string($server_msg)
                    ? "The Reprint Server plugin could not authenticate the request. The site reported: {$server_msg}"
                    : "The Reprint Server plugin reported an authentication configuration error without a detail. " .
                        "Check the connection settings under Tools > Reprint Server and the site's PHP error log.";
                // Older plugins also answer not_configured when no keys are enrolled.
                if ($using_key && is_older_plugin_authentication_refusal($http_code, $decoded)) {
                    $not_configured_message .= "\n\nIf the site has no keys enrolled, enroll this Migration Token under Tools > Reprint Server." . $key_hint;
                }
                return ['code' => 'AUTH_NOT_CONFIGURED', 'message' => $not_configured_message];
            }
            if ($server_reason === 'unknown_key') {
                return [
                    'code' => 'AUTH_UNKNOWN_KEY',
                    'message' =>
                        "This Migration Token is not enrolled on the site. Enroll it under Tools > Reprint Server, " .
                        "or check that the Migration Token ID matches an enrolled Migration Token." . $key_hint,
                ];
            }

            if ($this->hmac_client === null && !$using_key) {
                return [
                    'code' => 'AUTH_NO_CREDENTIAL',
                    'message' =>
                        "No credential was provided and the remote site requires authentication.\n\n" .
                        "Run `" . self::keygen_command($this->remote_reprint_api_url, $this->state_dir) . "` and enroll " .
                        "the printed key, or pass --secret=TOKEN with the connection token from Tools > Reprint Server.",
                ];
            }

            if ($server_msg === null) {
                return [
                    'code' => 'AUTH_FAILED',
                    'message' =>
                        "The request was blocked (HTTP {$http_code}) but the " .
                        "server did not say why. The Reprint Server plugin always " .
                        "explains authentication failures, so something " .
                        "upstream is blocking the request — a server-level " .
                        "firewall, .htaccess rule, or security plugin.",
                ];
            }

            if (!$using_key && $server_reason === 'signature_mismatch') {
                return [
                    'code' => 'AUTH_SECRET_MISMATCH',
                    'message' =>
                        "Signature rejected. The --secret value may not match the connection token " .
                        "under Tools > Reprint Server. A changed HTTP method, path, or query also breaks both token and key signatures. " .
                        "A proxy, CDN, or host rule may be rewriting the request on its way to WordPress. This machine signed: " .
                        $signed_request_target,
                ];
            }

            if ($using_key && $server_reason === 'signature_mismatch') {
                // The site found the key by an id derived from the key itself,
                // so the signed method, path, or query differs from what the
                // site received.
                return [
                    'code' => 'AUTH_REQUEST_REWRITTEN',
                    'message' =>
                        "Signature rejected. The site received a different request path or query than " .
                        "this machine signed: " .
                        $signed_request_target . "\n\n" .
                        "A proxy, CDN, or host rule is rewriting the request on its way to WordPress, " .
                        "for example by removing a path prefix. Use the URL at which WordPress itself " .
                        "receives the request, or ask the host to pass the path and query through unchanged. " .
                        "The key is not the problem; enrolling a new one will not help.",
                ];
            }

            if ($server_reason === 'timestamp_expired') {
                return [
                    'code' => 'AUTH_CLOCK_SKEW',
                    'message' =>
                        "Clock out of sync. {$server_msg}\n\n" .
                        "Check this machine's clock (run `date`) and compare " .
                        "it with the server's time.",
                ];
            }

            if ($server_reason === 'missing_header') {
                return [
                    'code' => 'AUTH_HEADERS_STRIPPED',
                    'message' =>
                        "Authentication headers were stripped. The server " .
                        "reported: {$server_msg}\n\n" .
                        "A proxy, CDN, or security plugin is removing custom " .
                        "HTTP headers before they reach WordPress.",
                ];
            }

            return [
                'code' => 'AUTH_FAILED',
                'message' => "Authentication failed: {$server_msg}",
            ];
        }

        // ── Wordfence block page ─────────────────────────────────
        if (($http_code === 503 || $http_code === 200) && $looks_like_wordfence_block_page) {
            return [
                'code' => 'WORDFENCE_BLOCKED',
                'message' =>
                    "Wordfence blocked this machine (HTTP {$http_code}). Its request " .
                    "limit or another firewall rule stopped Reprint.\n\n" .
                    "Wait for a temporary block to expire, then resume. If it " .
                    "keeps happening, ask the site administrator to raise the " .
                    "limit or allowlist this machine's IP address.",
            ];
        }

        // ── Export not configured (503 from exporter) ────────────
        if ($http_code === 503 && $server_msg !== null) {
            return [
                'code' => 'EXPORT_NOT_CONFIGURED',
                'message' =>
                    "The Reprint Server plugin is installed but not configured. " .
                    "The server reported: {$server_msg}",
            ];
        }

        // ── Not found ────────────────────────────────────────────
        if ($http_code === 404) {
            $msg = "The Reprint Server plugin is not installed on the remote site.";
            if ($looks_like_html) {
                $msg .= " The server returned an HTML 404 page instead of " .
                         "the export API.";
            } else {
                $msg .= " The server returned HTTP 404.";
            }
            $msg .= "\n\nRun `php reprint.phar install-server` for setup " .
                     "instructions.";
            return ['code' => 'NOT_FOUND', 'message' => $msg];
        }

        if ($http_code === 429) {
            $msg = "The source is limiting requests (HTTP 429 Too Many Requests).";
            if ($server_msg !== null) {
                $msg .= "\n\nThe source reported: {$server_msg}";
            }
            $msg .= "\n\nWait before trying again. If this continues, ask the source host to allow requests from this migration machine.";
            return ['code' => 'RATE_LIMITED', 'message' => $msg];
        }

        if ($http_code === 413) {
            $msg = "The source rejected the request as too large (HTTP 413).";
            if ($server_msg !== null) {
                $msg .= "\n\nThe source reported: {$server_msg}";
            }
            return ['code' => 'REQUEST_TOO_LARGE', 'message' => $msg];
        }

        // An endpoint media-type rejection and a firewall greylist can both
        // return 415.
        if ($http_code === 415) {
            $msg = unsupported_media_type_error_detail();
            if ($server_msg !== null) {
                $msg .= "\n\nThe target reported: {$server_msg}";
            }
            return ['code' => 'UNSUPPORTED_MEDIA_TYPE', 'message' => $msg];
        }

        // ── Server errors ────────────────────────────────────────
        if ($http_code >= 500) {
            $msg = $server_msg
                ? "The remote server crashed: {$server_msg}"
                : "The remote server crashed (HTTP {$http_code}).";
            $msg .= "\n\nThis is a problem on the remote server. " .
                     "Check its PHP error log for details.";
            return ['code' => 'SERVER_ERROR', 'message' => $msg];
        }

        // ── HTML response (plugin not installed / wrong URL) ─────
        if ($looks_like_html) {
            return [
                'code' => 'HTML_RESPONSE',
                'http_code' => $http_code,
                'message' =>
                    "The Reprint Server plugin is not installed on the remote site. " .
                    "The server returned an HTML page (HTTP {$http_code}) " .
                    "instead of a JSON API response.\n\n" .
                    "Run `php reprint.phar install-server` for setup " .
                    "instructions.",
            ];
        }

        // ── Fallback ─────────────────────────────────────────────
        return [
            'code' => 'HTTP_ERROR',
            'message' => $server_msg
                ? "HTTP error {$http_code}: {$server_msg}"
                : "Unexpected HTTP status {$http_code}.",
        ];
    }

    /**
     * Whether Reprint itself sent this error. Its deliberate JSON failures
     * repeat the HTTP status in `code`. HTML, empty, and unmarked JSON
     * bodies can come from an upstream server or firewall instead.
     */
    private static function is_reprint_error_response(int $http_code, ?string $body): bool
    {
        $decoded_body = json_decode($body ?? '', true);
        return is_array($decoded_body)
            && isset($decoded_body['code'])
            && $decoded_body['code'] === $http_code;
    }

    /**
     * Format a diagnosed error as a single string for display.
     * Also stores the error code on the instance for output_progress
     * and write_progress_file to pick up.
     */
    private function format_diagnosed_error(array $diagnosis): string
    {
        $this->last_error_code = $diagnosis['code'];
        return $diagnosis['message'];
    }

    /**
     * Fetch a JSON response for a lightweight request (non-streaming).
     *
     * @param array $post_data Pull options returned by build_request().
     */
    private function fetch_json(string $url, array $post_data): array
    {
        $this->reset_request_error_state();

        $this->audit_log("HTTP_REQUEST | POST | " . self::mask_url_credentials($url), false);
        $body = http_build_query($post_data);

        $ch = curl_init($url);
        apply_curl_proxy_from_environment($ch);
        apply_curl_ca_bundle($ch, $this->insecure);
        apply_zipwp_access_cookie($ch, $url);

        $headers = [
            ...$this->get_base_headers("application/json"),
            ...($this->get_auth_headers('POST', $url)),
        ];
        $response_headers = [];

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_FOLLOWLOCATION => false,
            // Bound the connect phase separately from the total timeout: a
            // stalled TCP connect would otherwise consume the whole 30s
            // budget with no connection ever established. No server
            // legitimately takes 10s just to accept a connection, so a
            // connect failure here is fast and retryable.
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_ENCODING => "gzip, deflate",
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => function ($ch, $header_line) use (&$response_headers) {
                self::collect_response_header($response_headers, $header_line);
                $this->last_retry_after = $response_headers['retry-after'] ?? null;
                return strlen($header_line);
            },
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_NOPROGRESS => false,
            CURLOPT_PROGRESSFUNCTION =>
                function ($ch, $dl_total, $dl_now, $ul_total, $ul_now) {
                    $this->progress->tick_spinner();
                    return 0;
                },
        ]);

        $start = microtime(true);
        $body = curl_exec($ch);
        $elapsed = microtime(true) - $start;

        try {
            $this->check_curl_error($ch);
        } catch (RuntimeException $e) {
            return [
                "ok" => false,
                "http_code" => 0,
                "elapsed" => $elapsed,
                "body" => null,
                "json" => null,
                "error" => $e->getMessage(),
                "error_code" => $this->last_error_code,
                "curl_errno" => $this->last_curl_errno,
                "timeout" => $this->last_curl_timeout,
            ];
        }

        $http_code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $redirect_url = curl_getinfo($ch, CURLINFO_REDIRECT_URL) ?: null;

        if ($http_code !== 200 || ( $response_headers['cf-mitigated'] ?? null ) === 'challenge') {
            $this->last_http_code = $http_code;
            $diagnosis = $this->diagnose_http_error($http_code, $body, $redirect_url, $url, $response_headers);
            return [
                "ok" => false,
                "http_code" => $http_code,
                "elapsed" => $elapsed,
                "body" => $body,
                "json" => null,
                "error" => $this->format_diagnosed_error($diagnosis),
                "error_code" => $diagnosis['code'],
            ];
        }

        $json = null;
        $json_error = null;
        $error_code = null;
        if ($body !== false && $body !== "") {
            $json = json_decode($body, true);
            if ($json === null && json_last_error() !== JSON_ERROR_NONE) {
                // HTTP 200 but body isn't valid JSON — likely an HTML page
                // from a site that doesn't have the exporter installed.
                $diagnosis = $this->diagnose_http_error(200, $body, null, $url, $response_headers);
                if (
                    $diagnosis['code'] === 'HTML_RESPONSE' ||
                    $diagnosis['code'] === 'WORDFENCE_BLOCKED'
                ) {
                    $json_error = $this->format_diagnosed_error($diagnosis);
                    $error_code = $diagnosis['code'];
                } else {
                    $json_error = "Invalid JSON: " . json_last_error_msg();
                    $error_code = 'INVALID_JSON';
                }
            }
        }

        return [
            "ok" => $json_error === null,
            "http_code" => $http_code,
            "elapsed" => $elapsed,
            "body" => $body,
            "json" => $json,
            "error" => $json_error,
            "error_code" => $error_code,
        ];
    }

    /**
     * Fetch URL with streaming multipart parsing.
     */
    protected function fetch_streaming(
        string $url,
        StreamingContext $context,
        ?array $post_data = null,
        ?string $endpoint = null
    ): void {
        $this->reset_request_error_state();

        // A pending batch may have been prepared by an older client. Encode
        // an upload copy, never the saved batch or its path-based cursor.
        // tmpfile() keeps the copy alive through cURL and removes it on return.
        $encoded_file_list = null;
        if (!empty($this->get_state()->preflight_record()['data']['capabilities']['rot13_base64_request_values'])
            && isset($post_data['file_list']) && $post_data['file_list'] instanceof CURLFile) {
            $file_list = $post_data['file_list'];
            $file_list_input = fopen($file_list->getFilename(), 'rb');
            $encoded_file_list = tmpfile();
            if ($file_list_input === false || $encoded_file_list === false) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Local file-list I/O error rendered as CLI text.
                throw new RuntimeException('Could not open the file list or its temporary encoded upload: ' . $file_list->getFilename() . '.');
            }
            $write_file_list = static function (string $bytes) use ($encoded_file_list): void {
                if (fwrite($encoded_file_list, $bytes) !== strlen($bytes)) {
                    throw new RuntimeException('Could not write the encoded file-list upload.');
                }
            };
            $write_file_list('[');
            $first_entry = true;
            $file_list_parser = new \Reprint\Importer\Protocol\JsonArrayStreamParser(
                function ($entry) use ($write_file_list, &$first_entry): void {
                    if (is_array($entry) && isset($entry['path']) && is_string($entry['path'])
                        && substr($entry['path'], 0, 3) !== 'rp.') {
                        $entry['path'] = $this->encode_request_base64($entry['path']);
                    }
                    $separator = $first_entry ? '' : ',';
                    $write_file_list($separator . json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                    $first_entry = false;
                }
            );
            try {
                while (!feof($file_list_input)) {
                    $bytes = fread($file_list_input, 8192);
                    if ($bytes === false) {
                        throw new RuntimeException('Could not read the file-list upload: ' . $file_list->getFilename() . '.');
                    }
                    $file_list_parser->feed($bytes);
                }
                $file_list_parser->finish();
                $write_file_list(']');
                if (!fflush($encoded_file_list)) {
                    throw new RuntimeException('Could not flush the encoded file-list upload.');
                }
            } finally {
                fclose($file_list_input);
            }
            $post_data['file_list'] = new CURLFile(
                stream_get_meta_data($encoded_file_list)['uri'], $file_list->getMimeType(), $file_list->getPostFilename()
            );
        }

        // Log HTTP request details
        $log_parts = ["HTTP_REQUEST", "POST", self::mask_url_credentials($url)];

        if ($post_data && isset($post_data["file_list"])) {
            $file_list_part = $post_data["file_list"];
            if ($file_list_part instanceof CURLFile) {
                $upload_path = $file_list_part->getFilename();
                $upload_size = is_string($upload_path)
                    ? filesize($upload_path)
                    : false;
                $upload_size = $upload_size === false ? 0 : $upload_size;
                $log_parts[] = "file_list_file=" . $upload_size . "b";
            } else {
                $log_parts[] =
                    "file_list=" . strlen((string) $file_list_part) . "b";
            }
        }

        $this->audit_log(implode(" | ", $log_parts), false);

        $ch = curl_init($url);
        apply_curl_proxy_from_environment($ch);
        apply_curl_ca_bundle($ch, $this->insecure);
        apply_zipwp_access_cookie($ch, $url);

        $parser = null;
        $current_chunk = null;
        $bytes_received = 0;
        $last_heartbeat = microtime(true);
        $last_progress_check = microtime(true);
        $last_bytes_received = 0;
        $error_body = "";
        $audit_response_headers = "";
        $response_headers = [];

        // Build headers to look like a real browser
        $headers = [
            ...$this->get_base_headers("text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8"),
            "Upgrade-Insecure-Requests: 1",
            "Sec-Fetch-Dest: document",
            "Sec-Fetch-Mode: navigate",
            "Sec-Fetch-Site: none",
            "Sec-Fetch-User: ?1",
        ];

        // The endpoint travels in the URL, which the signature covers. Every
        // other export parameter travels in the body.
        $post_data = $post_data ?? [];
        curl_setopt($ch, CURLOPT_POST, true);
        $has_file = false;
        foreach ($post_data as $value) {
            if ($value instanceof CURLFile) {
                $has_file = true;
                break;
            }
        }
        if ($has_file) {
            // cURL requires flat multipart field names. PHP reconstructs the
            // bracketed names as arrays, just as it does for URL-encoded forms.
            $multipart_fields = [];
            $append_field = static function (string $name, $value) use (&$append_field, &$multipart_fields): void {
                if (!is_array($value)) {
                    $multipart_fields[$name] = $value;
                    return;
                }
                foreach ($value as $key => $child) {
                    // Form arrays omit nulls and encode booleans as 0 or 1.
                    if ($child === null) {
                        continue;
                    }
                    $append_field($name . '[' . $key . ']', is_bool($child) ? (int) $child : $child);
                }
            };
            foreach ($post_data as $name => $value) {
                $append_field( (string) $name, $value );
            }
            curl_setopt($ch, CURLOPT_POSTFIELDS, $multipart_fields);
        } else {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post_data));
        }

        array_push($headers, ...($this->get_auth_headers('POST', $url)));

        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => false,
            // Don't cap total transfer time — streaming responses can
            // legitimately run for 20+ minutes. Instead, detect stalled
            // connections: timeout only when fewer than 1 byte/sec is
            // received for 300 consecutive seconds.
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => 300,
            CURLOPT_ENCODING => "gzip, deflate",
            // Tick the spinner during transfers. curl calls this roughly
            // once per second even when no data is flowing, which keeps
            // the Braille spinner rotating so it looks alive.
            CURLOPT_NOPROGRESS => false,
            CURLOPT_PROGRESSFUNCTION =>
                function ($ch, $dl_total, $dl_now, $ul_total, $ul_now) {
                    $this->progress->tick_spinner();
                    return 0; // 0 = continue, non-zero = abort
                },
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => function ($ch, $header_line) use (
                &$parser,
                $context,
                &$current_chunk,
                &$audit_response_headers,
                &$response_headers
            ) {
                $len = strlen($header_line);
                self::collect_response_header($response_headers, $header_line);

                if (strncmp($header_line, 'HTTP/', 5) === 0) {
                    $this->last_retry_after = null;
                } elseif (stripos($header_line, 'Retry-After:') === 0) {
                    $this->last_retry_after = trim(substr($header_line, strlen('Retry-After:')));
                }

                $audit_header_line = rtrim($header_line, "\r\n");
                if (
                    preg_match(
                        '/^(Set-Cookie|Authorization|Proxy-Authorization|X-Auth-[^:]+):/i',
                        $audit_header_line,
                        $sensitive_header_match,
                    )
                ) {
                    $audit_header_line = $sensitive_header_match[1] . ': [redacted]';
                }
                if (
                    $audit_header_line !== '' &&
                    strlen($audit_response_headers) < self::MAX_AUDIT_RESPONSE_HEADER_BYTES
                ) {
                    $remaining_header_bytes =
                        self::MAX_AUDIT_RESPONSE_HEADER_BYTES - strlen($audit_response_headers);
                    $audit_response_headers .= substr(
                        $audit_header_line . "\n",
                        0,
                        $remaining_header_bytes,
                    );
                }

                // Parse Content-Type to extract boundary
                if (stripos($header_line, "Content-Type:") === 0) {
                    // Find boundary parameter
                    $pos = stripos($header_line, "boundary=");
                    if ($pos !== false) {
                        $boundary_start = $pos + 9; // length of 'boundary='
                        $boundary_value = substr($header_line, $boundary_start);
                        $boundary_value = trim($boundary_value);

                        // Remove quotes if present
                        if ($boundary_value[0] === '"') {
                            $quote_end = strpos($boundary_value, '"', 1);
                            if ($quote_end !== false) {
                                $boundary_value = substr(
                                    $boundary_value,
                                    1,
                                    $quote_end - 1,
                                );
                            }
                        } else {
                            // Find end (semicolon, comma, or whitespace)
                            $end_pos = strcspn($boundary_value, ";,\r\n \t");
                            $boundary_value = substr(
                                $boundary_value,
                                0,
                                $end_pos,
                            );
                        }

                        if ($boundary_value !== "") {
                            $this->audit_log(
                                "Creating multipart parser with boundary: $boundary_value",
                                false,
                            );
                            $parser = new \Reprint\Importer\Protocol\MultipartStreamParser(
                                $boundary_value,
                                $this->make_chunk_handler($context, $current_chunk),
                            );
                        }
                    }
                }

                return $len;
            },
            CURLOPT_WRITEFUNCTION => function ($ch, $data) use (
                &$parser,
                &$current_chunk,
                $context,
                &$bytes_received,
                &$last_heartbeat,
                &$last_progress_check,
                &$last_bytes_received,
                &$error_body
            ) {
                // If no parser yet, we might be receiving an error response
                if (!$parser) {
                    $error_body .= $data;
                    // A site's index.php may send whitespace before Reprint can
                    // set Content-Type. Drop only that prefix, across reads.
                    $error_body = ltrim($error_body, " \t\r\n");
                    if (strlen($error_body) > 65536) {
                        $error_body = substr($error_body, -65536);
                    }

                    // Strict fallback: after whitespace, require a boundary line.
                    if (strncmp($error_body, "--boundary-", 11) === 0) {
                        $line_end = strpos($error_body, "\n");
                        if ($line_end !== false) {
                            $line = rtrim(substr($error_body, 0, $line_end), "\r\n");
                            if (strncmp($line, "--boundary-", 11) === 0) {
                                $boundary = substr($line, 2);
                                if ($boundary !== "") {
                                    $this->audit_log(
                                        "Detected boundary in body (no Content-Type): {$boundary}",
                                        false,
                                    );
                                    $parser = new \Reprint\Importer\Protocol\MultipartStreamParser(
                                        $boundary,
                                        $this->make_chunk_handler($context, $current_chunk),
                                    );
                                    $parser->feed($error_body);
                                    $error_body = "";
                                }
                            }
                        }
                    }

                    static $logged_no_parser = false;
                    if (!$logged_no_parser && strlen($error_body) > 0) {
                        $this->audit_log(
                            "No parser, accumulating error body (first 500 chars): " .
                                substr($error_body, 0, 500),
                            false,
                        );
                        $logged_no_parser = true;
                    }
                } else {
                    // A newly detected parser already received this read in
                    // $error_body. Feed only subsequent reads here.
                    $parser->feed($data);
                }

                $bytes_received += strlen($data);

                // Check for stuck/slow transfer every 5 seconds
                $now = microtime(true);
                if ($now - $last_progress_check >= 5.0) {
                    $bytes_since_check = $bytes_received - $last_bytes_received;
                    $rate = $bytes_since_check / 5.0; // bytes per second

                    $this->output_progress([
                        "progress_check" => true,
                        "bytes_received" => $bytes_received,
                        "bytes_last_5s" => $bytes_since_check,
                        "rate_bps" => round($rate),
                    ], true);

                    // If we're receiving less than 1KB/s for 5 seconds, something is wrong
                    if ($bytes_since_check < 1024 && $bytes_received > 0) {
                        $this->audit_log(
                            "Warning: Slow transfer detected - {$bytes_since_check} bytes in 5 seconds",
                            false,
                        );
                    }

                    $last_progress_check = $now;
                    $last_bytes_received = $bytes_received;
                }

                // Output a structured heartbeat every second when JSONL or
                // verbose output is active.
                if ($now - $last_heartbeat >= 1.0) {
                    $heartbeat = [
                        "heartbeat" => true,
                        "bytes_received" => $bytes_received,
                    ];
                    // Only emit file counters when the fetch list has
                    // been counted (fetch phase).  During indexing the
                    // list doesn't exist yet and emitting files_done:0
                    // without files_total confuses consumers.
                    $file_progress = $this->files_pull_progress_record($context);
                    if (isset($file_progress['files_total'])) {
                        $heartbeat['command'] = $file_progress['command'];
                        $heartbeat['phase'] = $file_progress['phase'];
                        $heartbeat['files_done'] = $file_progress['files_done'];
                        $heartbeat['files_total'] = $file_progress['files_total'];
                        $heartbeat['message'] = $file_progress['message'];
                        $heartbeat['progress'] = $file_progress['progress'];
                    }
                    $this->output_progress($heartbeat, true);
                    $last_heartbeat = $now;
                }

                return strlen($data);
            },
        ]);

        $this->audit_log("Executing curl request...", false);
        $this->output_progress(["debug" => "Waiting for server response..."]);
        $result = curl_exec($ch);
        $this->audit_log(
            "curl_exec completed, result=" .
                ($result === false ? "false" : "true") .
                " | protocol=" .
                self::describe_curl_http_version(
                    (int) curl_getinfo($ch, CURLINFO_HTTP_VERSION),
                ),
            false,
        );

        try {
            $this->check_curl_error($ch);
        } catch (RuntimeException $curl_error) {
            $this->last_http_code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($endpoint !== null) {
                $this->handle_tuner_error($endpoint, [
                    "http_code" => 0,
                    "timeout" => $this->last_curl_timeout,
                    "curl_errno" => $this->last_curl_errno,
                ]);
            }
            throw $curl_error;
        }

        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $redirect_url = curl_getinfo($ch, CURLINFO_REDIRECT_URL) ?: null;
        $ttfb = (float) curl_getinfo($ch, CURLINFO_STARTTRANSFER_TIME);
        $total_time = (float) curl_getinfo($ch, CURLINFO_TOTAL_TIME);

        if (!isset($context->response_stats) || !is_array($context->response_stats)) {
            $context->response_stats = [];
        }
        $context->response_stats["ttfb"] = $ttfb;
        $context->response_stats["total_time"] = $total_time;

        if ($http_code !== 200 || ( $response_headers['cf-mitigated'] ?? null ) === 'challenge') {
            $this->last_http_code = (int) $http_code;
            if ($endpoint !== null) {
                $this->handle_tuner_error($endpoint, [
                    "http_code" => $http_code,
                    "timeout" => false,
                    "curl_errno" => 0,
                    "final_attempt" => $this->is_next_request_final_retry_attempt(),
                ]);
            }

            $response_headers_for_log = $audit_response_headers !== ''
                ? rtrim($audit_response_headers, "\n")
                : '(none)';

            // Log what we received
            $this->audit_log(
                "HTTP error {$http_code} | error_body length: " .
                    strlen($error_body) .
                    " | response_headers:\n" .
                    $response_headers_for_log,
                true,
            );

            $diagnosis = $this->diagnose_http_error($http_code, $error_body, $redirect_url, $url, $response_headers);
            $error_msg = $this->format_diagnosed_error($diagnosis);

            // Append stack trace from the server if available.
            if ($error_body) {
                $error_data = json_decode($error_body, true);
                if (is_array($error_data) && isset($error_data["trace"])) {
                    $error_msg .= "\n\nServer stack trace:\n" . $error_data["trace"];
                }
            }

            if ($this->is_potentially_transient_http_error($http_code, $error_body)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception is rendered only as CLI text.
                throw new TransientInterruptionException($error_msg);
            }

            throw new RuntimeException($error_msg);
        }

        if (!$parser) {
            $this->last_http_code = (int) $http_code;
            $snippet = $error_body ? substr($error_body, 0, 500) : "";
            throw new TransientInterruptionException(
                "Invalid response: missing multipart boundary. " .
                    ($snippet !== "" ? "Body: {$snippet}" : ""),
            );
        }

        if (!$context->saw_completion) {
            $this->last_http_code = (int) $http_code;
            throw new TransientInterruptionException(
                "Invalid response: missing completion chunk from server.",
            );
        }
    }

    /** Wrap already-base64 request data only after the source reports support. */
    private function encode_request_base64(string $encoded_value): string
    {
        $preflight_record = $this->get_state()->preflight_record();
        // The marker selects our decoder; ROT13 keeps a firewall's ordinary
        // base64 decoder from recovering paths in this value.
        return !empty($preflight_record['data']['capabilities']['rot13_base64_request_values'])
            ? 'rp.' . str_rot13($encoded_value)
            : $encoded_value;
    }

    /**
     * Collect one response's headers separately from the capped audit log.
     * A new status line discards headers from an interim or proxy response.
     *
     * @param array<string, string> $response_headers Headers keyed by lowercase name, keeping the last value for repeated names.
     * @param string                $header_line      One raw response header line from cURL.
     */
    private static function collect_response_header(array &$response_headers, string $header_line): void
    {
        if (strncmp($header_line, 'HTTP/', 5) === 0) {
            $response_headers = [];
            return;
        }
        $separator = strpos($header_line, ':');
        if ($separator !== false) {
            $response_headers[strtolower(substr($header_line, 0, $separator))] = trim(substr($header_line, $separator + 1));
        }
    }

    /** Decide whether an HTTP error is potentially transient. */
    private function is_potentially_transient_http_error(int $http_code, string $body): bool
    {
        if (self::is_reprint_error_response($http_code, $body)) {
            return false;
        }

        if (
            in_array(
                $http_code,
                self::POTENTIALLY_TRANSIENT_HTTP_STATUS_CODES,
                true,
            )
        ) {
            return true;
        }

        // An unmarked 401 or 403 after a signed request can be a temporary
        // firewall response produced before the request reaches Reprint.
        return ($http_code === 401 || $http_code === 403)
            && ( $this->hmac_client !== null || $this->public_key_client !== null );
    }

    /**
     * Reset command state while preserving data shared across commands.
     */
    private function reset_state(): void
    {
        $previous_state = $this->state;
        $this->state = new PullState();
        $this->state->set_preflight_record($previous_state->preflight_record());
        $this->state->version = $previous_state->version;
        $this->state->webhost = $previous_state->webhost;
        $this->state->user_agent = $previous_state->user_agent;
        $this->state->follow_symlinks = $previous_state->follow_symlinks;
        $this->state->include_host_plugins = $previous_state->include_host_plugins;
        $this->state->wp_core_in_filesystem_root = $previous_state->wp_core_in_filesystem_root;
        $this->state->apply->remote_paths_removed_from_local_site = $previous_state->apply->remote_paths_removed_from_local_site;
        $this->state->fs_root_nonempty_behavior = $previous_state->fs_root_nonempty_behavior;
        $this->state->max_allowed_packet = $previous_state->max_allowed_packet;
        $this->state->resolved_path_mappings_fingerprint = $previous_state->resolved_path_mappings_fingerprint;
        $this->state->css_url_mapping = $previous_state->css_url_mapping;
        $this->state->pull_pipeline = $previous_state->pull_pipeline;
    }

    /** Return the in-process pull state. */
    public function get_state(): PullState
    {
        return $this->state;
    }

    /**
     * Encode state path fields as base64 to make JSON persistence byte-safe.
     */
    private function encode_state_paths(array $state): array
    {
        $state["fetch"]["batch_file"] = $this->encode_state_path_value(
            $state["fetch"]["batch_file"] ?? null,
        );
        $state["current_file"] = $this->encode_state_path_value(
            $state["current_file"] ?? null,
        );
        $state["db_index"]["file"] = $this->encode_state_path_value(
            $state["db_index"]["file"] ?? null,
        );
        // Source paths are arbitrary bytes, which JSON cannot hold.
        foreach ($state["wp_core_in_filesystem_root"] ?? [] as $index => $entry) {
            $state["wp_core_in_filesystem_root"][$index] = [
                "abspath" => $this->encode_state_path_value($entry["abspath"]),
                "path_prefixes" => array_map([$this, "encode_state_path_value"], $entry["path_prefixes"]),
            ];
        }
        // Host-plugin paths were plain UTF-8 strings. Renamed Reprint plugins
        // can have other filename bytes; tag those without changing old records.
        foreach ($state['apply']['remote_paths_removed_from_local_site'] ?? [] as $index => $path) {
            if (preg_match('//u', $path) !== 1) {
                $state['apply']['remote_paths_removed_from_local_site'][$index] = ['path_b64' => base64_encode($path)];
            }
        }

        if (
            isset($state["preflight"]) &&
            is_array($state["preflight"]) &&
            isset($state["preflight"]["data"]) &&
            is_array($state["preflight"]["data"])
        ) {
            $state["preflight"]["data"] = $this->encode_preflight_data_paths(
                $state["preflight"]["data"],
            );
        }

        return $state;
    }

    /**
     * Decode base64-encoded path fields in state after loading.
     */
    private function decode_state_paths(array $state): array
    {
        $state["fetch"]["batch_file"] = $this->decode_state_path_value(
            $state["fetch"]["batch_file"] ?? null,
        );
        $state["current_file"] = $this->decode_state_path_value(
            $state["current_file"] ?? null,
        );
        $state["db_index"]["file"] = $this->decode_state_path_value(
            $state["db_index"]["file"] ?? null,
        );
        if (is_array($state["wp_core_in_filesystem_root"] ?? null)) {
            foreach ($state["wp_core_in_filesystem_root"] as $index => $entry) {
                if (!is_array($entry) || !is_array($entry["path_prefixes"] ?? null)) {
                    continue;
                }
                $state["wp_core_in_filesystem_root"][$index]["abspath"] =
                    $this->decode_state_path_value($entry["abspath"] ?? null);
                $state["wp_core_in_filesystem_root"][$index]["path_prefixes"] =
                    array_map([$this, "decode_state_path_value"], $entry["path_prefixes"]);
            }
        }
        foreach ($state['apply']['remote_paths_removed_from_local_site'] ?? [] as $index => $path) {
            if (is_array($path)) {
                $decoded = is_string($path['path_b64'] ?? null) ? base64_decode($path['path_b64'], true) : false;
                if ($decoded === false) {
                    throw new UnexpectedValueException('A saved runtime cleanup path contains invalid base64.');
                }
                $state['apply']['remote_paths_removed_from_local_site'][$index] = $decoded;
            }
        }

        if (
            isset($state["preflight"]) &&
            is_array($state["preflight"]) &&
            isset($state["preflight"]["data"]) &&
            is_array($state["preflight"]["data"])
        ) {
            $state["preflight"]["data"] = $this->decode_preflight_data_paths(
                $state["preflight"]["data"],
            );
        }

        return $state;
    }

    /**
     * Encode preflight path fields.
     */
    private function encode_preflight_data_paths(array $data): array
    {
        if (isset($data["wp_detect"]["searched"]) && is_array($data["wp_detect"]["searched"])) {
            foreach ($data["wp_detect"]["searched"] as $idx => $path) {
                $data["wp_detect"]["searched"][$idx] = $this->encode_state_path_value($path);
            }
        }

        if (isset($data["wp_detect"]["roots"]) && is_array($data["wp_detect"]["roots"])) {
            foreach ($data["wp_detect"]["roots"] as $idx => $root) {
                if (!is_array($root)) {
                    continue;
                }
                foreach (["path", "wp_load_path", "wp_config_path"] as $key) {
                    if (array_key_exists($key, $root)) {
                        $data["wp_detect"]["roots"][$idx][$key] = $this->encode_state_path_value($root[$key]);
                    }
                }
            }
        }

        if (isset($data["runtime"]) && is_array($data["runtime"])) {
            foreach (["temp_dir", "document_root", "script_filename", "cwd"] as $key) {
                if (array_key_exists($key, $data["runtime"])) {
                    $data["runtime"][$key] = $this->encode_state_path_value($data["runtime"][$key]);
                }
            }
        }

        if (isset($data["filesystem"]["directories"]) && is_array($data["filesystem"]["directories"])) {
            foreach ($data["filesystem"]["directories"] as $idx => $dir_entry) {
                if (!is_array($dir_entry) || !array_key_exists("path", $dir_entry)) {
                    continue;
                }
                $data["filesystem"]["directories"][$idx]["path"] = $this->encode_state_path_value($dir_entry["path"]);
            }
        }

        if (isset($data["htaccess"]["files"]) && is_array($data["htaccess"]["files"])) {
            foreach ($data["htaccess"]["files"] as $idx => $file_entry) {
                if (!is_array($file_entry) || !array_key_exists("path", $file_entry)) {
                    continue;
                }
                $data["htaccess"]["files"][$idx]["path"] = $this->encode_state_path_value($file_entry["path"]);
            }
        }

        if (isset($data["wp_content"]["roots"]) && is_array($data["wp_content"]["roots"])) {
            foreach ($data["wp_content"]["roots"] as $idx => $root_entry) {
                if (!is_array($root_entry)) {
                    continue;
                }
                foreach (["root", "content_dir"] as $key) {
                    if (array_key_exists($key, $root_entry)) {
                        $data["wp_content"]["roots"][$idx][$key] = $this->encode_state_path_value($root_entry[$key]);
                    }
                }
            }
        }

        return $data;
    }

    /**
     * Decode preflight path fields.
     */
    private function decode_preflight_data_paths(array $data): array
    {
        if (isset($data["wp_detect"]["searched"]) && is_array($data["wp_detect"]["searched"])) {
            foreach ($data["wp_detect"]["searched"] as $idx => $path) {
                $data["wp_detect"]["searched"][$idx] = $this->decode_state_path_value($path);
            }
        }

        if (isset($data["wp_detect"]["roots"]) && is_array($data["wp_detect"]["roots"])) {
            foreach ($data["wp_detect"]["roots"] as $idx => $root) {
                if (!is_array($root)) {
                    continue;
                }
                foreach (["path", "wp_load_path", "wp_config_path"] as $key) {
                    if (array_key_exists($key, $root)) {
                        $data["wp_detect"]["roots"][$idx][$key] = $this->decode_state_path_value($root[$key]);
                    }
                }
            }
        }

        if (isset($data["runtime"]) && is_array($data["runtime"])) {
            foreach (["temp_dir", "document_root", "script_filename", "cwd"] as $key) {
                if (array_key_exists($key, $data["runtime"])) {
                    $data["runtime"][$key] = $this->decode_state_path_value($data["runtime"][$key]);
                }
            }
        }

        if (isset($data["filesystem"]["directories"]) && is_array($data["filesystem"]["directories"])) {
            foreach ($data["filesystem"]["directories"] as $idx => $dir_entry) {
                if (!is_array($dir_entry) || !array_key_exists("path", $dir_entry)) {
                    continue;
                }
                $data["filesystem"]["directories"][$idx]["path"] = $this->decode_state_path_value($dir_entry["path"]);
            }
        }

        if (isset($data["htaccess"]["files"]) && is_array($data["htaccess"]["files"])) {
            foreach ($data["htaccess"]["files"] as $idx => $file_entry) {
                if (!is_array($file_entry) || !array_key_exists("path", $file_entry)) {
                    continue;
                }
                $data["htaccess"]["files"][$idx]["path"] = $this->decode_state_path_value($file_entry["path"]);
            }
        }

        if (isset($data["wp_content"]["roots"]) && is_array($data["wp_content"]["roots"])) {
            foreach ($data["wp_content"]["roots"] as $idx => $root_entry) {
                if (!is_array($root_entry)) {
                    continue;
                }
                foreach (["root", "content_dir"] as $key) {
                    if (array_key_exists($key, $root_entry)) {
                        $data["wp_content"]["roots"][$idx][$key] = $this->decode_state_path_value($root_entry[$key]);
                    }
                }
            }
        }

        return $data;
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private function encode_state_path_value($value)
    {
        if (!is_string($value) || $value === "") {
            return $value;
        }
        return self::STATE_PATH_ENCODING_PREFIX . base64_encode($value);
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private function decode_state_path_value($value)
    {
        if (!is_string($value) || $value === "") {
            return $value;
        }
        if (!Utils::str_starts_with($value, self::STATE_PATH_ENCODING_PREFIX)) {
            throw new UnexpectedValueException(
                "Pull state path is missing the base64: encoding prefix."
            );
        }
        $encoded = substr($value, strlen(self::STATE_PATH_ENCODING_PREFIX));
        $decoded = base64_decode($encoded, true);
        if ($decoded === false) {
            throw new UnexpectedValueException(
                "Pull state path contains invalid base64 after the base64: encoding prefix."
            );
        }
        return $decoded;
    }

    /** Load pull state and apply its saved User-Agent to the shared request context. */
    private function load_state_with_request_context(): PullState
    {
        $state = $this->load_state();
        $this->request_context_headers['User-Agent'] =
            $state->user_agent ?? self::DEFAULT_USER_AGENT;
        return $state;
    }

    /** Load pull state from disk. */
    private function load_state(): PullState
    {
        if (!file_exists($this->pull_state_file)) {
            return new PullState();
        }

        $contents = file_get_contents($this->pull_state_file);
        if ($contents === false) {
            return new PullState();
        }

        $state = json_decode($contents, true);
        if (!is_array($state)) {
            $this->audit_log(
                "Warning: corrupt state file detected, renaming and starting fresh",
                true,
            );
            $corrupt_name = $this->pull_state_file . ".corrupt." . time();
            @rename($this->pull_state_file, $corrupt_name);
            return new PullState();
        }

        $state = $this->decode_state_paths($state);

        return PullState::from_array($state);
    }

    /**
     * Save pull state to disk.
     *
     * Uses atomic write (temp file + rename) to prevent corruption if
     * the process is killed mid-write.
     */
    public function save_state(): void
    {
        if ($this->state_directory_released) {
            return;
        }
        // Keep the spinner alive between curl requests. save_state is
        // called frequently during streaming operations, so this fills
        // the gaps where curl's progress callback doesn't fire.
        $this->progress->tick_spinner();

        $state = $this->state->to_array();
        if ($this->tuner instanceof AdaptiveTuner) {
            $state["tuning"] = [
                "config" => $this->tuner->get_config(),
                "state" => $this->tuner->get_state(),
            ];
        }
        $state = $this->encode_state_paths($state);

        // Write to temp file first, then atomic rename
        $json = json_encode($state, JSON_PRETTY_PRINT);
        if ($json === false) {
            throw new RuntimeException("Failed to encode state: " . json_last_error_msg());
        }
        $tmp_file = $this->pull_state_file . '.tmp';
        $bytes = file_put_contents($tmp_file, $json);
        if ($bytes === false) {
            throw new RuntimeException("Failed to write state file: $tmp_file (disk full?)");
        }
        if (!rename($tmp_file, $this->pull_state_file)) {
            throw new RuntimeException("Failed to rename state file: $tmp_file -> {$this->pull_state_file}");
        }

        $files_pulled = $this->progress_reporter->get_batch_files_done(); // Completed in this batch
        $has_cursor =
            !empty($state["active_resumable_command"]["remote_cursor"] ?? null) ||
            !empty($state["index"]["cursor"] ?? null) ||
            !empty($state["fetch"]["cursor"] ?? null);
        $cursor_info = $has_cursor ? "cursor=saved" : "cursor=none";

        $this->audit_log(
            sprintf(
                "SAVE CURSOR | completed_this_run=%d | %s",
                $files_pulled,
                $cursor_info,
            ),
            false,
        );

        /**
         * save_state() writes two files for different readers:
         *
         * 1. state.json tells the next PHP process where to resume. Write it
         *    after every completed unit of work so a stopped pull can continue.
         * 2. progress.json tells a polling UI what the pull is doing. The UI
         *    needs a recent update, but it does not need every checkpoint.
         *
         * In a test with 30,000 files, save_state() ran 30,179 times. Each
         * progress.json update wrote about 185 bytes to a temporary file and
         * renamed that file over the old copy. Updating once per checkpoint
         * therefore caused 30,179 writes and 30,179 renames.
         *
         * Limit active progress updates to once per second. Time is the useful
         * limit because the UI cares how old its status is, and the number of
         * checkpoints per second changes with the files being pulled. Write a
         * cleared, partial, or complete state immediately because the command
         * may not save another checkpoint afterward.
         */
        $this->write_progress_file_if_due();
    }

    /** Immediately write the latest screen snapshot, including on shutdown or error. */
    public function write_progress_file(?string $error = null): void
    {
        $this->progress_reporter->update($this->progress_context($error));
        if (!$this->state_directory_released) {
            $this->progress_reporter->write_file(true);
        }
    }

    /**
     * Stop writing to the state directory for the rest of this process.
     *
     * pull calls this once its work is saved, before the development server
     * takes over. Closing the audit log and releasing the process lock lets
     * another command use the state directory while the server runs, and
     * lets Windows delete it. Later state, progress and audit writes are
     * skipped, so an interrupted server cannot overwrite that command's state.
     */
    public function release_state_directory(): void
    {
        $this->write_progress_file();
        $this->state_directory_released = true;
        $this->audit_log_handle = null;
        $this->audit_log_handle_path = null;
        if ($this->process_lock !== null) {
            $this->process_lock->close();
        }
        // Nothing is left to save on Ctrl-C, so let the signal end the process.
        if (function_exists('pcntl_signal')) {
            pcntl_signal(SIGINT, SIG_DFL);
            pcntl_signal(SIGTERM, SIG_DFL);
        }
    }

    /** Writes an active progress snapshot at most once per second. */
    private function write_progress_file_if_due(): void
    {
        $this->progress_reporter->update($this->progress_context());
        $this->progress_reporter->write_file();
    }

    /**
     * @return array {
     *     Command fields shared by screen updates and pull checkpoints.
     *     @type int|null    $step       Pipeline position.
     *     @type int|null    $steps      Pipeline length.
     *     @type string|null $command    Active pull command.
     *     @type string|null $status     Active command's completion state.
     *     @type string|null $phase      Active command's durable stage.
     *     @type string|null $error      Terminal error, when supplied.
     *     @type string|null $error_code Terminal error classification.
     * }
     */
    private function progress_context(?string $error = null): array
    {
        $command = $this->state->active_resumable_command;
        return [
            'step' => $this->pipeline_step,
            'steps' => $this->pipeline_steps,
            'command' => $command->command_name,
            'status' => $error !== null ? 'error' : $command->completion_state,
            'phase' => $command->current_stage,
            'error' => $error,
            'error_code' => $error !== null ? $this->last_error_code : null,
        ];
    }

    /**
     * Handle shutdown signals (SIGINT, SIGTERM).
     * Saves state before exiting.
     */
    public function handle_shutdown(int $signal): void
    {
        // Prevent multiple signal handling
        static $already_shutting_down = false;
        if ($already_shutting_down) {
            // Force kill on second signal
            if (
                function_exists("posix_kill") &&
                function_exists("posix_getpid")
            ) {
                posix_kill(posix_getpid(), SIGKILL);
            }
            die("\nForced exit.\n");
        }
        $already_shutting_down = true;

        $this->shutdown_requested = true;
        $this->progress->clear_progress_line();

        $active_resumable_command =
            $this->get_state()->active_resumable_command;
        $applying_diff_records_would_rewrite_an_open_index =
            $active_resumable_command->command_name === "files-pull"
            && $active_resumable_command->current_stage === "diff";
        if (
            $this->pull_index_journal->is_open()
            && !$applying_diff_records_would_rewrite_an_open_index
        ) {
            try {
                $this->pull_index_journal->apply_pending_records($this->get_state()->remote_path_format());
            } catch (Exception $e) {
                $this->audit_log(
                    "Failed to apply the pull index WAL on shutdown: " .
                        $e->getMessage(),
                    true,
                );
            }
        }

        // Log final progress before exit
        $remote_index_entry_count = $this->remote_index_entry_count();
        $files_pulled = $this->progress_reporter->get_batch_files_done(); // Files completed in this batch
        $current_command =
            $active_resumable_command->command_name ?? "unknown";

        $this->audit_log(
            sprintf(
                "SHUTDOWN REQUESTED | command=%s | remote_index_entries=%d | completed_this_run=%d files",
                $current_command,
                $remote_index_entry_count,
                $files_pulled,
            ),
            true,
        );

        $this->progress->show_lifecycle_line("\nInterrupted - saving state...\n");
        $this->progress->show_lifecycle_line("  Command: {$current_command}\n");
        $this->progress->show_lifecycle_line("  Remote index entries: {$remote_index_entry_count}\n");
        $this->progress->show_lifecycle_line("  Files completed in this run: {$files_pulled}\n");
        $this->output_progress([
            "type" => "interrupt",
            "command" => $current_command,
            "files_indexed" => $remote_index_entry_count,
            "files_completed" => $files_pulled,
            "message" => "Interrupted - saving state...",
        ], true);

        // Save current state (with timeout protection)
        try {
            $this->save_state();
            // The process is about to be killed, so do not leave the final
            // in-progress snapshot behind the one-second throttle.
            $this->write_progress_file();
            $this->progress->show_lifecycle_line("✓ State saved successfully\n");
            $this->output_progress([
                "type" => "state_saved",
                "message" => "State saved successfully",
            ], true);
        } catch (Exception $e) {
            $message = "Warning: Failed to save state: " . $e->getMessage();
            $this->progress->print_line($message . "\n");
            $this->output_progress([
                "type" => "state_save_error",
                "error" => $e->getMessage(),
                "message" => $message,
            ], true);
        }

        $this->progress->show_lifecycle_line("Exiting...\n");

        // CRITICAL: Use SIGKILL for immediate termination
        // Regular exit() hangs because PHP's shutdown sequence tries to
        // close the curl handle gracefully, which blocks waiting for server.
        // curl_close() also hangs when called during an active curl_exec().
        // SIGKILL bypasses all cleanup and terminates at OS level immediately.
        if (function_exists("posix_kill") && function_exists("posix_getpid")) {
            posix_kill(posix_getpid(), SIGKILL);
        }

        // Fallback if posix functions not available
        die();
    }

    /**
     * Output progress as a JSON line.
     * Suppressed when the terminal presentation is active without verbose logs.
     *
     * @param array $data Progress data to output
     * @param bool $force Bypass ordinary JSONL throttling, not compact filtering.
     */
    public function output_progress(array $data, bool $force = false): void
    {
        $context = ($data['command'] ?? null) === 'files-push'
            ? $data + ['step' => $this->pipeline_step, 'steps' => $this->pipeline_steps]
            : $this->progress_context();
        // Compact filtering must not prevent live snapshot updates.
        $this->progress_reporter->update($context, $data);
        if (!$this->state_directory_released) {
            $this->progress_reporter->write_file();
        }

        if (( $data['status'] ?? null ) === 'error') {
            $this->command_report_details = array_intersect_key($data, array_flip([
                'error', 'error_code', 'failed_stage', 'http_code', 'curl_errno',
                'consecutive_failures_without_progress',
            ]));
        }
        // The non-verbose terminal presentation uses show_progress_line() instead.
        if ($this->uses_terminal_progress() && !$this->verbose_mode) {
            return;
        }
        if ($this->progress_output_mode === 'compact') {
            $type = $data['type'] ?? null;
            $status = $data['status'] ?? null;
            $command = $data['command'] ?? $context['command'];
            $phase = $data['stage'] ?? $context['phase'] ?? $data['phase'] ?? null;
            $stage = [$command, $phase];
            $now = hrtime(true) / 1e9;
            $counters = [
                'items' => $data['progress']['items'] ?? null,
                'bytes' => $data['progress']['bytes'] ?? null,
            ];
            $is_attention = isset($data['error']) || isset($data['error_message'])
                || in_array($type, ['warning', 'error', 'symlink_error', 'symlink_follow_rejected', 'volatile_files', 'interrupt', 'state_saved', 'state_save_error'], true);
            // Request-completion records have a phase and counters, but no
            // command or message. Omit those from compact output.
            $is_result = in_array($status, ['complete', 'partial', 'error', 'aborted', 'failed', 'interrupted', 'restart'], true)
                && ( isset($data['command']) || isset($data['message']) || !isset($data['phase']) );
            if ($is_attention || $is_result) {
                $force = true;
            } elseif ($type === 'lifecycle') {
                if (in_array($data['event'] ?? null, ['starting', 'resuming', 'stage'], true)
                    && $stage === $this->last_compact_stage
                ) {
                    return;
                }
                $force = true;
            } elseif ($status === 'starting' || isset($data['progress'])) {
                if ($stage === $this->last_compact_stage) {
                    // Compare with the last printed counters, not every hidden event.
                    // Repeated labels and per-file/table details are not progress.
                    if (!isset($data['progress']) || $now - $this->last_compact_progress_time < 30
                        || $counters === $this->last_compact_counters
                        || ( $counters['items'] === null && $counters['bytes'] === null )
                    ) {
                        return;
                    }
                    $data = [
                        'heartbeat' => true,
                        'command' => $command,
                        'phase' => $phase,
                        'progress' => $counters + ['current_file' => null, 'current_table' => null],
                    ];
                } else {
                    $data = [
                        'type' => 'lifecycle',
                        'event' => 'stage',
                        'command' => $command,
                        'stage' => $phase,
                        'message' => $status === 'starting' || $type === 'push_progress'
                            ? ( $data['message'] ?? $phase )
                            : "Starting {$command} stage: {$phase}",
                    ];
                }
                $force = true;
            } else {
                return;
            }
            if (!$is_attention && !$is_result) {
                $this->last_compact_stage = $stage;
                $this->last_compact_counters = $counters;
                $this->last_compact_progress_time = $now;
            }
        }

        if (!$this->progress_reporter->output_jsonl($data, $this->progress_fd, $force)) {
            // Broken pipe — save state and exit cleanly.
            $this->save_state();
            $this->write_progress_file();
            exit(0);
        }
    }
}

// ============================================================================
// CLI Entry Point
// ============================================================================

/**
 * Whether $stream is a terminal that shows progress, colors, and prompts.
 *
 * Windows PHP has no posix extension. Its consoles interpret the escape
 * codes the terminal output writes only after a process asks for them, and
 * a console that refuses gets plain JSONL like any other stream.
 *
 * @param resource $stream STDOUT or STDERR.
 */
function reprint_stream_is_terminal($stream): bool
{
    if (function_exists('sapi_windows_vt100_support')) {
        return @sapi_windows_vt100_support($stream, true);
    }
    return function_exists('posix_isatty') && posix_isatty($stream);
}

/**
 * Append the invocation result in JSONL and compact output, never for an inner stage.
 *
 * A missing client means construction or lock acquisition failed. Reports do
 * not rely on shutdown callbacks: a killed process cannot promise a result.
 *
 * @param string            $command   Invoked command.
 * @param int               $exit_code Actual process exit code.
 * @param array             $options { Parsed CLI options.
 *     @type string $progress   Progress output mode; auto detects the progress stream.
 *     @type bool   $abort      Whether this invocation clears saved work.
 *     @type string $sql_output SQL destination; stdout reserves that stream for SQL.
 * }
 * @param ImportClient|null $client    Command client, when construction succeeded.
 * @param Throwable|null    $exception Unhandled command failure, when present.
 * @param array             $details   Report fields for a command that runs without a
 *                                     client, such as keygen; a client supplies its own.
 */
function reprint_write_command_report(
    string $command,
    int $exit_code,
    array $options,
    ?ImportClient $client,
    ?Throwable $exception = null,
    array $details = []
): void {
    // files-list reserves stdout for its single JSON document.
    $stream = $command === 'files-list' || (!in_array($command, ['files-push', 'files-diff'], true)
        && ( $options['sql_output'] ?? ( $client === null ? null : $client->get_state()->sql_output ) ) === 'stdout')
        ? STDERR : STDOUT;
    $progress_output_mode = $options['progress'] ?? 'auto';
    if ($progress_output_mode === 'tty'
        || ( $progress_output_mode === 'auto' && reprint_stream_is_terminal($stream) )
    ) {
        return;
    }
    if ($client !== null) {
        $details = $client->command_report_details;
    }
    $status = $details['status'] ?? ( $exit_code === 0 ? 'complete' : ( $exit_code === 2 ? 'partial' : 'error' ) );
    if ($exit_code === 0 && !empty($options['abort'])) {
        $status = 'aborted';
    }
    $error = null;
    $error_code = null;
    if ($exit_code !== 0 && $exit_code !== 2) {
        $error = $exception === null ? ( $details['error'] ?? null ) : $exception->getMessage();
        $error_code = $details['error_code'] ?? ( $client === null ? null : $client->last_error_code );
    }
    $report = [
        'type' => 'reprint_report',
        'schema_version' => 1,
        'command' => $command,
        'status' => $status,
        'exit_code' => $exit_code,
        'failed_stage' => $details['failed_stage'] ?? null,
        'error' => $error,
        'error_code' => $error_code,
    ] + $details;
    // Error messages may contain arbitrary source bytes. Keep the record valid
    // JSON; path fields in structured details use the protocol's base64 form.
    fwrite($stream, json_encode($report, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES) . "\n");
}

// Returns the importer version string. Inside the phar, reads the baked-in
// VERSION file. In development, falls back to `git describe`.
function get_importer_version(): string {
    // When running from the phar, the VERSION file is baked in at build time.
    $version_file = __DIR__ . '/VERSION';
    if (file_exists($version_file)) {
        return trim(file_get_contents($version_file));
    }

    // Development fallback: derive from git.
    $tag = trim(shell_exec('git describe --exact-match --tags HEAD 2>/dev/null') ?: '');
    if ($tag !== '') {
        return $tag;
    }
    $latest = trim(shell_exec("git tag -l 'v*' --sort=-v:refname 2>/dev/null | head -1") ?: '');
    return ($latest !== '' ? $latest : 'v0.0.0') . '-trunk';
}

// Only run CLI logic if this file is executed directly (not included/required).
// IMPORTER_PHAR_ENTRY is defined by the phar stub and IMPORTER_WRAPPER_ENTRY is
// defined by the repo/package wrapper scripts, so the guard also passes when
// running as `php reprint.phar`, the package bin/reprint-client, or the Composer bin.
if (
    PHP_SAPI === "cli" &&
    isset($argv) &&
    (
        realpath($argv[0] ?? "") === __FILE__ ||
        defined('IMPORTER_PHAR_ENTRY') ||
        defined('IMPORTER_WRAPPER_ENTRY')
    )
) {
    $argument_count = count($argv);

    // Handle --version before anything else.
    if (isset($argv[1]) && in_array($argv[1], ["--version", "-V"])) {
        echo get_importer_version() . "\n";
        exit(0);
    }

    // ================================================================
    // CLI option definitions — single source of truth.
    //
    // The argument parser and help renderer both read from this array.
    // Adding a new option here automatically includes it in --help;
    // removing it here removes it from both parsing and help.
    //
    // Fields:
    //   name           --name without the dashes (required)
    //   type           'value'         --name=VAL
    //                  'flag'          --name (sets a boolean)
    //                  'value-or-next' --name=VAL or --name VAL
    //                  'two-arguments' --name A B (repeatable, takes 2 arguments)
    //   target         Where to store the parsed value:
    //                  'state_dir' | 'filesystem_root' → special local variables
    //                  'key'                   → $options['key']
    //                  'tuning_config.key'     → $options['tuning_config']['key']
    //   help           Description for --help output (null = hidden)
    //   help_section   'required' | 'global' → controls main --help grouping
    //                  null → not shown in main --help
    //   commands       Array of command names for per-command --help display
    //   placeholder    Value placeholder in help, e.g. 'DIR' (value types)
    //   short          Single-char alias, e.g. 'v' for -v (flag types)
    //   aliases        Array of alternative --names (hidden from help)
    //   repeatable     Append each value to target instead of replacing it
    //   cast           'int' | 'float' | 'size' (default: string)
    //   flag_value     What to store for flag types (default: true)
    //   valid_values   Array of allowed values (enforced at parse time)
    //   argument_labels Labels for two-argument type help, e.g. 'FROM TO'
    // ================================================================
    $option_defs = [
        // ── Required options ─────────────────────────────────────
        [
            'name' => 'state-dir',
            'type' => 'value',
            'target' => 'state_dir',
            'placeholder' => 'DIR',
            'help' => 'Directory for pull state files and SQL dumps',
            'help_section' => 'required',
            'commands' => [],
        ],
        [
            'name' => 'fs-root',
            'type' => 'value',
            'target' => 'filesystem_root',
            'placeholder' => 'DIR',
            'help' => 'Local directory read from or written to for site files',
            'help_section' => 'required',
            'commands' => ['apply-runtime', 'recover', 'post-process'],
            'aliases' => ['docroot'],
        ],

        [
            'name' => 'tasks',
            'type' => 'value',
            'target' => 'tasks',
            'placeholder' => 'TASKS',
            'help' => 'Comma-separated task names, or all (default: all)',
            'commands' => ['post-process'],
        ],

        // ── Global options ───────────────────────────────────────
        [
            'name' => 'secret',
            'type' => 'value',
            'target' => 'secret',
            'placeholder' => 'TOKEN',
            'help' => 'HMAC connection token for export API authentication',
            'help_section' => 'global',
            'commands' => ['pull', 'pull-files', 'pull-db', 'files-pull', 'files-push', 'files-index', 'db-push', 'db-pull', 'db-index', 'preflight', 'preflight-assert'],
        ],
        [
            'name' => 'insecure',
            'type' => 'flag',
            'target' => 'insecure',
            'help' => 'Allow HTTP and skip HTTPS certificate checks (also REPRINT_INSECURE_TLS=1); an attacker on the connection can read or modify transferred content',
            'help_section' => 'global',
            'commands' => array_merge(ImportClient::COMMANDS, ['post-process']),
        ],
        [
            'name' => 'private-key-path',
            'type' => 'value',
            'target' => 'private_key_path',
            'placeholder' => 'PATH',
            'help' => 'RSA private key file for export API authentication; overrides the key stored in the state directory',
            'help_section' => 'global',
            'commands' => ['pull', 'pull-files', 'pull-db', 'files-pull', 'files-push', 'files-index', 'db-push', 'db-pull', 'db-index', 'preflight', 'preflight-assert'],
        ],
        [
            'name' => 'out',
            'type' => 'value',
            'target' => 'out',
            'placeholder' => 'PATH',
            'help' => 'Write the private key here instead of the state directory; later commands then need --private-key-path=PATH',
            'commands' => ['keygen'],
        ],
        [
            'name' => 'force',
            'type' => 'flag',
            'target' => 'force',
            'help' => 'Replace an existing key file',
            'commands' => ['keygen'],
        ],
        [
            'name' => 'allow-unsafe-http',
            'type' => 'flag',
            'target' => 'allow_http',
            'aliases' => ['force-http'],
            'help' => null,
            'commands' => array_merge(ImportClient::COMMANDS, ['post-process']),
        ],
        [
            'name' => 'progress',
            'type' => 'value',
            'target' => 'progress',
            'placeholder' => 'MODE',
            'help' => 'Progress output: auto, tty, jsonl, or compact (default: auto). Compact keeps stage changes, 30-second counter updates, results, warnings, and errors. JSONL and compact append a final command report.',
            'help_section' => 'global',
            'commands' => ImportClient::COMMANDS,
            'valid_values' => ImportClient::PROGRESS_OUTPUT_MODES,
        ],
        [
            'name' => 'abort',
            'type' => 'flag',
            'target' => 'abort',
            'help' => 'Abort current sync (preserves downloads). For files-push, clear only local sender state and plan. For db-push, discard staged tables without changing live tables',
            'help_section' => 'global',
            'commands' => ['pull', 'pull-files', 'pull-db', 'files-pull', 'files-push', 'files-index', 'db-push', 'db-pull', 'db-index', 'db-apply', 'db-rewrite-urls'],
        ],
        [
            'name' => 'verbose',
            'type' => 'flag',
            'target' => 'verbose',
            'short' => 'v',
            'help' => 'Show detailed request/response logs',
            'help_section' => 'global',
            'commands' => ['pull', 'pull-files', 'pull-db', 'files-pull', 'files-push', 'files-index', 'db-push', 'db-pull', 'db-index', 'db-apply', 'db-rewrite-urls', 'flat-docroot', 'merge-wp-content', 'apply-runtime'],
        ],
        [
            'name' => 'exclude-host-plugins',
            'type' => 'flag',
            'target' => 'include_host_plugins',
            'flag_value' => false,
            'help' => 'Skip host platform plugins during pull and deactivate them during db-apply (saved in state). For apply-runtime only: remove local copies (the default), without changing the saved pull choice',
            'help_section' => 'global',
            'commands' => ['pull', 'pull-files', 'pull-db', 'files-pull', 'db-apply', 'apply-runtime'],
        ],
        [
            'name' => 'include-host-plugins',
            'type' => 'flag',
            'target' => 'include_host_plugins',
            'help' => 'Keep host platform plugins during pull and db-apply (default for new state; saved in state). For apply-runtime only: skip local cleanup without changing the saved pull choice',
            'help_section' => 'global',
            'commands' => ['pull', 'pull-files', 'pull-db', 'files-pull', 'db-apply', 'apply-runtime'],
        ],
        [
            'name' => 'no-follow-symlinks',
            'type' => 'flag',
            'target' => 'follow_symlinks',
            'flag_value' => false,
            'help' => 'Do not follow symlinks pointing outside root directories',
            'help_section' => 'global',
            'commands' => ['pull', 'pull-files', 'files-pull'],
        ],
        [
            'name' => 'follow-symlinks',
            'type' => 'flag',
            'target' => 'follow_symlinks',
            'flag_value' => true,
            'help' => null,
            'commands' => [],
        ],
        [
            'name' => 'follow-symlinks',
            'type' => 'value',
            'target' => 'local_followed_symlinks_root',
            'placeholder' => 'DIR',
            'help' => 'Follow symlinks, consolidating escaping (out-of-scope) targets into DIR ' .
                '(a :fs-root: path or an absolute path within --fs-root), nested by source path. ' .
                'Bare --follow-symlinks is equivalent to --follow-symlinks=:fs-root:.',
            'commands' => ['pull', 'pull-files', 'files-pull'],
        ],
        [
            'name' => 'mode',
            'type' => 'value',
            'target' => 'files_pull_mode',
            'placeholder' => 'MODE',
            'valid_values' => ['catch-up', 'mirror'],
            'help' => 'File pull mode (catch-up|mirror)',
            'help_section' => 'global',
            'commands' => ['pull', 'pull-files', 'files-pull'],
        ],
        [
            'name' => 'on-fs-root-nonempty',
            'type' => 'value',
            'target' => 'fs_root_nonempty_behavior',
            'placeholder' => 'MODE',
            'help' => 'What to do when filesystem root is non-empty (error|preserve-local)',
            'help_section' => 'global',
            'commands' => ['pull', 'pull-files', 'files-pull'],
            'aliases' => ['on-docroot-nonempty'],
        ],
        [
            'name' => 'adaptive',
            'type' => 'flag',
            'target' => 'tuning_config.enabled',
            'flag_value' => true,
            'help' => 'Enable adaptive request tuning (default: on)',
            'help_section' => 'global',
            'commands' => [],
        ],
        [
            'name' => 'no-adaptive',
            'type' => 'flag',
            'target' => 'tuning_config.enabled',
            'flag_value' => false,
            'help' => null,
            'commands' => [],
        ],
        [
            'name' => 'step',
            'type' => 'value',
            'target' => 'pipeline_step',
            'placeholder' => 'N',
            'cast' => 'int',
            'help' => 'Current pipeline step (1-indexed, for progress file)',
            'help_section' => 'global',
            'commands' => [],
        ],
        [
            'name' => 'steps',
            'type' => 'value',
            'target' => 'pipeline_steps',
            'placeholder' => 'N',
            'cast' => 'int',
            'help' => 'Total pipeline steps (for progress file)',
            'help_section' => 'global',
            'commands' => [],
        ],

        // ── files-pull options ───────────────────────────────────
        [
            'name' => 'filter',
            'type' => 'value',
            'target' => 'filter',
            'placeholder' => 'MODE',
            'valid_values' => ['none', 'essential-files', 'skipped-earlier'],
            'help' => null,
            'commands' => ['pull', 'pull-files', 'files-pull'],
        ],
        [
            'name' => 'extra-directory',
            'type' => 'value',
            'target' => 'extra_directory',
            'placeholder' => 'DIR',
            'help' => 'Additional remote directory to include in the export',
            'commands' => ['pull-files', 'files-pull', 'files-index'],
        ],

        [
            'name' => 'source-dsn',
            'type' => 'value',
            'target' => 'source_dsn',
            'help' => 'Local mysql: or mysql-on-sqlite: DSN (otherwise uses the recorded db-apply target)',
            'commands' => ['db-push'],
        ],
        [
            'name' => 'source-user',
            'type' => 'value',
            'target' => 'source_user',
            'help' => 'Local MySQL username',
            'commands' => ['db-push'],
        ],
        [
            'name' => 'source-pass',
            'type' => 'value',
            'target' => 'source_pass',
            'help' => 'Local MySQL password',
            'commands' => ['db-push'],
        ],
        [
            'name' => 'table-prefix',
            'type' => 'value',
            'target' => 'table_prefix',
            'help' => 'Identical local and hosted table prefix (default wp_)',
            'commands' => ['db-push'],
        ],
        [
            'name' => 'include-table',
            'type' => 'value-or-next',
            'target' => 'include_table',
            'placeholder' => 'TABLE',
            'repeatable' => true,
            'help' => 'Also overwrite this exact table outside the WordPress prefix; repeat for several',
            'commands' => ['db-push'],
        ],
        [
            'name' => 'commit',
            'type' => 'value',
            'target' => 'commit',
            'help' => 'Overwrite production using the staged review token; deletes production-only site rows and tables',
            'commands' => ['db-push'],
        ],
        [
            'name' => 'writers-stopped',
            'type' => 'flag',
            'target' => 'writers_stopped',
            'help' => 'Confirm all web requests, cron, queues, and other database writers have been stopped and drained',
            'commands' => ['db-push'],
        ],
        [
            'name' => 'cleanup',
            'type' => 'flag',
            'target' => 'cleanup',
            'help' => 'Delete retained old tables after inspection and cache clearing',
            'commands' => ['db-push'],
        ],
        // ── db-pull options ──────────────────────────────────────
        [
            'name' => 'max-allowed-packet',
            'type' => 'value',
            'target' => 'max_allowed_packet',
            'placeholder' => 'SIZE',
            'cast' => 'size',
            'help' => 'Target max_allowed_packet override (e.g. 16M, 64M)',
            'commands' => ['pull-db', 'db-pull'],
        ],
        [
            'name' => 'sql-output',
            'type' => 'value',
            'target' => 'sql_output',
            'placeholder' => 'MODE',
            'help' => 'Output mode: file (default), stdout, mysql',
            'commands' => ['db-pull'],
        ],
        [
            'name' => 'mysql-host',
            'type' => 'value',
            'target' => 'mysql_host',
            'placeholder' => 'HOST',
            'help' => 'MySQL host (default: 127.0.0.1, for --sql-output=mysql)',
            'commands' => ['db-pull'],
        ],
        [
            'name' => 'mysql-port',
            'type' => 'value',
            'target' => 'mysql_port',
            'placeholder' => 'PORT',
            'help' => 'MySQL port (default: 3306, for --sql-output=mysql)',
            'commands' => ['db-pull'],
        ],
        [
            'name' => 'mysql-user',
            'type' => 'value',
            'target' => 'mysql_user',
            'placeholder' => 'USER',
            'help' => 'MySQL user (default: root, for --sql-output=mysql)',
            'commands' => ['db-pull'],
        ],
        [
            'name' => 'mysql-password',
            'type' => 'value',
            'target' => 'mysql_password',
            'placeholder' => 'PASS',
            'help' => 'MySQL password (or set MYSQL_PASSWORD env)',
            'commands' => ['db-pull'],
        ],
        [
            'name' => 'mysql-database',
            'type' => 'value',
            'target' => 'mysql_database',
            'placeholder' => 'DB',
            'help' => 'MySQL database (required for --sql-output=mysql)',
            'commands' => ['db-pull'],
        ],

        // ── db-apply options ─────────────────────────────────────
        [
            'name' => 'target-engine',
            'type' => 'value',
            'target' => 'target_engine',
            'placeholder' => 'ENGINE',
            'help' => 'Target database engine: mysql or sqlite',
            'commands' => ['pull', 'pull-db', 'db-apply', 'db-rewrite-urls', 'apply-runtime'],
        ],
        [
            'name' => 'target-host',
            'type' => 'value',
            'target' => 'target_host',
            'placeholder' => 'HOST',
            'help' => 'Target MySQL host (default: 127.0.0.1)',
            'commands' => ['pull', 'pull-db', 'db-apply', 'db-rewrite-urls', 'apply-runtime'],
        ],
        [
            'name' => 'target-port',
            'type' => 'value',
            'target' => 'target_port',
            'placeholder' => 'PORT',
            'cast' => 'int',
            'help' => 'Target MySQL port (default: 3306)',
            'commands' => ['pull', 'pull-db', 'db-apply', 'db-rewrite-urls', 'apply-runtime'],
        ],
        [
            'name' => 'target-user',
            'type' => 'value',
            'target' => 'target_user',
            'placeholder' => 'USER',
            'help' => 'Target MySQL user (required for mysql)',
            'commands' => ['pull', 'pull-db', 'db-apply', 'db-rewrite-urls', 'apply-runtime'],
        ],
        [
            'name' => 'target-pass',
            'type' => 'value',
            'target' => 'target_pass',
            'placeholder' => 'PASS',
            'help' => 'Target MySQL password',
            'commands' => ['pull', 'pull-db', 'db-apply', 'db-rewrite-urls', 'apply-runtime'],
        ],
        [
            'name' => 'target-db',
            'type' => 'value',
            'target' => 'target_db',
            'placeholder' => 'NAME',
            'help' => 'Target DB name (required for mysql, optional for sqlite)',
            'commands' => ['pull', 'pull-db', 'db-apply', 'db-rewrite-urls', 'apply-runtime'],
        ],
        [
            'name' => 'target-sqlite-path',
            'type' => 'value',
            'target' => 'target_sqlite_path',
            'placeholder' => 'PATH',
            'help' => 'Target SQLite database file (default: <wp-content>/database/.ht.sqlite)',
            'commands' => ['pull', 'pull-db', 'db-apply', 'db-rewrite-urls', 'apply-runtime'],
        ],
        [
            'name' => 'rewrite-url',
            'type' => 'two-arguments',
            'target' => 'rewrite_url',
            'argument_labels' => 'FROM TO',
            'help' => 'Rewrite FROM to TO (repeatable)',
            'commands' => ['pull', 'pull-files', 'files-pull', 'pull-db', 'db-apply', 'db-rewrite-urls', 'db-push'],
        ],
        [
            'name' => 'site-admin',
            'type' => 'value-or-next',
            'target' => 'site_admin',
            'placeholder' => 'LOGIN',
            'help' => 'Optionally grant an imported user administrator access on the new single site',
            'commands' => ['pull', 'pull-db', 'db-apply'],
        ],
        [
            'name' => 'new-site-url',
            'type' => 'value-or-next',
            'target' => 'new_site_url',
            'placeholder' => 'URL',
            'help' => 'New site URL (auto-creates --rewrite-url from export URL origin)',
            'commands' => ['pull', 'pull-files', 'files-pull', 'pull-db', 'db-apply', 'db-rewrite-urls'],
        ],
        [
            'name' => 'remap',
            'type' => 'two-arguments',
            'target' => 'remap',
            'argument_labels' => 'SOURCE TARGET',
            'help' => 'Place SOURCE (a :token: like :wp-uploads: or an absolute path) at TARGET ' .
                '(a :fs-root: path or an absolute path within --fs-root); repeatable. merge-wp-content needs ' .
                'the same rules as the files-pull it merges into',
            'commands' => ['pull-files', 'files-pull', 'merge-wp-content'],
        ],
        [
            'name' => 'path',
            'type' => 'value-or-next',
            'target' => 'path',
            'placeholder' => 'PATH',
            'help' => 'Remote directory token or absolute source path; defaults to :wp-content:',
            'commands' => ['files-list'],
        ],
        [
            'name' => 'include',
            'type' => 'value-or-next',
            'target' => 'include',
            'placeholder' => 'SOURCE',
            'repeatable' => true,
            'help' => 'Restrict the file pull to SOURCE (a :token: like :wp-content: or :wp-uploads:, or an absolute ' .
                'path to a directory or a single file); repeat for several. :wp-core: selects only the WordPress ' .
                'core the site runs. Default pulls everything',
            'commands' => ['pull-files', 'files-pull'],
            'aliases' => ['only'],
        ],
        [
            'name' => 'exclude',
            'type' => 'value-or-next',
            'target' => 'exclude',
            'placeholder' => 'SOURCE',
            'repeatable' => true,
            'help' => 'Omit SOURCE (a :token: like :wp-content: or :wp-uploads:, or an absolute path) from the file pull; ' .
                'repeat for several. :wp-core: omits the WordPress core the site runs',
            'commands' => ['pull-files', 'files-pull'],
        ],

        // ── flat-docroot options ────────────────────────────────
        [
            'name' => 'flatten-to',
            'type' => 'value',
            'target' => 'flatten_to',
            'placeholder' => 'PATH',
            'help' => 'Target directory for the flattened layout',
            'commands' => ['pull', 'flat-docroot'],
        ],
        [
            'name' => 'force',
            'type' => 'flag',
            'target' => 'force',
            'help' => 'Remove conflicting non-symlink files and replace with symlinks',
            'commands' => ['pull', 'flat-docroot'],
        ],
        [
            'name' => 'core-files',
            'type' => 'value',
            'target' => 'core_files',
            'placeholder' => 'MODE',
            'help' => 'How to place WordPress core in the flattened layout (link|copy|use-existing, default link)',
            'valid_values' => ['link', 'copy', 'use-existing'],
            'commands' => ['pull', 'flat-docroot'],
        ],

        // ── merge-wp-content options ─────────────────────────────
        [
            'name' => 'from',
            'type' => 'value',
            'target' => 'from',
            'placeholder' => 'DIR',
            'help' => 'Local wp-content directory to merge into the pulled one',
            'commands' => ['merge-wp-content'],
        ],

        // ── apply-runtime options ────────────────────────────────
        [
            'name' => 'runtime',
            'type' => 'value',
            'target' => 'runtime',
            'placeholder' => 'RUNTIME',
            'valid_values' => VALID_TARGET_RUNTIMES,
            'help' => 'Target server runtime: php-builtin, playground-cli, nginx-fpm, or none',
            'commands' => ['pull', 'apply-runtime'],
        ],
        [
            'name' => 'start-runtime',
            'type' => 'value',
            'target' => 'start_runtime',
            'placeholder' => 'RUNTIME',
            'valid_values' => VALID_TARGET_RUNTIMES,
            'help' => 'Runtime to launch after pull (php-builtin|playground-cli|nginx-fpm|none)',
            'commands' => ['pull'],
        ],
        [
            'name' => 'output-dir',
            'type' => 'value',
            'target' => 'output_dir',
            'placeholder' => 'DIR',
            'help' => 'Directory for generated runtime files',
            'commands' => ['pull', 'apply-runtime'],
        ],
        [
            'name' => 'flat-document-root',
            'type' => 'value',
            'target' => 'flat_document_root',
            'placeholder' => 'DIR',
            'help' => 'Flattened layout directory (used as-is)',
            'commands' => ['apply-runtime'],
            'aliases' => ['flattened-docroot'],
        ],
        [
            'name' => 'host',
            'type' => 'value',
            'target' => 'host',
            'placeholder' => 'HOST',
            'help' => 'Listen address (default: from rewrite URL, or localhost)',
            'commands' => ['apply-runtime'],
        ],
        [
            'name' => 'port',
            'type' => 'value',
            'target' => 'port',
            'placeholder' => 'PORT',
            'cast' => 'int',
            'help' => 'Listen port (default: from rewrite URL, or 8881)',
            'commands' => ['apply-runtime'],
        ],

        // ── Tuning options (accepted but hidden from help) ───────
        ['name' => 'duty', 'type' => 'value', 'target' => 'tuning_config.duty', 'cast' => 'float', 'help' => null, 'commands' => []],
        ['name' => 'duty-min', 'type' => 'value', 'target' => 'tuning_config.duty_min', 'cast' => 'float', 'help' => null, 'commands' => []],
        ['name' => 'duty-max', 'type' => 'value', 'target' => 'tuning_config.duty_max', 'cast' => 'float', 'help' => null, 'commands' => []],
        ['name' => 'throughput-alpha', 'type' => 'value', 'target' => 'tuning_config.throughput_ema_alpha', 'cast' => 'float', 'help' => null, 'commands' => []],
        ['name' => 'aimd-drop-ratio', 'type' => 'value', 'target' => 'tuning_config.aimd_drop_ratio', 'cast' => 'float', 'help' => null, 'commands' => []],
        ['name' => 'aimd-decrease-factor', 'type' => 'value', 'target' => 'tuning_config.aimd_decrease_factor', 'cast' => 'float', 'help' => null, 'commands' => []],
        ['name' => 'error-decrease-factor', 'type' => 'value', 'target' => 'tuning_config.error_decrease_factor', 'cast' => 'float', 'help' => null, 'commands' => []],
        ['name' => 'aimd-increase-file', 'type' => 'value', 'target' => 'tuning_config.aimd_increase_file_bytes', 'cast' => 'int', 'help' => null, 'commands' => []],
        ['name' => 'aimd-increase-index', 'type' => 'value', 'target' => 'tuning_config.aimd_increase_index_entries', 'cast' => 'int', 'help' => null, 'commands' => []],
        ['name' => 'aimd-increase-sql', 'type' => 'value', 'target' => 'tuning_config.aimd_increase_sql_fragments', 'cast' => 'int', 'help' => null, 'commands' => []],
        ['name' => 'error-backoff', 'type' => 'value', 'target' => 'tuning_config.error_backoff_requests', 'cast' => 'int', 'help' => null, 'commands' => []],
        ['name' => 'max-exec', 'type' => 'value', 'target' => 'tuning_config.max_execution_time', 'cast' => 'int', 'help' => null, 'commands' => []],
        ['name' => 'memory-threshold', 'type' => 'value', 'target' => 'tuning_config.memory_threshold', 'cast' => 'float', 'help' => null, 'commands' => []],
        ['name' => 'file-chunk-start', 'type' => 'value', 'target' => 'tuning_config.file_chunk_start', 'cast' => 'int', 'help' => null, 'commands' => []],
        ['name' => 'file-chunk-min', 'type' => 'value', 'target' => 'tuning_config.file_chunk_min', 'cast' => 'int', 'help' => null, 'commands' => []],
        ['name' => 'file-chunk-max', 'type' => 'value', 'target' => 'tuning_config.file_chunk_max', 'cast' => 'int', 'help' => null, 'commands' => []],
        ['name' => 'index-batch-start', 'type' => 'value', 'target' => 'tuning_config.index_batch_start', 'cast' => 'int', 'help' => null, 'commands' => []],
        ['name' => 'index-batch-min', 'type' => 'value', 'target' => 'tuning_config.index_batch_min', 'cast' => 'int', 'help' => null, 'commands' => []],
        ['name' => 'index-batch-max', 'type' => 'value', 'target' => 'tuning_config.index_batch_max', 'cast' => 'int', 'help' => null, 'commands' => []],
        ['name' => 'sql-fragments-start', 'type' => 'value', 'target' => 'tuning_config.sql_fragments_start', 'cast' => 'int', 'help' => null, 'commands' => []],
        ['name' => 'sql-fragments-min', 'type' => 'value', 'target' => 'tuning_config.sql_fragments_min', 'cast' => 'int', 'help' => null, 'commands' => []],
        ['name' => 'sql-fragments-max', 'type' => 'value', 'target' => 'tuning_config.sql_fragments_max', 'cast' => 'int', 'help' => null, 'commands' => []],
        ['name' => 'db-unbuffered', 'type' => 'flag', 'target' => 'tuning_config.db_unbuffered', 'help' => null, 'commands' => []],
        ['name' => 'db-query-time-limit', 'type' => 'value', 'target' => 'tuning_config.db_query_time_limit', 'cast' => 'int', 'help' => null, 'commands' => []],
    ];

    // ── CLI helper functions ─────────────────────────────────

    /**
     * Parse CLI options using the declarative option definitions.
     *
     * @return array {
     *     Parsed CLI option tuple.
     *
     *     @type string|null $0 State directory path.
     *     @type string|null $1 Filesystem root path.
     *     @type array       $2 Parsed options.
     * }
     * @phpstan-return array{0: ?string, 1: ?string, 2: array}
     */
    function _cli_parse_options(array $argv, int $argc, int $start, array $option_defs): array
    {
        $state_dir = null;
        $filesystem_root = null;
        $options = [
            "abort" => false,
            "insecure" => '1' === getenv('REPRINT_INSECURE_TLS'),
            "verbose" => false,
            "secret" => null,
            "tuning_config" => [],
        ];

        for ($i = $start; $i < $argc; $i++) {
            $arg = $argv[$i];
            $matched = false;
            $def = [];

            foreach ($option_defs as $def) {
                $names = [$def['name']];
                if (isset($def['aliases'])) {
                    $names = array_merge($names, $def['aliases']);
                }

                foreach ($names as $cli_name) {
                    switch ($def['type']) {
                        case 'value':
                            $prefix = "--{$cli_name}=";
                            if (strpos($arg, $prefix) === 0) {
                                $raw = substr($arg, strlen($prefix));
                                $value = _cli_cast($raw, $def['cast'] ?? null);
                                if (isset($def['valid_values']) && !in_array($value, $def['valid_values'], true)) {
                                    fwrite(STDERR, "Invalid --{$def['name']} value: {$raw}. Valid values: " . implode(", ", $def['valid_values']) . "\n");
                                    exit(1);
                                }
                                _cli_store($def, $value, $state_dir, $filesystem_root, $options);
                                $matched = true;
                                break 3;
                            }
                            break;

                        case 'flag':
                            if ($arg === "--{$cli_name}" || (isset($def['short']) && $arg === "-{$def['short']}")) {
                                if (
                                    $def['target'] === 'include_host_plugins'
                                    && array_key_exists('include_host_plugins', $options)
                                    && $options['include_host_plugins'] !== ( $def['flag_value'] ?? true )
                                ) {
                                    fwrite(STDERR, "--include-host-plugins and --exclude-host-plugins cannot be combined.\n");
                                    exit(1);
                                }
                                _cli_store($def, $def['flag_value'] ?? true, $state_dir, $filesystem_root, $options);
                                $matched = true;
                                break 3;
                            }
                            break;

                        case 'value-or-next':
                            $prefix = "--{$cli_name}=";
                            if (strpos($arg, $prefix) === 0) {
                                $raw = substr($arg, strlen($prefix));
                                _cli_store($def, $raw, $state_dir, $filesystem_root, $options);
                                $matched = true;
                                break 3;
                            }
                            if ($arg === "--{$cli_name}") {
                                if (!isset($argv[$i + 1])) {
                                    fwrite(STDERR, "--{$def['name']} requires one argument: " . ($def['placeholder'] ?? 'VALUE') . "\n");
                                    exit(1);
                                }
                                _cli_store($def, $argv[$i + 1], $state_dir, $filesystem_root, $options);
                                $i += 1;
                                $matched = true;
                                break 3;
                            }
                            break;

                        case 'two-arguments':
                            if ($arg === "--{$cli_name}") {
                                if (!isset($argv[$i + 1]) || !isset($argv[$i + 2])) {
                                    fwrite(STDERR, "--{$def['name']} requires two arguments: " . ($def['argument_labels'] ?? 'ARG1 ARG2') . "\n");
                                    exit(1);
                                }
                                $target = $def['target'];
                                if (!isset($options[$target])) {
                                    $options[$target] = [];
                                }
                                $options[$target][] = [$argv[$i + 1], $argv[$i + 2]];
                                $i += 2;
                                $matched = true;
                                break 3;
                            }
                            break;
                    }
                }
            }

            // Full overwrite must never silently ignore pull selections. Use
            // the same command declarations as help, not a second option list.
            if ($matched && ( $argv[1] ?? null ) === 'db-push'
                && $def['name'] !== 'state-dir'
                && !in_array('db-push', $def['commands'] ?? [], true)) {
                fwrite(STDERR, "Error: db-push does not accept --{$def['name']}. Full overwrite includes every site table.\n");
                exit(1);
            }
            if (!$matched) {
                fwrite(STDERR, "Unknown option: {$arg}\n");
                exit(1);
            }
        }

        if ($options['insecure']) {
            $options['allow_http'] = true;
        }

        return [$state_dir, $filesystem_root, $options];
    }

    /** @internal */
    function _cli_cast(string $raw, ?string $cast)
    {
        switch ($cast) {
            case 'int':   return (int) $raw;
            case 'float': return (float) $raw;
            case 'size':  return Utils::parse_size($raw);
            default:      return $raw;
        }
    }

    /** @internal */
    function _cli_store(array $def, $value, ?string &$state_dir, ?string &$filesystem_root, array &$options): void
    {
        $target = $def['target'];
        if ($target === 'state_dir') { $state_dir = $value; return; }
        if ($target === 'filesystem_root')      { $filesystem_root = $value; return; }
        if (strpos($target, 'tuning_config.') === 0) {
            $options['tuning_config'][substr($target, strlen('tuning_config.'))] = $value;
            return;
        }
        if (!empty($def['repeatable'])) {
            if (!isset($options[$target])) {
                $options[$target] = [];
            }
            $options[$target][] = $value;
            return;
        }
        $options[$target] = $value;
    }

    /**
     * Render the main --help output.
     */
    function _cli_render_main_help(array $option_defs, array $command_info): void
    {
        $is_tty = reprint_stream_is_terminal(STDOUT);
        $re = $is_tty ? "\033[35m" : "";              // magenta (Re)
        $pr = $is_tty ? "\033[38;5;63m" : "";         // WP Blueberry ~#3858E9 (Print)
        $r  = $is_tty ? "\033[0m" : "";
        echo "{$re} ___         {$pr}___         _          _   {$r}\n";
        echo "{$re}| _ \\  ___  {$pr}| _ \\  _ _  (_)  _ _   | |_ {$r}\n";
        echo "{$re}|   / / -_) {$pr}|  _/ | '_| | | | ' \\  |  _|{$r}\n";
        echo "{$re}|_|_\\ \\___| {$pr}|_|   |_|   |_| |_||_|  \\__|{$r}\n";
        echo "\n";
        echo "Mirror any WordPress site over HTTP.\n";
        echo "Version " . get_importer_version() . "\n";
        echo "\n";
        echo "Usage: reprint <command> <remote-reprint-api-url> [options]\n";
        echo "\n";

        $high = array_filter($command_info, fn($i) => ($i['level'] ?? 'low') === 'high');
        $low = array_filter($command_info, fn($i) => ($i['level'] ?? 'low') === 'low');
        $max_len = max(array_map('strlen', array_keys($command_info)));

        echo "Commands:\n";
        foreach ($high as $name => $info) {
            echo "  " . str_pad($name, $max_len + 2) . $info["short"] . "\n";
        }
        echo "\n";
        echo "Low-level commands:\n";
        foreach ($low as $name => $info) {
            echo "  " . str_pad($name, $max_len + 2) . $info["short"] . "\n";
        }
        echo "\n";
        echo "Run 'reprint <command> --help' for command-specific help.\n";
        echo "\n";

        $required = array_filter($option_defs, fn($d) => ($d['help_section'] ?? null) === 'required');
        if ($required) {
            echo "Required options:\n";
            _cli_render_option_list($required);
            echo "\n";
        }

        echo "Shared options (see command help for availability):\n";
        $global = array_filter($option_defs, fn($d) => ($d['help_section'] ?? null) === 'global');
        // --version/-V is handled before option parsing, so inject it manually.
        _cli_render_option_list($global, ['--version, -V' => 'Print version and exit']);
        echo "\n";

        echo "Exit codes:\n";
        echo "  0  Command completed successfully\n";
        echo "  2  Partial progress — run the same command again to continue\n";
        echo "  3  Temporary transfer failure — retry the same command later\n";
        echo "  4  pull generated a key and stopped so it can be enrolled\n";
        echo "  1  Error\n";
        echo "\n";
        echo "Resumable commands keep their command-specific work under --state-dir.\n";
        echo "Run command-specific help for continuation and cancellation behavior.\n";
    }

    /**
     * Render per-command --help output.
     *
     * The "Options:" section is auto-generated from $option_defs so that
     * every declared option automatically appears in the right command's
     * help.  The hand-written $command_info provides the prose description
     * and any extra sections (examples, output-file lists, etc.).
     */
    function _cli_render_command_help(string $command, array $option_defs, array $command_info): void
    {
        if (!isset($command_info[$command])) {
            fwrite(STDERR, "Unknown command: {$command}\n");
            return;
        }

        $info = $command_info[$command];
        $usage = $info["usage"] ?? "reprint {$command} <remote-reprint-api-url> --state-dir=DIR --fs-root=DIR [options]";
        echo "Usage: {$usage}\n";
        echo "\n";
        echo $info["description"];

        // Collect options tagged for this command. Required options are also
        // shown when the command usage names them, so command-specific help
        // matches what the CLI requires without duplicating every command name
        // in the option definition.
        $cmd_options = array_filter($option_defs, function ($d) use ($command, $usage) {
            if (($d['help'] ?? null) === null) {
                return false;
            }
            if (isset($d['commands']) && in_array($command, $d['commands'], true)) {
                return true;
            }
            return
                ($d['help_section'] ?? null) === 'required' &&
                strpos($usage, "--{$d['name']}") !== false;
        });

        // Show command-specific options first, then global ones.
        if ($cmd_options) {
            usort($cmd_options, function ($a, $b) {
                $a_global = in_array($a['help_section'] ?? null, ['required', 'global'], true) ? 1 : 0;
                $b_global = in_array($b['help_section'] ?? null, ['required', 'global'], true) ? 1 : 0;
                return $a_global - $b_global;
            });
            echo "\n";
            echo "Options:\n";
            _cli_render_option_list($cmd_options);
        }

        if (!empty($info["extra"])) {
            echo "\n";
            echo $info["extra"];
        }
        echo "\n";
    }

    /**
     * Render the install-server guide.
     *
     * Shows the download URL for the Reprint Server plugin matching this
     * version of reprint, and step-by-step installation instructions.
     */
    function _cli_render_install_server(): void
    {
        $version = get_importer_version();
        $is_dev = Utils::str_contains($version, '-trunk') || $version === 'v0.0.0';
        $is_tty = reprint_stream_is_terminal(STDOUT);
        $bold  = $is_tty ? "\033[1m" : "";
        $dim   = $is_tty ? "\033[2m" : "";
        $cyan  = $is_tty ? "\033[36m" : "";
        $reset = $is_tty ? "\033[0m" : "";

        $repo = "WordPress/reprint";
        $zip_url = "https://github.com/{$repo}/releases/download/{$version}/reprint-exporter-wp.zip";

        echo "{$bold}Install the Reprint Server Plugin{$reset}\n";
        echo "\n";
        echo "The Reprint Server plugin must be installed on the WordPress site you\n";
        echo "want to mirror. It exposes the HTTP API that reprint connects to.\n";
        echo "\n";

        echo "{$bold}Step 1: Download the plugin{$reset}\n";
        echo "\n";
        if ($is_dev) {
            echo "  You are running an unreleased development build ({$version}).\n";
            echo "  Install the Reprint Server plugin from the same branch:\n";
            echo "\n";
            echo "  {$dim}composer build:server-plugin{$reset}\n";
            echo "\n";
            echo "  Then upload reprint-exporter-wp.zip through wp-admin,\n";
            echo "  (the legacy filename is retained so existing plugin installs upgrade),\n";
            echo "  or symlink reprint-server-wp/ into wp-content/plugins/.\n";
        } else {
            echo "  {$cyan}{$zip_url}{$reset}\n";
        }

        echo "\n";
        echo "{$bold}Step 2: Install on your WordPress site{$reset}\n";
        echo "\n";
        echo "  1. Log in to wp-admin\n";
        echo "  2. Go to Plugins → Add New Plugin → Upload Plugin\n";
        echo "  3. Upload reprint-exporter-wp.zip and activate Reprint Server\n";
        echo "\n";
        echo "{$bold}Step 3: Enroll a key{$reset}\n";
        echo "\n";
        echo "  1. Run reprint against the site; with no credential it generates a key,\n";
        echo "     prints the public half, and stops with exit code 4:\n";
        echo "\n";
        echo "     {$dim}php reprint.phar pull https://your-site.com \\\n";
        echo "       --state-dir=./state --fs-root=./files{$reset}\n";
        echo "\n";
        echo "     (reprint keygen https://your-site.com --state-dir=./state does the same\n";
        echo "     without starting a pull)\n";
        echo "  2. In wp-admin, go to Tools → Reprint Server and enroll the printed Migration Token\n";
        echo "  3. Run the same command again; the key is found in --state-dir\n";
        echo "\n";
        echo "  Only a host without OpenSSL uses a connection token instead: enter one\n";
        echo "  under Tools → Reprint Server and pass it with --secret=YOUR_SECRET.\n";
        echo "\n";
    }

    /**
     * Render a list of options with aligned descriptions.
     *
     * @param array $defs   Option definition entries (only those with non-null help are rendered).
     * @param array $extra  Additional entries as ['--usage-string' => 'description'].
     */
    function _cli_render_option_list(array $defs, array $extra = []): void
    {
        $lines = [];
        foreach ($defs as $def) {
            if (($def['help'] ?? null) === null) {
                continue;
            }
            $lines[] = [_cli_option_usage($def), $def['help']];
        }
        foreach ($extra as $usage => $help) {
            $lines[] = [$usage, $help];
        }

        // Compute alignment: at least 2 spaces after the longest option.
        $max_usage = 0;
        foreach ($lines as [$usage, $_]) {
            $max_usage = max($max_usage, strlen($usage));
        }
        $col = max($max_usage + 2, 21);

        foreach ($lines as [$usage, $help]) {
            if (strlen($usage) >= $col) {
                // Option too long for the column — wrap description to next line.
                echo "  {$usage}\n";
                echo str_repeat(' ', $col + 2) . "{$help}\n";
            } else {
                echo "  " . str_pad($usage, $col) . "{$help}\n";
            }
        }
    }

    /** @internal Build the display string for one option, e.g. "--name=DIR" or "--name, -v". */
    function _cli_option_usage(array $def): string
    {
        $name = "--{$def['name']}";
        if (isset($def['short'])) {
            $name .= ", -{$def['short']}";
        }
        switch ($def['type']) {
            case 'value':
            case 'value-or-next':
                return "{$name}=" . ($def['placeholder'] ?? 'VALUE');
            case 'two-arguments':
                return "{$name} " . ($def['argument_labels'] ?? 'ARG1 ARG2');
            case 'flag':
            default:
                return $name;
        }
    }

    // ── Per-command help definitions ─────────────────────────────
    //
    // "short"       — one-line summary shown in the main help listing.
    // "description" — prose shown above the auto-generated Options section.
    // "extra"       — text shown below the Options section (examples,
    //                 output-file lists, mode explanations, etc.).
    //
    // The Options: section itself is generated from $option_defs so that
    // every declared option for a command is guaranteed to appear.
    // High-level commands are the ones most users will use. Low-level
    // commands expose focused workflows useful for scripting and hosting
    // platform integrations; pull composes the relevant pull-side commands.
    $command_info = [
        "post-process" => [
            "level" => "high",
            "short" => "Run selected post-migration tasks on the local site",
            "usage" => "reprint post-process [<remote-reprint-api-url>] --fs-root=WORDPRESS_ROOT [--state-dir=DIR] [--tasks=TASKS]",
            "description" =>
                "Runs all tasks by default. --tasks selects only the named tasks.\n" .
                "Tasks always run in this order, stopping at the first failure:\n\n" .
                "  disable-hosting-plugins: Remove known source-host plugin, MU-plugin,\n" .
                "    and drop-in files using the same rules as apply-runtime. Requires\n" .
                "    --state-dir with successful saved preflight. Does not load WordPress\n" .
                "    or edit active_plugins. Uses wp-content under --fs-root.\n" .
                "  disable-failing-plugins: Require wp-load.php in fresh PHP processes.\n" .
                "    Deactivate an active regular plugin when its file causes a fatal,\n" .
                "    then try again. Keeps files and data; skips deactivation hooks.\n" .
                "    Stops on other failures. Does not deactivate multisite plugins.\n\n" .
                "--fs-root is the ready-to-run WordPress root containing wp-load.php,\n" .
                "not the raw download directory. The positional URL selects saved state\n" .
                "when --state-dir contains multiple remotes. No source API requests\n" .
                "are made. An explicit HTTP source URL requires --insecure.\n" .
                "Failing-plugin recovery alone needs no migration state.\n\n" .
                "Prints JSON with per-task results. Exit 0 means all selected tasks\n" .
                "completed; exit 1 means processing stopped. Uses Reprint's PHP binary.\n" .
                "Does not check page rendering or the web server.\n",
        ],
        "recover" => [
            "level" => "high",
            "short" => "Load WordPress, deactivating plugins that cause fatal errors",
            "usage" => "reprint recover --fs-root=WORDPRESS_ROOT",
            "description" =>
                "Requires wp-load.php in a separate PHP process. If a fatal error points\n" .
                "to one active regular plugin, deactivates it and tries again. Plugin\n" .
                "files and data are kept; deactivation hooks are not run. Stops on\n" .
                "other failures. Does not deactivate plugins on multisite.\n\n" .
                "Uses the same PHP binary as Reprint. Checks startup only, not pages\n" .
                "or the web server. No remote URL, connection token, or state directory\n" .
                "is needed. Prints a JSON result with disabled_plugins and their errors.\n" .
                "Exits 0 when wp-load.php loads, or 1 when it cannot complete.\n",
        ],
        "pull" => [
            "level" => "high",
            "short" => "Clone a remote site (preflight + files + database + apply)",
            "description" =>
                "Full site clone in a single command. Composes lower-level commands into\n" .
                "a resumable pipeline:\n" .
                "\n" .
                "  1. Preflight — probe the remote site environment\n" .
                "  2. Files     — download all remote files into --fs-root\n" .
                "  3. Database  — download the SQL dump\n" .
                "  4. Apply     — apply SQL to a local database (if --target-db)\n" .
                "  5. Flatten   — reassemble into standard WP layout (if --flatten-to)\n" .
                "  6. Runtime   — generate server config (default: php-builtin)\n" .
                "  7. Start     — launch the selected runtime when supported\n" .
                "\n" .
                "Each step resumes automatically after an interrupted response. If the process is\n" .
                "interrupted, re-run the same command to resume from where it left off.\n" .
                "Running pull again after completion performs a delta sync.\n" .
                "\n" .
                "The ?reprint-api query parameter is added automatically if missing,\n" .
                "so you can pass just the site URL.\n",
            "extra" =>
                "Examples:\n" .
                "  # Download files and database without applying SQL. The first run\n" .
                "  # with no credential generates a key, prints it for enrollment under\n" .
                "  # Tools → Reprint Server, and exits 4; the second run uses that key:\n" .
                "  reprint pull https://example.com \\\n" .
                "    --state-dir=./state --fs-root=./files\n" .
                "\n" .
                "  # Full clone with MySQL database apply and URL rewriting:\n" .
                "  reprint pull https://example.com \\\n" .
                "    --state-dir=./state --fs-root=./files \\\n" .
                "    --target-user=root --target-db=wp_local \\\n" .
                "    --new-site-url=http://localhost:8881\n" .
                "\n" .
                "  # Full clone with SQLite, flattened layout, and PHP built-in server:\n" .
                "  reprint pull https://example.com \\\n" .
                "    --state-dir=./state --fs-root=./files \\\n" .
                "    --target-engine=sqlite \\\n" .
                "    --new-site-url=http://localhost:8881 \\\n" .
                "    --flatten-to=./site --runtime=php-builtin --output-dir=./runtime\n" .
                "\n" .
                "  # Prepare a Playground runtime but let another process start it:\n" .
                "  reprint pull https://example.com \\\n" .
                "    --state-dir=./state --fs-root=./files \\\n" .
                "    --runtime=playground-cli --start-runtime=none --output-dir=./runtime\n" .
                "\n" .
                "  # Host without OpenSSL: pass the connection token instead of a key:\n" .
                "  reprint pull https://example.com \\\n" .
                "    --secret=TOKEN --state-dir=./state --fs-root=./files\n",
        ],
        "pull-files" => [
            "level" => "high",
            "short" => "Pull files through the high-level pull pipeline",
            "description" =>
                "Runs the file side of the pull pipeline:\n" .
                "\n" .
                "  1. Preflight — probe the remote site environment\n" .
                "  2. files-pull — download all files, or a selected subset\n" .
                "\n" .
                "This gives files the same retry and resume behavior as pull,\n" .
                "without running the database stages.\n",
            "extra" =>
                "Examples:\n" .
                "  reprint pull-files https://example.com \\\n" .
                "    --secret=TOKEN --state-dir=./state --fs-root=./files\n" .
                "\n" .
                "  reprint pull-files https://example.com \\\n" .
                "    --secret=TOKEN --state-dir=./state --fs-root=./files \\\n" .
                "    --include=:wp-content: --exclude=:wp-uploads:\n",
        ],
        "pull-db" => [
            "level" => "high",
            "short" => "Pull and apply the database through the high-level pull pipeline",
            "description" =>
                "Runs the database side of the pull pipeline:\n" .
                "\n" .
                "  1. Preflight — probe the remote site environment\n" .
                "  2. db-pull — download the SQL dump into --state-dir/db.sql\n" .
                "  3. db-apply — apply the dump to a local database\n" .
                "\n" .
                "This gives the database the same retry and resume behavior as pull,\n" .
                "without running the file or runtime stages. With no MySQL target\n" .
                "options, pull-db applies the dump to SQLite by default.\n",
            "extra" =>
                "Examples:\n" .
                "  reprint pull-db https://example.com \\\n" .
                "    --secret=TOKEN --state-dir=./state --fs-root=./files \\\n" .
                "    --target-engine=sqlite\n" .
                "\n" .
                "  reprint pull-db https://example.com \\\n" .
                "    --secret=TOKEN --state-dir=./state --fs-root=./files \\\n" .
                "    --target-user=root --target-db=wp_local \\\n" .
                "    --new-site-url=http://localhost:8881\n",
        ],
        "install-server" => [
            "level" => "high",
            "short" => "Show how to install the Reprint Server plugin on your site",
            "description" =>
                "Prints the download URL for the Reprint Server WordPress plugin that\n" .
                "matches this version of reprint, and step-by-step installation\n" .
                "instructions.\n" .
                "\n" .
                "The Reprint Server plugin must be installed on the remote site before\n" .
                "any other reprint command can connect to it.\n",
            "extra" => null,
        ],
        "keygen" => [
            "level" => "low",
            "short" => "Generate a private key for one remote site",
            "usage" => "reprint keygen <remote-reprint-api-url> --state-dir=DIR [--out=PATH] [--force]",
            "description" =>
                "Generates a 3072-bit RSA keypair and stores the private half at\n" .
                "  <state-dir>/remotes/<md5-of-url>/key.pem   (mode 0600)\n" .
                "beside everything else about that site. Every later command\n" .
                "finds it there; no --private-key-path flag is needed.\n" .
                "\n" .
                "Prints the Migration Token as one line. Paste it into the site under\n" .
                "Tools > Reprint Server. Deleting the state directory destroys the\n" .
                "private half, so the enrolled Migration Token stops working; the settings page\n" .
                "can also remove it.\n" .
                "\n" .
                "`reprint pull` generates a key itself when none exists, so this\n" .
                "command is for scripts that want a deterministic first run.\n",
            "extra" => null,
        ],
        "preflight" => [
            "level" => "low",
            "short" => "Probe the remote site and cache its environment",
            "description" =>
                "Contacts the remote site and collects environment details:\n" .
                "PHP/MySQL versions, memory limits, filesystem access, database\n" .
                "connectivity, WordPress version, plugins, themes, directory layout,\n" .
                "and runtime scripts (auto_prepend_file, auto_append_file).\n" .
                "\n" .
                "Results are saved to state for use by later commands.\n" .
                "Prints the full response as pretty-printed JSON.\n" .
                "Exits 0 if the site reported OK, 1 otherwise.\n",
            "extra" => null,
        ],
        "preflight-assert" => [
            "level" => "low",
            "short" => "Verify the remote site can be mirrored (exits 0 or 1)",
            "description" =>
                "Runs the same check as the preflight command, then evaluates\n" .
                "key assertions:\n" .
                "\n" .
                "  - Remote site responded with HTTP 200\n" .
                "  - Preflight OK flag is set\n" .
                "  - Filesystem directories are accessible\n" .
                "  - Database connection works\n" .
                "\n" .
                "Prints a PASS/FAIL summary and exits 0 if all checks pass, 1 if not.\n",
            "extra" => null,
        ],
        "files-pull" => [
            "level" => "low",
            "short" => "Pull all files (initial) or only changes (delta)",
            "description" =>
                "Downloads files from the remote site into --fs-root.\n" .
                "\n" .
                "On the first run, indexes the full remote directory tree and then\n" .
                "downloads every file. On subsequent runs, writes the next remote index,\n" .
                "compares it with the remote index, and downloads only what changed.\n" .
                "Interrupted pulls resume from the last saved cursor.\n" .
                "\n" .
                "Runs files-index internally to write the next remote index.\n",
            "extra" =>
                "Path selection:\n" .
                "  --include=SOURCE   Include only this source path prefix; repeatable.\n" .
                "  --exclude=SOURCE   Exclude this source path prefix; repeatable.\n" .
                "  Exclusions win when include and exclude prefixes overlap.\n" .
                "\n" .
                "Output files:\n" .
                "  (filesystem root)/                       Downloaded files\n" .
                "  remotes/<md5-of-trimmed-remote-reprint-api-url>/local_index.jsonl\n" .
                "                                           Local index advanced by completed pull mutations\n" .
                "  remotes/<md5-of-trimmed-remote-reprint-api-url>/pull/remote-index.jsonl\n" .
                "                                           Remote index\n" .
                "  remotes/<md5-of-trimmed-remote-reprint-api-url>/pull/remote-index.next.jsonl\n" .
                "                                           Next remote index\n" .
                "  remotes/<md5-of-trimmed-remote-reprint-api-url>/pull/fetch-list.jsonl\n" .
                "                                           Files pending download\n" .
                "  remotes/<md5-of-trimmed-remote-reprint-api-url>/pull/state.json\n" .
                "                                           Resumable pull state\n" .
                "  audit.log                       Audit log\n",
        ],
        "files-diff" => [
            "level" => "low",
            "short" => "Compare local files with the local index",
            "usage" => "reprint files-diff <remote-reprint-api-url> --state-dir=DIR --fs-root=DIR [--progress=auto|tty|jsonl|compact]",
            "description" =>
                "Shows which local paths a files-push would send or delete, comparing\n" .
                "the filesystem root at --fs-root with the local index for this remote\n" .
                "Reprint API URL. files-pull advances that index after completed local\n" .
                "mutations, and files-push writes it after the target confirms commit.\n" .
                "Use the same remote Reprint API URL, state directory, and filesystem\n" .
                "root for these commands.\n" .
                "The output is a local minimized push operation plan before target\n" .
                "exclusions, not a path-for-path filesystem log. Like files-push, its\n" .
                "default-skipped paths include generated wp-content caches, version-\n" .
                "control data, package-manager caches, OS metadata, and\n" .
                "editor scratch files.\n" .
                "With --progress=auto (the default), a terminal gets red status lines\n" .
                "that label paths to push as modified and paths to delete as deleted;\n" .
                "redirected stdout gets JSONL. --progress=tty forces status lines and\n" .
                "--progress=jsonl forces JSONL. JSONL paths remain base64 text so\n" .
                "arbitrary filesystem names are preserved. No network calls are made,\n" .
                "and no secret is required.\n",
            "extra" =>
                "Every run reports the complete diff from the beginning; there is\n" .
                "no partial resume to continue.\n",
        ],
        "files-push" => [
            "level" => "low",
            "short" => "Push one local file tree without database work",
            "usage" => "reprint files-push <remote-reprint-api-url> --state-dir=DIR --fs-root=DIR (--secret=TOKEN or --private-key-path=PATH, or a key from `reprint keygen`) [--insecure] [--progress=MODE] [--verbose]\nreprint files-push <remote-reprint-api-url> --state-dir=DIR --fs-root=DIR --abort",
            "description" =>
                "Sends the remote document root's local tree beneath --fs-root.\n" .
                "This is a low-level, files-only command: it performs no database work,\n" .
                "plan display, confirmation prompt, automatic retry, or automatic restart.\n" .
                "It requires saved preflight data for the remote document root.\n" .
                "\n" .
                "Each process runs one sender until it completes, reaches a caller time or\n" .
                "memory boundary, or receives a signal handled by this PHP runtime.\n" .
                "Re-run the same command after exit 2.\n" .
                "After a restart result, the next run starts a fresh plan.\n" .
                "--abort clears only local sender state and its plan. It keeps the\n" .
                "completed local index, pull state, and target files unchanged.\n" .
                "It needs no credential or preflight and sends no request. A target\n" .
                "commit already in progress is not cancelled.\n",
            "extra" =>
                "Progress output:\n" .
                "  auto   Use tty on a terminal and jsonl otherwise (default)\n" .
                "  tty    Force the single interactive progress bar\n" .
                "  jsonl  Force one JSON object per line\n" .
                "  compact  Print stage changes, 30-second counter updates, results, warnings, and errors\n" .
                "JSONL and compact output end with one final command report.\n" .
                "Explicit tty, jsonl, and compact modes cannot be combined with --verbose.\n" .
                "\n" .
                "Exit outcomes:\n" .
                "  0  File push complete or local state aborted\n" .
                "  2  Partial, interrupted, or restart; run the command again\n" .
                "  1  Failed request or command error\n",
        ],
        "files-index" => [
            "level" => "low",
            "short" => "Index all remote files (initial) or detect changes (delta)",
            "description" =>
                "Streams the full remote directory tree over HTTP and writes each\n" .
                "entry (path, size, ctime, type, and directory emptiness) to\n" .
                "<remote-state-directory>/pull/remote-index.next.jsonl.\n" .
                "\n" .
                "On the first run, builds the complete index. On subsequent runs,\n" .
                "re-indexes and diffs against the prior snapshot to produce a\n" .
                "fetch list of changed files.\n" .
                "\n" .
                "When symlink-following is enabled, recursively discovers and indexes\n" .
                "additional directories outside the primary roots.\n" .
                "\n" .
                "Does not download any file contents.\n",
            "extra" => null,
        ],
        "files-list" => [
            "level" => "low",
            "short" => "List direct children of one indexed remote directory",
            "usage" => "reprint files-list <remote-reprint-api-url> --state-dir=DIR [--path=PATH]",
            "description" =>
                "Reads the next remote index, or the retained index after a completed pull, without network calls.\n" .
                "Outputs JSON children sorted by name, with recursive file counts and sizes for directories.\n" .
                "Requires a prior files-index or files-pull run.\n",
            "extra" => null,
        ],
        "files-stats" => [
            "level" => "low",
            "short" => "Show file counts and sizes from the next remote index",
            "description" =>
                "Reads the next remote index and fetch lists to report (no network calls):\n" .
                "\n" .
                "  - Total indexed files and their combined size\n" .
                "  - Files not yet downloaded and their combined size\n" .
                "\n" .
                "Output is JSON with 'indexed' and 'pending' sections.\n" .
                "Requires a prior files-index or files-pull run.\n",
            "extra" => null,
        ],
        "db-push" => [
            "level" => "low",
            "short" => "Stage a full database overwrite for explicit confirmation",
            "usage" => "reprint db-push <remote-reprint-api-url> --state-dir=DIR (--secret=TOKEN or --private-key-path=PATH, or a key from `reprint keygen`) [options]",
            "description" => "Streams local database rows into private hosted tables, rewriting URLs on the client without a full dump or frozen snapshot. Prints the table list and review token without changing live tables.\nRequires a host-configured standalone API route. Stop all writers before --commit. Clear caches and verify the site before --cleanup.\n",
            "extra" => "Initial limits: InnoDB target tables, 256 tables, 128 columns per table, 1 MiB per row before and after rewriting. No multisite, foreign keys crossing the selected site boundary, triggers, events, or routines.\n",
        ],
        "db-pull" => [
            "level" => "low",
            "short" => "Pull the database as a SQL dump (index + download)",
            "description" =>
                "Indexes remote tables, then streams the full SQL dump into\n" .
                "--state-dir/db.sql (default), to stdout, or directly into a\n" .
                "MySQL connection. Resumes from the last cursor if interrupted.\n",
            "extra" =>
                "Output modes:\n" .
                "  file    Write to --state-dir/db.sql (default)\n" .
                "  stdout  Write raw SQL to stdout; progress goes to stderr\n" .
                "  mysql   Stream directly into a MySQL connection\n",
        ],
        "db-index" => [
            "level" => "low",
            "short" => "Pull table metadata from the remote database",
            "description" =>
                "Fetches table metadata (name, estimated rows, data size) from\n" .
                "the remote server and writes it to --state-dir/db-tables.jsonl.\n" .
                "Useful for planning before a full db-pull.\n",
            "extra" =>
                "Output files:\n" .
                "  db-tables.jsonl  One JSON object per table\n",
        ],
        "pull-metadata" => [
            "level" => "low",
            "short" => "Print local pull metadata for host integrations as JSON",
            "usage" => "reprint pull-metadata <remote-reprint-api-url> --state-dir=DIR",
            "description" =>
                "Prints pull lifecycle, artifact availability, source-site\n" .
                "metadata, and the stored key for host integrations. The remote\n" .
                "Reprint API URL selects the state; no network calls are made.\n" .
                "\n" .
                "`key` describes <state-dir>/remotes/<md5-of-url>/key.pem, the key\n" .
                "remote commands find automatically: its id, path, and the public\n" .
                "key to enroll on the site. It is null when no key is stored.\n",
            "extra" =>
                "Example:\n" .
                "  reprint pull-metadata https://example.com --state-dir=./state | jq '.hasCompletedOnce'\n",
        ],
        "db-apply" => [
            "level" => "low",
            "short" => "Apply the SQL dump to a local MySQL or SQLite database",
            "description" =>
                "Reads db.sql from --state-dir, optionally rewrites URLs, and executes\n" .
                "all statements against a target database. MySQL and SQLite save the\n" .
                "next file group in the target and continue there after interruption. Saves\n" .
                "target database credentials to state for use by apply-runtime.\n",
            "extra" =>
                "MySQL example:\n" .
                "  reprint db-apply https://example.com --state-dir=./state --fs-root=./files \\\n" .
                "    --target-user=root --target-db=wp_new \\\n" .
                "    --rewrite-url https://old.com https://new.com\n" .
                "\n" .
                "SQLite example:\n" .
                "  reprint db-apply https://example.com --state-dir=./state --fs-root=./files \\\n" .
                "    --target-engine=sqlite --target-sqlite-path=/path/to/db.sqlite \\\n" .
                "    --rewrite-url https://old.com https://new.com\n",
        ],
        "db-rewrite-urls" => [
            "level" => "low",
            "short" => "Rewrite URLs in an existing live database",
            "usage" =>
                "reprint db-rewrite-urls [<remote-reprint-api-url>] " .
                "--state-dir=DIR [options]",
            "description" =>
                "Rewrites URL-bearing values in a live MySQL or SQLite database,\n" .
                "one primary-keyed record at a time. Each bounded step reads one\n" .
                "record and updates only columns whose rewritten value changed.\n" .
                "\n" .
                "Resumes from the last saved record cursor and reports records\n" .
                "checked, records changed, tables started, and the current table.\n" .
                "Tables containing records must have a primary key. --fs-root is\n" .
                "not used.\n",
            "extra" =>
                "The positional URL selects prior state when --state-dir contains\n" .
                "more than one remote. With one remote it is optional; with none,\n" .
                "the command creates its own state. Target options default to the\n" .
                "database recorded by db-apply.\n" .
                "\n" .
                "Example:\n" .
                "  reprint db-rewrite-urls --state-dir=./state \\\n" .
                "    --rewrite-url https://old.com https://new.com\n",
        ],
        "flat-docroot" => [
            "level" => "low",
            "short" => "Reassemble pulled files into a standard WordPress layout",
            "description" =>
                "Creates a directory at --flatten-to with symlinks that map the\n" .
                "pulled files back into a vanilla WordPress directory structure.\n" .
                "\n" .
                "Uses preflight paths (ABSPATH, WP_CONTENT_DIR, WP_PLUGIN_DIR,\n" .
                "WPMU_PLUGIN_DIR, uploads basedir) to locate each component\n" .
                "within --fs-root, even when they reside in different parent\n" .
                "directories on the source server (e.g. WP Cloud with ABSPATH at\n" .
                "/srv/htdocs and WP_CONTENT_DIR at /tmp/__wp__/wp-content).\n" .
                "\n" .
                "By default no files are copied — only symlinks are created.\n" .
                "Idempotent. If a path that should be a symlink is a regular file\n" .
                "or directory, the command stops with an error unless --force is\n" .
                "specified.\n" .
                "\n" .
                "--core-files=copy copies WordPress core instead of linking it.\n" .
                "Every run brings the copy back in line with the pulled core, so\n" .
                "local edits to core are discarded and never reach --fs-root.\n" .
                "wp-content, wp-config.php and similar config files, other site\n" .
                "files, and entries that are symlinks on the source stay linked.\n" .
                "\n" .
                "--core-files=use-existing uses the WordPress core already at\n" .
                "--flatten-to and links everything else. It works without\n" .
                "core in --fs-root, so a pull can leave core out. The caller\n" .
                "decides whether the existing core matches the source.\n",
            "extra" => null,
        ],
        "merge-wp-content" => [
            "level" => "low",
            "short" => "Move wp-content entries only the local site has into the pulled tree",
            "usage" =>
                "reprint merge-wp-content <remote-reprint-api-url> --state-dir=DIR " .
                "--fs-root=DIR --from=DIR [--remap SOURCE TARGET ...]",
            "description" =>
                "Folds the wp-content directory named by --from into the one the\n" .
                "file pull wrote under --fs-root. --from is that directory itself,\n" .
                "whatever it is called, so a site which moved WP_CONTENT_DIR works\n" .
                "the same as a conventional one.\n" .
                "\n" .
                "Entries the pulled tree does not have move there. Entries it has\n" .
                "stay as they are, so the pulled copy always wins. Nothing is\n" .
                "deleted, and entries move rather than copy: after a run they no\n" .
                "longer exist under --from.\n" .
                "\n" .
                "Run this before flat-docroot, which replaces the local wp-content\n" .
                "with a symlink and would otherwise delete whatever only that\n" .
                "directory held. The remote Reprint API URL selects the state that\n" .
                "says where the source site kept wp-content, its plugins, its\n" .
                "mu-plugins and its uploads; no network calls are made.\n" .
                "\n" .
                "If files-pull ran with --remap, pass the same --remap pairs here\n" .
                "so the merge lands where the pull put wp-content. The command\n" .
                "refuses other rules, and refuses a missing --remap after a\n" .
                "remapped pull or a --remap after a pull without one.\n" .
                "\n" .
                "When the pull remaps :wp-content: onto the site's own wp-content,\n" .
                "move that directory aside before the pull and pass it as --from:\n" .
                "a mirror pull deletes local-only entries in its selection, and a\n" .
                "catch-up pull refuses a non-empty --fs-root by default.\n",
            "extra" =>
                "What counts as one entry:\n" .
                "  plugins, mu-plugins, themes  one level down, each child whole\n" .
                "  uploads                      all the way down, each file its own\n" .
                "  anything else                whole\n" .
                "\n" .
                "A plugin or theme both sides have is never merged: keeping the\n" .
                "files the pulled version dropped would leave a directory matching\n" .
                "no release, and push them to the source site later.\n" .
                "\n" .
                "Example:\n" .
                "  reprint merge-wp-content https://example.com --state-dir=./state \\\n" .
                "    --fs-root=./files --from=./site/wp-content\n" .
                "\n" .
                "After pulling wp-content straight into a site directory:\n" .
                "  reprint merge-wp-content https://example.com --state-dir=./state \\\n" .
                "    --fs-root=./site --from=./wp-content-before-pull \\\n" .
                "    --remap :wp-content: :fs-root:/wp-content\n",
        ],
        "apply-runtime" => [
            "level" => "low",
            "short" => "Generate server config and prepare the site to run locally",
            "usage" =>
                "reprint apply-runtime <remote-reprint-api-url> --state-dir=DIR " .
                "(--fs-root=DIR|--flat-document-root=DIR) [options]",
            "description" =>
                "Generates server configuration (runtime.php, nginx.conf or start.sh)\n" .
                "from preflight data. If saved host-plugin cleanup is enabled, removes\n" .
                "listed host platform plugins, MU plugins,\n" .
                "and drop-ins that should not run locally.\n" .
                "\n" .
                "Embeds the target database in runtime.php: the one named by the\n" .
                "--target-* options, or the one db-apply connected to.\n" .
                "\n" .
                "The remote Reprint API URL selects the state used to generate the\n" .
                "runtime configuration; no network calls are made.\n" .
                "\n" .
                "Pass --fs-root for the raw download directory (the remote document_root\n" .
                "path is appended automatically), or --flat-document-root for a directory\n" .
                "created by flat-docroot (used as-is). These are mutually exclusive.\n",
            "extra" =>
                "Runtime modes:\n" .
                "  nginx-fpm      — writes runtime.php + nginx.conf\n" .
                "  php-builtin    — writes runtime.php + start.sh, and start.cmd on Windows\n" .
                "  playground-cli — writes runtime.php + blueprint.json\n" .
                "\n" .
                "Database configuration:\n" .
                "  The target database is included in runtime.php as DB_* constants.\n" .
                "  Name it with --target-engine and its companion options, or leave\n" .
                "  those out and apply-runtime uses the target db-apply connected to.\n" .
                "  Options win field by field; a --target-engine that differs from the\n" .
                "  one db-apply used replaces the recorded target completely.\n" .
                "  For MySQL targets the constants are DB_HOST, DB_NAME, DB_USER, and\n" .
                "  DB_PASSWORD. Every field you leave out falls back to the recorded\n" .
                "  target, so name the whole connection when you point at a different\n" .
                "  database — otherwise you inherit db-apply's host, port or password.\n" .
                "  For SQLite targets, the sqlite-database-integration plugin is copied\n" .
                "  into the output directory and a lazy-loading \$wpdb proxy is generated\n" .
                "  in runtime.php (Playground-style, no files placed in the filesystem\n" .
                "  root). The SQLite file may be absent — the plugin creates it on the\n" .
                "  first request — but its directory must exist.\n" .
                "  apply-runtime does not write these options to state: they configure\n" .
                "  one run, unlike db-apply's record of a database it connected to.\n" .
                "\n" .
                "Output files (nginx-fpm):\n" .
                "  (output-dir)/runtime.php             PHP runtime (constants, route handlers)\n" .
                "  (output-dir)/nginx.conf              Nginx server block\n" .
                "\n" .
                "Output files (php-builtin):\n" .
                "  (output-dir)/runtime.php             PHP runtime (constants, routing, handlers)\n" .
                "  (output-dir)/start.sh                Shell script to launch the server\n" .
                "  (output-dir)/start.cmd               cmd.exe script to launch it on Windows\n" .
                "\n" .
                "Output files (playground-cli):\n" .
                "  (output-dir)/runtime.php             PHP runtime (constants, route handlers)\n" .
                "  (output-dir)/blueprint.json          Playground Blueprint\n" .
                "\n" .
                "Output files (sqlite target, additional):\n" .
                "  (output-dir)/sqlite-database-integration/   Plugin copy\n" .
                "\n" .
                "Examples:\n" .
                "  # From raw download directory:\n" .
                "  reprint apply-runtime https://example.com --state-dir=./state \\\n" .
                "    --fs-root=./files --output-dir=./runtime --runtime=php-builtin\n" .
                "\n" .
                "  # From flattened layout:\n" .
                "  reprint apply-runtime https://example.com --state-dir=./state \\\n" .
                "    --flat-document-root=./flat --output-dir=./runtime --runtime=php-builtin\n" .
                "\n" .
                "  # Point the runtime at a database db-apply did not create:\n" .
                "  reprint apply-runtime https://example.com --state-dir=./state \\\n" .
                "    --flat-document-root=./flat --output-dir=./runtime --runtime=php-builtin \\\n" .
                "    --target-engine=sqlite --target-sqlite-path=./flat/wp-content/database/.ht.sqlite\n" .
                "\n" .
                "  bash ./runtime/start.sh\n",
        ],
    ];

    // Show main help when invoked with no arguments or just --help
    if ($argument_count < 2 || (isset($argv[1]) && in_array($argv[1], ["--help", "-h", "help"]))) {
        _cli_render_main_help($option_defs, $command_info);
        exit(1);
    }

    $command = $argv[1];

    // Map accepted command aliases to the canonical command names.
    $command_aliases = [
        "files-sync" => "files-pull",
        "db-sync" => "db-pull",
        "flat-document-root" => "flat-docroot",
        "flatten-docroot" => "flat-docroot",
        "import-metadata" => "pull-metadata",
        "install-exporter" => "install-server",
    ];
    if (isset($command_aliases[$command])) {
        $command = $command_aliases[$command];
    }

    // install-server is a standalone guide — no URL, state-dir, or filesystem root needed.
    // Handle it before per-command --help so it always shows the full guide.
    if ($command === "install-server") {
        _cli_render_install_server();
        exit(0);
    }

    // Per-command --help (can be requested before providing url/path)
    if (in_array("--help", array_slice($argv, 2)) || in_array("-h", array_slice($argv, 2))) {
        _cli_render_command_help($command, $option_defs, $command_info);
        exit(0);
    }

    if ($command === 'post-process') {
        $reprint_post_process_source = $argv[2] ?? '';
        $reprint_post_process_has_source = $reprint_post_process_source !== '' && strpos($reprint_post_process_source, '-') !== 0;
        [$reprint_post_process_state, $reprint_post_process_root, $reprint_post_process_options] = _cli_parse_options(
            $argv,
            $argument_count,
            $reprint_post_process_has_source ? 3 : 2,
            array_filter($option_defs, static fn($definition) => in_array($definition['name'], ['fs-root', 'state-dir', 'tasks', 'insecure', 'allow-unsafe-http'], true))
        );
        $reprint_post_process_result = PostProcess::run_selected_tasks(
            $reprint_post_process_root ? ( realpath($reprint_post_process_root) ?: $reprint_post_process_root ) : '',
            $reprint_post_process_options['tasks'] ?? 'all',
            $reprint_post_process_state,
            $reprint_post_process_has_source ? $reprint_post_process_source : null,
            $reprint_post_process_options['allow_http'] ?? false
        );
        echo json_encode($reprint_post_process_result, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
        exit($reprint_post_process_result['status'] === 'complete' ? 0 : 1);
    }

    if ($command === 'recover') {
        [, $reprint_recover_wordpress_root] = _cli_parse_options(
            $argv,
            $argument_count,
            2,
            array_filter($option_defs, static fn($definition) => $definition['name'] === 'fs-root')
        );
        if (!$reprint_recover_wordpress_root) {
            fwrite(STDERR, "Error: recover requires --fs-root=WORDPRESS_ROOT containing wp-load.php.\n");
            exit(1);
        }
        try {
            $reprint_recover_result = PostProcess::disable_plugins_that_prevent_wordpress_from_loading(
                realpath($reprint_recover_wordpress_root) ?: $reprint_recover_wordpress_root
            );
        } catch (\Throwable $error) {
            $reprint_recover_result = ['status' => 'failed', 'message' => $error->getMessage()];
        }
        echo json_encode($reprint_recover_result, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
        exit($reprint_recover_result['status'] === 'complete' ? 0 : 1);
    }

    // Most commands name the remote Reprint API URL whose state they use.
    // db-rewrite-urls can select the only saved remote or use command-local state.
    $reprint_remote_reprint_api_url_argument = $argv[2] ?? null;
    $reprint_has_remote_reprint_api_url =
        is_string($reprint_remote_reprint_api_url_argument)
        && $reprint_remote_reprint_api_url_argument !== ''
        && strpos($reprint_remote_reprint_api_url_argument, '-') !== 0;
    if (!$reprint_has_remote_reprint_api_url && $command !== 'db-rewrite-urls') {
        fwrite(STDERR, "Error: <remote-reprint-api-url> is required\n");
        fwrite(STDERR, "Usage: reprint {$command} <remote-reprint-api-url> --state-dir=DIR --fs-root=DIR [options]\n");
        exit(1);
    }
    $remote_reprint_api_url = $reprint_has_remote_reprint_api_url
        ? $reprint_remote_reprint_api_url_argument
        : '';
    $option_start_index = $reprint_has_remote_reprint_api_url ? 3 : 2;

    [$state_dir, $filesystem_root, $options] = _cli_parse_options(
        $argv, $argument_count, $option_start_index, $option_defs
    );
    $options["command"] = $command;

    $reprint_files_command_arguments = array_slice($argv, $option_start_index);
    if ($command === 'files-push') {
        foreach ($reprint_files_command_arguments as $reprint_files_push_command_argument) {
            $reprint_files_push_option_allowed = in_array(
                $reprint_files_push_command_argument,
                ['--insecure', '--allow-unsafe-http', '--force-http', '--verbose', '-v', '--abort'],
                true
            )
                || strpos($reprint_files_push_command_argument, '--state-dir=') === 0
                || strpos($reprint_files_push_command_argument, '--fs-root=') === 0
                || strpos($reprint_files_push_command_argument, '--secret=') === 0
                || strpos($reprint_files_push_command_argument, '--private-key-path=') === 0
                || strpos($reprint_files_push_command_argument, '--progress=') === 0;
            if (!$reprint_files_push_option_allowed) {
                $reprint_files_push_option_name = explode('=', $reprint_files_push_command_argument, 2)[0];
                fwrite(STDERR, "Error: files-push does not accept {$reprint_files_push_option_name}.\n");
                exit(1);
            }
        }
    } elseif ($command === 'files-diff') {
        foreach ($reprint_files_command_arguments as $reprint_files_diff_command_argument) {
            $reprint_files_diff_option_allowed =
                in_array($reprint_files_diff_command_argument, ['--insecure', '--allow-unsafe-http', '--force-http'], true)
                || strpos($reprint_files_diff_command_argument, '--progress=') === 0
                || strpos($reprint_files_diff_command_argument, '--state-dir=') === 0
                || strpos($reprint_files_diff_command_argument, '--fs-root=') === 0;
            if (!$reprint_files_diff_option_allowed) {
                $reprint_files_diff_option_name = explode('=', $reprint_files_diff_command_argument, 2)[0];
                fwrite(STDERR, "Error: files-diff does not accept {$reprint_files_diff_option_name}.\n");
                exit(1);
            }
        }
    }

    if (!$state_dir) {
        fwrite(STDERR, "Error: --state-dir=DIR is required\n");
        if ($command === 'db-rewrite-urls') {
            fwrite(STDERR, "Usage: reprint db-rewrite-urls [<remote-reprint-api-url>] --state-dir=DIR [options]\n");
        } else {
            fwrite(STDERR, "Usage: reprint {$command} <remote-reprint-api-url> --state-dir=DIR --fs-root=DIR [options]\n");
        }
        exit(1);
    }

    // apply-runtime accepts --flat-document-root as an alternative to --fs-root.
    $flat_document_root = $options["flat_document_root"] ?? null;
    $reprint_selected_remote_state_directory = null;
    if ($command === 'db-rewrite-urls') {
        if ($filesystem_root || $flat_document_root) {
            fwrite(STDERR, "Error: db-rewrite-urls does not accept --fs-root or --flat-document-root.\n");
            exit(1);
        }
        $filesystem_root = $state_dir; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
        if (!$reprint_has_remote_reprint_api_url) {
            $reprint_command_local_state_directory =
                wp_join_unix_paths($state_dir, 'db-rewrite-urls');
            if (
                is_file(
                    wp_join_unix_paths(
                        $reprint_command_local_state_directory,
                        'pull',
                        'state.json'
                    )
                )
            ) {
                $reprint_selected_remote_state_directory =
                    $reprint_command_local_state_directory;
            } else {
                $reprint_saved_remote_state_files = glob(
                    wp_join_unix_paths($state_dir, 'remotes', '*', 'pull', 'state.json')
                );
                $reprint_saved_remote_state_files = $reprint_saved_remote_state_files === false
                    ? []
                    : array_values(array_filter($reprint_saved_remote_state_files, 'is_file'));
                if (count($reprint_saved_remote_state_files) > 1) {
                    fwrite(
                        STDERR,
                        "Error: --state-dir contains more than one saved remote. "
                        . "Provide <remote-reprint-api-url> to select one.\n"
                    );
                    exit(1);
                }
                $reprint_selected_remote_state_directory =
                    count($reprint_saved_remote_state_files) === 1
                        ? dirname(dirname($reprint_saved_remote_state_files[0]))
                        : $reprint_command_local_state_directory;
            }
        }
    }
    if ($filesystem_root && $flat_document_root) {
        fwrite(STDERR, "Error: --fs-root and --flat-document-root are mutually exclusive.\n");
        fwrite(STDERR, "Use --fs-root for the raw download directory, or --flat-document-root for a flattened layout.\n");
        exit(1);
    }
    if (!$filesystem_root && !$flat_document_root && !in_array($command, ["pull-metadata", "keygen", "db-push", "files-list"], true)) {
        fwrite(STDERR, "Error: --fs-root=DIR is required\n");
        fwrite(STDERR, "Usage: reprint {$command} <remote-reprint-api-url> --state-dir=DIR --fs-root=DIR [options]\n");
        exit(1);
    }
    if (!$filesystem_root) {
        // For commands that need a filesystem root in the constructor, use the
        // flattened filesystem root. run_apply_runtime will resolve it properly.
        // pull-metadata reads only state and keygen only writes a key file, but
        // ImportClient still expects a filesystem root path. Point it at
        // state-dir rather than requiring an otherwise-unused CLI option.
        $filesystem_root = $flat_document_root ?: $state_dir;
    }

    try {
        ImportClient::validate_remote_reprint_api_url(
            $remote_reprint_api_url,
            $options['allow_http'] ?? false
        );
        // Acquire the lock before local push state setup and audit writes so
        // each command owns every local state transition for its complete invocation.
        $reprint_process_lock = new ReprintProcessLock($state_dir);
        if ($command === 'keygen') {
            // As with --secret and --private-key-path, `--out=` is a present, invalid
            // option. Treating it as absent would let `--out=$UNSET --force`
            // replace the state directory's enrolled key.
            if (isset($options['out']) && $options['out'] === '') {
                throw new InvalidArgumentException('--out was given without a value.');
            }
            $reprint_key_path = isset($options['out']) && is_string($options['out'])
                ? $options['out']
                : ImportClient::key_file_path($remote_reprint_api_url, $state_dir);
            $reprint_generated_key = ImportClient::generate_key_file($reprint_key_path, !empty($options['force']));
            $reprint_key_stored_in_state =
                $reprint_key_path === ImportClient::key_file_path($remote_reprint_api_url, $state_dir);
            $reprint_enrollment_instructions =
                ImportClient::format_enrollment_instructions($reprint_generated_key, false, $reprint_key_stored_in_state);
            $reprint_progress_output_mode = $options['progress'] ?? 'auto';
            // As with pull's enrollment stop, only the terminal presentation
            // prints the text; JSONL and compact output end with a report
            // that carries the key and the same text.
            if (
                $reprint_progress_output_mode === 'tty'
                || ( $reprint_progress_output_mode === 'auto' && reprint_stream_is_terminal(STDOUT) )
            ) {
                fwrite(STDOUT, $reprint_enrollment_instructions);
            }
            reprint_write_command_report($command, 0, $options, null, null, [
                'message' => $reprint_enrollment_instructions,
                'key_id' => $reprint_generated_key['key_id'],
                'key_path' => $reprint_generated_key['path'],
                'public_key' => $reprint_generated_key['public_key'],
            ]);
            exit(0);
        }
        $reprint_files_push_context = null;
        $reprint_files_diff_push_state_directory = null;
        if ($command === 'files-push') {
            $reprint_files_push_context = ImportClient::prepare_files_push_context(
                $remote_reprint_api_url,
                $state_dir,
                $filesystem_root,
                $options
            );
        } elseif ($command === 'files-diff') {
            $reprint_files_diff_push_state_directory = ImportClient::resolve_push_state_directory(
                $remote_reprint_api_url,
                $state_dir,
                $filesystem_root,
                'files-diff'
            );
        }
        $client = new ImportClient(
            $remote_reprint_api_url,
            $state_dir,
            $filesystem_root,
            [
                'signal_handling_command' => $command,
                'selected_remote_state_directory' => $reprint_selected_remote_state_directory,
                'allow_http' => $options['allow_http'] ?? false,
                'insecure' => $options['insecure'],
            ]
        );
        $client->audit_log_argv($command, $argv);
        $client->run(
            $options
                + ( $reprint_files_push_context === null
                    ? []
                    : ['files_push_context' => $reprint_files_push_context] )
                + ( $reprint_files_diff_push_state_directory === null
                    ? []
                    : ['files_diff_push_state_directory' => $reprint_files_diff_push_state_directory] ),
            $reprint_process_lock
        );
        // EXIT_AFTER_PULL controls whether we hand control back to
        // the caller after pull returns. Default true: standard CLI
        // invocations (reprint pull, the phar bin, e2e tests) get the
        // exit() they expect. Embedders that include the phar from a
        // web SAPI — the Playground wizard in reprint-import.php is
        // the live case — define EXIT_AFTER_PULL=false so cleanup
        // logic can run AFTER pull, in the same try/catch scope as
        // the include. Without that knob the bare exit() jumps the
        // embedder's stack and forces it to wire activation through
        // register_shutdown_function, where exceptions have no
        // channel to surface as ndjson events. Stash the exit code on
        // a global so the embedder can read it.
        $GLOBALS['REPRINT_PULL_EXIT_CODE'] = (int) $client->exit_code;
        reprint_write_command_report($command, (int) $client->exit_code, $options, $client);
        if (!defined('EXIT_AFTER_PULL') || EXIT_AFTER_PULL) {
            exit($client->exit_code);
        }
        return;
    } catch (\Throwable $e) {
        $reprint_progress_output_mode = $options['progress'] ?? 'auto';
        $reprint_progress_stream = ( $options['sql_output'] ?? null ) === 'stdout' ? STDERR : STDOUT;
        $reprint_progress_stream_is_tty = reprint_stream_is_terminal($reprint_progress_stream);
        $reprint_uses_terminal_progress = $reprint_progress_output_mode === 'tty'
            || ( $reprint_progress_output_mode === 'auto' && $reprint_progress_stream_is_tty );
        $error_code = isset($client) ? $client->last_error_code : null;
        if ($reprint_uses_terminal_progress && empty($options['verbose'])) {
            fwrite(STDERR, ( $command === 'files-diff' ? '' : "\n" ) . "Error: " . TerminalProgress::escape_text($e->getMessage()) . "\n");
        } else {
            $error = [
                "error" => $e->getMessage(),
                "error_code" => $error_code,
                "exception" => get_class($e),
                "file" => $e->getFile(),
                "line" => $e->getLine(),
            ] + ( isset($client) ? $client->get_error_details($e) : [] );
            $json = json_encode($error, JSON_INVALID_UTF8_SUBSTITUTE);
            fwrite(STDERR, $json . "\n");
        }
        $reprint_exit_code = $e instanceof RetryLaterException ? 3 : 1;
        $GLOBALS['REPRINT_PULL_EXIT_CODE'] = $reprint_exit_code;
        reprint_write_command_report($command, (int) $GLOBALS['REPRINT_PULL_EXIT_CODE'], $options, $client ?? null, $e);
        if (!defined('EXIT_AFTER_PULL') || EXIT_AFTER_PULL) {
            exit( (int) $reprint_exit_code );
        }
        // When EXIT_AFTER_PULL is false we still want the embedder
        // to see the failure — re-throw so its try/catch around
        // `include $phar` can surface a proper `{type:'error'}` event.
        throw $e;
    } finally {
        if (isset($reprint_process_lock)) {
            $reprint_process_lock->close();
        }
    }
}
