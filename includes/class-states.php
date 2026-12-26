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
    public const STATES = ['pending', 'published', 'unpublished', 'failed', 'unknown', 'needs_review', 'needs_action'];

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
            $formats = self::formats($data, ['state' => '%s', 'remote_message_id' => '%s', 'remote_kind' => '%s', 'remote_media_identity' => '%s', 'last_fingerprint' => '%s', 'product_fingerprint' => '%s', 'last_error' => '%s', 'last_synced_at' => '%s', 'paused' => '%d', 'restore_on_stock' => '%d', 'previous_remote_message_id' => '%s', 'previous_operation_id' => '%s', 'needs_action_reason' => '%s', 'updated_at' => '%s']);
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
            'remote_media_identity' => '%s', 'last_fingerprint' => '%s', 'product_fingerprint' => '%s', 'last_error' => '%s',
            'last_synced_at' => '%s', 'paused' => '%d', 'restore_on_stock' => '%d',
            'previous_remote_message_id' => '%s', 'previous_operation_id' => '%s', 'needs_action_reason' => '%s',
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
        } else {
            self::upsert($destinationId, $productId, $variationId, [
                'state' => 'pending',
                'paused' => $paused ? 1 : 0,
            ]);
        }
        if ($paused) {
            // Pending automatic sync work for this pair must not deliver
            // after the product was paused/left publish status.
            Queue::cancelPendingSync($destinationId, $productId, $variationId, 'paused');
        }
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

    /**
     * Per-destination state counts used by the dashboard detail view. Each
     * count is derived from that destination's own product_state rows only;
     * orphan rows whose destination no longer exists are excluded.
     *
     * @return array<int, array{published:int, unpublished:int, needs_sync:int, error:int, needs_action:int, total:int}>
     */
    public static function statsByDestination(): array
    {
        global $wpdb;
        $state = Plugin::table('product_state');
        $dest = Plugin::table('destinations');
        $rows = $wpdb->get_results(
            "SELECT s.destination_id AS destination_id, s.state AS state,
                    CASE WHEN s.remote_message_id <> '' AND s.state = 'published' THEN 1 ELSE 0 END AS has_published_remote,
                    CASE WHEN s.last_error IS NOT NULL AND s.last_error <> '' THEN 1 ELSE 0 END AS has_error
             FROM {$state} s INNER JOIN {$dest} d ON d.id = s.destination_id"
        ) ?: [];
        $out = [];
        foreach ($rows as $row) {
            $id = (int) $row->destination_id;
            if (!isset($out[$id])) {
                $out[$id] = ['published' => 0, 'unpublished' => 0, 'needs_sync' => 0, 'error' => 0, 'needs_action' => 0, 'total' => 0];
            }
            $stateName = (string) $row->state;
            $out[$id]['total']++;
            if ($stateName === 'published' && (int) $row->has_published_remote === 1) {
                $out[$id]['published']++;
            } elseif ($stateName === 'published') {
                // Published state without a remote message id is inconsistent
                // and needs a sync decision; never count it as published.
                $out[$id]['needs_sync']++;
            } elseif ($stateName === 'unpublished') {
                $out[$id]['unpublished']++;
            } elseif (in_array($stateName, ['pending', 'failed', 'unknown', 'needs_review', 'needs_action'], true) || (int) $row->has_error === 1) {
                $out[$id]['needs_sync']++;
            }
            if ((int) $row->has_error === 1 || in_array($stateName, ['failed', 'needs_action', 'needs_review', 'unknown'], true)) {
                $out[$id]['error']++;
            }
            if ($stateName === 'needs_action') {
                $out[$id]['needs_action']++;
            }
        }
        return $out;
    }

    /**
     * Per-provider state counts used by the dashboard. Each count is derived
     * from actual product_state rows of destinations belonging to that
     * provider only (never mixing Telegram and Bale).
     *
     * @return array<string, array{published:int, unpublished:int, needs_sync:int, error:int, needs_action:int, total:int}>
     */
    public static function statsByProvider(): array
    {
        global $wpdb;
        $out = [];
        foreach (Plugin::providers() as $provider) {
            $out[$provider] = ['published' => 0, 'unpublished' => 0, 'needs_sync' => 0, 'error' => 0, 'needs_action' => 0, 'total' => 0];
        }
        $perDestination = self::statsByDestination();
        $rows = $wpdb->get_results('SELECT id, provider FROM ' . Plugin::table('destinations')) ?: [];
        foreach ($rows as $row) {
            $destinationId = (int) $row->id;
            if (!isset($perDestination[$destinationId])) {
                continue;
            }
            $provider = (string) $row->provider;
            if (!isset($out[$provider])) {
                $out[$provider] = ['published' => 0, 'unpublished' => 0, 'needs_sync' => 0, 'error' => 0, 'needs_action' => 0, 'total' => 0];
            }
            foreach ($perDestination[$destinationId] as $key => $value) {
                $out[$provider][$key] += (int) $value;
            }
        }
        return $out;
    }

    /**
     * Unique managed products/variations and aggregate counts. Every count is
     * scoped to states whose destination row still exists so the numbers match
     * the drill-down lists and per-provider stats.
     *
     * @return array{unique_products:int, total_publications:int, needs_action:int, pending:int}
     */
    public static function summary(): array
    {
        global $wpdb;
        $state = Plugin::table('product_state');
        $dest = Plugin::table('destinations');
        $unique = (int) $wpdb->get_var("SELECT COUNT(*) FROM (SELECT DISTINCT s.product_id, s.variation_id FROM {$state} s INNER JOIN {$dest} d ON d.id = s.destination_id) t");
        $publications = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$state} s INNER JOIN {$dest} d ON d.id = s.destination_id WHERE s.state = 'published' AND s.remote_message_id <> ''");
        $needsAction = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$state} s INNER JOIN {$dest} d ON d.id = s.destination_id WHERE s.state = %s", 'needs_action'));
        $pending = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$state} s INNER JOIN {$dest} d ON d.id = s.destination_id WHERE s.state = 'pending'");
        return ['unique_products' => $unique, 'total_publications' => $publications, 'needs_action' => $needsAction, 'pending' => $pending];
    }

    /**
     * Filtered state rows for dashboard drill-down links. Joined with the
     * destination label/provider so the filtered list can show the channel.
     *
     * @param array<string, mixed> $args provider, state, error, needs_sync
     * @return object[]
     */
    public static function queryForAdmin(array $args = [], int $limit = 200): array
    {
        global $wpdb;
        $state = Plugin::table('product_state');
        $dest = Plugin::table('destinations');
        $where = [];
        $params = [];
        $provider = sanitize_key((string) ($args['provider'] ?? ''));
        if (in_array($provider, Plugin::providers(), true)) {
            $where[] = 'd.provider = %s';
            $params[] = $provider;
        }
        $st = sanitize_key((string) ($args['state'] ?? ''));
        if (in_array($st, self::STATES, true)) {
            if ($st === 'published') {
                // "published" means a real remote message id, matching the
                // dashboard/provider counters; broken rows surface in needs_sync.
                $where[] = "s.state = %s AND s.remote_message_id <> ''";
                $params[] = $st;
            } else {
                $where[] = 's.state = %s';
                $params[] = $st;
            }
        }
        if (!empty($args['error'])) {
            $where[] = "((s.last_error IS NOT NULL AND s.last_error <> '') OR s.state IN ('failed','needs_action','needs_review','unknown'))";
        } elseif (!empty($args['needs_sync'])) {
            $where[] = "(s.state IN ('pending','failed','unknown','needs_review','needs_action') OR (s.last_error IS NOT NULL AND s.last_error <> '') OR (s.state = 'published' AND (s.remote_message_id IS NULL OR s.remote_message_id = '')))";
        }
        $sql = "SELECT s.*, d.label AS destination_label, d.provider AS provider FROM {$state} s INNER JOIN {$dest} d ON d.id = s.destination_id";
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY s.updated_at DESC, s.id DESC LIMIT %d';
        $params[] = max(1, $limit);
        return $wpdb->get_results($wpdb->prepare($sql, ...$params)) ?: [];
    }

    /**
     * Distinct managed product/variation pairs for the dashboard unique count
     * drill-down. Includes inactive destinations (their states are still
     * managed) and excludes states whose destination row was deleted.
     *
     * @return array<int, array{product_id:int, variation_id:int, destinations:int, states:string, updated_at:string}>
     */
    public static function managedPairs(int $limit = 200): array
    {
        global $wpdb;
        $state = Plugin::table('product_state');
        $dest = Plugin::table('destinations');
        $limit = max(1, min(500, $limit));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT s.product_id, s.variation_id,
                    COUNT(DISTINCT s.destination_id) AS destinations,
                    GROUP_CONCAT(DISTINCT s.state ORDER BY s.state SEPARATOR ',') AS states,
                    MAX(s.updated_at) AS updated_at
             FROM {$state} s INNER JOIN {$dest} d ON d.id = s.destination_id
             GROUP BY s.product_id, s.variation_id
             ORDER BY MAX(s.updated_at) DESC, s.product_id DESC
             LIMIT %d",
            $limit
        )) ?: [];
        return array_map(static fn ($row): array => [
            'product_id' => (int) $row->product_id,
            'variation_id' => (int) $row->variation_id,
            'destinations' => (int) $row->destinations,
            'states' => (string) $row->states,
            'updated_at' => (string) $row->updated_at,
        ], $rows);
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
