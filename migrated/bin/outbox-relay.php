<?php

declare(strict_types=1);

/**
 * MedCare CRM - outbox relay: publishes events still pending in event_outbox.
 *
 * Requests publish their own events right after the commit. This process sends
 * the ones that could not be published then (RabbitMQ down, request died after
 * the commit), oldest first, and deletes rows published more than 7 days ago.
 * Run exactly one relay per database: two relays only cause duplicates, which
 * the audit worker ignores.
 *
 * Run (same DB_* and RABBITMQ_* variables as the web app; DB_NAME must be the
 * PHP 8 database):
 *   Docker:  the outbox-relay service in docker-compose.yml
 *   Local:   php -d auto_prepend_file="$PWD/tests/bootstrap.php" bin/outbox-relay.php
 *
 * Stops cleanly on SIGTERM / SIGINT when ext-pcntl is loaded.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../classes/RabbitMqQueue.php';
require_once __DIR__ . '/../classes/EventOutbox.php';

const BATCH_SIZE      = 100;
const IDLE_SECONDS    = 2;
const PURGE_EVERY     = 3600; // seconds
const KEEP_DAYS       = 7;

$stopping = false;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    $onSignal = static function () use (&$stopping): void {
        $stopping = true;
    };
    pcntl_signal(SIGTERM, $onSignal);
    pcntl_signal(SIGINT, $onSignal);
}

$queue = RabbitMqQueue::create();
if (!$queue->isEnabled()) {
    fwrite(STDERR, "outbox-relay: RABBITMQ_ENABLED is off; nothing to do.\n");
    exit(1);
}

fwrite(STDOUT, sprintf("[%s] outbox-relay: started\n", date('Y-m-d H:i:s')));

$lastPurge = 0;

while (!$stopping) {
    $published = 0;

    try {
        $queue->reset(); // retry the broker after a failure in the last round
        $published = EventOutbox::relay($queue, BATCH_SIZE);

        if ($published > 0) {
            fwrite(STDOUT, sprintf("[%s] outbox-relay: published %d\n", date('Y-m-d H:i:s'), $published));
        }

        if (time() - $lastPurge >= PURGE_EVERY) {
            EventOutbox::purgePublished(KEEP_DAYS);
            $lastPurge = time();
        }
    } catch (Throwable $e) {
        // Class only: DB / broker error messages can contain host names.
        fwrite(STDERR, sprintf("[%s] outbox-relay: %s; retrying\n", date('Y-m-d H:i:s'), $e::class));
    }

    // A full batch means more may be waiting: go again at once.
    if ($published < BATCH_SIZE && !$stopping) {
        sleep(IDLE_SECONDS);
    }
}

$queue->close();
fwrite(STDOUT, sprintf("[%s] outbox-relay: stopped\n", date('Y-m-d H:i:s')));
exit(0);
