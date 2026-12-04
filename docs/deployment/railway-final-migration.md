# Final Railway → Hostinger data migration

Status 2026-12-04 15:00Z: tracktour.tech has been public on Hostinger since 14:13Z. Its database is
the 2026-12-02 Railway copy plus pre-launch QA rows. Railway is still live and is still the
system of record for anything users did there after 12-02. Online payment is off on Hostinger.

## Rules

- Nothing on either side is deleted. Railway is stopped, not removed, until acceptance is signed off.
- Hostinger rows created by real users are never discarded. They are merged onto the Railway data.
- No restore into `tracktour` without: a verified pre-restore dump, a VPS snapshot, a rehearsal restore
  of the same Railway dump into `tracktour_restoretest`, and an empty or fully planned merge list.
- Payment and refund state is copied exactly. No row is marked paid, refunded or cancelled by the migration.

## Tools (all in /srv/tracktour-prod, root-only output in backups/ and reports/)

| Tool | Purpose |
|---|---|
| `backup-daily.sh` | Dumps the Hostinger DB and uploads (SHA256SUMS; never deletes). Also the daily timer. |
| `import-railway-env.sh` | Owner pastes `MYSQL_PUBLIC_URL` (`*.proxy.rlwy.net`); rejects `*.railway.internal`. |
| `railway-final-dump.sh` | Consistent Railway dump plus `.sha256` and `.counts` (tables, triggers, migrations, statuses). |
| `diff-since-baseline.sh <dump>` | Loads a dump into the scratch DB `tt_diff_base`, then compares it with live `tracktour` row by row (primary key and SHA-256 of the whole row). Reports new / deleted / changed per table, with keys. |
| `final-restore.sh <dump> [db]` | Checksum check, pre-restore dump, import, count comparison. The live target needs `TT_LIVE=yes`; services are stopped around the restore. |
| `post-restore.sh` | Rewrites Railway asset URLs to tracktour.tech. Never touches payments. |
| `sync-railway-uploads.sh railway` | Fetches referenced public files missing on Hostinger. Never overwrites. |

## Evidence so far

- Post-launch inventory (live compared with the 14:10Z pre-launch backup, all 165 tables): **0 new rows** in any
  business table, and 0 deleted. Changed rows are exactly the pre-launch QA neutralisation (orders 30–32,
  delivery 24, group checkouts 1–2, booking 1, users 33–34). The rest is `cache` / `cache_locks` churn.
- The Hostinger-only rows since the 12-02 restore are all QA or system-generated: users 33–34, orders 30–32,
  group checkouts 1–2, booking 1, rider_training_schedules (generated), system_incidents,
  transaction_*, personal_access_tokens, sms_messages 1. All are disposable, and all are kept in the backups.
- Legacy PayMongo data: all 7 PayMongo checkouts are **test mode** (`livemode=false`). No live-money payment
  exists, and there are no webhook events. Two orders need care and stay exactly as they are:
  - **TT-26852 (order 18)**: GCash test payment 8 is `paid` (2026-11-25). Order is `waiting_restaurant`, delivery 19 is
    `waiting` with no rider. An older abandoned checkout, payment 2, is still `pending`. No refund rows. The scheduler
    does not touch it (no `accepted_at` / `assigned_at`). It will stay paid and waiting until the restaurant acts.
  - **TT-06785 (order 20)**: cancelled by the system (delivery timeout, 2026-11-10). Payment 5 is `paid` (test). Refund 1 is
    `failed` (`attempt_failed`, no provider refund id). The order refund status is `failed`. **Not refunded.**
  Because both were test-mode payments, no customer money is owed. Their status is preserved and must not be
  "fixed" by the migration. If the office wants them closed, that is a separate, logged admin action.

## Procedure

1. **Owner input**: `sudo bash /srv/tracktour-prod/import-railway-env.sh`, pasting only `MYSQL_PUBLIC_URL`
   (Railway → MySQL → Connect → Public network; enable TCP Proxy if it is missing).
2. **Rehearsal dump R1** (Railway still live): `sudo railway-final-dump.sh`. Restore R1 into `tracktour_restoretest`
   and require MATCH on tables, triggers and migrations.
3. **Compare**: `sudo diff-since-baseline.sh backups/railway-final-<ts>.sql`.
   - `new` = rows only on Hostinger. The restore would **lose** them.
   - `changed` = same key, different content. The restore would **overwrite** them with Railway's version.
   - `deleted` = rows only on Railway, which the restore brings in.
   Classify every `new` or `changed` row: QA or system-generated (disposable, kept in backups) or user-created (must merge).
4. **Uploads**: `sudo sync-railway-uploads.sh railway`. Re-run the local check. Hostinger-only files are never touched,
   because the DB restore does not touch the uploads volume.
5. **Freeze**: VPS snapshot (Hostinger API) and `backup-daily.sh` (H-final). Put the app in maintenance
   (`php artisan down`, which returns 503 for API writes). The owner stops the Railway app service (do not delete it).
6. **Final dump R2** and diff again. With both sides frozen, this list is final.
7. **Restore**: `TT_LIVE=yes final-restore.sh R2 tracktour`, then `post-restore.sh`.
8. **Merge** (only if step 6 found user-created Hostinger rows). Export them from the H-final dump with every child
   row (order → items, delivery, payment, refunds, ledger, reviews, chat). Give them new ids above Railway's
   maximum id. Insert them in one transaction, through the app's models where a row feeds the integrity chain.
   Then run `integrity:checkpoint`. User accounts that collide on e-mail or mobile number are reported, not
   auto-merged.
9. **Verify** before ending maintenance:
   - counts = R2 counts + merged rows;
   - no orphan foreign keys;
   - `php artisan integrity:verify --hours=48`;
   - `migrate:status` shows no pending migrations;
   - orders 18 and 20 and payments 2, 5 and 8 are unchanged;
   - `PAYMENTS_ONLINE_ENABLED=false` still in effect;
   - every referenced upload exists;
   - smoke-test login, browse, cash food order, cash ride and hotel pay-at-arrival with throwaway accounts, then neutralise them.
10. `php artisan up`. Keep Railway stopped but intact for 7 days, then the owner decides.

## Rollback

Any failure in steps 7–9 means restoring the H-final dump with `final-restore.sh` (the script also takes its own
pre-restore dump). If MySQL itself is damaged, restore the VPS snapshot. Railway can be started again unchanged.
