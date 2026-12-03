<?php

declare(strict_types=1);

namespace Filagora\Memberships\Console;

use Filagora\Memberships\Enums\MembershipStatus;
use Filagora\Memberships\Models\UserMembership;
use Filagora\Memberships\Providers\PayPal\PayPalSubscriptions;
use Filagora\Memberships\Support\Models;
use Illuminate\Console\Command;
use Throwable;

/**
 * Asks PayPal about every membership whose paid period ended a day or more ago and that still looks
 * like it gives access. A cancellation or renewal event that never arrived (or arrived and could
 * not be applied) would otherwise leave such a membership as it was, so access neither ended nor
 * moved on. Run it daily.
 */
final class ReconcileMembershipsCommand extends Command
{
    protected $signature = 'filagora:memberships:reconcile {--limit=200 : Most memberships to check in one run} {--dry-run : Count the memberships to check without asking PayPal}';

    protected $description = 'Bring PayPal memberships past their paid period up to date with PayPal.';

    public function handle(PayPalSubscriptions $subscriptions): int
    {
        $due = Models::class('user_membership')::query()
            ->where('provider', 'paypal')
            ->whereNotNull('provider_subscription_id')
            ->where('provider_subscription_id', '!=', '')
            ->whereIn('status', [
                MembershipStatus::ACTIVE->value,
                MembershipStatus::TRIALING->value,
                MembershipStatus::CANCELING->value,
                MembershipStatus::PAST_DUE->value,
            ])
            ->where('current_period_end', '<', now()->subDay())
            ->orderBy('current_period_end')
            ->limit(max(1, (int) $this->option('limit')))
            ->get();

        if ($this->option('dry-run')) {
            $this->info(sprintf('Would check %d membership%s.', $due->count(), $due->count() === 1 ? '' : 's'));

            return self::SUCCESS;
        }

        $updated = 0;
        $failed = 0;

        foreach ($due as $membership) {
            /** @var UserMembership $membership */
            $before = [$membership->status, $membership->current_period_end?->getTimestamp(), $membership->ends_at?->getTimestamp()];

            try {
                $membership = $subscriptions->reconcile($membership) ?? $membership;
            } catch (Throwable $exception) {
                report($exception);
                $failed++;

                continue;
            }

            if ($before !== [$membership->status, $membership->current_period_end?->getTimestamp(), $membership->ends_at?->getTimestamp()]) {
                $updated++;
            }
        }

        $this->info(sprintf('Reconciled: checked=%d, updated=%d, failed=%d', $due->count(), $updated, $failed));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
