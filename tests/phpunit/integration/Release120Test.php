<?php
declare(strict_types=1);

namespace WCTBP\Tests\Integration;

use WCTBP\Admin;
use WCTBP\Admin_Products;
use WCTBP\Admin_Settings;
use WCTBP\Admin_Templates;
use WCTBP\Destinations;
use WCTBP\Install;
use WCTBP\Plugin;
use WCTBP\Providers;
use WCTBP\Publisher;
use WCTBP\Queue;
use WCTBP\States;
use WCTBP\Templates;

final class Release120Test extends IntegrationTestCase
{
    /** @return array{parent:int, variations:array<string,int>} */
    private function makeVariableProduct(string $name, string $skuPrefix): array
    {
        $parent = new \WC_Product_Variable();
        $parent->set_name($name);
        $parent->set_status('publish');
        $size = new \WC_Product_Attribute();
        $size->set_name('Size');
        $size->set_options(['small', 'large']);
        $size->set_visible(true);
        $size->set_variation(true);
        $parent->set_attributes([$size]);
        $parentId = (int) $parent->save();
        $this->assertGreaterThan(0, $parentId);

        $variations = [];
        foreach (['small' => '100000', 'large' => '210000'] as $value => $price) {
            $variation = new \WC_Product_Variation();
            $variation->set_parent_id($parentId);
            $variation->set_attributes(['size' => $value]);
            $variation->set_regular_price($price);
            $variation->set_sku($skuPrefix . '-' . strtoupper($value));
            $variation->set_stock_status('instock');
            $variations[$value] = (int) $variation->save();
            $this->assertGreaterThan(0, $variations[$value]);
        }
        if (class_exists('\\WC_Product_Variable') && method_exists('\\WC_Product_Variable', 'sync')) {
            \WC_Product_Variable::sync($parentId);
        }
        return ['parent' => $parentId, 'variations' => $variations];
    }

    private function capture(callable $callback): string
    {
        ob_start();
        try {
            $callback();
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    /** @return array<string, mixed> */
    private function runAjax(callable $callback): array
    {
        $output = '';
        ob_start();
        try {
            $this->withAjax($callback);
        } catch (\WPDieException $e) {
            // wp_send_json() terminates through wp_die(); expected.
        } finally {
            $output = (string) ob_get_clean();
        }
        $decoded = json_decode($output, true);
        $this->assertIsArray($decoded, 'AJAX response was not JSON: ' . $output);
        return $decoded;
    }

    public function testUpgradeDefaultsUpgradesOnlyUntouchedSystemTemplatesAndPreservesUserTemplates(): void
    {
        global $wpdb;
        $table = Plugin::table('templates');
        $legacy = [
            'standard' => "✨ {title}\n\n{short_description}\n\n💳 قیمت: {price}\n📦 وضعیت: {stock_status}\n🏷 دسته: {categories}\n🔖 کد: {sku}\n\n{cta}\n🔗 {link}\n\n{hashtags}",
            'sale' => "🔥 پیشنهاد ویژه: {title}\n\n{short_description}\n\n💳 قیمت با تخفیف: {price}\n🏷 قیمت قبلی: {regular_price}\n📉 تخفیف: {discount_percent}٪\n📦 وضعیت: {stock_status}\n\n{cta}\n🔗 {link}\n\n{hashtags}",
            'short' => "⚡ {title}\n💳 {price} · {stock_status}\n\n{cta}\n🔗 {link}",
        ];
        foreach ($legacy as $slug => $body) {
            $row = Templates::bySlug($slug, '');
            $this->assertNotNull($row);
            $wpdb->update($table, ['body' => $body], ['id' => (int) $row->id], ['%s'], ['%d']);
        }
        $shortRow = Templates::bySlug('short', '');
        $editedBody = "قالب کوتاه ویرایش‌شده {title}\n{price}";
        $wpdb->update($table, ['body' => $editedBody], ['id' => (int) $shortRow->id], ['%s'], ['%d']);
        $custom = Templates::save([
            'id' => 0,
            'name' => 'قالب سفارشی کاربر',
            'provider' => '',
            'body' => 'سفارشی من: {title} — {price}',
            'is_active' => 1,
        ]);
        $this->assertTrue($custom['ok'] ?? false);
        $customId = (int) $custom['id'];

        update_option(Install::DB_OPTION, '1.0.0', false);
        Install::maybeUpgrade();

        $this->assertSame(WCTBP_DB_VERSION, (string) get_option(Install::DB_OPTION));
        $defaults = Templates::defaults();
        $this->assertSame($defaults['standard']['body'], (string) Templates::bySlug('standard', '')->body);
        $this->assertSame($defaults['sale']['body'], (string) Templates::bySlug('sale', '')->body);
        $this->assertSame($editedBody, (string) Templates::bySlug('short', '')->body);
        $this->assertSame('سفارشی من: {title} — {price}', (string) Templates::get($customId)->body);
        // Idempotent: a second upgrade run changes nothing.
        $this->assertSame(0, Templates::upgradeDefaults());
    }

    public function testRestoreDefaultsPreservesCustomTemplates(): void
    {
        $custom = Templates::save([
            'id' => 0,
            'name' => 'قالب سفارشی من',
            'provider' => 'telegram',
            'body' => 'متن سفارشی {title}',
            'is_active' => 1,
        ]);
        $this->assertTrue($custom['ok'] ?? false);
        $customId = (int) $custom['id'];
        $standard = Templates::bySlug('standard', '');
        $this->assertNotNull($standard);
        Templates::save([
            'id' => (int) $standard->id,
            'name' => 'استاندارد دستکاری‌شده',
            'provider' => '',
            'body' => 'دستکاری {title}',
            'is_active' => 1,
        ]);
        Templates::restoreDefaults();
        $this->assertSame(Templates::defaults()['standard']['body'], (string) Templates::get((int) $standard->id)->body);
        $this->assertSame('متن سفارشی {title}', (string) Templates::get($customId)->body);
    }

    public function testInactiveDestinationIsLabeledBlockedFromPublishingButPreviewWarns(): void
    {
        $admin = $this->makeAdminUser();
        $dest = $this->makeDestination('telegram');
        $destId = (int) $dest['id'];
        $productId = $this->makeProduct(['name' => 'کالای کانال غیرفعال', 'price' => '25000']);
        $this->assertTrue((bool) Destinations::setActive($destId, false)['ok']);

        $destination = Destinations::get($destId);
        $this->assertNotNull($destination);
        [$statusLabel, $tone, $statusCode] = Admin::destinationStatus($destination);
        $this->assertSame('inactive', $statusCode);
        $this->assertSame('muted', $tone);
        $this->assertStringContainsString('غیرفعال', $statusLabel);

        // Preview is still allowed but clearly warns.
        $render = Publisher::render($productId, 0, $destId);
        $this->assertTrue($render['ok'] ?? false, (string) ($render['error'] ?? ''));
        $this->assertNotEmpty(array_filter((array) $render['warnings'], static fn (string $w): bool => str_contains($w, 'غیرفعال')));

        // Publishing is blocked at the domain layer.
        $sync = Publisher::sync($productId, 0, $destId, 'manual', 0, true);
        $this->assertFalse($sync['ok'] ?? false);
        $this->assertStringContainsString('غیرفعال', (string) ($sync['error'] ?? ''));

        // Preview box renders warnings and no publish button for an inactive destination.
        $_GET = ['page' => 'wctbp-products'];
        $preview = [
            'ok' => true,
            'error' => '',
            'text' => (string) $render['text'],
            'visible_text' => (string) $render['visible_text'],
            'mode' => (string) $render['mode'],
            'length' => (int) $render['length'],
            'limit' => (int) $render['limit'],
            'warnings' => (array) $render['warnings'],
            'product_id' => $productId,
            'variation_id' => 0,
            'destination_id' => $destId,
            'destination_label' => (string) $destination->label,
            'destination_active' => false,
            'destination_status' => 'needs_reconnect',
            'provider' => 'telegram',
            'photo_url' => '',
            'path' => (string) $render['path'],
            'has_button' => !empty($render['has_button']),
            'button_text' => (string) $render['button_text'],
            'requested_template_id' => 0,
            'product_label' => 'کالای کانال غیرفعال',
        ];
        $html = $this->capture(static function () use ($preview): void {
            Admin_Products::renderPreviewBox($preview);
        });
        $this->assertStringContainsString('کانال انتخاب‌شده غیرفعال است', $html);
        $this->assertStringContainsString('wctbp-msg-warnings', $html);
        $this->assertStringNotContainsString('انتشار / همگام‌سازی در این کانال', $html);

        // Bulk publish to an inactive destination is rejected with a clear message.
        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_bulk_action'),
            'operation' => 'sync',
            'bulk_pairs' => [$productId . ':0'],
            'destination_ids' => [(string) $destId],
            'template_id' => '0',
        ];
        $this->captureRedirect(static function (): void {
            Admin_Products::handleBulkAction();
        });
        $notice = get_transient('wctbp_notice_' . $admin);
        $this->assertIsArray($notice);
        $this->assertSame('error', $notice['type']);
        $this->assertStringContainsString('غیرفعال', (string) $notice['message']);
        $_GET = [];
        $_POST = [];

        // Re-activating restores publishing.
        $this->assertTrue((bool) Destinations::setActive($destId, true)['ok']);
        $resumed = Publisher::sync($productId, 0, $destId, 'manual', 0, true);
        $this->assertTrue($resumed['ok'] ?? false, (string) ($resumed['error'] ?? ''));
        $this->assertTrue($resumed['queued'] ?? false);
    }

    public function testSearchSupportsNameSkuNumericIdVariationSkuAndVariationAttribute(): void
    {
        $simpleName = 'کالای ویژه جستجو ' . wp_generate_password(4, false);
        $simpleId = $this->makeProduct(['name' => $simpleName, 'price' => '120000', 'sku' => 'TSHIRT-RED-001']);
        $variable = $this->makeVariableProduct('پیراهن متغیر ویژه', 'VARX');
        $parentId = $variable['parent'];
        $largeId = $variable['variations']['large'];

        // Name search.
        $nameMatches = Admin_Products::searchProducts($simpleName);
        $this->assertNotEmpty($nameMatches);
        $this->assertContains($simpleId, array_map(static fn (array $m): int => $m['product_id'], $nameMatches));

        // SKU search (partial) on simple product.
        $skuMatches = Admin_Products::searchProducts('TSHIRT-RED');
        $this->assertContains($simpleId, array_map(static fn (array $m): int => $m['product_id'], $skuMatches));

        // Numeric product ID search.
        $idMatches = Admin_Products::searchProducts((string) $simpleId);
        $this->assertContains($simpleId, array_map(static fn (array $m): int => $m['product_id'], $idMatches));

        // Numeric variation ID resolves to the parent + exact variation.
        $varIdMatches = Admin_Products::searchProducts((string) $largeId);
        $this->assertNotEmpty($varIdMatches);
        $this->assertSame($parentId, $varIdMatches[0]['product_id']);
        $this->assertSame($largeId, $varIdMatches[0]['variation_id']);

        // Variation SKU resolves to the parent + exact variation.
        $varSkuMatches = Admin_Products::searchProducts('VARX-LARGE');
        $this->assertNotEmpty($varSkuMatches);
        $this->assertSame($parentId, $varSkuMatches[0]['product_id']);
        $this->assertSame($largeId, $varSkuMatches[0]['variation_id']);

        // Variation attribute value resolves to the parent + exact variation.
        $attrMatches = Admin_Products::searchProducts('large');
        $foundAttr = false;
        foreach ($attrMatches as $match) {
            if ($match['product_id'] === $parentId && $match['variation_id'] === $largeId) {
                $foundAttr = true;
            }
        }
        $this->assertTrue($foundAttr, 'variation attribute search must find the variation');

        // AJAX search returns variation metadata and deep-link preserving var_id.
        $this->makeAdminUser();
        $_REQUEST = [
            'nonce' => wp_create_nonce('wctbp_product_search'),
            'term' => 'VARX-LARGE',
        ];
        $response = $this->runAjax(static function (): void {
            Admin_Products::ajaxProductSearch();
        });
        $this->assertTrue($response['success'] ?? false);
        $items = (array) ($response['data']['items'] ?? []);
        $found = null;
        foreach ($items as $item) {
            if ((int) ($item['variation_id'] ?? 0) === $largeId) {
                $found = $item;
            }
        }
        $this->assertNotNull($found);
        $this->assertSame($parentId, (int) $found['id']);
        $this->assertStringContainsString('page=wctbp-products&product_id=' . $parentId, (string) $found['url']);
        $this->assertStringContainsString('var_id=' . $largeId, (string) $found['url']);
        $this->assertSame('متغیر', (string) $found['type_label']);

        // GET (no-JS) search finds the parent and shows the matching variation link.
        $_GET = ['page' => 'wctbp-products', 's' => 'VARX-LARGE'];
        $browserHtml = $this->capture(static function (): void {
            Admin_Products::render();
        });
        $this->assertStringContainsString('پیراهن متغیر ویژه', $browserHtml);
        $this->assertStringContainsString('var_id=' . $largeId, $browserHtml);
        $this->assertStringContainsString('تنوع مطابق', $browserHtml);
        $_GET = [];
        $_REQUEST = [];
    }

    public function testProductBrowserFiltersByTypeAndCategoryWithoutJavascript(): void
    {
        $this->makeAdminUser();
        $simpleId = $this->makeProduct(['name' => 'کالای ساده فیلتر', 'price' => '15000']);
        $variable = $this->makeVariableProduct('کالای متغیر فیلتر', 'FILTERVAR');

        $_GET = ['page' => 'wctbp-products', 'type' => 'variable'];
        $html = $this->capture(static function (): void {
            Admin_Products::render();
        });
        $this->assertStringContainsString('کالای متغیر فیلتر', $html);
        $this->assertStringNotContainsString('کالای ساده فیلتر', $html);
        $this->assertStringContainsString('نام، SKU، شناسه عددی، نام یا SKU تنوع', $html);
        $_GET = [];

        $category = wp_insert_term('دسته فیلتر ویژه', 'product_cat', ['slug' => 'wctbp-filter-cat-' . wp_generate_password(4, false)]);
        $this->assertIsArray($category);
        $termId = (int) $category['term_id'];
        wp_set_object_terms($simpleId, [$termId], 'product_cat');
        $_GET = ['page' => 'wctbp-products', 'cat' => (string) $termId];
        $catHtml = $this->capture(static function (): void {
            Admin_Products::render();
        });
        $this->assertStringContainsString('کالای ساده فیلتر', $catHtml);
        $this->assertStringNotContainsString('کالای متغیر فیلتر', $catHtml);
        $_GET = [];
        $this->assertGreaterThan(0, $variable['parent']);
    }

    public function testPreviewPreservesVariationAndDestinationAndRendersVisualBubble(): void
    {
        $admin = $this->makeAdminUser();
        $dest = $this->makeDestination('bale');
        $variable = $this->makeVariableProduct('پیراهن پیش‌نمایش', 'PREVVAR');
        $parentId = $variable['parent'];
        $variationId = $variable['variations']['large'];

        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_preview'),
            'context' => 'product',
            'product_id' => (string) $parentId,
            'variation_id' => (string) $variationId,
            'destination_id' => (string) $dest['id'],
            'template_id' => '0',
        ];
        $url = $this->captureRedirect(static function (): void {
            Admin_Products::handlePreview();
        });
        $query = $this->redirectQuery($url);
        $this->assertSame((string) $parentId, $query['product_id'] ?? '');
        $this->assertSame((string) $variationId, $query['var_id'] ?? '');
        $this->assertSame((string) $dest['id'], $query['destination_id'] ?? '');

        $preview = get_transient('wctbp_preview_' . $admin);
        $this->assertIsArray($preview);
        $this->assertSame($variationId, (int) $preview['variation_id']);
        $this->assertSame($dest['id'], (int) $preview['destination_id']);
        $this->assertTrue((bool) $preview['destination_active']);
        $this->assertTrue((bool) $preview['has_button']);
        $this->assertSame('button', $preview['path']);
        $this->assertStringContainsString('پیراهن پیش‌نمایش', (string) $preview['product_label']);

        // Preview bubble includes the button path and no duplicate text link.
        $bubble = Admin_Products::previewBubbleHtml($preview);
        $this->assertStringContainsString('wctbp-msg', $bubble);
        $this->assertStringContainsString('wctbp-msg-button', $bubble);
        $this->assertStringContainsString('مشاهده محصول و ثبت سفارش', $bubble);
        $this->assertStringContainsString('مسیر خرید: دکمه شیشه‌ای', $bubble);
        $this->assertStringNotContainsString('مشاهده محصول</a>', $bubble);

        // Rendering the products page keeps the variation selected and shows the bubble + publish action.
        $_GET = ['page' => 'wctbp-products', 'product_id' => (string) $parentId, 'var_id' => (string) $variationId, 'destination_id' => (string) $dest['id']];
        $html = $this->capture(static function (): void {
            Admin_Products::render();
        });
        $this->assertStringContainsString('wctbp-msg', $html);
        $this->assertStringContainsString('انتشار / همگام‌سازی در این کانال', $html);
        $this->assertMatchesRegularExpression('/value="' . $variationId . '"[^>]*selected/', $html);

        // Preview bubble escapes untrusted text (XSS defence in depth).
        $malicious = $preview;
        $malicious['visible_text'] = '<script>alert(1)</script>سلام';
        $malicious['destination_label'] = '<img src=x onerror=alert(2)>کانال';
        $malicious['warnings'] = ['<b>هشدار</b>'];
        $malicious['product_label'] = '<script>alert(3)</script>';
        $safe = Admin_Products::previewBubbleHtml($malicious);
        $this->assertStringNotContainsString('<script>', $safe);
        $this->assertStringNotContainsString('<img src=x', $safe);
        $this->assertStringNotContainsString('<b>هشدار</b>', $safe);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;سلام', $safe);
        $_GET = [];
        $_POST = [];
    }

    public function testBulkActionSupportsVariationsRejectsInvalidPairsAndRequiresConfirmationForDestructive(): void
    {
        global $wpdb;
        $admin = $this->makeAdminUser();
        $active = $this->makeDestination('telegram');
        $inactive = $this->makeDestination('bale');
        $this->assertTrue((bool) Destinations::setActive((int) $inactive['id'], false)['ok']);
        $simpleId = $this->makeProduct(['name' => 'کالای گروهی ساده', 'price' => '45000']);
        $variable = $this->makeVariableProduct('پیراهن گروهی متغیر', 'BULKVAR');
        $parentId = $variable['parent'];
        $largeId = $variable['variations']['large'];

        $jobsTable = Plugin::table('jobs');
        $before = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $jobsTable);

        // Valid variation + valid simple product + invalid entries. First
        // request only produces a confirmation summary, not jobs.
        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_bulk_action'),
            'operation' => 'sync',
            'template_id' => '0',
            'bulk_pairs' => [$parentId . ':' . $largeId, $parentId . ':0', $simpleId . ':999999', $simpleId . ':0'],
            'destination_ids' => [(string) $active['id']],
        ];
        $url = $this->captureRedirect(static function (): void {
            Admin_Products::handleBulkAction();
        });
        $this->assertStringContainsString('page=wctbp-products', $url);
        $this->assertStringContainsString('bulk_review=1', $url);
        $this->assertSame($before, (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $jobsTable));
        $review = get_transient('wctbp_bulk_review_' . $admin);
        $this->assertIsArray($review);
        $this->assertSame(2, (int) ($review['summary']['total'] ?? 0));
        $this->assertSame(2, (int) ($review['summary']['invalid'] ?? 0));
        $this->assertArrayHasKey((int) $active['id'], (array) ($review['summary']['per_destination'] ?? []));
        $this->confirmBulkReview();
        $after = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $jobsTable);
        $this->assertSame($before + 2, $after);
        $variationJob = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$jobsTable} WHERE destination_id = %d AND product_id = %d AND variation_id = %d ORDER BY id DESC LIMIT 1",
            $active['id'],
            $parentId,
            $largeId
        ));
        $this->assertNotNull($variationJob);
        $this->assertSame('pending', $variationJob->status);
        $this->assertSame(0, (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$jobsTable} WHERE product_id = %d AND variation_id = 0",
            $parentId
        )));
        $notice = get_transient('wctbp_notice_' . $admin);
        $this->assertIsArray($notice);
        $this->assertSame('success', $notice['type']);
        $this->assertStringContainsString('در صف', (string) $notice['message']);
        // Review payload reports invalid selections separately.
        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_bulk_action'),
            'operation' => 'sync',
            'template_id' => '0',
            'bulk_pairs' => [$simpleId . ':0', $parentId . ':0'],
            'destination_ids' => [(string) $active['id']],
        ];
        $this->captureRedirect(static function (): void {
            Admin_Products::handleBulkAction();
        });
        $review2 = get_transient('wctbp_bulk_review_' . $admin);
        $this->assertSame(1, (int) ($review2['summary']['invalid'] ?? 0));
        // Clear the extra review so the destructive scenario starts clean.
        $_POST = ['_wctbp_nonce' => wp_create_nonce('wctbp_bulk_action')];
        delete_transient('wctbp_bulk_review_' . $admin);

        // Destructive operation without explicit confirmation is refused.
        States::upsert((int) $active['id'], $simpleId, 0, [
            'state' => 'published',
            'remote_message_id' => '123456',
            'remote_kind' => 'text',
            'remote_media_identity' => 'text',
        ]);
        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_bulk_action'),
            'operation' => 'unpublish',
            'bulk_pairs' => [$simpleId . ':0'],
            'destination_ids' => [(string) $active['id']],
            'template_id' => '0',
        ];
        $this->captureRedirect(static function (): void {
            Admin_Products::handleBulkAction();
        });
        $notice = get_transient('wctbp_notice_' . $admin);
        $this->assertSame('error', $notice['type']);
        $this->assertStringContainsString('تأیید', (string) $notice['message']);
        $this->assertSame(0, (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$jobsTable} WHERE destination_id = %d AND product_id = %d AND operation = 'unpublish'",
            $active['id'],
            $simpleId
        )));

        // With explicit confirmation a review is built; the unpublish job is
        // only queued after the second confirmation step.
        $_POST['confirm_destructive'] = '1';
        $this->captureRedirect(static function (): void {
            Admin_Products::handleBulkAction();
        });
        $this->assertSame(0, (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$jobsTable} WHERE destination_id = %d AND product_id = %d AND operation = 'unpublish'",
            $active['id'],
            $simpleId
        )));
        $this->confirmBulkReview();
        $this->assertSame(1, (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$jobsTable} WHERE destination_id = %d AND product_id = %d AND operation = 'unpublish'",
            $active['id'],
            $simpleId
        )));

        // Bulk publish to only an inactive destination is refused and clearly explained.
        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_bulk_action'),
            'operation' => 'sync',
            'bulk_pairs' => [$simpleId . ':0'],
            'destination_ids' => [(string) $inactive['id']],
            'template_id' => '0',
        ];
        $this->captureRedirect(static function (): void {
            Admin_Products::handleBulkAction();
        });
        $notice = get_transient('wctbp_notice_' . $admin);
        $this->assertSame('error', $notice['type']);
        $this->assertStringContainsString('غیرفعال', (string) $notice['message']);
        $this->clearPost();
    }

    public function testTemplatePreviewAjaxIsGuardedAndUsesExactRenderer(): void
    {
        $admin = $this->makeAdminUser();
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct([
            'name' => 'کالای پیش‌نمایش زنده',
            'regular_price' => '110000',
            'price' => '88000',
        ]);
        global $wpdb;
        $templateCount = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Plugin::table('templates'));

        // Missing nonce is rejected.
        $_REQUEST = ['product_id' => (string) $productId, 'destination_id' => (string) $dest['id'], 'body' => '{title}'];
        $this->expectWpDie(function (): void {
            $this->withAjax(static function (): void {
                Admin_Templates::ajaxTemplatePreview();
            });
        }, 403);

        // Shop manager lacks manage-channel capability even with a valid nonce.
        $this->makeShopManager();
        $_REQUEST = [
            'nonce' => wp_create_nonce('wctbp_template_preview'),
            'product_id' => (string) $productId,
            'variation_id' => '0',
            'destination_id' => (string) $dest['id'],
            'body' => '{title}',
        ];
        $denied = $this->runAjax(static function (): void {
            Admin_Templates::ajaxTemplatePreview();
        });
        $this->assertFalse($denied['success'] ?? true);

        wp_set_current_user($admin);
        $_REQUEST['nonce'] = wp_create_nonce('wctbp_template_preview');
        $_REQUEST['body'] = "{title}\n{price_block}\n{cta}";
        $ok = $this->runAjax(static function (): void {
            Admin_Templates::ajaxTemplatePreview();
        });
        $this->assertTrue($ok['success'] ?? false);
        $data = $ok['data'] ?? [];
        $this->assertTrue($data['ok'] ?? false, (string) ($data['error'] ?? ''));
        $this->assertSame('button', $data['path'] ?? '');
        $this->assertTrue((bool) ($data['has_button'] ?? false));
        $this->assertStringContainsString('کالای پیش‌نمایش زنده', (string) $data['visible_text']);
        $this->assertStringContainsString('110,000', (string) $data['visible_text']);
        $this->assertStringContainsString('wctbp-msg-button', (string) $data['html']);
        $this->assertStringNotContainsString('<script>', (string) $data['html']);

        // Unsaved body with explicit {link} keeps one short text link and no button.
        $_REQUEST['body'] = "{title}\n{price}\n{link}";
        $linked = $this->runAjax(static function (): void {
            Admin_Templates::ajaxTemplatePreview();
        });
        $linkData = $linked['data'] ?? [];
        $this->assertTrue($linkData['ok'] ?? false, (string) ($linkData['error'] ?? ''));
        $this->assertSame('text', $linkData['path'] ?? '');
        $this->assertFalse((bool) ($linkData['has_button'] ?? true));
        $this->assertStringNotContainsString('wctbp-msg-button', (string) $linkData['html']);
        $this->assertStringContainsString('href=', (string) $linkData['text']);

        // Unknown token fails cleanly with an error bubble.
        $_REQUEST['body'] = 'متن {bogus_token}';
        $bad = $this->runAjax(static function (): void {
            Admin_Templates::ajaxTemplatePreview();
        });
        $badData = $bad['data'] ?? [];
        $this->assertFalse($badData['ok'] ?? true);
        $this->assertStringContainsString('ناشناخته', (string) ($badData['error'] ?? ''));
        $this->assertStringContainsString('wctbp-msg-error', (string) ($badData['html'] ?? ''));

        // Script tags in the preview body are stripped/escaped.
        $_REQUEST['body'] = "<script>alert(1)</script>{title}";
        $xss = $this->runAjax(static function (): void {
            Admin_Templates::ajaxTemplatePreview();
        });
        $xssData = $xss['data'] ?? [];
        $this->assertTrue($xssData['ok'] ?? false);
        $this->assertStringNotContainsString('<script>', (string) $xssData['html']);
        // Live preview never writes to the templates table.
        $this->assertSame($templateCount, (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Plugin::table('templates')));
        $_REQUEST = [];
    }

    public function testButtonRejectedFallsBackToSingleTextLinkOnSendAndEdit(): void
    {
        $provider = Providers::get('telegram');
        $this->assertNotNull($provider);
        $token = '123456789:AA_button_fallback_token_12345';
        $fallback = 'سلام' . "\n" . '<a href="https://example.com/product/1">مشاهده محصول</a>';
        $this->http->when('sendMessage', HttpMock::apiError(400, 'Bad Request: inline keyboard is invalid'));
        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 555]));
        $send = $provider->send($token, '-100123', 'text', [
            'text' => 'سلام',
            'button_url' => 'https://example.com/product/1',
            'fallback_text' => $fallback,
        ]);
        $this->assertTrue($send['ok'] ?? false, (string) ($send['error'] ?? ''));
        $this->assertTrue((bool) ($send['button_fallback'] ?? false));
        $calls = $this->http->calls('sendMessage');
        $this->assertCount(2, $calls);
        $this->assertArrayHasKey('reply_markup', $calls[0]['body']);
        $this->assertArrayNotHasKey('reply_markup', $calls[1]['body']);
        $this->assertSame($fallback, $calls[1]['body']['text']);

        $this->http->reset();
        $this->http->when('editMessageText', HttpMock::apiError(400, 'Bad Request: reply_markup is invalid'));
        $this->http->when('editMessageText', HttpMock::ok(['message_id' => 555]));
        $edit = $provider->edit($token, '-100123', '555', 'text', 'text', 'سلام', 'https://example.com/product/1', $fallback);
        $this->assertTrue($edit['ok'] ?? false, (string) ($edit['error'] ?? ''));
        $this->assertTrue((bool) ($edit['button_fallback'] ?? false));
        $editCalls = $this->http->calls('editMessageText');
        $this->assertCount(2, $editCalls);
        $this->assertArrayHasKey('reply_markup', $editCalls[0]['body']);
        $this->assertArrayNotHasKey('reply_markup', $editCalls[1]['body']);
        $this->assertSame($fallback, $editCalls[1]['body']['text']);
    }

    public function testEndToEndPublishRetriesWithoutButtonAfterDefinitiveButtonRejection(): void
    {
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'کالای جایگزینی دکمه', 'price' => '77000']);
        $jobId = $this->assertQueued(Publisher::sync($productId, 0, (int) $dest['id'], 'manual', 0, true));
        $this->http->when('sendMessage', HttpMock::apiError(400, 'Bad Request: inline keyboard is invalid'));
        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 8080]));
        Queue::processJob($jobId);
        $job = $this->job($jobId);
        $this->assertNotNull($job);
        $this->assertSame('success', $job->status);
        $state = $this->state((int) $dest['id'], $productId);
        $this->assertNotNull($state);
        $this->assertSame('published', $state->state);
        $this->assertSame('8080', (string) $state->remote_message_id);
        $calls = $this->http->calls('sendMessage');
        $this->assertCount(2, $calls);
        $this->assertArrayHasKey('reply_markup', $calls[0]['body']);
        $this->assertArrayNotHasKey('reply_markup', $calls[1]['body']);
        $this->assertStringContainsString('<a href=', (string) $calls[1]['body']['text']);
    }

    public function testSaleTemplateShowsOldPriceAndDiscountOnlyWhenSaleIsValid(): void
    {
        $dest = $this->makeDestination('telegram');
        $saleTemplate = Templates::bySlug('sale', '');
        $this->assertNotNull($saleTemplate);

        $onSale = $this->makeProduct([
            'name' => 'کالای تخفیف‌دار',
            'regular_price' => '200000',
            'price' => '150000',
        ]);
        $saleRender = Publisher::render($onSale, 0, (int) $dest['id'], (int) $saleTemplate->id);
        $this->assertTrue($saleRender['ok'] ?? false, (string) ($saleRender['error'] ?? ''));
        $this->assertStringContainsString('150,000', (string) $saleRender['visible_text']);
        $this->assertStringContainsString('200,000', (string) $saleRender['visible_text']);
        $this->assertStringContainsString('تخفیف', (string) $saleRender['visible_text']);
        $this->assertStringContainsString('25', (string) $saleRender['visible_text']);

        $notOnSale = $this->makeProduct([
            'name' => 'کالای عادی فروش ویژه',
            'regular_price' => '200000',
            'price' => '200000',
        ]);
        $plainRender = Publisher::render($notOnSale, 0, (int) $dest['id'], (int) $saleTemplate->id);
        $this->assertTrue($plainRender['ok'] ?? false, (string) ($plainRender['error'] ?? ''));
        $this->assertStringContainsString('200,000', (string) $plainRender['visible_text']);
        $this->assertStringNotContainsString('قیمت قبلی', (string) $plainRender['visible_text']);
        $this->assertStringNotContainsString('تخفیف', (string) $plainRender['visible_text']);
    }

    public function testSingleProductDestructiveActionRequiresServerSideConfirmation(): void
    {
        global $wpdb;
        $admin = $this->makeAdminUser();
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'کالای تأیید حساس', 'price' => '60000']);
        States::upsert((int) $dest['id'], $productId, 0, [
            'state' => 'published',
            'remote_message_id' => '321321',
            'remote_kind' => 'text',
            'remote_media_identity' => 'text',
        ]);
        $jobsTable = Plugin::table('jobs');
        $base = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_product_action'),
            'do' => 'unpublish',
            'product_id' => (string) $productId,
            'variation_id' => '0',
            'destination_id' => (string) $dest['id'],
        ];
        // Without confirmation the action is refused.
        $_POST = $base;
        $this->captureRedirect(static function (): void {
            Admin_Products::handleProductAction();
        });
        $notice = get_transient('wctbp_notice_' . $admin);
        $this->assertIsArray($notice);
        $this->assertSame('error', $notice['type']);
        $this->assertStringContainsString('تأیید', (string) $notice['message']);
        $this->assertSame(0, (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$jobsTable} WHERE destination_id = %d AND product_id = %d AND operation = 'unpublish'",
            $dest['id'],
            $productId
        )));
        // With explicit confirmation the unpublish job is queued.
        $_POST['_wctbp_confirmed'] = '1';
        $this->captureRedirect(static function (): void {
            Admin_Products::handleProductAction();
        });
        $this->assertSame(1, (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$jobsTable} WHERE destination_id = %d AND product_id = %d AND operation = 'unpublish'",
            $dest['id'],
            $productId
        )));
        $this->clearPost();
    }

    public function testAllLegacyNavigationSlugsRemainAndPagesRenderNewStructure(): void
    {
        $this->makeAdminUser();
        foreach (['wctbp', 'wctbp-products', 'wctbp-channels', 'wctbp-templates', 'wctbp-queue', 'wctbp-schedules', 'wctbp-history', 'wctbp-settings', 'wctbp-migration'] as $slug) {
            $this->assertArrayHasKey($slug, Admin::PAGES);
        }
        $this->assertSame(['wctbp', 'wctbp-products', 'wctbp-channels', 'wctbp-settings'], Admin::MAIN_PAGES);
        $this->assertSame(['wctbp-templates', 'wctbp-queue', 'wctbp-schedules', 'wctbp-history', 'wctbp-migration'], Admin::ADVANCED_PAGES);

        $_GET = [];
        $dashboard = $this->capture(static function (): void {
            Admin::renderDashboard();
        });
        $this->assertStringContainsString('داشبورد', $dashboard);
        $this->assertStringContainsString('ابزارهای پیشرفته', $dashboard);
        $this->assertStringContainsString('گام‌های بعدی', $dashboard);
        $this->assertStringContainsString('وضعیت اتصال کانال‌ها', $dashboard);
        foreach (Admin::MAIN_PAGES as $slug) {
            $this->assertStringContainsString('page=' . $slug, $dashboard);
        }

        $products = $this->capture(static function (): void {
            Admin_Products::render();
        });
        $this->assertStringContainsString('جست‌وجو و انتخاب محصول', $products);
        $this->assertStringContainsString('عملیات گروهی', $products);

        $channels = $this->capture(static function (): void {
            \WCTBP\Admin_Destinations::render();
        });
        $this->assertStringContainsString('افزودن کانال جدید', $channels);
        $this->assertStringContainsString('مراحل افزودن کانال', $channels);

        $templates = $this->capture(static function (): void {
            Admin_Templates::render();
        });
        $this->assertStringContainsString('پیش‌نمایش زنده', $templates);
        $this->assertStringContainsString('data-wctbp-insert', $templates);

        $queue = $this->capture(static function (): void {
            \WCTBP\Admin_Queue::renderQueue();
        });
        $this->assertStringContainsString('در حال ارسال', $queue);
        $this->assertStringContainsString('نیازمند بررسی', $queue);

        $settings = $this->capture(static function (): void {
            Admin_Settings::render();
        });
        $this->assertStringContainsString('تنظیمات پیشرفته', $settings);

        $migration = $this->capture(static function (): void {
            Admin_Settings::renderMigration();
        });
        $this->assertStringContainsString('مشکلات رایج و راه‌حل', $migration);
        $this->assertStringContainsString('مهاجرت و عیب‌یابی', $migration);
    }

    public function testQueueAndHistoryUsePersianLabelsAndUnknownGuidance(): void
    {
        global $wpdb;
        $this->makeAdminUser();
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'کالای نامشخص نمایشی', 'price' => '51000']);
        States::upsert((int) $dest['id'], $productId, 0, [
            'state' => 'unknown',
            'remote_message_id' => '900',
            'remote_kind' => 'text',
            'remote_media_identity' => 'text',
        ]);
        $jobId = Queue::enqueue((int) $dest['id'], $productId, 0, 'publish', [], 0, '', false);
        $wpdb->update(Plugin::table('jobs'), [
            'status' => 'unknown',
            'result_code' => 'unknown_transport',
            'last_error' => 'timeout',
            'operation' => 'publish',
        ], ['id' => $jobId], ['%s', '%s', '%s', '%s'], ['%d']);

        $this->assertStringContainsString('در انتظار', Admin::jobStatusLabel('pending'));
        $this->assertStringContainsString('در حال ارسال', Admin::jobStatusLabel('running'));
        $this->assertStringContainsString('موفق', Admin::jobStatusLabel('success'));
        $this->assertStringContainsString('ناموفق', Admin::jobStatusLabel('failed'));
        $this->assertStringContainsString('نیازمند بررسی', Admin::jobStatusLabel('needs_review'));
        $this->assertStringContainsString('نامشخص', Admin::resultCodeLabel('unknown_transport'));
        $this->assertStringContainsString('کانال', Admin::errorHint('destination_inactive'));

        $queueHtml = $this->capture(static function (): void {
            \WCTBP\Admin_Queue::renderQueue();
        });
        $this->assertStringContainsString('کالای نامشخص نمایشی', $queueHtml);
        $this->assertStringContainsString('نیازمند بررسی', $queueHtml);
        $this->assertStringContainsString('پیش از هر اقدامی، کانال را بررسی کنید', $queueHtml);
        $this->assertStringContainsString('انتشار مجدد با تأیید', $queueHtml);
        $this->assertStringContainsString('خطای ارتباطی؛ وضعیت نامشخص', $queueHtml);

        \WCTBP\Events::log('job_success', 'info', 'پیام آزمایشی تاریخچه', [
            'destination_id' => (int) $dest['id'],
            'product_id' => $productId,
        ]);
        $historyHtml = $this->capture(static function (): void {
            \WCTBP\Admin_Queue::renderHistory();
        });
        $this->assertStringContainsString('کار موفق', $historyHtml);
        $this->assertStringContainsString('اطلاع', $historyHtml);
        $this->assertStringContainsString('پیام آزمایشی تاریخچه', $historyHtml);
    }
}
