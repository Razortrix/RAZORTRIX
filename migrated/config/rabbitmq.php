<?php

declare(strict_types=1);

/**
 * MedCare CRM - RabbitMQ configuration (read by classes/RabbitMqQueue.php).
 *
 * Returns an array; it defines no constants or functions, so it can be loaded
 * any number of times. Every value comes from the environment (migrated/.env
 * locally, docker-compose.yml in Docker), never from this file:
 *
 *   RABBITMQ_ENABLED             1 / 0             (default 0: events off)
 *   RABBITMQ_HOST                (default 127.0.0.1)
 *   RABBITMQ_PORT                (default 5672; 5671 with TLS)
 *   RABBITMQ_USER                required when enabled (no guest/guest default)
 *   RABBITMQ_PASSWORD            required when enabled
 *   RABBITMQ_VHOST               (default /)
 *   RABBITMQ_TLS                 1 / 0             (default 0)
 *   RABBITMQ_CONNECT_TIMEOUT     seconds           (default 1.0)
 *   RABBITMQ_RW_TIMEOUT          seconds           (default 3.0)
 *   RABBITMQ_CONFIRM_TIMEOUT     seconds to wait for the broker to confirm a
 *                                published message (default 2.0)
 *
 * Topology (declared idempotently by both the publisher and the worker, so a
 * message is never dropped because the worker has not started yet):
 *
 *   medcare.events (topic) --payment.recorded--> medcare.audit
 *                          --patient.created---> medcare.audit
 *   medcare.audit --rejected--> medcare.events.dlx (fanout) --> medcare.dead-letter
 *
 * Messages carry identifiers only (tenant_id, invoice_id, payment_id,
 * patient_id, amounts): never card data, national_id or contact details.
 *
 * No event is lost: each one is first written to the event_outbox table in the
 * same transaction as the payment / patient (classes/EventOutbox.php), then
 * published after the commit. During a broker outage requests still succeed and
 * bin/outbox-relay.php publishes the backlog later. Apply
 * database/migrations/2026_12_02_event_outbox.sql BEFORE enabling RabbitMQ.
 */

$env = static function (string $key, string $default = ''): string {
    $value = getenv($key);

    return $value === false || trim($value) === '' ? $default : trim($value);
};

return [
    'enabled' => filter_var($env('RABBITMQ_ENABLED', '0'), FILTER_VALIDATE_BOOL),

    'connection' => [
        'host'               => $env('RABBITMQ_HOST', '127.0.0.1'),
        'port'               => (int) $env('RABBITMQ_PORT', '5672'),
        'user'               => $env('RABBITMQ_USER'),
        'password'           => $env('RABBITMQ_PASSWORD'),
        'vhost'              => $env('RABBITMQ_VHOST', '/'),
        'tls'                => filter_var($env('RABBITMQ_TLS', '0'), FILTER_VALIDATE_BOOL),
        'connection_timeout' => (float) $env('RABBITMQ_CONNECT_TIMEOUT', '1.0'),
        'read_write_timeout' => (float) $env('RABBITMQ_RW_TIMEOUT', '3.0'),
        // Web requests publish and disconnect, so they need no heartbeat. The
        // long-running worker sets its own (see bin/queue-worker.php).
        'heartbeat'          => 0,
    ],

    'exchange'             => 'medcare.events',
    'dead_letter_exchange' => 'medcare.events.dlx',
    'dead_letter_queue'    => 'medcare.dead-letter',

    // queue name => routing keys bound to it on the 'exchange'.
    'queues' => [
        'medcare.audit' => ['payment.recorded', 'patient.created'],
    ],

    'publish_confirm_timeout' => (float) $env('RABBITMQ_CONFIRM_TIMEOUT', '2.0'),

    // Unacknowledged messages a worker holds at once.
    'prefetch' => 10,
];
