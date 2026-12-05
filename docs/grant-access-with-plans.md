---
title: Grant access with plans
weight: 30
description: Let a plan grant entitlements, keep staff keys out of reach of plans, and open paid forums to members.
doc_type: how-to
---

You end up with a membership that grants the entitlements its plan lists, with your staff keys protected from plans, and with paid forums that members can open.

## Before you start

- `filagora/filagora-memberships` and `filagora/filagora-entitlements` installed.
- A plan to attach the entitlements to.

## Steps

1. List the entitlements a plan grants on the plan's form. A current membership grants what it was started with, or what its plan grants when it has no snapshot. Every plan's keys feed the definitions list, and a membership that changes drops its owner's cached entitlements, so a change takes effect at once.

2. Protect the keys that give staff access. A plan cannot grant a wildcard or a reserved key: the plan form refuses it, and a membership that already carries one does not grant it. List every key that gives your staff access under `reserved_entitlements` in `config/filagora-memberships.php`, as exact keys or patterns:

   ```php
   'reserved_entitlements' => ['filagora.*', 'staff.*'],
   ```

   The default is `filagora.*`.

3. Open paid forums to members, if you use `filagora/filagora-forums`. Bind the ready-made check as the forums' paid-access check:

   ```php
   use Filagora\Forums\Contracts\PaidAccessCheck;
   use Filagora\Memberships\Forums\MembershipsPaidAccess;

   $this->app->bind(PaidAccessCheck::class, MembershipsPaidAccess::class);
   ```

   Forums announcements can also target members: any membership, or one plan.

4. React to changes if you want to. `MembershipChanged` carries the membership and its previous status:

   ```php
   use Filagora\Memberships\Events\MembershipChanged;
   use Illuminate\Support\Facades\Event;

   Event::listen(MembershipChanged::class, function (MembershipChanged $event) {
       // send a welcome email, or update your own records
   });
   ```

## Check it worked

For a user with an active membership on the plan, `app(AuthorizationService::class)->allows($user, 'your.key')` returns `true`, and it returns `false` again once the membership ends.

## Related

- [Start and cancel memberships](/docs/packages/memberships/start-and-cancel-memberships/)
- [Memberships package reference](/docs/packages/memberships/)
