---
title: Take payments with PayPal
weight: 10
description: Connect a PayPal REST app, point its webhook at your site, and create plans with a price per currency.
doc_type: how-to
---

You end up with paid plans that PayPal bills, with its webhooks confirming each membership.

## Before you start

- `filagora/filagora-memberships` installed, with its migrations run or adopted, the plugin registered on your Filament panel, and the `HasMemberships` trait on your user model.
- Your site reachable over HTTPS, so PayPal can call it.
- A PayPal developer account.

## Steps

1. In the PayPal developer dashboard, create a REST app with the **Subscriptions** feature switched on.

2. Set the credentials in your environment file:

   ```dotenv
   PAYPAL_CLIENT_ID=
   PAYPAL_CLIENT_SECRET=
   PAYPAL_WEBHOOK_ID=
   PAYPAL_BASE_URL=https://api-m.paypal.com
   ```

   When `PAYPAL_BASE_URL` is unset, the package uses the sandbox API. PayPal is offered as a provider only when the first three are set.

3. In the dashboard, add a webhook that points at `https://your-site/paypal/webhook` and subscribe it to the `BILLING.SUBSCRIPTION.*` events: created, activated, updated, cancelled, expired and suspended. Copy the webhook's id into `PAYPAL_WEBHOOK_ID`.

   The route is registered for you, outside the web group, so it needs no session or CSRF token. It is rate limited and checks every delivery with PayPal. To mount `PayPalWebhookController` yourself, change or switch off the route under `routes` in `config/filagora-memberships.php`.

4. In the dashboard, create a plan: a code, a name, a billing interval, the provider, the entitlements it grants and a feature list. A paid plan has one price per currency. Add a price for each currency you sell in.

5. Press **Sync PayPal plans** on the plan's edit page. The package creates the catalogue product and a billing plan per currency at PayPal and stores their ids.

   A synced price is locked. To change one, remove the row, save, add a new price and sync again. Existing subscribers keep what they agreed to.

## Check it worked

The plan's prices show PayPal ids. Start a membership in PayPal's sandbox, and the billing events screen records each webhook delivery once with its outcome. The membership moves from pending to active when the webhook confirms it.

## Related

- [Start and cancel memberships](/docs/packages/memberships/start-and-cancel-memberships/)
- [Memberships package reference](/docs/packages/memberships/)
