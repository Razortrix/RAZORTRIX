<?php

declare(strict_types=1);

/**
 * Transactional outbox for RabbitMQ events (table event_outbox,
 * database/migrations/2026_12_02_event_outbox.sql).
 *
 * Why: publishing straight to RabbitMQ after a commit loses the event if the
 * broker is down at that moment. Instead:
 *   1. record()   - inside the SAME transaction as the payment / patient insert.
 *                   The event exists exactly when the write committed; if the
 *                   outbox insert fails, the whole write rolls back.
 *   2. dispatch() - right after the commit, in the same request: try to publish
 *                   now. On failure the row simply stays pending.
 *   3. relay()    - bin/outbox-relay.php publishes whatever is still pending
 *                   (broker was down, request died after commit, ...).
 * A row can be published twice (dispatch and relay race, or the broker confirm
 * is lost); consumers deduplicate on message_id.
 *
 * Rows hold the full JSON message from RabbitMqQueue::encodeEvent(): ids and
 * amounts only, already passed through redact_log_context().
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/RabbitMqQueue.php';

final class EventOutbox
{
    private const string COLUMNS = 'id, tenant_id, message_id, event, payload';

    /**
     * Store an event. Call inside the transaction of the write it describes.
     *
     * @param array<string, mixed> $data identifiers only
     * @return int the outbox row id, for dispatch()
     * @throws RuntimeException when the row cannot be written (the caller's transaction must roll back)
     */
    public static function record(int $tenantId, string $event, array $data): int
    {
        $message = RabbitMqQueue::encodeEvent($event, $tenantId, $data);

        $inserted = db_query(
            'INSERT INTO event_outbox (tenant_id, message_id, event, payload) VALUES (?, ?, ?, ?)',
            [$tenantId, $message['message_id'], $event, $message['body']]
        );
        if ($inserted === false) {
            throw new RuntimeException('event_outbox insert failed.');
        }

        return db_last_insert_id();
    }

    /**
     * After COMMIT: publish the given rows of this tenant now. Rows that fail
     * stay pending for bin/outbox-relay.php. Never throws.
     *
     * @param list<int> $outboxIds
     * @return int rows published
     */
    public static function dispatch(RabbitMqQueue $queue, int $tenantId, array $outboxIds): int
    {
        if ($outboxIds === [] || !$queue->isEnabled()) {
            return 0;
        }

        try {
            $placeholders = implode(', ', array_fill(0, count($outboxIds), '?'));
            $rows = db_fetch_all(db_query(
                'SELECT ' . self::COLUMNS . ' FROM event_outbox '
                . 'WHERE tenant_id = ? AND published_at IS NULL AND id IN (' . $placeholders . ') ORDER BY id',
                [$tenantId, ...$outboxIds]
            ));

            return self::publishRows($queue, $rows);
        } catch (Throwable $e) {
            error_log(sprintf('[QUEUE] Outbox dispatch failed (%s); the relay will retry.', $e::class));
            return 0;
        }
    }

    /**
     * Publish the oldest pending rows of ALL tenants, in id order. Used by the
     * relay process only: a system task, not a tenant request, so it is not
     * tenant-scoped; each message carries its own tenant_id.
     *
     * Stops at the first failed publish (broker down), so later events are not
     * sent before earlier ones.
     *
     * @return int rows published
     */
    public static function relay(RabbitMqQueue $queue, int $limit = 100): int
    {
        $rows = db_query(
            'SELECT ' . self::COLUMNS . ' FROM event_outbox '
            . 'WHERE published_at IS NULL ORDER BY id LIMIT ' . max(1, $limit)
        );
        if ($rows === false) {
            throw new RuntimeException('event_outbox read failed.');
        }

        return self::publishRows($queue, db_fetch_all($rows));
    }

    /**
     * Delete rows published more than $days days ago, at most $limit per call.
     *
     * @return int rows deleted
     */
    public static function purgePublished(int $days = 7, int $limit = 1000): int
    {
        $deleted = db_query(
            'DELETE FROM event_outbox WHERE published_at IS NOT NULL '
            . 'AND published_at < NOW() - INTERVAL ' . max(1, $days) . ' DAY LIMIT ' . max(1, $limit)
        );

        return $deleted === false ? 0 : $deleted->rowCount();
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private static function publishRows(RabbitMqQueue $queue, array $rows): int
    {
        $published = 0;

        foreach ($rows as $row) {
            $id       = (int) $row['id'];
            $tenantId = (int) $row['tenant_id'];

            $ok = $queue->publishEncoded((string) $row['event'], (string) $row['message_id'], (string) $row['payload']);

            db_query(
                'UPDATE event_outbox SET attempts = attempts + 1'
                . ($ok ? ', published_at = NOW()' : '')
                . ' WHERE id = ? AND tenant_id = ?',
                [$id, $tenantId]
            );

            if (!$ok) {
                break;
            }
            $published++;
        }

        return $published;
    }
}
