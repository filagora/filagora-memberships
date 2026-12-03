# Changelog

All notable changes to this package are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

## [0.1.7] - 2026-12-03

### Fixed

- A webhook delivery missing PayPal's signature headers is refused before PayPal is asked about it, and a delivery PayPal rejects with a 4xx is logged as a warning and no longer reported as an exception. Only PayPal being unavailable is reported.

## [0.1.6] - 2026-12-03

### Added

- `filagora:memberships:reconcile` asks PayPal about PayPal memberships whose paid period ended a day or more ago and that still give access, and applies what PayPal holds (`--limit`, `--dry-run`). Schedule it daily: a cancellation or renewal event that never arrived is no longer left unapplied.

### Fixed

- A webhook delivery that does not verify is logged only. Nothing it says is stored, and it can no longer change or replace the record of a processed event.
- A verified subscription event applies what PayPal holds for the subscription now, not the copy inside the event, so a late or retried older event cannot reopen a cancelled subscription. When PayPal cannot be asked, the delivery is not acknowledged and PayPal sends it again.
- An event of a replaced subscription no longer changes the membership that now holds another one (the `custom_id` match applies only while the membership holds no subscription).
- A member can cancel only an active, trialing or past-due membership. Cancelling a membership staff ended no longer gives its access back, a suspended one ends at once, and one with no paid-through date ends at once instead of staying open-ended.
- Marking a membership canceled or ending it by hand also ends its paid period, and remembers the subscription, so PayPal events for that subscription do not reopen it.

## [0.1.5] - 2026-11-27

### Changed

- A plan can no longer grant a wildcard key (such as `forums.*`) or a key listed in the new `reserved_entitlements` config (`filagora.*` by default). The plan form refuses it, and memberships leave it out of what they grant, including memberships and plans saved earlier. If you map staff abilities to your own keys, add them to the list. If a plan relied on a wildcard, list its keys one by one.

## [0.1.4] - 2026-11-14

### Changed

- The licence names Ian Wilson as the copyright holder. No code changes.

## [0.1.3] - 2026-11-13

### Changed

- The README's What it provides section has the same sub-sections as every other Filagora package (Overview, Tables, Commands, Events, Access, Using it). No code changes.

## [0.1.2] - 2026-11-13

### Changed

- The README follows the layout shared by every Filagora package (What it provides, Requirements, Install, Configuration, Extending, Testing, Local development, Licence), so the docs page built from it reads the same as the others. No code changes.

## [0.1.1] - 2026-10-18

### Fixed

- The `membership` announcement targeting rule is added when the forums package's rule registry is first used, not while the application boots. Building that registry needs the host's access checker, so an application that had not bound one yet (a static-analysis bootstrap, for one) failed to start. A `membership` rule registered first, such as a host's own, is kept.
- `Filagora\Memberships\Forums\MembershipRule` is no longer final, so a host can extend it.

## [0.1.0] - 2026-10-18

First release: memberships and billing, extracted from the Zen Cart support site. The four tables match that site's tables column for column and index for index (checked against a structure-only dump of its production database), so an existing site can adopt them with `filagora:adopt`.

### Added

- The PayPal webhook route (`POST /paypal/webhook`, named `filagora-memberships.webhooks.paypal`) and `PayPalWebhookController`: outside the web group (no session, no CSRF token), rate limited, answers 400 to anything PayPal does not vouch for so PayPal sends it again. Its path, prefix and middleware are under `routes` in the config, and `routes.enabled` switches it off.
- Privacy: a contributor that puts a person's memberships, and the billing events received about them, into their data export, and on erasure keeps the memberships but takes the subscriber's and payer's details out of those events and the payer id out of the membership. It does not cancel a subscription still being billed at a provider.
- The retention rule `memberships.billing_event_payloads`: with `retention.event_payload_days` set, events older than that lose the subscriber's and payer's details (the event, its type and outcome stay). Off by default; the forum this was extracted from kept them for ever.
- The Filament plugin `FilagoraMembershipsPlugin` with a `memberships` navigation group, and two screens:
  - **Membership plans**: the form with a price per currency, and a header action that creates the plan's catalogue product and billing plans at any provider that creates its own (`SyncsPlans`; PayPal does). Provider ids are typed in only for providers that do not.
  - **Billing events**: read-only, with failed events first, a navigation badge for the failures, filters, and links that open the events about one subscription.
- `UserMembershipsRelationManager` for the user screen: activate a free plan, link a subscription from the old site, mark canceling, mark canceled, end now, and open a membership's billing events.
- `MembershipTransitions` (the staff changes behind those actions, recorded with who made them) and the `HasMemberships` trait for the user model (`userMemberships`, `membershipPlans`, `hasActiveMembership`, `hasActiveMembershipForPlan`).
- The abilities `filagora.memberships.manage` and `filagora.memberships.view_billing`, mapped to entitlement keys under `gates` in the config.
- With `filagora-entitlements` installed: memberships are a source of entitlements (`MembershipGrantSource`: a current membership grants what it was started with, or what its plan grants when it has no snapshot); every plan's keys feed the definitions list (`MembershipEntitlementKeys`), and saving a plan gives its keys a definition; a membership that changes drops its owner's cached entitlements.
- With `filagora-forums` installed: the `membership` announcement targeting rule (any current membership, or one plan; negatable), and `MembershipsPaidAccess`, a `PaidAccessCheck` ready to bind (it is not bound for you, because what counts as paid is the host's decision).
- PayPal as a billing provider (`paypal`): subscription checkout, cancel, and `syncPlan`, which creates a plan's catalogue product and a billing plan for each price that has none. The credentials are the usual `PAYPAL_CLIENT_ID`, `PAYPAL_CLIENT_SECRET`, `PAYPAL_WEBHOOK_ID` and `PAYPAL_BASE_URL`, read under `paypal` in the config; PayPal is offered only when the first three are set. The access token is kept until shortly before it expires instead of being requested for every call.
- `PayPalWebhookHandler`: verifies a delivery with PayPal, records it once in `billing_event_logs`, and applies the six `BILLING.SUBSCRIPTION.*` events. An unverifiable delivery is refused (the caller answers 400) with the diagnostics that tell a lossy round trip of the body from a bad signature; a verified one is acknowledged even if applying it failed, and the failure is recorded.
- `PayPalSubscriptions`: `sync` applies PayPal's subscription to the membership that holds it; `link` attaches a subscription made on the old site to a person.
- `BillingEvents`, the idempotent record of provider events, for other providers to reuse.
- `Memberships`: `availablePlans`, `currentFor`, `hasActive`, `subscribe` (a free plan is active at once; a paid plan creates a pending membership and returns where to send the person), `cancel` (a provider-billed membership is cancelled at the provider and keeps access to the period end; a local one ends now; one whose provider is not registered is refused rather than marked cancelled while billing continues), `activateLocal` and `subscriptionNameFor`. A refusal is a `SubscriptionRefused` with a `SubscriptionRefusal` reason and an English message.
- The `BillingProvider` contract (and `SyncsPlans` for providers that create their own catalogue), a `ProviderRegistry`, and `ProviderFailed` for a provider that could not do what it was asked.
- `MembershipChanged`, fired when a membership is created or deleted, or when its status, plan, end dates or entitlements change, whoever wrote the change.
- Config: `subscription_prefix` and the `checkout` return pages (a URL or a route name).
- Tables `membership_plans`, `membership_plan_prices`, `user_memberships` and `billing_event_logs`, matching the existing site's tables column for column and index for index, with a schema snapshot for `filagora:adopt`.
- Models `MembershipPlan`, `MembershipPlanPrice`, `UserMembership` and `BillingEventLog`, swappable under `filagora-memberships.models`, and the enums `MembershipStatus`, `BillingInterval` and `EventStatus`.
- `MembershipPlan::defaultPrice()` returns the price marked as the default, otherwise the one added first. The forum this was extracted from took whichever row the database returned first, which can be any currency.

### Changed from the forum this was extracted from

- A subscription that no membership holds, and that carries no `custom_id` from this package, is ignored. The forum attached it to the latest PayPal membership of the same plan, which could hand one person's subscription, and its access, to someone else.
- A cancelled subscription keeps its access to the end of the period that was paid for: the membership is `canceling` until then and `canceled` after. The forum's cancel webhook ended it at once, undoing the "canceling" state it had just set when the person cancelled from the site. An expired subscription still ends at once.
- PayPal's cancellation time does not overwrite the time the person cancelled.
