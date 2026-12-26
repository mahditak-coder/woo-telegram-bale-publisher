<?php
declare(strict_types=1);

namespace WCTBP\Tests\Stateful;

use PHPUnit\Framework\TestCase;
use WCTBP\Install;
use WCTBP\Migration;
use WCTBP\Plugin;

/**
 * Plain PHPUnit base for stateful tests involving DDL (legacy table creation,
 * uninstall, migration). It never relies on transaction rollback; each test
 * runs against the dedicated stateful test database and resets all plugin and
 * legacy fixture tables at start-up.
 */
abstract class StatefulTestCase extends TestCase
{
    protected const LEGACY_TABLES = [
        'channels', 'templates', 'channel_product_state', 'jobs', 'tasks',
        'campaigns', 'campaign_products', 'price_history', 'batches',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetWorld();
        Install::activate();
    }

    protected function tearDown(): void
    {
        $this->resetWorld();
        $this->resetLegacy();
        parent::tearDown();
    }

    protected function resetWorld(): void
    {
        global $wpdb;
        foreach (['events', 'tasks', 'jobs', 'product_state', 'templates', 'destinations', 'schedules'] as $table) {
            $wpdb->query('DROP TABLE IF EXISTS ' . Plugin::table($table));
        }
        $this->dropLegacyTables();
        foreach (['wctbp_', '_transient_wctbp_', '_transient_timeout_wctbp_', '_site_transient_wctbp_', '_site_transient_timeout_wctbp_', 'osh_'] as $prefix) {
            $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like($prefix) . '%'
            ));
        }
        foreach (['_wctbp_', '_osh_'] as $prefix) {
            $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
                $wpdb->esc_like($prefix) . '%'
            ));
        }
        $this->resetLegacy();
        wp_cache_flush();
    }

    protected function resetLegacy(): void
    {
        foreach (['wctbp_process_job', 'wctbp_process_task', 'wctbp_recover', 'wctbp_reconcile', 'wctbp_run_schedule', 'osh_process_task', 'osh_publish_job'] as $hook) {
            wp_clear_scheduled_hook($hook);
        }
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions('', [], 'wctbp');
            as_unschedule_all_actions('', [], 'osh-legacy');
        }
        wp_set_current_user(0);
        $_POST = [];
        $_GET = [];
        $_REQUEST = [];
    }

    protected function dropLegacyTables(): void
    {
        global $wpdb;
        foreach (self::LEGACY_TABLES as $name) {
            $wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . 'osh_' . $name);
        }
    }

    protected function createLegacyTables(): void
    {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();
        $p = $wpdb->prefix . 'osh_';
        $statements = [
            "CREATE TABLE {$p}templates (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                channel_key varchar(20) NOT NULL DEFAULT '',
                slug varchar(190) NOT NULL DEFAULT '',
                name varchar(190) NOT NULL DEFAULT '',
                body longtext NOT NULL,
                is_active tinyint(1) NOT NULL DEFAULT 1,
                PRIMARY KEY (id)
            ) {$charset}",
            "CREATE TABLE {$p}channels (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                channel_key varchar(20) NOT NULL DEFAULT '',
                label varchar(190) NOT NULL DEFAULT '',
                status varchar(20) NOT NULL DEFAULT 'active',
                settings longtext NULL,
                PRIMARY KEY (id)
            ) {$charset}",
            "CREATE TABLE {$p}channel_product_state (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                channel_key varchar(20) NOT NULL DEFAULT '',
                product_id bigint(20) unsigned NOT NULL DEFAULT 0,
                variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
                state varchar(30) NOT NULL DEFAULT 'pending',
                remote_id varchar(190) NOT NULL DEFAULT '',
                remote_kind varchar(20) NOT NULL DEFAULT '',
                last_confirmed_at datetime NULL,
                PRIMARY KEY (id)
            ) {$charset}",
            "CREATE TABLE {$p}jobs (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                channel_key varchar(20) NOT NULL DEFAULT '',
                status varchar(20) NOT NULL DEFAULT 'pending',
                action varchar(40) NOT NULL DEFAULT '',
                payload longtext NULL,
                attempts smallint(5) unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY (id)
            ) {$charset}",
            "CREATE TABLE {$p}tasks (
                id varchar(64) NOT NULL,
                type varchar(60) NOT NULL DEFAULT '',
                status varchar(20) NOT NULL DEFAULT 'pending',
                total bigint(20) unsigned NOT NULL DEFAULT 0,
                processed bigint(20) unsigned NOT NULL DEFAULT 0,
                failed bigint(20) unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY (id)
            ) {$charset}",
        ];
        foreach ($statements as $sql) {
            $wpdb->query($sql);
            $this->assertEmpty($wpdb->last_error, 'legacy table DDL failed: ' . $wpdb->last_error);
        }
    }

    protected function legacyEncrypt(string $plain): string
    {
        $key = hash('sha256', 'omniseller-hub|' . (defined('AUTH_KEY') ? (string) AUTH_KEY : ''), true);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return 'enc:' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $key));
    }

    protected function makePost(string $title): int
    {
        $id = wp_insert_post([
            'post_type' => 'post',
            'post_status' => 'publish',
            'post_title' => $title,
            'post_content' => 'fixture',
        ], true);
        $this->assertIsInt($id);
        return $id;
    }

    /** @return array<string, string> */
    protected function legacySnapshot(): array
    {
        global $wpdb;
        $snap = [];
        foreach (self::LEGACY_TABLES as $name) {
            $table = $wpdb->prefix . 'osh_' . $name;
            $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
            if (!$exists) {
                continue;
            }
            $rows = $wpdb->get_results("SELECT * FROM {$table} ORDER BY 1 ASC", ARRAY_A) ?: [];
            $snap[$name] = hash('sha256', (string) wp_json_encode($rows));
        }
        foreach (['osh_db_version', 'osh_template_cta', 'osh_template_default_telegram', 'osh_auto_publish_new_telegram'] as $option) {
            $snap['option:' . $option] = (string) get_option($option, '');
        }
        return $snap;
    }

    protected function migrationState(): array
    {
        return Migration::state();
    }
}
