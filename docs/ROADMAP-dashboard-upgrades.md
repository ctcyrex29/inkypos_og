# InkyPOS dashboard upgrades: plan

Status: proposed, December 2026. Covers the business back office (`apps/web/src/pages/business`) and the Inkgenius admin portal (`apps/web/src/pages/inkgenius`), plus the API and till changes each one needs.

Sizes: **S** is about 1–2 days, **M** about 3–5 days, **L** about 1–2 weeks of focused work, each including tests.
**Till build?** means the item changes the phone app, so it reaches shops only after a new EAS build and a Play Store update. Items without it ship as soon as they are pushed (Vercel and Render redeploy themselves), and they also appear in the in-app back office.

---

## Rules every item follows

1. **Sales are never edited.** Tills send sales and refunds as signed, append-only sync events. Anything that "changes" a sale afterwards (a payment confirmation, a void, an account payment) is a new record that points at it. Reports read both.
2. **Everything is tenant-scoped** through the existing tenant middleware. Every new table has `tenant_id` and every query filters by it. Each new endpoint gets a test proving business A cannot read business B.
3. **Money is in minor units** (cents) with a currency code, as today. There are no floats.
4. **Every admin or manager action is audited** with `Audit::record(...)`, so it shows in the activity logs.
5. **Lists are paginated on the server** (cursor or page plus `per_page`, capped at 100) with server-side search and date filters. The current pages load everything, which is fine for 200 products and not for 50,000 sales lines.
6. **Tests ship with the feature:** PHPUnit feature tests for the API and Vitest page tests for the web, in the existing patterns (`tests/Feature/Api/V1/*`, `BackOffice.test.tsx`).
7. **Free-hosting limits.** Render free has no cron and sleeps when idle. Neon free has 0.5 GB of storage. See Phase 0 and the "Hosting" section at the end.

---

## Phase 0: Foundations (about 1 week, no till build)

Shared pieces that later phases depend on. Build them once.

| # | Piece | What | Size |
|---|---|---|---|
| F1 | **Paginated list API pattern** | A helper (`app/Http/Paginates.php`) returning `{data, meta: {next_cursor}}`, plus a matching `usePagedLoad` hook and a "Load more" / pager in `DataTable`. | S |
| F2 | **Scheduled jobs without cron** | `POST /api/v1/internal/run-schedule`, protected by a secret header (`SCHEDULE_TOKEN` in Render env). A free external pinger (cron-job.org, or a GitHub Actions `schedule:` workflow) calls it every 15 minutes, and it runs `schedule:run`. This also keeps Render warm during the day. | S |
| F3 | **Email sending** | Switch `MAIL_MAILER` from `log` to a free transactional provider (Brevo: 300 a day free; or Resend: 3,000 a month free). The user creates the account and pastes the API key into Render. Add a branded mail layout. | S |
| F4 | **Notifications table and outbox** | `notifications` (tenant_id nullable, channel `email`/`whatsapp`/`in_app`, to, template, payload, status, sent_at, error), plus a queued sender. Every reminder and alert goes through it, so there is one log of what was sent. | M |
| F4a | **Account and security emails** (DONE, Dec 2026) | Through the outbox (F4), never containing a password: welcome on signup; business activated; forgot password (one-time link, 1 hour) with /forgot-password and /reset-password pages; "choose your password" link (7 days) when Inkgenius creates an account or support resets one; password changed; sign-in from a new device (known_sign_ins keeps only a hash); account deleted and business deleted. Sent once the database change commits; a mail-server failure never blocks sign-in (the outbox retries). Inkgenius staff accounts are not covered yet. | S |
| F5 | **WhatsApp channel (optional, later)** | Meta WhatsApp Cloud API needs a verified Meta Business account and approved message templates, and Meta charges per conversation. Until then, show **"Send on WhatsApp"** buttons that open `wa.me/<number>?text=…` with the message filled in, which costs nothing. | M |
| F6 | **Plan features in code** | A `PlanFeatures` helper reading `plans.features` (JSON) so pages and endpoints can check, for example, `customer_accounts` or `multi_branch`. Many later items are gated by plan. | S |

---

## Phase 1: Back-office quick wins (about 2 weeks, no till build)

### B1. Sales list and receipt lookup (M)
**Why:** managers can see totals but not individual sales: they can't find a receipt, check what was sold, or see who refunded it.
- **API:** `GET /sales` (filters: date range, branch, till/register, cashier, payment type, customer, receipt number, minimum/maximum total; paginated with F1) and `GET /sales/{id}` (lines, payments with status, refunds against it, shift, device, cashier, customer). Data comes from the existing `sales`, `sale_lines`, `sale_payments`, `refunds*` and `shifts` tables. Requires the `reports.view` style permission that managers already have.
- **Web:** a new **Sales** page in the nav. The table shows receipt number, time, till, cashier, items, total, payment and a status badge (refunded or part refunded). A detail drawer shows the receipt layout, refunds and a **Print / Share PDF** button (reusing `buildPdf`). Quick search by receipt number, so a scanned receipt barcode works too. Export the filtered list to CSV/PDF.
- **Tests:** filtering, tenant isolation, refunds shown on the original sale, export.
- **Done when:** a manager can find any receipt from last month in under 10 seconds.

### B2. Payment confirmations: EcoCash, swipe, transfer (M)
**Why:** payment types can start as `pending_confirmation`, but nothing lets a manager mark them received or failed.
- **API:** new table `payment_confirmations` (tenant_id, sale_payment_id, outcome `confirmed`/`failed`, reference, note, confirmed_by_user_id, confirmed_at). The original `sale_payments` row is not changed, per rule 1. Endpoints:
  - `GET /payments/pending` (by payment type, date, till);
  - `POST /payments/{id}/confirm` and `POST /payments/{id}/fail`;
  - `POST /payments/confirm-batch`.
  Reports and the cashbook treat a payment's latest confirmation as its current status.
- **Web:** a **Payments to confirm** page with a count badge in the nav and on the Dashboard. You tick payments off against the EcoCash statement, matching by reference or amount, then bulk-confirm. Failed payments show as **money owed** on the sale and in a **Failed payments** report, with the cashier's name.
- **Later, optional:** import an EcoCash or bank statement (CSV) and auto-match by reference and amount.
- **Done when:** at the end of the day the pending list can be cleared, and reports split confirmed money from still-pending money.

### B3. Bulk product import, export and price changes (M)
**Why:** a new shop has hundreds of items to enter.
- **API:**
  - `POST /products/import`: CSV or XLSX parsed on the server with `openspout/openspout`. It has a **dry run** mode that returns, per row, will-create, will-update (matched by SKU or barcode) or error with the reason; then a confirm call applies it in one transaction. Columns: name, SKU, barcode(s), price, cost, category (created if missing), unit, tax rate, track stock, opening stock (written as a stock adjustment).
  - `POST /products/bulk`: price change by % or fixed amount, rounded to 0.05/0.10, for a filtered set; also category move and for-sale on/off.
  - Every change bumps catalogue versions, so tills pick it up on the next sync.
- **Web:**
  - **Import** button: download a template, upload, see a preview table with errors highlighted, then **Import 248 products**.
  - **Export** button (CSV/XLSX).
  - Tick-boxes in the Products table with a bulk action bar: change price, category, on/off.
- **Tests:** a 1,000-row import, duplicate barcodes reported, rollback on error, price-rounding cases.
- **Done when:** a 500-line supplier price list imports in under a minute with a clear error report.

---

## Phase 2: Admin money (about 2–3 weeks, no till build)

### P1. Subscription payments and invoices (L)
**Why:** "paid until" is the only billing record, and the **Accounts** role has no tools.
- **API:**
  - New `plans.prices` (JSON per currency and billing period: monthly, quarterly, yearly).
  - Tables:
    - `platform_invoices` (tenant_id, number `INK-2027-0001`, period_start/end, plan_id, amount_minor, currency, status `open`/`paid`/`void`, due_at, issued_at);
    - `platform_payments` (invoice_id nullable, tenant_id, amount_minor, currency, method `ecocash`/`cash`/`bank`/`card`, reference, received_at, recorded_by).
  - Recording a payment can extend `current_period_ends_at` (the server suggests the new date from the plan period).
  - Endpoints under `/platform/billing/*`, gated by a new `billing.manage` permission. Accounts and Administrators get it; Support gets view only.
- **Web (Inkgenius):** a **Billing** page with three tabs: invoices (open, overdue, paid), payments and a record-payment form. On each Business page: a billing tab with history, **Issue invoice**, **Record payment**, and a **Send invoice** PDF by email or WhatsApp link.
- **Web (business):** a **Subscription** page (see B13) showing their invoices.
- **Done when:** any customer's payment history and balance can be answered from the portal.

### P2. Revenue dashboard (M)
- **API:** `GET /platform/metrics`: income this month and last; monthly recurring revenue (MRR) by plan; counts of active, trial, past due and suspended businesses; businesses expiring in 7 and 30 days; trial-to-paid conversion over the last 90 days; cancellations (churn); new signups per week.
- **Web:** an upgraded **Overview** with stat cards, a 12-month income chart (following the dataviz rules: one hue, clear labels) and an "expiring soon" list, each with a **Remind** button.
- **Size note:** M, because it depends on P1's data.

### P3. Renewal reminders and automatic suspension (M)
- **Server:** a daily job (via F2) that does three things.
  1. Sends reminders at 7, 3 and 1 day(s) before expiry, and on the day.
  2. Gives a **grace period** (`plans.limits.grace_days`, default 5) in which the status is `past_due` and tills show a "payment due" banner but keep selling.
  3. After grace, sets `suspended`. Tills already stop selling when entitlement lapses: check that existing entitlement documents expire correctly and that offline tills honour the expiry date.
  Every step writes to F4 notifications and the audit log. A per-business **"pause automatic suspension"** switch lets Administrators handle special arrangements.
- **Web:** a reminder history on the Business page, and settings for reminder days and the message text.
- **Done when:** no one has to remember to chase renewals, and nobody is suspended without at least three reminders.

### P4. Plan editor (S)
- **API:** `POST /platform/plans` and `PATCH /platform/plans/{id}` (name, prices, limits such as tills, branches, staff and products, feature flags), with Administrators only. Changing a live plan affects subscribers at their next period. Plans can't be deleted, only retired (`is_active=false`).
- **Web:** **Plans** becomes editable, with a subscriber count on each plan.

---

## Phase 3: Support tools (about 2–3 weeks; one small till change)

### P5. Till health across all customers (M, **small till build**)
- **Till change:** each sync push also sends `app_version`, `os`, the count of pending/needs-review sales, the oldest unsynced sale's time and free storage. Store them on `devices` as new columns: `app_version`, `pending_count`, `oldest_pending_at`, `last_sync_ok_at`, `last_error`.
- **API:** `GET /platform/devices` (all tenants, filters: not seen for over 24 h or 3 days, has pending sales, old app version, needs review).
- **Web:** a **Tills** page in the portal with red/amber/green health and filters. Each row links to the business and offers **Send WhatsApp to manager** with a pre-filled "your till X hasn't synced since…". The business's own **Tills** page gets the same health columns.
- **Done when:** support sees a problem till before the customer phones.

### P6. Support notes and contact history (S)
- Table `support_notes` (tenant_id, author platform_user_id, kind `call`/`visit`/`whatsapp`/`note`, body, follow_up_at, resolved_at).
- The Business page gets a timeline of notes plus key audit events; follow-ups due appear on the Overview.

### P7. "View as business" (read only) (M)
- **API:** `POST /platform/businesses/{tenant}/view-as` issues a short-lived (30 min) business token with a `read_only` scope and `impersonated_by` claim. Middleware rejects every non-GET request with that scope. It needs the `businesses.support` permission. Both the start and every page viewed are audited and shown to the business in its own activity log, for transparency.
- **Web:** opens the back office in a new tab with a fixed yellow banner, "Inkgenius support is viewing (read only) · End".
- **Tests:** write attempts are refused, the token expires, and it is audited on both sides.

### P8. Platform activity log (S)
- **API:** `GET /platform/audit` (who, action, business, date range), gated by the existing `audit.view` permission.
- **Web:** an **Activity** page in the portal with filters and CSV export.

---

## Phase 4: Retail depth (about 3 weeks, no till build)

### B8. Full stocktake (M)
- Tables `stocktakes` (branch, status `counting`/`review`/`posted`, started_by, posted_by) and `stocktake_lines` (product, expected_milli frozen at start, counted_milli, counted_by).
- **Web:**
  1. **Start stocktake**, optionally for one category.
  2. Count screen: big inputs; in the app, scan to find the item, then type the count. Several people can count different categories at once.
  3. A **variance report** (quantity and value) and **Post**, which writes the stock adjustments in one go.
- Sales made during the count are handled by recording the expected quantity at start plus movements since.

### B9. Purchase orders (M)
- Tables `purchase_orders` and `purchase_order_lines` (status `draft`/`sent`/`part_received`/`received`/`cancelled`).
- **Web:** create an order from a supplier, prefilled with **low-stock suggestions** (reorder level minus on hand), then share it as PDF or WhatsApp. **Receive** turns it into the existing goods-received flow with quantities prefilled and differences shown.

### B10. Stock transfers between branches (M, plan-gated `multi_branch`)
- Tables `stock_transfers` and `stock_transfer_lines` (from_branch, to_branch, status `sent`/`received`), writing paired stock movements: out on send, in on receive.
- **Web:** **Transfers** under Stock, with send and receive and the receiver confirming quantities.

### B7. Barcode and shelf labels (S)
- **Web only:** pick products (or "everything from this delivery"), then a label size (A4 sheet of 3×8, 2×7, or a 58 mm thermal roll), and generate a PDF with name, price and barcode (`bwip-js`, client-side).
- Products with no barcode get an **internal barcode** (EAN-13 with the in-store prefix `2`, unique per business) assigned and saved, so loose and bakery items become scannable.

---

## Phase 5: Changes that touch the till (about 4–5 weeks, **till build**)

Discounts, credit sales and permissions change how the till sells, so they need `packages/core` pricing changes, a new sync event version, server validation and a new app build. Do them together, so shops update the app once.

### B6. Discounts and promotions (L)
- **Core:** line and whole-sale discounts (percentage or amount) with a reason; tax is computed after the discount, keeping today's rounding rules. Add a `discount_minor` and `discount_reason` to sale lines and sales, as a new event schema version that the server accepts alongside the old one.
- **Till:** a **Discount** button on a line or the sale, limited by role. A cashier's discount above a set % needs a manager PIN (reusing the PIN check).
- **Promotions (second step):** time-based prices (happy hour) and "buy X get Y / multi-buy", applied automatically in `priceCart`.
- **Web:** a **Promotions** page; discount settings (maximum % per role); a **Discounts report** by cashier and reason.
- **Tests:** heavy pricing unit tests in core (tax-inclusive and exclusive, mixed currencies, refunds of discounted lines).

### B4. Customer accounts: credit sales (L, plan-gated `customer_accounts`)
- **Core and till:** a new tender kind, `on_account`, allowed only when a customer is attached and within their credit limit. The limit and balance are synced to the till; offline, the till uses its last known balance plus its own unsynced sales.
- **API:** `customer_ledger` (sale charge, payment, adjustment, opening balance), payments recorded in the back office or on the till as an **Account payment**, and an aged-debtors report (0–30, 31–60, 61–90, 90+ days).
- **Web:** on each customer, the balance, credit limit, a statement PDF and WhatsApp link, and **Record payment**. A **Debtors** report and a dashboard card for total owed.
- **Done when:** a shop can sell on credit, see who owes what, and send a statement.

### B12. Finer staff permissions (M)
- **Core:** replace `tillRoleCan(role, action)` with role + permission sets: owner, manager, **supervisor** and cashier presets plus per-person overrides. Examples: can refund, can discount up to X%, can open the cash drawer without a sale, can void a line, can see reports on the till, can open the back office. They are synced with the staff list.
- **Web:** a permissions editor on the **Staff** page with presets.
- **API:** the same permission names are enforced for back-office endpoints, so a "stock clerk" back-office user can do stock but not money.

---

## Phase 6: Communication and growth (about 3 weeks)

### B11 + P9. Alerts and announcements (M)
- **Business alerts (opt-in per manager):** low stock, an end-of-day summary (sales, cash, pending payments), a till not synced for 24 h, and a large refund or discount. Sent by email (F3) or as a WhatsApp link, via F4. Settings live on the business **Settings** page.
- **Announcements (Inkgenius):** `announcements` (audience: all, a plan, or chosen businesses; severity; starts/ends). They show as a dismissible banner in the back office and on the till home screen (the till part rides on the next till build).

### P10. Signup pipeline (S)
- Signups waiting for activation get a lead status (`new`, `contacted`, `demo booked`, `won`, `lost`), an owner, phone, town and notes (reusing P6). This becomes a board on the **Businesses** page.

### P11. Resellers and agents (M, only if you sell through agents)
- Table `agents` (name, phone, commission %); `tenants.agent_id`; a commission report from P1 payments; optionally an agent portal login with view-only access to their own businesses.

### B13. Subscription page for the business, with self-service payment (M)
- **Web (business):** a **Subscription** page showing plan, paid-until date, invoices (P1), and **Upgrade plan** / **Renew**.
- **Online payment:** integrate **Paynow** (Zimbabwe: EcoCash, OneMoney, cards). The return/webhook records a `platform_payment` and extends the period automatically. Paynow needs an Inkgenius merchant account, which the user sets up, and its integration ID and key go in Render env.
- **Done when:** a customer can renew at 9 pm by EcoCash without calling anyone.

### P12. Data export and account closure (S)
- **Export:** a ZIP of CSVs (products, customers, sales, sale lines, payments, stock, expenses) generated in the background and emailed as a time-limited link.
- **Closure:** Administrators only, with typed confirmation. The account is anonymised and closed after a 30-day hold (needed for tax records), not deleted instantly.

---

## Phase 7: ZIMRA fiscalisation (research first, then L+)

VAT-registered businesses must issue fiscal receipts through ZIMRA's Fiscalisation Data Management System (FDMS). This is a legal requirement for those customers and must be done right, so it starts with research, not code.
1. **Research (about 1 week):**
   - Get the current ZIMRA FDMS technical specification and the certification process for POS software.
   - Find out whether a fiscal device or virtual device per till is required.
   - Learn the rules for offline receipts and later submission, and the receipt QR or verification code format.
   - Decide whether to connect directly or through an approved partner.
2. **Design:** per-till fiscal device registration in the back office; signing or submission on the server, with a queue that tolerates offline tills; fiscal fields on the receipt; Z-report or day-close submission; credit notes for refunds.
3. **Build and certify:** till build plus API; ZIMRA test environment; certification.

Only businesses marked "VAT registered" use it, so others are not affected.

---

## Suggested order and timeline

| Weeks | Work | Ships via |
|---|---|---|
| 1 | Phase 0 foundations (F1–F4, F6) | push |
| 2–3 | B1 Sales list, B2 Payment confirmations, B3 Import / bulk prices | push |
| 4–6 | P1 Billing, P4 Plan editor, P3 Reminders and auto-suspend, P2 Revenue dashboard | push |
| 7–8 | P8 Activity log, P6 Support notes, P7 View as business, P5 Till health (server and web) | push, plus the P5 till part in the next build |
| 9–11 | B7 Labels, B8 Stocktake, B9 Purchase orders, B10 Transfers | push |
| 12–16 | B6 Discounts, B4 Customer accounts, B12 Permissions, announcement banner on the till | **one till build** |
| 17–19 | B11/P9 Alerts and announcements, P10 Pipeline, B13 Self-service payment (Paynow), P12 Export and closure, P11 Agents if needed | push |
| Parallel | Phase 7 ZIMRA research, then build | till build |

Roughly four to five months for one developer working with Claude. Each phase is usable on its own, so value arrives every two to three weeks.

---

## Things the user decides or sets up

- **Email provider account** (Brevo or Resend) and its API key in Render (F3).
- **External pinger** for scheduled jobs: a free cron-job.org account, or a GitHub Actions workflow, which needs no extra account (F2).
- **Prices per plan and billing periods** (P1/P4), plus grace days and reminder wording (P3).
- **Paynow merchant account** (B13).
- **Meta WhatsApp Business**, if automatic WhatsApp messages are wanted instead of tap-to-send links (F5).
- **ZIMRA:** who handles registration and certification (Phase 7).
- Whether to sell through **agents** (P11).

## Hosting: when free stops being enough

- **Neon free (0.5 GB):** sales lines are the biggest table. Roughly 1 KB per line across sales, lines, payments, events and indexes means about 500,000 lines in total, which is a few busy shops for a year. Watch the size on the Neon dashboard. Upgrade (Neon Launch plan) or archive `sync_events` older than 90 days once usage passes about 60%.
- **Render free:** sleeps after 15 minutes, which means slow first loads. The F2 pinger helps during working hours. With paying customers, move to the Starter instance (always on), mainly so tills sync instantly and the back office never takes 50 seconds to wake.
- **Backups:** Neon free keeps a short restore window. Add a weekly `pg_dump` to private storage (a GitHub Actions job) before the first paying customers rely on it.
