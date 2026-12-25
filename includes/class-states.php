<?php
/**
 * Per product/variation + destination publication state.
 *
 * @package WCTBP
 */

declare(strict_types=1);

namespace WCTBP;

if (!defined('ABSPATH')) {
    exit;
}

final class States
{
    public const STATES = ['pending', 'published', 'unpublished', 'failed', 'unknown', 'needs_review'];

    public static function get(int $destinationId, int $productId, int $variationId = 0): ?object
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

    public static function getById(int $id): ?object
    {
        global $wpdb;
        if ($id < 1) {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Plugin::table('product_state') . ' WHERE id = %d', $id));
        return $row ?: null;
    }

    /** @return object[] */
    public static function forProduct(int $productId, int $variationId = 0): array
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . Plugin::table('product_state') . ' WHERE product_id = %d AND variation_id = %d ORDER BY destination_id ASC',
            $productId,
            $variationId
        )) ?: [];
    }

    /** @return object[] */
    public static function forDestination(int $destinationId, int $limit = 100): array
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . Plugin::table('product_state') . ' WHERE destination_id = %d ORDER BY updated_at DESC, id DESC LIMIT %d',
            $destinationId,
            max(1, $limit)
        )) ?: [];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function upsert(int $destinationId, int $productId, int $variationId, array $data): bool
    {
        global $wpdb;
        $table = Plugin::table('product_state');
        $existing = self::get($destinationId, $productId, $variationId);
        $now = Plugin::nowUtc();
        if (isset($data['state']) && !in_array((string) $data['state'], self::STATES, true)) {
            unset($data['state']);
        }
        if (!isset($data['updated_at'])) {
            $data['updated_at'] = $now;
        }
        if ($existing) {
            $formats = self::formats($data, ['state' => '%s', 'remote_message_id' => '%s', 'remote_kind' => '%s', 'remote_media_identity' => '%s', 'last_fingerprint' => '%s', 'last_error' => '%s', 'last_synced_at' => '%s', 'paused' => '%d', 'restore_on_stock' => '%d', 'updated_at' => '%s']);
            $saved = $wpdb->update($table, $data, ['id' => (int) $existing->id], $formats, ['%d']);
            return $saved !== false;
        }
        $data['destination_id'] = $destinationId;
        $data['product_id'] = $productId;
        $data['variation_id'] = $variationId;
        $data['created_at'] = $now;
        $data['updated_at'] = $now;
        $formats = self::formats($data, [
            'destination_id' => '%d', 'product_id' => '%d', 'variation_id' => '%d',
            'state' => '%s', 'remote_message_id' => '%s', 'remote_kind' => '%s',
            'remote_media_identity' => '%s', 'last_fingerprint' => '%s', 'last_error' => '%s',
            'last_synced_at' => '%s', 'paused' => '%d', 'restore_on_stock' => '%d',
            'created_at' => '%s', 'updated_at' => '%s',
        ]);
        return (bool) $wpdb->insert($table, $data, $formats);
    }

    /** @param array<string,mixed> $data @param array<string,string> $formats */
    private static function formats(array $data, array $formats): array
    {
        $out = [];
        foreach (array_keys($data) as $key) {
            $out[] = $formats[$key] ?? '%s';
        }
        return $out;
    }

    public static function setPaused(int $destinationId, int $productId, int $variationId, bool $paused): void
    {
        global $wpdb;
        $existing = self::get($destinationId, $productId, $variationId);
        if ($existing) {
            $wpdb->update(
                Plugin::table('product_state'),
                ['paused' => $paused ? 1 : 0, 'updated_at' => Plugin::nowUtc()],
                ['id' => (int) $existing->id],
                ['%d', '%s'],
                ['%d']
            );
            return;
        }
        self::upsert($destinationId, $productId, $variationId, [
            'state' => 'pending',
            'paused' => $paused ? 1 : 0,
        ]);
    }

    public static function countByState(): array
    {
        global $wpdb;
        $rows = $wpdb->get_results('SELECT state, COUNT(*) AS total FROM ' . Plugin::table('product_state') . ' GROUP BY state') ?: [];
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row->state] = (int) $row->total;
        }
        return $out;
    }

    public static function clearErrorField(int $destinationId, int $productId, int $variationId): void
    {
        global $wpdb;
        $existing = self::get($destinationId, $productId, $variationId);
        if ($existing) {
            $wpdb->update(Plugin::table('product_state'), ['last_error' => null], ['id' => (int) $existing->id], ['%s'], ['%d']);
        }
    }
}
