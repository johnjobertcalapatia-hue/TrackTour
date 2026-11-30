# Municipality Reports: transaction reports (plan, 2026-12-01)

**Status:** Stage 1 (audit) done. Plan only: nothing built, and no database change. Waiting for the decisions in §6 and a "go".

Each Tourism Office gets transaction reports for its own municipality. Bansud Tourism Office (Super Admin) gets all seven municipalities and can compare them. AJAX filters, server-side pagination, Excel (.xlsx) and PDF export with the same filters, and an audit-log entry for each export.

## 1. Audit: what the records hold today

### 1.1 Where each figure comes from

| Transaction type | Gross amount | Business earnings | Rider earnings | Office / TrackTour share | Municipality |
|---|---|---|---|---|---|
| Food order (cash) | `orders.total` | `order_settlements.restaurant_amount` | `deliveries.rider_commission`, `rider_earning_entries` | `order_settlements.platform_amount` = 20% of (food + system fee) | restaurant's town; per business on group orders (one settlement per business) |
| Food order (GCash) | `orders.total` | `order_settlements.restaurant_amount` | same | `order_settlements.platform_amount` = the system fee only (10%) | same |
| Fast Delivery | the Fast fee (`orders.rider_tip`, `delivery_speed = fast`) | — | 100% of the fee (today it's a rider tip) | none recorded today | restaurant's town |
| Ride | `orders.total` (`order_type = transport`) | — | `deliveries.rider_commission` = max(₱20, 40%), capped at the fare | fare − rider commission (worked out from two stored amounts; no settlement row) | driver's town (`users.municipality_id`); `commission_rate_snapshots.municipality_id` for rides accepted since 2026-11-24 |
| Ride extra charges | `ride_additional_charges` | — | per the ride rule | per the ride rule | as the ride |
| Ride cancellation fee | `ride_cancellation_penalties` | — | 100% to the accepting rider (§Q) | never office income | as the ride |
| Resort / hotel reservation | `bookings.total_amount`, `paid_amount` | the whole amount | — | **not recorded** (the office-set commission is resort Stage 9, not built) | resort's town |
| Rider cashout | `rider_payouts.paid_amount` (status paid) | — | money out | none (the 2% cash-out fee is §R Stage 2, not built) | rider's town |
| Refund | `refunds.amount` (succeeded), `refund_deduction` | reversal in `restaurant_wallet_transactions` | — | reversal | order's town |

### 1.2 Findings that shape the plan

1. **Tourism Office earnings and TrackTour earnings are not recorded separately.**
   - `platform_amount` is one figure; nothing splits it between the office and TrackTour.
   - Under the agreed rule (§R1 of `secure-transaction-audit.md`), TrackTour takes 10% of each town's **net earnings per period**, not a cut of each transaction. So a per-transaction "TrackTour earnings" column has no record behind it.
   - The records that would hold this (§R Stage 3: one earnings record per completed transaction, plus the period TrackTour calculation) are specified but **not built**. §R Stage 2 (GCash 80/20, Fast Delivery split, cash-out fee, cash-ride office share) is also not built.
2. **Cash and GCash food orders give the office different shares.** Cash takes 20% of (food + fee); GCash takes the 10% fee only. This is audit finding §C, and §R Stage 2 fixes it. A report built now would show the recorded amounts as they are.
3. **The office's share of a cash ride is never recorded as owed or remitted** (§R3). The driver keeps the whole fare, and nothing records the office's remainder. Counting it as office revenue would overstate what was actually collected.
4. **Reservations have no commission record.** Their office earnings would be ₱0 until resort Stage 9.
5. **"Excel" export today is not a real spreadsheet.** The business-owner export serves an HTML table with a `.xls` name. A real `.xlsx` needs a new Composer package: `phpoffice/phpspreadsheet`. Its PHP extensions (zip, gd, xml, xmlwriter, mbstring) are present locally and in the Docker image. PDF already works: `barryvdh/laravel-dompdf` is installed.
6. **Scoping and time are already in place.**
   - `/municipal/*` routes take the town from the signed-in office (`municipal.scope`), never from the request.
   - `MunicipalScopeService` already finds each town's orders, including the per-business split of group orders.
   - Existing reports already use Philippine local dates: `Asia/Manila` ranges converted to UTC, with the app timezone kept as UTC.
7. **Existing report pages:** Bansud `AdminReports.tsx` (`/api/admin/reports/*`) and towns `MunicipalReports.tsx` (`/api/municipal/reports`, statistics only, no money breakdown, no export). The new report goes on these pages as a **Transactions** tab, not as a new page.
8. **Demo records.** Real-town reports can't contain demo data, because demo records only live in demo towns. The new queries still add `is_demo = false` explicitly, because raw queries skip the model scope (Demo Stage 3, §B8).
9. **One questionable record on dev:** a ride shows "completed" with its GCash payment still "pending". The report would show it as **completed, payment not verified**, outside revenue.

## 2. Design

### 2.1 API (Stage 2)

| Endpoint | Who | Municipality |
|---|---|---|
| `GET /api/admin/reports/transactions` | Bansud (`bansud_tourism_office`) only | `municipality_id` = one of the 7 real towns, or empty for all |
| `GET /api/municipal/reports/transactions` | town offices (`tourism_office` + `municipal.scope`) | always the office's own town. A `municipality_id` that names a different town is refused with **403** and logged; it is never silently replaced. |
| `GET …/transactions/export?format=xlsx\|pdf` | same as above | same rules, identical filter validation |

- **Shared code:** both routes call one `MunicipalityTransactionReport` service. The routes only decide which towns the caller may see.
- **Filters**, all validated:
  - date from / to (Philippine dates, at most one year);
  - type: `food`, `fast_delivery`, `ride`, `reservation`, `cashout`, `refund`, or all;
  - payment method: `cash`, `gcash`, `pay_at_resort`, or all;
  - status;
  - page and per-page (at most 100).
- **Rows:** one query per type returns the same columns:
  - date, reference, type, municipality, business or rider, payment method, status;
  - gross, business, rider, office share, TrackTour share, fees and deductions, refunds.

  The queries are combined with `UNION ALL`, then sorted and paginated in the database (server-side). Rows are never built from all records in PHP.
- **Summary:** the totals come from the same filtered query, so the summary always matches the table and the export. For Bansud's "All municipalities", it adds one subtotal per municipality.
- **Statuses:**

  | Status | In the table | In revenue totals |
  |---|---|---|
  | Completed and payment verified | yes | yes |
  | Completed, payment not verified | yes, flagged | no |
  | Pending or failed payment | yes, when that status is chosen | no |
  | Cancelled | yes, amounts shown as ₱0 earnings | no |

  - **Refunds:** a refund is its own row, dated when it succeeded, with a negative amount. It reduces the totals in the period it happened, and the original sale stays in its own period.
- **Dates:** each row is filtered and shown by the date it became final:
  - completed: `completed_at`;
  - refund: `refunded_at`;
  - cashout: `paid_at`.

  Dates are converted to Asia/Manila time.
- **No new financial tables:** the report only reads existing records.
- **Export audit:** each export writes an `ActivityLog` entry `reports.transactions.export` with:
  - user and office;
  - format;
  - the full filters as JSON;
  - row count;
  - time.

  Exports are rate-limited, and capped at a maximum row count (10,000 suggested): above it, the export asks you to narrow the filters.

### 2.2 Page (Stage 3)

- **Layout:** one shared Transactions tab, aware of which portal it's in (`useOfficePortal`), like the other shared Bansud and town pages.
  - Bansud sees a Municipality dropdown (All plus the 7 towns).
  - A town office sees its town's name, fixed.
- **Controls:** date pickers, type, payment method and status dropdowns, summary cards, the transaction table, pagination with a result count, and Export Excel and Export PDF buttons.
- **AJAX:**
  - changing a filter fetches page 1 again, with no page reload;
  - an older request is cancelled when a newer one starts;
  - the filters live in the URL query, so moving between pages, reloading or going back keeps them;
  - the export buttons send exactly the filters on screen.

### 2.3 Exports (Stage 4)

Both formats include:
- the title "TrackTour — Municipality Transaction Report";
- the municipality, or "All municipalities";
- the reporting period and every filter;
- the generation date and time (PH) and the reporting office and user;
- summary totals and the financial breakdown;
- detailed rows and totals at the bottom;
- for "All", one subtotal per municipality.

- **Excel:** `.xlsx` built with PhpSpreadsheet, with Summary and Transactions sheets. Amounts are numeric cells formatted as ₱, so the totals can be recalculated.
- **PDF:** dompdf, landscape A4, with repeated table headers and page numbers.

## 3. Access rules and how they are tested (Stage 5, plus tests in every stage)

- Each of the 6 town offices gets only its own town.
  - `municipality_id` set to another town or to Bansud returns 403, on both the report and the export.
  - Changing the type, status or page never widens the scope.
- Bansud gets any one town or all seven. The subtotals add up to the all-towns total.
- The Bansud-assigned `tourism_office` account (not the Super Admin role) is a normal town office: it sees Bansud only.
- Tourist, owner, rider, staff, logged-out and demo accounts get 401 or 403 on every report and export route.
- Demo towns, users, businesses and transactions never appear, even when inserted directly into the tables.
- **Golden totals test:** fixed transactions, worked out by hand, cover:
  - cash and GCash food;
  - a group order across two towns;
  - Fast Delivery;
  - cash and GCash rides;
  - a reservation;
  - a cashout;
  - a full and a partial refund;
  - a cancelled order, a pending and a failed payment;
  - an order completed at 23:30 PH (UTC the day before) and one at 00:30.

  Every figure must match, and the Excel and PDF totals must equal the on-screen totals.
- Existing report and analytics tests must still pass unchanged.

## 4. Stages

| Stage | Work | Needs |
|---|---|---|
| 1 | Audit (this document) | done |
| 2 | Report service, both API routes, permission checks, status rules, feature tests | "go" + §6 decisions |
| 3 | Transactions tab: filters, summary, table, pagination, URL-kept filters, UI tests | review of Stage 2 |
| 4 | Excel + PDF export, export audit log, row cap, export tests | MR-D3 (new package) |
| 5 | Full access test: each town account and Bansud, in tests and in the browser (local build only, never pointing at production) | — |

Every stage: no commit, push or deploy without approval. Full Laravel and frontend suites. No database migration expected.

## 5. Later (not in this plan)

Tourism statistics, registered businesses, tourist activity, bookings, and delivery and ride performance reports.

## 6. Decisions before Stage 2

| # | Question | Recommendation |
|---|---|---|
| MR-D1 | Tourism Office and TrackTour earnings aren't recorded separately (§1.2-1). | **Build the report now on the current records.** Show the recorded **office and platform share** as one column, labelled "Tourism Office share (TrackTour's period share not yet calculated)". Show TrackTour earnings as "—", with a note that it is a 10% share of each municipality's net earnings per period (§R). When §R Stages 2–3 are approved and built, the report reads the new earnings records and the two columns split. The alternative, building §R Stages 2–3 first, changes money calculations and needs its own approval. |
| MR-D2 | Show business and rider earnings separately, alongside the office share? (your question) | **Yes, all three separately.** The office share is visually distinct, and rider and business earnings are clearly labelled "not office income". |
| MR-D3 | Real `.xlsx` needs `phpoffice/phpspreadsheet` (new Composer dependency, changes `composer.lock`, affects the Railway build). | **Add it** in Stage 4. Leave the business-owner "Excel" export as it is. |
| MR-D4 | Cash-ride office share (fare − driver commission) isn't collected or verified anywhere (§R3). | Show it in the table as **"Owed by driver (not verified)"**, and leave it out of the office earnings total. Count it once §R Stage 2 records the remittance. GCash rides count normally. |
| MR-D5 | Ride municipality for older rides with no rate snapshot. | Use the snapshot's town when there is one; otherwise use the driver's current town, flagged in the export notes. |
| MR-D6 | A town office sends another town's `municipality_id`. | **403 and log it.** Never silently switch to the office's own town. |
| MR-D7 | Reservations have no commission yet. | Include reservations with their gross and paid amounts. Office share is ₱0, with the note "commission not recorded (resort Stage 9)". |

## 7. Approval (2026-12-01) and column formulas

**Approved:** MR-D1 to MR-D7 as recommended, with these additions:
- recorded, calculated, owed and unavailable amounts are kept apart;
- nothing estimated, pending, failed, refunded or uncollected counts as collected office revenue;
- TrackTour earnings show "—";
- one shared source drives the table, summary, Excel and PDF;
- demo records are excluded in the backend;
- existing Reports are kept, and no financial calculation or commission policy changes;
- each amount worked out from historical records rather than a recorded entry shows a warning.

Local development only; no commit, push, deploy or production change.

### 7.1 Rows

Each row is one of the following. The **report date** is the date a row is filtered and shown by, in Philippine time.

| Type | One row per | Municipality | Report date |
|---|---|---|---|
| `food` | food order × restaurant (a group order across restaurants gives one row per restaurant) | that restaurant's town | `completed_at` if completed, `cancelled_at` if cancelled, else `created_at` |
| `fast_delivery` | same as `food`, for orders with `delivery_speed = fast` | same | same |
| `ride` | ride order (`order_type = transport`) | the town in the ride's rate snapshot (`commission_rate_snapshots.municipality_id`). Otherwise the driver's current `users.municipality_id`, flagged **inferred** | same as food |
| `reservation` | booking | resort/hotel town | `completed_at`, else `cancelled_at`, else `created_at` |
| `cashout` | rider earnings cashout (`rider_payouts`) or compensation payout (`rider_compensation_payouts`) | rider's town | `paid_at`, else `requested_at` |
| `refund` | refund (`refunds` with an order) | the order's lead restaurant town, or for a ride the ride's town | `refunded_at`, else `created_at` |
| `adjustment` | ride cancellation fee (`ride_cancellation_penalties`) | town of the rider who received it | `collected_at`, else `cancelled_at` |

The **lead restaurant** is the one in `orders.business_id`. Order-level amounts (delivery fee, Fast fee, system fee, discount, rider earnings) sit on the lead restaurant's row. This follows the owner's decision that the first restaurant's town takes the order-level share (§R6).

### 7.2 Status (one value per row)

| Report status | Orders (food, Fast, ride) | Reservations | Cashouts | Refunds | Cancellation fees |
|---|---|---|---|---|---|
| `completed` | status completed or delivered, and `payment_status = paid` | status completed and `payment_status = paid` | paid | succeeded | collected |
| `unverified` | completed or delivered, but payment not paid | completed, not paid | — | — | — |
| `pending` | anything still in progress | pending or confirmed | pending, under review, approved | requested, pending | owed, under review, disputed |
| `failed` | `payment_status = failed` | — | failed | failed | — |
| `cancelled` | cancelled or rejected | cancelled, rejected, expired, no-show | rejected, cancelled | — | waived, refunded |

**Only `completed` rows count toward the totals.** A completed food row whose order also has a succeeded refund keeps its business and rider amounts. Its recorded office share moves to **needs review** and is not counted as collected, because no record says how much of it was reversed. The refund shows on its own row.

### 7.3 Columns

Every amount comes from a stored record. "Not recorded" (null, shown as "—") is different from ₱0.

| Column | Formula (source records) | Label / warning |
|---|---|---|
| Gross amount | **Food or Fast, single restaurant:** `orders.total`. **Group order:** lead row gets `orders.total − Σ food of the other restaurants`; each other row gets its own food (Σ `order_items.unit_price × (quantity − cancelled_quantity)` for that restaurant). **Ride:** `orders.total`. **Reservation:** `bookings.total_amount`. **Cashout:** `paid_amount`, or `amount` while not paid. **Refund:** `− refunds.amount`. **Cancellation fee:** `received_amount`, or `penalty_amount` while not collected. | — |
| Paid amount (reservations) | `bookings.paid_amount` | — |
| Business earnings | **Food/Fast:** `order_settlements.restaurant_amount` for that order and restaurant (status settled). **Refund:** Σ `restaurant_wallet_transactions.amount` for that refund (negative). Otherwise null. | "Not office income". Null with the note **no settlement recorded**, e.g. a GCash group order whose settlement went to the lead restaurant (known gap), or a reservation (no resort payout record). |
| Rider earnings | **Food/Fast (lead row) and ride:** Σ `rider_earning_entries.amount` for the order with `entry_type` in (`earning_posted`, `tip_posted`, `adjustment`). **Cancellation fee:** the collected amount (100% to the rider, §Q). Otherwise null. | "Not office income" |
| Recorded Tourism Office share | **Food/Fast:** `order_settlements.platform_amount` for that order and restaurant. Cash = 20% of (food + system fee); GCash = the system fee only, which is what the records hold today (§1.2-2). Otherwise ₱0. | "Recorded (settlement record). TrackTour's period share not yet deducted." Excluded and moved to "needs review" when the order has a succeeded refund. |
| Calculated office share | **GCash ride, completed:** `orders.total − deliveries.rider_commission`. No record holds an office share for rides. | ⚠ **Calculated from historical records, not a recorded entry.** Not in the recorded total. |
| Owed by driver (not verified) | **Cash ride, completed:** `orders.total − deliveries.rider_commission` (§R3). | ⚠ **Owed by driver, not verified.** Never in the recorded or collected total. |
| TrackTour earnings | always unavailable | "—", with the note "10% of each municipality's net per period (§R); allocation records not built" |
| Fees | lead food/Fast row: `orders.system_fee`; Fast fee: `orders.rider_tip` when `delivery_speed = fast` | — |
| Deductions | lead food row: `orders.discount` | — |
| Refunds | refund rows only: `− refunds.amount` | — |
| Reservation office share | ₱0 recorded | "Commission not yet implemented (resort Stage 9)" |

### 7.4 Summary figures (same filters as the table)

Every summary total is taken over the filtered rows:

| Summary figure | How it's calculated |
|---|---|
| Total transactions | count of filtered rows |
| Completed transactions | count of `completed` rows |
| Total transaction value | Σ gross of `completed` rows, including the negative refund rows. Cashouts are excluded: they are money paid out, not transaction value. |
| Recorded Tourism Office earnings | Σ recorded office share of `completed` rows, excluding "needs review" |
| Calculated office share | Σ of `completed` rows (warning shown) |
| Owed by driver | Σ of `completed` rows (warning shown) |
| Business earnings | Σ of `completed` rows plus refund rows |
| Rider earnings | Σ of `completed` rows |
| Cashouts paid | Σ gross of `completed` cashout rows |
| TrackTour earnings | "—" |
| Needs review | number of rows needing review |

For Bansud's "All municipalities", the same totals are also given per municipality, and the subtotals add up to the totals.

**Not counted, ever:** pending, failed, cancelled or unverified rows, calculated and owed amounts, and anything from demo towns, users or businesses.

## 8. Build record (2026-12-01, uncommitted)

Stages 2–5 built locally. No database migration; no change to any financial calculation, commission rate or existing report.

| Part | Files |
|---|---|
| Report source (one for screen, summary, Excel, PDF) | `app/Services/Reports/MunicipalityTransactionReport.php`, `TransactionReportFilters.php` |
| Exports | `app/Services/Reports/TransactionReportExporter.php`, `resources/views/exports/transaction-report.blade.php`; `phpoffice/phpspreadsheet` 5.12 added (lock adds it plus 5 small dependencies, nothing else changed) |
| API | `AdminTransactionReportController` (`GET /api/admin/reports/transactions`, `…/export`), `MunicipalTransactionReportController` (`GET /api/municipal/reports/transactions`, `…/export`), shared `Concerns/ServesTransactionReport`; exports throttled 10/min |
| Screen | `frontend/src/features/admin/components/TransactionReport.tsx`, `ReportTabs.tsx`; Overview / Transactions tabs on `AdminReports.tsx` and `MunicipalReports.tsx` (Overview unchanged; its queries pause while the Transactions tab is open) |
| Tests | `tests/Feature/MunicipalityTransactionReportTest.php` (13), `frontend/tests/ui/transaction-report.test.tsx` (7) |

Details settled while building:
- **Rows without a municipality are left out.** A ride cancelled before any driver accepted it has no driver and no rate snapshot, so no town. Such rows carry no money.
- **Payment methods:** a cancellation fee collected `online` is reported as GCash (PayMongo).
- **Refunded orders:** an order whose payment status is `refunded` still counts as completed and paid. Its refund row then cancels it, so the total nets to zero, never below.
- **Row limits:** exports are capped at 10,000 rows (Excel) and 2,000 rows (PDF). Above that, a 422 response says how many rows there are and asks you to narrow the filters. The audit log records only exports that succeed.
- **Export audit:** each export writes `ActivityLog` `reports.transactions.export` (type `financial`). The description is JSON with format, office, filters, municipality, row count and export time.
- **Cross-town request:** writes `reports.transactions.denied` (type `security`), with the town that was asked for, the office and the path.
- **Bottom totals:** in both exports they cover counted rows only. Gross excludes cashouts, the same as the on-screen "Total transaction value". The Excel totals are `SUMIFS` formulas, so they recalculate.

Checks:
- **Dev MySQL, read-only probe:** the report matches the dev records by hand: office ₱1,767.14 (6 settlements), business ₱8,230.76 (= wallet), rider ₱1,027.96. The Excel totals row equals the screen.
- **Browser check (local build, scratch SQLite, no production address in the bundle):** 27/27.
  - Bansud: all towns and one town, filters in the URL and kept on reload, Excel and PDF downloads, no sideways scroll on mobile.
  - Gloria and Bongabong: own town only, 403 when the request is edited to another town or to the Bansud route.
- **Not caused by this work:** the Overview tab's `/api/admin/reports` uses MySQL-only `DATE_FORMAT`, so it fails on SQLite. It works on MySQL.

## 9. Pre-commit review (2026-12-01)

- **Demo Mode dependency:** the report's SQL reads `is_demo` on `users`, `businesses` and `municipalities` (9 conditions in `MunicipalityTransactionReport`). Those columns come from the uncommitted Demo Mode migration `2026_11_30_000006`. Production would run that migration automatically on deploy, because the container start runs `migrate --force`.
  - **Option A:** ship the reports together with Demo Mode Stages 1–2.
  - **Option B (recommended):** apply each demo condition only where its column exists. A table without the column cannot hold a demo record, so the exclusion still holds exactly. Once the migration runs, the conditions switch on by themselves. The demo test fixtures would move into a test that ships with Demo Mode.
- **Old Bansud "Export Report" button:** present since the initial project commit (`e6f074f`). It has no click handler and never did anything. Recommendation: remove it. The Transactions tab has the working Excel and PDF exports.
- **SQLite only:** the Overview endpoints (`/api/admin/reports`, `/summary`) use MySQL's `DATE_FORMAT`, so they fail on SQLite and work on MySQL. This is not a regression and is left as is.

## 10. Option B and button removal (approved and built 2026-12-01)

- **Demo exclusion without the migration:** each of the 9 demo exclusions now runs only where its table has `is_demo`. The check is `MunicipalityTransactionReport::hasDemoColumn()`: one check per table per report, remembered for that report. The Bansud town list uses the same check. A test asserts exactly 3 column checks (users, businesses, municipalities) across four report calls.
- **Demo-record tests moved:** they are in `tests/Feature/MunicipalityTransactionReportDemoTest.php`, which ships with Demo Mode. It extends the main test, so every hand-computed test also runs with demo records present, and it adds the demo-town and demo-office checks.
- **Old Export Report button removed.** The Transactions tab exports are unchanged.

| State | Result |
|---|---|
| Without `is_demo` columns (clean copy: `main` + reports only) | Laravel 1,784 passed (14 report tests); frontend 1,225 passed. One unhandled error, the existing `RestaurantOwnerDashboard.tsx:94` bug: it is on `main`, its fix is uncommitted and not part of this work. |
| With columns and demo records (working tree) | Laravel 1,832 passed (14 + 16 report tests); frontend 1,235 passed, no unhandled errors. |
