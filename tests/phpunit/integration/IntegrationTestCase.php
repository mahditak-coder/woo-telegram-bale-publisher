<?php
declare(strict_types=1);

namespace WCTBP\Tests\Integration;

use WCTBP\Destinations;
use WCTBP\Hooks;
use WCTBP\Plugin;
use WCTBP\Templates;

abstract class IntegrationTestCase extends \WP_UnitTestCase
{
    protected HttpMock $http;

    public function set_up(): void
    {
        parent::set_up();
        $this->http = new HttpMock();
        $this->http->install();
        $this->disableWooHooks();
        if (class_exists(Templates::class)) {
            Templates::ensureDefaults();
        }
        add_filter('wctbp_rate_limits', [$this, 'fastRateLimits'], 10, 3);
        wp_set_current_user(0);
        $_GET = [];
        $_POST = [];
        $_REQUEST = [];
    }

    public function tear_down(): void
    {
        $this->http->remove();
        $this->disableWooHooks();
        remove_all_filters('wctbp_rate_limits');
        wp_set_current_user(0);
        $_GET = [];
        $_POST = [];
        $_REQUEST = [];
        parent::tear_down();
    }

    /** @return array{min_interval_ms:int, max_per_minute:int} */
    public function fastRateLimits(): array
    {
        return ['min_interval_ms' => 0, 'max_per_minute' => 1000];
    }

    protected function disableWooHooks(): void
    {
        remove_action('woocommerce_new_product', [Hooks::class, 'onNewProduct'], 20);
        remove_action('woocommerce_update_product', [Hooks::class, 'onUpdateProduct'], 20);
        remove_action('woocommerce_new_product_variation', [Hooks::class, 'onNewVariation'], 20);
        remove_action('woocommerce_update_product_variation', [Hooks::class, 'onUpdateVariation'], 20);
        remove_action('woocommerce_product_set_stock_status', [Hooks::class, 'onProductStockStatus'], 20);
        remove_action('woocommerce_variation_set_stock_status', [Hooks::class, 'onVariationStockStatus'], 20);
        remove_action('wp_trash_post', [Hooks::class, 'onTrashPost'], 20);
        remove_action('before_delete_post', [Hooks::class, 'onBeforeDeletePost'], 20);
        remove_action('transition_post_status', [Hooks::class, 'onTransitionPostStatus'], 20);
        remove_action('wc_product_start_scheduled_sale', [Hooks::class, 'onScheduledSaleProduct'], 30);
        remove_action('wc_product_end_scheduled_sale', [Hooks::class, 'onScheduledSaleProduct'], 30);
        remove_action('wc_after_products_starting_sales', [Hooks::class, 'onScheduledSaleBatch'], 20);
        remove_action('wc_after_products_ending_sales', [Hooks::class, 'onScheduledSaleBatch'], 20);
        remove_action('wc_before_products_starting_sales', [Hooks::class, 'onScheduledSaleBefore'], 20);
        remove_action('wc_before_products_ending_sales', [Hooks::class, 'onScheduledSaleBefore'], 20);
        remove_action('wctbp_reconcile', [\WCTBP\Reconciler::class, 'run'], 10);
        remove_action('woocommerce_scheduled_sales', [\WCTBP\Reconciler::class, 'onWooScheduledSales'], 20);
    }

    protected function enableWooHooks(): void
    {
        Hooks::register();
    }

    /** @param array<string, mixed> $data */
    protected function makeProduct(array $data = []): int
    {
        $product = new \WC_Product_Simple();
        $product->set_name((string) ($data['name'] ?? 'Test Product ' . wp_generate_password(6, false)));
        $product->set_status((string) ($data['status'] ?? 'publish'));
        $regular = (string) ($data['regular_price'] ?? '150000');
        $price = (string) ($data['price'] ?? $regular);
        $product->set_regular_price($regular);
        if ($price !== '' && $price !== $regular) {
            $product->set_sale_price($price);
        } else {
            $product->set_sale_price('');
        }
        if (!empty($data['sku'])) {
            $product->set_sku((string) $data['sku']);
        }
        $product->set_stock_status((string) ($data['stock_status'] ?? 'instock'));
        if (isset($data['stock_quantity'])) {
            $product->set_manage_stock(true);
            $product->set_stock_quantity((int) $data['stock_quantity']);
        }
        if (!empty($data['short_description'])) {
            $product->set_short_description((string) $data['short_description']);
        }
        if (!empty($data['description'])) {
            $product->set_description((string) $data['description']);
        }
        if (!empty($data['image_id'])) {
            $product->set_image_id((int) $data['image_id']);
        }
        $id = (int) $product->save();
        $this->assertGreaterThan(0, $id);
        return $id;
    }

    /** @param array<string, mixed> $overrides */
    protected function makeDestination(string $provider = 'telegram', array $overrides = []): array
    {
        $token = $provider === 'telegram'
            ? '123456789:AA_test_token_for_phpunit_only_12345'
            : 'bale_test_token_for_phpunit_only_12345';
        $chatId = $provider === 'telegram' ? '-1001234567890' : '@bale_phpunit_channel';
        $unique = substr(md5(uniqid('chat', true)), 0, 6);
        $input = array_merge([
            'provider' => $provider,
            'label' => ucfirst($provider) . ' Test ' . $unique,
            'chat_id' => $provider === 'telegram' ? '-100' . random_int(100000000, 999999999) : '@bale_' . $unique,
            'token' => $token,
            'is_active' => true,
            'auto_publish_new' => false,
            'out_of_stock_action' => 'label',
            'default_template_id' => 0,
        ], $overrides);
        $result = Destinations::save($input);
        $this->assertTrue($result['ok'] ?? false, (string) ($result['error'] ?? 'destination save failed'));
        return [
            'id' => (int) $result['id'],
            'token' => (string) $input['token'],
            'chat_id' => (string) $input['chat_id'],
            'provider' => $provider,
        ];
    }

    /**
     * Confirms the server-stored two-step bulk review with its token.
     *
     * @param array<string, mixed> $extra
     */
    protected function confirmBulkReview(array $extra = []): string
    {
        $review = get_transient('wctbp_bulk_review_' . get_current_user_id());
        $this->assertIsArray($review, 'expected a pending bulk review transient');
        $this->assertNotEmpty($review['token'] ?? '');
        $_POST = array_merge([
            'action' => 'wctbp_bulk_action',
            '_wctbp_nonce' => wp_create_nonce('wctbp_bulk_action'),
            'operation' => (string) ($review['operation'] ?? 'sync'),
            'wctbp_bulk_confirmed' => '1',
            'wctbp_bulk_token' => (string) $review['token'],
        ], $extra);
        $_REQUEST = $_POST;
        return $this->captureRedirect(static function (): void {
            \WCTBP\Admin_Products::handleBulkAction();
        });
    }

    /** @param array<string, mixed> $result */
    protected function assertQueued(array $result): int
    {
        $this->assertTrue($result['ok'] ?? false, (string) ($result['error'] ?? 'expected ok'));
        $this->assertTrue($result['queued'] ?? false, 'expected a queued job: ' . wp_json_encode($result));
        $this->assertGreaterThan(0, (int) ($result['job_id'] ?? 0));
        return (int) $result['job_id'];
    }

    protected function job(int $id): ?object
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Plugin::table('jobs') . ' WHERE id = %d', $id));
        return $row ?: null;
    }

    protected function state(int $destinationId, int $productId, int $variationId = 0): ?object
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . Plugin::table('product_state') . ' WHERE destination_id = %d AND product_id = %d AND variation_id = %d',
            $destinationId,
            $productId,
            $variationId
        ));
        return $row ?: null;
    }

    protected function telegramBasics(): void
    {
        $this->http->when('getMe', HttpMock::ok(['id' => 123456789, 'username' => 'phpunit_test_bot']));
        $this->http->when('getChat', HttpMock::ok(['id' => -1001234567890, 'title' => 'PHPUnit Test Channel']));
        $this->http->when('getChatMember', HttpMock::ok(['status' => 'administrator']));
    }

    protected function baleBasics(): void
    {
        $this->http->when('getMe', HttpMock::ok(['id' => 987654321, 'username' => 'bale_phpunit_bot']));
        $this->http->when('getChat', HttpMock::ok(['id' => 123456789, 'title' => 'Bale PHPUnit Channel']));
        $this->http->when('getChatMember', HttpMock::ok(['status' => 'administrator']));
    }

    /**
     * Opens an independent mysqli/wpdb connection so advisory lock contention
     * can be simulated in a single PHP process (MySQL GET_LOCK is per session).
     */
    protected function secondConnection(): \wpdb
    {
        $conn = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $conn->suppress_errors(true);
        $this->assertTrue((bool) $conn->dbh, 'second wpdb connection failed');
        return $conn;
    }

    protected function holdLock(\wpdb $conn, string $name): void
    {
        $got = $conn->get_var($conn->prepare('SELECT GET_LOCK(%s, 0)', $name));
        $this->assertSame('1', (string) $got, 'could not acquire lock ' . $name);
    }

    protected function releaseLockOn(\wpdb $conn, string $name): void
    {
        $conn->get_var($conn->prepare('SELECT RELEASE_LOCK(%s)', $name));
    }

    protected function makeAdminUser(): int
    {
        $userId = self::factory()->user->create(['role' => 'administrator']);
        wp_set_current_user($userId);
        return (int) $userId;
    }

    protected function makeShopManager(): int
    {
        $userId = self::factory()->user->create(['role' => 'shop_manager']);
        wp_set_current_user($userId);
        return (int) $userId;
    }

    protected function syncRequest(): void
    {
        if ($_POST !== []) {
            $_REQUEST = array_merge($_GET, $_POST);
        }
    }

    protected function withAjax(callable $callback): void
    {
        add_filter('wp_doing_ajax', '__return_true');
        add_filter('wp_die_ajax_handler', static function (): callable {
            return static function ($message = '', $title = '', $args = []): void {
                $message = is_wp_error($message) ? $message->get_error_message() : (is_scalar($message) ? (string) $message : '0');
                $code = isset($args['response']) ? (int) $args['response'] : 0;
                throw new \WPDieException($message, $code);
            };
        });
        try {
            $callback();
        } finally {
            remove_filter('wp_doing_ajax', '__return_true');
            remove_all_filters('wp_die_ajax_handler');
        }
    }

    protected function captureRedirect(callable $callback): string
    {
        $this->syncRequest();
        try {
            $callback();
        } catch (\RuntimeException $e) {
            if (str_starts_with($e->getMessage(), 'WCTBP_REDIRECT:')) {
                return substr($e->getMessage(), strlen('WCTBP_REDIRECT:'));
            }
            throw $e;
        }
        $this->fail('Expected an admin redirect, but handler returned normally.');
    }

    protected function expectWpDie(callable $callback, ?int $expectedCode = null): void
    {
        $this->syncRequest();
        try {
            $callback();
        } catch (\WPDieException $e) {
            if ($expectedCode !== null) {
                $this->assertSame($expectedCode, (int) $e->getCode());
            }
            return;
        }
        $this->fail('Expected wp_die() to stop the request.');
    }

    /** @return array<string, string> */
    protected function redirectQuery(string $url): array
    {
        $query = (string) parse_url($url, PHP_URL_QUERY);
        parse_str($query, $args);
        return array_map('strval', array_filter($args, 'is_scalar'));
    }

    protected function clearPost(): void
    {
        $_POST = [];
        $_REQUEST = [];
    }
}
