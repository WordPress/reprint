<?php

namespace WordPress\Reprint\Server\Plugin;

use WordPress\Reprint\Server\Utils;

if (!defined('ABSPATH') || !defined('WP_CLI') || !WP_CLI) {
    return;
}

/** Shell adapter for the WordPress configuration operations. */
class CliCommands {
    /**
     * Show access configuration without revealing credentials.
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : Output format.
     * ---
     * default: table
     * options:
     *   - table
     *   - json
     * ---
     *
     * @param string[] $arguments Unused positional arguments.
     * @param array $options {
     *     Output options.
     *     @type string $format Table or JSON; defaults to table.
     * }
     */
    public function status(array $arguments, array $options): void {
        $format = $options['format'] ?? 'table';
        $runtime_available = require_server_runtime();
        $configuration = get_configuration_state();
        $connection_token = get_connection_token();
        $status = [
            'api_url' => home_url('?reprint-api'),
            'required_scheme' => $configuration['required_scheme'],
            'is_configured' => $configuration['is_configured'],
            'has_connection_token' => $connection_token !== null && $connection_token !== '',
            'has_public_keys_file' => $configuration['has_public_keys_file'],
            'has_connection_token_file' => $configuration['has_connection_token_file'],
            'runtime_available' => $runtime_available,
        ];
        if ($format === 'json') {
            $json = wp_json_encode($status);
            if ($json === false) {
                \WP_CLI::error(__('Failed to encode the Reprint access configuration as JSON.', 'reprint'));
            }
            \WP_CLI::line($json);
            return;
        }
        $rows = [];
        foreach ($status as $field => $value) {
            $rows[] = ['field' => $field, 'value' => is_bool($value) ? ( $value ? 'yes' : 'no' ) : $value];
        }
        \WP_CLI\Utils\format_items($format, $rows, ['field', 'value']);
    }

    /**
     * Authorize a client's public key and print its key ID.
     *
     * ## OPTIONS
     *
     * <public-key>
     * : Migration Token or PEM public key. Use - to read from stdin.
     *
     * @param string[] $arguments Public key, or - for stdin.
     */
    public function key_add(array $arguments): void {
        $result = enroll_public_key($this->read_input($arguments[0]));
        $this->check_result($result, __('Failed to save the Migration Token.', 'reprint'));
        $key_id = get_last_enrolled_key_id();
        if ($key_id === null) {
            \WP_CLI::error(__('The Migration Token was saved, but its ID is unavailable. Run "wp reprint key list" to find it.', 'reprint'));
        }
        \WP_CLI::line($key_id);
    }

    /**
     * List enrolled key IDs and enrollment dates.
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : Output format. JSON and CSV keep Unix timestamps; 0 means unknown.
     * ---
     * default: table
     * options:
     *   - table
     *   - json
     *   - csv
     *   - yaml
     *   - count
     * ---
     *
     * @param string[] $arguments Unused positional arguments.
     * @param array $options {
     *     Output options.
     *     @type string $format WP-CLI output format; defaults to table.
     * }
     */
    public function key_list(array $arguments, array $options): void {
        $this->require_runtime();
        $format = $options['format'] ?? 'table';
        $rows = [];
        foreach (get_enrolled_public_keys() as $entry) {
            $rows[] = [
                'key_id' => $entry['key_id'],
                'added_at' => $format === 'table'
                    ? ( $entry['added_at'] === 0 ? 'unknown' : gmdate('Y-m-d H:i:s', $entry['added_at']) . ' UTC' )
                    : $entry['added_at'],
            ];
        }
        \WP_CLI\Utils\format_items($format, $rows, ['key_id', 'added_at']);
    }

    /**
     * Remove an enrolled public key.
     *
     * ## OPTIONS
     *
     * <key-id>
     * : Key ID reported by wp reprint key list.
     *
     * @param string[] $arguments Key ID to remove.
     */
    public function key_remove(array $arguments): void {
        $result = remove_public_key($arguments[0]);
        $this->check_result($result, __('Failed to remove the Migration Token.', 'reprint'));
        \WP_CLI::success(__('Migration Token removed.', 'reprint'));
    }

    /**
     * Store a client-supplied HMAC connection token.
     *
     * Storing a token does not change the required authentication scheme.
     *
     * ## OPTIONS
     *
     * <token>
     * : Connection token. Use - to read from stdin without shell-history exposure.
     *
     * @param string[] $arguments Token, or - for stdin.
     */
    public function token_set(array $arguments): void {
        $this->require_writable_token();
        $connection_token = $this->read_input($arguments[0]);
        if ($arguments[0] === '-') {
            $connection_token = preg_replace('/\r?\n\z/', '', $connection_token);
        }
        if ($connection_token === '') {
            \WP_CLI::error(__('The connection token is empty. Supply a token, or use "wp reprint token remove" to remove access.', 'reprint'));
        }
        if (preg_match('/[\x00-\x1f\x7f]/', $connection_token) || sanitize_text_field($connection_token) !== $connection_token) {
            \WP_CLI::error(__('The connection token must be a single line without control characters, surrounding whitespace, or text that WordPress sanitization would change. Supply the unchanged token from your client.', 'reprint'));
        }
        $result = change_connection_token($connection_token);
        $this->check_result($result, __('Failed to save the connection token.', 'reprint'));
        \WP_CLI::success($result === 'unchanged'
            ? __('Connection token was already up to date.', 'reprint')
            : __('Connection token saved.', 'reprint'));
    }

    /**
     * Generate and store a connection token, then print it once.
     *
     * Storing a token does not change the required authentication scheme.
     * Anyone with the printed token can authenticate on an HMAC host.
     */
    public function token_generate(): void {
        $this->require_writable_token();
        $this->require_runtime();
        try {
            $connection_token = bin2hex(Utils::generate_random_bytes(32));
        } catch (\Exception $exception) {
            \WP_CLI::error(sprintf(
                /* translators: %s: secure random-byte generator error. */
                __('Failed to generate a connection token: %s', 'reprint'),
                $exception->getMessage()
            ));
        }
        $result = change_connection_token($connection_token);
        $this->check_result($result, __('Failed to save the connection token.', 'reprint'));
        \WP_CLI::line($connection_token);
    }

    /** Remove the stored connection token. */
    public function token_remove(): void {
        $this->require_writable_token();
        $result = change_connection_token('');
        $this->check_result($result, __('Failed to remove the connection token.', 'reprint'));
        \WP_CLI::success($result === 'unchanged'
            ? __('Connection token was already removed.', 'reprint')
            : __('Connection token removed.', 'reprint'));
    }

    private function read_input(string $value): string {
        if ($value !== '-') {
            return $value;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the process's stdin, not an HTTP resource.
        $input = @file_get_contents('php://stdin');
        if ($input === false) {
            \WP_CLI::error(__('Failed to read stdin. Pipe the public key or connection token into this command and try again.', 'reprint'));
        }
        return $input;
    }

    private function require_writable_token(): void {
        if (has_connection_token_file()) {
            \WP_CLI::error(__('secret.php is active. Edit that file to change the connection token, or remove it to manage the stored token with WP-CLI.', 'reprint'));
        }
    }

    private function require_runtime(): void {
        if (!require_server_runtime()) {
            \WP_CLI::error(__('The Reprint Server runtime is missing. Run composer install in the plugin directory or reinstall the release package.', 'reprint'));
        }
    }

    private function check_result(string $result, string $storage_failure): void {
        if ($result === 'saved' || $result === 'unchanged') {
            return;
        }
        $errors = [
            'invalid' => __('That is not a usable Migration Token. Copy the Migration Token from your client and paste it here.', 'reprint'),
            'no_openssl' => __('This host cannot read Migration Tokens because the OpenSSL extension is missing. Clients authenticate with the connection token here.', 'reprint'),
            'duplicate' => __('That Migration Token is already enrolled. Run "wp reprint key list" to find its ID.', 'reprint'),
            'unknown' => __('That Migration Token is not enrolled. Run "wp reprint key list" to find an enrolled ID.', 'reprint'),
            'file_override' => __('public-keys.php is active. Edit that file to change enrolled Migration Tokens.', 'reprint'),
            'runtime_missing' => __('The Reprint Server runtime is missing. Run composer install in the plugin directory or reinstall the release package.', 'reprint'),
            'storage_failure' => $storage_failure . ' ' . __('Check database write access and try again.', 'reprint'),
        ];
        \WP_CLI::error($errors[$result] ?? sprintf(
            /* translators: %s: configuration-operation result. */
            __('Reprint returned an unexpected configuration result: %s.', 'reprint'),
            $result
        ));
    }
}

$reprint_cli_commands = new CliCommands();
\WP_CLI::add_command('reprint status', [$reprint_cli_commands, 'status']);
\WP_CLI::add_command('reprint key add', [$reprint_cli_commands, 'key_add']);
\WP_CLI::add_command('reprint key list', [$reprint_cli_commands, 'key_list']);
\WP_CLI::add_command('reprint key remove', [$reprint_cli_commands, 'key_remove']);
\WP_CLI::add_command('reprint token set', [$reprint_cli_commands, 'token_set']);
\WP_CLI::add_command('reprint token generate', [$reprint_cli_commands, 'token_generate']);
\WP_CLI::add_command('reprint token remove', [$reprint_cli_commands, 'token_remove']);
