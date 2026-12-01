<?php

namespace Reprint\Importer;

use InvalidArgumentException;
use Reprint\Importer\Database\DatabaseConnection;
use Reprint\Importer\Database\PdoDatabaseConnection;
use WordPress\DataLiberation\URL\WPURL;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI errors, never HTML.
// phpcs:disable WordPress.PHP.DevelopmentFunctions.error_log_var_export -- PHP literals written to wp-config.php, not diagnostic output.

/** Turns the selected core records into a single site under the selected site's table prefix. */
class MultisiteTarget {

    /**
     * Source fields checked when the preflight response is received.
     * Site 7 in network 1 with base_prefix=network_ uses network_7_posts.
     *
     * @var array
     */
    private $source;
    /** @var string */
    private $target_url;

    /**
     * The importer checks source metadata at preflight and target choices at
     * the command boundary. This object does not parse or validate user input.
     *
     * @param array $source {
     *     Selected source site.
     *
     *     @type int    $site_id Selected site ID.
     *     @type int    $network_id Source network ID used to read its settings.
     *     @type string $base_prefix Network table prefix.
     *     @type string $home_url Selected home URL.
     *     @type string $site_url Selected WordPress URL.
     *     @type string $content_url Shared content URL.
     *     @type string $uploads_url Selected media URL.
     *     @type string $network_content_url Shared network content URL.
     * }
     * @param string $target_url Parsed HTTP(S) origin, without a trailing slash.
     */
    public function __construct(array $source, string $target_url)
    {
        $this->source = $source;
        $this->target_url = $target_url;
    }

    /**
     * Map selected pages, media and shared code to the target.
     *
     * The map uses only the selected site's URL fields, never a list of sites.
     * A link to news.network.test does not match shop.network.test. The rewriter
     * separately checks the saved child-site path set before replacing a base.
     * Selecting network.test/ can then keep /news remote when it is another
     * site, without adding a full rewrite rule for every child site.
     */
    public function get_url_mapping(): array
    {
        $source = $this->source;
        // The first mapping supplies the base for relative links.
        $mapping = [rtrim($source['home_url'], '/') => $this->target_url];
        // For a /shop source, /sibling must become an absolute source link;
        // leaving it relative would point at the target host after migration.
        // The more specific /shop rule still moves selected pages. A root
        // source needs no fallback. Adding one could hide its replacement when
        // parsing changes the host spelling (café.test becomes xn--caf-dma.test).
        $source_home_url = WPURL::parse($source['home_url']);
        if ($source_home_url->pathname !== '/') {
            foreach ($this->get_http_url_variants($source_home_url->origin) as $origin) {
                $mapping[$origin] = $origin;
            }
        }
        foreach (array_unique([$source['content_url'], $source['network_content_url']]) as $content_url) {
            foreach ($this->get_http_url_variants($content_url) as $content_url_variant) {
                $mapping[$content_url_variant] = $this->target_url . '/wp-content';
                // Shared code moves, but unselected media below it stays remote.
                // Site 7: keep uploads/, then move only uploads/sites/7 below.
                // Site 1: move uploads/, but keep its nested sites/ directory.
                // These two prefixes cover every site without listing site IDs.
                $preserved_uploads = $content_url_variant . '/uploads' . ( $source['site_id'] === 1 ? '/sites' : '' );
                $mapping[$preserved_uploads] = $preserved_uploads;
                $selected_uploads = $content_url_variant . '/uploads' . ( $source['site_id'] === 1 ? '' : '/sites/' . $source['site_id'] );
                $mapping[$selected_uploads] = $this->target_url . '/' . $this->get_upload_path();
            }
        }
        foreach ([
            $source['uploads_url'] => $this->target_url . '/' . $this->get_upload_path(),
            $source['site_url'] => $this->target_url,
            $source['home_url'] => $this->target_url,
        ] as $source_url => $target_url) {
            foreach ($this->get_http_url_variants($source_url) as $source_url_variant) {
                $mapping[$source_url_variant] = $target_url;
            }
        }
        return $mapping;
    }

    /** The target listener must use this URL, not a preserved sibling URL. */
    public function get_site_url(): string
    {
        return $this->target_url;
    }

    /**
     * Idempotent cleanup: SQL import has completed, but WordPress has not booted yet.
     *
     * @param string|null $site_admin Imported login to grant administrator access,
     *     or null to leave imported roles unchanged.
     */
    public function configure_database(DatabaseConnection $database, ?string $site_admin): void
    {
        $source = $this->source;
        $base_prefix = $source['base_prefix'];
        $site_prefix = self::get_site_table_prefix($base_prefix, $source['site_id']);
        // A single site reads $table_prefix . 'users', so site 7's users move
        // from network_users to network_7_users. The main site's prefix is
        // already the network prefix. A network_users table can only come from
        // this import: an earlier cleanup moved its own copy away. On a rerun
        // into the same target, the earlier network_7_users is stale; replace
        // it. After a completed move, a replayed cleanup finds no network_users
        // and leaves the site's tables alone.
        if ($site_prefix !== $base_prefix) {
            $existing_tables = [];
            $tables = $database->query('SHOW TABLES');
            $table_name = $tables->fetchColumn();
            while ($table_name !== false) {
                $existing_tables[$table_name] = true;
                $table_name = $tables->fetchColumn();
            }
            $tables->closeCursor();
            $moves = [];
            foreach (['users', 'usermeta'] as $suffix) {
                if (isset($existing_tables[$base_prefix . $suffix])) {
                    $moves[$base_prefix . $suffix] = $site_prefix . $suffix;
                }
            }
            if ($moves !== []) {
                if ($database->inTransaction()) {
                    $database->commit();
                }
                if ($database instanceof PdoDatabaseConnection && $database->uses_sqlite()) {
                    // The SQLite translator rejects RENAME TABLE and silently
                    // ignores ALTER TABLE ... RENAME TO. Copy each table under
                    // its new name instead. SQLite DDL is transactional, so a
                    // stopped process leaves either both names or neither.
                    $database->beginTransaction();
                    foreach ($moves as $from => $to) {
                        $database->exec("DROP TABLE IF EXISTS `{$to}`");
                        $definition = (string) $database->query("SHOW CREATE TABLE `{$from}`")->fetchColumn(1);
                        $source_name = "CREATE TABLE `{$from}`";
                        if (strpos($definition, $source_name) !== 0) {
                            throw new \RuntimeException("SHOW CREATE TABLE `{$from}` did not start with {$source_name}; received: " . substr($definition, 0, 100));
                        }
                        $database->exec("CREATE TABLE `{$to}`" . substr($definition, strlen($source_name)));
                        $database->exec("INSERT INTO `{$to}` SELECT * FROM `{$from}`");
                        $database->exec("DROP TABLE `{$from}`");
                    }
                    $database->commit();
                } else {
                    // MySQL commits the DROP before the RENAME runs. A process
                    // stopped between them leaves network_users in place, so
                    // the replayed cleanup renames it. One RENAME TABLE moves
                    // both tables atomically.
                    $database->exec('DROP TABLE IF EXISTS `' . implode('`, `', $moves) . '`');
                    $renames = [];
                    foreach ($moves as $from => $to) {
                        $renames[] = "`{$from}` TO `{$to}`";
                    }
                    $database->exec('RENAME TABLE ' . implode(', ', $renames));
                }
            }
        }
        if ($site_admin !== null) {
            $user = $database->query(
                "SELECT ID FROM `{$site_prefix}users` WHERE user_login = ?",
                [$site_admin]
            )->fetch(\PDO::FETCH_ASSOC);
            if (!$user) {
                throw new InvalidArgumentException('The requested site administrator was not imported: ' . $site_admin . '. Choose a member or content author of the selected site.');
            }

            // Capability keys already use the selected table prefix. Add the explicit
            // administrator grant without removing this user's roles or direct caps.
            $row = $database->query("SELECT meta_value FROM `{$site_prefix}usermeta` WHERE user_id = ? AND meta_key = ?", [
                $user['ID'], $site_prefix . 'capabilities',
            ])->fetch(\PDO::FETCH_NUM);
            $capabilities = $row ? @unserialize($row[0], ['allowed_classes' => false]) : [];
            if (!is_array($capabilities)) {
                throw new InvalidArgumentException('The imported site administrator capabilities are not a serialized array: ' . $site_admin . '.');
            }
            $capabilities['administrator'] = true;
            foreach (['capabilities' => serialize($capabilities), 'user_level' => '10'] as $suffix => $value) {
                $key = $site_prefix . $suffix;
                $exists = $database->query("SELECT 1 FROM `{$site_prefix}usermeta` WHERE user_id = ? AND meta_key = ?", [$user['ID'], $key])->fetchColumn();
                if ($exists !== false) {
                    $database->execute("UPDATE `{$site_prefix}usermeta` SET meta_value = ? WHERE user_id = ? AND meta_key = ?", [$value, $user['ID'], $key]);
                } else {
                    $database->execute("INSERT INTO `{$site_prefix}usermeta` (user_id, meta_key, meta_value) VALUES (?, ?, ?)", [$user['ID'], $key, $value]);
                }
            }
        }
        foreach ([
            'home' => $this->target_url,
            'siteurl' => $this->target_url,
            // Single-site defaults otherwise drop the source /sites/7 media suffix.
            'upload_path' => $this->get_upload_path(),
            'upload_url_path' => $this->target_url . '/' . $this->get_upload_path(),
        ] as $name => $value) {
            $database->execute("DELETE FROM `{$site_prefix}options` WHERE option_name = ?", [$name]);
            $database->execute("INSERT INTO `{$site_prefix}options` (option_name, option_value, autoload) VALUES (?, ?, 'yes')", [$name, $value]);
        }
        // get_locale() falls back to the network only when the site has no
        // WPLANG row. An existing empty string is an explicit English choice.
        $database->execute("INSERT INTO `{$site_prefix}options` (option_name, option_value, autoload)
            SELECT 'WPLANG', meta_value, 'yes' FROM `{$base_prefix}sitemeta`
            WHERE site_id = ? AND meta_key = 'WPLANG'
            AND NOT EXISTS (SELECT 1 FROM `{$site_prefix}options` WHERE option_name = 'WPLANG') LIMIT 1", [$source['network_id']]);
        // The Reprint plugin and its credentials never enter the selected file
        // tree. Merge network activation keys and ordinary activation values into
        // the single-site list, excluding Reprint from both. Keep source network
        // rows available so cleanup can be replayed after process death.
        $active_plugins = [];
        $site_plugins_exist = false;
        foreach ([
            ["{$base_prefix}sitemeta", 'meta_value', "site_id = ? AND meta_key = 'active_sitewide_plugins'", [$source['network_id']], true],
            ["{$site_prefix}options", 'option_value', "option_name = 'active_plugins'", [], false],
        ] as [$table, $column, $where, $params, $network]) {
            $row = $database->query("SELECT `{$column}` FROM `{$table}` WHERE {$where}", $params)->fetch(\PDO::FETCH_NUM);
            if (!$network) {
                $site_plugins_exist = $row !== false;
            }
            $plugins = $row ? @unserialize($row[0], ['allowed_classes' => false]) : [];
            if (!is_array($plugins)) {
                throw new InvalidArgumentException('The imported plugin activation list is not a serialized array: ' . $table . '.');
            }
            $plugins = $network ? array_keys($plugins) : array_values($plugins);
            // WordPress sorts network plugins and loads them before site plugins.
            if ($network) {
                sort($plugins);
            }
            foreach ($plugins as $basename) {
                if (is_string($basename) && !in_array(strtok($basename, '/'), ['reprint-server', 'reprint-exporter', 'reprint-server-wp'], true)) {
                    $active_plugins[] = $basename;
                }
            }
        }
        $active_plugins = array_values(array_unique($active_plugins));
        // Replace the list atomically: deleting it first loses site-only plugins
        // if the process stops before the insert and cleanup runs again.
        if ($site_plugins_exist) {
            $database->execute("UPDATE `{$site_prefix}options` SET option_value = ? WHERE option_name = 'active_plugins'", [serialize($active_plugins)]);
        } else {
            $database->execute("INSERT INTO `{$site_prefix}options` (option_name, option_value, autoload) VALUES ('active_plugins', ?, 'yes')", [serialize($active_plugins)]);
        }
        if ($database->inTransaction()) {
            $database->commit();
        }
    }

    /**
     * Build a standalone target configuration with new login salts.
     *
     * @param array $target {
     *     Target connection. SQLite is loaded by the existing runtime manifest.
     *
     *     @type string $db Database name.
     *     @type string $user MySQL database user; absent for SQLite.
     *     @type string $pass MySQL database password; absent for SQLite.
     *     @type string $host MySQL database host; absent for SQLite.
     *     @type int $port MySQL database port; absent for SQLite.
     * }
     */
    public function get_wp_config(array $target): string
    {
        $constants = [
            'DB_NAME' => $target['db'], 'DB_USER' => $target['user'] ?? '', 'DB_PASSWORD' => $target['pass'] ?? '',
            'DB_HOST' => ( $target['host'] ?? 'localhost' ) . ( ( $target['port'] ?? 3306 ) === 3306 ? '' : ':' . $target['port'] ),
            'DB_CHARSET' => 'utf8mb4', 'DB_COLLATE' => '',
        ];
        foreach (['AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT'] as $name) {
            $constants[$name] = bin2hex(random_bytes(32));
        }
        $php = "<?php\n// One selected site, under its source table prefix.\n";
        foreach ($constants as $name => $value) {
            $php .= "if (!defined(" . var_export($name, true) . ")) { define(" . var_export($name, true) . ", " . var_export($value, true) . "); }\n";
        }
        $site_prefix = self::get_site_table_prefix($this->source['base_prefix'], $this->source['site_id']);
        return $php . '$table_prefix = ' . var_export($site_prefix, true) . ";\n"
            . "if (!defined('ABSPATH')) { define('ABSPATH', __DIR__ . '/'); }\n"
            . "require_once ABSPATH . 'wp-settings.php';\n";
    }

    /**
     * Match WordPress's source table names and its saved role and capability keys.
     *
     * @param string $base_prefix Network table prefix.
     * @param int    $site_id Selected site ID.
     */
    public static function get_site_table_prefix(string $base_prefix, int $site_id): string
    {
        return $base_prefix . ( $site_id === 1 ? '' : $site_id . '_' );
    }

    /**
     * Stored content may use either scheme after a source switches to HTTPS.
     *
     * @return string[] Both schemes with the source's scheme first.
     */
    private function get_http_url_variants(string $url): array
    {
        $url = rtrim($url, '/');
        $alternate_url = strncasecmp($url, 'https://', 8) === 0
            ? 'http://' . substr($url, 8)
            : 'https://' . substr($url, 7);
        return [$url, $alternate_url];
    }

    /** Keep the source media layout after leaving the network. */
    private function get_upload_path(): string
    {
        return 'wp-content/uploads' . ( $this->source['site_id'] === 1 ? '' : '/sites/' . $this->source['site_id'] );
    }
}
