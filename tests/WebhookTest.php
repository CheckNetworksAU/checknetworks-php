<?php

declare(strict_types=1);

use CheckNetworks\Webhook;
use CheckNetworks\WebhookEvent;
use CheckNetworks\WebhookException;

// Webhook::verify() against deliveries signed here as the API signs them
// (packages/core's WebhookSignature, #5746). The secrets are made up.

const WEBHOOK_TEST_SECRET = 'whsec_test_not_a_real_secret';

function webhookBody(): string
{
    return json_encode([
        'eventId' => '3b2f6a0e-8c1d-4e7f-9a5b-2d4c6e8f0a1b',
        'eventType' => 'ping',
        'occurredAt' => '2026-11-21T02:00:00+00:00',
        'sequence' => 7,
        'apiVersion' => '2',
        'livemode' => false,
        'test' => true,
        'accountId' => '840100',
        'resourceUrl' => null,
        'data' => ['message' => 'Test delivery from Check Networks.'],
    ], JSON_THROW_ON_ERROR);
}

/** The header the API sends: one v1 per secret, over "<t>.<body>". */
function webhookHeader(string $body, int $timestamp, string ...$secrets): string
{
    $header = "t={$timestamp}";
    foreach ($secrets as $secret) {
        $header .= ',v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    return $header;
}

function webhookRefusal(callable $verify): WebhookException
{
    try {
        $verify();
    } catch (WebhookException $e) {
        return $e;
    }

    throw new RuntimeException('Webhook::verify() accepted the delivery.');
}

it('verifies a signed delivery and returns the decoded event', function (): void {
    $body = webhookBody();

    $event = Webhook::verify($body, webhookHeader($body, time(), WEBHOOK_TEST_SECRET), WEBHOOK_TEST_SECRET);

    expect($event)->toBeInstanceOf(WebhookEvent::class)
        ->and($event->eventId)->toBe('3b2f6a0e-8c1d-4e7f-9a5b-2d4c6e8f0a1b')
        ->and($event->eventType)->toBe('ping')
        ->and($event->occurredAt)->toBe('2026-11-21T02:00:00+00:00')
        ->and($event->data)->toBe(['message' => 'Test delivery from Check Networks.'])
        ->and($event->sequence)->toBe(7)
        ->and($event->apiVersion)->toBe('2')
        ->and($event->livemode)->toBeFalse()
        ->and($event->test)->toBeTrue()
        ->and($event->accountId)->toBe('840100')
        ->and($event->resourceUrl)->toBeNull()
        ->and($event->envelope)->toBe(json_decode($body, true));
});

it('refuses a body changed after it was signed', function (): void {
    $body = webhookBody();
    $header = webhookHeader($body, time(), WEBHOOK_TEST_SECRET);
    $tampered = str_replace('"sequence":7', '"sequence":8', $body);

    expect($tampered)->not->toBe($body);
    $e = webhookRefusal(fn () => Webhook::verify($tampered, $header, WEBHOOK_TEST_SECRET));

    expect($e->getCode())->toBe(WebhookException::NO_MATCHING_SIGNATURE)
        ->and($e->reason)->toBe('no_matching_signature');
});

it('refuses a delivery signed with another secret', function (): void {
    $body = webhookBody();
    $header = webhookHeader($body, time(), 'whsec_test_some_other_secret');

    $e = webhookRefusal(fn () => Webhook::verify($body, $header, WEBHOOK_TEST_SECRET));

    expect($e->getCode())->toBe(WebhookException::NO_MATCHING_SIGNATURE)
        ->and($e->getMessage())->not->toContain(WEBHOOK_TEST_SECRET)
        ->and($e->getMessage())->not->toContain(substr($header, (int) strpos($header, 'v1=') + 3));
});

it('refuses a timestamp more than 300 seconds old', function (): void {
    $body = webhookBody();
    $header = webhookHeader($body, time() - 301, WEBHOOK_TEST_SECRET);

    $e = webhookRefusal(fn () => Webhook::verify($body, $header, WEBHOOK_TEST_SECRET));

    expect($e->getCode())->toBe(WebhookException::STALE_TIMESTAMP)
        ->and($e->reason)->toBe('stale_timestamp');
});

it('refuses a timestamp more than 300 seconds ahead', function (): void {
    $body = webhookBody();
    $header = webhookHeader($body, time() + 301, WEBHOOK_TEST_SECRET);

    expect(webhookRefusal(fn () => Webhook::verify($body, $header, WEBHOOK_TEST_SECRET))->getCode())
        ->toBe(WebhookException::STALE_TIMESTAMP);
});

it('accepts an older timestamp inside a tolerance it is given, and refuses one outside it', function (): void {
    $body = webhookBody();
    $tenMinutesAgo = webhookHeader($body, time() - 600, WEBHOOK_TEST_SECRET);

    expect(Webhook::verify($body, $tenMinutesAgo, WEBHOOK_TEST_SECRET, tolerance: 900)->eventType)->toBe('ping')
        ->and(webhookRefusal(fn () => Webhook::verify($body, $tenMinutesAgo, WEBHOOK_TEST_SECRET, tolerance: 60))->getCode())
        ->toBe(WebhookException::STALE_TIMESTAMP);
});

it('accepts a header with two v1 values when the second one matches', function (): void {
    $body = webhookBody();
    // During a rotation the new secret signs first and the old one second.
    $header = webhookHeader($body, time(), 'whsec_test_the_new_secret', WEBHOOK_TEST_SECRET);

    expect(substr_count($header, ',v1='))->toBe(2)
        ->and(Webhook::verify($body, $header, WEBHOOK_TEST_SECRET)->eventId)->toBe('3b2f6a0e-8c1d-4e7f-9a5b-2d4c6e8f0a1b');
});

it('refuses a malformed or missing header', function (?string $header): void {
    $e = webhookRefusal(fn () => Webhook::verify(webhookBody(), $header, WEBHOOK_TEST_SECRET));

    expect($e->getCode())->toBe(WebhookException::MALFORMED_HEADER)
        ->and($e->reason)->toBe('malformed_header');
})->with([
    'missing' => [null],
    'empty' => [''],
    'no timestamp' => ['v1='.str_repeat('a', 64)],
    'no signature' => ['t=1700000000'],
    'short signature' => ['t=1700000000,v1=abc123'],
    'another scheme only' => ['t=1700000000,v0='.str_repeat('a', 64)],
    'not hex' => ['t=1700000000,v1='.str_repeat('z', 64)],
]);

it('refuses a signed body that is not a JSON event', function (string $body): void {
    $header = webhookHeader($body, time(), WEBHOOK_TEST_SECRET);

    $e = webhookRefusal(fn () => Webhook::verify($body, $header, WEBHOOK_TEST_SECRET));

    expect($e->getCode())->toBe(WebhookException::INVALID_BODY)
        ->and($e->reason)->toBe('invalid_body');
})->with([
    'not JSON' => ['{"eventId":'],
    'a list' => ['[1,2]'],
    'no eventType' => ['{"eventId":"x","data":{}}'],
]);

it('checks the signature before the timestamp, so a stale refusal means the delivery was ours', function (): void {
    $body = webhookBody();
    $staleAndForged = webhookHeader($body, time() - 3600, 'whsec_test_some_other_secret');

    expect(webhookRefusal(fn () => Webhook::verify($body, $staleAndForged, WEBHOOK_TEST_SECRET))->getCode())
        ->toBe(WebhookException::NO_MATCHING_SIGNATURE);
});
