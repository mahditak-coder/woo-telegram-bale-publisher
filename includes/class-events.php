<?php
/**
 * Sanitized custom event log (no secrets).
 *
 * @package WCTBP
 */

declare(strict_types=1);

namespace WCTBP;

if (!defined('ABSPATH')) {
    exit;
}

final class Events
{
    /** @param array<string,mixed> $context */
    public static function log(string $event, string $severity = 'info', string $message = '', array $context = []): void
    {
        global $wpdb;
        $event = sanitize_key($event);
        if ($event === '') {
            return;
        }
        $severity = in_array($severity, ['info', 'warning', 'error'], true) ? $severity : 'info';
        $context = Crypto::scrub($context);
        $wpdb->insert(Plugin::table('events'), [
            'destination_id' => isset($context['destination_id']) && (int) $context['destination_id'] > 0 ? (int) $context['destination_id'] : null,
            'job_id' => isset($context['job_id']) && (int) $context['job_id'] > 0 ? (int) $context['job_id'] : null,
            'product_id' => isset($context['product_id']) && (int) $context['product_id'] > 0 ? (int) $context['product_id'] : null,
            'event' => $event,
            'severity' => $severity,
            'message' => Crypto::redact($message),
            'context_json' => $context ? wp_json_encode($context, JSON_UNESCAPED_UNICODE) : null,
            'created_at' => Plugin::nowUtc(),
        ], ['%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s']);
    }

    /** @return object[] */
    public static function recent(int $limit = 50, ?int $destinationId = null, ?int $productId = null): array
    {
        global $wpdb;
        $table = Plugin::table('events');
        $where = [];
        $args = [];
        if ($destinationId !== null && $destinationId > 0) {
            $where[] = 'destination_id = %d';
            $args[] = $destinationId;
        }
        if ($productId !== null && $productId > 0) {
            $where[] = 'product_id = %d';
            $args[] = $productId;
        }
        $sql = "SELECT * FROM {$table}";
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY id DESC LIMIT %d';
        $args[] = max(1, $limit);
        return $wpdb->get_results($wpdb->prepare($sql, ...$args)) ?: [];
    }
}
