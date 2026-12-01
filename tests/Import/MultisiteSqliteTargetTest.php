<?php

use PHPUnit\Framework\TestCase;
use Reprint\Importer\Database\PdoDatabaseConnection;
use Reprint\Importer\MultisiteTarget;

require_once __DIR__ . '/../../packages/reprint-client/bin/reprint-client';
require_once __DIR__ . '/../../lib/sqlite-database-integration/packages/mysql-on-sqlite/src/load.php';

final class MultisiteSqliteTargetTest extends TestCase {
    public function test_cleanup_uses_the_existing_sqlite_connection_and_can_run_twice(): void
    {
        $pdo = new WP_PDO_MySQL_On_SQLite('mysql-on-sqlite:path=:memory:;dbname=target');
        $database = new PdoDatabaseConnection($pdo, $pdo->get_connection()->get_pdo());
        $target = new MultisiteTarget(['site_id'=>7, 'network_id'=>1, 'base_prefix'=>'wp_'], 'http://target.test');
        foreach ([
            'CREATE TABLE wp_users (ID bigint PRIMARY KEY, user_login varchar(60))',
            "INSERT INTO wp_users VALUES (1,'alice')",
            'CREATE TABLE wp_usermeta (umeta_id bigint AUTO_INCREMENT PRIMARY KEY, user_id bigint, meta_key varchar(255), meta_value longtext)',
            'CREATE TABLE wp_sitemeta (meta_id bigint AUTO_INCREMENT PRIMARY KEY, site_id bigint, meta_key varchar(255), meta_value longtext)',
            "INSERT INTO wp_sitemeta (site_id,meta_key,meta_value) VALUES (1,'active_sitewide_plugins','a:0:{}'),(1,'WPLANG','pl_PL')",
            'CREATE TABLE wp_7_options (option_id bigint AUTO_INCREMENT PRIMARY KEY, option_name varchar(191) UNIQUE, option_value longtext, autoload varchar(20))',
            "INSERT INTO wp_7_options (option_name,option_value,autoload) VALUES ('active_plugins','a:0:{}','yes')",
        ] as $sql) {
            $pdo->exec($sql);
        }
        $database->execute("UPDATE wp_sitemeta SET meta_value=? WHERE meta_key='active_sitewide_plugins'", [serialize(['network.php' => 1])]);
        $database->execute("UPDATE wp_7_options SET option_value=? WHERE option_name='active_plugins'", [serialize(['site.php'])]);
        $target->configure_database($database, 'alice');
        $target->configure_database($database, 'alice');
        $this->assertSame('pl_PL', $database->query("SELECT option_value FROM wp_7_options WHERE option_name='WPLANG'")->fetchColumn());
        $this->assertSame(['wp_7_options', 'wp_7_usermeta', 'wp_7_users', 'wp_sitemeta'], $this->table_names($database));
        $this->assertSame(2, (int) $database->query('SELECT COUNT(*) FROM wp_7_usermeta')->fetchColumn());
        $this->assertSame('alice', $database->query('SELECT user_login FROM wp_7_users WHERE ID=1')->fetchColumn());
        $this->assertSame(['network.php', 'site.php'], unserialize($database->query("SELECT option_value FROM wp_7_options WHERE option_name='active_plugins'")->fetchColumn()));
        $this->assertSame('wp-content/uploads/sites/7', $database->query("SELECT option_value FROM wp_7_options WHERE option_name='upload_path'")->fetchColumn());
        $database->execute("UPDATE wp_7_options SET option_value='' WHERE option_name='WPLANG'");
        $target->configure_database($database, 'alice');
        $this->assertSame('', $database->query("SELECT option_value FROM wp_7_options WHERE option_name='WPLANG'")->fetchColumn());
        $database->execute("DELETE FROM wp_7_options WHERE option_name='active_plugins'");
        $target->configure_database($database, 'alice');
        $this->assertSame(['network.php'], unserialize($database->query("SELECT option_value FROM wp_7_options WHERE option_name='active_plugins'")->fetchColumn()));
        $database->close();
    }

    /** A rerun replaces the users which an earlier import moved under the site prefix. */
    public function test_rerun_replaces_site_users_from_an_earlier_import(): void
    {
        [$pdo, $database] = $this->sqlite_target();
        $target = new MultisiteTarget(['site_id'=>7, 'network_id'=>1, 'base_prefix'=>'wp_'], 'http://target.test');
        $this->create_selected_site($pdo, 'earlier');
        $target->configure_database($database, 'earlier');
        // The next dump recreates the network tables; the earlier site tables remain.
        $this->create_selected_site($pdo, 'current');
        $target->configure_database($database, null);
        $this->assertSame(['wp_7_options', 'wp_7_usermeta', 'wp_7_users', 'wp_sitemeta'], $this->table_names($database));
        $this->assertSame(['current'], $database->query('SELECT user_login FROM wp_7_users')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame(['wp_7_capabilities'], $database->query('SELECT meta_key FROM wp_7_usermeta')->fetchAll(PDO::FETCH_COLUMN));
        // Copied tables keep their keys and continue the source AUTO_INCREMENT sequence.
        $database->execute("INSERT INTO wp_7_usermeta (user_id, meta_key, meta_value) VALUES (1, 'nickname', 'current')");
        $this->assertSame([40, 41], array_map('intval', $database->query('SELECT umeta_id FROM wp_7_usermeta ORDER BY umeta_id')->fetchAll(PDO::FETCH_COLUMN)));
        $database->close();
    }

    /** The main site's tables already use the network prefix, so nothing moves. */
    public function test_main_site_keeps_network_user_tables(): void
    {
        [$pdo, $database] = $this->sqlite_target();
        foreach ([
            'CREATE TABLE wp_users (ID bigint PRIMARY KEY, user_login varchar(60))',
            "INSERT INTO wp_users VALUES (1,'alice')",
            'CREATE TABLE wp_usermeta (umeta_id bigint AUTO_INCREMENT PRIMARY KEY, user_id bigint, meta_key varchar(255), meta_value longtext)',
            'CREATE TABLE wp_sitemeta (meta_id bigint AUTO_INCREMENT PRIMARY KEY, site_id bigint, meta_key varchar(255), meta_value longtext)',
            'CREATE TABLE wp_options (option_id bigint AUTO_INCREMENT PRIMARY KEY, option_name varchar(191) UNIQUE, option_value longtext, autoload varchar(20))',
        ] as $sql) {
            $pdo->exec($sql);
        }
        $target = new MultisiteTarget(['site_id'=>1, 'network_id'=>1, 'base_prefix'=>'wp_'], 'http://target.test');
        $target->configure_database($database, 'alice');
        $this->assertSame(['wp_options', 'wp_sitemeta', 'wp_usermeta', 'wp_users'], $this->table_names($database));
        $this->assertSame('10', $database->query("SELECT meta_value FROM wp_usermeta WHERE meta_key='wp_user_level'")->fetchColumn());
        $database->close();
    }

    public function test_target_lock_excludes_another_import_and_close_releases_it(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'sqlite-target-');
        $first = new PdoDatabaseConnection(new PDO('sqlite:' . $path));
        $second = new PdoDatabaseConnection(new PDO('sqlite:' . $path));
        try {
            $first->lock_sqlite_database();
            try {
                $second->lock_sqlite_database();
                $this->fail('Two imports must not write the same SQLite target.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('Another Reprint import', $error->getMessage());
            }
            $first->close();
            $first->close();
            $second->lock_sqlite_database();
            $second->exec('CREATE TABLE resumed (id INTEGER)');
            $this->assertTrue(file_exists($path . '.reprint-import.lock'));
        } finally {
            $first->close();
            $second->close();
            unlink($path);
            unlink($path . '.reprint-import.lock');
        }
    }

    public function test_sqlite_config_uses_the_site_prefix_without_mysql_credentials(): void
    {
        $target = new MultisiteTarget(['site_id'=>7, 'network_id'=>1, 'base_prefix'=>'wp_'], 'http://target.test');
        $config = $target->get_wp_config(['engine'=>'sqlite', 'db'=>'target', 'sqlite_path'=>'/tmp/target.sqlite']);
        $this->assertStringContainsString("\$table_prefix = 'wp_7_';", $config);
        $this->assertStringNotContainsString('CUSTOM_USER', $config);
        $this->assertStringContainsString("define('DB_NAME', 'target')", $config);
        $this->assertStringNotContainsString('MULTISITE', $config);
    }

    /** @return array{0: WP_PDO_MySQL_On_SQLite, 1: PdoDatabaseConnection} */
    private function sqlite_target(): array
    {
        $pdo = new WP_PDO_MySQL_On_SQLite('mysql-on-sqlite:path=:memory:;dbname=target');
        return [$pdo, new PdoDatabaseConnection($pdo, $pdo->get_connection()->get_pdo())];
    }

    /** Creates the tables a selected-site dump for site 7 leaves before cleanup. */
    private function create_selected_site(WP_PDO_MySQL_On_SQLite $pdo, string $login): void
    {
        foreach ([
            'DROP TABLE IF EXISTS wp_users, wp_usermeta, wp_sitemeta, wp_7_options',
            'CREATE TABLE wp_users (ID bigint PRIMARY KEY, user_login varchar(60), UNIQUE KEY user_login_key (user_login))',
            "INSERT INTO wp_users VALUES (1,'{$login}')",
            'CREATE TABLE wp_usermeta (umeta_id bigint AUTO_INCREMENT PRIMARY KEY, user_id bigint, meta_key varchar(255), meta_value longtext, KEY user_id (user_id)) AUTO_INCREMENT=40',
            "INSERT INTO wp_usermeta (user_id,meta_key,meta_value) VALUES (1,'wp_7_capabilities','a:0:{}')",
            'CREATE TABLE wp_sitemeta (meta_id bigint AUTO_INCREMENT PRIMARY KEY, site_id bigint, meta_key varchar(255), meta_value longtext)',
            'CREATE TABLE wp_7_options (option_id bigint AUTO_INCREMENT PRIMARY KEY, option_name varchar(191) UNIQUE, option_value longtext, autoload varchar(20))',
        ] as $sql) {
            $pdo->exec($sql);
        }
    }

    /** @return string[] Target table names in byte order. */
    private function table_names(PdoDatabaseConnection $database): array
    {
        $names = $database->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        sort($names);
        return $names;
    }
}
