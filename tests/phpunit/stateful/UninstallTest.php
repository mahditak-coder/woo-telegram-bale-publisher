<?php
declare(strict_types=1);

namespace WCTBP\Tests\Stateful;

use WCTBP\Admin;
use WCTBP\Destinations;
use WCTBP\Events;
use WCTBP\Install;
use WCTBP\Migration;
use WCTBP\Plugin;
use WCTBP\Queue;
use WCTBP\States;
use WCTBP\Uninstall;

final class UninstallTest extends StatefulTestCase
{
    /** @return array{dest:int, post:int, job:int} */
    private function seedOwnData(): array
    {
        global $wpdb;
        $dest = Destinations::save([
            'provider' => 'telegram',
            'label' => 'مقصد حذف',
            'chat_id' => '@uninstall_target',
            'token' => '123456789:AA_uninstall_test_token_12345',
            'is_active' => true,
        ]);
        $this->assertTrue($dest['ok'] ?? false);
        $destId = (int) $dest['id'];
        $postId = $this->makePost('محصول حذف');
        update_post_meta($postId, '_wctbp_caption_telegram', 'کپشن');
        update_post_meta($postId, '_osh_caption_telegram', 'کپشن قدیمی');
        States::upsert($destId, $postId, 0, ['state' => 'published', 'remote_message_id' => '10', 'remote_kind' => 'text']);
        $jobId = Queue::enqueue($destId, $postId, 0, 'publish', [], 0, 'uninstall-test', false);
        Events::log('uninstall_probe', 'info', 'probe', ['destination_id' => $destId]);
        add_option('wctbp_custom_extra', 'should-delete', '', false);
        set_transient('wctbp_notice_1', ['type' => 'info', 'message' => 'x'], 60);
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            '_transient_wctbp_cache_probe',
            'x'
        ));
        update_option(Migration::OPTION, (string) wp_json_encode(['status' => 'completed']), false);
        wp_schedule_single_event(time() + 3600, 'wctbp_process_job', [$jobId], true);
        wp_schedule_single_event(time() + 3600, 'osh_process_task', [], true);
        update_option('osh_db_version', '2.4.0', false);
        add_option('osh_keep_me', 'legacy-value', '', false);
        $this->createLegacyTables();
        $wpdb->insert($wpdb->prefix . 'osh_channels', [
            'id' => 1,
            'channel_key' => 'telegram',
            'label' => 'قدیمی',
            'status' => 'active',
            'settings' => (string) wp_json_encode(['chat_id' => '@legacy_uninstall']),
        ], ['%d', '%s', '%s', '%s', '%s']);
        $wpdb->insert($wpdb->prefix . 'osh_tasks', [
            'id' => 'legacy-1',
            'type' => 'publish_products',
            'status' => 'pending',
            'total' => 1,
            'processed' => 0,
            'failed' => 0,
        ], ['%s', '%s', '%s', '%d', '%d', '%d']);
        return ['dest' => $destId, 'post' => $postId, 'job' => $jobId];
    }

    private function assertLegacyUntouched(int $postId): void
    {
        global $wpdb;
        $channels = $wpdb->prefix . 'osh_channels';
        $tasks = $wpdb->prefix . 'osh_tasks';
        $this->assertSame($channels, (string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($channels))));
        $this->assertSame(1, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$channels}"));
        $this->assertSame(1, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$tasks}"));
        $this->assertSame('2.4.0', (string) get_option('osh_db_version'));
        $this->assertSame('legacy-value', (string) get_option('osh_keep_me'));
        $this->assertSame('کپشن قدیمی', (string) get_post_meta($postId, '_osh_caption_telegram', true));
        $this->assertNotFalse(wp_next_scheduled('osh_process_task'));
    }

    public function testUninstallKeepModeRemovesOnlyCapabilitiesAndKeepsData(): void
    {
        global $wpdb;
        $seeded = $this->seedOwnData();
        update_option(Install::DELETE_OPTION, 'no');
        $this->assertTrue(get_role('administrator')->has_cap(Admin::CAP_MANAGE));
        $this->assertTrue(get_role('shop_manager')->has_cap(Admin::CAP_PUBLISH));

        Uninstall::run();

        $this->assertFalse(get_role('administrator')->has_cap(Admin::CAP_MANAGE));
        $this->assertFalse(get_role('administrator')->has_cap(Admin::CAP_PUBLISH));
        $this->assertFalse(get_role('shop_manager')->has_cap(Admin::CAP_PUBLISH));
        $this->assertFalse(get_role('shop_manager')->has_cap(Admin::CAP_MANAGE));
        foreach (['destinations', 'templates', 'product_state', 'jobs', 'tasks', 'events'] as $name) {
            $table = Plugin::table($name);
            $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
            $this->assertSame($table, (string) $found, 'keep mode must keep own table ' . $name);
        }
        $this->assertNotNull(Destinations::get($seeded['dest']));
        $this->assertSame(WCTBP_DB_VERSION, (string) get_option(Install::DB_OPTION));
        $this->assertSame('no', (string) get_option(Install::DELETE_OPTION));
        $this->assertNotFalse(wp_next_scheduled('wctbp_process_job', [$seeded['job']]));
        $this->assertSame('کپشن', (string) get_post_meta($seeded['post'], '_wctbp_caption_telegram', true));
        $this->assertSame('کپشن قدیمی', (string) get_post_meta($seeded['post'], '_osh_caption_telegram', true));
        $this->assertLegacyUntouched($seeded['post']);
    }

    public function testUninstallDeleteModeRemovesOnlyThisProductsDataAndNeverLegacy(): void
    {
        global $wpdb;
        $seeded = $this->seedOwnData();
        update_option(Install::DELETE_OPTION, 'yes');
        $this->assertNotFalse(wp_next_scheduled('wctbp_process_job', [$seeded['job']]));
        $this->assertNotFalse(wp_next_scheduled('osh_process_task'));

        Uninstall::run();

        foreach (['destinations', 'templates', 'product_state', 'jobs', 'tasks', 'events'] as $name) {
            $table = Plugin::table($name);
            $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
            $this->assertNull($found, 'delete mode must drop own table ' . $name);
        }
        $this->assertSame('', (string) get_option(Install::DB_OPTION));
        $this->assertSame('', (string) get_option(Install::DELETE_OPTION));
        $this->assertFalse(get_option(Migration::OPTION, false));
        $this->assertFalse(get_option('wctbp_custom_extra', false));
        $this->assertFalse(get_transient('wctbp_notice_1'));
        $this->assertFalse(get_option('_transient_wctbp_cache_probe', false));
        $this->assertSame('', (string) get_post_meta($seeded['post'], '_wctbp_caption_telegram', true));
        $this->assertFalse(get_role('administrator')->has_cap(Admin::CAP_MANAGE));
        $this->assertFalse(get_role('shop_manager')->has_cap(Admin::CAP_PUBLISH));
        $this->assertFalse(wp_next_scheduled('wctbp_process_job', [$seeded['job']]));
        $this->assertLegacyUntouched($seeded['post']);
    }
}
