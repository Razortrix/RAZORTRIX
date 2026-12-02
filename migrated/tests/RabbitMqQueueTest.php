<?php

declare(strict_types=1);

namespace MedCare\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RabbitMqQueue;

/**
 * classes/RabbitMqQueue.php message format and fail-open behaviour. No broker
 * and no database needed. Synthetic values only (4111... is the public Visa
 * test number).
 */
#[Group('queue')]
#[Group('security')]
final class RabbitMqQueueTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__) . '/vendor/autoload.php';
        require_once dirname(__DIR__) . '/classes/RabbitMqQueue.php';
    }

    #[Test]
    public function anEncodedEventDecodesToTheSameEvent(): void
    {
        $message = RabbitMqQueue::encodeEvent('payment.recorded', 3, ['invoice_id' => 5, 'payment_id' => 9, 'amount' => '25.00']);

        $event = RabbitMqQueue::decodeEvent($message['body']);

        self::assertNotNull($event);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $message['message_id']);
        self::assertSame($message['message_id'], $event['message_id']);
        self::assertSame('payment.recorded', $event['event']);
        self::assertSame(3, $event['tenant_id']);
        self::assertSame(['invoice_id' => 5, 'payment_id' => 9, 'amount' => '25.00'], $event['data']);
        self::assertArrayHasKey('occurred_at', $event);
    }

    #[Test]
    public function everyEventGetsItsOwnMessageId(): void
    {
        self::assertNotSame(
            RabbitMqQueue::encodeEvent('patient.created', 1, ['patient_id' => 1])['message_id'],
            RabbitMqQueue::encodeEvent('patient.created', 1, ['patient_id' => 1])['message_id']
        );
    }

    #[Test]
    public function cardDataAndPiiNeverReachAMessage(): void
    {
        $body = RabbitMqQueue::encodeEvent('payment.recorded', 1, [
            'payment_id'  => 9,
            'card_number' => '4111 1111 1111 1111',
            'national_id' => 'S1234567D',
            'phone'       => '+6591234567',
            'note'        => 'paid with 4111111111111111',
        ])['body'];

        self::assertStringNotContainsString('4111', $body);
        self::assertStringNotContainsString('S1234567D', $body);
        self::assertStringNotContainsString('91234567', $body);
        self::assertSame(9, RabbitMqQueue::decodeEvent($body)['data']['payment_id'] ?? null);
    }

    #[Test]
    public function invalidMessagesAreRejected(): void
    {
        $valid = [
            'message_id' => str_repeat('a', 32),
            'event'      => 'patient.created',
            'tenant_id'  => 1,
            'data'       => ['patient_id' => 1],
        ];
        self::assertNotNull(RabbitMqQueue::decodeEvent((string) json_encode($valid)));

        $invalid = [
            'not JSON'            => 'not json',
            'missing message_id'  => json_encode(array_diff_key($valid, ['message_id' => 1])),
            'bad message_id'      => json_encode(['message_id' => "abc\n"] + $valid),
            'tenant 0'            => json_encode(['tenant_id' => 0] + $valid),
            'tenant as string'    => json_encode(['tenant_id' => '1'] + $valid),
            'missing data'        => json_encode(array_diff_key($valid, ['data' => 1])),
        ];
        foreach ($invalid as $case => $body) {
            self::assertNull(RabbitMqQueue::decodeEvent((string) $body), $case);
        }
    }

    #[Test]
    public function aDisabledQueueNeverPublishes(): void
    {
        $queue = RabbitMqQueue::disabled();

        self::assertFalse($queue->isEnabled());
        self::assertFalse($queue->publishEncoded('patient.created', str_repeat('a', 32), '{}'));
    }

    #[Test]
    public function phpunitRunsWithRabbitMqOff(): void
    {
        // phpunit.xml.dist forces RABBITMQ_ENABLED=0 so tests never publish.
        self::assertFalse(RabbitMqQueue::create()->isEnabled());
    }

    #[Test]
    public function anUnreachableBrokerFailsOpenAndCanBeRetried(): void
    {
        $this->expectErrorLog();

        // Port 1 on localhost: connection refused at once.
        $queue = RabbitMqQueue::create([
            'enabled'    => true,
            'connection' => ['host' => '127.0.0.1', 'port' => 1, 'user' => 'test', 'password' => 'test', 'connection_timeout' => 0.5],
        ]);

        self::assertTrue($queue->isEnabled());
        self::assertFalse($queue->publishEncoded('patient.created', str_repeat('a', 32), '{}'));
        // Still off without trying again, until reset().
        self::assertFalse($queue->publishEncoded('patient.created', str_repeat('b', 32), '{}'));
        $queue->reset();
        self::assertFalse($queue->publishEncoded('patient.created', str_repeat('c', 32), '{}'));
    }
}
