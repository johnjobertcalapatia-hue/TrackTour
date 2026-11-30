# Hotels — Phase 0 audit and plan (2026-11-30)

Goal: let hotels sell **room types**, manage **individual physical rooms**, and
take **room-level reservations**, without breaking Resorts. This is an audit
only: nothing below is built. Every phase waits for its own "go".

Constraints carried over: no Stage 6 Tourism Earnings or commission changes;
café migrations stay on hold until live category 3 is confirmed `Restaurant`.

---

## 1. What exists today

**The reservation engine is Resort-only.**
- One gate decides everything: `ResortClassificationService::isResort()`, true
  only when the category name is exactly `Resort`. It is checked in
  `ResortOfferingController`, `ResortAvailabilityController`,
  `ResortPolicyController`, `ResortProfileController`,
  `ResortReservationService::price` (quote and create), `ExploreController` (the
  `resort` block on the detail page) and `BusinessOwnerDashboardController`.
- Frontend: `profileKind()` maps only `resort` to the resort owner pages
  (Cottages & Offerings, Resort Types & Facilities) and to the resort detail
  page with "Reserve your stay".

**What the engine already does well (reusable as is):**
- `resort_offerings` with `category = room`, `booking_mode = overnight`,
  `pricing_basis = per_night`, `inventory_mode = units`,
  `inventory_quantity` = how many. A room type is already expressible.
- `resort_offering_allocations` (offering, date, slot, reserved_quantity,
  UNIQUE): per-night capacity under `lockForUpdate`, locks taken in a fixed
  order, race-checked on MySQL.
- `resort_blocked_dates` (whole business or one offering).
- `bookings` + `booking_items` snapshots (`allocated_quantity`, nights, start/
  end date), `booking_status_logs`, idempotent `client_reference`.
- Status flow: pending → confirmed / rejected; cancel by owner or tourist
  (before check-in); confirmed → completed / no-show from the check-in date.
  Every release happens in the same transaction.
- GCash: 30-minute hold, PayMongo via the existing Booking payment flow,
  expiry job, refunds from the snapshotted cancellation policy, retry ×5 then
  escalate (`ResortReservationService`, Stage 8).
- `ResortCancellationPolicy` per business (free days, penalty %).

**What a hotel gets today:**
- Category `Hotel` exists in the seeder (local id 1; 0 businesses locally).
  **Production has no `Hotel` category** (last read: Resort, Attractions,
  Restaurant), so a hotel there can only register as a Resort.
- A Hotel business appears in **Stays** (accommodation discovery group), but
  its detail page has no offerings and no Reserve button, so it cannot be booked.
- Owner sidebar "Hotel" section: "Room Management" and "Room Categories" link
  to `/business-owner/offerings`, the **food menu** offerings page. "Check-in /
  Check-out" links to the generic bookings list.
- Seeded modules for Hotel (`room_management`, `room_availability`,
  `reservation_management`, `check_in_out`) and staff roles
  ("Reservation & Front Desk Staff" → bookings permissions; "Room Management",
  "Housekeeping", "Digital Promotion" with no hotel-specific permissions).
- Legacy `POST /api/tourist/booking/{business}` creates a dates-only booking
  with no price, availability or locking. Nothing in the frontend calls it.

**What does not exist anywhere:** physical rooms (number, floor, status),
room assignment, a checked-in state, housekeeping status, room moves.

## 2. Gaps for hotels

| Need | Today |
| --- | --- |
| Room types with rates and occupancy | Possible as a resort `room` offering, but only for category Resort |
| Individual rooms (101, 102 …), each in or out of service | Missing: inventory is a number |
| A room is never given to two stays on the same night | Missing: only the type-level count is enforced |
| Assign / move rooms; front desk check-in and check-out | Missing: no `checked_in`; completed = checked out |
| Rooms out of order reduce what can be sold | Partly: block the whole type for dates, not one room |
| Hotel owner pages | Point to the food menu page |
| A live Hotel category | Missing in production |

## 3. Room-level reservations: options

| Option | How it works | Verdict |
| --- | --- | --- |
| **A. Sell the type, assign the room** (recommended) | The tourist books a room type for dates; the type's per-night capacity is the number of rooms in service. The hotel assigns a specific room (at confirmation or at check-in); a per-room, per-night record makes double-assignment impossible at the database. | Standard hotel practice. Reuses the engine unchanged for selling; adds assignment on top. Resorts unaffected. |
| B. Tourist picks the exact room | Each room is shown and booked individually. | Heavier UI; poor fit for identical rooms; still needs A's per-room records. Could be added later as an optional "request room 204" note. |
| C. Each room as its own offering | 101, 102 … each an offering with quantity 1. | No code change, but bad data: rates and photos duplicated per room, no type-level pricing, owner edits ×N. Rejected. |

## 4. Proposed design (Option A, all additive)

**Category gate.** Replace the single `isResort()` check in the engine with
`usesReservationEngine()` = Resort or Hotel (later Homestay, Hotel &
Restaurant Combination if wanted). Resort-only screens (Resort Types &
Facilities) keep `isResort()`. Hotels get `profileKind = 'hotel'` (own owner
nav, detail page reuses the reservation builder).

**Room types.** Hotel offerings are limited to `category = room`,
`overnight`, `per_night`, `units` (plus optional add-ons like extra bed or
breakfast as existing per-booking/per-person offerings). For a hotel,
`inventory_quantity` is **derived** from its rooms in service (not typed in),
so selling capacity always matches real rooms.

**New tables (proposed):**
- `lodging_rooms`: business_id, `resort_offering_id` (room type), number/name,
  floor (optional), `status` (active, out_of_service), `housekeeping_status`
  (clean, dirty, inspected), notes, sort, soft deletes. UNIQUE(business_id,
  number).
- `lodging_room_blocks`: room_id, start/end date, reason, created_by. An
  out-of-order room lowers its type's capacity for those nights; refused while
  that would leave confirmed stays without a room (the owner is shown which).
- `booking_room_nights`: booking_item_id, room_id, `night` date.
  **UNIQUE(room_id, night)** is the backstop against double-assignment; one row
  per night allows a mid-stay room move.

**Capacity per type per night** = active rooms of that type − rooms blocked
that night; the existing allocation row still counts what is sold, under the
same lock. Assignment checks: room belongs to the type, is active, not blocked,
and free every night of the stay (UNIQUE row inserted under lock).

**Status flow (hotel only):** pending → confirmed → **checked_in** →
**checked_out** (= completed), plus no-show. Check-in requires every booked
unit to have a room; early check-out releases the remaining nights (allocation
and room nights) in one transaction; extend stay = a new claim for the extra
nights. Resorts keep today's flow.

**Front desk view:** a per-night room board (rooms × dates: free, booked,
occupied, blocked, dirty) for owners and staff with booking permissions.

## 5. Phases (each: targeted tests, full suites, MySQL verification, docs; review before the next)

| Phase | Scope |
| --- | --- |
| 1 | Category gate (`usesReservationEngine`), Hotel owner nav off the food menu page, hotel room types on the existing offering screens, tourist detail page + reservation builder for Hotel. Hotels can be booked by type (pooled), exactly like a Resort room. Needs decision D1 first. |
| 2 | `lodging_rooms` + room management UI; type capacity derived from active rooms; `lodging_room_blocks` (out of order). |
| 3 | `booking_room_nights`: assign / change room, UNIQUE per room-night, concurrency test (two desks, one room). |
| 4 | Check-in / check-out / early check-out / extend stay; room board; housekeeping status. |
| 5 | Staff permissions for hotel roles (front desk, housekeeping), notifications, full regression and deploy notes. |

## 6. Resorts must not change (regression guard for every phase)

- `isResort()` behaviour and every Resort screen and API stay identical; the
  existing Resort test files (`ResortOfferingTest`, `ResortAvailabilityTest`,
  `ResortReservationTest`, `ResortReservationPaymentTest`, resort UI tests)
  must pass unchanged.
- Resort `inventory_quantity` stays owner-typed; no rooms table is required
  for a Resort.
- Resort status flow (no checked-in step), refunds, GCash hold and policy
  snapshots unchanged.
- New columns/tables only; no rename or type change on existing tables.

## 7. Decisions needed

| # | Question | Recommendation |
| --- | --- | --- |
| D1 | Production has no `Hotel` category. Create one (additive migration, like the café migrations), and should Homestay / Hotel & Restaurant Combination follow? | Create `Hotel` only, by name (never by id); confirm the live `business_categories` list first. Others later. |
| D2 | When is a room assigned? | Owner/front desk assigns any time after confirmation; **required at check-in**. Optional "auto-assign" button. |
| D3 | Can a tourist pick a specific room? | No (Option A). A free-text room request in the notes. |
| D4 | Check-in / check-out times | Per hotel (defaults 14:00 / 12:00), shown before booking; dates stay night-based. |
| D5 | Money | Same as Resorts: pay at the hotel or GCash, same policy and refunds. **No commission** until resort Stage 9 / Stage 6 earnings are authorised. |
| D6 | Rate variations (weekend, season, extra person, children) | Not in Phases 1–5: one nightly rate per type, max guests per room. Plan separately. |
| D7 | Hotel staff | Front desk = bookings + check-in/out + room assignment; housekeeping = room status only. Needs the staff plan's "describe roles" step for hotels. |
| D8 | Existing Resorts selling "room" offerings | Unchanged (pooled). A resort may opt into physical rooms later; not in scope. |

## 8. Risks and notes

- **Production category ids differ from the seeder** (the "category 3" issue):
  every new check must use category names, never ids.
- `isResort()` appears in nine places; Phase 1 must change only the engine
  gates and leave Resort-only screens on `isResort()`.
- `isClosedDay` refuses an overnight check-in on a weekday the business has no
  hours for. With no hours set it counts as open (checked). A hotel that enters
  front-desk hours with a closed day would refuse check-ins that day, so for
  hotels check-in should ignore opening hours (Phase 1).
- `MAX_NIGHTS = 30` and `MAX_ADVANCE_DAYS = 365` apply to hotels too unless
  decided otherwise.
- The unused legacy `POST /tourist/booking/{business}` could create
  unpriced bookings for a hotel that sets `accepts_reservation`; leave it, or
  retire it in a separate task.

---

## 9. Phase 1 checkpoint: bookable by room type (2026-11-30, accepted — deployment not authorized)

Decisions D1–D8 confirmed by the product owner ("GO — Hotels Phase 1"). Not
committed, deployed or migrated anywhere but scratch / test databases.

**Category (D1).** Migration `2026_11_30_000002_add_hotel_business_category`
(additive, idempotent, by name): creates "Hotel" unless a `hotel`/`hotels`
category exists (an archived one is restored; "Hotel & Restaurant Combination"
is not matched); attaches the seeder's Hotel modules only if it has none;
copies the Resort category's active required documents only if it has none;
attaches no staff roles (Phase 5, D7). Never changes another category. On a
production-shaped copy (1 Resort, 2 Attractions, 3 Restaurant) it added
4 Hotel and left 1–3 untouched; a second run changed nothing. **Before
deploying:** confirm the live `business_categories` list
(`SELECT id, name, archived_at FROM business_categories ORDER BY id;`).

**Engine gate.** `ResortClassificationService::isHotel()` / `usesReservationEngine()`
(Resort or Hotel) / `engineKind()`. The gates in `ResortOfferingController`,
`ResortAvailabilityController`, `ResortPolicyController`,
`ResortReservationService::price` and `ExploreController` use
`usesReservationEngine()`; Resort-only screens (`ResortProfileController`, the
resort owner dashboard) keep `isResort()`. Refusal messages for other categories
are unchanged.

**Hotel rules (shared engine, hotel-only branches).**
- Owner offerings: a hotel offering is forced to `room` / `overnight` /
  `per_night` / `units`, not required, bookable on its own, no dependency;
  `max_guests` (1–20) is required; `attributes.bed_configuration` (≤120) and
  `attributes.amenities` (≤200, comma-separated) are display-only.
- `ResortOffering::scopeBookableFor($business)`: for a hotel only those room
  types are shown (detail page, availability calendar) and priced/reserved; a
  stray non-room offering is never sold. Resorts: every published offering, as before.
- `ResortAvailabilityService::isClosedDay()`: always false for a hotel (opening
  hours never close a night or a check-in). Resorts unchanged.
- Price = nightly rate × rooms × nights (check-out day not an occupied night);
  every night claimed under `lockForUpdate`, whole stay refused if one night is
  full — the existing engine, unchanged.
- Holds, GCash, expiry, refunds, cancellation policy, statuses: the Resort flow,
  unchanged (D5). Hotel reservations keep `booking_type = 'resort'` (the engine's
  value); payloads add `business_kind` ('hotel' / 'resort').
- Guest-facing words say "hotel" for hotels: tourist reservation page, the
  owner-cancel notification title, "contact the hotel", the cancellation policy
  summary, payment label, history actor, item "room(s)". Resort wording is unchanged.

**Tourist.** Stays: hotel cards show "N rooms" and the nightly price (never
cottages); Hotel and Resort are separate chips; resort-type filters hide while
browsing hotels. Hotel page (`ResortDetail` with `kind: 'hotel'`): "Rooms" with
room-type cards (photo, name, description, beds, guests, rooms, amenities,
₱/night). Builder (`ReserveBuilder kind="hotel"`): check-in and check-out always
asked, "Choose your room type", "Room request (optional)", "Pay at the hotel".

**Owner.** Sidebar "Hotel": Reservations · Room Types · Deals & Posts (the old
links to the food menu pages and "Check-in / Check-out" are gone). New pages
`/business-owner/hotel/room-types` (+ `/new`, `/:id/edit`): room types only,
publish/unpublish keeps bed and amenities, cancellation policy panel. The owner
reservation pages and Bookings list say "hotel".

**Verification.**
- Laravel: `HotelReservationTest` (10), `HotelCategoryMigrationTest` (4).
  Existing Resort / Stays / Explore suites (87 → 100 with the new ones) pass with
  **no changes to any Resort test file**.
- Frontend: `hotel-phase1.test.tsx` (6), `hotel-stays-card.test.tsx` (1);
  `owner-nav-by-type.test.tsx` hotel case updated (its old expectation was the
  food-menu "Room Management" link that Phase 1 replaces).
- MySQL race (local dev DB, rows removed afterwards): two processes for the last
  room — B waited on the row lock 2.3 s and was refused "fully booked"; with A
  rolling back, B waited 2.4 s and got the room.
- Browser (scratch SQLite, desktop 1440×900 and mobile 390×844): owner creates
  and publishes two room types; tourist sees them, books 3 nights (₱6,000) with a
  room request; the 1-room suite shows "Fully booked" and the server refuses it;
  check-out day free; owner confirms; resort page unchanged.

**Found (shared, pre-existing) — fixed separately after approval (2026-11-30).** Every plain
`throttle:N,M` route shares one counter per user (Laravel keys it by user, not by route,
without a prefix), so other throttled calls in the same minute counted against "reserve"
(10/min). The four tourist reservation routes now have their own keys
(`resort-availability`, `resort-quote`, `resort-reserve`, `resort-cancel`; same limits).
`ReservationRateLimitTest` fails with the old keys and passes with the new ones. Other
plain throttles in the app still share the per-user counter (unchanged).

**Not in Phase 1:** physical rooms, room assignment, check-in/out, room board,
housekeeping, maintenance schedules, hotel staff permissions, check-in/out
times (D4: not needed until check-in/out), weekend/seasonal rates, a hotel owner
dashboard (hotels keep the generic accommodation dashboard), commission.

**Reporting rule (accepted, 2026-11-30).** Hotel and resort stays share
`booking_type = 'resort'` until a booking-type distinction is built. Reports and lists
must tell them apart by the business category: `Booking::reportType()` /
`Booking::reportTypeFor()` give `'hotel'` for a hotel stay. Never count every
`booking_type = 'resort'` row as a resort reservation. Applied to: the owner bookings
report (`bookings_by_type` now `hotel` / `resort`), `BookingResource::type_label`
(owner and staff booking lists, owner calendar page), tourist history, and the municipal
tourist page. Stored data is unchanged. Test: `BookingReportTypeTest`.

---

## 10. Phase 2 checkpoint: physical rooms and maintenance (2026-11-30, accepted — deployment not authorized)

**Schema** — migration `2026_11_30_000003_create_hotel_rooms_tables` (additive; applied only
to scratch / test databases):
- `hotel_rooms`: business_id (FK cascade), resort_offering_id (room type, FK restrict),
  identifier (as written) + identifier_key (trimmed, lower-case) with
  **UNIQUE(business_id, identifier_key)**, floor, status (`active` | `inactive`), details,
  sort_order.
- `hotel_room_maintenance`: hotel_room_id (FK cascade), start_date / end_date (inclusive
  nights; back in service the night after end_date), reason (required), created_by.

**Inventory** (`App\Services\HotelRoomInventory`)
- A hotel room type **with** physical rooms: a night's capacity = its active rooms − the
  distinct active rooms under maintenance that night (overlapping periods of one room count
  once; an inactive room under maintenance is not taken off twice). Its
  `inventory_quantity` is kept equal to its active rooms (the room-type form's number is
  read-only and ignored by the server once it has rooms).
- A room type **without** rooms keeps its Phase 1 typed count (existing reservations and
  bookings keep working until the owner adds rooms).
- Resorts never have rooms: count-based, unchanged (the hotel branch is behind `isHotel`).
- The engine (`ResortAvailabilityService`) reads this capacity in the tourist calendar and,
  for reservations, **after the night's allocation row is locked, with a shared lock on the
  rooms and maintenance**, so a room change committed meanwhile is seen. Check-out day is
  not an occupied night (unchanged).

**No silent overbooking.** Adding the first rooms, deactivating, removing or moving a room,
and adding maintenance run through `HotelRoomInventory::reduce()`: it locks the room types'
future allocation rows (and the gaps between them) first — the rows a reservation locks —
then applies the change and refuses it (rolled back, 422) if any night would have fewer
rooms than are reserved, naming the nights. Ending maintenance and activating only add rooms.
A room type that still has rooms cannot be deleted.

**Owner API** (`HotelRoomController`, Hotel businesses owned by the caller): GET/POST
`…/hotel-rooms` (one or up to 50 at once), PUT/DELETE `…/hotel-rooms/{room}`, POST
`…/hotel-rooms/{room}/maintenance`, DELETE `…/hotel-room-maintenance/{id}`. Room numbers are
unique per hotel (case and spaces ignored; the UNIQUE key is the backstop for a race); a room
belongs to one of **this** hotel's room types (another hotel's, or a non-room offering, is
refused; another hotel's room is not found); maintenance starts today or later, ends on or
after it, at most 365 nights, with a reason. Resorts and other categories are refused.

**Owner UI.** Sidebar "Hotel": Reservations · Room Types · **Rooms** · Deals & Posts.
`/business-owner/hotel/rooms`: add rooms (comma-separated numbers, floor), rooms grouped by
room type with state (Available / Under maintenance / Inactive), edit (number, floor, type,
details), activate / deactivate, maintenance (first night, last night, reason; End), remove;
the server's refusal shown as written. Room Types shows "N of M rooms active".

**Verification**
- `HotelRoomsTest` (12): bulk/single add and counts; unique numbers (case/spaces, bulk
  repeats, other hotel may reuse); ownership and cross-hotel isolation; inactive rooms;
  refusal to deactivate / remove / move / add first rooms / add maintenance when it would
  overbook; Phase 1 count without rooms; maintenance boundaries (inclusive, back the night
  after, check-out day free); overlapping maintenance counted once; validation; resorts
  count-based.
- Frontend: `hotel-rooms.test.tsx` (6).
- MySQL race (throwaway database `tracktour_race_scratch`, dropped afterwards): a
  reservation holding the last room vs an owner deactivating a room — the owner waited 2.3 s
  and was refused ("2 booked … only 1 room would be left"); an owner deactivating (holding)
  vs a reservation — the reservation waited 2.3 s and was refused "fully booked".
- Browser (scratch SQLite, desktop + mobile): first single room refused while 2 were booked;
  3 + 2 rooms added; duplicate refused; deactivate allowed then refused; maintenance allowed
  then refused on a booked night; edit; tourist sees "1 left" on a maintenance night, "2 left"
  the night after, "Fully booked" where both are sold.

**Not in Phase 2:** assigning rooms to reservations (Phase 3), check-in/out and room board
(Phase 4), housekeeping and staff permissions (Phase 5), weekend/seasonal rates.

**Accepted 2026-11-30** with two pre-production concerns, recorded in §11.1 and §11.2.

---

## 11. Before production, and the Phase 3 plan (2026-11-30, plan only — not started)

### 11.1 Database-level hotel ownership (pre-production hardening)

Today the server refuses to link a room to another hotel's room type (tested), but the
database would accept it. Proposed backstop (application checks stay):

- `resort_offerings`: add UNIQUE(`id`, `business_id`). This is an index only, and it is
  trivially unique because `id` is the primary key.
- `hotel_rooms`: composite FK (`resort_offering_id`, `business_id`) → `resort_offerings`
  (`id`, `business_id`), restrict on delete and update. A room can then only point at a
  room type of its own hotel.
- Migration `2026_11_30_000003` has run only on scratch and throwaway databases, so the
  FK can go straight into it instead of a later ALTER (decision P3-D4). SQLite (tests) and
  MySQL both accept a composite FK declared at create time; to be checked on both when built.

### 11.2 Migration sequence (pre-production)

`php artisan migrate:status` on the **dev** database (read-only, 2026-11-30) lists these
as pending, in the order a plain `migrate` would run them:

| Migration | Note |
| --- | --- |
| 2026_11_28_000004 add_cafe_business_category | **On hold** (needs the live check that category 3 is Restaurant) |
| 2026_11_28_000005 move_cafes_from_restaurant_to_cafe | **On hold** (same) |
| 2026_11_28_000006 add_municipality_to_sos_alerts | other stage |
| 2026_11_29_000001 create_ride_chat_tables | other stage |
| 2026_11_30_000001 add_municipality_to_system_notices | other stage |
| 2026_11_30_000002 add_hotel_business_category | Hotels Phase 1 |
| 2026_11_30_000003 create_hotel_rooms_tables | Hotels Phase 2 |

Rules for any Hotels deploy:
1. **Do not run a plain `php artisan migrate`** while the café migrations are on hold. It
   would run them before the Hotels ones. Either clear the café check first, or run each
   approved migration explicitly with `--path`, decided at deploy time.
2. **Deploy the Hotels code, `000002` and `000003` together.** `000003` has no schema
   dependency on `000002`. But once a Hotel category exists, the hotel code paths query
   `hotel_rooms` (room-type list, availability). With `000002` and no `000003`, a Hotel
   business would hit a missing-table error. Phase 3's migration will add a further
   dependency, because it has an FK to `hotel_rooms`.
3. Before deploying, run these read-only: production `migrate:status` and the live
   `business_categories` list. Review the SQL with `migrate --pretend`, and take a backup.
   Production's status is unknown; only dev was checked.

### 11.3 Phase 3: assign physical rooms to reservations (plan)

**Goal.** A confirmed hotel reservation gets real rooms. The tourist still books a
**room type** and never picks a room number (D3). Selling capacity stays per type, exactly
as in Phase 2; assigning rooms never changes availability.

**Schema (additive, new migration):** `booking_room_nights`
- Columns: `booking_id` (FK), `booking_item_id` (FK), `hotel_room_id` (FK **restrict**, so
  history is kept), `night` (date), `assigned_by`, timestamps.
- One row per room per occupied night. The check-out day is not a night. An item with 2
  units has 2 rows per night, in 2 different rooms.
- **UNIQUE(`hotel_room_id`, `night`)** is the backstop against double-assignment. A
  collision maps to 422, never a 500.

**Assignment rules (server-enforced)**
- **When:** only on a **confirmed** hotel reservation whose stay has not ended (D2). Not
  pending, cancelled, rejected, expired, no-show or completed.
- **Which room:** a room qualifies if it belongs to **this** hotel and to the item's room
  type, and is **active**. It must have **no maintenance on any** of the nights and **no
  other reservation on any** of the nights. One guest checking out on the day the next
  checks in is not an overlap.
- **Multi-unit items:** each unit gets a different room.
- **Change of room:** one transaction. Lock the reservation, then lock the old and new
  room rows in id order. Validate the new room for every night being moved, then delete
  the old nights and insert the new ones. If validation fails, nothing changes. After
  check-in, past nights stay as history and only remaining nights move.
- **Unassign:** allowed before check-in.
- **Release:** cancel, reject, no-show and expiry delete the reservation's room nights in
  the **same transaction** as the status change. Resorts have no rows, so for them this
  does nothing. Completed stays keep their rows as history.
- **Room changes now respect assignments** (extends Phase 2): deactivating, removing or
  moving a room to another type is refused while it has a future assignment, and so is
  maintenance on an assigned night. The refusal names the reservation and dates
  ("Room 101 is assigned to TT-… on Dec 5–7. Move that guest first."). A room with any
  past assignment cannot be removed, only deactivated.
- **No single room free:** with type-level counts, every night can have a free room while
  no one room is free for the whole stay. The server then says so and lists which
  reservation blocks each candidate room. The owner can move that guest first (decision
  P3-D1).
- **Check-in:** Phase 4 refuses check-in until every unit has a room for every night. In
  Phase 3, unassigned confirmed stays are shown as "Needs a room".

**Concurrency and lock order** (avoids deadlocks):

| Action | Locks, in order |
| --- | --- |
| Assign / change | reservation → rooms (by id) → room-night insert |
| Phase 2 room changes | allocations → room → its room nights |
| Reservation creation | allocations → shared read of rooms |
| Status changes | reservation → allocations → delete room nights |

The room row is always the last lock taken, so no cycle forms.

**API (owner):**
- `GET …/reservations/{booking}/room-options`: candidate rooms per item, each either free
  or with the reason it isn't.
- `PUT …/reservations/{booking}/rooms`: assign or change.
- `DELETE …/reservations/{booking}/rooms/{item}`: unassign.
- Optional **Auto-assign** (P3-D2): picks free rooms by sort order. It runs only when the
  owner presses it, never automatically.

**Owner UI:**
- Reservation detail gets a Rooms panel per room type booked, with a picker that shows
  only valid rooms.
- The reservations list shows a "Room 101" or "Needs a room" badge.
- The Rooms page shows each room's upcoming assigned stays.

**Tests:**
- **Assign:** the happy path, plus refusals for:
  - the wrong room type, another hotel's room, an inactive room, a maintenance night
  - an overlap (with the check-out/check-in boundary allowed)
  - a pending reservation
- **Multi-unit:** each unit gets a distinct room.
- **Change of room:** refused leaves the old assignment intact; accepted moves all nights;
  mid-stay moves only the remaining nights.
- **Release and history:** cancel, reject, no-show and expiry release the nights;
  completed keeps them.
- **Phase 2 room changes:** refused while the room is assigned.
- **Resort regression:** transitions unchanged and no rows created; Resort and Hotel
  Phase 1–2 tests run unchanged.
- **MySQL races:** two owners assign the same room to two overlapping reservations (one
  wins, one gets 422), and an assignment races a room deactivation.
- **Browser:** desktop and mobile.

**Not in Phase 3:** check-in/out and the room board (Phase 4), housekeeping and staff
permissions (Phase 5), and seasonal rates.

### 11.4 Decisions needed before Phase 3

| # | Question | Recommendation |
| --- | --- | --- |
| P3-D1 | No single room is free for the whole stay | Refuse, and show which reservation to move. Allow split stays (a room change on a given night) only later, if hotels ask. |
| P3-D2 | Auto-assign button | Yes, owner-triggered only. |
| P3-D3 | Assign while pending? | No, confirmed only (as D2). |
| P3-D4 | DB ownership FK (§11.1) | Put it into the unapplied `000003` now, rather than a separate ALTER later. |
| P3-D5 | Does the tourist see the room number? | Not in Phase 3; show it at check-in (Phase 4). A room number reveals where a guest sleeps. |
