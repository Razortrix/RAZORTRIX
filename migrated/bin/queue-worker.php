<?php

declare(strict_types=1);

/**
 * MedCare CRM - RabbitMQ worker: writes the audit trail from domain events.
 *
 * Consumes the "medcare.audit" queue (config/rabbitmq.php) and writes one
 * audit_logs row per event with classes/AuditEventHandler.php (tenant-scoped,
 * deduplicated on message_id). An unknown event, a missing id or a failed
 * insert is rejected to the dead-letter queue (medcare.dead-letter) instead of
 * being retried forever.
 *
 * Needs database/migrations/2026_12_02_event_outbox.sql (audit_logs.message_id).
 *
 * Run (same DB_* and RABBITMQ_* variables as the web app; DB_NAME must be the
 * PHP 8 database):
 *   Docker:  the queue-worker service in docker-compose.yml
 *   Local:   php -d auto_prepend_file="$PWD/tests/bootstrap.php" bin/queue-worker.php
 *            (tests/bootstrap.php loads .env and points DB_NAME at DB_NAME_MIGRATED)
 *
 * Stops cleanly on SIGTERM / SIGINT when ext-pcntl is loaded; an unacknowledged
 * message is redelivered and then deduplicated.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../classes/RabbitMqQueue.php';
require_once __DIR__ . '/../classes/AuditEventHandler.php';

const AUDIT_QUEUE = 'medcare.audit';

$stopping = false;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    $onSignal = static function () use (&$stopping): void {
        $stopping = true;
    };
    pcntl_signal(SIGTERM, $onSignal);
    pcntl_signal(SIGINT, $onSignal);
}

$handler = new AuditEventHandler();

// Long-lived connection: heartbeat so the broker notices a dead worker; the
// read/write timeout must be at least twice the heartbeat.
$queue = RabbitMqQueue::create(['connection' => ['heartbeat' => 30, 'read_write_timeout' => 60.0]]);

fwrite(STDOUT, sprintf("[%s] queue-worker: consuming %s\n", date('Y-m-d H:i:s'), AUDIT_QUEUE));

try {
    $queue->consume(
        AUDIT_QUEUE,
        static function (array $event) use ($handler): void {
            $handler->handle($event);
        },
        // A closure with use (&...), not fn(): an arrow function would copy the
        // value once and never see the signal handler's change.
        static function () use (&$stopping): bool {
            return $stopping;
        }
    );
} catch (Throwable $e) {
    // Class only: connection error messages can contain the broker host.
    fwrite(STDERR, sprintf("[%s] queue-worker: stopped on %s\n", date('Y-m-d H:i:s'), $e::class));
    $queue->close();
    exit(1);
}

$queue->close();
fwrite(STDOUT, sprintf("[%s] queue-worker: stopped\n", date('Y-m-d H:i:s')));
exit(0);
