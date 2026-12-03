<?php

declare(strict_types=1);

use Filagora\Memberships\Tests\Support\PayPalFixtures as PayPal;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    PayPal::configure();
    PayPal::fakeHttp();
    $this->travelTo(now()->setTime(12, 0));
    $this->plan = PayPal::paidPlan();
});

function askedPayPalFor(string $subscriptionId): bool
{
    return Http::recorded(fn ($request) => $request->method() === 'GET' && str_ends_with($request->url(), '/v1/billing/subscriptions/'.$subscriptionId))->isNotEmpty();
}

it('ends a membership whose cancellation never arrived, once its paid period has passed', function () {
    $membership = PayPal::membership($this->plan, ['provider_subscription_id' => 'I-1', 'status' => 'active', 'current_period_end' => now()->subDays(3)]);
    PayPal::holds(PayPal::subscription('I-1', ['status' => 'CANCELLED', 'billing_info' => ['next_billing_time' => null]]));

    $this->artisan('filagora:memberships:reconcile')->expectsOutputToContain('checked=1, updated=1, failed=0')->assertExitCode(0);

    expect($membership->refresh()->status)->toBe('canceled')
        ->and($membership->isCurrentlyActive())->toBeFalse()
        ->and($membership->meta['event_type'])->toBe('RECONCILE');
});

it('moves a renewed membership on to its new paid period', function () {
    $membership = PayPal::membership($this->plan, ['provider_subscription_id' => 'I-1', 'status' => 'active', 'current_period_end' => now()->subDays(2)]);
    PayPal::holds(PayPal::subscription('I-1', ['status' => 'ACTIVE', 'billing_info' => ['next_billing_time' => now()->addDays(28)->toIso8601String()]]));

    $this->artisan('filagora:memberships:reconcile')->assertExitCode(0);

    expect($membership->refresh()->status)->toBe('active')
        ->and($membership->current_period_end->equalTo(now()->addDays(28)))->toBeTrue();
});

it('leaves alone memberships still inside their paid period, ended ones, pending ones and other providers', function () {
    PayPal::membership($this->plan, ['provider_subscription_id' => 'I-CURRENT', 'status' => 'active', 'current_period_end' => now()->addDays(5)]);
    PayPal::membership($this->plan, ['provider_subscription_id' => 'I-ENDED', 'status' => 'canceled', 'current_period_end' => now()->subDays(5)]);
    PayPal::membership($this->plan, ['provider_subscription_id' => 'I-PENDING', 'status' => 'pending']);
    PayPal::membership($this->plan, ['provider' => 'local', 'status' => 'active', 'current_period_end' => now()->subDays(5)]);
    PayPal::membership($this->plan, ['provider_subscription_id' => 'I-JUST', 'status' => 'active', 'current_period_end' => now()->subHours(2)]);

    $this->artisan('filagora:memberships:reconcile')->expectsOutputToContain('checked=0')->assertExitCode(0);

    Http::assertNothingSent();
});

it('carries on past a subscription PayPal cannot answer for, reports it and fails the run', function () {
    Exceptions::fake();
    $broken = PayPal::membership($this->plan, ['provider_subscription_id' => 'I-GONE', 'status' => 'active', 'current_period_end' => now()->subDays(3)]);
    $fine = PayPal::membership($this->plan, ['provider_subscription_id' => 'I-1', 'status' => 'active', 'current_period_end' => now()->subDays(3)]);
    PayPal::holds(PayPal::subscription('I-1', ['status' => 'CANCELLED', 'billing_info' => ['next_billing_time' => null]]));

    $this->artisan('filagora:memberships:reconcile')->expectsOutputToContain('checked=2, updated=1, failed=1')->assertExitCode(1);

    Exceptions::assertReportedCount(1);
    expect($broken->refresh()->status)->toBe('active')
        ->and($fine->refresh()->status)->toBe('canceled');
});

it('only counts in a dry run', function () {
    $membership = PayPal::membership($this->plan, ['provider_subscription_id' => 'I-1', 'status' => 'active', 'current_period_end' => now()->subDays(3)]);

    $this->artisan('filagora:memberships:reconcile', ['--dry-run' => true])->expectsOutputToContain('Would check 1 membership')->assertExitCode(0);

    expect(askedPayPalFor('I-1'))->toBeFalse()
        ->and($membership->refresh()->status)->toBe('active');
});

it('checks no more than the limit in one run, oldest paid period first', function () {
    $older = PayPal::membership($this->plan, ['provider_subscription_id' => 'I-OLD', 'status' => 'active', 'current_period_end' => now()->subDays(9)]);
    PayPal::membership($this->plan, ['provider_subscription_id' => 'I-NEW', 'status' => 'active', 'current_period_end' => now()->subDays(3)]);
    PayPal::holds(PayPal::subscription('I-OLD', ['status' => 'CANCELLED', 'billing_info' => ['next_billing_time' => null]]));

    $this->artisan('filagora:memberships:reconcile', ['--limit' => 1])->expectsOutputToContain('checked=1')->assertExitCode(0);

    expect(askedPayPalFor('I-OLD'))->toBeTrue()
        ->and(askedPayPalFor('I-NEW'))->toBeFalse()
        ->and($older->refresh()->status)->toBe('canceled');
});
