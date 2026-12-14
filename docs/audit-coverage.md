# Audit-Log Coverage — Modules B, C, E, F, and the site-wide expansion

**Update (2026-09-16, branch `feature/audit-log-expansion`):** the original
verification below covered only this app's own `agarwal_log_activity()` call
sites (Modules B/C/E/F). Two things changed in this session:

1. **Fixed a documentation gap** — the manual-testing-fixes pass (2026-09-10)
   added an authentication listener (`class-agarwal-audit-log-auth-events.php`)
   that logs `wp_login` / `wp_logout` / `wp_login_failed` as module `auth`,
   but this document never listed it. See **§ Auth events** below.
2. **Added site-wide WordPress coverage** — five new listener classes under
   `inc/audit-log/` record content, user/account, site-administration, and
   email/media activity that happens anywhere on the site, not just inside
   this app's own admin screens. See **§ Site-wide expansion** below for the
   full new event catalogue, the dedup decisions made against Modules B/E,
   and the retention job.

Everything from here to **"Entry-quality observations"** is the original,
unchanged Module G verification of B/C/E/F.

---

**Produced by:** Module G session (Phase G, Part 2), 2026-09-10, branch `feature/directory`.
**Method:** static review — enumerated every `admin_post*` / REST handler and every
state-changing public method across Modules B, C, E, F, then traced each to an
`agarwal_log_activity()` call. Read-only; **no module files were edited.**

`agarwal_log_activity( $module, $action, [ actor_user_id, object_type, object_id, description, meta ] )`
— write-only helper in `inc/foundation/agarwal-audit-log.php`. There is **no
query function and no viewer UI** — building one is a separately-flagged
follow-up (see `memory/audit-log-viewer-gap.md`), out of scope here.

---

## Verdict

**Coverage is COMPLETE.** Every admin-facing and every state-changing action
across Modules B, C, E, F writes an audit row at the correct call site. Module D
(dashboard) and Module G (directory) are read-only and correctly write nothing.

There are **4 minor quality observations** (thin entries / deliberate
non-logging) listed in the last section. None is a coverage gap; all are handed
back for the user to decide on rather than fixed here (per the session brief:
never edit another module's files).

---

## Coverage matrix

Legend: **Actor** = is `actor_user_id` set meaningfully? (✓ explicit, ~ defaults
to `get_current_user_id()` which is correct for that context, 0 = system/webhook).

### Module B — Membership Request & Approval  (`inc/membership-requests/`)

| Action | Logged? | Call site (`file::function`) | module / action / object_type | Actor | Notes |
|---|:---:|---|---|:---:|---|
| Public submits a request | ✓ | `class-agarwal-membership-requests.php::create()` | `membership-requests` / `submitted` / `membership_request` | ~ (0 for logged-out public) | object_id + description (name, email, gotra) |
| Admin approves a request (creates the WP user) | ✓ | `::approve()` | `membership-requests` / `approved` / `membership_request` | ✓ (`$admin_user_id`) | description names the request email + new user id |
| Admin rejects a request | ✓ | `::reject()` | `membership-requests` / `rejected` / `membership_request` | ✓ (`$admin_user_id`) | `meta.remark` carries the reject reason |

Handlers: `admin_post_agarwal_approve_request` / `_reject_request`
(`class-agarwal-request-admin.php`, both gate `manage_options` + nonce) →
delegate to the logged state-machine methods above.
`admin_post[_nopriv]_agarwal_submit_membership_request`
(`class-agarwal-request-form.php`) → `create()`.
No edit / delete / bulk admin action exists for requests.

### Module C — Onboarding, Family, Payments  (`inc/onboarding/`, `inc/payments/`)

| Action | Logged? | Call site | module / action / object_type | Actor | Notes |
|---|:---:|---|---|:---:|---|
| Registrant saves "Your Information" | ✓ | `onboarding/class-agarwal-profile.php::save()` | `onboarding` / `info_saved` / `user` | ✓ (`$user_id`) | |
| OTP sent | ✓ | `onboarding/class-agarwal-otp.php::send()` | `onboarding` / `otp_sent` / `user` | ✓ | description has the phone |
| OTP verified | ✓ | `::verify()` | `onboarding` / `otp_verified` / `user` | ✓ | |
| Family member linked into a unit | ✓ | `onboarding/class-agarwal-family.php::add_member()` | `onboarding` / `family_member_linked` / `family_member` | ~ (the primary) | one row per member |
| Family registration completed | ✓ | `onboarding/class-agarwal-family-registration.php::register()` | `onboarding` / `family_registration_completed` / `family_unit` | ~ | |
| Checkout session started | ✓ | `payments/class-agarwal-checkout.php::start()` | `payments` / `checkout_started` / `checkout_session` | ✓ (`$user_id`) | Stripe session id in `meta` (string → not object_id) |
| Mock checkout completed (dev only) | ✓ | `payments/class-agarwal-mock-checkout.php::complete_session()` | `payments` / `mock_checkout_completed` / `checkout_session` | ✓ | self-disables on real keys / production |
| Membership activated (real + mock) | ✓ | `payments/class-agarwal-membership-sync.php::handle_checkout_completed()` | `payments` / `membership_activated` / `membership` | 0 (webhook/system) | `meta.stripe_subscription_id`; object_id = membership row |
| Payment recorded (`invoice.paid`) | ✓ | `::handle_invoice_paid()` | `payments` / `payment_recorded` / `payment` | 0 | **thin — see obs. 1** |
| Payment failed (`invoice.payment_failed`) | ✓ | `::handle_invoice_failed()` | `payments` / `payment_failed` / `payment` | 0 | **thin — see obs. 1** |
| Membership status synced (`customer.subscription.updated`) | ✓ | `::handle_subscription_updated()` | `payments` / `membership_updated` / `membership` | 0 | |
| Membership cancelled (`customer.subscription.deleted`) | ✓ | `::handle_subscription_deleted()` | `payments` / `membership_cancelled` / `membership` | 0 | fan-out demote of the family unit |
| Role sync skipped (non-member role, e.g. admin doing QA) | ✓ | `::set_role()` | `payments` / `role_sync_skipped` / `user` | 0 | defensive audit |
| Member opens the Stripe Billing Portal | ✓ | `payments/class-agarwal-billing-portal.php::handle()` | `payments` / `billing_portal_opened` / `user` | ✓ | |
| Billing Portal session failed | ✓ | `::handle()` | `payments` / `billing_portal_failed` / `user` | ✓ | |
| Stripe webhook rejected (bad signature / parse) | ✓ | `payments/class-agarwal-webhook-handler.php::handle()` | `payments` / `webhook_rejected` / `stripe_webhook` | 0 | unhandled-but-valid event types → 200 + `error_log`, deliberately not audited (too noisy) — documented in Module C session log |

Handlers: `admin_post_agarwal_save_info` / `_resend_otp` / `_verify_otp` /
`_register_family` → the logged methods above.
`admin_post_agarwal_start_checkout` → `Agarwal_Checkout::start()`.
`admin_post_agarwal_mock_checkout_complete` → `complete_session()`.
`admin_post_agarwal_billing_portal` → `handle()`.
`Agarwal_Payment_Return` (real-mode return page) →
`Agarwal_Membership_Sync::activate_from_checkout_session()` → same
`membership_activated` row (idempotent with the webhook).

### Module D — Member Dashboard  (`inc/dashboard/`)

Read-only. **No `agarwal_log_activity()` calls — verified CORRECT, not a gap.**
The dashboard assembles and displays data (profile, membership, owner-gated
payment history, family view); it has no `admin_post` / AJAX / REST handler and
never writes. Mirrors the project norm that viewing is not an auditable event
(Module F logs only exports, not on-screen viewing).

### Module E — Admin Membership Management  (`inc/admin-members/`)

| Action | Logged? | Call site | module / action / object_type | Actor | Notes |
|---|:---:|---|---|:---:|---|
| Admin deactivates a member | ✓ | `class-agarwal-member-status.php::deactivate()` | `admin-members` / `deactivated` / `user` | ✓ (`$actor_user_id`) | `meta.reason`, `meta.roles`; also kills sessions |
| Admin reactivates a member | ✓ | `::activate()` | `admin-members` / `activated` / `user` | ✓ | `meta.roles` |
| Manual member-role grant blocked + reverted (wp-admin) | ✓ | `class-agarwal-role-lock.php::guard_set_role()` → `log_block()` | `admin-members` / `blocked_role_grant` / `user` | ~ (the acting admin) | `meta.attempted_role`, `old_roles`, `pagenow` |
| Out-of-band member-role grant recorded (e.g. WP-CLI, not reverted) | ✓ | `::log_block()` | `admin-members` / `unsanctioned_role_grant` / `user` | ~ (0 under CLI) | `meta.is_cli` records the context |

Handlers: `admin_post_agarwal_activate_member` / `_deactivate_member`
(`class-agarwal-members-admin.php`, both gate `manage_options` + nonce, pass
`get_current_user_id()` as actor) → the logged methods above. No bulk action.

### Module F — Membership Reports  (`inc/reports/`)

| Action | Logged? | Call site | module / action / object_type | Actor | Notes |
|---|:---:|---|---|:---:|---|
| Admin exports the report (CSV or PDF) | ✓ | `class-agarwal-reports-admin.php::maybe_handle_export()` | `reports` / `export` / `membership_report` | ~ (the acting admin) | `meta.format`, `meta.row_count`, `meta.filter_summary` |
| Admin views / filters the report on screen | — (by design) | — | — | — | on-screen viewing/filtering is not an extraction — deliberately not logged (documented in Module F session log) |

Handler: `maybe_handle_export()` on `admin_init` gates `manage_options` + nonce,
and `Agarwal_Reports_Query::run()` / `::export_rows()` independently return
`WP_Error('forbidden')` for any non-admin.

---

## Entry-quality observations (handed back — NOT fixed here)

Per the session brief, another module's files are not edited from Module G.
These are for the user to decide on (dispatch a logging-only follow-up, or
accept as-is):

1. **`payments/payment_recorded` and `payments/payment_failed` are thin.**
   `inc/payments/class-agarwal-membership-sync.php::handle_invoice_paid()`
   (line ~163) and `::handle_invoice_failed()` (line ~203) call
   `agarwal_log_activity()` with **no `object_id`** (the `wp_agarwal_payments`
   row id is created by `insert_payment()` immediately above but its return
   value is discarded) and **no `meta`**. The amount, currency and Stripe
   invoice id are only in the free-text `description`. Every other payments
   entry sets `object_id` + `meta`. Suggested fix (logging-only): capture
   `$payment_id = self::insert_payment(...)` and pass
   `object_id => $payment_id`, `meta => [ amount, currency, stripe_invoice_id ]`.

   **STATUS — FIXED 2026-09-10** (logging-only follow-up, branch
   `feature/audit-payment-meta`, merged to master as `051afd1`).
   Both handlers now capture `$payment_id = self::insert_payment(...)` and pass
   `object_id => $payment_id` plus
   `meta => [ amount, currency, stripe_invoice_id, stripe_payment_intent_id ]`
   (amount/currency reuse the exact values written to the payment row — paid
   path `amount_paid / 100`, failed path `amount_due / 100`). No behaviour or
   control-flow change; `object_type` stays `payment` and `actor_user_id`
   stays `0` (webhook/system). `MembershipSyncTest` asserts the enriched row
   for both `invoice.paid` and `invoice.payment_failed`.

2. **`onboarding/class-agarwal-onboarding-shortcodes.php::handle_back_to_info()`**
   (`admin_post_agarwal_back_to_info`) cancels a pending OTP code
   (`Agarwal_OTP::cancel_pending()`) and rewinds the onboarding step, with **no
   audit row**. It is pure user-initiated back-navigation (not admin-facing, not
   security-sensitive), so this is defensible — flagged only for completeness.
   If the user wants OTP-code invalidation audited, that is a one-line add in
   `Agarwal_OTP::cancel_pending()`.

3. **`onboarding/class-agarwal-onboarding-shortcodes.php::handle_dev_nav()`**
   (`admin_post_agarwal_dev_nav`) jumps a user between onboarding steps
   bypassing validation, with **no audit row**. It is gated on
   `wp_get_environment_type() !== 'production'` and self-disables on a real
   deploy, so it cannot run in production — acceptable as-is. Flagged for
   awareness.

4. **`payments/class-agarwal-mock-checkout.php::handle_cancel()`**
   (`admin_post_agarwal_mock_checkout_cancel`) is not logged — correct, because
   nothing changes (no rows written, just a redirect + notice). No action needed.

5. **`admin-members` role-lock entries default `actor_user_id`.**
   `class-agarwal-role-lock.php::log_block()` does not pass `actor_user_id`, so
   it falls back to `get_current_user_id()`. In the manual-admin context this is
   the acting admin (correct); under WP-CLI it is `0` (acceptable — `meta.is_cli`
   captures that). No action needed; noted for completeness.

---

## Auth events (documentation gap, now closed)

`inc/audit-log/class-agarwal-audit-log-auth-events.php` (added in the
manual-testing-fixes pass, 2026-09-10) was never listed here. For the record:

| Action | Hook | module / action / object_type | Actor | Notes |
|---|---|---|---|---|
| Sign-in | `wp_login` | `auth` / `login` / `user` | ✓ the signing-in user | |
| Sign-out | `wp_logout` | `auth` / `logout` / `user` | ✓ the signing-out user | |
| Failed sign-in | `wp_login_failed` | `auth` / `login_failed` / — | `0` (system) | attempted username in `meta` only, never as actor — a typo'd username must never be attributable to a real account |

---

## Site-wide expansion (2026-09-16, `feature/audit-log-expansion`)

The site owner wants the log to answer "what happened on this site and who
did it" for WordPress-wide activity, not only this app's own membership /
payment actions. Five new listener classes were added under `inc/audit-log/`
(all new files — no other module's files were edited), each following the
same pattern as the existing auth-events listener: a WP-core hook fires, the
listener writes via `agarwal_log_activity()`. Plus a retention cron.

### Content — `class-agarwal-audit-content-events.php` (module `content`)

| Action | When |
|---|---|
| `created` | A new post/page/menu-item/reusable-block/custom-type leaves `auto-draft`/`new` into a non-`publish` status |
| `published` | Leaves `auto-draft`/`new` (or any other status) into `publish` |
| `status_changed` | Any other status transition (e.g. draft ↔ pending ↔ private) |
| `trashed` / `restored` | Moved to/from Trash |
| `updated` | Saved with **no** status change but title/slug/content differs (coarse `fields_changed` list only — never the content itself or a diff) |
| `deleted` | Permanently deleted (`before_delete_post`) |

Tracked types: `page`, `post`, `nav_menu_item` (menu edits), `wp_block`
(reusable blocks), and any other custom post type. Excluded: `revision`,
`auto-draft` (as a status, not yet a real post), `customize_changeset`,
`oembed_cache`, `wp_global_styles`; autosave requests are skipped via
`DOING_AUTOSAVE`. `transition_post_status` is the single source of truth for
status facts; `post_updated` only fires the `updated` row when that same save
did **not** already get logged as a status transition (a per-request flag
prevents double-logging one save).

### Users & accounts — `class-agarwal-audit-user-events.php` (module `users`)

| Action | Hook | Notes |
|---|---|---|
| `user_created` | `user_register` | description notes "via membership approval" when detectable — see Dedup below |
| `user_updated` | `profile_update` | only for `display_name` / `roles` changes (email has its own action — see below); no row at all if neither changed |
| `email_changed` | `profile_update` (diff) | old → new email, its own dedicated action |
| `password_changed` | `profile_update` (hash diff) | fires whenever the password hash actually changed, self or admin-on-behalf; `meta.self_service` distinguishes; **never logs the hash** |
| `password_reset_requested` | `retrieve_password` | self-service: logged-out, or current user == target |
| `password_reset_sent_for_user` | `retrieve_password` | admin-triggered: current user has `edit_users` and != target (the Users-list "Send password reset" row/bulk action); names both admin and target |
| `password_reset_completed` | `after_password_reset` | actor = the target account |
| `role_changed` | `set_user_role` / `add_user_role` / `remove_user_role` | old → new roles; see Dedup below for the Module E boundary |
| `user_deleted` | `delete_user` (pre-capture) + `deleted_user` | login/email captured before the account is gone |

### Site administration — `class-agarwal-audit-admin-events.php` (module `site-admin`)

`plugin_activated` / `plugin_deactivated` / `plugin_deleted` / `theme_deleted`
/ `theme_switched` / `plugin_installed` / `plugin_updated` /
`theme_installed` / `theme_updated` (from `upgrader_process_complete`,
`type` ∈ {plugin, theme} only — `type === 'core'` is intentionally skipped
here since `core_updated` (from `_core_updated_successfully`) already covers
it, more simply) / `setting_changed` (from `updated_option`, **whitelisted
keys only**: `blogname`, `blogdescription`, `admin_email`, `siteurl`, `home`,
`users_can_register`, `default_role`, `permalink_structure`,
`timezone_string`, `WPLANG` — every other option is deliberately never
logged; too noisy).

`edit_theme_plugin_file` (the optional file-editor-save item) was **not**
implemented: this WP core version (7.1) has no actual `do_action(
'edit_theme_plugin_file', … )` hook — `wp_edit_theme_plugin_file()` is a
plain function with no dedicated action to observe without wrapping core
itself, which is out of scope. Flagged for a future session if a stable hook
point appears in a later core version.

### Email & media — `class-agarwal-audit-comms-events.php` (modules `email`, `media`)

`email_sent` (from the `wp_mail` **filter** — `$args` always returned
unchanged; recipients + subject + best-effort trigger user/System/cron).
OTP-email exclusion: no email-based OTP exists in this codebase (OTP is
SMS-only via Twilio — `inc/onboarding/class-agarwal-otp-client-*.php`), but
the guard is in place: a subject containing "verification code" / "your otp"
/ "one-time password" is never logged, and the `agarwal_audit_skip_email`
filter lets future code opt out without a subject match at all.
`media_uploaded` / `media_deleted` (from `add_attachment` / `delete_attachment`).

### Retention — `class-agarwal-audit-log-retention.php`

Daily WP-Cron job (`agarwal_audit_log_retention_purge`), scheduled on
`after_setup_theme`/`after_switch_theme` guarded by `wp_next_scheduled()`
(mirrors Foundation's own table-migration hook pattern — this theme has no
plugin-style activation hook). Deletes rows older than
`AGARWAL_AUDIT_LOG_RETENTION_DAYS` (default `365`, defined in
`inc/audit-log/loader.php`, overridable in `wp-config.php`; `<= 0` keeps
everything) in batches of 1000 (`DELETE … ORDER BY id ASC LIMIT 1000` in a
loop), capped at 500 batches per cron run as a safety limit.

**Index check — no Foundation follow-up needed.** The build brief asked this
session to verify `wp_agarwal_audit_log.created_at` is indexed before
shipping a job that filters on it, and to STOP if it isn't.
`class-agarwal-foundation-tables.php::get_schema()` already declares
`KEY created_at (created_at)` on the table — confirmed present, so the
retention job is safe to ship as-is with no schema change.

### Dedup decisions

1. **`user_register` vs Module B's `membership-requests / approved`.**
   `Agarwal_Membership_Requests::approve()` calls `wp_insert_user()`
   internally, which fires `user_register` (this listener) *before* that
   method's own `agarwal_membership_request_approved` action fires — so
   `did_action()` can't see it yet at the point `user_register` runs. Both
   rows are kept (an auditor wants "account #42 created" as a first-class
   fact, not folded into the approval event); a short `debug_backtrace()`
   check (looking for `Agarwal_Membership_Requests::approve` in the call
   stack — read-only, no Module B file touched) lets the `user_created`
   description note "via membership approval" when that's actually how the
   account was created.

2. **`role_changed` vs Module E's `Agarwal_Role_Lock`.** Module E's
   `set_user_role` guard reverts + logs a *blocked* grant of `paid_member` /
   `non_paid_member` from a manual admin screen as `admin-members` /
   `blocked_role_grant` (reverted) or `unsanctioned_role_grant` (out-of-band,
   e.g. WP-CLI, not reverted). This listener mirrors `Agarwal_Role_Lock`'s
   own `is_locked_grant()` decision (via its public `locked_roles()` method —
   no Module E file edited) and skips `role_changed` for exactly that
   transition, so the two modules never both narrate the same grant. Every
   other role transition — including the revert-back itself (logged as a
   `non_paid_member ← paid_member` "allowed reduction", which is accurate:
   that transition type is allowed by design regardless of *why* it
   happened) and any change involving a non-member role — is logged here.

3. **`user_updated`'s `roles` field vs `role_changed`.** The build brief asks
   `profile_update`'s diff to include `roles` among its tracked fields. Since
   `set_user_role` already fires (and is logged, subject to the dedup above)
   *before* `profile_update` within the same `wp_insert_user()` call, a role
   change made via the profile screen produces both a dedicated
   `role_changed` row (full old/new detail) and, if `display_name` also
   changed in the same save, a `user_updated` row whose `fields_changed`
   list includes `roles`. This is accepted overlap (same reasoning as #1) —
   an admin comparing the two should read them as one story, not a
   contradiction.

### Manual QA

See `session-logs/audit-log-expansion.md` for the numbered manual QA
checklist covering these five listeners plus the retention job — not yet
human-run, per project norm (deferred to the single full-QA pass after all
Phase 2 modules are built).
