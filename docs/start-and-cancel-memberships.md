---
title: Start and cancel memberships
weight: 20
description: Let a signed-in person pick a plan on your billing page, send them to the provider, and cancel without losing paid time.
doc_type: how-to
---

You end up with a billing page of your own that starts a membership, sends the person to PayPal when the plan is paid, and cancels it again.

## Before you start

- `filagora/filagora-memberships` installed, with at least one plan. For paid plans, [PayPal set up](/docs/packages/memberships/take-payments-with-paypal/).
- A signed-in user.

## Steps

1. List the plans people can pick and what they hold now:

   ```php
   use Filagora\Memberships\Services\Memberships;

   $memberships = app(Memberships::class);

   $plans = $memberships->availablePlans();
   $current = $memberships->currentFor($user);
   ```

2. Start a membership:

   ```php
   $result = $memberships->subscribe(
       $request->user(),
       $plan,
       $request->input('currency'),
       route('billing.done'),
       route('billing.cancelled'),
   );

   return $result->requiresRedirect() ? redirect()->away($result->redirectUrl) : back();
   ```

   A free plan is activated at once. For a paid plan, the package creates a pending membership and returns where to send the person. The membership stays pending until the provider's webhook confirms it. Instead of passing the return pages each time, you can set them once under `checkout` in the config, as a URL or a route name.

3. Show a refusal. A problem is a `SubscriptionRefused` with a `reason` (a `SubscriptionRefusal`) and an English message you can show:

   ```php
   use Filagora\Memberships\Exceptions\SubscriptionRefused;

   try {
       $result = $memberships->subscribe($user, $plan, $currency, $returnUrl, $cancelUrl);
   } catch (SubscriptionRefused $refused) {
       return back()->withErrors(['plan' => $refused->getMessage()]);
   }
   ```

4. Cancel a membership:

   ```php
   $memberships->cancel($user, $membership);
   ```

   A paid membership is cancelled at the provider and keeps access to the end of the period already paid for. A free or local membership ends now. A membership whose provider is not registered is refused rather than marked cancelled while the provider keeps billing.

5. Ask whether a person has access. With the `HasMemberships` trait on your user model:

   ```php
   $user->hasActiveMembership();
   $user->hasActiveMembershipForPlan($plan);
   ```

## Check it worked

A free plan shows as active straight away. A paid plan shows as pending until PayPal's webhook arrives, then active. After cancelling, the membership shows as canceling and keeps its access until the paid period ends. Each change dispatches `MembershipChanged`.

## Related

- [Grant access with plans](/docs/packages/memberships/grant-access-with-plans/)
- [Memberships package reference](/docs/packages/memberships/)
