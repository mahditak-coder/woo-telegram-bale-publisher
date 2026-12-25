<?php
declare(strict_types=1);

namespace WCTBP\Tests\Integration;

use PHPUnit\Framework\TestCase;
use WCTBP\Install;
use WCTBP\Plugin;
use WCTBP\Templates;

final class SmokeTest extends TestCase
{
    public function testPluginBootsOnRealWooCommerce(): void
    {
        global $wpdb;
        $this->assertTrue(class_exists('WooCommerce'));
        $this->assertTrue(class_exists(Plugin::class));
        $this->assertSame(WCTBP_DB_VERSION, (string) get_option(Install::DB_OPTION));
        foreach (['destinations', 'templates', 'product_state', 'jobs', 'tasks', 'events'] as $name) {
            $table = Plugin::table($name);
            $this->assertSame($table, (string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))));
        }
        $this->assertGreaterThanOrEqual(3, count(Templates::all(true)));
        $this->assertTrue(function_exists('wc_get_product'));
    }
}
