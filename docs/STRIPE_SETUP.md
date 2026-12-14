# Stripe — connecting the real API (test / sandbox mode)

Everything in `inc/payments/` already talks to the official `stripe/stripe-php`
SDK (vendored at `app/public/wp-content/themes/bricks-child/vendor/`). The code
falls back to a local mock (`Agarwal_Mock_Checkout`) **only while
`AGARWAL_STRIPE_SECRET_KEY` is unset**. The moment it's set, every checkout goes
to the genuine hosted Stripe Checkout page and the webhook handler starts
verifying real signatures. No code change is needed to "turn it on" — just the
two constants below.

State: **test mode throughout dev** (build plan §4 / ENVIRONMENT.md). Live-mode
business verification is a separate go-live task.

---

## What you need to provide

| Constant (in `wp-config.php`) | Where it comes from | Looks like |
|---|---|---|
| `AGARWAL_STRIPE_SECRET_KEY` | Stripe Dashboard → Developers → API keys (in **Test mode**) → "Secret key" | `sk_test_51…` |
| `AGARWAL_STRIPE_WEBHOOK_SECRET` | Either the Stripe CLI (`stripe listen`, prints it) **or** Dashboard → Developers → Webhooks → your endpoint → "Signing secret" | `whsec_…` |

Optional / not required for the hosted-Checkout redirect flow:
`AGARWAL_STRIPE_PUBLISHABLE_KEY` (`pk_test_…`) — store it if you like, nothing
reads it yet.

Add them inside the marked block in
`D:\Local-by-flywheel\agarwal-samaj-uae\app\public\wp-config.php`:

```php
/* Add any custom values between this line and the "stop editing" line. */
define( 'AGARWAL_STRIPE_SECRET_KEY',     '<your-test-secret-key>' );
define( 'AGARWAL_STRIPE_WEBHOOK_SECRET', '<your-webhook-signing-secret>' );
```

Never commit `wp-config.php` with real keys (it's already outside the theme, and
git only tracks the theme + docs — but don't paste keys into chat, tickets, or
committed files).

---

## Path A — local testing with the Stripe CLI (recommended first)

Stripe can't reach `https://agarwal-samaj-uae.local` from the internet, so
webhooks are forwarded from your machine by the Stripe CLI. The hosted Checkout
page itself works fine locally — it runs in *your* browser, and the post-payment
redirect back to `agarwal-samaj-uae.local` is a browser redirect, not an
inbound call.

1. **Install the CLI** (not currently on this machine):
   ```bash
   winget install Stripe.StripeCLI
   ```
   (or `scoop install stripe`, or download from
   https://github.com/stripe/stripe-cli/releases). Then `stripe login` and pick
   the sandbox/test account in the browser.

2. **Start forwarding** (leave this running in its own terminal):
   ```bash
   stripe listen --forward-to https://agarwal-samaj-uae.local/wp-json/agarwal/v1/stripe-webhook --skip-verify
   ```
   - It prints `Ready! Your webhook signing secret is whsec_…` — **that** is the
     value for `AGARWAL_STRIPE_WEBHOOK_SECRET` for local testing (it's specific
     to this CLI session; it stays stable across restarts for the same account).
   - `--skip-verify` is because Local's cert is self-signed.

3. Put the secret key + that `whsec_…` in `wp-config.php` (block above).

4. **Confirm the connection:** log in to `wp-admin` as an administrator and open
   **Tools**. A green notice should read *"Agarwal Stripe: connected in test
   mode (account acct_…)"*. A yellow notice anywhere in wp-admin means something
   is half-configured — it says which half.

5. **Run a checkout:** as a `non_paid_member` on the plan step of
   `/complete-your-registration/`, click **Subscribe**. You go to the real
   Stripe Checkout page → pay with test card **`4242 4242 4242 4242`**, any
   future expiry, any CVC, any postcode → Stripe redirects you back to
   `/complete-your-registration/?agarwal_payment=success&session_id=cs_…`.
   - `Agarwal_Payment_Return` retrieves that session from Stripe and activates
     the membership immediately (so it works even if the webhook is a second
     behind). You land on "You're All Set".
   - The `stripe listen` terminal shows `checkout.session.completed`,
     `customer.subscription.created`, `invoice.paid`, … being forwarded and
     `200` responses.
   - Check `wp_agarwal_memberships` / `wp_agarwal_payments`: one `active`
     membership with a real `sub_…` id, one `succeeded` payment with a real
     `in_…` invoice id.

6. **Test the lifecycle** (all from the `stripe` CLI or the Dashboard, test
   mode):
   - `stripe trigger invoice.payment_failed` → a `failed` row in
     `wp_agarwal_payments`, membership status untouched (Stripe owns dunning).
   - In the Dashboard, cancel the test subscription → `customer.subscription.deleted`
     → membership goes `cancelled`, role back to `non_paid_member` (admins are
     never demoted — see below).

---

## Members cancelling / managing their subscription — Stripe Customer Portal

The membership is an **auto-renewing annual subscription** (client-confirmed 2026-08-28).
Members manage it through Stripe's hosted **Customer Portal**:

- On the "You're All Set" screen (and anywhere you drop `[agarwal_manage_membership]`)
  a **"Manage / Cancel Membership"** button appears for a member with a
  membership row.
- Clicking it → `Agarwal_Billing_Portal` creates a portal session server-side →
  member lands on Stripe's page where they can **cancel** (default: at period
  end — they keep access until the paid year runs out), update their card, and
  download invoices.
- When they come back, the return URL carries `?agarwal_portal=back` and
  `Agarwal_Billing_Portal::maybe_reconcile_on_return()` immediately pulls the
  subscription's new state from Stripe — so a cancellation shows up in
  `wp_agarwal_memberships` (`auto_renew → 0`, later `status → cancelled` + role
  demote) **without waiting on the webhook**. Webhooks still sync it too if
  they're flowing.

**One-time Dashboard step:** Stripe Dashboard → Settings → Billing →
**Customer portal** → make sure "Cancel subscriptions" is on, set whatever
cancellation policy you want (immediate vs end-of-period), then **Save**. (Test
mode ships a working default, so it may already work — the button will tell you
if the portal isn't configured.)

## Currency shown to the buyer (AED vs local)

In testing, a visitor detected as being in India saw the price in **INR** with a
"4% conversion fee" note (the actual charge is still AED 150 — Stripe's
**Adaptive Pricing** was doing a local-currency *display*). If you want everyone
to see AED only: Stripe Dashboard → Settings → **Payments** (or Checkout) →
turn **Adaptive Pricing** off. The Customer Portal / invoices already show
"AED 150.00".

---

## Path B — deploying to production

> **Note (2026-10-29):** production is **Hostinger**, not Rocket.net. The steps below were written for Rocket.net; the Rocket.net-specific parts (its own wp-config, Cloudflare/WAF, log viewer) do not apply. The wp-config constants and webhook URL steps still do.

The code itself is portable — everything uses `home_url()`, so the
success/cancel/portal URLs become the Rocket.net domain automatically. But
**it will NOT "just work" from a git deploy** — walk this list.

### If you migrate with All-in-One WP Migration (the simplest route)

AI1WM copies **wp-content (so the theme + its `vendor/` Stripe SDK) and the
whole database (so the `wp_agarwal_*` tables, their data, roles, pages, and
Bricks templates)**, and rewrites the domain on import. That already handles
steps 1 and 3 below. What it does **not** carry:

1. **`wp-config.php`** — Rocket.net keeps its own. Add the 3 constants in step 2
   below. Double-check `WP_ENVIRONMENT_TYPE` is **not** `'local'`/`'development'`
   (unset defaults to `production`, which is what you want).
2. **The Stripe webhook endpoint** — a Stripe *Dashboard* object, not site data.
   Do step 4. And the webhook secret there is a **different value** from your
   local `stripe listen` one — don't reuse the local wp-config value.
3. **After import:** Settings → Permalinks → **Save** (flushes rewrite rules so
   `/wp-json/…` and the pretty page URLs resolve).
4. **⚠️ Phone OTP** — still the fake client (no Twilio). On a `production` site
   there's no on-screen code hint and no SMS is sent, so a real registrant gets
   **stuck at the "Verify Your Phone" step**. For the demo either add Twilio
   Verify trial credentials (`AGARWAL_TWILIO_ACCOUNT_SID` /
   `AGARWAL_TWILIO_AUTH_TOKEN` / `AGARWAL_TWILIO_VERIFY_SERVICE_SID` — trial mode
   texts real codes to verified numbers), or set `WP_ENVIRONMENT_TYPE` to
   `'staging'` so the code hint shows (the dev nav toolbar shows too, then).
5. Optionally clear the local test data first (`wp_agarwal_membership_requests`
   has 2 approved rows, `wp_agarwal_memberships`/`_payments` 1 each for the
   owner's test checkout) — it'll otherwise ride along.

If Rocket.net's plan limits AI1WM, their support can run the migration or use
their own tool — the requirements above are the same.

### If you deploy with git instead — walk this full list:

### 1. The Stripe PHP SDK must ship with the theme

`vendor/` is in `.gitignore`, so a **git-based deploy leaves the SDK behind** →
`Agarwal_Stripe_Client::is_available()` is false → the site silently falls back
to the local mock (or, with the production guard, refuses checkout). Pick one:

- **Recommended — commit the theme's vendor dir.** Add to `.gitignore`:
  ```
  !app/public/wp-content/themes/bricks-child/vendor/
  ```
  then `git add -f app/public/wp-content/themes/bricks-child/vendor && git commit`.
  It's ~2.6 MB of pure PHP (MIT), no build step, no native extensions.
- **Or** run `composer install --no-dev` in the theme dir on Rocket.net over SSH
  after each deploy.
- **Or** deploy via All-in-One WP Migration / a full-site copy (SFTP) — those are
  filesystem copies and include `vendor/` regardless of git.

Sanity check after deploy: wp-admin → **Tools** should show the green
"Agarwal Stripe: connected in test mode" notice. Yellow = something's missing,
and it says what.

### 2. `wp-config.php` constants (Rocket.net has its own wp-config)

```php
define( 'AGARWAL_STRIPE_SECRET_KEY',     'sk_test_...' );   // same test-mode key is fine
define( 'AGARWAL_STRIPE_WEBHOOK_SECRET', 'whsec_...' );      // the ENDPOINT's secret, from step 4 — NOT the CLI's
define( 'WP_ENVIRONMENT_TYPE', 'production' );               // hides the dev toolbar + OTP dev hint + mock checkout
```
For the client demo, stay in **test mode** (same Stripe account
`acct_1U8xBVILcEX3HE6J`). Live mode = separate, needs UAE business verification.

### 3. Database

The custom tables (`wp_agarwal_*`) are created by the theme's activation hook —
they'll be created on Rocket.net when the child theme activates (or carried over
if you migrate the DB). Roles too. Nothing manual.

### 4. Create the real webhook endpoint

Stripe Dashboard (**test mode**) → Developers → Webhooks → **Add endpoint**:
- URL: `https://<rocket-net-domain>/wp-json/agarwal/v1/stripe-webhook`
- Events: `checkout.session.completed`, `invoice.paid`, `invoice.payment_failed`,
  `customer.subscription.updated`, `customer.subscription.deleted`
- Copy its **Signing secret** → that's the `AGARWAL_STRIPE_WEBHOOK_SECRET` for
  Rocket.net (different from the CLI's local one).
- Hit "Send test webhook" from the dashboard and confirm a `200`.

### 5. Account-level Stripe settings carry over automatically

The **Customer Portal** config and the **Adaptive Pricing** toggle are set on
the Stripe *account*, not per-site — once you've saved them (test mode) they
apply on Rocket.net too.

### 6. Things to verify on Rocket.net specifically

- **WAF / Cloudflare**: Rocket.net fronts sites with Cloudflare. Confirm the
  unauthenticated `POST /wp-json/agarwal/v1/stripe-webhook` isn't challenged or
  bot-blocked — the "Send test webhook" in step 4 will tell you. If blocked,
  allowlist Stripe's published webhook IP ranges or that URL path.
- **Page cache**: the return/portal handlers run on URLs with query strings and
  for logged-in users (both normally bypass cache) — but do one real checkout +
  one portal cancel on the live site to confirm the redirects aren't served
  stale.
- **`error_log()`**: the webhook handler / billing portal write diagnostics
  there — find it via Rocket.net's log viewer or SFTP if something misbehaves.

### 7. Same checkout + portal walkthrough as Path A steps 5–6, on the live URL.

---

## Notes / decisions baked into the code

- **Plans use inline `price_data`** (`Agarwal_Plans` → `Agarwal_Stripe_Client::create_checkout_session`),
  so no Stripe-side Product/Price objects need to exist. If you later want real
  Products in the Dashboard (nicer reporting), add `stripe_price_id` to the plan
  array and switch the line item to `price` — that's a small, contained change.
- **Currency AED**, amounts sent as integer fils (`amount * 100`).
- **Webhooks are the source of truth**; the success-page reconciliation in
  `Agarwal_Payment_Return` (activation) and `Agarwal_Billing_Portal` (cancel /
  status) are belt-and-suspenders so a slow/absent webhook doesn't leave the
  member's WP state stale. All paths are idempotent (`upsert_membership` dedupes
  on `stripe_subscription_id`).
- **Payment-history rows (`wp_agarwal_payments`) need the webhook.** Activation
  and subscription status are covered by the reconciliation fallbacks, but the
  `invoice.paid` → payment row only happens on webhook delivery. So during local
  dev **keep `stripe listen` running**; on Rocket.net the endpoint covers it.
- **Administrators are never role-synced.** `WP_User::set_role()` replaces all
  roles, so `Agarwal_Membership_Sync::set_role()` now skips any user who isn't
  already a member (or role-less) and logs `role_sync_skipped`. Membership /
  payment rows are still written for them — only the WP role is left alone.
- `Agarwal_Stripe_Status` (wp-admin notice) caches its `\Stripe\Account::retrieve()`
  call for 5 minutes and busts that cache automatically when the key constants
  change.

## Still mocked / not this task
- **Twilio Verify** (phone OTP) — still the fake client. Same pattern: set
  `AGARWAL_TWILIO_ACCOUNT_SID` / `AGARWAL_TWILIO_AUTH_TOKEN` /
  `AGARWAL_TWILIO_VERIFY_SERVICE_SID` to switch to the real REST client.
