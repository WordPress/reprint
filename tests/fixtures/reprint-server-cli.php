<?php

// phpcs:disable Universal.Namespaces,Universal.Files.SeparateFunctionsFromOO,Generic.Files.OneObjectStructurePerFile -- One isolated subprocess supplies the WordPress, WP-CLI, and configuration APIs.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound,WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound,WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound,WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound,Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Framework test stubs retain their real names and signatures.

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('WP_CLI', true);
    $GLOBALS['reprint_cli_input'] = json_decode(getenv('REPRINT_CLI_TEST_INPUT'), true);
    $GLOBALS['reprint_cli_settings'] = $GLOBALS['reprint_cli_input']['settings'];

    class WP_CLI {
        public static function add_command($name, $callback): void {}
        public static function line($message): void {
            fwrite(STDOUT, $message . "\n");
        }
        public static function success($message): void {
            self::line('Success: ' . $message);
        }
        public static function error($message): void {
            fwrite(STDERR, 'Error: ' . $message . "\n");
            exit(1);
        }
    }
    function __($message, $domain = '') {
        return $message;
    }
    function home_url($path) {
        return 'https://example.test/' . $path;
    }
    function wp_json_encode($value) {
        return json_encode($value);
    }
    function sanitize_text_field($value) {
        return trim(strip_tags($value));
    }
}

namespace WP_CLI\Utils {
    function format_items($format, $items, $fields) {
        \WP_CLI::line(json_encode(['format' => $format, 'items' => $items, 'fields' => $fields]));
    }
}

namespace WordPress\Reprint\Server {
    class Utils {
        public static function generate_random_bytes($length) {
            if (!empty($GLOBALS['reprint_cli_settings']['random_failure'])) {
                throw new \RuntimeException('The PHP runtime has no cryptographically secure random-byte source.');
            }
            return str_repeat('a', $length);
        }
    }
}

namespace WordPress\Reprint\Server\Plugin {
    function require_server_runtime() {
        return $GLOBALS['reprint_cli_settings']['runtime'] ?? true;
    }
    function has_connection_token_file() {
        return $GLOBALS['reprint_cli_settings']['token_file'] ?? false;
    }
    function get_connection_token() {
        return $GLOBALS['reprint_cli_settings']['effective_token'] ?? 'effective-secret';
    }
    function get_configuration_state() {
        return [
            'stored_connection_token' => 'stored-secret',
            'is_configured' => false,
            'has_connection_token_file' => has_connection_token_file(),
            'has_public_keys_file' => false,
            'required_scheme' => 'key',
            'enrolled_keys' => get_enrolled_public_keys(),
            'push_enabled' => true,
        ];
    }
    function get_enrolled_public_keys() {
        return [['key_id' => '0123456789abcdef', 'added_at' => 0, 'public_key' => 'public-material', 'push' => true]];
    }
    function enroll_public_key($value) {
        file_put_contents(getenv('REPRINT_CLI_TEST_RECORD'), json_encode(['operation' => 'enroll', 'value' => $value]));
        return $GLOBALS['reprint_cli_settings']['result'] ?? 'saved';
    }
    function get_last_enrolled_key_id() {
        return '0123456789abcdef';
    }
    function remove_public_key($value) {
        file_put_contents(getenv('REPRINT_CLI_TEST_RECORD'), json_encode(['operation' => 'remove', 'value' => $value]));
        return $GLOBALS['reprint_cli_settings']['result'] ?? 'saved';
    }
    function change_connection_token($value) {
        file_put_contents(getenv('REPRINT_CLI_TEST_RECORD'), json_encode(['operation' => 'token', 'value' => $value]));
        return $GLOBALS['reprint_cli_settings']['result'] ?? 'saved';
    }
}

namespace {
    require __DIR__ . '/../../reprint-server-wp/wordpress/cli.php';
    $reprint_commands = new \WordPress\Reprint\Server\Plugin\CliCommands();
    $reprint_input = $GLOBALS['reprint_cli_input'];
    if (!empty($GLOBALS['reprint_cli_settings']['stdin_failure'])) {
        stream_wrapper_unregister('php');
    }
    $reprint_commands->{$reprint_input['method']}($reprint_input['arguments'], $reprint_input['options']);
}
