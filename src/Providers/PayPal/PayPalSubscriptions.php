<?php

declare(strict_types=1);

namespace Filagora\Memberships\Providers\PayPal;

use Filagora\Memberships\Enums\MembershipStatus;
use Filagora\Memberships\Enums\SubscriptionRefusal;
use Filagora\Memberships\Exceptions\ProviderUnavailable;
use Filagora\Memberships\Exceptions\SubscriptionRefused;
use Filagora\Memberships\Models\MembershipPlan;
use Filagora\Memberships\Models\UserMembership;
use Filagora\Memberships\Services\Memberships;
use Filagora\Memberships\Support\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Keeps a membership in step with the PayPal subscription behind it, and links a subscription
 * that predates the package (made on the old site, so no membership exists for it) to a person.
 */
class PayPalSubscriptions
{
    public function __construct(
        private readonly PayPalClient $client,
        private readonly Memberships $memberships,
    ) {}

    /**
     * Apply what PayPal holds now for the subscription an event is about, not the copy inside the
     * event: PayPal may deliver events late, out of order or more than once, and an old snapshot
     * applied after a newer one would undo it. Nothing is asked of PayPal for a subscription no
     * membership holds.
     *
     * @param  array<string, mixed>  $eventResource  The subscription resource inside the event.
     *
     * @throws ProviderUnavailable when PayPal could not be asked; asking again later may work.
     * @throws RuntimeException when PayPal does not know the subscription.
     */
    public function refresh(array $eventResource, string $eventType): ?UserMembership
    {
        $subscriptionId = trim((string) Arr::get($eventResource, 'id', ''));

        if ($subscriptionId === '' || ! $this->membershipFor($eventResource, $subscriptionId) instanceof UserMembership) {
            return null;
        }

        return $this->sync($this->current($subscriptionId), $eventType);
    }

    /**
     * Bring a membership up to date with its PayPal subscription, for one whose paid period has
     * passed with no event saying it was renewed or ended.
     *
     * @throws ProviderUnavailable when PayPal could not be asked; asking again later may work.
     * @throws RuntimeException when PayPal does not know the subscription.
     */
    public function reconcile(UserMembership $membership): ?UserMembership
    {
        $subscriptionId = trim((string) $membership->provider_subscription_id);

        return $subscriptionId === '' ? null : $this->sync($this->current($subscriptionId), 'RECONCILE');
    }

    /**
     * The subscription as PayPal holds it now.
     *
     * @return array<string, mixed>
     *
     * @throws ProviderUnavailable
     * @throws RuntimeException
     */
    private function current(string $subscriptionId): array
    {
        try {
            return $this->client->getSubscription($subscriptionId);
        } catch (RequestException $exception) {
            if ($exception->response->status() === 404) {
                throw new RuntimeException("PayPal has no subscription {$subscriptionId}.", 0, $exception);
            }

            throw new ProviderUnavailable("PayPal could not be asked for subscription {$subscriptionId}.", $exception);
        } catch (ConnectionException|RuntimeException $exception) {
            throw new ProviderUnavailable("PayPal could not be asked for subscription {$subscriptionId}.", $exception);
        }
    }

    /**
     * Apply what PayPal says about a subscription to the membership that holds it. A subscription
     * no membership claims is ignored: it is found by its PayPal id, or by the `custom_id` this
     * package sets when it creates one.
     *
     * @param  array<string, mixed>  $subscription  PayPal's subscription resource.
     */
    public function sync(array $subscription, string $eventType): ?UserMembership
    {
        $subscriptionId = trim((string) Arr::get($subscription, 'id', ''));

        if ($subscriptionId === '') {
            return null;
        }

        $membership = $this->membershipFor($subscription, $subscriptionId);
        $plan = $membership?->plan;

        if (! $membership instanceof UserMembership || ! $plan instanceof MembershipPlan) {
            return null;
        }

        // Staff ended it by hand, which leaves the subscription at PayPal alone: what PayPal says
        // about that subscription must not give the access back.
        if ($membership->endedByStaffFor($subscriptionId)) {
            return $membership;
        }

        $startTime = $this->time(Arr::get($subscription, 'start_time'));
        $updateTime = $this->time(Arr::get($subscription, 'status_update_time'));
        $paidThrough = $this->time(Arr::get($subscription, 'billing_info.next_billing_time'));
        $ending = in_array($eventType, ['BILLING.SUBSCRIPTION.CANCELLED', 'BILLING.SUBSCRIPTION.EXPIRED'], true)
            || strtoupper(trim((string) Arr::get($subscription, 'status', ''))) === 'CANCELLED';

        if ($ending) {
            $paidThrough ??= $membership->current_period_end;
        }

        $status = $this->status((string) Arr::get($subscription, 'status', ''), $eventType, $paidThrough);
        $closing = in_array($status, [MembershipStatus::CANCELING, MembershipStatus::CANCELED], true);

        $membership->fill([
            'membership_plan_id' => $plan->getKey(),
            'status' => $status->value,
            'provider' => 'paypal',
            'subscription_name' => (string) data_get($membership->meta, 'subscription_name', $this->memberships->subscriptionNameFor($plan)),
            'provider_subscription_id' => $subscriptionId,
            'starts_at' => $membership->starts_at ?? $startTime ?? now(),
            'current_period_start' => $startTime ?? $membership->current_period_start,
            'current_period_end' => $paidThrough,
            'ends_at' => match ($status) {
                MembershipStatus::CANCELED, MembershipStatus::UNPAID => $updateTime ?? now(),
                MembershipStatus::CANCELING => $paidThrough,
                default => null,
            },
            'canceled_at' => $closing ? ($membership->canceled_at ?? $updateTime ?? now()) : null,
            'granted_entitlements_snapshot' => $plan->entitlementList(),
            'meta' => array_filter([
                ...($membership->meta ?? []),
                'provider_price_id' => trim((string) Arr::get($subscription, 'plan_id', (string) data_get($membership->meta, 'provider_price_id', ''))),
                'payer_id' => trim((string) Arr::get($subscription, 'subscriber.payer_id', '')),
                'custom_id' => trim((string) Arr::get($subscription, 'custom_id', '')),
                'event_type' => $eventType,
            ], static fn (mixed $value): bool => $value !== null && $value !== ''),
        ]);
        $membership->save();

        return $membership;
    }

    /**
     * Link a PayPal subscription made before this package to a person, from what PayPal says about
     * it. The plan is the one with a price at that PayPal plan. From then on its webhooks find the
     * membership by the subscription id.
     *
     * @throws SubscriptionRefused
     */
    public function link(Model $user, string $subscriptionId, ?Model $actor = null): UserMembership
    {
        $subscriptionId = trim($subscriptionId);

        if ($subscriptionId === '') {
            throw new SubscriptionRefused(SubscriptionRefusal::UNKNOWN_SUBSCRIPTION);
        }

        if (Models::class('user_membership')::query()->where('provider', 'paypal')->where('provider_subscription_id', $subscriptionId)->exists()) {
            throw new SubscriptionRefused(SubscriptionRefusal::ALREADY_LINKED);
        }

        try {
            $subscription = $this->client->getSubscription($subscriptionId);
        } catch (RequestException $exception) {
            throw new SubscriptionRefused($exception->response->status() === 404 ? SubscriptionRefusal::UNKNOWN_SUBSCRIPTION : SubscriptionRefusal::PROVIDER_FAILED);
        } catch (Throwable) {
            throw new SubscriptionRefused(SubscriptionRefusal::PROVIDER_FAILED);
        }

        $planId = trim((string) Arr::get($subscription, 'plan_id', ''));
        $plan = $planId !== '' ? $this->planForPayPalPlan($planId) : null;

        if (! $plan instanceof MembershipPlan) {
            throw new SubscriptionRefused(SubscriptionRefusal::UNKNOWN_PLAN);
        }

        return DB::transaction(function () use ($user, $plan, $subscriptionId, $subscription, $actor): UserMembership {
            /** @var UserMembership $membership */
            $membership = new (Models::class('user_membership'))([
                'user_id' => $user->getKey(),
                'membership_plan_id' => $plan->getKey(),
                'provider' => 'paypal',
                'provider_subscription_id' => $subscriptionId,
                'status' => MembershipStatus::PENDING->value,
                'meta' => array_filter([
                    'linked_via' => 'dashboard_legacy_link',
                    'linked_by_user_id' => $actor?->getKey(),
                    'linked_at' => now()->toIso8601String(),
                ], static fn (mixed $value): bool => $value !== null),
            ]);
            $membership->save();

            $this->sync($subscription, 'ADMIN.SUBSCRIPTION.LINKED');

            return $membership->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $subscription
     */
    private function membershipFor(array $subscription, string $subscriptionId): ?UserMembership
    {
        $query = Models::class('user_membership')::query()->where('provider', 'paypal');

        /** @var UserMembership|null $membership */
        $membership = (clone $query)->where('provider_subscription_id', $subscriptionId)->latest('id')->first();

        if ($membership !== null) {
            return $membership;
        }

        $customId = trim((string) Arr::get($subscription, 'custom_id', ''));

        if (preg_match('/^membership:(\d+)$/', $customId, $found) !== 1) {
            return null;
        }

        // The custom id names the membership a subscription was made for. Once that membership
        // holds another subscription, this one has been replaced and must not change it.
        /** @var UserMembership|null */
        return $query->whereKey((int) $found[1])
            ->where(fn ($inner) => $inner->whereNull('provider_subscription_id')->orWhere('provider_subscription_id', ''))
            ->first();
    }

    private function planForPayPalPlan(string $planId): ?MembershipPlan
    {
        /** @var MembershipPlan|null */
        return Models::class('membership_plan')::query()
            ->whereHas('prices', fn ($query) => $query->where('provider_plan_id', $planId))
            ->first();
    }

    /**
     * A cancelled subscription keeps its access to the end of the period already paid for, so it
     * is canceling until then and canceled after; an expired one is canceled at once.
     */
    private function status(string $paypalStatus, string $eventType, ?Carbon $paidThrough): MembershipStatus
    {
        $status = strtoupper(trim($paypalStatus));

        if ($eventType === 'BILLING.SUBSCRIPTION.EXPIRED' || $status === 'EXPIRED') {
            return MembershipStatus::CANCELED;
        }

        if ($eventType === 'BILLING.SUBSCRIPTION.CANCELLED' || $status === 'CANCELLED') {
            return $paidThrough?->isFuture() ? MembershipStatus::CANCELING : MembershipStatus::CANCELED;
        }

        return match ($status) {
            'ACTIVE' => MembershipStatus::ACTIVE,
            'SUSPENDED' => MembershipStatus::PAST_DUE,
            default => MembershipStatus::PENDING,
        };
    }

    private function time(mixed $value): ?Carbon
    {
        return is_string($value) && trim($value) !== '' ? Carbon::parse($value) : null;
    }
}
