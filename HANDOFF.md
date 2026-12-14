# Agarwal Samaj UAE website: handoff

Prepared 14 December 2026.

## 1. Read this first

- This repository holds the site's **custom code only**. It does not give access to the live site.
- The code is the developer's local working copy. It has **not been compared file by file with the live server**. Do that before your first deploy (section 8).
- Pages, menus, Bricks templates, events, members and settings live in the **database**, not here.
- No passwords, keys, member data or database dumps are in this repository. Keep it that way.

## 2. What the site is

A WordPress membership site for Agarwal Samaj UAE.

| Item | Value |
|---|---|
| Hosting | Hostinger |
| WordPress | 7.1.3 (local copy) |
| PHP | 8.5.1 (local copy) |
| Theme | Bricks 2.4.3 with the `bricks-child` child theme (all custom code) |
| Plugins in use | Advanced Custom Fields, Meta Box, All-in-One WP Migration |
| Also installed, inactive | UpdraftPlus, Wordfence |
| Currency | AED |
| Public contact | uaeagarwalsamaj@gmail.com |

Do not add LiteSpeed Cache. It broke site features and was removed.

Bricks is a paid theme. It is not included; install it with the organisation's own licence.

## 3. Access to collect

None of these are in the repository. Ask the outgoing owner to hand each one over privately, through a password manager.

- [ ] Hostinger account (hosting panel, SFTP, database)
- [ ] Domain registrar and DNS
- [ ] WordPress administrator account on the live site
- [ ] Production `wp-config.php` (lives on the server only)
- [ ] Bricks licence, and the ACF licence if Pro is used
- [ ] WhatsApp provider account (api.whatsappbiz.com) and its API key
- [ ] Stripe account, if it is still wanted
- [ ] The organisation's Gmail account
- [ ] The Google Form response sheet used as the source for member imports
- [ ] A current full backup of the live files and database

## 4. Code layout

Everything is under `wp-content/themes/bricks-child/inc/`. Each module has a `loader.php`, loaded from `functions.php`.

| Folder | What it does |
|---|---|
| `foundation` | Custom tables, the two member roles, activity log helper, static datasets |
| `membership-requests` | Registration request form, admin list, emails |
| `onboarding` | Sign-up steps, profile, family members, WhatsApp code, login redirects |
| `payments` | Plans, Stripe checkout and webhooks (switched off) |
| `admin-members` | Members screen, CSV import, welcome emails, "Mark as paid" |
| `dashboard` | Member's own "My Membership" page |
| `directory` | Member directory and who may see which field |
| `reports` | Admin membership reports with CSV and PDF export |
| `audit-log` | Activity log screen, export, retention |
| `events` | Event filters, single event page, registrations, event payments, gallery |
| `login-branding` | Styling of the WordPress login screen |

### Pages and shortcodes

| Page | Shortcode |
|---|---|
| `/request-membership/` | `[agarwal_membership_request_form]` |
| `/complete-your-registration/` | `[agarwal_onboarding]` |
| `/membership/` | `[agarwal_dashboard]` |
| `/directory/` | `[agarwal_directory]` |
| `/events/` (Bricks template) | `[agarwal_events_filter]` |
| `/gallery/` | `[agarwal_event_albums]` |

Other shortcodes: `agarwal_manage_membership`, `agarwal_plan_selection`, `agarwal_event_gallery`, `agarwal_event_registration`.

The Events post type and its fields were created in the ACF admin screens, so they exist only in the database.

### Database tables (prefix `wp_agarwal_`)

`membership_requests`, `memberships`, `payments`, `family_units`, `family_members`, `audit_log`, `event_registrations`, `event_attendees`.

## 5. Members and access

| | Visitor | `non_paid_member` | `paid_member` | Administrator |
|---|---|---|---|---|
| Own dashboard | No | Yes | Yes | n/a |
| Member directory | No | No (shown a "paid members" notice) | Yes | Yes |
| "Directory" menu item | Hidden | Hidden | Shown | Shown |
| Members-only events | No | No | Yes | Yes |

- A member counts as paid when their latest membership row is `active` or `trialing`.
- The directory lists paid households only. Field rules are in `directory/class-agarwal-directory-visibility.php`.
- Family members have accounts but cannot log in while family logins are switched off.
- Role changes are locked. One named administrator can move a member to paid with **Members → Mark as paid**.

## 6. Settings in wp-config.php

Set these on the server. Never commit the file.

| Constant | Effect | Default |
|---|---|---|
| `AGARWAL_PAID_UPGRADE_ADMIN` | Email, login or ID of the one admin who may mark members paid and import CSVs | Unset: nobody can |
| `AGARWAL_PAYMENTS_ENABLED` | Shows the payment step in registration | Off |
| `AGARWAL_WHATSAPP_VERIFICATION_ENABLED` | Verifies mobile numbers by WhatsApp code | Off |
| `AGARWAL_WHATSAPP_API_KEY`, `AGARWAL_WHATSAPP_TEMPLATE_NAME` | WhatsApp sending | Unset |
| `AGARWAL_WHATSAPP_TEMPLATE_LANG`, `AGARWAL_WHATSAPP_TEMPLATE_BUTTON` | Template options | `en`, off |
| `AGARWAL_FAMILY_LOGINS_ENABLED` | Lets family members log in | Off |
| `AGARWAL_STRIPE_SECRET_KEY`, `AGARWAL_STRIPE_WEBHOOK_SECRET` | Stripe | Unset |
| `AGARWAL_AUDIT_LOG_RETENTION_DAYS` | Activity log retention | See `audit-log` |
| `AGARWAL_OTP_TEST_CODE` | **Local testing only.** Accepts one fixed code for any phone number | Never set on live |

Check the live `wp-config.php` for `AGARWAL_OTP_TEST_CODE` and remove it if present.

## 7. Routine tasks

### Import members (Members → Import)

- Upload a CSV, review the preview, then run. Sample layout: `docs/member-import-sample.csv`. The club's Google Form export layout is also accepted.
- A `Membership` column sets Paid or Non-paid. **A blank value means Paid.**
- `Gender` and `Spouse Gender` columns override the guess made from first names.
- Matching is by email, then household, then mobile. Re-importing **overwrites** differing values, so do not re-upload households that have since edited their profiles.
- The import deletes nothing and sends no email.

Paid households have already been imported into the live site this way.

### Welcome emails

On the Members list, queue the members to email. Only the main member of each household receives one. WordPress cron sends **5 per hour** (filter `agarwal_welcome_batch_size`). The set-password link lasts 24 hours.

Before a large send, confirm the live site sends through real SMTP with SPF and DKIM set up.

### Record an offline payment

**Members → Mark as paid**, signed in as the administrator named in `AGARWAL_PAID_UPGRADE_ADMIN`. For a main member it upgrades the whole family.

## 8. Local setup and deployment

1. Create a site in Local (or any WordPress stack) with PHP 8.x.
2. Restore a copy of the live database and uploads. Treat it as confidential.
3. Install Bricks and the plugins listed above.
4. Copy `wp-content/themes/bricks-child` into place.
5. In that folder run `composer install` to fetch the Stripe library.

To deploy, copy the changed theme files to Hostinger and take a backup first. Before your first deploy, download the live `bricks-child` folder and compare it with this repository, so you do not overwrite something newer.

### Tests

Each module has `tests/phpunit.xml`:

```bash
php phpunit.phar -c inc/directory/tests/phpunit.xml
```

**Tests run against the real database of the site they are in.** Never run them on the live site. Several also delete the whole activity log, so back up `wp_agarwal_audit_log` first.

Known failures on 14 December 2026: directory 3, admin members 1, events 7.

## 9. Open items

| Item | Current behaviour |
|---|---|
| Online payment | Off. Stripe code is kept, but the owner said a different gateway will replace it. |
| WhatsApp verification | Off until the sender is approved. |
| Directory field rules | Chosen by the developer; never confirmed against a requirements document. |
| Adding family on an individual plan | Blocked. Awaiting a policy decision. |
| Family relation labels | Gender is inferred for display; a few combinations show "Family member". |
| Membership start and expiry dates | Not imported from CSV. |
| Members still unpaid in the source sheet | Only households with a payment recorded were uploaded to the live site. |
