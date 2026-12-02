<?php

declare(strict_types=1);

/**
 * Writes one audit_logs row per RabbitMQ event (used by bin/queue-worker.php).
 *
 *   payment.recorded -> action 'payment_recorded', entity 'payment', entity_id = payment_id
 *   patient.created  -> action 'patient_created',  entity 'patient', entity_id = patient_id
 *
 * Deduplicated: audit_logs.message_id is unique, so a redelivered message
 * (at-least-once delivery, or an outbox row published twice) is ignored instead
 * of writing a second row. Every row is written with the event's tenant_id.
 *
 * Throws on an unknown event, a missing id or a failed insert; the worker then
 * moves the message to the dead-letter queue.
 */

require_once __DIR__ . '/../config/db.php';

final class AuditEventHandler
{
    /** event => [audit action, entity type, data key of the entity id, data key of the user id] */
    private const array EVENTS = [
        'payment.recorded' => ['payment_recorded', 'payment', 'payment_id', 'recorded_by'],
        'patient.created'  => ['patient_created', 'patient', 'patient_id', null],
    ];

    /**
     * @param array{message_id: string, event: string, tenant_id: int, data: array<string, mixed>} $event
     *        as returned by RabbitMqQueue::decodeEvent()
     * @return bool true when a row was written, false when the message was already logged
     */
    public function handle(array $event): bool
    {
        $mapping = self::EVENTS[$event['event']] ?? null;
        if ($mapping === null) {
            throw new UnexpectedValueException('Unknown event type.');
        }

        [$action, $entityType, $entityKey, $userKey] = $mapping;

        $entityId = $event['data'][$entityKey] ?? null;
        if (!is_int($entityId) || $entityId < 1) {
            throw new UnexpectedValueException('Event has no valid entity id.');
        }

        $userId = $userKey !== null ? ($event['data'][$userKey] ?? null) : null;
        if (!is_int($userId) || $userId < 1) {
            $userId = null;
        }

        // The data was redacted by the publisher: identifiers and amounts only.
        $details = json_encode($event['data'], JSON_UNESCAPED_SLASHES);

        // "id = id" makes a duplicate message_id a no-op (rowCount() 0) rather than an error.
        $stmt = db_query(
            'INSERT INTO audit_logs (tenant_id, user_id, action, entity_type, entity_id, details, message_id) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE id = id',
            [$event['tenant_id'], $userId, $action, $entityType, $entityId, $details === false ? null : $details, $event['message_id']]
        );
        if ($stmt === false) {
            throw new RuntimeException('audit_logs insert failed.');
        }

        return $stmt->rowCount() === 1;
    }
}
