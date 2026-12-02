<?php

declare(strict_types=1);

use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AbstractConnection;
use PhpAmqpLib\Connection\AMQPConnectionConfig;
use PhpAmqpLib\Connection\AMQPConnectionFactory;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;

/**
 * Domain events over RabbitMQ (php-amqplib/php-amqplib).
 *
 * Events are not published straight from a request: BillingManager and
 * PatientManager write them to the event_outbox table inside their transaction
 * (classes/EventOutbox.php), and EventOutbox hands the stored messages to
 * publishEncoded() after the commit, or later from bin/outbox-relay.php.
 *
 * Publisher:
 * - Connects lazily on the first publish, with short timeouts.
 * - Persistent messages on a durable topic exchange, with publisher confirms:
 *   publishEncoded() returns true only after the broker has accepted the message.
 * - Never throws: if php-amqplib is missing or the broker is down it logs and
 *   returns false, and the message stays in the outbox. After the first error
 *   the publisher stays off until reset() (so a web request waits for at most
 *   one timeout; the relay resets it every round). The log line names the
 *   exception class only (its message can contain the host).
 *
 * Consumer (bin/queue-worker.php): consume() acks a message after the handler
 * returns and rejects it (no requeue, so it goes to the dead-letter queue) if
 * the handler throws or the body is not a valid event. Delivery is
 * at-least-once: handlers deduplicate on message_id (AuditEventHandler does).
 *
 * Message body (JSON), built by encodeEvent():
 *   {"message_id": "<32 hex>", "event": "payment.recorded", "tenant_id": 1,
 *    "occurred_at": "<ISO-8601>", "data": {"invoice_id": 5, "payment_id": 9, ...}}
 * "data" goes through redact_log_context() as a second guard: callers pass
 * identifiers only, and a sensitive key (card, national_id, phone, ...) is
 * replaced by [REDACTED] if one slips in.
 *
 * Configuration and topology: config/rabbitmq.php.
 */

require_once __DIR__ . '/../includes/helpers.php';

final class RabbitMqQueue
{
    private static ?self $shared = null;

    private ?AbstractConnection $connection = null;

    private ?AMQPChannel $channel = null;

    private bool $failed = false;

    private bool $nacked = false;

    /**
     * @param array<string, mixed> $config config/rabbitmq.php, with overrides applied
     */
    private function __construct(private readonly array $config)
    {
    }

    /** The process-wide publisher built from config/rabbitmq.php. Does not connect. */
    public static function fromConfig(): self
    {
        return self::$shared ??= self::create();
    }

    /**
     * A separate instance (e.g. for a worker), with config/rabbitmq.php values
     * overridden, for example ['connection' => ['heartbeat' => 30]].
     *
     * @param array<string, mixed> $overrides
     */
    public static function create(array $overrides = []): self
    {
        /** @var array<string, mixed> $config */
        $config = require __DIR__ . '/../config/rabbitmq.php';

        return new self(array_replace_recursive($config, $overrides));
    }

    /** A publisher that never connects (for callers and tests that want no RabbitMQ). */
    public static function disabled(): self
    {
        return new self(['enabled' => false]);
    }

    /** RABBITMQ_ENABLED is set: events are written to the outbox and published. */
    public function isEnabled(): bool
    {
        return (bool) ($this->config['enabled'] ?? false);
    }

    /**
     * After a failure: drop the broken connection so the next publish reconnects
     * (used by the relay). Does nothing while the connection is healthy.
     */
    public function reset(): void
    {
        if (!$this->failed) {
            return;
        }

        $this->close();
        $this->failed = false;
    }

    /**
     * Build the JSON message for an event. It is stored as-is in the outbox and
     * sent unchanged, so a retry carries the same message_id and occurred_at.
     *
     * @param string               $event e.g. 'payment.recorded' (also the routing key)
     * @param array<string, mixed> $data  identifiers only
     * @return array{message_id: string, body: string}
     * @throws RuntimeException when the data cannot be JSON-encoded
     */
    public static function encodeEvent(string $event, int $tenantId, array $data): array
    {
        $messageId = bin2hex(random_bytes(16));

        $body = json_encode([
            'message_id'  => $messageId,
            'event'       => $event,
            'tenant_id'   => $tenantId,
            'occurred_at' => (new DateTimeImmutable())->format(DATE_ATOM),
            'data'        => redact_log_context($data),
        ], JSON_UNESCAPED_SLASHES);

        if ($body === false) {
            throw new RuntimeException(sprintf('Event %s could not be JSON-encoded.', $event));
        }

        return ['message_id' => $messageId, 'body' => $body];
    }

    /**
     * Parse and validate a message body; null when it is not a valid event.
     *
     * @return array{message_id: string, event: string, tenant_id: int, occurred_at?: string, data: array<string, mixed>}|null
     */
    public static function decodeEvent(string $body): ?array
    {
        $event = json_decode($body, true);

        if (
            !is_array($event)
            || !is_string($event['message_id'] ?? null)
            || preg_match('/^[0-9a-f]{32}$/D', $event['message_id']) !== 1
            || !is_string($event['event'] ?? null)
            || !is_int($event['tenant_id'] ?? null)
            || $event['tenant_id'] < 1
            || !is_array($event['data'] ?? null)
        ) {
            return null;
        }

        return $event;
    }

    /**
     * Publish a message built by encodeEvent().
     *
     * @return bool true when the broker confirmed the message
     */
    public function publishEncoded(string $event, string $messageId, string $body): bool
    {
        if ($this->failed || !$this->isEnabled()) {
            return false;
        }

        try {
            $channel      = $this->channel();
            $this->nacked = false;

            $channel->basic_publish(
                new AMQPMessage($body, [
                    'content_type'  => 'application/json',
                    'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
                    'message_id'    => $messageId,
                    'timestamp'     => time(),
                    'type'          => $event,
                    'app_id'        => 'medcare-crm',
                ]),
                (string) $this->config['exchange'],
                $event
            );
            $channel->wait_for_pending_acks((float) $this->config['publish_confirm_timeout']);
        } catch (Throwable $e) {
            $this->fail('publish', $e);
            return false;
        }

        if ($this->nacked) {
            error_log(sprintf('[QUEUE] Broker rejected event %s (message %s).', $event, $messageId));
            return false;
        }

        return true;
    }

    /**
     * Consume a queue until $stop returns true or the connection closes.
     * Unlike publishing, connection errors are thrown: the worker should exit and
     * be restarted by its supervisor.
     *
     * @param callable(array{message_id: string, event: string, tenant_id: int, occurred_at?: string, data: array<string, mixed>}): void $handler
     * @param callable(): bool                                                                                                          $stop checked between messages
     */
    public function consume(string $queue, callable $handler, callable $stop): void
    {
        if (!$this->isEnabled()) {
            throw new RuntimeException('RabbitMQ is disabled (RABBITMQ_ENABLED).');
        }

        $channel = $this->channel();
        $channel->basic_qos(0, (int) $this->config['prefetch'], false);

        $channel->basic_consume(
            $queue,
            '',
            false,
            false, // manual ack
            false,
            false,
            static function (AMQPMessage $message) use ($handler): void {
                $event = self::decodeEvent($message->getBody());

                if ($event === null) {
                    error_log('[QUEUE] Malformed message moved to the dead-letter queue.');
                    $message->reject(false);
                    return;
                }

                try {
                    $handler($event);
                } catch (Throwable $e) {
                    error_log(sprintf(
                        '[QUEUE] Handler failed for %s (message %s): %s; moved to the dead-letter queue.',
                        $event['event'],
                        $event['message_id'],
                        $e::class
                    ));
                    $message->reject(false);
                    return;
                }

                $message->ack();
            }
        );

        while ($channel->is_consuming() && !$stop()) {
            try {
                // Wake up every few seconds to check $stop().
                $channel->wait(null, false, 5);
            } catch (AMQPTimeoutException) {
                // No message in this interval.
            }
        }
    }

    public function close(): void
    {
        try {
            $this->channel?->close();
            $this->connection?->close();
        } catch (Throwable) {
            // Closing a broken connection: nothing left to do.
        }

        $this->channel    = null;
        $this->connection = null;
    }

    public function __destruct()
    {
        $this->close();
    }

    private function channel(): AMQPChannel
    {
        if ($this->channel !== null) {
            return $this->channel;
        }

        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        if (is_file($autoload)) {
            require_once $autoload;
        }
        if (!class_exists(AMQPConnectionFactory::class)) {
            throw new RuntimeException('php-amqplib/php-amqplib is not installed (run composer install).');
        }

        $c = $this->config['connection'];
        if ((string) $c['user'] === '' || (string) $c['password'] === '') {
            throw new RuntimeException('RABBITMQ_USER / RABBITMQ_PASSWORD are not set.');
        }

        $amqp = new AMQPConnectionConfig();
        $amqp->setHost((string) $c['host']);
        $amqp->setPort((int) $c['port']);
        $amqp->setUser((string) $c['user']);
        $amqp->setPassword((string) $c['password']);
        $amqp->setVhost((string) $c['vhost']);
        $amqp->setIsSecure((bool) $c['tls']);
        $amqp->setConnectionTimeout((float) $c['connection_timeout']);
        $amqp->setReadTimeout((float) $c['read_write_timeout']);
        $amqp->setWriteTimeout((float) $c['read_write_timeout']);
        $amqp->setHeartbeat((int) $c['heartbeat']);
        if ((bool) $c['tls']) {
            $amqp->setSslVerify(true);
            $amqp->setSslVerifyName(true);
        }

        $this->connection = AMQPConnectionFactory::create($amqp);
        $channel          = $this->connection->channel();

        $this->declareTopology($channel);

        $channel->confirm_select();
        $channel->set_nack_handler(function (): void {
            $this->nacked = true;
        });

        return $this->channel = $channel;
    }

    /** Idempotent: re-declaring with the same settings is a no-op on the broker. */
    private function declareTopology(AMQPChannel $channel): void
    {
        $exchange   = (string) $this->config['exchange'];
        $dlx        = (string) $this->config['dead_letter_exchange'];
        $deadLetter = (string) $this->config['dead_letter_queue'];

        // exchange_declare(name, type, passive, durable, auto_delete)
        $channel->exchange_declare($exchange, 'topic', false, true, false);
        $channel->exchange_declare($dlx, 'fanout', false, true, false);

        // queue_declare(name, passive, durable, exclusive, auto_delete)
        $channel->queue_declare($deadLetter, false, true, false, false);
        $channel->queue_bind($deadLetter, $dlx);

        /** @var array<string, list<string>> $queues */
        $queues = $this->config['queues'];
        foreach ($queues as $queue => $routingKeys) {
            $channel->queue_declare(
                $queue,
                false,
                true,
                false,
                false,
                false,
                new AMQPTable(['x-dead-letter-exchange' => $dlx])
            );
            foreach ($routingKeys as $routingKey) {
                $channel->queue_bind($queue, $exchange, $routingKey);
            }
        }
    }

    private function fail(string $operation, Throwable $e): void
    {
        $this->failed = true;
        $this->close();
        error_log(sprintf(
            '[QUEUE] RabbitMQ %s failed (%s); publishing is off until reset().',
            $operation,
            $e::class
        ));
    }
}
