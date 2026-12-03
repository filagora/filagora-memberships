<?php

declare(strict_types=1);

use Filagora\Memberships\Models\BillingEventLog;
use Filagora\Memberships\Providers\PayPal\PayPalWebhookHandler;
use Filagora\Memberships\Tests\Support\PayPalFixtures as PayPal;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    PayPal::configure();
    $this->travelTo(now()->setTime(12, 0));
    $this->handler = app(PayPalWebhookHandler::class);
    $this->plan = PayPal::paidPlan();
});

function verifiedBy(string $status = 'SUCCESS'): void
{
    PayPal::fakeHttp(['paypal.test/v1/notifications/verify-webhook-signature' => Http::response(['verification_status' => $status])]);
}

/**
 * Hand a delivery to the handler. Asked for the subscription, PayPal answers with the event's own
 * resource, unless the test has said what PayPal holds.
 *
 * @param  array<string, mixed>  $payload
 */
function receive(array $payload, string $rawBody = ''): bool
{
    if (is_array($payload['resource'] ?? null)) {
        PayPal::holds($payload['resource'], replace: false);
    }

    return test()->handler->handle(PayPal::headers(), $payload, $rawBody);
}

function webhookLogs(): array
{
    return Log::channel('array')->getLogger()->getHandlers()[0]->getRecords();
}

it('applies a verified subscription event to the membership and records it once', function () {
    verifiedBy();
    $membership = PayPal::membership($this->plan, ['provider_subscription_id' => 'I-1']);
    $payload = PayPal::event('WH-EVT-1', 'BILLING.SUBSCRIPTION.ACTIVATED', PayPal::subscription('I-1'));

    expect(receive($payload))->toBeTrue();

    $log = BillingEventLog::where('event_id', 'WH-EVT-1')->first();

    expect($membership->refresh()->status)->toBe('active')
        ->and($log->provider)->toBe('paypal')
        ->and($log->event_type)->toBe('BILLING.SUBSCRIPTION.ACTIVATED')
        ->and($log->processing_status)->toBe('processed')
        ->and($log->processed_at)->not->toBeNull()
        ->and($log->error_message)->toBeNull()
        ->and($log->payload['resource']['id'])->toBe('I-1');
});

it('does not apply a delivery it has already processed', function () {
    verifiedBy();
    $membership = PayPal::membership($this->plan, ['provider_subscription_id' => 'I-1']);
    $payload = PayPal::event('WH-EVT-1', 'BILLING.SUBSCRIPTION.ACTIVATED', PayPal::subscription('I-1'));

    receive($payload);
    $membership->update(['status' => 'canceled']);

    expect(receive($payload))->toBeTrue()
        ->and($membership->refresh()->status)->toBe('canceled')
        ->and(BillingEventLog::count())->toBe(1);
});

it('refuses a delivery PayPal says is not genuine, records nothing of it, and logs it', function () {
    verifiedBy('FAILURE');
    $membership = PayPal::membership($this->plan, ['provider_subscription_id' => 'I-1']);
    $payload = PayPal::event('WH-FORGED', 'BILLING.SUBSCRIPTION.ACTIVATED', PayPal::subscription('I-1'));

    expect(receive($payload, json_encode($payload)))->toBeFalse()
        ->and($membership->refresh()->status)->toBe('pending')
        ->and(BillingEventLog::count())->toBe(0)
        ->and(webhookLogs()[0]['message'])->toBe('PayPal webhook signature verification failed.')
        ->and(webhookLogs()[0]['context'])->toMatchArray(['event_id' => 'WH-FORGED', 'paypal_verification_status' => 'FAILURE', 'transmission_id' => 'T-1', 'webhook_id_configured' => true]);
});

it('processes a failed delivery when PayPal sends it again and it verifies', function () {
    $membership = PayPal::membership($this->plan, ['provider_subscription_id' => 'I-1']);
    $payload = PayPal::event('WH-EVT-1', 'BILLING.SUBSCRIPTION.ACTIVATED', PayPal::subscription('I-1'));

    verifiedBy('FAILURE');
    receive($payload);

    verifiedBy('SUCCESS');
    // A fresh fake: the earlier stub would answer first.
    Http::swap(new Factory);
    PayPal::fakeHttp(['paypal.test/v1/notifications/verify-webhook-signature' => Http::response(['verification_status' => 'SUCCESS'])]);

    expect(receive($payload))->toBeTrue()
        ->and($membership->refresh()->status)->toBe('active')
        ->and(BillingEventLog::where('event_id', 'WH-EVT-1')->first()->processing_status)->toBe('processed')
        ->and(BillingEventLog::count())->toBe(1);
});

it('refuses, reports and logs a delivery it could not verify because PayPal could not be asked, recording nothing', function () {
    Exceptions::fake();
    PayPal::fakeHttp(['paypal.test/v1/notifications/verify-webhook-signature' => Http::response([], 500)]);
    $payload = PayPal::event('WH-EVT-1', 'BILLING.SUBSCRIPTION.ACTIVATED', PayPal::subscription('I-1'));

    expect(receive($payload))->toBeFalse();

    Exceptions::assertReportedCount(1);

    expect(BillingEventLog::count())->toBe(0)
        ->and(webhookLogs()[0]['message'])->toBe('PayPal webhook signature verification request failed.')
        ->and(webhookLogs()[0]['context']['paypal_status'])->toBe(500);
});

it('refuses a delivery without PayPal\'s signature headers without asking PayPal, reporting or recording it', function () {
    Exceptions::fake();
    PayPal::fakeHttp();

    expect(test()->handler->handle(array_fill_keys(array_keys(PayPal::headers()), ''), [], '{}'))->toBeFalse();

    $headers = PayPal::headers();
    $headers['paypal-transmission-sig'] = '';

    expect(test()->handler->handle($headers, PayPal::event('WH-EVT-1', 'BILLING.SUBSCRIPTION.ACTIVATED', PayPal::subscription('I-1'))))->toBeFalse();

    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'verify-webhook-signature'));
    Exceptions::assertNothingReported();

    expect(BillingEventLog::count())->toBe(0)
        ->and(webhookLogs()[0]['message'])->toBe('PayPal webhook refused: a signature header is missing.')
        ->and(webhookLogs()[1]['context']['missing_header'])->toBe('paypal-transmission-sig');
});

it('refuses and logs, without reporting, a delivery PayPal rejects as malformed', function () {
    Exceptions::fake();
    PayPal::fakeHttp(['paypal.test/v1/notifications/verify-webhook-signature' => Http::response(['name' => 'INVALID_REQUEST'], 400)]);
    $payload = PayPal::event('WH-EVT-1', 'BILLING.SUBSCRIPTION.ACTIVATED', PayPal::subscription('I-1'));

    expect(receive($payload))->toBeFalse();

    Exceptions::assertNothingReported();

    expect(BillingEventLog::count())->toBe(0)
        ->and(webhookLogs()[0]['level_name'])->toBe('WARNING')
        ->and(webhookLogs()[0]['context']['paypal_status'])->toBe(400);
});

it('acknowledges a verified delivery that names no event, without recording it', function () {
    verifiedBy();

    expect(receive(['summary' => 'ping']))->toBeTrue()
        ->and(receive(['id' => 'WH-1']))->toBeTrue()
        ->and(BillingEventLog::count())->toBe(0);
});

it('records an event it does not act on as processed', function () {
    verifiedBy();
    $membership = PayPal::membership($this->plan, ['provider_subscription_id' => 'I-1']);

    expect(receive(PayPal::event('WH-PAY', 'PAYMENT.SALE.COMPLETED', PayPal::subscription('I-1'))))->toBeTrue()
        ->and($membership->refresh()->status)->toBe('pending')
        ->and(BillingEventLog::first()->processing_status)->toBe('processed');
});

it('records a failure while applying an event, acknowledges it, and reports it', function () {
    Exceptions::fake();
    verifiedBy();
    PayPal::membership($this->plan, ['provider_subscription_id' => 'I-1']);
    $payload = PayPal::event('WH-EVT-1', 'BILLING.SUBSCRIPTION.ACTIVATED', PayPal::subscription('I-1', ['start_time' => 'not a date at all']));

    expect(receive($payload))->toBeTrue();

    Exceptions::assertReportedCount(1);
    $log = BillingEventLog::first();

    expect($log->processing_status)->toBe('failed')
        ->and($log->error_message)->not->toBeEmpty()
        ->and($log->processed_at)->toBeNull();
});

it('logs whether the body survives being decoded and encoded again, so a failed signature can be diagnosed', function () {
    verifiedBy('FAILURE');
    $payload = PayPal::event('WH-EVT-1', 'BILLING.SUBSCRIPTION.ACTIVATED', ['id' => 'I-1', 'url' => 'https://x.test/a']);

    receive($payload, json_encode($payload, JSON_UNESCAPED_SLASHES));
    receive([...$payload, 'id' => 'WH-EVT-2'], '{"id": "WH-EVT-2",  "padded": true}');

    $lossless = webhookLogs()[0]['context'];
    $lossy = webhookLogs()[1]['context'];

    expect($lossless['round_trip_is_lossless'])->toBeTrue()
        ->and($lossless['raw_body_crc32'])->toBe($lossless['reserialized_crc32'])
        ->and($lossless['transmission_sig'])->toBe('SIG')
        ->and($lossy['round_trip_is_lossless'])->toBeFalse()
        ->and($lossy['raw_body_crc32'])->not->toBe($lossy['reserialized_crc32']);
});

it('acts on each kind of subscription event and on no other', function (string $eventType, bool $acts) {
    verifiedBy();
    $membership = PayPal::membership($this->plan, ['provider_subscription_id' => 'I-1']);

    receive(PayPal::event('WH-EVT', $eventType, PayPal::subscription('I-1')));

    expect($membership->refresh()->meta['event_type'] ?? null)->toBe($acts ? $eventType : null);
})->with([
    ['BILLING.SUBSCRIPTION.CREATED', true],
    ['BILLING.SUBSCRIPTION.ACTIVATED', true],
    ['BILLING.SUBSCRIPTION.UPDATED', true],
    ['BILLING.SUBSCRIPTION.CANCELLED', true],
    ['BILLING.SUBSCRIPTION.EXPIRED', true],
    ['BILLING.SUBSCRIPTION.SUSPENDED', true],
    ['BILLING.SUBSCRIPTION.PAYMENT.FAILED', false],
    ['PAYMENT.SALE.COMPLETED', false],
]);

it('leaves the record of a processed event exactly as it was when a delivery that does not verify reuses its id', function () {
    $membership = PayPal::membership($this->plan, ['provider_subscription_id' => 'I-1']);
    verifiedBy();
    receive(PayPal::event('WH-EVT-1', 'BILLING.SUBSCRIPTION.ACTIVATED', PayPal::subscription('I-1')));
    $before = BillingEventLog::query()->sole()->getAttributes();

    Http::swap(new Factory);
    verifiedBy('FAILURE');
    $forged = PayPal::event('WH-EVT-1', 'FORGED.TYPE', ['id' => 'I-1', 'note' => str_repeat('x', 5000)]);

    expect(receive($forged))->toBeFalse()
        ->and(BillingEventLog::query()->sole()->getAttributes())->toBe($before)
        ->and($membership->refresh()->status)->toBe('active');
});

it('records nothing and asks PayPal nothing about a subscription when no webhook id is configured', function () {
    config(['filagora-memberships.paypal.webhook_id' => '']);
    PayPal::fakeHttp();

    expect(receive(PayPal::event('WH-EVT-1', 'BILLING.SUBSCRIPTION.ACTIVATED', PayPal::subscription('I-1'))))->toBeFalse()
        ->and(BillingEventLog::count())->toBe(0);
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/v1/billing/subscriptions/'));
});

it('applies what PayPal holds now, so an older event arriving after a cancellation does not reopen it', function () {
    verifiedBy();
    $membership = PayPal::membership($this->plan, ['provider_subscription_id' => 'I-1']);
    $cancelled = PayPal::subscription('I-1', ['status' => 'CANCELLED', 'status_update_time' => '2026-10-20T09:00:00Z', 'billing_info' => ['next_billing_time' => null]]);
    PayPal::holds($cancelled);

    receive(PayPal::event('WH-CANCEL', 'BILLING.SUBSCRIPTION.CANCELLED', $cancelled));
    $afterCancel = $membership->refresh()->status;

    // A retried ACTIVATED from before the cancellation, its snapshot still saying ACTIVE.
    expect(receive(PayPal::event('WH-OLD-ACTIVATE', 'BILLING.SUBSCRIPTION.ACTIVATED', PayPal::subscription('I-1'))))->toBeTrue()
        ->and($afterCancel)->toBe('canceled')
        ->and($membership->refresh()->status)->toBe('canceled')
        ->and($membership->isCurrentlyActive())->toBeFalse();
});

it('does not acknowledge a verified event while PayPal cannot be asked for the subscription, so PayPal sends it again', function () {
    Exceptions::fake();
    $membership = PayPal::membership($this->plan, ['provider_subscription_id' => 'I-1']);
    PayPal::fakeHttp([
        'paypal.test/v1/notifications/verify-webhook-signature' => Http::response(['verification_status' => 'SUCCESS']),
        'paypal.test/v1/billing/subscriptions/*' => Http::response([], 503),
    ]);
    $payload = PayPal::event('WH-EVT-1', 'BILLING.SUBSCRIPTION.ACTIVATED', PayPal::subscription('I-1'));

    expect(test()->handler->handle(PayPal::headers(), $payload))->toBeFalse()
        ->and($membership->refresh()->status)->toBe('pending')
        ->and(BillingEventLog::query()->sole()->processing_status)->toBe('failed');

    Http::swap(new Factory);
    verifiedBy();

    expect(receive($payload))->toBeTrue()
        ->and($membership->refresh()->status)->toBe('active')
        ->and(BillingEventLog::query()->sole()->processing_status)->toBe('processed');
});

it('acknowledges and records as failed an event for a subscription PayPal does not know', function () {
    Exceptions::fake();
    verifiedBy();
    $membership = PayPal::membership($this->plan, ['provider_subscription_id' => 'I-GONE']);

    expect(test()->handler->handle(PayPal::headers(), PayPal::event('WH-EVT-1', 'BILLING.SUBSCRIPTION.ACTIVATED', PayPal::subscription('I-GONE'))))->toBeTrue()
        ->and($membership->refresh()->status)->toBe('pending')
        ->and(BillingEventLog::query()->sole()->processing_status)->toBe('failed');
});

it('does not ask PayPal about a subscription no membership holds', function () {
    verifiedBy();

    expect(receive(PayPal::event('WH-EVT-1', 'BILLING.SUBSCRIPTION.ACTIVATED', PayPal::subscription('I-NOBODY'))))->toBeTrue();
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/v1/billing/subscriptions/'));
});
