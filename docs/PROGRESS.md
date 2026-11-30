# Project Progress — Tourism Management Portal

## Mandatory tourist Gmail verification (2026-11-28)

- Tourist registration accepts Gmail addresses only, retains the account with
  `email_verified_at = NULL`, sends a signed verification link, and does not
  create an authenticated session or Sanctum token. Verification links expire
  after 60 minutes; resend is rate-limited to once per 60 seconds. Delivery
  failures leave the account unverified and return a controlled error.
- API and web login block unverified tourists before issuing credentials;
  existing bearer tokens for those accounts are also blocked, while logout
  remains available to clear legacy tokens. Changing a tourist's email requires
  Gmail and restarts verification. Other account types retain their existing
  authentication and OTP behavior.
- Reused the existing `users.email_verified_at` column; no migration or schema
  change was required. The account is never deleted because verification fails,
  expires, or email delivery fails.
- Added tokenless frontend registration/verification states and tests for
  successful, invalid, expired, resend, and delivery-failure cases. The Nginx
  frontend config disables caching of `index.html` and returns 404 for missing
  asset chunks to prevent stale HTML from referencing removed bundles.
- **Regression:** Laravel `1,583 tests / 10,861 assertions / 0 failures /
  2 skipped`; frontend `1,121 tests passed across 161 files`; production build
  succeeded. The two skips are the existing SQLite-only Haversine and dashboard
  query tests. No database verification was necessary because the schema was
  unchanged.
- **Deployment follow-up:** Nginx syntax validation could not run because the
  Docker CLI could not connect to the Docker Desktop Linux engine. Validate the
  config in the deployment environment and redeploy frontend assets. Configure
  public `APP_URL`/`FRONTEND_URL` and a working mail sender for verification
  links; production credentials and sender-domain verification remain
  deployment responsibilities.

## Guest directions map and protected tourist map (2026-11-27)

- The `/tourist/explore/map` route remains inside the existing tourist-only
  `ProtectedRoute`, so the tourist portal map requires a tourist account.
- Landing-place `Get Directions` now uses a separate public `/explore/map` route
  with the same map component and `?directions={id}` target. Guests can see the map
  and route without being sent to login. Public place details, restaurant pages and
  Explore browsing remain public.
- On the map, the mobile place/detail sheet now has 12px side and bottom insets,
  the desktop sheet has 16px margins on all sides, route information has desktop
  top/right margins and 16px mobile side/top insets, and floating map controls are
  inset 20px from the sides so they no longer sit flush against the screen edge.
- Frontend tests cover the public landing URL and map target, and the protected
  tourist map. Full frontend regression: `1115 passed` across `160` files. After
  the side-inset adjustment, the affected map/place tests passed (`31 passed`) and
  the production build succeeded.

## Registration, email verification and PayMongo server-error fixes (2026-11-27)

- **Registration `422`:** normalized `email` by trimming and lowercasing it during
  `RegisterRequest` validation. Mixed-case or whitespace-padded Gmail addresses no
  longer fail the lowercase/unique checks after a browser submits them.
- **Email verification `500`:** `EmailVerificationOtpService` now removes the newly
  cached OTP and resend cooldown when mail delivery throws. The API returns a
  controlled `503` instead of a generic server error. Rider OTP delivery already
  used this same delivery-exception pattern.
- **Password reset:** reset links now use the configured `FRONTEND_URL` instead of
  a hardcoded `http://localhost:3000` URL. Mail failure removes the reset token and
  returns a controlled `503`.
- **PayMongo callbacks:** checkout success/cancel URLs now prefer the verified
  frontend origin, then configured public `FRONTEND_URL`/`APP_URL`; localhost and
  private hosts are not used as public callbacks. Local payment persistence after a
  provider checkout is wrapped and logged without inventing a successful payment.
- **Tests:** added registration normalization, SMTP verification-failure cleanup,
  and public frontend callback resolver coverage.
- **Regression:** Laravel `1572 passed / 10814 assertions / 0 failures / 2 skipped`
  (the focused registration/email/payment suite: `56 passed / 164 assertions`,
  `0 failures`).
- **Railway deployment check still required:** set `MAIL_MAILER=resend` with a valid
  `RESEND_API_KEY`, a verified `MAIL_FROM_ADDRESS`, public `APP_URL` and
  `FRONTEND_URL`, and matching PayMongo live/test keys plus `PAYMONGO_WEBHOOK_SECRET`.
  Redeploy and smoke-test registration, email OTP and an online checkout; code cannot
  replace invalid provider credentials or an unverified sender domain.

## Test reconciliation: municipal cashout routes (2026-11-25)

`MunicipalCashoutTest` expected HTTP 405 when a town office used the Bansud-only
`/api/municipal/payouts/{id}/mark-paid` and `mark-failed` actions. Those routes are
deliberately **not registered** under `/municipal` (Municipal Office plan, decision
D2: towns review/approve, Bansud alone pays), so Laravel correctly answers 404.
The assertions now use `assertNotFound()`; no production route or guard was changed.

## Restaurant pickup: phone GPS up to ±200 m (2026-11-24)

A rider stood at the restaurant for days and Confirm Pick Up never appeared. The server confirms a pickup only from a SAVED location (≤ 2 minutes old), and it saves a location only at ±50 m or better. The rider's phone/browser always reported worse than ±50 m, so nothing was saved, and the restaurant row only said "turn on your location".

- **Owner decision:** restaurant arrival and Confirm Pick Up use the food drop-off rule of 2026-11-12. When the saved location can't place the rider, the phone's own location sent with the action counts if it is ≤ 30 s old, ±200 m or better, inside the 50 m pickup radius and plausible (no teleport).
- **Review flag:** a pickup confirmed with worse than ±50 m precision is logged for the Tourism Office as `escalation.pickup_low_precision_gps`.
- **Server:** `PickupSequenceService::assertAtRestaurantByPhone` reuses `DropoffLocationProof` with the restaurant's point and radius. Payment, readiness and route order are checked as before.
- **App:** `withPhoneFixAtStop` applies the same rule to the current stop, so the button, the "Confirm pickup" message and the conditions appear when the server will agree. The conditions show "Location checked from your phone (±X m)". When GPS is too imprecise, the row says so with the phone's precision instead of "turn on your location".
- **Tests:** `PickupSequenceFlowTest` (+2) and `rider-trip-status.test.tsx` (+2).

## Deals & Posts: Facebook-style feed, comments, follows and post analytics (2026-11-24)

Follow-up to Promotions Part B. Owner decisions: comments are **on** (the business moderates them), and **Follow** is its own feature, separate from favorites.

**Owner (Deals & Posts, formerly Promotions; same for Menu & Promotions staff)**
- The page header has Create Post and Create Sale buttons. There are two tabs: Posts, and Sales (badges now sit below the sales).
- Posts are shown as large feed cards, as tourists see them, with filters for All / Published / Drafts / Hidden.
- Each card has a ⋯ menu: Edit post, Hide / Unhide / Publish now, View insights, Delete post. It also shows the recorded likes, comments, shares, saves and views.
- Right column: the running sale, the 3 most-viewed posts, and the follower count.
- Posts can be saved as **drafts**. A draft is never shown to tourists and can be published later. A published post can be hidden but not turned back into a draft.
- **Insights** page: views, unique viewers, likes, comments (and how many are hidden), saves, shares, followers, a 14-day views chart, and comment moderation (hide, show, delete).

**Tourist**
- `/tourist/posts`: a feed with All / Following / Saved tabs. Following and Saved need a tourist login.
- The tourist home shows the 2 newest posts with "View all".
- Cards are laid out like Facebook posts:
  - business logo, name, Follow button, date, Public globe;
  - caption with See more;
  - photos or video at full width, never cropped (portrait video sits centred with black sides);
  - the recorded counts, then Like, Comment (opens comments under the post), Save and Share.
- **Media viewer** `/tourist/posts/:id` (also the link that sharing copies):
  - top: back, business, date and a ⋯ menu (copy link, view business);
  - the photo or video at full size, with arrows and swipe between photos;
  - right side: Heart, Comment, Save, Share, in that order, with counts;
  - bottom: business, full caption, views, the linked sale and Shop the deal;
  - the comments panel opens beside the media on desktop, and as a bottom sheet on phones.

**Counting rules** (`App\Services\PostEngagement`; every counter is recomputed from its own table)
- **View:** the page reports one when a post is at least half on screen for one second, or opened in the viewer. The server counts it only for tourists and guests (never the business, staff or admins), and at most **once per viewer per post every 30 minutes**. A viewer is the tourist, or for a guest a salted hash of IP address + browser; raw IPs are not stored. Unique viewers = distinct viewers.
- **Share:** once per viewer per post per 24 hours.
- **Likes, saves, follows:** one per tourist (unique indexes).
- **Comments:** count only those not hidden. Tourists delete their own comments; author emails are never shown.

**Business comments (later the same day).**
- The owner and Menu & Promotions staff can comment on their own posts, from the post card (Comment) or the insights page.
- Tourists see the comment as the business, with its name, logo and an "Author" badge. `user_id` still records who wrote it.
- Migration `2026_11_27_000004_add_business_author_to_post_comments`.

**Explore = Deals & Posts (later the same day).** Tourist Explore opens on Deals & Posts. Tabs at the top, also floating on the map, switch between Deals & Posts, Businesses (the earlier business cards, ?view=businesses) and Map; the category carries between Businesses and Map. /tourist/posts now redirects to Explore.

**Fix: HTTP 500 on Save or Like.**
- Simultaneous actions on one post (Save, Like, a comment, a view report) could deadlock in MySQL (error 1213).
- Every change now goes through `PostEngagement::locked()`, which takes the post row's write lock first and retries on deadlock.
- Checked against the local MySQL with 40 simultaneous requests: no 500s and no deadlocks.

**Migration:** `2026_11_27_000003_add_social_features_to_business_posts`. It adds the counters on `business_posts` and the views, comments, saves, shares and followers tables, with short index names because of MySQL's 64-character limit.

**Tests:** `BusinessPostsSocialTest` (5) and `tests/ui/promotions-posts.test.tsx` (rewritten, 11).

## Promotions: posts and dish sales (2026-11-24)

The owner's Promotions page now has three tabs: **Posts**, **Sales** and **Badges** (the earlier label-only promotions, unchanged). The owner and Menu & Promotions staff (`promotions.manage`) can use it; the server checks this.

**Part A: dish sales.** A sale takes % off (below 100%) or ₱ off from chosen dishes for a period of Manila days. Tourists pay the sale price at checkout and the business pays for the discount.
- Tourists see the sale price, the menu price struck through and a "25% off" chip on the Food page, restaurant and business pages, the dish page and the cart. The cart refreshes its prices, says what changed, and sends the price it showed; a checkout with a stale price is refused.
- Endpoints `/{business-owner|staff}/dish-sales`: list, dishes, show, create, update, end, archive.
- Full transaction write-up: `docs/secure-transaction-audit.md` §S.

**Part B: posts.** A caption with up to 10 photos (JPG, PNG or WebP, 10 MB each) or one video (MP4, MOV or WebM, up to 100 MB), optionally linked to a sale. A post can be published or hidden, edited and deleted (deleting removes its files).
- Only approved businesses publish. Tourists see published posts of approved businesses in a **Deals & Posts** section on the tourist home, a **Posts** tab on the restaurant page and a Posts section on other business pages.
- Tourists can like a post once; the count is recomputed from the likes table.
- A linked running sale shows its dishes at their sale price with a "Shop the deal" button.
- Endpoints: `/{business-owner|staff}/posts`, plus `GET /tourist/posts` and `POST|DELETE /tourist/posts/{id}/like`.

**Migrations:** `2026_11_27_000001_add_item_sales_to_promotions` and `2026_11_27_000002_create_business_posts_tables`.

**Configuration:** `docker/uploads.ini` now allows `upload_max_filesize = 105M`, `post_max_size = 120M` and `max_input_time = 300`. Local XAMPP needs the same values in `C:\xampp\php\php.ini`, then an Apache restart.

**Tests:** `DishSalesTest` (8), `BusinessPostsTest` (6), `tests/ui/promotions-sales.test.tsx` (5) and `tests/ui/promotions-posts.test.tsx` (6).

## Reports & Analytics redesign (2026-11-23)

The business owner Reports page was rebuilt to match the TrackTour mockup, using real figures only. It is now served by one new endpoint, `GET /business-owner/reports/overview?from=&to=` (also available to finance staff at `/staff/…`), built in `App\Services\OwnerReportOverview`.

- **Header:** a date-range dropdown (Last 7 / 30 / 90 Days, This Month, Last Month, This Year, Custom range) and an Export menu with the sales and orders reports. Business and Business Type filters sit below it. The old weekly / monthly / yearly Period select is replaced by these presets.
- **Summary tiles:** Total Orders, Total Revenue and Total Earnings, each showing the % change against the previous period of the same length and a sparkline (hidden when flat). The fourth tile is Average Rating (restaurant and dish reviews, rejected ones excluded).
- **Sales Overview:** a line chart of Orders, Revenue or Earnings, this period vs the previous one. It shows daily points for ranges up to 92 days and weekly points beyond.
- **Top Selling Items:** the top 5 dishes by quantity, with photo, revenue and a bar.
- **Orders by Status:** a donut in 4 groups (Completed, In progress, Pending, Cancelled) using a validated colour-blind-safe palette, with each slice labelled.
- **Revenue Breakdown:** revenue per week (per 30 days for long ranges), this period vs the previous one.
- **Recent Activity:** the latest owner notifications. Owners only.
- **Bookings:** a summary card appears only when there are bookings in the range.
- **How money is counted:** per restaurant, from its own order items in completed orders, on Philippine calendar days. In a group checkout each restaurant counts only its own dishes. Delivery fees and cancelled dishes are excluded. **Earnings = sales − expenses recorded for the same days.** No per-restaurant platform fee is stored yet, so none is subtracted.
- **Layout fix:** cards were overlapping at laptop widths. Grid cards now shrink (`min-w-0`, `overflow-hidden`), and each chart sits in a fixed-height, absolutely positioned box, so charts always take their card's current width. The four tiles and the three-card row only go side by side from 1280px; Orders by Status stacks when narrow. Checked at 1240, 1300, 1366 and 1440px with the portal sidebar.

**Tests:** new `OwnerReportOverviewTest` (3). `owner-reports-filters.test.tsx` was rewritten (3) for the new range presets, a documented reconciliation since the Period select is gone. Laravel 1449 passed, 2 skipped; frontend 976 passed; production build clean.

## Notifications module: detail pages, customer messages, reviews, maintenance notices (2026-11-23)

Business owner Notifications now has tabs: **All · Orders & Bookings · Messages & Concerns · Reviews & Ratings · System**. Each tab shows an unread count, and filtering and paging happen on the server.

- **Detail page** (`/business-owner/notifications/:id`): clicking a card opens it and marks it read. The page shows the full message and the record it is about: an order (only this restaurant's items in a group order), a booking, a conversation, a review or a maintenance notice, with a link to open it. Linked records are re-checked against the owner's businesses each time the page loads. Older notifications have no link, so they show the title and message only. Each notification's category comes from its type (`App\Support\NotificationCategory`), so old rows are sorted into tabs too.
- **Chat per order:** a tourist messages a restaurant from Order details ("Message the restaurant"; in a group order, one button per restaurant, each with its own thread). The tourist's Messages page lists their conversations. The owner reads and replies under Messages & Concerns (`/business-owner/notifications/messages/:roomId`). Only the order's tourist and that restaurant's current owner can see a conversation; anyone else gets a 404. Messages are plain text up to 2,000 characters, rate-limited, and limited to food orders. Each side is notified of new messages, and repeats fold into one unread notification per conversation. Reading a conversation clears that notification. Built on the existing `chat_rooms` tables. The unrouted `ChatController` and the placeholder `/tourist/messages` endpoints are left unchanged.
- **Reviews & Ratings:** new restaurant and dish reviews notify the owner, and several reviews on one order fold into one notification. The tab shows the average rating, the count per star (clicking a star row filters) and a paged list of restaurant and dish reviews across the owner's businesses, filterable by business and type. Rejected reviews are excluded. **Known gap:** nothing in the app approves restaurant reviews (they stay "pending"), so pending reviews are shown to the owner too.
- **System maintenance notices:** the admin (Bansud Tourism Office) adds them under Admin → System Notices: title, message, audience (business owners and their staff, riders, tourists or everyone) and start/end in Philippine time. Sending asks for confirmation first. Each recipient gets a System notification, and the owner portal shows a banner until the window ends. A notice can be cancelled, which removes its banner.
- Existing order, booking, delivery and business-approval notifications now record the order, booking or business they are about (`notifications.data`).

**Database:** migrations `2026_11_26_000001` (notifications.data), `000002` (chat_rooms.order_id, unique per order and restaurant), `000003` (system_notices), all run locally.

**Tests:** new `NotificationsModuleTest` (10) and `owner-notifications.test.tsx` (8). `admin-navigation.test.tsx` was updated for the new System Notices sidebar entry. Laravel 1446 passed, 2 skipped; frontend 974 passed; production build clean.

## Staff Management — restaurant staff roles (2026-11-23)

Plan and record: `docs/staff-management-plan.md` §5. Restaurants, cafés and food hubs only; resorts, attractions and transport keep their roles.

- **Order & Pickup Staff:** orders, ready, rider's cash confirmation and the new **Handed to rider** record (staff, time, restaurant, rider). The rider still confirms pickup; the pickup flow is unchanged.
- **Finance Staff:** sales, earnings, reports, COD settlements; add and edit expenses. Deleting expenses, payouts and bank details stay owner-only.
- **Menu & Promotions Staff:** the owner's menu manager (photos, availability), categories and promotions.
- One employee can hold several roles. All data is limited to the staff member's restaurant; staff routes reuse the owner's controllers.
- Fixed along the way (the roles reuse them): owner promotion creation and editing were broken.

**Database:** migrations `2026_11_25_000005…000007`, verified locally.

**Tests:** new `RestaurantStaffRolesTest` (12) and `restaurant-staff-roles.test.tsx` (8). Frontend 957 passed; production build clean.

## Staff Management — Stage 1: staff accounts and security fixes (2026-11-23)

Plan, decisions and full record: `docs/staff-management-plan.md`. Stages 2–4 are on hold.

**Security gaps fixed**
- **Suspended staff kept access:** login now refuses pending, suspended, deactivated and removed staff, every staff route needs an active staff record, and suspend/deactivate/remove delete all the staff member's tokens.
- **Permissions never enforced:** every staff route now needs a permission (`staff_role_permissions`, catalogue in `App\Support\StaffPermissions`). Existing roles are mapped by migration.
- **Unsafe staff order endpoint:** removed. Staff use the owner's canonical actions (rider-acceptance gate, accepted-order policy, unpaid checks), limited to their own restaurant's items. In a group checkout, staff see and update only their items.
- **Owner-set passwords:** replaced by invitation-based activation (SHA-256 hashed token, single use, 72 hours). The plain-text password reset is gone; owners send a reset link instead.

**Also:** owner Staff Management page (Overview, All Staff, Invitations), staff profile with actions and activity history, public activation page, permission-based staff menu, and `staff_activity_logs` from the start. Fixed the staff menu API (failed on every call) and the staff orders page (never showed orders).

**Database:** 4 additive migrations `2026_11_25_000001…000004`, verified on local MySQL (`SHOW CREATE TABLE`, live 1062/1452 probes).

**Tests:** Laravel 1,413 passed, 2 skipped (pre-existing), 0 failures, 9,446 assertions; new `StaffManagementStage1Test` (23); `StaffApiTest` and `RiderAcceptanceGateTest` reconciled. Frontend 949 passed; new `staff-management.test.tsx` (10). Production build clean.

**Deferred:** owner-side group-checkout gaps (owner whole-order actions and item checks), listed in the plan doc §4.

## Ride Hailing — Stage D2: compensation paid inside the rider's payout; earnings statement (2026-11-18)

The rules are in `docs/secure-transaction-audit.md` §P.10.

**How a rider is paid now**
- **One cashout request** includes the rider's online earnings (existing rules, unchanged) and any payable **cancellation compensation**. A rider with only compensation can request it on its own, with no minimum.
- **One office action** approves or pays both parts together. If either part is refused, neither changes.
- **One GCash transfer:** staff enter the total sent (earnings + compensation). The two-person rule applies to that total.
- **Reject, failed or cancel** returns the compensation to the rider's balance, so it can be requested again.
- **Never paid twice:** a compensation can only be in one live payout, and repeated clicks change nothing.
- **Waived or refunded during a payout:** the compensation is voided and payment is blocked.

**Earnings statement** (rider and office): ride earnings, delivery earnings, cancellation compensation, adjustments, cash kept, total payable now, previously paid, remaining balance, and each compensation with its cancelled booking.

**Not changed:** the existing payout service, cashout validator, earnings verifier and earnings ledger (no diff), the earnings formula, the COD cash fund, food settlement and group orders.

**Next:** D3, the rider and office screens.

**Tests:** Laravel `PayoutStatementTest` (10).

## Ride Hailing — Stage D1: the original rider's cancellation compensation (core) (2026-11-18)

The design and rules are in `docs/secure-transaction-audit.md` §P and §P.9.

**What D1 does**
- **Owner:** the ₱50 compensation belongs to the rider who **accepted** the cancelled booking. A rider who later collects the cash only hands it in.
- **Created once**, when the full fee is **received**:
  - online: as soon as PayMongo confirms;
  - cash: only after Tourism Office staff record a **numbered receipt** for the rider's remittance, one line per fee. Partial amounts are allocated per fee; a fee counts only when fully received.
- **Advance** (optional): with a reason and reference, recorded as an advance. When the tourist later pays it is "recovered", with no second credit. At or above the payout two-person threshold a second staff member must approve.
- **Waiver or refund:** an unpaid compensation is voided; a paid one is written off (the rider keeps it).
- **Dispute:** holds an advanced, unpaid compensation.
- **Audit:** every step goes into an append-only compensation ledger (the database refuses edits and deletes), the transaction ledger of the cancelled ride and the activity log.

**Not touched:** normal rider earnings, cashout checks, the `max(₱20, 40%)` formula, the COD cash fund, food settlement and group orders.

**Next:** D2 (paying compensation inside the rider's payout, plus the earnings statement), then D3 (rider and office screens).

**Tests:** Laravel `RideCompensationTest` (14).

## Ride Hailing — Stage C2: every qualifying cancellation owes ₱50; Tourism Office can waive (2026-11-18)

The rules are in `docs/secure-transaction-audit.md` §O.

**Rule**
- A tourist who cancels **more than 300 s** after the driver accepted now always owes ₱50 (`owed`).
- No GPS or arrival confirmation is needed. GPS and arrival are still recorded as evidence for reference.
- Exactly 300 s or less is free; rider cancellations are exempt.
- The earlier under-review penalty is left as it was.

**Tourist**
- The cancel dialog now says the fee **applies** ("…If you think it is wrong, you can dispute it after cancelling").
- The fee notification says the same.
- A waived fee shows "Waived by the Tourism Office — you owe nothing for it" with the reason.

**Tourism Office:** Admin › Riders › **Cancellation fees**.
- Filter by status. Each fee shows who cancelled, when, the driver it's owed to, the GPS evidence (for reference), any dispute and any earlier review note.
- **Waive** requires a reason. It is recorded in the ledger and activity log, and the tourist is notified.
- A paid fee can't be waived.

**Ride earnings:** unchanged, `max(₱20, 40% of fare)`; no 18% deduction.

**New**
- `RideCancellationPenaltyService::waive`; `RideCancellationPenalty::resolver()` and the waiver fields in `present()` and `notice()`.
- `AdminRidePenaltyController` (`GET /admin/ride-penalties`, `POST /admin/ride-penalties/{id}/waive`).
- `AdminRidePenalties.tsx`; the Riders tab "Cancellation fees".

**Tests**
- Laravel `RideCancellationPenaltyTest`: the two under-review tests are now "owed, with the evidence kept", plus a DB-level uniqueness test.
- Laravel `RidePenaltyWaiverTest` (5): waive with a reason (ledger, log, notification, not payable, repeat-safe, references kept); disputed can be waived but paid cannot; office only; list with counts and evidence; the historical under-review penalty is kept and nothing is collected automatically.
- `RideCancellationPenaltyCollectionTest`: the cancel → `owed` notification.
- Frontend: `ride-cancellation-penalty` (new note text, waived card) and `admin-ride-penalties` (4).

## Tourist — Trip details page for past rides, no map (2026-11-18)

**Change:** in My Activities › Travels › Transport, **View Trip** now opens `/tourist/transport/trips/{id}` (`TouristTripDetails.tsx`), a details page with **no map**. The live tracking page with its map stays for current rides.

**Sections**
- **Route:** pickup point and destination, each with its place name and coordinates (6 decimals). A changed destination shows the original.
- **Fare calculation:**
  - base fare, distance (km) and service fee;
  - a "fare change (new destination)" or adjustment line when the final fare differs from the booked breakdown;
  - each extra charge (e.g. Pickup waiting) and the total;
  - "not charged" for a cancelled ride, and any cancellation fee.
- **Payment:** method (Cash / "GCash or QR Ph (online)", or once paid the one used, e.g. QR Ph), status (Paid / Not paid yet / Not charged) and amount paid.
- **Driver:** name, mobile number (tap to call), vehicle make/model, plate number and rating; or "No driver was assigned".
- **Trip information:**
  - travel date, and the time of each step: booked, driver accepted, arrived at pickup, picked up, arrived at destination, completed or cancelled (with the reason);
  - **travel time** (pickup to destination), **waiting at pickup**, **total trip time** (or time until cancelled);
  - **route distance (booked)** and estimated travel time, plus the GPS-verified distance when a destination change measured one;
  - trip number, payment reference, vehicle type, passengers, your rating and your note.

**API:** the ride status gains `trip_times` (booked, accepted, arrived pickup, picked up, arrived destination, completed) and `payment_reference` (the paid payment's number).

**Tests**
- Laravel `TripDetailsPayloadTest`.
- Frontend `tourist-trip-details.test.tsx` (5): route names, coordinates and no map; fare, payment and driver; times, durations, distance and references; cancelled with no driver; duration format.
- `tourist-history-trip-link` now expects the new page.
- **Totals:** Laravel **1311 passed, 2 skipped**; frontend **132 files / 906 tests passed**; build clean.

## Ride Hailing — Stage C: collecting the ₱50 cancellation fee, and telling the tourist (2026-11-18)

The rules are in `docs/secure-transaction-audit.md` §M.

**Tourist**
- **Told right away:** after a cancellation that creates a fee, an alert explains it. Example: "₱50.00 cancellation fee under review — You cancelled ride TRP-… 17 min after your driver accepted (cancelling is free for the first 5 minutes)…". An in-app notification with the same text goes to the bell, and another when the fee is paid.
- **Book a ride:** a banner shows the fee.
  - **Owed:** "You owe a ₱50.00 cancellation fee… Pay it now, or your next driver will collect it in cash", with **Pay ₱50.00 now (GCash or QR Ph)**.
  - **Under review:** "…nothing is charged until the Tourism Office decides".
  - Each banner links to the cancelled ride.
- **Next ride:** an "Unpaid cancellation fee" card with Pay now; otherwise the tourist gives it to the driver in cash on top of the fare.
- **Cancelled ride's fee card:** Pay now while owed; "Paid in cash to your driver / online" once paid.
- **Payment return page:** "Your cancellation fee has been paid", then back to Book a ride.

**Rider:** at the drop-off of a passenger who owes a fee: "Also collect a ₱50.00 cancellation fee… It goes to another driver: hand it in with your cash remittance", with a separate **I collected ₱50.00 in cash** button. Not collected? The ride completes normally and the fee stays owed.

**Never:**
- added to a ride's fare;
- collected twice (locks; a late online payment is escalated for a refund);
- collected while under review or disputed.

**New**
- Migration `2026_11_18_000004_add_collection_to_ride_cancellation_penalties` (applied to dev by path).
- `RideCancellationPenalty`: status `collected` and `notice()`.
- `RideCancellationPenaltyService`: `dueOnRide`, `collectCash`, `collectOnline`, notifications.
- `RiderCancellationFeeController`; `payable_type=ride_penalty` in `PaymentController`.
- Rider payload and tourist ride status gain `cancellation_fee_due`; the cancel response gains `cancellation_penalty`.
- The rider daily cash receipt gains `cancellation_fees`.
- Frontend: `CancellationFeeBanner`, `CancellationFeeDueCard`, `usePayCancellationFee`, `RiderCancellationFeeCollect`; ride page alert; payment return page.

**Tests**
- Laravel `RideCancellationPenaltyCollectionTest` (7):
  - cancel → notification text and penalty in the response;
  - an owed fee shows on the next ride for driver and tourist, with amounts untouched;
  - cash collection only at the drop-off, by that driver, once (ledger, log, "paid" notification, receipt line);
  - under review is never collected or payable;
  - online payment on its own (line item, reference, webhook → collected, status `ride_penalty`, no second payment);
  - a late online payment after cash is never applied twice (incident raised);
  - another tourist can't pay someone else's fee.
- Frontend `ride-cancellation-fee-collection.test.tsx` (5) and the ride-screen cancel alert test.
- **Totals:** Laravel **1310 passed, 2 skipped**; frontend **131 files / 901 tests passed**; build clean; TypeScript errors unchanged (96).

## Rider — arrival alert stayed up after the passenger cancelled (2026-11-18)

- **Bug:** the passenger cancelled while the rider's **You've Arrived / Passenger On Board** alert was showing. The alert stayed up, showing "Passenger · Address unavailable · Destination Location".
- **Cause:** in `RiderActiveTripContext`, the effect that shows and clears the arrival alert began with `if (!activeDelivery) return`. A cancelled trip leaves the active list, so `activeDelivery` became null and the effect never reached the line that clears the alert.
- **Fix:** with no active trip, the alert and its "already shown" marker are cleared. Completed trips already cleared it themselves; drop-off and payment happen while the trip is still active (`arrived_destination`), so they are unaffected.
- **Test:** `rider-alert-closes-on-cancel.test.tsx` (real provider): at the pickup the alert is up; the trip disappears from the poll and the alert closes. It fails without the fix. Frontend **130 files / 895 tests passed**; build clean; TypeScript errors unchanged (96).

## Tourist — Cancel ride button did nothing (2026-11-18)

- **Bug:** on the ride screen (driver on the way / arrived), **Cancel ride** opened its dialog *behind* the map and the bottom panel. The dialog was `z-50`, while Leaflet's panes reach z-1000 and the panel is `z-[1001]`, so tapping the button seemed to do nothing. The SOS **Safety** sheet had the same `z-50`.
- **Fix:** the Cancel Ride and Safety dialogs in `TouristTransportTracking.tsx` are now `z-[2500]`. The same change applies to the Cancel Order and Rate Your Order dialogs on the food tracking page (`TouristOrderStatus.tsx`), which also has a map.
- **Test:** `tourist-ride-phases` test 3 now opens Cancel ride, checks the dialog is layered above the panel and the map (fails with the old `z-50`), and confirms it posts `/cancel`. Frontend **129 files / 894 tests passed**; build clean.

## Payments — QR Ph added to online payment (2026-11-18)

**What the tourist sees**
- "Pay online" (food checkout, ride payment, booking) opens PayMongo's checkout with **GCash and QR Ph**.
- QR Ph is a code the tourist scans with GCash, Maya or most bank apps. It lasts 30 minutes, and a new one can be made on the same page.
- Wording:
  - Food checkout option: "GCash or QR Ph"; button "Pay with GCash or QR Ph (₱…)"; "You will be redirected to PayMongo…".
  - Ride booking: "GCash or QR Ph (online)".
- Once paid, the ride and food order receipts say **"Paid via QR Ph"** or **"Paid via GCash"**.

**Design (kept small on purpose)**
- `orders.payment_method` and `payments.method` stay `gcash`, meaning "online through PayMongo". Settlement (`OrderSettlementService`), the restaurant's online/offline split, reports, integrity checks and refunds are unchanged.
- **Which one was used** comes from what PayMongo reports. `Payment::paidVia()` reads the paid payment's `source.type`, or the checkout session's `payment_method_used` / `payments[0]`, from the metadata already saved by the webhook or verify path. No migration.
- API: the ride status and the tourist order list gain `paid_via` (`gcash` | `qrph` | `card` | null). Payments made before this change have no `paid_via` and show as GCash, which is what they were.
- **Switch:** `PAYMONGO_ONLINE_METHODS` (default `gcash,qrph`, read in `config/services.php` as `paymongo.online_methods`). Set it to `gcash` if the PayMongo account has no QR Ph. Card payments stay card-only.

**PayMongo facts checked (docs, 2026-11-18)**
- Checkout Sessions accept `qrph` in `payment_method_types`.
- QR Ph is activated with the account.
- QR Ph payments can be refunded through the API within 30 days, partial refunds allowed, so the existing refund flow applies.
- Not yet verified live: the first real QR Ph payment and refund in test mode.

**Not changed:** the restaurant's and admin's payment pages still label these payments "GCash" (online). They could show `paid_via` later.

**Tests**
- Laravel `PaymentQrPhTest` (5):
  - pay online sends `['gcash','qrph']` and records method `gcash`;
  - the switch turns QR Ph off; card stays `['card']`;
  - `paidVia()` reads every PayMongo shape (webhook payment, session `payment_method_used`, session payments, after refund) and returns null when unknown or unpaid;
  - the ride status shows `paid_via: qrph`.
- The `TouristTransportContractTest` checkout assertion is updated.
- Frontend: a ride paid with QR Ph says "Paid via QR Ph", and before paying shows "GCash or QR Ph". The booking test is updated for the new wording, and payment mocks keep the real helpers.
- **Totals:** Laravel **1303 passed, 2 skipped**; frontend **129 files / 894 tests passed**; build clean; TypeScript errors unchanged (96, pre-existing).

## SOS alerts — tourists during a ride, riders during any trip (2026-11-18)

**Owner decisions**
- Who sends: a **tourist during a ride** and a **rider during any trip** (ride or food delivery).
- Who receives: the **Bansud Tourism Office**.
- Mis-taps: **hold for 3 seconds**.
- Delivery: **in-app only**, since no SMS provider is configured (SMS can be a later stage).

**Sending**
- **Tourist:** the red button on the in-trip ride screen now reads "Hold for SOS".
  - Holding fills it for 3 s, then it sends the phone's location (sent without one if GPS doesn't answer in 5 s) and opens the Safety sheet with the SOS status.
  - A tap or an early release sends nothing. It also works with the keyboard (hold Space or Enter).
- **Rider:** a floating **SOS** button on every rider screen while a trip is active.
  - It sends the rider's position; the server falls back to the rider's GPS from the last 5 minutes.
- **Both senders** see their status:
  - "SOS sent", "The Tourism Office has seen your SOS", "Help is on the way: <who was sent>", or "SOS closed".
  - **Call 911** and **I'm safe now** buttons. "I'm safe now" is noted, but the alert stays open until the office closes it.

**Rules (server)**
- Only while the trip has a rider and hasn't ended: `assigned` … `arrived_destination`. Tourists only on their own ride; riders only on their own trip.
- One active alert per sender per trip, made safe by locking the trip row. A repeat press refreshes the location instead of creating a second alert. After it is resolved, a new emergency opens a new alert.
- **The other person on the trip is never told**: the driver's and customer's views carry nothing about it.
- Every step is in the activity log (`sos.raised`, `sos.sender_safe`, `sos.acknowledged`, `sos.responding`, `sos.resolved`; type security).

**Tourism Office**
- **SOS Alerts** (`/admin/live/sos`) shows real alerts, active ones first, refreshing every 5 s. Each card shows:
  - status, reference, "Tourist · Ride" / "Rider · Food delivery", and how long ago it was raised;
  - the sender (name, phone to call);
  - the other person on the trip, marked "not told" (driver with vehicle and plate, or passenger/customer);
  - order number with pickup → drop-off, the sender's message;
  - **Where the SOS was sent** (Google Maps link with accuracy and source), plus the **Live position** from the rider's GPS while active;
  - a timeline of what was done.
- **Actions:**
  - **Acknowledge**;
  - **Send help**: "Who was sent?" is required (e.g. PNP Bansud), with an optional note;
  - **Resolve**: Handled or False alarm, with "What happened?" required.
- **Red alarm banner** on every admin page while an SOS is waiting, with a short sound when a new one arrives (browsers may mute it until the page has been clicked once). It links to SOS Alerts and is hidden on that page.
- The sidebar's **SOS Alerts** shows a red count of active alerts.

**New**
- Migration `2026_11_18_000003_create_sos_alerts_table` (applied to dev by path).
- `SosAlert`, `SosAlertService`, `SosException`, `SosController`.
- Admin `GET /admin/live/sos?filter=active|resolved|all`, `GET /admin/live/sos/summary`, and `POST …/{id}/acknowledge|respond|resolve`, replacing the stubs.
- Tourist `POST /tourist/transport/trip/{id}/sos` and `…/sos/safe`. Rider `GET|POST /rider/deliveries/{delivery}/sos` and `…/sos/safe`.
- The trip status gains `sos`.
- Frontend:
  - `HoldToSendButton`, `features/sos/{sos.ts,SosStatusCard.tsx}`;
  - `RiderSosButton` (mounted in the rider layout), `AdminSosAlarm`;
  - `AdminLiveSOS` rewritten.

**Note:** `deliveries.status` is cast to the `TripStatus` enum. The service compares its value, because plain string comparison silently failed.

**Not yet**
- SMS to an emergency contact.
- Pushing alerts over the socket bridge: the admin side polls every 5 s.
- Municipal-office alerts.
- A live map pin for SOS: the card links to Google Maps and the Live Map.

**Tests**
- Laravel `SosAlertTest` (7):
  - tourist SOS during a ride, seen by the office with driver, plate, message and live GPS;
  - a double press keeps one alert;
  - only while in progress and only on your own ride;
  - rider SOS during a food delivery uses rider GPS, and another rider gets 403;
  - the other party is never told;
  - acknowledge → send help (who is required) → tourist sees "help on the way" and "I'm safe" (stays open) → resolve (note required) → resolved can't change → a new SOS opens a new alert;
  - only the Tourism Office can see or handle alerts.
- Frontend `sos.test.tsx` (5): hold timing, early release and keyboard; rider SOS hidden without a trip, then send, status and "I'm safe"; the admin card details, acknowledge, send help and resolve as a false alarm; the alarm banner.
- `tourist-ride-phases` test 4: a tap or short press sends nothing; a 3 s hold sends with the phone location, then shows the status, Call 911 and "I'm safe now".
- **Totals:** Laravel **1298 passed, 2 skipped**; frontend **129 files / 893 tests passed**; build clean; TypeScript errors unchanged (96, pre-existing).

## Admin Settings — a page of buttons instead of tabs (2026-11-18)

- **Before:** Settings opened Platform Configuration with a tab bar of the 7 settings areas.
- **Now:** `/admin/settings` is a Settings page with one button per area (icon, name, what it is for): Platform Configuration, Access Control, Document Verification, Security, Data Backup, System Diagnostics, Incident History. Clicking one opens its own page (same URLs as before, e.g. `/admin/settings/diagnostics`) with a **← Settings** back link and a "Settings › name" path. There is no tab bar.
- System Diagnostics and Incident History have no title of their own, so the layout shows their name and description. The other five pages keep their existing titles.
- The sidebar's single **Settings** entry stays highlighted on every settings page. Old URLs (`/admin/system/*`, `/admin/roles`) still redirect.
- **New:** `AdminSettingsLayout` and `AdminSettingsHome` (`frontend/src/features/admin/components/AdminSettingsLayout.tsx`); `SETTINGS_TABS` gains `showTitle`.
- **Tests:** `admin-navigation.test.tsx` covers the button page, opening Diagnostics and going back, and the back link with no tab bar on sub-pages. Frontend **128 files / 888 tests passed**; build clean; TypeScript errors unchanged (96, pre-existing).

## Admin incidents — Reopen asks for confirmation (2026-11-18)

- **Seen on production:** an incident was "Marked as fixed" and "Reopened" by the same account in the same minute (1:56 PM).
- **Cause:** after **Save as fixed** the form closes and **Reopen** appears in the same spot, so a double-click reopened what was just fixed.
- **Fix:** `AdminIncidentHistory.tsx`: Reopen now asks "Reopen this incident?" with **Yes, reopen** on the left and **Cancel** in Reopen's old spot, so extra clicks land on Cancel.
- **Test:** `admin-incident-history.test.tsx` (one click on Reopen sends nothing; Cancel backs out; Yes reopens). Frontend **128 files / 887 tests passed**; build clean.

## Scheduler — every task runs on one server only (2026-11-18)

- **Why:** on Railway the heartbeat false alarm repeated every minute from 1:21 to 1:33 PM, which means two schedulers ran at once (a long deploy overlap or more than one replica). Each container runs `schedule:work` from supervisord, so with two containers every task would run twice a minute: scheduled dispatch, late-order flags, preparation starts, and so on.
- **Change:** all 12 tasks in `routes/console.php` have `->onOneServer()`. One scheduler claims each task per minute through a lock in the shared `database` cache (`cache_locks`). The one that wins a minute also runs the every-5-second offer-timeout repeats for that minute. With a single container nothing changes.
- **Test:** `SystemDiagnosticsTest::test_every_scheduled_task_runs_on_one_server_only`: every task is single-server, a second scheduler skips the claimed minute, and the next minute is free. Laravel **1291 passed, 2 skipped**.
- **Still check:** that the Railway service runs 1 replica.

## Production — "Scheduled command [] failed with exit code [1]" (2026-11-18)

- **Seen on Railway:** 3 Server error incidents (1:00, 1:21, 1:22 PM), no account. The empty `[]` means a scheduled *closure*; the only one is the System Diagnostics heartbeat.
- **Cause:** the closure returned `Cache::forever(...)`. Laravel counts a closure returning `false` as a failed task. The `database` cache store returns `false` when its upsert changes no row, which happens when two schedulers write the same to-the-second timestamp: during a deploy the old and new containers both run `schedule:work` and fire at second 0. It was a false alarm; the heartbeat was saved.
- **Fix:** `routes/console.php` — the heartbeat closure no longer returns the result. A real cache failure throws and is still reported with its own message.
- **Test:** `SystemDiagnosticsTest::test_heartbeat_task_does_not_fail_when_the_cache_row_is_unchanged` (fails on the old closure with exit code 1). Laravel **1290 passed, 2 skipped**.
- **After deploying:** mark the 3 incidents (and the related "Application errors" diagnostics entry) as fixed.

## Tourist — View Trip opens that ride's details (2026-11-18)

- **Bug:** in My Activities › Travels › Transport, the eye button on a past ride opened `/tourist/transport` (the booking page).
- **Fix:** it now opens `/tourist/transport/tracking/{id}`, the ride's own page: receipt when completed, cancellation info (and fee card) when cancelled. The history `trips` id is the order id that page loads.
- **Test:** `frontend/tests/ui/tourist-history-trip-link.test.tsx`. Frontend **128 files / 887 tests passed**; build clean.

## Rider app — the board lists only available offers for the current service (2026-11-18)

**Bug:** a Food Delivery rider's "Available orders" listed cancelled ride bookings. Another rider's trips (read-only) and cancelled offers were added to the board without the service filter the actionable offers use.

**Server (`RiderDispatchController::board`)**
- The read-only sections are removed: "accepted by another rider" and "recently cancelled".
- Only offers the rider can still take are returned: their own live offers, plus open unclaimed deliveries.
- Both are filtered to the rider's current service (food orders or ride bookings) and vehicle.
- `buildReadOnlyItem()` and `delivery.board_claimed_limit` are removed (unused).

**Rider app**
- `RiderOrderBoard` lists only `looking_for_riders` offers of the current service, via `availableOffers()`. The board hides when there are none.
- The panel's count uses the same rule.
- The read-only card is gone.

**Tests**
- `RiderOrderBoardTest`: another rider's trip and a cancelled offer are not listed.
- `DeliveryOfferConcurrencyTest`: the loser's board no longer lists the claimed delivery.
- `rider-destination`: no cancelled ride row; a food rider sees food offers only, with no rides, cancelled or taken rows.
- **Totals:** Laravel **1289 passed, 2 skipped**; frontend **127 files / 886 tests passed**; build clean.

## Ride Hailing — Stage B: cancellation penalty assessment (2026-11-18)

The full rules are in `docs/secure-transaction-audit.md` §L.

**Rule:** a tourist who cancels more than 300 s after the rider accepted owes **₱50 to that rider**. Cancelling before acceptance, or within 300 s (inclusive), is free. Rider, admin and safety cancellations and dispatch failures are never penalised. There is one penalty per cancelled ride.

**Status**
- **Owed** only with a server-confirmed pickup arrival and recent GPS (latest saved fix within 3 minutes before the cancel).
- Anything weaker is **under review**: never collected, never blocks booking.
- No movement threshold was invented: the dev GPS data had no accuracy values and no real pickup approaches.

**Tourist**
- The cancel dialog says "Free cancellation for m:ss more…", or after 5 minutes that ₱50 may apply, paid to the driver, and is reviewed first if the driver wasn't on the way.
- A cancelled ride shows a **Cancellation fee** card: amount, which driver gets it, status, and **Dispute this fee**.

**Also:** the rider app's arrival "nudge" location posts now include GPS accuracy, so a coarse fix is no longer saved as if it were precise.

**New**
- Migration `2026_11_18_000002_create_ride_cancellation_penalties_table` (applied to dev by path).
- `RideCancellationPenalty`, `RideCancellationPenaltyService`, `RidePenaltyException`.
- Endpoints `GET /tourist/transport/penalties` and `POST /tourist/transport/trip/{id}/penalty/dispute`.
- Status fields `cancellation_penalty_preview` and `cancellation_penalty`.
- `CancellationPenaltyCard`.

**Tests**
- Laravel `RideCancellationPenaltyTest` (10):
  - before acceptance free; exactly 300 s free;
  - 420 s with a confirmed arrival and recent GPS → owed ₱50 to the accepting rider (ledger, activity log, no waiting fee, amounts untouched, tourist sees it);
  - no confirmed arrival → under review; stale or missing GPS → under review;
  - a rider cancellation → none; one per ride;
  - the free-until preview;
  - dispute (own only, idempotent, not outstanding);
  - booking another ride still works.
- Frontend `ride-cancellation-penalty.test.tsx` (3).
- **Totals:** Laravel **1289 passed, 2 skipped**; frontend **127 files / 885 tests passed**; build clean; no new TypeScript errors.

## Ride Hailing — Stage A: rider confirms pickup arrival; pickup waiting fee; fare integrity (2026-11-18)

The full rules are in `docs/secure-transaction-audit.md` §K.

**Rider**
- Near the pickup, the pop-up asks the rider to confirm **I've Arrived**: "the passenger is told you're here and their waiting time starts. First 3 minutes free, then ₱2 per full 3 minutes."
- The server checks the rider is at the pickup: within 100 m, by a saved GPS fix or the phone's fix up to ±200 m.
- Then the pop-up shows **Waiting mm:ss · Free / ₱X so far** and **Passenger On Board**.
- The timer runs from the server's arrival time, so a wrong phone clock does not change it.
- The arrival request sends a fresh GPS fix.

**Tourist**
- "*Driver* has arrived and is waiting", the rule, a live timer and "Free for mm:ss" or "₱X so far".
- After the trip starts it shows the waiting time and fee charged.
- The receipt itemises "Pickup waiting (N min S s)".

**Fee:** `floor(max(0, waiting_seconds − 180) / 180) × ₱2`, from server timestamps. It is recorded once at trip start and added on top of the ride fare. Commission is max(₱20, 40% × total).

**Fare integrity fix:** rides no longer arrive automatically from the GPS heartbeat, at pickup or drop-off. A changed destination's final fare can no longer be skipped before GCash opens; payment opens only after the rider confirms arrival, which applies the final fare and the charges.

**New**
- Migration `2026_11_18_000001_create_ride_time_events_and_charges` (applied to dev by path).
- Models `RideTimeEvent` and `RideAdditionalCharge`.
- `RideTimeChargeService`.
- `RideWaitingStep` (rider) and `PickupWaitingCard` (tourist).

**Changed**
- `DropoffLocationProof` (target and radius).
- `RiderDeliveryController` (arrival, trip start, charges after the final fare).
- `RiderMapController` (no automatic ride arrival; waiting in the payload).
- `TransportController` (status payload).
- `PaymentController` (itemised ride checkout).
- `TransactionIntegrityService` (`ride_charges`; commission follows charges).
- The rider context and alert, the tourist tracking page and the receipt.

Food delivery and cash-on-delivery settlement are unchanged.

**Tests**
- Laravel `RidePickupWaitingTest` (11):
  - the rule at 0/179/180/359/360/539/540/900 s;
  - arrival only at the pickup (too far is refused, nothing recorded); a repeated confirmation keeps the first time;
  - the phone fix up to ±200 m; only the assigned rider;
  - no heartbeat arrival at pickup or destination (payment stays closed);
  - a 359 s wait is free but recorded;
  - a 540 s wait = ₱4: total, commission, a retry never charges twice, cash due, earning and integrity all reconcile;
  - GCash itemised and the tourist sees the fee;
  - no arrival confirmation = no fee;
  - a cancel while waiting = no charge;
  - a changed destination keeps its cap with the fee on top.
- Frontend:
  - `ride-pickup-waiting.test.tsx` (7);
  - `global-rider-alert-gate` +2 (I've Arrived first; timer and Passenger On Board).
- **Totals:** Laravel **1279 passed, 2 skipped**; frontend **126 files / 882 tests passed**; build clean; no new TypeScript errors.

## Rider app — panel and accept message follow the service type (2026-11-18)

**Rider panel (`RiderOrderInfoSheet`, `RiderOrderBoard`)**
- For a ride-hailing rider, the headings say **Booking details**, **Available bookings**, and **Recent / Other bookings**.
- With an active trip, the wording follows that trip; with none, it follows the rider's `current_service`.
- Messages say bookings and trip instead of orders and delivery.
- Cancelled or someone else's rides (the minimal board row) now carry `is_ride` and `vehicle_type`, still with no passenger details. They read "Ride #TRP-… · Motorcycle ride" instead of "Order #… · Restaurant".

**Accept confirmation (`RiderDispatchNotification`)**
- A ride shows **Ride Accepted** — "Starting navigation to <passenger>'s pickup point."
- A food order shows **Order Accepted** — "Starting navigation to the restaurant."
- Also for auto-accept.
- The claimed / no-longer-available / not-eligible / failed messages follow the request type too.

**Tests:** `rider-destination` (headings, cancelled ride row), `rider-order-info-sheet-pickup` +1, `rider-dispatch-notification` +1.

## Rider app — ride requests shown as rides, not food deliveries (2026-11-18)

**Bug:** a ride-hailing request was shown to the rider as food:
- the offer pop-up said "New Delivery Offer", with a restaurant icon, "1 item" and "Paid online";
- the "Available orders" list showed "Order #TRP-…", "Restaurant —", "1 item" and "Accept order".

**Server**
- `RiderDispatchController::rideFacts()` adds `is_ride`, `order_type`, `passenger_name`, `passenger_count`, `vehicle_type` and `fare` to both the offer payload and the open-delivery payload.
- On the board a ride has no `restaurants` (stops).

**Offer pop-up (`RiderDeliveryRequestAlert`)**
- **New Ride Request**, the vehicle icon of the booked vehicle, and the passenger's name.
- Pickup → drop-off, plus "N passenger(s) · Motorcycle · Cash fare / GCash at drop-off".
- Details show "Ride TRP-…" and "Fare ₱…".
- The accept button reads **Accept ride request**.

**Available orders (`RiderOrderBoard`)**
- **Ride #TRP-…**, with "Passenger · Motorcycle" underneath.
- Opening it shows a ride card (passenger, passengers, vehicle, fare) instead of a restaurant with items.
- "Pick up: / Drop-off:" labels, "Collect the ₱… fare in cash", and **Accept ride**.

**Several offers at once (`RiderOffersPanel`)** shows the passenger and "Ride · N passenger(s) · pickup".

Food offers are unchanged.

**Tests**
- `rider-delivery-request-alert` +2 and `rider-destination` +1 (frontend).
- `RideVehicleRulesTest` +1 (the board payload).
- **Totals:** Laravel **1268 passed, 2 skipped**; frontend **125 files / 871 tests passed**; build clean; no new TypeScript errors.

## Ride Hailing — rider confirms the payment before completing; GCash return pages (2026-11-18)

The full rules are in `docs/secure-transaction-audit.md` §J.

**Rider**
- At the drop-off, the pop-up and the trip page run in two steps:
  1. **I've Arrived** records the arrival. The fare is final there, and the passenger can pay.
  2. The payment step:
     - **Cash:** "I received ₱X in cash from the passenger" checkbox → **Fare Collected · Complete Ride**.
     - **GCash, unpaid:** "Waiting for the passenger's GCash payment of ₱X" (updates by itself) and **Switch to cash** (with a confirmation).
     - **GCash, paid:** "I confirm the passenger's GCash payment of ₱X was received" → **Complete Ride**.
- The server refuses completion without the confirmation, and refuses a GCash ride that isn't paid.

**Tourist**
- GCash can be paid as soon as the ride reaches the destination (it used to be only after completion).
- The arrived screen shows "You've arrived!" and what to do: Pay now / payment received, the driver will confirm / pay the driver in cash (also after a switch). Rating opens once the ride is completed.
- The page keeps refreshing at the drop-off until the ride is completed.
- **Payment return page** (PayMongo success, "Return to merchant", failure):
  - ride wording ("Your GCash payment for the ride has been received…", "Your ride has not been paid yet, and you were not charged…");
  - goes back to the ride tracking page, not to the food order tracking page or Browse Food.
  - Food and group orders are unchanged.

**Backend**
- New `RidePaymentService`.
- New endpoint `POST /api/rider/deliveries/{delivery}/ride-payment/cash`.
- `PaymentController`: create-intent rule for rides; `kind=ride` on the return URLs; `order_type` in the payment status; the webhook keeps a switched ride on cash and escalates a late GCash payment for a manual refund; the rider is pushed when the payment is verified.
- The rider map payload adds `payment_method`, `payment_status` and `paid_amount`.
- The ride status payload adds `at_drop_off`, `ride_completed` and `payment_switched_to_cash`.

**Tests**
- Laravel `RidePaymentConfirmationTest` (7):
  - GCash opens at the drop-off for the final fare;
  - no completion before GCash is verified;
  - a paid ride still needs the rider's confirmation (and the rider is pushed);
  - a cash ride needs the confirmation, and the settlement still checks the amount;
  - switch to cash: allowed at the drop-off and unpaid only; not by another rider; not once paid;
  - a late GCash payment keeps cash and is escalated.
- Existing ride tests now complete with the confirmation (and the GCash payment). The "payment opens only after completion" test became "only at the drop-off".
- Frontend:
  - `ride-payment-return.test.tsx` (7): success / auto-redirect / Return to merchant go back to the ride; food still goes to the food order; the arrived screen states.
  - Rider alert and trip page tests: the confirmation checkbox, waiting for GCash, switch to cash, and I've Arrived first.
- **Totals:** Laravel **1267 passed, 2 skipped**; frontend **125 files / 868 tests passed**; build clean; no new TypeScript errors.

## Ride Hailing — one-time destination change (2026-11-17)

The full rules are in `docs/secure-transaction-audit.md` §I.

**Rules**
- A tourist can change a ride's destination **once**: after pickup, and before arrival, completion or cancellation.
- Previews and refused or expired confirms don't use the change.
- The same trip is updated in place, so there is no second booking.

**Fare**
- Revised estimate = verified distance so far + the road route to the new place, at the ride's booked rates. Maximum = estimate × 1.15.
- At the drop-off: final = verified GPS distance × booked rates, capped at the maximum. The capped-off amount is recorded.
- Commission = max(₱20, 40%) of the final fare.
- The booked fare and commission are preserved.
- Jitter, impossible jumps, gaps and an early end are never charged. Insufficient evidence means the fare is flagged `needs_review` (verified distance only).

**Backend**
- New:
  - migration `2026_11_17_000004_create_ride_destination_changes_table` (applied to dev by path);
  - `RideDestinationChange` model;
  - `RideDestinationChangeService` (preview with a signed 3-minute quote; locked, idempotent confirm; best-effort push; acknowledgement; final fare; GPS verification);
  - `RideDestinationChangeException`.
- Endpoints:
  - `POST /api/tourist/transport/trip/{id}/destination-change/preview`;
  - `POST /api/tourist/transport/trip/{id}/destination-change`;
  - `POST /api/rider/deliveries/{delivery}/destination-change/acknowledge`.
- `GET …/trip/{id}/status` adds `destination_change`, `destination_change_allowed` and `destination_changes_left`. Its `fare` becomes the final fare once set.
- `RiderDeliveryController::updateStatus` sets the final fare on `arrived_destination` / `delivered`, before a cash amount is frozen.
- The rider map payload and `AdminLiveController` rows carry `destination_change`. `Delivery::destinationChange()` is a new relation.
- `TransactionIntegrityService` gains `ride_final_fare` and `ride_fare_gps`, and its commission check follows the final commission.

**Frontend**
- Tourist:
  - a **Change destination · 1 change left** card on the trip sheet;
  - the new page `/tourist/transport/tracking/:id/change-destination`: pick a place → revised route map, travelled and remaining km, booked fare, estimated new fare, maximum → confirm dialog ("only once");
  - after the change: original → new destination, when, driver status, estimate and maximum, then the final fare (and the cap) at the end.
- Rider:
  - a "The passenger changed the destination" alert until **Got it**, which records the acknowledgement;
  - a changed cash ride shows **Get Final Fare** at the drop-off before "Collect ₱final · Complete Ride".
- Admin:
  - Live Deliveries shows the original destination struck through, plus the change time, booked / estimate / maximum / final fare with the adjustment, verified km, the cap, review status and driver acknowledgement.
- The socket event `ride.destination.changed` makes both apps refetch.

**Tests**
- Laravel `RideDestinationChangeTest` (17):
  - not before pickup, not after completion or cancellation, not by another tourist;
  - the preview stores nothing; the road route is used;
  - a successful change, with the original kept and the rider pushed;
  - a second change is refused;
  - simultaneous requests: once only, replay is idempotent, and the database UNIQUE holds;
  - rejected, forged or expired requests don't use the change;
  - a failed push keeps the change;
  - rider sees it and acknowledges it;
  - final fare = verified distance, and order, commission, earning, ledger and integrity all reconcile;
  - a lower fare for a closer place;
  - the 115% cap;
  - jitter, jumps and gaps are not charged and are flagged;
  - a cash ride collects the final fare;
  - an unchanged ride keeps its booked fare.
- Frontend:
  - `ride-destination-change.test.tsx` (6);
  - `global-rider-alert-gate` +3 (Get Final Fare, collect the final fare, rider alert and acknowledgement).
- **Totals:** Laravel **1260 passed, 2 skipped**; frontend **124 files / 859 tests passed**; build clean; no new TypeScript errors.

## Rider app — ride pickup pin; ride drop-off accepts the phone's GPS (2026-11-17)

**Bug 1: a restaurant marker on a ride.**
- On the rider map, every active delivery's pickup used the restaurant pin (fork and knife, labelled "Restaurant" when there is no business). A ride-hailing pickup showed up as a restaurant.
- `/rider/map/location` already sent `order_type`; the map now reads it.
- A `transport` pickup uses the new `passengerPickupIcon`:
  - the same pin shape, amber, with a person;
  - labelled "Pickup · <passenger>";
  - popup "Pick up <passenger>".
- Food pickups are unchanged.

**Bug 2: "Location saved (waiting: GPS is not precise enough, move to an open area)" at the destination.**
- The ride drop-off checks (the arrival pop-up's Complete Ride and the trip page) used the strict saved-location rule. The server saves a moving fix only at ±50 m or better, so a rider at the destination with a ±60–200 m fix (roof, buildings) could never complete.
- The server never blocks a ride on location; it only records the fix as trip evidence.
- Ride drop-offs now use the food drop-off rule (`withDropoffLocation`, owner decision 2026-11-12):
  - when the server could not save the fix for precision, the phone's own fix counts up to ±200 m ("Location checked from your phone (±N m)");
  - coarser fixes still wait, with "turn on Precise location or step outside";
  - a refused jump ("jumped too far") still waits.
- The ride **pickup** keeps the saved-location rule.

**Tests**
- `rider-map-view-modes` +1: a ride pickup is the passenger pin, and no marker says Restaurant.
- `global-rider-alert-gate` +2: at the destination, ±80 m (not saved) completes the ride; ±350 m stays disabled with what to do.
- Frontend **123 files / 850 tests passed**; build clean; no new TypeScript errors.
- Laravel full suite: **1243 passed, 2 skipped** (after the one-ride rule).

## Ride Hailing — one ride at a time (2026-11-17)

**Rule.** A tourist cannot book another ride-hailing ride until their current one is **completed or cancelled**.

A ride counts as unfinished (`TransportationService::activeRideFor`) when:
- it is the tourist's own `transport` order (`user_id`);
- its order status is not in `FINISHED_RIDE_ORDER_STATUSES`: completed, cancelled, cancelled_by_tourist, rejected, refunded, failed, delivered;
- its delivery status is not in `FINISHED_RIDE_DELIVERY_STATUSES`: arrived_destination, delivered, completed, cancelled, failed.

These are the points where the tracking page shows the ride as completed or cancelled. A cash ride that is "delivered" while the rider settles the cash is over for the tourist.

**Server (authoritative)**
- `createRide()` checks for an unfinished ride first. It then checks again inside the booking transaction, after locking the tourist's `users` row, so two taps or two tabs cannot both book.
- A refused booking creates nothing. It returns **409**:
  - message "You already have a ride in progress. Finish or cancel it before booking another ride.";
  - `data.code = 'active_ride'`, `order_id`, `order_number`;
  - `redirect` to that ride's tracking page.
- The 409 is told apart from the fare-changed 409 by `data.code`.
- New endpoint `GET /api/tourist/transport/active` returns the unfinished ride (`id`, `order_number`, ride `status`, `delivery_address`, `redirect`) or `null`.

**Pages**
- **Ride Hailing page:** now reads the active ride from that endpoint. Before, it looked for ride statuses in `/tourist/transport`, but that list carries raw order statuses (`pending` while searching). A ride still finding a driver went unnoticed, and a second one could be booked.
- **Book a Ride page:** while a ride is unfinished it shows "You already have a ride in progress — you can book another ride once this one is completed or cancelled" with **View your ride**, instead of the booking steps.
- **Refused booking:** if the server refuses on the booking page (for example a ride booked from another tab), the page shows the message with **View your ride** and keeps Book off. There is no re-quote.
- **Freshness:** booking and cancelling refresh the active-ride check.
- **Shared code:** helpers are in `features/tourist/services/active-ride.ts`.

**Dev data.** Tourist #9 already has two rides still searching for a driver (#17 and #18), booked before this rule. Neither expires on its own. The tourist must cancel them (or a rider must take them) before booking again. They were left untouched.

**Tests**
- Laravel `TouristTransportContractTest` +4:
  - a second ride is refused while the first is searching, assigned, at pickup or in transit, and nothing is created;
  - booking works again after a cancel;
  - booking works after delivered and after completed;
  - another tourist's ride does not block.
- Two existing tests that booked twice now cancel between bookings.
- Frontend:
  - `tourist-transport-page` +2: a searching ride locks the page; Book a Ride shows "ride in progress" with the link.
  - `book-ride-sheet-payment` +1: a refused booking shows the message, gives no re-quote and keeps Book off.
  - Frontend **123 files / 847 tests passed**; build clean; no new TypeScript errors.

## Ride Hailing — Book a Ride is a page; tourist pages share one sidebar gap (2026-11-17)

**Book a Ride**
- Booking a ride now opens its own page, `/tourist/transport/book` (`TouristBookRide`), instead of a pop-up panel.
  - Before, the panel was fixed over the screen and the bottom navigation bar covered "Book Ride Now".
  - The page scrolls with the layout, whose bottom padding clears the bar.
- It has a Back arrow, the heading "Book a Ride", and the same three steps (destination → pickup → trip) in a card.
- How it starts:
  - The Ride Hailing page's **Continue** and a destination's **Book a Ride** open it with the trip details in router state (`BookRideSeed`).
  - From Ride Hailing it opens at the trip summary with the pickup and drop-off locked, as before.
- On booking:
  - The Ride Hailing draft is marked booked (`draftKey`).
  - The tracking page **replaces** the booking page, so Back from tracking cannot book the same trip twice.

**Consistent spacing beside the sidebar**
- Before, each tourist page centred itself at its own width (`max-w-xl` … `max-w-5xl`), so the gap next to the desktop sidebar varied from 24 px to several hundred.
- Now, from 1024 px (`lg:mx-0`), every page starts right after the layout's 24 px padding. Pages: Ride Hailing, Book a Ride, My Activities and its Orders, Order details, Track Order, Group order, Write review, Profile, Stay/booking details.
- Removed padding that doubled the layout's: My Trips (`px-4 pt-4`), Profile (`px-4 pt-6`), Track Order (`py-4`), Group order (`py-6` / `p-6`).
- Public pages outside the tourist layout (Explore, explore detail, events) are unchanged.

**Finding your driver: no vertical scroll**
- `TouristTransportTracking`'s outer wrapper was `min-h-[100dvh]` under the 84 px header, so every phase overflowed by the header's height.
- The wrapper has no minimum height now. The search and map phases already fill exactly the space between the header and the bottom bar (`.tourist-map-page`).
- The loading and "Trip not found" states lost `min-h-screen` too.
- `tourist-ride-phases` checks that nothing on the search screen is a full screen tall.

**Tests**
- `book-ride-sheet-seed`: the page has a heading, no overlay, nothing fixed, and is left-aligned on desktop.
- `tourist-transport-page`: Continue goes to `/tourist/transport/book` (the Ride Hailing cards are gone) and marks the draft booked.
- Frontend **123 files / 844 tests passed**; build clean; no new TypeScript errors.

## Ride Hailing — icon follows the booked vehicle (2026-11-17)

- The ride screens now show the vehicle type the tourist chose instead of always a car:
  - **Finding your driver**: the circle in the middle;
  - **arrival / in-trip banner** on the map;
  - **Book a ride** sheet: the vehicle choices and the sheet header, which follows the selected vehicle.
- Icons: motorcycle → `Motorbike`, car → `Car`, van → `Van` (Lucide), tricycle → a new `TricycleIcon` (a covered-cab tricycle in Lucide's 24×24 / 2px style, since Lucide has none). Unknown → Car.
- The helper is `rideVehicleIcon(type)` in `features/tourist/components/ride/vehicleIcon.tsx`. `EtaBanner` takes `vehicleType`.
- The driver's map marker stays the heading arrow.
- Data: the three existing dev riders' `rider_details.vehicle_type` set to `motorcycle` (two were empty). This was a dev database update, not a migration.
- **Tests:** `ride-vehicle-icon.test.tsx` (6): the mapping, the search screen per vehicle, the banner. Frontend **123 files / 843 tests passed**; build clean; no new TypeScript errors.

## Tourist My Orders — Track Order on every order (2026-11-17)

- Every order card in My Orders (My Activities → Orders) now has a **Track order** button. The only exception is a cancelled order.
  - The button opens `/tourist/orders/:id/track`: the order page retitled **Track Order**. It shows the four-step progress, the rider and the live map while on the way, the items, the delivery details and the timeline.
  - The button is filled green while the rider is on the road (In Transit / To Receive) and outlined otherwise.
- The button replaces the earlier per-tab links "View progress", "Track rider on map" and "View on map".
- Delivered orders (To Review / Completed) keep **View order details** beside it.
- After payment, PayMongo now returns the tourist to `/track`. The old `/tourist/orders/:id/progress` URL still works.
- **Tests:** `tourist-orders-tabs.test.tsx` gains a check that every tab has Track order with the right link, a cancelled order has none, and delivered orders keep View order details. Frontend: **122 files / 837 tests passed**; build clean.

## Tourist Order Progress — Four Steps (2026-11-17)

- The tourist's order progress bar (`subOrderStatusEngine.ts` → `OrderProgressTrack`, used on the order status page and each restaurant group of a group order) changed from five steps to four: **Order Placed → Preparing → On The Way → Delivered**.
- The former "Ready" step is folded into **Preparing**: food that is ready and waiting for the rider is the end of preparation. Its messages are kept ("Your order is packed! Waiting for rider pickup." / "Your order is packed! Rider … is at the store picking it up.").
- `stepIndex` is now 1–4; the constant was renamed `ORDER_STAGE_LABELS`. Display only: no backend status or order lifecycle change (AGENTS §10).
- **Tests:** new `order-progress-four-steps.test.tsx` (13): labels, status → step mapping, ready messages inside Preparing, all done when delivered, cancelled. Frontend **122 files / 836 tests passed**; build clean.

## Bansud Admin — One Settings Entry; Incident History Organised; Incident Detail View (2026-11-17)

**Sidebar:**
- System now has two entries: **Office Profile** and **Settings**.
- Security, Backup, Diagnostics and Incident History were removed from the sidebar. They remain as Settings tabs; nothing was deleted.
- Settings links to `/admin/settings`, which opens Platform Configuration. So the entry is highlighted **and** marked `aria-current` on every Settings tab; before, the highlight used a path match while `aria-current` only appeared on Configuration.

**Settings tabs** (`SETTINGS_TABS`, seven modules) now carry a one-line description shown under the tab bar (`AdminSectionTabs` `description`). This keeps the three concepts distinct:
- Security: preventing unauthorised access;
- System Diagnostics: finding technical problems;
- Incident History: tracking problems and how they were fixed.

**Incident History page:**
- Summary cards.
- Filters in labelled rows:
  - **Date**: All time / Today / 7 days / 30 days / Custom range; the date fields appear only for a custom range.
  - **Type**: chips with counts.
  - **Status**: All / Needs fixing / History only / Fixed / Dismissed.
  - **Severity**: Any / Low / Medium / High / Critical.
  - Search and Clear filters.
- An empty state that explains what will appear automatically.

**Incident detail view:**
- **Timestamps**: happened, fixed or dismissed, repeated N times with first and last.
- **Affected module**: area, page, related record, who and IP.
- **Description**.
- **Responsible action**: a plain recommended step per kind of incident, plus "Handled by …".
- **Resolution history**: a timeline from "Recorded automatically" through every Marked as fixed / Dismissed / Reopened step (who, when, note) to "Now: <status>".
- **Same problem, earlier**: with each occurrence's fix note.
- Technical details folded away.
- **Backend:** `GET /admin/system/incidents/{id}` adds `history`, taken from the audit log (`activity_logs` `system_incident.*` for the incident, oldest first), so a reopen never erases an earlier fix. `similar.recent` adds `resolved_at`, `resolved_by` and `resolution`.

**Tests:**
- Laravel: `SystemIncidentHistoryTest`: resolution history (dismissed → reopened, by whom) and earlier occurrences' fix notes.
- Frontend:
  - `admin-incident-history.test.tsx` (6): date / type / status / severity rows, custom range, URL, clear; the empty state; the detail sections and the resolution history.
  - `admin-navigation.test.tsx` +3: a single Settings entry stays current on Security, Diagnostics and Incident History, and shows the tab description; the sidebar's System group is Office Profile + Settings.
  - `admin-layout.test.tsx` checks Settings instead of the removed Security link.
- **Totals:** frontend **121 files / 823 tests passed**; build clean. Laravel **1,239 passed / 8,081 assertions / 0 failures / 2 skipped**.

## Bansud Admin — Incident History (every failure recorded, filterable, with fix records) (2026-11-17)

**Where:** Settings → **Incident History** (`/admin/settings/incidents`; also System → Incident History in the sidebar, and "See the full history" on System Diagnostics). Bansud Tourism Office only.

**Storage:** new table `system_incidents`.

| Column(s) | Purpose |
|---|---|
| `category`, `code`, `severity` | what kind of failure and how serious |
| `status` | `open` (needs fixing) / `recorded` (history only) / `resolved` (fixed) / `dismissed` |
| `title`, `message` | plain description |
| `context` (JSON) | sanitised details |
| user, IP, method, path | who and where |
| subject (morph) | the related record |
| `fingerprint` | groups the same problem |
| `occurred_at` | when it happened |
| `resolved_at` / `resolved_by` / `resolution` | the fix record |

- **Indexes:** occurred_at; (category, occurred_at); (status, occurred_at); (fingerprint, status).
- **Pruning:** history-only and dismissed rows are pruned after 180 days (`model:prune`, daily). Open and fixed problems are kept.

**What is recorded** (`SystemIncidentRecorder`). Recording is best-effort: guarded, never re-entrant, and it never changes the original response or record.

| Failure | Hook | Status |
|---|---|---|
| Failed logins (unknown email, wrong password) | `LoginRequest` | recorded; email kept, password never |
| Login on a locked account; rate-limited logins | `LoginRequest` | recorded |
| Account locked after 5 failures | `LoginRequest` | **open**, high seriousness |
| Access denied (403, including the role middleware) | exception render hook | recorded |
| Rejected uploads (validation failed on a file field) | exception render hook | recorded; file name, size, type, never contents |
| Uploads that crash | exception report hook | open |
| Server errors (every reportable exception: class, file:line, message) | exception report hook | open |
| Failed payments | Payment model hook | recorded, with the customer |
| Failed refunds | Refund model hook | **open** |
| Failed background jobs | `Queue::failing` | open |
| Dispatch that ended with no rider, or with an invalid pickup location | one call next to the existing log line in `NearestRiderService::failDispatch()`; no dispatch behaviour change | open |
| System Diagnostics problems | diagnostics run | **one** open incident per failing check (not per page view), closed automatically when the check passes: "Fixed with “Release riders” by Office" after a fix from the page, otherwise "Recovered" |

- **Secrets:** keys matching password / token / secret / pin / otp / card / cookie / signature / api key are stored as `[hidden]`. Matching is whole-word, so `shipping_fee` is kept.

**API:**
- `GET /api/admin/system/incidents` with filters:
  - `category` (comma list), `status`, `severity`, `q`, `from` / `to` (Philippine dates);
  - paginated, newest first;
  - meta: per-category counts (following the other filters) and stats (open, today, failed logins today, fixed this week).
- `GET /api/admin/system/incidents/{id}`: detail plus how many times the same problem happened, first and last time, and recent occurrences.
- `POST …/{id}/resolve {note (required), include_similar}`, `…/dismiss {note?, include_similar}`, `…/reopen`. All are audited in `activity_logs`.
- The Security page's `failed_logins_today` was a hard-coded `0`; it now comes from the history.

**Frontend:** `AdminIncidentHistory.tsx`:
- summary cards (needs fixing, recorded today, failed logins today, fixed this week); each applies a filter;
- **filters**, all kept in the URL so a filtered view can be shared or bookmarked:
  - search (title, person, email, IP, page);
  - date range with Today / 7 days / 30 days;
  - type chips with counts (Logins, Access denied, Uploads, Payments, Refunds, Deliveries, Background tasks, Server errors, Diagnostics; several can be combined);
  - status (All / Needs fixing / History only / Fixed / Dismissed);
  - seriousness (Low / Medium / High / Critical);
  - Clear filters;
- the list (when, type, seriousness, who, IP, status) with paging;
- a details window: what happened, who and where, how many times, technical details, the fix record. Actions: **Mark as fixed** with a required note (optionally closing every earlier occurrence), Dismiss, Reopen.

**Database verification (§11, development MySQL/MariaDB):**
- Migration `2026_11_17_000003_create_system_incidents_table` applied **by path**. The pending `2026_11_10_000001` was not touched.
- `SHOW CREATE TABLE` revealed that MariaDB had silently added `ON UPDATE current_timestamp()` to `occurred_at`. Marking an incident fixed would have **overwritten when it happened**.
- Fix: `occurred_at` now uses an explicit `useCurrent()` default. The empty table was rolled back and re-applied by path; `SHOW CREATE TABLE` now shows `DEFAULT current_timestamp()` with no ON UPDATE.
- A live write and update probe confirmed `occurred_at` is unchanged after an update, and that secrets are hidden. The probe rows were deleted, leaving 0 rows. A regression assertion was added to the tests.

**Tests:**
- Laravel: new `SystemIncidentHistoryTest` (8):
  - failed logins without the password, lockout opens a problem, real Security count;
  - rejected / crashed uploads and server errors;
  - access denied, payments, refunds, jobs, dispatch;
  - diagnostics open one incident and close it with the fix or recovery;
  - every filter and the counts;
  - fix / dismiss / reopen with similar ones, the note required, and `occurred_at` preserved;
  - admin-only access;
  - secrets hidden, and the recorder never throws.
- Frontend: new `admin-incident-history.test.tsx` (5); `admin-navigation.test.tsx` gains the new entry and tab.
- **Totals:** frontend **121 files / 819 tests passed**; build clean. Laravel **1,239 passed / 8,078 assertions / 0 failures / 2 skipped**.

## System Diagnostics — Health Measures and Plain-Language Redesign (2026-11-17)

**Health measures** (`SystemDiagnosticsService::health()`, returned as `health` by `GET /admin/system/diagnostics`). Each is a real figure compared with a target: ok / warning / error, or idle when there is no data.

| Group | Measure | Target (warning) |
|---|---|---|
| Live performance | database response | ≤ 100 ms (≤ 500) |
| | realtime server response | ≤ 300 ms (≤ 1,500); unreachable = error |
| | scheduler last tick | ≤ 2 min (≤ 5) |
| | queue backlog over 5 min | 0 (≤ 20) |
| | failed jobs, 24 h | 0 (≤ 5) |
| | free disk | ≥ 15 % or 20 GB (≥ 5 % or 5 GB) |
| | logged errors, 24 h | 0 (≤ 10) |
| Service quality, last 7 days | dispatch success: `dispatch_end_reason` rider_accepted vs no_rider_accepted / invalid_pickup_coordinates; cancelled orders excluded | ≥ 90 % (≥ 70) |
| | median time to a rider: from the order, or the scheduled time for a booked-ahead delivery, to `assigned_at`; true median | ≤ 5 min (≤ 15) |
| | delivered within 60 minutes of assignment | ≥ 90 % (≥ 75) |
| | order completion (completed vs cancelled / rejected) | ≥ 90 % (≥ 75) |
| | payment success (pending excluded) | ≥ 95 % (≥ 85) |
| | online riders with a GPS fix in the last 2 minutes | ≥ 90 % (≥ 60) |

- **Score** = average over measured items (ok 100, warning 60, error 0; idle not counted), graded Excellent ≥ 90, Good ≥ 75, Fair ≥ 50, Poor.
- The realtime server is probed once per run and shared with the realtime check.
- **On the development data:** score 48, Poor. Real causes: scheduler not running, queue backlog, 57 % dispatch success. Two test deliveries really waited 4–6 days for a rider.

**Plain-language page** (`AdminSystemDiagnostics.tsx`, wording in `diagnosticsCopy.ts`), written for office staff:
- **Status sentence:** "Your system needs attention: N things to fix", with how many are urgent, and the health score with what the grade means.
- **Things to fix**, numbered, urgent first. Each card has:
  - a plain title (e.g. "Automatic tasks have stopped") and an **Urgent / Fix soon** tag;
  - **who can fix it** (you here / your technical person / a staff decision);
  - **What this means** for tourists, riders and restaurants;
  - **How to fix it**: a plain button such as "Run them once now" or "Free these riders", and/or "Ask your technical person" with the exact server step and a Copy button, and/or the staff decision to make;
  - **Technical details** folded away (the server text).
- **Health measures** with everyday names ("Orders that found a rider", "Riders sharing location"), a one-line meaning, a target, and Good / Needs attention / Not working / No data yet labels.
- **Everything that is working (N)** is collapsed, then recent fixes.
- The fix dialog explains each action in plain words ("Yes, fix it"; permanent actions need "I understand"). Command output is under Technical details.

**Tests:**
- Laravel `SystemDiagnosticsTest` +2: measures against targets (dispatch 75 % warning, median 3.5 min with the scheduled-time start, idle measures, score formula); GPS freshness and payment success rates.
- Frontend `admin-system-diagnostics.test.tsx` rewritten (6): status sentence and score meaning; problems urgent-first with meaning, how-to-fix and who; plain fix flow; permanent action confirmation; working list folded and everyday measure names; the all-clear state.
- **Totals:** Laravel **1,231 passed / 7,994 assertions / 0 failures / 2 skipped**; frontend **120 files / 814 tests passed**; build clean.

## Bansud Admin — System Diagnostics (detect failures, allow-listed fixes) (2026-11-17)

**Where:** Settings → **System Diagnostics** (`/admin/settings/diagnostics`; also System → Diagnostics in the sidebar, and "Diagnostics" on the dashboard's System Health panel). Bansud Tourism Office only (`role:bansud_tourism_office`).

**Backend**
- `SystemDiagnosticsService` and `AdminSystemDiagnosticsController`.
- `GET /api/admin/system/diagnostics` (throttle 30/min); `POST /api/admin/system/diagnostics/fix {action, confirm?}` (throttle 20/min).

**Checks** (18, all from real signals):

| Area | Checks |
|---|---|
| Platform | database latency; background jobs (failed, or waiting over 5 min with no worker); realtime server (`/healthz` on the socket bridge); file storage (storage link, which accepts a Windows junction, and free disk); configuration (PayMongo keys; debug in production); pending database updates (reported, never applied from the page) |
| Automation | scheduler heartbeat; overdue rider offers; deliveries due for dispatch; rider-accepted orders not yet preparing; overdue preparation timers |
| Riders & trips | riders stuck "busy" with no open delivery; a rider with two open deliveries; active food trips whose derived state disagrees with the record, or that skipped a pickup confirmation; READY orders whose items are not ready |
| Payments | refunds waiting on PayMongo for more than 45 min |
| Integrity | latest transaction-integrity verification flagged or blocked |
| Errors | application log errors in the last 24 h, grouped and counted, for the app's own environment only (test runs that write `testing.*` to the same log are ignored) |

- **Backlogs use the scheduler heartbeat:** a backlog is "ok, being handled" while the scheduler ticks (within 180 s) and an **error** when it has stopped.
- **Heartbeat:** a new every-minute `Schedule::call` in `routes/console.php` writes it. Manual fixes never write it.

**Fixes:** a fixed server-side allow-list. Each runs existing canonical code; no new business logic and no rule bypass. Each is written to `activity_logs` as `system_diagnostics.fix`, then the diagnostics run again.

| Action | Runs |
|---|---|
| `run_automation` | the three every-minute commands once |
| `process_offer_timeouts` | `dispatch:process-offer-timeouts` |
| `dispatch_scheduled` | `schedule:dispatch` |
| `advance_preparation` | `orders:advance-preparation` (acceptance gate still applies) |
| `reconcile_refunds` | `payments:reconcile-refunds` (provider-authoritative; never a duplicate refund) |
| `repair_ready_items` | `orders:repair-ready-items --apply` |
| `release_stale_riders` | `RiderDiagnosticsService` repair |
| `resync_trips` | `TripPathDiagnostics` fixes only, never resets |
| `retry_failed_jobs` | `queue:retry all` |
| `clear_failed_jobs` | `queue:flush` (**must be confirmed**) |
| `process_queue` | `queue:work --stop-when-empty`, at most 50 jobs / 20 s |
| `verify_integrity` | `integrity:verify --hours=48` (read-only) |
| `storage_link` | `storage:link` |
| `clear_caches` | `optimize:clear` |
| `acknowledge_errors` | marks the log reviewed |

- `schedule:run` is deliberately not used: sub-minute tasks would hold the web request for up to 60 s.
- **Never auto-fixed** (shown with what a person must do):
  - a rider with two open deliveries (one-active-delivery rule, §4.3);
  - failed transaction integrity (never "fixed" by re-signing);
  - pending migrations (apply by path on the server);
  - missing configuration;
  - a stopped scheduler, socket server or queue worker (the page explains the server command).

**Canonical code touched (visibility / extraction only, no logic change):**
- `ScheduledDispatchProcessor::dueDeliveryIds()` is now public.
- `PreparationStartService::eligibleWaitingOrderIds()` was extracted from `startEligibleWaitingOrders()` (same query).
- Diagnostics count exactly what those commands would pick up.

**Frontend:** `AdminSystemDiagnostics.tsx`:
- overall summary (failures / warnings / healthy, check time, "Problems only" filter, Run diagnostics);
- six area panels, problems first, each check with a status icon, count, expandable details, fix buttons and an Open link;
- a fix dialog that explains exactly what will run (destructive fixes need "I understand");
- a result banner with command output, and recent fixes.

**Verified on the development database** (read-only run; no fixes applied), real findings:
- scheduler not running;
- 90 queued jobs with no worker;
- 1 delivery due for dispatch but stuck;
- pending update `2026_11_10_000001`, reported only and deliberately not applied;
- 2 MySQL connection errors from earlier today.

While building, two false positives were found and fixed: the storage link is a Windows junction, and test-run log entries were being counted.

**Tests:**
- Laravel: new `SystemDiagnosticsTest` (10), covering:
  - every check present and summarised;
  - heartbeat decides whether backlogs are stuck;
  - stale busy rider released through rider diagnostics, with audit;
  - two open deliveries is an error with no fix;
  - READY items repaired by the canonical command;
  - refunds offer reconciliation;
  - failed integrity offers only verify;
  - realtime down;
  - acknowledge, unknown action 422, destructive fix needs confirm;
  - access: 401, and 403 for other roles.
- Frontend: new `admin-system-diagnostics.test.tsx` (4); `admin-navigation.test.tsx` gains the new sidebar entry and Settings tab.
- **Totals:** Laravel **1,229 passed / 7,977 assertions / 0 failures / 2 skipped** (known environment skips); frontend **120 files / 812 tests passed**; build clean.

## Dashboard Header — Readable Colours, Shared by Bansud and Municipal Dashboards (2026-11-17)

- **Problem:** the header text was hard to read. The cover photo showed through an overlay that faded to about 20–40 % on the right, so over a bright photo the white title and the 70–75 %-white secondary text, filters and date line washed out.
- **Fix** (`DashboardHeader.tsx`, used by both `AdminDashboard` and `MunicipalDashboard`):
  - an even forest-green layer (`#0B2416` at 80 %) over the whole header, plus a darker left gradient behind the title. The photo is decoration only.
  - Secondary text is now at least 85 % white, and the live pill and refresh button are solid white text.
  - Worst case, a pure-white photo at the right edge: white text **8.7:1** (AAA), 85 % white **6.8:1** and gold **6.2:1** (AA).
- **Invisible title (follow-up):** the title "Bansud Tourism Dashboard" rendered dark on the dark band. `index.css` gives every `h1`–`h6` the colour `#17201b`, which overrides the white inherited from the header. The `<h1>` now sets `text-white` itself (regression-tested). No other heading in the dashboard sections relies on an inherited colour.
- **Logo fallback:** `DashboardHeader` takes `fallbackLogo`. The Bansud dashboard passes the TrackTour mark (as in the sidebar), so it no longer shows a plain "B" while the office has no uploaded logo.
- **Layout tidy-up in the same component:**
  - identity row: logo, greeting, title, tagline; on the right, a "Live · Updated {time}" pill and refresh;
  - one toolbar: labelled white filter fields (Municipality on Bansud only, Period, custom from/to);
  - the compared periods in readable dates ("Nov 1 – 17, 2026 compared with Oct 1 – 17, 2026"), replacing the raw `2026-11-01 – …` strip.
- **Tests:** `admin-dashboard.test.tsx` and `municipal-portal.test.tsx` now check the new header (title, labelled filters, readable ranges, live pill); new `dashboard-header.test.ts` (range wording). Frontend **119 files / 808 tests passed**; build clean.

## Municipal Portal — Dashboard in the Bansud Dashboard Design, Scoped to One Municipality (2026-11-17)

`/municipal/dashboard` now uses the Bansud Tourism Dashboard's design and figures for the officer's own municipality. It replaces the interim card redesign from earlier the same day.

- **Backend:** new `GET /api/municipal/dashboard/analytics` (`MunicipalDashboardController@analytics`, `role:tourism_office` + `municipal.scope`).
  - Validation matches the admin endpoint: `period`; `custom` needs from/to; at most one year.
  - The municipality always comes from the account; a `municipality_id` in the request is ignored.
  - It calls the new `AdminAnalyticsService::buildForMunicipalOffice()`, which reuses the same sections and the same municipality scoping. A small `periodPayload()` refactor is shared with `build()`.
- **Returned** (municipality-scoped):
  - `overview` (without rider cashouts), `live`, `operations`;
  - `economy`: transaction value, business-owner earnings, rider earnings, provider-confirmed refunds, COD collected, GCash/PayMongo, pending settlements;
  - `trend` (transaction value and transactions only), `popularity` (summary / top / needs help);
  - `opportunities`, with links rewritten to `/municipal/businesses/{id}`.
- **Never returned** (platform-only): TrackTour platform revenue, Bansud operating expenses, net income, platform earnings today/month, rider cashouts and liability, COD remitted, rider cash advances, the all-municipality comparison, system health, Bansud alerts, and the platform-wide activity feed.
- **Frontend:** the page mirrors `AdminDashboard`:
  - header band: municipality logo, "{Name} Tourism Dashboard", period selector, custom range and refresh. There is no municipality picker. The footer line gives the period and the comparison period.
  - Tier 1: a hero card for **tourism transaction value** (business earnings, rider earnings, refunds), six KPI tiles with previous-period change, the attention bar and the indicator line.
  - Tier 2: business popularity & growth, recommendations, and a **Local tourism economy** panel (four headline figures, a one-series transaction-value chart with a table view, a payments/settlements ledger).
  - Tier 3: live operations, applications to review, recently registered businesses, office activity.
  - Queue counts and activity come from the existing `/municipal/dashboard`, so they match the municipal list pages, and the activity feed is municipality-scoped.
- **Shared sections:** `DashboardSections` gained `DashboardLinkContext`, a link mapper; the default leaves admin paths unchanged. The municipal page supplies `toMunicipalPath`, so every shared section opens a municipal page and no `/admin` link appears.
- **Tests:**
  - Laravel: new `MunicipalDashboardAnalyticsTest` (5): own-municipality scoping with previous period; the municipality comes from the account; platform-only keys absent; recommendation links; 401/403 and period validation. `AdminAnalyticsTest` passes unchanged.
  - Frontend: `municipal-portal.test.tsx` dashboard tests rewritten (3): design and scoping with no platform figures; review queues with no `/admin` links; period switch and link mapping.
- **Totals:** Laravel **1,219 passed / 7,913 assertions / 0 failures / 2 skipped** (known environment skips); frontend **118 files / 807 tests passed**; build clean.

## Landing Map — Filter Bar Redesign (2026-11-17)

- The map view's loose pills (All / Tourist Spots / Restaurants / Resorts) and the separate Content button were replaced by one toolbar (`LandingMapFilters`):
  - a **segmented filter** in a white rounded bar: each option has an icon (layers, mountain, utensils, hotel), its label and a **live count** of places in that category;
  - the active option is heritage green with a white count badge;
  - on small screens the bar scrolls sideways instead of wrapping;
  - **Content** (grid icon) on the right switches back to the content view; on phones only the icon shows.
- Filtering logic is unchanged (same discovery groups); `categoryFilter` is now typed (`LandingMapCategory`).
- **Tests:** `landing-map-current-location.test.tsx` +2 (counts, pressed state and filtering; back to content).
- **Totals:** frontend **118 files / 805 tests passed**; build clean.

## Landing Map — One Earth, Town View Centred on the Tourist, Hover Card Flicker Fix (2026-11-17)

- **No repeated / infinite map:**
  - Tiles use `noWrap` inside the world bounds (±85.05°, ±180°), and `worldCopyJump` is off.
  - `maxBounds` = the world with viscosity 1, so panning stops at the edges.
  - The farthest zoom-out is the level that shows **one whole Earth**. It reuses `MapZoomOutLimit`, which gained a `panMargin` prop (default unchanged at 0.15; the landing page passes 0).
  - The old fixed `minZoom={7}` was removed.
- **Default view:** the map opens framing the **whole town of Bansud** (`BANSUD_CITY_BOUNDS` 12.79–12.93 N, 121.36–121.51 E; `fitBounds`, no animation).
  - When the tourist's location arrives, the map centres on their marker at that town-wide zoom, unless they've already dragged the map.
  - This happens once per map. It replaces the module-level "once per session" flag, so it also works after leaving and returning to the page.
  - Without a location, the view stays on the town.
- **Hover card flicker:**
  - Cause: the card was placed 10 px right of the marker point, but a marker's name label starts 18 px right, so the card covered the name. Hovering the name made the card appear under the cursor, which left the card, hid it at once, uncovered the name, and showed it again.
  - Fix: the card is now placed past the marker's full width including its label (`markerSpan`), or to the left of the pin when there's no room. Leaving the card uses the same 150 ms delay as the marker, so moving back onto the marker keeps the card open.
- **Tests:** `landing-map-current-location.test.tsx` +5:
  - no wrap or world copies, world limits and minimum zoom;
  - opens on the town, then centres on the tourist;
  - stays on the town without a location;
  - the card starts after the name label (270 px, not 134 px);
  - card → marker keeps it open.
  - `tourist-explore-food-navigation.test.tsx`: its fake map gained the new map methods (test setup only).
- **Totals:** frontend **118 files / 803 tests passed**; build clean.

## Landing Map — Current Location Focus, "You are here" Pop-up, Map Type Menu (2026-11-17)

- **Focus button:** a round location button in the map's bottom-right corner (`FocusCurrentLocation` in `LandingPage.tsx`).
  - Flies the map to the visitor's location (zoom at least 15) and then opens the marker's pop-up.
  - If the location isn't known yet, it asks the browser first.
  - If access is denied, it shows "Location unavailable. Allow location access and try again." for 3 seconds.
  - Clicks on the corner controls don't pan or zoom the map.
- **Current-location marker:** clicking it shows a pop-up saying **"You are here"**. The marker sits above business markers.
- **Map type:** the always-visible Street / Satellite list (top-right) was replaced by a picture tile with a layers icon, placed **above the focus button** (`LandingMapLayerMenu`).
  - The tile opens a small menu (Street / Satellite, with thumbnails and a check on the current one).
  - The menu closes on choice, outside click or Escape.
  - The thumbnails are shared with the tourist map's `MapLayerTile` (`MAP_LAYER_PREVIEW` export).
- **Tests:**
  - New `landing-map-current-location.test.tsx` (4): pop-up text; focus flies and opens the pop-up; denied-location message; tile above the focus button, menu switches tiles and closes.
  - `tourist-explore-food-navigation.test.tsx`: its Leaflet test stand-in gained `DomEvent` and `Popup`, which the new controls use. Test-setup change only.
- **Totals:** frontend **118 files / 798 tests passed**; build clean.

## Landing Navigation — Search Icon Removed (2026-11-17)

- The round search icon button beside **Login / Sign Up** in the public navigation (`LandingNav`) was removed, together with its `onSearchClick` prop (the hero no longer passes it). The hero search box and the Explore page search are unchanged.
- **Test:** new `landing-nav.test.tsx` (1).

## Public Restaurant Menu — Full Food Item Page on Card Click — IMPLEMENTED (2026-11-17)

- `/explore/food/:id`: a menu card's photo or name now links to **`/explore/food/item/:id`**, a full page. It is the **same food item page tourists see** (`TouristFoodItemDetail`), shown in the public navigation and footer (`LandingFoodItemPage`).
  - The first version used a pop-up window (`LandingFoodItemModal`). It was replaced at the user's request and deleted, along with its test.
- **Public mode:** the page detects the `/explore` path.
  - Restaurant links go to `/explore/food/{business}`; Back goes to `/explore?tab=food`.
  - Add to Cart writes the **guest cart** (`tracktour_landing_cart`, `landing-cart-updated` event), never the tourist cart.
  - **Buy Now** adds the item, then sends the guest to `/login`; the cart carries over at sign-in.
  - The tourist route `/tourist/food/item/:id` is unchanged.
- **Variation lines:**
  - Item page: a variation is saved as its own line ("Tapsilog (Large)", variation price, `variation` field).
  - Guest-cart merge at login (`preferences.ts`): now matches lines on item id **and** name, and keeps `variation` and the restaurant coordinates. Before, a Large line was folded into the plain line at the wrong price.
  - Restaurant page: the card's +/− controls change only the plain line.
- **Data:** the existing public `GET /tourist/food/{offering}`. It also records a de-duplicated offering view for the dashboard's popularity analytics.
- **Tests:** new `landing-food-item-page.test.tsx` (4):
  - the card links to the page, with no dialog;
  - the public links point to the restaurant page and the item goes to the guest cart with its variation;
  - Buy Now sends the guest to sign in;
  - the login merge keeps variation lines separate.
- **Totals:** frontend **117 files / 793 tests passed** before the nav change (+1 nav test after); build clean.

## Explore All Categories — Map View Button and Municipality Filter — IMPLEMENTED (2026-11-17)

- `/explore/categories`: after the category chips, a **municipality filter** (All municipalities + every municipality) and a gold **Map view** button (`/?view=map`, opens the landing map).
- **Filter:**
  - Tourist spots, food, resorts and their counts are filtered by the explore API's existing `municipality_id`.
  - Businesses (from `/map/businesses`) are filtered by municipality name.
  - The choice is kept in the URL (`?municipality=`), and the subtitle names the chosen municipality.
- **Test:** `landing-pages.test.tsx` adds 1 (Map view link, options, URL, API parameter, business filtering). Frontend **115 files / 789 tests passed**; build clean.

## Sign-up Simplified — Role Selection Removed; Business Owner Link in Footer — IMPLEMENTED (2026-11-17)

- **Role selection removed:** `RoleSelectionPage` deleted. The login page's **Create an account** goes straight to tourist registration (`/register?role=tourist`). The old `/role-selection` URL redirects there.
- **Landing footer:** a "Join TrackTour" group stacks **Become a Rider** (`/become-a-rider`, two-phase rider registration) and directly below it **Become a Business Owner** (`/register?role=business_owner`).
- The "Become a Rider" back link goes to the home page.
- **Tests:** new `landing-footer.test.tsx` (1); `login-page.test.tsx` updated for the new link; the role-selection test was removed with the page. Frontend **115 files / 788 tests passed**; build clean.

## Rider Registration in Two Phases; Walk-in Registration Removed — IMPLEMENTED & VERIFIED (2026-11-17)

- **Phase 1 — account and requirements (online):** the rider registers online and submits the application (services, vehicle, license, documents). Status `requirements_review` ("Requirements under review").
  - The Tourism Office **verifies and validates** the requirements (`POST /api/onboarding-office/applicants/{rider}/requirements/verify`, refused while required documents are missing) or **returns them for correction** (`.../requirements/return`, reason required → `requirements_returned`). The rider updates and resubmits.
  - Verified requirements can no longer be changed by the rider.
- **Phase 2 — interview and training:** only after verification is training **scheduled automatically** (earliest open seat, or Pending Schedule), then visit, interview, training, assessment and final approval → eligible.
  - Rider booking, office scheduling and automatic scheduling all refuse an applicant whose requirements are not verified.
- **Removed:** walk-in registration (the office does not register riders). This covers `POST /onboarding-office/walk-ins`, `RiderOnboardingService::registerWalkIn` and the Walk-in tab. The public page offers online registration only; its second card is now **Training locations**, and the offices page explains that interview and training happen there after verification.
- **Tracker:** a new **Requirements verified** stage (shows Under review / Needs correction: reason). Phase headings: "Phase 1 · Application & requirements", "Phase 2 · Interview & training". "Appointment confirmed" is renamed "Training scheduled".
- **Office console:** **Requirements review** filter first (with count); a "Verify requirements (phase 1)" step in the applicant panel (documents and vehicle shown below, Verify / Return for correction); no scheduling before verification.
- **Rider page:** "Requirements under review" banner; returned → office note + **Update and resubmit**; booking only after verification; edit only before verification.
- **Records and notifications:** `rider_approval_records` gets `requirements_verified` / `requirements_returned` decisions; riders are notified on receipt, verification and return; audit-logged.
- **Database:** migration `2026_11_17_000002_add_rider_requirements_verification` adds `rider_details.requirements_verified_at`, `requirements_verified_by` (foreign key to users, set null on delete) and `requirements_remarks`.
  - Applicants who submitted under the earlier flow are backfilled as verified, so existing appointments stay valid.
  - Applied to local MySQL by path (pending `2026_11_10_000001` still not run); verified with `SHOW CREATE TABLE`.
  - Backfill checked: rider 11 verified at submission; riders 5 and 8 (approved before onboarding) are unaffected.
- **Tests:**
  - `RiderOnboardingTest`: 23 tests / 249 assertions. The helper now submits, then the rider's own office verifies. The walk-in test was replaced by the phase 1 flow (review → return with reason → resubmit → verify → training scheduled; nothing schedulable before verification; no change after verification) and by own-office-only verification with the walk-in route gone.
  - The retraining decision history now starts with `requirements_verified`.
  - `rider-onboarding.test.tsx`: 17 tests (entry page reconciled; office verify/return; applicant review and returned states).
  - Regression: Laravel **1,214 passed / 7,870 assertions / 0 failures / 2 skipped** (existing environment skips); frontend **114 files / 787 tests passed**; build clean.

## Admin Rider Profile Page — Clean Layout — IMPLEMENTED (2026-11-17)

- Frontend only (`AdminRiderShow.tsx`, `RiderRecords.tsx`, `RiderVehicleCard.tsx`); same APIs.
- **Hierarchy:**
  1. **Identity header:** photo, name, status badge, summary chips (municipality, current service, vehicle or "No vehicle registered", joined date), with the actions inline — View daily cash receipt plus status actions. This replaces the separate Actions and Quick Info side panels.
  2. **Rider records:** day picker; Status, Deliveries and Earnings cards; COD cash (two-thirds width, figures in four columns) beside Cash out; Recent deliveries.
  3. **Profile & verification:** Personal information (with the municipality picker), Registered vehicle, and License & registration, side by side.
  4. **Documents:** uploaded files in a grid beside the checklist, in one card; then review history in two columns.
- **Fixed:**
  - The action panel checked for `active`, but approved riders have `approved`, so approved riders were offered Approve. Actions now follow the status: pending → Approve/Reject; approved → Suspend; suspended → Reactivate; rejected → Approve.
  - A decorative SVG was absolutely positioned without a positioned parent; removed.
  - Action errors now show in the dialog.
- **Tests:** new `admin-rider-show.test.tsx` (5: header summary and order, actions per status); the records and municipality tests are unchanged and pass. Frontend **114 files / 784 tests passed**; build clean.

## Rider Cash as the Financial Accountability Module; Riders without Cash Controls — IMPLEMENTED (2026-11-17)

- **Riders** (`/admin/riders`, tabs): **Rider accounts** | **Fare configuration** (`/admin/riders/fares`: food delivery fee and ride-hailing fares, one Save).
  - The duplicate **COD Cash Advance** card (`RiderCashAdvanceCard`, a second place to issue cash) was removed with its test.
  - Riders links to Rider Cash and to Applications & onboarding.
- **Rider Cash** (`/admin/rider-cash`):
  - **Date history:** ◀ date ▶, Today. Past dates are read-only; cash can be issued only today.
  - **Policy panel:** says exactly why remittance recording is off (no approved effective date / legacy-policy date / invalid date). It lists what is **available now** (issue advances and top-ups, view receipts and COD collections, verify COD purchase expenses) and **not available yet** (record unused cash returned, record COD remittances, verify and close reconciliations). The restriction itself is unchanged.
  - **Overview tiles:** Advanced (advances + top-ups), Outstanding cash, Active advances, Pending reconciliation.
  - **Rider Cash Records:** per rider, separate figures — Cash issued (incl. top-ups), verified COD purchases, COD collected, unused cash returned, COD remitted (and still due), outstanding office cash — plus reconciliation status (Not yet submitted / Submitted — verify / Reconciled / Disputed / Discrepancy).
  - **Daily operations:** Issue cash (the existing once-only advance form with an idempotency key) and Daily receipt & remittance (returns, remittances and purchase verification live there).
  - **Legend:** "What these figures mean" explains the six records and that COD purchases are never subtracted from customer collections.
- **API (read-only, additive):** `GET /api/admin/cash-advances` rows add `topups_today`, `issued_today` and `day`, from `RiderCashFundService::daySummary()`, which reads the rider's authoritative daily receipt (`buildDailyReceipt`) for the date.
  - `day` fields: cod_deliveries, cod_purchases (verified expenses only), office_cash_used_for_purchases, cod_collections, unused_cash_returned, cod_remitted, cod_remittance_expected/outstanding, outstanding_office_cash, reconciliation_status, remittance_submitted, has_discrepancy, needs_reconciliation.
  - If a receipt cannot be built (ledger conflict), that row reports the error instead of failing the page.
  - No money is moved or recalculated; COD settlement (80/20), the advance flow and the policy gate are unchanged.
- **Tests:**
  - `PurchasingCashFlowTest` overview test extended (now 23 assertions: day figures before and after a full return).
  - `admin-rider-cash.test.tsx`: 6 tests. Reconciled — the form opens from Issue cash and the count reads "1 of 2 advanced on this date". New: separate figures and tile sums, policy available/unavailable lists, read-only history with a dated receipt link.
  - `admin-riders-fares.test.tsx` now renders the Fare configuration tab.
- **Regression (covers this and the ride-vehicle change):** Laravel **1,213 passed / 7,827 assertions / 0 failures / 2 skipped** (existing environment skips); frontend **113 files / 779 tests passed**; build clean.
- **Ride-vehicle follow-up:** four more suites (`DispatchNoRiderRetryTest`, `RiderStayOnlineForTripTest`, `TouristTransportRouteContractTest`, `TransportRideNotificationsTest`) had riders with no vehicle or `'Motorcycle'` capitalised. They were reconciled the same way (registered lowercase vehicle; the route contract registers one offline rider per ride vehicle).

## Ride-Hailing Vehicle Types from Registered Rider Vehicles — IMPLEMENTED (2026-11-16)

- **Rule source:** `App\Services\RideVehicles`.
  - Rider vehicles: motorcycle, tricycle, car, van, **bicycle** (new).
  - Ride-hailing vehicles: motorcycle, tricycle, car, van. **A bicycle is food delivery only.**
- **Bookable types:**
  - A tourist can book a type only while at least one approved, ride-hailing-eligible rider has it registered (`RideVehicles::bookable()`).
  - `POST /tourist/transport/estimate` now returns `vehicle_types` (available, riders registered, riders online), with `fares` only for bookable types.
  - New `GET /tourist/transport/vehicle-types`.
  - `BookTransportRequest` refuses an unbookable type (422 "No registered ride-hailing rider uses this vehicle type yet").
- **Dispatch (defect fixed: the booked vehicle was never matched):** a ride is offered to, listed for, and accepted by only a rider whose registered vehicle is the booked type.
  - Targeted candidates and `dispatchToNearest` (new `nearestForDelivery`, a widened pool for rides, signature of `findNearestAvailableRiders` unchanged).
  - Radar fallback (`wrong_vehicle` exclusion).
  - Rider board `forService`.
  - The authoritative acceptance gate `validateRiderAcceptance`.
  - `SmartDispatchService` is unchanged.
- **Eligibility:** `User::scopeEligibleForService('transport')` / `isEligibleForService('transport')` also require a registered ride vehicle. This affects going online, switching service and dispatch. Riders now get a specific message ("A bicycle can be used for food delivery only…" / "…ask the Tourism Office to record your vehicle").
- **Onboarding:**
  - The application and walk-in forms accept a bicycle, refuse a bicycle with ride-hailing (422) and need no plate, driver's license or OR/CR for a bicycle (`missingDocuments`, document `required` flags).
  - `eligibleServices`, the final decision and quick approve never approve ride-hailing for a vehicle that can't carry passengers. Quick approve's default excludes it.
  - Fixed: a bicycle application without a plate crashed (undefined key).
- **Tourism Office:** new `PUT /api/admin/riders/{rider}/vehicle` (type, plate (not for bicycles), make, model, year; refused while the rider is on a trip; audit-logged). Changing a ride-hailing rider to a bicycle moves them to food delivery and offline.
  - `UserResource` now exposes `vehicle_type`, `vehicle_plate`, make, model, year, `can_ride_hail`, `license_number`, `license_expiry`. The admin rider page's vehicle and license fields had always shown "—".
  - New `RiderVehicleCard` (Registered vehicle: view, edit, ride-hailing capability).
- **Frontend:**
  - Booking sheet lists only bookable types with "N online", re-selects an available type, and shows a message and disables booking when none exist.
  - Onboarding form: Bicycle option, Ride-Hailing disabled for a bicycle, plate/license/documents optional.
  - Walk-in form: same guard.
- **Live data note:** approved riders 5 and 8 are on ride-hailing but have **no registered vehicle**, so no type is bookable until the Tourism Office records their vehicles (Riders → rider → Registered vehicle). Rider 11 has a motorcycle but is food-only.
- **Tests:**
  - New `RideVehicleRulesTest` (5 tests / 44 assertions) and `ride-vehicles.test.tsx` (5).
  - Reconciled (AGENTS §12): fixture riders in 6 transport suites now have a registered motorcycle; the contract suite adds one offline registered rider (never dispatched); two onboarding assertions now expect no ride-hailing without a vehicle.
  - Frontend **114 files / 779 tests passed**; build clean. Full Laravel regression is recorded under the 2026-11-17 Rider Cash entry (1,213 passed / 0 failures).

## Bansud Admin — Tourism-Focused Navigation (Merge, Relocate, Remove) — IMPLEMENTED (2026-11-16)

- **Sidebar** (`AdminLayout`):
  - Overview: Dashboard.
  - Live operations: Live Map, Deliveries, Rider Cash, SOS Alerts.
  - Tourism management: Businesses, Users, Riders, Rider Onboarding, Cashouts.
  - Municipality management: Municipalities.
  - Records & analytics: Reports, Audit Logs, Notifications.
  - System: Office Profile, Settings, Security, Backup.
- **Merged as tabs** (new `AdminSectionTabs` with nested routes; definitions in `features/admin/sectionTabs.ts`):
  - Users → All users | **Tourists** (`/admin/users/tourists`).
  - Businesses → Businesses | **Categories** (`/admin/businesses/categories`).
  - Municipalities → Municipalities | **Accounts** (`/admin/municipalities/accounts`).
  - **Settings** (`/admin/settings`): Platform Configuration (was Configuration), Access Control (was Roles), Document Verification (was OCR Settings), Security, Data Backup.
  - The sidebar's Security and Backup items open the matching Settings tabs. The Settings item is highlighted only for the first three tabs.
- **Removed:** POS & Sales. The sidebar item, route and `AdminPosSales.tsx` page are gone; municipality-wide transaction figures live on the Dashboard and in Reports. The read-only `/api/admin/pos/sales*` endpoints and their tests (`AdminPosSalesApiTest`) were kept and are unused by the UI.
- **No functionality removed:** each moved page is unchanged inside its tab. The old URLs (`/admin/tourists`, `/business-categories`, `/municipality-accounts`, `/roles`, `/system/config|ocr-settings|security|backup`, `/pos` → Reports) redirect. Dashboard links and the analytics alert link now point at the new locations.
- **Roles:**
  - Bansud lead admin: all of the above.
  - Municipal accounts: unchanged; their own portal has no municipality-administration controls.
  - A separate system-wide Super Admin role does not exist yet. The Bansud admin currently holds the system settings.
- **Tests:** new `admin-navigation.test.tsx` (13 tests: sidebar groups and order, removed items absent, tabs and active state, Settings default tab, 9 old-URL redirects); `admin-layout.test.tsx` updated. Frontend **113 files / 774 tests passed**; build clean. Backend analytics and POS suites pass (15 tests / 122 assertions).

## Bansud Admin — Live Tours Removed (2026-11-16)

- Removed the **Live Tours** feature from the Bansud admin:
  - sidebar item (`AdminLayout`);
  - `/admin/live/tours` route and `AdminLiveTours.tsx` page;
  - `GET /api/admin/live/tours`, which was a stub that always returned an empty list (`AdminLiveController::tours`).
- No data, tables or tests depended on it. Admin route suites pass (36 tests / 124 assertions); the frontend admin tests pass and the build is clean.

## Bansud Admin Deliveries — Bansud Delivery Record — IMPLEMENTED (2026-11-16)

- **`GET /api/admin/live/deliveries`** (`AdminLiveController::deliveries`, read-only, Bansud admin only) is now the **delivery record of Bansud**:
  - **Food:** the order's restaurant, or any restaurant of a multi-restaurant order, is in Bansud.
  - **Ride-hailing:** the trip has no restaurant, so it belongs to its rider's municipality.
  - Other municipalities' deliveries are excluded.
- **Previously** it listed only in-progress deliveries of every municipality. It also returned raw `Delivery` models, so the page's order number, customer and rider columns were blank (fixed).
- **Record:**
  - `bucket` = active (default; anything not delivered/completed/cancelled, including deliveries still waiting for a rider) | completed | cancelled | all, with counts per bucket.
  - Filters: `search` (order no., customer, rider, address), `type` (delivery | transport), `from`/`to` (Philippine dates), pagination.
  - Rows include order, customer, restaurants, rider and phone (from the profile), route, distance, fee, total, purchasing cash and COD purchases, timestamps.
- **Page:** "Bansud Deliveries" with Active / Completed / Cancelled / All tabs (counts), filters and pagination. Only the Active tab auto-refreshes (10 s). Issue Cash and Diagnose are kept.
- **Unchanged:** `issue-purchasing-cash` and trip diagnostics endpoints.
- **Tests:** `AdminDeliveryRecordTest` (3 tests / 20 assertions: Bansud-only scope including multi-restaurant and ride-hailing, buckets and counts, search/type/date filters, admin-only) and `admin-deliveries.test.tsx` (2 tests). Regression: Laravel **1,208 passed / 7,766 assertions / 0 failures / 2 skipped** (existing environment skips); frontend **112 files / 762 tests passed**; build clean.

## Bansud Tourism Dashboard — Visual Hierarchy & Horizontal Layout — IMPLEMENTED (2026-11-16)

- Frontend only; same `/admin/dashboard/analytics` data.
- **Tier 1 (what matters now):**
  - One high-emphasis hero card: platform revenue for the period, its change vs the previous period, net income, gross transactions and today's earnings.
  - Six calm white KPI tiles beside it: businesses, users, deliveries, ride-hailing, bookings, and a gold-tinted cashouts tile.
  - A "Needs attention today" bar listing only the open items, with the clear checks summarised.
  - A quiet one-line indicator row.
- **Tier 2 (decisions):** numbered section headings ("Business popularity & growth", "Finances") introduce the popularity table, growth opportunities and the financial overview. Panel titles are now h3, one level below.
- **Tier 3 (supporting detail):** "Operations & records" uses compact panels (smaller titles, tighter padding, muted icons). The four bright operations tiles became quiet white cells.
- **No long vertical panels:**
  - Growth opportunities: a 4-column card grid.
  - Finances: full-width chart, with earnings and cashouts in a horizontal strip.
  - Live activity: a horizontal tile strip.
  - Municipalities: a 4–5-column grid.
  - Recent activity: a 3-column grid.
  - System health: a single row of four.
  - The separate alerts panel was replaced by the attention bar.
- Tests: `admin-dashboard.test.tsx` now has 7 tests (new: hierarchy — single hero, attention-only-open, h2 sections in order, panels at h3, zone order). Frontend **111 files / 760 tests passed**; build clean.

## Bansud Tourism Dashboard — Municipality Management & Business Intelligence Center — IMPLEMENTED (2026-11-16)

- **Purpose:** the Bansud admin dashboard answers three questions: how the municipality is doing financially and operationally, which businesses are popular or need help, and what needs attention today. Every figure comes from database records; there are no sample numbers.
- **API:** `GET /api/admin/dashboard/analytics` (`AdminAnalyticsService`, read-only; Bansud admin only).
  - Parameters: `period` = today | yesterday | this_week | this_month | this_year | custom (`from`/`to`, at most one year), plus an optional `municipality_id`.
  - Periods are Philippine calendar periods, each compared with the previous equivalent period (e.g. Nov 1–18 vs Oct 1–18). Real-time figures are separate and refresh every minute.
  - Local-day grouping is done in PHP, so results are identical on MySQL and SQLite.
- **Sections:** overview (businesses active/pending/suspended, users and online now, deliveries, ride-hailing, bookings, cashouts, riders, owners, pending approvals), live activity, daily operations, financial overview, trend, popularity, Tourism Growth Opportunities, municipality statistics, alerts & approvals, system health, recent activity.
- **Money is kept in separate buckets.** Order totals are never reported as TrackTour income:
  - gross transaction value = completed orders + completed bookings;
  - platform revenue = `order_settlements.platform_amount` (the single settlement ledger, so COD's 80/20 split is not counted twice);
  - business-owner earnings = `restaurant_amount`; rider earnings = `rider_earnings`;
  - refunds = provider-confirmed (`succeeded`) only;
  - operating expenses = new `platform_expenses`; net income = platform revenue − operating expenses;
  - cashouts: requested / approved / completed, plus open liability;
  - pending settlements: completed orders with no settlement row;
  - COD collected and COD remitted (verified reconciliations only);
  - rider cash advances; PayMongo gateway transactions.
- **Popularity uses real engagement, not bookings alone.**
  - New `business_engagement_events`, recorded by `BusinessEngagementRecorder` on the public business profile (`/tourist/explore/{business}`) and offering (`/tourist/food/{offering}`) endpoints.
  - A unique `(business, type, viewer, Philippine day)` index plus `insertOrIgnore` means reloads don't inflate counts. Owners, offices, admins and riders are not counted, and a recording failure never breaks the page.
  - Signals: profile/offering views, favorites, inquiries (`chat_rooms`), bookings, completed transactions (multi-restaurant aware), reviews and rating.
  - Classes: high popularity / growing / average / low visibility / declining (−25% vs the previous period).
  - Recommendations: campaign for declining businesses; review pricing and information when there are many views but conversion is under 2%; feature low-view businesses; feature businesses rated 4.5+; ask owners with no updates in 90 days to refresh content; promote upcoming `tourism_events`.
- **Operating expenses:**
  - `GET/POST /api/admin/platform-expenses` and `DELETE /api/admin/platform-expenses/{id}`, admin only; amounts must be positive and dates can't be in the future.
  - Every record and delete is audit-logged.
  - Recorded from a "Record expense" dialog on the dashboard.
- **System health:** database round-trip time; PayMongo configured and when the last payment was paid; age of the latest rider GPS fix; failed jobs in the last 24 h.
- **Frontend:** `AdminDashboard.tsx` plus `features/admin/components/dashboard/{types.ts,DashboardSections.tsx}`.
  - Scenic header with period and municipality filters (including a custom range), the previous-period comparison and refresh.
  - KPI cards (gold cashout card) and a 7-indicator strip.
  - Popularity table (most popular / needs support) with Growth Opportunities.
  - Financial overview with the revenue-vs-expenses chart, a cashout panel and the full financial category list.
  - Daily operations, live activity, municipality share, alerts, activity, system health. Every metric links to its management page.
- **Chart:** platform revenue vs operating expenses in the same peso unit on one axis. Colours #257347 / #D99A00 were validated with the dataviz checker (all checks pass). The gold's surface-contrast warning is relieved by the legend, tooltips and a visible Chart/Table toggle. Gross value and transaction counts appear in the tooltip.
- **Database:**
  - Migration `2026_11_17_000001_create_business_engagement_and_platform_expenses` was applied to local MySQL by path (pending `2026_11_10_000001` still not run).
  - Verified with `SHOW CREATE TABLE` (unique `bee_unique_daily_view`, foreign keys).
  - A rolled-back live probe inserted 1, then 0 for the same viewer and day, then 1 for the next day; no rows were left.
- **Tests:**
  - `AdminAnalyticsTest`: 6 tests covering previous-period ranges and custom/invalid periods; money buckets (GTV vs platform revenue vs net income, provider-confirmed refunds, cashout states, settlement backlog); deduplicated views that exclude staff; popularity classes and recommendations; municipality filter and share; expense CRUD, validation, audit and role checks.
  - `admin-dashboard.test.tsx` was rewritten (6 tests).
- **Regression:** Laravel **1,205 passed / 7,746 assertions / 0 failures / 2 skipped** (existing environment skips); frontend **111 files / 759 tests passed**; build clean.
- **Deferred:** no product-level analytics page yet (per-offering views are stored); no business-side cashouts (only rider payouts exist); scheduler heartbeat not monitored; drill-down filters depend on what each management page already supports.

## Bansud Tourism Office Dashboard — Oversight Redesign — IMPLEMENTED (2026-11-16)

- **API (read-only, additive)** on `GET /api/admin/dashboard` (`AdminDashboardController::overview()`):
  - `today` and `trend`: orders and provider-confirmed revenue (`payments.status = paid`, dated by `paid_at`, else `updated_at`) for the last 7 Philippine days. Grouping by local date is done in PHP, so it is identical on MySQL and SQLite.
  - `municipalities`: businesses, riders, pending (businesses + rider applicants) and whether an active municipal office account exists. Bansud comes first.
  - `onboarding`: Bansud's own rider applicants, for-final-approval and pending-schedule.
  - `recentActivity`: the latest 6 audit-log entries.
  - `stats.riders_active` = online + available + busy. The existing `riders_online` is unchanged.
  - No money or state is written; the existing keys are unchanged.
- **Dashboard (municipal portal identity):**
  - Office banner (cover and logo) with an all-time totals strip.
  - Today tiles: orders, revenue, active deliveries, riders on duty.
  - **Orders, last 7 days** bar chart: one series in heritage green, validated with the dataviz palette checker (all checks pass on the light surface). Revenue sits in the tooltip and the header, never on a second axis, with a screen-reader table copy.
  - **Needs attention:** verifications, owner reviews, Bansud riders for final approval, applicants waiting for a schedule, municipalities without an office account.
  - **Municipalities at a glance** table and **Recent activity** timeline.
  - Recent registrations and businesses (5 each).
- **Tests:**
  - New `AdminDashboardOverviewTest`: 3 tests / 27 assertions (Manila-day grouping at the UTC boundary, paid-only revenue, municipality rows, Bansud-only onboarding, riders on duty, activity, admin-only access).
  - `admin-dashboard.test.tsx` was rewritten (5 tests).
  - Regression: Laravel **1,199 passed / 7,692 assertions / 0 failures / 2 skipped** (existing environment skips); frontend **111 files / 758 tests passed**; build clean.

## Bansud Admin Portal — Same Design as the Municipal Portal — IMPLEMENTED (2026-11-16)

- **Shell:** new `features/admin/components/AdminLayout.tsx` replaces `DashboardLayout theme="admin"` for `/admin/*`. It has the Municipal portal identity:
  - dark forest-green sidebar (#0F2E1D) with Banana Gold active bar and badges;
  - warm white workspace (#FAF7F0), Poppins type;
  - sticky header with the office name and date, and an account menu (Office Profile, Logout);
  - a mobile drawer.
- **Sidebar header:** keeps the TrackTour mark ("TrackTour · Tourism Admin", Bansud).
- **Navigation:** regrouped into Live operations, Management, Municipalities, Records and System. Users shows a gold badge for accounts awaiting verification. The footer reads "overseeing N municipalities".
- **Content:** lazy admin pages still load inside a `Suspense` skeleton; content max width is 1440 px so maps and POS keep their room.
- **`DashboardLayout`** is unchanged for the other roles. The `adminSections` list and the now-unused icon imports were removed from `App.tsx`.
- **Dashboard:** municipal-style office banner (office cover photo, or the forest gradient, plus the office logo or the TrackTour mark), a "N to review" gold pill and a Rider onboarding action. The municipal palette is applied to the cards and the highlighted revenue tile.
- **Tests:** new `admin-layout.test.tsx` (3); `admin-dashboard.test.tsx` updated (4). Frontend **111 files / 757 tests passed**; build clean.

## Bansud Admin Dashboard — Clean Redesign — IMPLEMENTED (2026-11-16)

- Frontend only (`AdminDashboard.tsx`); same `/admin/dashboard` API and data.
- Layout:
  - Greeting header (date, "Good morning, Bansud Tourism Office") with quick links to Rider onboarding and Reports.
  - Four key-figure tiles: gross revenue highlighted, orders, active deliveries, riders online of registered.
  - A **Needs attention** card that sums pending verifications and owner reviews and links to Bansud rider applicants.
  - Users by role, sorted largest first, drawn in a single hue (magnitude, not identity) instead of six colours.
  - A compact overview strip (users, businesses, owners, approved owners, municipalities).
  - Recent registrations and businesses as clean lists (initials, status, date, "View all") replacing the wide tables.
- The eleven equal stat cards and the decorative backdrop were removed.
- Tests: new `tests/ui/admin-dashboard.test.tsx` (3 tests). Frontend **110 files / 753 tests passed**; build clean.

## Rider Onboarding — Quick Approve for Presentation — IMPLEMENTED (2026-11-16)

- **Purpose:** approve a test rider during the capstone presentation without recording the interview, training and assessment.
- **Switch:** `config('rider_onboarding.quick_approve')`, env `RIDER_ONBOARDING_QUICK_APPROVE`, **default `true`**. Set it to `false` for real operations; the endpoint then returns 403 and the button is hidden.
- **Endpoint:** `POST /api/onboarding-office/applicants/{rider}/quick-approve` with optional `services[]` (defaults to the requested services; services the rider did not apply for → 422).
  - It goes through the same `approveServices()` path as the final decision, now shared with `decide()`: per-service `rider_service_eligibilities`, active appointment completed, `application_status` `approved`/`partially_approved`, a `rider_approval_records` row with remarks "Quick approval (presentation/demo) …", activation via `AccountModerationService` (rider review, audit log) and the rider notification.
  - It still respects the per-municipality rule (another municipality's applicant → 404) and office roles only.
  - It creates a `rider_details` row for test accounts that lack one.
- **UI:** a yellow "Quick approve (presentation)" box in the applicant panel for pending applicants, with service checkboxes and an **Approve rider now** button.
- **Tests:** `RiderOnboardingTest` is now 22 tests / 201 assertions (3 new: chosen services and partial approval, default all services without an application, switched off / other municipality / non-office roles). Frontend `rider-onboarding.test.tsx` has 14 tests (2 new).
- **Regression** (including the per-municipality change below): Laravel **1,196 passed / 7,665 assertions / 0 failures / 2 skipped**; frontend **109 files / 750 tests passed**; build clean.

## Rider Onboarding — Strictly Per Municipality — IMPLEMENTED (2026-11-16)

Rule: a rider trains with the Tourism Office of the municipality they registered in. Only that office can see or decide them. A rider cannot register in Bansud and train in Bongabong.

- **Decision:** this supersedes the phase-1 "Bansud admin passes `municipality_id`" behaviour for onboarding. The Bansud office runs Bansud's onboarding only, like every municipal office.
- **Backend:**
  - `OnboardingOfficeController::office()` always resolves the home municipality (Bansud) for `bansud_tourism_office`. Any other `municipality_id` returns 403 on all office endpoints, reads and writes.
  - Applicants from other municipalities return 404 (unchanged `assertCovered`).
  - `AdminRiderController::approve|reject` now return 403 for a *pending* rider of another municipality, so the admin rider directory can't bypass that office's onboarding. Approved-rider governance (suspend/activate) is unchanged.
  - `updateMunicipality` returns 422 while a rider has a submitted application and is still pending, so a rider can't be moved mid-onboarding.
  - Existing guards verified by tests: a rider (or their office) can't book or reschedule into another municipality's session (422). Riders can't change their own municipality (the profile update keeps the registered municipality).
- **Frontend:** the municipality picker was removed from `/admin/rider-onboarding`; the page shows "Bansud riders only". `RiderOnboardingOffice` no longer takes a `municipalityId`; the server resolves the office from the signed-in account.
- **Tests:**
  - `RiderOnboardingTest` is now 19 tests / 178 assertions. New tests cover: the Bansud office can't see, list, act on or change availability for another municipality's applicants (including the admin approve/reject bypass); and an applicant can't train outside the registered municipality (rider booking, office reschedule, admin municipality move).
  - The old assertion that the Bansud admin could read Gloria's availability was reconciled; it encoded the superseded behaviour.
  - Frontend `rider-onboarding.test.tsx`: 12 tests.

## Rider Onboarding Phase 2 — Automatic Scheduling, Availability, Final Evaluation, Per-Service Eligibility — IMPLEMENTED & VERIFIED (2026-11-16)

Supersedes the "office posts sessions" and "activate" parts of the phase-1 entry below.

- **No second email verification for riders.** Rider registration already verifies the email with the OTP. The OTP is now bound to the email it was sent to (`OtpService`). Registration rejects a code used with a different email. A rider whose code matches gets `email_verified_at` at registration and goes straight to `/rider/onboarding`.
- **Automatic scheduling.** The office no longer posts sessions.
  - `RiderOnboardingService::ensureSessions` generates sessions from `config/rider_onboarding.php`: slot times 08:00–15:00, capacity `RIDER_ONBOARDING_CAPACITY` (default 5), Mon–Fri, lead 1 day, horizon 21 days. It skips unavailable dates and is idempotent (`insertOrIgnore` on unique `(municipality_id, starts_at)`).
  - Submitting the application auto-books the earliest open seat (`booked_by = NULL`, shown as "scheduled automatically").
  - If no seat exists, the application becomes `pending_schedule` and the rider is notified once. Waiting riders are booked automatically when a date becomes available.
  - Riders may still choose another open time.
- **Availability calendar (office).** `rider_training_availability` stores one row per municipality and date: `trainer_available`, `interviewer_available`, notes. A date is schedulable only when both are available; dates without a row are available on work days.
  - `PUT /onboarding-office/availability/{date}` closes or reopens that date's sessions. It **never moves confirmed appointments**: it returns the affected applicants, and the UI shows a warning.
  - The office then confirms `POST /onboarding-office/affected/reschedule`, which moves affected appointments to the next open seats and notifies each rider. Riders who can't be placed become `pending_schedule`.
  - Past dates are refused (422).
- **Final evaluation.**
  - The interview records a four-item requirements checklist; it can pass only when every item is verified.
  - The training assessment records items: orientation, safety, navigation/GPS and practical, plus delivery procedures for food and passenger procedures for ride-hailing (only the requested services' items are required).
  - The assessment never activates the rider; it sets `for_final_approval` or `needs_retraining`.
  - `POST /onboarding-office/applicants/{rider}/decision` takes `approve` (with `services[]`, restricted to services whose items passed), `reject` (reason required, seat released) or `return` (reason required → `needs_retraining`).
  - Every decision writes `rider_approval_records` (decision, services, remarks, decided_by, decided_at), notifies the rider and is audit-logged.
  - Approval goes through `AccountModerationService`.
- **Application status** (`rider_details.application_status`) is separate from `account_status`: `pending_review`, `appointment_scheduled`, `pending_schedule`, `under_verification`, `interview_completed`, `training_completed`, `for_final_approval`, `approved`, `partially_approved`, `rejected`, `needs_retraining`.
- **Per-service eligibility is enforced on the backend.** `rider_service_eligibilities` is unique on `(rider_id, service)`, with status `approved | not_eligible`.
  - `User::scopeEligibleForService` / `isEligibleForService` are applied in `NearestRiderService` (nearest and COD candidate queries, and the authoritative acceptance gate), in `RiderController::toggleAvailability` (going online in a service you're not approved for → 403) and in `switchService` (403).
  - Riders with no eligibility rows (approved before onboarding existed) keep access to all services, so existing dispatch behaviour is unchanged. `SmartDispatchService` was not modified.
- **Removed endpoints:** `POST/DELETE /onboarding-office/schedules`, `days/{date}/close|reopen`, `applicants/{rider}/activate|reject` (replaced by availability and decision). `PATCH /schedules/{id}` stays for capacity only.
- **Notifications** use the app's own `notifications` table (`type = rider_onboarding`). Notices appear on the rider tracker.
- **Frontend:**
  - Office console tabs: Appointments, Training availability, Applicants, Walk-in.
    - Training availability has a month calendar, summary cards, trainer/interviewer toggles with notes, an affected-appointments warning and "Reschedule all".
    - Applicants has filters for final approval, pending schedule and needs retraining.
    - The applicant panel has the checklist interview, attendance, an itemised assessment, and a final evaluation with per-service approve checkboxes (disabled for services that did not qualify), Approve / Return / Reject.
  - The rider tracker shows the application-status chip, the pending-schedule banner, the needs-reschedule banner, the "scheduled automatically" note and notices.
- **Database:** migration `2026_11_16_000001_add_rider_onboarding_availability_and_evaluation` was applied to local MySQL by path (pending `2026_11_10_000001` still not run) and verified with `SHOW CREATE TABLE`.
- **Tests:**
  - `RiderOnboardingTest` was rewritten: 17 tests / 157 assertions, covering auto-booking, pending schedule, availability that never moves bookings, office-confirmed reschedule, capacity, the checklist and itemised assessment, per-service approval, reject/return reasons, dispatch/online/switch eligibility and municipality scope.
  - `RiderRegistrationOtpTest` gained 2 tests (email bound to OTP).
  - Frontend `rider-onboarding.test.tsx` has 12 tests (was 7).
  - Also fixed a pre-existing unhandled rejection in `tourist-checkout-401-keeps-session.test.tsx`: its api mock lacked `API_BASE_URL`, which `logout()` reads.
- **Regression:** full Laravel suite **1,191 passed / 7,621 assertions / 0 failures / 2 skipped** (existing environment skips). Frontend **109 files / 748 tests passed, 0 errors**; production build clean (only the existing chunk-size warning).
- **Deferred:** no SMS/email reminders; holidays must be marked unavailable manually; capacity per session is a single config default plus a per-session `PATCH`; no UI to revoke an individual service eligibility after approval.

## Rider Onboarding (Grab-style) — IMPLEMENTED (2026-11-16)

- **Policy change:** new rider registrations are now `pending_review` (previously auto-approved), in both `Api\AuthController::register` and the legacy web `RegisteredUserController`. A rider becomes `approved` only through onboarding activation, or the existing direct approve in the admin/municipal rider pages. Existing riders are unchanged. Pending riders get 403 on `POST /rider/availability/toggle` when going online. Dispatch already required `approved`.
- **Flow:** register (step 1 of 4) → application: services (food and/or transport), vehicle, license, documents (steps 2–3) → book a Tourism Office slot (step 4) → tracker with seven stages: submitted, appointment, visit (check-in), interview & document verification, training attendance, assessment, activation.
- **Schema** (migration `2026_11_15_000001_create_rider_onboarding_tables`):
  - `rider_details` gains `requested_services` (json), `application_reference` (unique, `TT-RIDER-{year}-{id5}`) and `application_submitted_at`.
  - New `rider_training_schedules`, unique `(municipality_id, starts_at)`.
  - New `rider_appointments`, where `active_rider_id` is unique: it equals `rider_id` while the appointment is booked or checked in and is NULL otherwise, so the database allows one active appointment per rider.
  - New `rider_interviews`, `rider_training_attendance` and `rider_training_assessments` (append-only history).
- **Real capacity:** a seat is claimed with a conditional atomic `UPDATE … SET booked_count = booked_count + 1 WHERE booked_count < capacity AND status = 'open' AND starts_at >= …`; zero rows means 409 "slot full". Rebooking claims the new seat, then releases the old one in the same transaction. Cancel and reject release the seat. A no-show keeps it (the session has passed). Capacity can't be set below `booked_count`, and a session with bookings can't be deleted (close it instead).
- **Order is enforced** in `RiderOnboardingService`: interview needs check-in, and passing it needs documents verified; attendance needs a passed interview; assessment needs attendance; activation needs a passed assessment. Activation and rejection go through `AccountModerationService` (rider reviews, notifications, audit log). Every office action is audit-logged with the municipality prefix.
- **Scope:** applicants book only at their own municipality's office. Office endpoints live at `/api/onboarding-office/*` (`role:tourism_office,bansud_tourism_office`). A municipal office works on its own municipality; the Bansud admin passes `municipality_id` (default Bansud). Applicants from other municipalities return 404.
- **Endpoints:**
  - Rider: `GET /rider/onboarding`, `POST /rider/onboarding/application` (multipart, private `local` disk), `GET /rider/onboarding/slots`, `POST|DELETE /rider/onboarding/appointment`.
  - Public: `GET /rider-registration/offices`.
  - Office: schedules CRUD, appointments by date, applicants list/detail, check-in, no-show, interview, attendance, assessment, activate, reject, reschedule, walk-ins (staff create the rider account and can fill a same-day session).
- **Frontend:**
  - Public `/become-a-rider` (Register Online / Walk-in) and `/become-a-rider/offices`. Role selection's Rider option and the landing footer link to it.
  - `/rider/onboarding` handles application, booking (date chips, slot grid with "N slots left" / Full, summary, Confirm) and the tracker (reference, appointment, reschedule/cancel).
  - `RiderOnboardingGate` sends pending or rejected riders from `/rider/*` to onboarding.
  - Staff `RiderOnboardingOffice` (appointments by day, session calendar, applicants, walk-in, applicant panel) at `/municipal/onboarding` and `/admin/rider-onboarding` (with a municipality picker).
- **Database:** migration applied to local MySQL by path, so the unrelated pending `2026_11_10_000001` was not run. Verified with `SHOW CREATE TABLE` (unique `active_rider_id`, unique `(municipality_id, starts_at)`). A live probe in a rolled-back transaction confirmed the capacity claim returns 1 then 0, and a second active appointment is rejected by the unique index. No rows were left.
- **Tests:** `RiderOnboardingTest` (12 tests / 97 assertions) and frontend `rider-onboarding.test.tsx` (7 tests).
- **Regression:** full Laravel suite **1,184 passed / 7,552 assertions / 0 failures / 2 skipped** (existing environment-dependent skips). Frontend **109 files / 743 tests passed**; production build clean.
- **Not built / deferred:** applicants cannot choose another municipality's office; no reminders (SMS or email) before appointments; failed interview or assessment is retried by recording again (no automatic re-booking); the "illustrative availability" disclaimer from the mockup is unnecessary because slots are live inventory.

## Login Page Redesign — IMPLEMENTED (2026-11-15)

- `/login` is now a split screen in the landing style. The left brand panel plays the landing background video (admin Landing Content, falling back to `/assets/tracktour-web.mp4`) under a forest-green overlay, with the TrackTour brand, a "Welcome back to *Oriental Mindoro*" gold headline, four service highlights and the script tagline. The right side has the sign-in card. On phones the brand panel becomes a short banner above the form.
- **Form:** email and password fields with icons, a show/hide password button with an accessible label, Remember me, Forgot password, a green Sign In button with a spinner, and a gold "Create an account" button (`/role-selection`).
- **Unchanged logic:** sign-in, field and server errors, the lockout countdown, guest-preference sync and the post-login redirect are the same as before.
- **Tests:** new `login-page.test.tsx` (4 tests: brand panel and links, successful sign-in redirect, lockout countdown, password toggle). Frontend suite and build pass; headless screenshots checked at desktop and narrow widths.
- The "Remember me" checkbox is still not wired to anything (pre-existing).

## Landing Sub-pages Redesign — IMPLEMENTED (2026-11-15)

- The public pages linked from the landing page now share the new landing look: Explore (`/explore`), All Categories (`/explore/categories`), Municipality (`/explore/municipality/:id`) and the public Restaurant page (`/explore/food/:id`).
- **Shared building blocks** (`frontend/src/pages/components/`):
  - `LandingNav` is the one public nav, used by the home hero and every sub-page. Live Map opens `/?view=map` and About opens `/#about`; the home page handles both.
  - `LandingShell` is a forest-green title band (eyebrow, title, subtitle, back link, optional photo backdrop, extra filters), then warm-white content and the green footer.
  - `LandingItemCard`, `LandingEmpty` and `LandingSpinner` are shared too. Nav, footer and content are aligned at 1400 px.
- **Explore:** search box and municipality filter in the band; segmented tabs. Tab and search are kept in the URL (`?tab=`, `?q=`), with a result count. Cards link to the public detail pages.
- **All Categories:** category chips with counts that jump to each section; up to 8 cards per category with "See all" to the filtered Explore page.
- **Municipality:** the municipality's own photo behind the title, a place count, section chips, and Restaurants / Resorts & Stays / Tourist Spots / More sections.
- **Restaurant page:** moved onto the shell (back link only; it keeps its own cover, logo and name) with brand accents. Its menu, cart and checkout logic is unchanged.
- **Tests:** new `landing-pages.test.tsx` (4 tests). Frontend 107 files / 732 tests passed; build clean. Headless-Chrome screenshots of all four pages checked.

## Landing Page Redesign — IMPLEMENTED (2026-11-15)

- **New top section, built to the provided mockup:** a transparent nav over a full-bleed hero carousel. The nav has the TrackTour logo, Home pill, Explore and Services dropdowns, About, Contact, a search button, and a gold Login / Sign Up button that becomes My Dashboard when signed in. The hero has the headline with a Banana Gold underlined highlight, "Explore. Discover. Enjoy.", the place search, slide dots and arrows, and an "Explore Bansud!" script accent. Five service cards (Tourism & Travel, Food Delivery, Stays & Deals, Ride-Hailing, Live Map) overlap the hero.
- **Popular in Bansud strip** (Restaurants & Food Hub, Resorts & Stays, Attractions & Tours, Ride Anywhere) and a dark-green **footer** with brand, links, office address and the "Let's Explore Bansud Together!" script line.
- **Content stays live:** hero text and the hero background video come from the admin Landing Content (`/landing-content`). The hero uses the background video only; the image carousel, arrows and dots were removed at the user's request. Tile images come from the configured categories. Only "Ride Anywhere" uses a stock photo.
- **Where to Next? / Places to Discover redesign:** new `LandingDestinations` (eyebrow, heading, scroll arrows, snap-scrolling cards) and a restyled `LandingMunicipalityCard`. The card has brand-tone gradient fallbacks with an initial watermark, a "Home of TrackTour" badge on Bansud, "N Place(s) to Explore" or "Coming soon", and an arrow. New `LandingPlaces` has segmented filter tabs and white-body cards with category and rating chips. The cards now link to a page: restaurants open `/explore/food/{id}`, other businesses `/tourist/explore/{id}`, spots `/tourist/destinations/{id}`. New `landing-places.test.tsx` (3 tests).
- Hero search opens `/explore?q=…`. `LandingExplorePage` now filters by name, category or municipality. Live Map opens the existing map view and scrolls to it.
- The "Explore by Categories" card row was removed (Popular in Bansud covers it). Its **Map** and **View all** buttons now sit above the Popular tiles; Map still opens the landing map, View all goes to `/explore/categories`. The map, Where to Next? and place-card sections are unchanged apart from a centered 1400px width.
- **Fixes:** restored `PLACEHOLDER_COLORS`, which a pending edit had removed while the place cards still used it (a card without a photo would have crashed the page). Removed now-unused imports. Added Poppins italic and Kaushan Script to the font link.
- Footer omits Help Center / Terms / Privacy because those pages do not exist yet. The mockup's social icons are also left out.
- **Checked:** headless-Chrome screenshots at desktop (1586 px) and narrow widths. On small screens the login button moves into the mobile menu. New `landing-hero.test.tsx` (7 tests). Frontend 105 files / 725 tests passed; build clean.
- **Known, pre-existing:** the landing map's gated actions read a `token` field the auth store does not have, so a signed-in tourist pressing "Order Food" / "Book" on the landing map is sent to login.

## Admin Sidebar Header — TrackTour Logo Restored (2026-11-15)

- The Bansud admin sidebar header shows the TrackTour logo and name again, even when an office logo is uploaded. The Bansud office logo still appears on the Office Profile page (`/admin/profile`). `DashboardLayout` no longer reads the office profile.
- `admin-profile-entry.test.tsx` now pins the TrackTour logo in the header with and without an uploaded office logo.

## Bansud Admin — Municipality Accounts — IMPLEMENTED (2026-11-15)

- New admin page **Management → Municipality Accounts** (`/admin/municipality-accounts`): every municipal Tourism Office account in one list, with filters (municipality / not assigned / status / search) and counts (accounts, active, suspended, not assigned, municipalities without an active account; Bansud excluded as the home office).
- **Create municipality account:** pick the municipality, then name, office email, mobile and a temporary password. `POST /api/admin/municipality-accounts` reuses the existing per-municipality creation (`storeAdmin`), so the account is `tourism_office`, approved, and bound to `users.municipality_id`. Deleted municipalities are rejected.
- **Remove / Assign & reactivate:** remove uses the existing per-municipality endpoint (scope cleared, suspended, tokens revoked). New `POST /api/admin/municipality-accounts/{user}/assign` gives a removed account a municipality and reactivates it (tourism_office accounts only).
- The municipality detail page and the new page share one `CreateMunicipalAccountModal`.
- **Create User fix:** `StoreUserRequest` required `name`, which the Create User form never sends, so admin user creation failed validation. It now accepts first/last name. Choosing role *tourism office* shows a municipality picker. The backend requires `municipality_id` for that role and stores it on the account and profile, so the account can use the Municipal Portal.
- **Tests:** `AdminMunicipalityAccountsTest` (7 tests / 45 assertions) and one more frontend test in `municipal-portal.test.tsx` (10 total).
- **Regression (covers this and the municipal-portal entry below):** full Laravel suite **1,172 passed / 7,455 assertions / 0 failures / 2 skipped** (existing environment-dependent skips). Frontend **104 files / 718 tests passed**; production build clean.

## Municipal Portal — Own Identity, Documents, Reports, Activity Logs, Profile — IMPLEMENTED (2026-11-15)

- **Direction:** the Municipal Tourism Office portal is now its own local-government experience, not a reduced copy of the Bansud console. New `MunicipalLayout` (dark forest-green sidebar `#0F2E1D`, Heritage Green `#2E8B57`, Banana Gold `#FFD700` accents and pending badges, warm white `#FAF7F0` workspace, Poppins; Poppins 400/500 weights added to the font link). The Bansud admin keeps its existing look.
- **Sidebar (matches the spec):** Dashboard · Business Owners · Businesses · Riders · Tourists · Documents · Reports · Activity Logs · Profile & Settings. Tourism-content links were removed from the municipal sidebar, and the legacy `/tourism-office/*` UI is now Bansud-only.
- **Dashboard:** total business owners, registered businesses, pending business approvals, active riders (online now), pending rider applications, registered tourists, recently registered businesses, pending document verification, applications to review, recent administrative activity. All from `GET /api/municipal/dashboard`, scoped to the account's municipality.
- **New municipal endpoints** (same `role:tourism_office` + `municipal.scope` group): `GET documents` (business document queue by status + rider requirements), `GET reports` (Philippine-local range, ≤ 1 year), `GET activity-logs`, `GET|POST profile` (multipart).
- **Reports math:** item sales = `order_items.subtotal` of completed (`delivered`/`completed`) orders, excluding cancelled/rejected items. The item's business is `COALESCE(order_items.business_id, orders.business_id)`, because single-restaurant orders leave the item column empty. A group checkout spanning municipalities is split, never counted in full. Verified on MySQL: Bansud = ₱5,692 across 4 completed orders (hand-summed match). CSV export is client-side; the daily-orders chart has a table view.
- **Activity logs:** `MunicipalScopeService::activityLogs()` = entries by the municipality's current office accounts plus entries carrying its `[<Municipality> Tourism Office]` audit prefix (history survives an account removal). Bansud can monitor one municipality with `GET /api/admin/audit-logs?municipality_id=`, shown on the municipality detail page.
- **Profile & Settings:** contact details in `tourism_settings` with the municipality's id; logo/cover are the municipality's own `logo`/`cover_photo` (public disk `municipalities/{id}`, old file deleted on replace). Name/district/province stay Bansud-managed. Updates are audit-logged.
- **Platform-settings boundary (spec: municipal = No):** `PUT /tourism-office/landing-content`, tourism category create/delete, required-document CRUD and category-document assignment writes are now `role:bansud_tourism_office` only.
- **Tests added:** `MunicipalPortalSectionsTest` (6 tests / 52 assertions: document queue scoping, activity-log scoping + removed-account history, Bansud per-municipality audit filter, report split of a cross-municipality group checkout + single-restaurant fallback + range limit, profile update isolation + image storage, platform-settings 403). Frontend `municipal-portal.test.tsx` now 9 tests (layout sections + badges, dashboard panels, documents verify, reports table/export, profile multipart).
- **Not verified visually:** a headless screenshot pass was not done (creating a sign-in token for a real dev account was not permitted). Layout correctness rests on the component tests and the production build.
- **Deferred:** scoped tourism content (destinations/events/announcements) for municipal offices — their API still accepts `tourism_office` writes without municipality scoping, but the municipal UI no longer exposes them; municipality active/suspended flag.

## Municipality Portal & Bansud Municipality Management — IMPLEMENTED & VERIFIED (2026-11-15)

- **Model:** Bansud Tourism Office (`bansud_tourism_office`) is the District Super Admin over every municipality. Each other municipality gets its own Municipal Tourism Office account(s) (`tourism_office`) that manage only that municipality's business owners, businesses, riders and tourists. No new role strings, tables or migrations.
- **Scope authority (resolves PHASE2 F-7):** `users.municipality_id`. `MunicipalScopeService` is the single place that defines what a municipality covers (see `docs/PHASE2-ROLES-PERMISSIONS.md`). Tourists have no home municipality; they appear for a municipality once they order from or book with one of its businesses.
- **Municipal API** `/api/municipal/*` behind `role:tourism_office` + new `municipal.scope` middleware (`EnsureMunicipalScope`): `GET dashboard`; business owners list/detail + `approve|reject|suspend|reactivate`; businesses list/detail + `approve|reject|suspend` + document review; riders list/detail + `approve|reject|suspend|reactivate`; tourists list/detail (read-only — tourist accounts stay district-wide). Reject/suspend require remarks. Out-of-scope records return 404 and are left unchanged.
- **One implementation:** approve/reject/suspend logic moved from `AdminBusinessController` / `AdminRiderController` into `BusinessModerationService` and `AccountModerationService`; the admin controllers and the municipal controllers both call them (same status logs, rider reviews, approval requests, notifications, module sync). Municipal actions write the same `ActivityLog` entries prefixed `[<Municipality> Tourism Office]`, so the district audit log shows who acted.
- **Bansud admin:** municipality create/update/delete are now routed (the controller methods existed but were unrouted, and the create request required a nonexistent `region` column while omitting the required `district`). Delete is blocked for Bansud and for any municipality that still has businesses, riders or Tourism Office accounts. New `POST /api/admin/municipalities/{m}/admins` creates a ready-to-use `tourism_office` account bound to the municipality; `DELETE …/admins/{user}` removes its scope, suspends it and revokes all tokens. Index adds search plus businesses/pending/riders/admins counts.
- **Leaks closed:** a `tourism_office` user can no longer open another municipality's private business, KYC or rider documents, nor list/view/change accounts outside its municipality through the legacy `/tourism-office/business-owners` endpoints.
- **Frontend:** new `features/municipal` portal at `/municipal/*` (dashboard with municipality header, KPI cards and review queues; business owners; businesses with document verify/flag; riders; read-only tourists). `tourism_office` now lands on `/municipal/dashboard`; the shared tourism-content pages keep the municipal sidebar for them. Admin Municipalities page gains Add municipality, per-municipality counts, a "no Tourism Office account yet" flag and working pagination (it referenced an undefined page setter). Municipality detail gains a management panel (stats, Tourism Office accounts add/remove, edit, delete).
- **Tests added:** `MunicipalAdminTest` (19 tests: RBAC incl. unassigned/suspended/deleted-municipality officers, dashboard accuracy, owner/business/rider scoping and moderation, document-gated approval, tourist read-only, document and legacy-endpoint leaks), `AdminMunicipalityManagementTest` (7 tests: create/validation/duplicate, update, search + counts, delete guards, admin create → portal access, admin removal revokes access, role guard). Frontend `tests/ui/municipal-portal.test.tsx` (5 tests).
- **Test reconciled:** `VerificationDocumentPrivacyTest` — the two "tourism staff can view" tests now give the office the same municipality as the document. They encoded the pre-scoping behavior the Phase 2 matrix marked as a target gap (F-3).
- **Regression:** full Laravel suite **1,159 passed / 7,358 assertions / 0 failures / 2 skipped** (existing environment-dependent skips; none in the new suites). Frontend **104 files / 713 tests passed**; production build clean.
- **Database:** no schema change. New scope queries were run read-only against the local MySQL `track_tour_db` (7 municipalities; Bansud 1 owner / 1 business / 2 riders / 1 tourist / 8 orders) and returned correct results.
- **Deferred:** scoping of `/tourism-office/*` tourism content and its legacy dashboard/report aggregates; a municipality active/suspended flag (deleting is the only off switch today); per-municipality tourism content ownership.

## Bansud Tourism Office Profile — IMPLEMENTED & VERIFIED (2026-11-13)

- The Admin sidebar's **"Signed in as"** card is now a link. Clicking it opens `/admin/profile` (also reachable from the new **System → Office Profile** nav item), where the Bansud Tourism Office sets its own logo, cover photo, office name, about text, contact email, contact number and office address.
- The office identity is municipal-wide branding, so it is stored in the existing canonical `tourism_settings` key/value store (`municipality_id = null`) — **no new table**. Keys: `office_name`, `office_about`, `office_email`, `office_phone`, `office_address`, `office_logo`, `office_cover`.
- Backend: new `AdminOfficeProfileController` in the `role:bansud_tourism_office` admin group.
  - `GET /api/admin/profile` returns the profile with defaults (`Bansud Tourism Office`, `Municipal Hall, Bansud, Oriental Mindoro`) when nothing has been configured.
  - `POST /api/admin/profile` accepts multipart updates (POST because of image uploads), supports partial updates, clears text fields on empty values, replaces or removes (`remove_logo` / `remove_cover`) images, and never accumulates orphan files: the replaced file is deleted from the `public` disk.
  - Validation: office name required when sent (max 150); about 1000; email valid/max 255; phone 30; address 255; logo JPG/PNG/WebP ≤ 5 MB; cover JPG/PNG/WebP ≤ 10 MB.
  - Every successful update records one `ActivityLog::record('office.profile_updated', ..., ActivityLog::TYPE_SETTINGS)` entry listing the changed fields.
  - Images follow the existing business-logo convention: stored value is `Storage::url($path)` on the `public` disk under `office/logo` and `office/cover`; the frontend resolves it through `toAssetUrl()`.
- Frontend:
  - New lazy page `frontend/src/features/admin/pages/AdminOfficeProfile.tsx` with cover/logo previews, staged uploads, staged removals, compact size guards (5 MB / 10 MB) before upload, sticky save bar with unsaved-changes hint, and success/error alerts. The overlapping logo row is explicitly positioned (`relative z-10`) so the cover block cannot paint over the logo.
  - Shared hook `frontend/src/features/admin/hooks/use-office-profile.ts` (`OfficeProfile`, `OFFICE_PROFILE_QUERY_KEY`, `useOfficeProfile(enabled)`) is used by both the page and `DashboardLayout`, so a saved logo/name appears in the Admin sidebar immediately through the shared React Query cache.
  - `DashboardLayout` (admin theme) shows the uploaded office logo and office name in the sidebar brand block, falling back to the TrackTour mark/name while nothing is configured.
  - The header avatar menu's **Settings** item is now rider-only (it previously always pointed at `/rider/settings`, which is not an Admin route).
- **Tests added:** `tests/Feature/AdminOfficeProfileTest.php` — **11 passed / 73 assertions** (admin-only RBAC including `tourism_office` denial, defaults, save/partial update/clear, logo upload + replacement deletes the old file, cover upload + removal, logo-only removal, invalid mime/size rejection, blank name rejection, audit trail). Frontend: `tests/ui/admin-office-profile.test.tsx` (7 tests) and `tests/ui/admin-profile-entry.test.tsx` (4 tests) — defaults, logo-above-cover stacking, multipart payload contents, staged cover removal, edited contact details, oversized-image guard, server error surfacing, `Signed in as` navigation, office-logo brand, TrackTour fallback, and the non-linked card when no profile route exists.
- **Regression:** full Laravel suite **1,131 passed / 7,149 assertions / 0 failures / 3 skipped** (known environment-dependent skips). Full frontend suite **101 files / 704 tests passed**; `npm run build` clean. The only non-zero vitest signal is the pre-existing unhandled `axios` request in `tests/ui/tourist-checkout-401-keeps-session.test.tsx` (unrelated to this change; reproduces when that file runs alone).
- **Database:** no migration or schema change. `tourism_settings` already existed (`2026_07_10_133433_create_tourism_settings_table`, unique `(municipality_id, key)`), and `storage:link` already exists, so `/storage/office/...` resolves.
- **Deferred:** the `tourism_office` role cannot edit the office profile (intentionally admin-only for now); the profile page is not surfaced to tourists on the public landing pages yet.

## Home Food Menu Item Details — IMPLEMENTED & VERIFIED (2026-11-04)

- The signed-in Tourist Home's Recommended Food cards now open `/tourist/food/item/:id` using the food offering ID, not `business_id`; clicking a dish no longer opens the restaurant detail page. Home's map business detail panel menu cards also open that offering detail page. Existing business/restaurant cards and Tourist Explore business listings retain their prior routes.
- The Tourist Explore Map API now includes each business's menu items that are both available and in the canonical `available` status. The marker panel's Menu tab can display those items, and selecting a card opens that offering's details page with its existing Add to Cart and Checkout actions.
- Each Tourist Explore Map menu card now also has its own **Add to Cart** and **Checkout** buttons. Add increments the existing `food_cart` line; Checkout adds one unit and opens the existing cart page. Both controls follow the business's `is_accepting_orders` state. The map API now provides that state for gating.
- From Tourist Explore, clicking a restaurant still opens its restaurant/menu page; clicking a menu-item card on that page now opens the matching offering's details page. The restaurant page's separate **Add** action and cart behavior remain intact.
- The item detail page continues to show persisted information when present (description, images, variation prices, business context, quantity and calculated item total). Its existing Add to Cart and Checkout actions were left unchanged.
- The current schema has restaurant reviews only; it has no offering-specific review, structured ingredient, or included-item data. The detail page must not present restaurant reviews as reviews of a specific dish or invent missing ingredients/inclusions. Existing variation/add-to-cart behavior remains unchanged.
- **Tests:** full Laravel suite **735 passed / 4,529 assertions / 0 failures / 2 skipped** and full frontend UI suite **30 files / 208 tests passed** at the previous map-menu checkpoint. For map-card actions: focused Laravel Tourist API suite **21 passed / 74 assertions / 1 skipped**, focused UI navigation/cart suite **5 passed**, production frontend build passed, focused Oxlint no errors (two existing hook dependency warnings in `TouristExploreMap.tsx`), and `git diff --check` passed.
- **Database:** no migration or data changes.

## Tourist Food Item Detail Page — IMPLEMENTED & VERIFIED (2026-11-04)

- Every card on the Tourist Food Ordering page (`TouristFood.tsx`) navigates to the dedicated `/tourist/food/item/:id` details page (`TouristFoodItemDetail.tsx`) rather than opening a modal. The existing restaurant page at `/tourist/food/:id` remains unchanged. The item page shows real menu/restaurant data: name, image gallery (primary + up to 2 gallery images with thumbnails), description, price (with strikethrough `compare_price` when present), restaurant info (name/logo/address), preparation time, availability, variation/size options when the offering has them, quantity stepper, and the restaurant's latest three approved reviews under an honest "Restaurant reviews" heading. Sections whose data is absent are hidden — no fabricated ratings, reviews, prices, or add-ons (add-ons have no end-to-end support; the schema field has no readers).
- Backend: the previously unused public `GET /api/tourist/food/{offering}` (`FoodController::show()`) was extended additively (no new route) with gallery images, compare price, preparation time, `has_variations`/`variations[]`, business logo/address, review count, and latest approved reviews. `rating` is normalized to `null` when 0 so clients never render "0.0". Detail 404s now mirror the listing endpoint's visibility rules (only `available` offerings of visible businesses) — safe after the 2026-09-24 status normalization. All pre-existing response keys were preserved, so `RouteModelBindingTest` stays green.
- Ordering actions: **Add to Cart** keeps tourists on the item page; **Checkout** adds the selected item and navigates to the existing cart. The page writes through the existing `localStorage['food_cart']` + `cart-updated` event contract with a stable merge key (offering id + display name, variation price baked into `price` — same pattern as `TouristExploreShow`), so group checkout, `order_items.business_id`, one-canonical-order checkout, restaurant-specific availability/pricing, and existing auth/RBAC are untouched. First available variation is pre-selected, matching the existing explore-page behavior. Card rating badges no longer fall back to a fabricated "4.5".
- **Tests:** focused backend `TouristFoodDetailTest` **6 passed / 30 assertions**; focused frontend item-detail page suite **12 passed**. **Full Laravel suite: 734 passed / 4,524 assertions / 0 failures / 2 skipped** (known SQLite-only skips; backend unchanged in the page-navigation follow-up). **Full frontend suite: 29 files / 204 tests / 0 failures** after the dedicated-page update (ran with `--maxWorkers=1` due to machine memory limits). `npm run build` clean; `npm run lint` reports no new issues from the changed files (three existing unused-variable warnings in `App.tsx` and `TouristFood.tsx`).
- **Database:** no migration was run; no schema or data changes; nothing committed, pushed, or deployed.
- **Deferred (pre-existing defects found during inspection — need separate approval):** (1) variation prices shown in the cart are not charged at checkout — `FoodController::orderFlat`/`GroupOrderService` recompute from base `offerings.price`; (2) `TouristExploreShow.addToCart` merge-key mismatch (variation.id vs variation.name) can create duplicate cart rows; (3) `TouristFoodCart` legacy cart migration drops the `variation` field.

## Tourist Food Delivery Location Confirmation — IMPLEMENTED & VERIFIED (2026-11-04)

- Food-delivery checkout now distinguishes GPS-detected, searched, and manually adjusted pin locations. The map pin can be dragged or repositioned by tapping the map; manually entered address text does not move the pin. Location changes require an explicit confirmation before delivery checkout, and changing the pin or address clears that confirmation.
- Checkout's location map now has Street and Satellite basemaps using the existing OpenStreetMap and Esri tile sources. A top-right Layers icon opens an accessible map-style dropdown, and map-provider attribution is visible.
- Removed the drop-shadow shape from the checkout location pin and suppress Leaflet's background, border, box shadow, and filter using the rendered marker class, preventing a square backdrop on satellite tiles. Other map pins retain their existing appearance.
- GPS readings with accuracy greater than 50 m or missing accuracy are labeled low accuracy and require manual confirmation. Address search, reverse-geocoding, GPS errors, and unavailable geolocation are surfaced in the checkout UI. Stale asynchronous GPS/search/geocoding results cannot overwrite a newer manual selection.
- Service-area feedback compares the reverse-geocoded municipality name with the existing municipality registry. It is explicitly advisory—not an authoritative boundary check—and does not block checkout. Order submission continues to use the confirmed address and coordinates through the existing order APIs.
- **Tests:** the full frontend UI suite passed **192 tests / 0 failures** (28 files) with Street/Satellite map switching; after the Layers dropdown update, focused location tests passed **6/6**. Focused Oxlint and the frontend production build passed. Workspace-wide `tsc --noEmit` still reports diagnostics in other frontend files, but none in the changed location component or test. Laravel tests were not run because no backend code changed.
- **Database:** no migration, import, or database write; existing municipality and barangay records and IDs remain unchanged.
- **Deferred:** authoritative service-area enforcement and persisted location provenance require an agreed service-area source/policy. No barangay boundary data was imported.

## Business Owner COD Restaurant Purchase Tracking — IMPLEMENTED & VERIFIED (2026-11-04)

- Business Owner order list/detail and Payment Tracking now show Tourism Office-funded restaurant purchase status separately from the tourist's payment status. The restaurant purchase becomes **Paid** when its matching `cod_purchases` ledger entry is `purchased` or `collected`; pending or missing purchase entries remain **Awaiting rider payment**. Online payments and non-delivery orders are marked not applicable.
- Purchase data is scoped by both delivery and the current business, including multi-restaurant orders. The purchase timestamp is shown when available. This does not change `orders.payment_status`, COD settlement allocation, or tourist COD collection state.
- **Tests:** full Laravel suite **728 passed / 4,486 assertions / 0 failures / 2 existing environment skips**; focused payment-tracking tests **15 passed / 91 assertions**. Frontend UI suite **183 passed** (26 files); focused owner UI tests **20 passed**; production build clean. Focused UI lint completed with 3 existing unused-symbol warnings in `BusinessOwnerSettings.tsx`.
- **Database:** no schema or migration changes; the feature reads the existing `cod_purchases` ledger. No live database migration or schema probe was needed or performed.
- **Deferred:** none.

## Business Owner Acceptance Settings — IMPLEMENTED & VERIFIED (2026-11-04)

- The Business Owner Visibility page now auto-saves Accept Bookings, Accept Orders, and Accept Walk-ins through an owner-authorized API. Failed saves restore the prior toggle and display an error. New `accepts_orders` and `accepts_walk_ins` columns default to enabled to preserve existing behavior; Accept Bookings uses the existing `accepts_reservation` field.
- Order availability now honors `accepts_orders` through the canonical `Business::isAcceptingOrders()` check used by existing food/group-order flows. The booking directory hides businesses with bookings disabled, and direct booking submission returns 422 when `accepts_reservation` is false. Accept Walk-ins is persisted and returned by the business API; the application currently has no walk-in booking/check-in flow to gate.
- **Tests:** full Laravel suite **726 passed / 4,457 assertions / 0 failures / 2 skipped**; frontend UI suite **181 passed** (26 files); production build clean. Focused acceptance tests: **7 passed / 21 assertions**; acceptance/payment settings UI tests: **12 passed**.
- **Database:** migration `2026_11_04_000001_add_business_acceptance_settings` applied locally and recorded (batch 7). Verified both new columns are non-null `tinyint(1)` with default `1`; `migrate:status` reports the migration as Ran with no pending rows.
- **Deferred:** there is no walk-in check-in/booking workflow, so the saved Walk-ins preference is available to future consumers but cannot yet gate a workflow.

## Email OTP Verification — IMPLEMENTED & VERIFIED (2026-11-03)

- Added authenticated email OTP send/verify endpoints. Laravel generates six-digit codes, stores only a password hash in cache, expires them after 10 minutes, limits sends to once per minute, locks verification after five failures for 15 minutes, and consumes valid codes once before setting `email_verified_at`.
- Tourist, business-owner, and rider registration now lead to the OTP screen. OTP is registration-only; sign-in continues directly through the existing email/password flow without requiring verification. Rider mobile OTP remains separate. Google Sign-In was not added.
- Gmail delivery uses Laravel's existing SMTP configuration. Setup for `johnjobertcalapatia@gmail.com` and the Google App Password requirement are documented in `docs/EMAIL-OTP.md`; no credential was added to the repository. Gmail delivery itself remains unverified until the App Password is configured in the target environment.
- **Tests:** full Laravel suite **715 passed / 4,419 assertions / 0 failures / 2 existing environment skips**; frontend UI suite **167 passed / 0 failures** (25 files); frontend production build clean. Focused email/auth regression: **17 passed / 90 assertions**. OTP UI tests: **2 passed**.
- **Database:** no schema or migration change was needed; `email_verified_at` is existing. No live database migration/probe was performed for this phase.
- **Deferred:** Google Sign-In remains optional and separate; production Gmail SMTP smoke test awaits environment-only App Password setup.

## Railway Production Migration Recovery — VERIFIED (2026-11-01)

- **Root cause (2026-10-31 Railway crash loop):** migration `2026_10_30_000003` let Laravel derive a 71-character implicit foreign-key name (`rider_daily_reconciliation_events_rider_daily_reconciliation_id_foreign`); MySQL rejects identifiers longer than 64 characters (error 1059). MySQL DDL auto-commits, so both `CREATE TABLE` statements persisted but the first subsequent `ALTER TABLE` aborted, leaving `rider_daily_reconciliation_events` with columns and PRIMARY only — no foreign keys, no unique idempotency key, no history index. The migration was never recorded in `migrations`, so every later boot re-ran it and died with error 1050 ("table already exists"), crash-looping the service. Three further migrations carried the same violation class (implicit names of 64, 65, and 76 characters).
- **Migration `2026_10_30_000003` rewritten to be idempotent and repair-capable:** each table is created only when missing; an existing table is never assumed complete — every expected column (`Schema::getColumns`), unique key/index (`getIndexes`, matched by name or an equivalent non-primary definition so a legacy-named equivalent is never duplicated), and foreign key (`getForeignKeys`, matched structurally by columns → referenced table → referenced columns) is verified, only genuinely missing pieces are added back, and everything is re-verified afterwards so a silently skipped statement cannot pass. Nothing is dropped, truncated, or recreated. An existing table missing expected columns aborts with `RuntimeException` and is left untouched; extra columns never trigger refusal (later migrations may legitimately widen a table). Explicit ≤64-char FK names: `rider_daily_recon_event_recon_fk` (`000003`), `rider_daily_cash_move_recon_fk` (`000004`), `rider_daily_recon_corr_recon_fk` (`000005`), `rider_daily_recon_cycle_corr_fk` (`2026_11_01_000001`). Because the repaired `up()` completes normally, Laravel records the migration naturally — no manual migration-record insert is required.
- **Startup scripts hardened:** `docker/start-container.sh` and `docker-test/start-container.sh` now run `php artisan migrate --force --no-interaction --isolated --graceful` (both options verified present in the installed Laravel). `--isolated` serializes overlapping boots/deploys through the cache mutex; `--graceful` keeps a migration error from re-creating the crash loop (warns and exits 0 instead of killing the entrypoint under `set -e`). **Known limitation: `--graceful` masks migration failures — every deploy MUST be followed by `php artisan migrate:status` with zero Pending rows (see docs/DEPLOYMENT.md §7); a non-empty pending list is a deploy-blocking condition.**
- **New regression tests:** `tests/Unit/MigrationIdentifierLengthTest.php` — static scanner over all 209 migrations asserting every implicitly derived and explicitly declared identifier fits 64 characters, plus a meta-test proving the scanner still catches the historical 71-character name. `tests/Feature/RiderDailyReconciliationMigrationRepairTest.php` — repeated-execution idempotence, bare-table repair with pre-existing rows preserved, refusal (and untouched table) on an unrecognized shape. `tests/Feature/MigrationRepairMySqlIntegrationTest.php` — full 209-migration run on a disposable `tracktour_migration_repair_probe` database, exact production partial-state reproduction (FKs + indexes stripped on the probe copy only), structural repair verification, data preservation, repeat-run no-op, and all constraint names ≤64 characters; skips gracefully when no MySQL server/privileges are available and never touches the development or production databases.
- **Full Laravel regression:** **703 passed / 4,346 assertions / 0 failures / 2 skipped** (known environment skips; includes all three new test classes). **Socket JS suite: 43/43.** Protected targeted suites: dispatch reliability 56 passed / 454 assertions, realtime consumer isolation 16 passed / 36 assertions, dispatch deadline 35 passed / 316 assertions — 0 failures. **Disposable MySQL probe: 1 passed / 60 assertions** (local MariaDB). No frontend files changed, so frontend tests/build were not rerun.
- **Local database verification (development MariaDB only):** the local dev database carried the identical partial state as production (bare `rider_daily_reconciliation_events`). Running the new startup command live repaired it: both foreign keys (`rider_daily_recon_event_recon_fk`, `rider_daily_reconciliation_events_actor_id_foreign`), the unique idempotency key, and the composite history index were verified present via `information_schema`; `2026_10_30_000004`–`2026_11_01_000001` then applied cleanly; a repeat run reported "Nothing to migrate"; `migrate:status` shows 0 pending (209/209 recorded).
- **Documented driver limitation:** SQLite cannot ALTER-add foreign keys (`SQLiteGrammar::compileForeign` is a no-op outside `CREATE TABLE`), so FK repair on a pre-existing table is proven by the MySQL integration test and the live MariaDB verification only; the SQLite repair test asserts the limitation explicitly so it stays visible.
- **Safety:** Railway production was never connected to during implementation — recovery executes on the next deploy through the normal `migrate` path. No shared table was dropped, truncated, or recreated; no migration records were inserted manually; `migrate:fresh`/`db:wipe` were not used; `cod_cash.reconciliation_enabled=false` and `effective_date=null` remain unchanged; nothing was pushed, committed, or deployed without separate approval.

## COD Reconciliation Return-Reversal and Snapshot Integrity — IMPLEMENTED, POLICY INACTIVE (2026-10-31)

- Reversing a standalone cash-fund return now locks the rider and original movement, finds every closed reconciliation for that rider on or after the return's Philippine-local business date, and creates a correction-review cycle for each affected date. Earlier dates and other riders are excluded. The signed reversal is append-only; a new pivot migration links that one movement to all affected correction cycles, and each cycle has its own audit event. Original movement, verification, and closure records remain intact.
- Correction review now stores a deterministic, fixed-decimal snapshot for eligible COD collections; delivery-fee and tip entitlements; verified rider-funded contributions; verified office-funded spending and authorized issuance; recorded COD receipts, cash-fund returns, reimbursements, signed reversals and adjustments; and all three outstanding balances. Closure recalculates the complete snapshot under the rider lock and compares the exact canonical values. A stale snapshot changes the cycle back to pending review, records both snapshots in a separate audit event, preserves the prior review fields/history, and returns HTTP 409 with a new-review instruction.
- Balance-changing cash-fund and reconciliation mutations acquire the rider row lock. COD settlement now also acquires that rider lock before writing cash-payment, earnings, and settlement data. Correction closure holds the rider lock through recalculation and closure; the shared rider-row lock is the serialization point on databases that implement `SELECT ... FOR UPDATE`. Locking under the target MySQL/MariaDB engine remains unverified.
- The admin receipt payload and UI expose all correction-cycle links for a multi-date reversal, keep affected reconciliations visibly pending until reviewed and separately closed, and surface the stale-snapshot conflict detail.
- Regression tests cover multi-date affected cycles and unrelated-date/rider exclusion, role/municipality authorization, duplicate reversal/idempotent retry, rollback when correction-cycle creation fails, stale return and return-reversal changes, COD/reimbursement ledger changes, component changes with unchanged net, preserved review history, and unchanged-snapshot closure. The SQLite migration up/down test includes the new movement-to-cycle link table.
- **Targeted validation:** `PurchasingCashFlowTest.php` **26 passed / 782 assertions / 0 failures**; focused daily cash UI tests **6 passed / 0 failures**; frontend production build succeeded (existing chunk-size advisory).
- **Full Laravel regression:** **697 passed / 4,236 assertions / 0 failures / 2 skipped**. **Pint:** passed for the reconciliation service, cash-fund service, models, and new migration. The full-file check still reports existing formatting drift in `NearestRiderService.php` and `PurchasingCashFlowTest.php`; these broad files were not reformatted. Route inspection and staged/unstaged `git diff --check` passed.
- SQLite is the only database used. SQLite does not prove concurrent row-lock behavior; no concurrent MySQL/MariaDB run or disposable target-version DB was available. Migration/index/decimal behavior and real contention remain unverified. Policy remains inactive (`cod_cash.reconciliation_enabled=false`, `effective_date=null`); reference namespaces remain unconfigured; no live database was modified.

## Daily COD Reconciliation Operational Boundaries — IMPLEMENTED, POLICY INACTIVE (2026-10-30)

- Added independent Tourism Office cash-fund return recording at `POST /api/admin/riders/{rider}/cash-fund/returns`. Returns require no COD delivery or daily reconciliation, record an actual transaction time, authorized officer, rider, reference/evidence and audit event, and append signed movements to the existing cash ledger. Rider-row locking and database uniqueness protect mutation retries where supported.
- Cash-fund outstanding balance is cumulative authorized issuance minus verified office-funded spending minus signed physical return movements through the selected Philippine business date. Returns may be partial; later dates include all earlier signed returns. This cash-fund obligation remains separate from COD remittance.
- Physical reference policy is explicit and fail-closed: `cash_movement_reference_namespaces` defaults to an empty configuration, so movement types remain unavailable until actual source/issuer/series namespaces are configured. Normalized fingerprints use reference type, source, issuer, series, and normalized reference—not rider or business date. Identical office receipt numbers may be used under distinct configured issuers/series; provider references cannot be reused across riders or dates. Manual references require evidence metadata. The actual Tourism Office numbering policy remains undocumented and was not inferred.
- Corrections to closed reconciliations append linked reversal/adjustment movements and create a separate correction-review cycle. Original movement, verification, and closure records remain intact. A Tourism Office reviewer must record a new decision and explicitly close the corrected result; subsequent corrections require another cycle. The admin UI distinguishes original closure from corrected-result review/closure.
- Added regression coverage for return-only days, partial/full and excess returns, duplicate/idempotent requests, role/municipality authorization, cumulative cross-date balances, configured reference namespaces and duplicate scopes, SQLite migration up/down, and correction re-review/re-closure with preserved original records.
- **Targeted validation:** `PurchasingCashFlowTest.php` **20 passed / 580 assertions / 0 failures**; focused daily cash UI tests **6 passed / 0 failures**; frontend production build succeeded (Vite reports the existing chunk-size advisory).
- **Full Laravel regression:** **691 passed / 4,034 assertions / 0 failures / 2 skipped**. Existing skips are SQLite-incompatible tests. **Pint:** passed for the scoped changed PHP files. Route inspection and `git diff --check` passed.
- Schema up/down and normal automated tests used SQLite only. No disposable target-version MySQL/MariaDB environment was available; migration compatibility, MySQL decimal/index behavior, and real row-lock concurrency remain unverified. Policy remains inactive (`cod_cash.reconciliation_enabled=false`, `effective_date=null`); no live database was modified.

## Daily COD Reconciliation Financial-Safety Hardening — VERIFIED (2026-10-30)

- Added an append-only `rider_daily_cash_movements` ledger for actual COD receipts, Tourism Office cash returns, rider reimbursements, and signed audited reversals/adjustments. Each movement records rider, municipality, business date, actor, transaction timestamp, reconciliation revision, a unique physical reference, evidence, and an idempotency key backed by database uniqueness.
- Rider submission and Tourism Office verification independently recalculate obligations from authoritative records. Riders cannot claim above eligible COD remittance or outstanding office cash; physical movement recording cannot exceed the current balance. Verification is separate from movement recording: an officer-entered count or status change alone creates no cash movement. Differences create a disputed revision instead of changing expected amounts or allowing closure.
- Cumulative balances are calculated as authoritative daily COD remittance less all COD receipt movements for that date; verified personal purchase contributions less all reimbursement movements for that date; and cumulative cash issued less verified office-funded spending and all physical cash-return movements through the selected date. Partial movements reduce the next revision's outstanding amount. The existing COD 80/20 allocation remains separately reported and is not deducted again.
- Disputes and resubmissions preserve every revision and movement. Reversals and adjustments append signed movements with explicit links and audit events; they do not overwrite or delete prior records or reopen a closed reconciliation. Unique idempotency constraints and rider/reconciliation row locks serialize mutation paths where supported.
- Added regression cases for over-limit rider/admin amounts, verification without a physical ledger movement, partial receipts and returns, cumulative reimbursement/return limits across revisions, disputed resubmission, duplicate idempotency/reference protection, append-only corrections, closed-state preservation, inactive/effective-date gates, historical legacy dates, SQLite migration up/down, and the unchanged settlement allocation.
- **Targeted validation:** `PurchasingCashFlowTest.php` **17 passed / 453 assertions / 0 failures**; focused daily cash UI tests **4 passed / 0 failures**; Vite production build succeeded (existing large-chunk warning).
- **Full Laravel regression:** **688 passed / 3,907 assertions / 0 failures / 2 skipped**. Existing skips are the SQLite-incompatible repository/Haversine and tourist-dashboard query tests.
- **Pint:** passed for the reconciliation services, admin controller, and cash-movement migration. The full-file `--test` also reports formatting drift in the already-dirty `routes/api.php` and `PurchasingCashFlowTest.php`; these broad files were not reformatted to avoid unrelated changes. Route inspection and `git diff --check` passed. SQLite is the only database used for tests; SQLite migration up/down and duplicate-key protection passed. **MySQL/MariaDB migration compatibility and real concurrent row-lock behavior remain unverified.** Policy remains inactive (`cod_cash.reconciliation_enabled=false`, `effective_date=null`); no live database was modified.

## Daily Cash Submission and Verification — IMPLEMENTED, POLICY INACTIVE (2026-10-30)

- Added revisioned daily reconciliation records and append-only action events for rider cash-remittance submissions, separately recorded Tourism Office cash movements, verification, dispute/resubmission, and verified daily closure. Rider submissions and office actions use idempotency keys, transactions, row locks, municipality authorization, and successful-action activity logs. The verification endpoint records its decision and observed counts only; physical movement rows are created solely by the explicit movement-record endpoint with a unique transaction reference.
- Added rider and Tourism Office screens. Riders can review their receipt and submit reported COD cash plus returned purchasing cash; Tourism Office staff can compare physical counts, record reimbursement actually paid, review discrepancies/history, and close a verified reconciliation. The rider screen is linked from profile/navigation and the admin screen from the rider detail.
- All mutations remain blocked by default (`cod_cash.reconciliation_enabled=false`, no effective date). When configured for a future activation, dates before the effective date remain under the legacy policy and do not receive a future-policy remittance calculation. The UI displays these dates as historical previews; server-side policy checks remain authoritative.
- Preserved existing `CodSettlementService` 80/20 allocation, payment and rider-earnings records, purchasing-cash ledger, and legacy COD ownership behavior. This phase records reported/verified cash counts; it does not activate or deploy the new ownership policy.
- Added regression coverage for inactive-policy rejection, legacy-date protection, no-eligible-delivery rejection, submission idempotency, duplicate submission conflict, over-limit reimbursement rejection, unauthorized office verification, disputed verification and revision, verification/close idempotency, municipality restrictions, and rider/admin screen visibility and submission.
- **Targeted validation:** `PurchasingCashFlowTest.php` **14 passed / 302 assertions / 0 failures**; focused daily-cash UI tests **3 passed / 0 failures**.
- **Full Laravel regression:** **685 passed / 3,756 assertions / 0 failures / 2 skipped**. The skips remain the existing SQLite-incompatible repository/Haversine and tourist-dashboard query tests.
- **Frontend validation:** UI suite **162 passed / 0 failures**; production build succeeded. Focused Oxlint passed (with two existing unused-symbol warnings in `App.tsx`); repository-wide `npm run lint` still exits nonzero on existing lint findings outside this phase.
- The new reconciliation migration was applied by Laravel's `RefreshDatabase` SQLite test setup. No local or production database was manually modified. MySQL row-lock concurrency and live MySQL schema behavior remain unverified; SQLite does not prove concurrent lock behavior. Production migration, policy activation, and deployment remain unauthorized/deferred.

## Daily COD Receipt & Remittance Preview — READ-ONLY PHASE COMPLETE (2026-10-30)

- Added rider and municipality-scoped Tourism Office read endpoints: `GET /api/rider/cash-fund/daily-receipt` and `GET /api/admin/riders/{rider}/cash-fund/daily-receipt`. Both default to the current `Asia/Manila` date and accept a validated `YYYY-MM-DD` override.
- The preview assigns a delivery to its final successful delivery date (`deliveries.delivered_at`) in Philippine local time, falling back to `cash_settled_at` only for legacy rows missing `delivered_at`. Cash settlement may occur later and is reported separately; a midnight-crossing regression confirms that it does not change the delivery's receipt date. The daily preview still requires completed status and successful COD settlement. Each included delivery must reconcile exactly: one paid rider cash `Payment` per child order, cash payments equal `delivery.cash_due`, tender less change equals that due, authoritative earned rider earnings exist, and COD settlement allocations reconcile to each order's `rider_financed_amount`. Unpaid, cancelled, refunded, pending-refund, duplicate-payment, or inconsistent deliveries are excluded with a reason.
- The report reads the existing `CodSettlement` rows for the separate restaurant/Tourism Office allocation and `RiderEarning` rows for delivery-fee and tip entitlements. Expected COD remittance is `max(0, eligible COD cash collected - earned delivery fees - earned tips - verified rider personal purchase contributions)`; a negative result is reported separately as additional rider payable. This does not deduct the 80/20 allocation a second time.
- COD `cash_collected` is the net amount due from payment records; gross tourist cash tender and change are reported separately from `Delivery.cash_received` and `Delivery.change_given`.
- Each delivery includes its COD payment, rider-earning, settlement-allocation, purchasing-cash transaction, restaurant purchase, and expense-submission references. Receipt evidence is represented only by an availability flag; private storage paths are not returned.
- Verified Tourism Office purchase spending is reported separately from COD remittance. The displayed unreturned fund balance is cumulative issuance less verified office-funded purchases through the selected local day-end; it is marked carried-forward and is informational because cash returns and fund closure are not implemented.
- This is a calculated preview only. No receipt/remittance is persisted or marked received (`cash_received_by_tourism_office` and `cash_returned_to_tourism_office` remain null; their recorded flags are false). The new ownership policy remains inactive, and no frontend receipt screen, reimbursement disbursement, cash return, daily close, or effective-date activation is included.
- **Targeted validation:** `PurchasingCashFlowTest.php` **14 passed / 264 assertions / 0 failures**. Tests cover an empty day, group-checkout payment/earnings/allocation aggregation, a COD settlement crossing Philippine midnight after delivery, negative remittance as separate rider payable, verified versus submitted purchase contributions, duplicate cash payments, refunded/cancelled/online exclusions, carried fund balance, purchase references, read-only response shape, and municipality access.
- **Full Laravel regression:** **685 passed / 3,718 assertions / 0 failures / 2 skipped**. Existing skips are SQLite limitations in `RepositoryTest` (Haversine SQL) and `TouristApiTest` (dashboard query). Pint and `git diff --check` passed.
- All tests used Laravel's in-memory SQLite database. No migration or database change was needed for this read-only phase; no local or production data was modified. MySQL concurrency behavior is not applicable to these read-only endpoints and has not been tested for the earlier write paths.

## Rider COD Cash-Fund Ledger & Purchase Funding — FOUNDATION IMPLEMENTED (2026-10-30)

- Added a rider cash-fund ledger that records per-delivery Tourism Office cash issuance, additional issuance with an idempotency key, rider receipt acknowledgements, and verified purchase funding movements. Fund records snapshot the rider municipality; admin ledger access and expense review are restricted to the Tourism Office's municipality.
- Added versioned COD purchase expense submissions with actual purchase amount, Tourism Office cash used, rider personal contribution, private receipt evidence, and Tourism Office verification/rejection. Verified amounts must reconcile exactly, and Tourism Office-funded purchase spending cannot exceed cash issued. Rejected claims remain auditable and may be resubmitted as a new revision.
- Preserved existing planned `CodPurchase` allocations, COD collection behavior, `CodSettlementService` 80/20 allocation, and rider earning/payout logic. This checkpoint does not implement daily COD remittance, cash returns, rider reimbursement, daily close/reconciliation, effective-date configuration, or policy activation.
- **Targeted validation:** `PurchasingCashFlowTest.php` **13 passed / 219 assertions / 0 failures**. Coverage includes issuance and receipt audit, municipality restrictions, additional-issuance idempotency, purchase-funding reconciliation, private receipt handling, expense verification, overspend rejection, resubmission history, and existing COD pickup/settlement regressions.
- **Full Laravel regression:** **684 passed / 3,674 assertions / 0 failures / 2 skipped**. The skips are the existing SQLite limitations for Haversine SQL (`RepositoryTest`) and the tourist dashboard's non-aggregate `HAVING` query (`TouristApiTest`). PHP Pint check passed for changed backend files.
- The new schema migration was exercised by Laravel's SQLite test database only. No local or production database was manually modified. MySQL row-lock concurrency has not been independently verified; SQLite does not provide equivalent `lockForUpdate()` contention.
- The new COD ownership/remittance policy remains inactive. The legacy policy continues until an authorized administrator configures and approves an effective Philippine-local date; production rollout requires separate approval.

## Multi-restaurant Pickup Journey — COMPLETE & VERIFIED (2026-10-30)

- Added server-recorded arrival per restaurant pickup stop. Arrival retries preserve the original `arrived_at`; pickup is blocked until that stop has an arrival, the items are ready, the stop is next in route order, and the rider is within the configured 50 m pickup radius.
- The final confirmed stop now transitions the shared delivery to `picked_up` inside the locked pickup transaction, after all-stop and COD purchasing-cash guards pass. Delivery status and pickup-stop events are dispatched after commit.
- Rider Active Delivery retains manual arrival/pickup controls, shows per-stop waiting time from the server timestamp, and offers arrival/ready prompts. Tourists see individual restaurant progress while food is being prepared; the customer delivery route is activated only from the backend's all-stops-confirmed and `picked_up`-or-later state.
- Added the nullable `delivery_pickup_stops.arrived_at` migration, scoped realtime pickup-stop notifications, tourist pickup progress payload, rider/restaurant/tourist UI coverage, and journey regressions. Legacy COD `collected` requests now use the same arrival/readiness/route-order confirmation path.
- Applied the existing `arrived_at` migration to the local MySQL `track_tour_db` after rider arrival confirmation reported the missing column. Verified the migration is recorded, `SHOW CREATE TABLE` includes nullable `arrived_at`, and a transactional update probe succeeded and rolled back. No production database was changed.
- **Validation:** Laravel **674 passed / 3,600 assertions / 0 failures / 2 skipped**; frontend UI **150 passed / 0 failures**; Socket.IO **52 passed / 0 failures**; production build succeeded (existing chunk-size advisory). The two skips are existing SQLite-incompatible Haversine/dashboard tests. Changed frontend files pass Oxlint with existing warnings; the full frontend lint still reports two unrelated conditional-hook errors in `BusinessOwnerBookingCalendar.tsx`.
- Laravel's test suite applied and exercised the migration using its test database. No development/production database was manually altered; production schema application remains pending deployment. SQLite does not verify concurrent MySQL row-lock contention.
- Live socket disconnect/reconnect recovery was reviewed but not exercised during an active delivery. Railway's deployed `TRACKING_PICKUP_RADIUS_METERS` value was not inspected or changed; application default and `.env.example` remain 50 m.

## Rider Restaurant Pickup Geofence — 50 m — BOUNDARY VERIFIED (2026-10-30)

- Restaurant pickup confirmation now has its own `TRACKING_PICKUP_RADIUS_METERS` setting (default 50 m), separate from the existing 100 m general arrival geofence. The frontend pickup prompt uses the same 50 m default.
- Added boundary coverage for 49.9 m (allowed), 50 m (inclusive/allowed), and 50.1 m (blocked); duplicate confirmation is also asserted to preserve a single collected row and its original confirmation timestamp.
- **Validation:** Laravel **672 passed / 3,529 assertions / 0 failures / 2 skipped**; frontend UI **145 passed / 0 failures**; Socket.IO **52 passed / 0 failures**; production build succeeded. No schema change.
- The standard Laravel test configuration uses in-memory SQLite, whose `lockForUpdate()` does not provide production MySQL row-lock contention. This validates replay idempotency, not two simultaneous transactions; concurrent MySQL verification remains outstanding. No dedicated pickup confirmation domain event currently exists.

## Rider Live Drop-off Route — COMPLETE (2026-10-30)

- Once the rider confirms the final restaurant pickup, the Rider Map now routes from the rider's live GPS position to the tourist's delivery destination. The same rider-to-destination route stays active after pickup status is confirmed.
- `useOsrmRoute` now refetches immediately when a target waypoint changes, even if the rider has moved less than the normal 200 m origin refresh threshold. It clears the previous route while the new route loads so a stale line to the last restaurant is not left on screen.
- Added pickup-route and OSRM hook regression tests. Frontend UI suite: **142 passed / 0 failures / 0 skipped** (20 files); changed-file lint clean; production build clean (existing chunk-size advisory only).

## Rider Board — All Open (Unclaimed) Orders Visible + Direct Claim — COMPLETE & VERIFIED (2026-10-29)

- **Requirement:** the rider Order page (dispatch board) and Booking page (legacy "Available Deliveries") must show **every delivery that is still awaiting a rider** — including orders the rider was never pinged for (missed ping at placement, expired wave, parked at `no_rider_available`) — and any eligible rider may accept it. One active delivery per rider is preserved: a rider must finish an accepted delivery before becoming eligible again.
- **Root cause (verified by audit):** the board (`RiderDispatchController::board`) built actionable rows only from the rider's own `booking_dispatch_logs` (`response='pending'`), and `NearestRiderService::handleRiderResponse` refused any accept without a pending offer (409). When dispatch parked at `no_rider_available` or every ping expired, the order was invisible on **every** rider's board and unclaimable until the next 5-minute scheduler retry happened to catch someone online (live example: production order `TT-49474` → delivery 10).
- **Implementation (minimal layering on the canonical dispatch architecture — no `SmartDispatchService`/wave/retry changes):**
    - `NearestRiderService`: new `OPEN_DISPATCH_STATUSES = ['notified','waiting_for_rider','no_rider_available']`; new `deliveryIsClaimable()` (rider unbound + delivery `waiting` + open dispatch status + order dispatchable per `ScheduledDispatchProcessor::orderIsDispatchable` — now public, reused, not duplicated); new direct-claim branch in `handleRiderResponse` (`claimOpenDelivery()`): delivery row locked `FOR UPDATE` → **first accept wins** → same `already_active` 409 guard (finish-first rule) → same `validateRiderAcceptance` eligibility gate → assignment. The offer path's assignment steps and post-commit side effects were extracted into shared `applyAcceptedAssignment()` / `finalizeAcceptedDelivery()` so ping-accept and direct-claim behave **identically** (COD cash-due freeze + `cod_purchases`, rider busy, other offers withdrawn, losers' offers cancelled, socket trip-room authorization, `PreparationStartService` prep unlock — AGENTS §4.2 — and the canonical `DeliveryAssigned` event).
    - `RiderDispatchController::board`: new section 4 lists OPEN unclaimed deliveries within the board radius as actionable rows (`rider_status: looking_for_riders`, `can_accept`/`accept_blocked_reason` from the existing eligibility computation); deduped against the rider's own offers via the existing `$seen` map; same `buildOfferPayload` shape (`buildOpenDeliveryPayload`, no log → `id/dispatched_at/expires_in` null). Frontend `RiderOrderBoard.tsx` needed **no change** — it renders `looking_for_riders` rows as actionable.
    - `DeliveryRepository::getPendingDeliveries` (booking page): union of the rider's pending ping offers + open unclaimed deliveries (same status/order filters; 25 km radius from the rider's latest GPS when available; missing GPS keeps the row visible — acceptance enforces the location gate server-side). `RiderDeliveriesPending.tsx` needed **no change**.
- **Contract reconciliation (AGENTS §12 — tests that encoded the superseded "no offer → cannot claim" rule):** `RiderAcceptanceGateTest::test_only_the_offered_rider_can_claim_a_delivery` → renamed/reworked to `test_any_eligible_rider_may_claim_an_open_delivery_and_only_one_wins` (ping-less claim now succeeds; first accept wins; late pinged rider → 409); `DeliveryOfferConcurrencyTest::test_stale_offer_accept_after_claim_returns_conflict` reordered (claim first, then the never-offered rider gets 409 — the test's stale-offer purpose preserved); `CodOrderToSettlementFlowTest` step 4, `GroupedOrderDeliveryLifecycleTest` step 3, `RestaurantSubOrderItemsLifecycleTest` step 3 and the `RiderAcceptanceGateTest` group flow moved their "rider B cannot claim" assertion to **after** rider A's accept, where it correctly pins the `already_assigned` 409 (an already-claimed trip is never claimable by anyone else). Rationale: the intended business rule is now "open ⇒ claimable by any eligible rider, first accept wins"; "claimed ⇒ 409 for everyone" and the one-active-delivery rule are the invariants that must stay pinned, and they are.
- **Defect found & fixed during testing:** `deliveryIsClaimable()` initially missed the delivery-status check — a `cancelled` delivery with a stale `no_rider_available` dispatch status was claimable. Now requires `status = waiting` (mirrors the board's actionable filter). Pinned by `test_a_cancelled_delivery_is_never_claimable`.
- **New tests (`tests/Feature/RiderOpenDeliveryClaimTest.php`, 20 tests / 58 assertions):** board lists open deliveries actionable (and hides them without GPS, dedupes against own pings, excludes claimed/cancelled); eligible ping-less claim binds rider + auto-unlocks prep (§4.2) + withdraws the rider's other offers; second rider 409; active-delivery rider must finish first (409) and becomes eligible again after finishing; offline/wrong-service/suspended riders 422; cancelled delivery, non-dispatchable order, and `scheduled` dispatch never claimable; decline without offer stays the canonical conflict; COD claim freezes `cash_due` + creates `cod_purchases`; pending transport order claimable; booking page lists open deliveries; first-accept-wins at service level.
- **Regression:** full Laravel suite **670 passed / 3,510 assertions / 0 failures / 2 skipped** (2 = known SQLite-only skips; was 650 before this change: +20 new tests). Socket `npm run test:js` **52/52**. Frontend `npm run build` clean (pre-existing chunk-size warning). Socket source untouched.
- **Not changed (by design):** `SmartDispatchService` wave logic, retry scheduler, one-active-delivery enforcement, COD settlement, payment/refund architecture, Socket.IO infrastructure. The ping/wave flow still runs; the open-order section and direct claim only add visibility + a second acceptance route guarded by the same atomic rules. `dispatch_end_reason='rider_accepted'` and all dispatch-cycle observability are preserved on the claim path.
- **Known deferred:** an open-order row appears only within the board radius (`RIDER_BOARD_RADIUS_KM`, default 5 km) when the rider has a GPS fix — matching the existing claimed-row behavior; the booking page's open list uses 25 km. Not deployed yet (no deployment authorized for this change).

## Production Incident — Checkout HTTP 500 Disguised as CORS Failure — RESOLVED & VERIFIED (2026-10-29)

- **Incident:** `POST /api/tourist/food/order` returned HTTP 500 with **no `Access-Control-Allow-Origin` header**, so the browser reported a CORS error and masked the real failure. Because the response carried no headers and no trace reached the log, the true error was invisible to both the customer and the operators. Affected window: the 6 orphan orders below (2026-10-29, PH time).
- **Root cause (verified):** `storage/logs/laravel.log` was owned by `root` (644) while Apache/mod_php runs as `www-data`. The entrypoint runs `artisan` as root (`package:discover`, `migrate`, `config:clear`, `route:clear`) before `supervisord` starts Apache. Every `Log::` write then failed with `Permission denied` — and every attempt to log *that* failure failed too — so a routine logged warning during food-dispatch escalated into an uncaught exception that escaped `HandleCors`, producing a header-less 500. Transactionally: the `orders` row had already committed while the dispatch transaction rolled back, leaving `waiting_restaurant` orders with **no delivery row and no restaurant notification** (6 such orders). `config/cors.php` was audited and is correct (frontend origin allowlisted; `supports_credentials=true` is valid with an explicit origin) — CORS config was **not** changed.
- **Resolution:** commit `0abedcc` (`fix(deploy): re-own Laravel storage after root artisan runs`) adds `chown -R www-data:www-data storage bootstrap/cache` to `docker/start-container.sh` after all root `artisan` runs and before `exec supervisord`, matching the Dockerfile's own invariant. Diff reviewed: correct placement, negligible boot cost (production `storage` = 16 files / 728K), `set -euo pipefail` fails loudly if the `chown` fails.
- **Deployment:** Railway deployment `2af7b1ae` — **SUCCESS**. Verified live on the new container: `bootstrap/cache/packages.php` + `services.php` are `www-data` (created by root at boot, re-owned by the new line — direct proof it executed); `storage/logs/laravel.log` is `www-data`; the `www-data` write probe returned `WRITE_OK`; `/up` → **HTTP 200**; the log contains no `Permission denied`.
- **Regression tests:** Laravel `php artisan test` — **650 passed / 3,454 assertions / 0 failures / 2 skipped** (2 = the documented SQLite-only skips: `RepositoryTest` Haversine SQL + `TouristApiTest` dashboard `HAVING`; the 5 GD skips did **not** trigger — GD present, those tests ran). Socket JS `npm run test:js` — **52/52 passed**.
- **Data recovery (approved operation):** the 6 orphan orders (`TT-86997`, `TT-43950`, `TT-21197`, `TT-78780`, `TT-72606`, `TT-53513`) were guard-checked (all `waiting_restaurant`, no group, no delivery, no payment) then set to `cancelled` with `cancelled_at` and a `cancellation_reason` recording the system cleanup. `cancelled_by` left `null` (not attributed to the tourist). **Order records and order items retained for audit** — nothing deleted.
- **Production verification (post-fix):** a real checkout — order `TT-49474` — created **delivery ID 10**; before the fix, six attempts produced zero deliveries. `dispatch_status: no_rider_available` on that delivery is a **separate, legitimate dispatch outcome** (no riders online at the time), unrelated to this incident.
- **Security follow-up (ACTION REQUIRED — not yet done):** a tourist Bearer token was exposed during diagnosis and must be **revoked server-side**, then the user must re-authenticate. Logging out and back in is sufficient **only if the old token is actually invalidated server-side** — verify that the old token is rejected (e.g. delete the `personal_access_tokens` row / use Sanctum token deletion) rather than assuming a logout invalidates it. Do not paste tokens, customer data, or secrets into this file or any commit.

## Phase 2.1 — Roles & Permission Matrix — COMPLETE (2026-10-20)

- **Deliverable:** `docs/PHASE2-ROLES-PERMISSIONS.md` — Step 1 role catalog (6 roles: Tourist, Business Owner, Staff, Rider, Municipality Tourism Admin = `tourism_office`, District Super Admin = `bansud_tourism_office`; no new role strings — the existing two-tier vocabulary already encodes the municipal/district split), Step 2 approved permission matrix (R1–R13 record types × view/create/edit/approve/reject/cancel/settle × 6 roles), Step 3 comparison findings F-1…F-7.
- **F-1 fixed (Critical — privilege self-grant):** `RegisterRequest` validated `role` against `User::ROLES`, so anyone could `POST /api/register {role:"tourism_office"}` (or `bansud_tourism_office`) and receive an `account_status=approved` token passing the `/tourism-office/*` gate (full content CRUD + business approvals). Fixed at the single authoritative layer: `RegisterRequest.php:24` now validates against `User::REGISTRABLE_ROLES`; sole consumer is `Api\AuthController`; no test or frontend flow relied on office-role registration (audit-verified).
- **Documented, not implemented (tracked for later Phase 2 steps):** F-2 nine unenforced policies (no Gate/`authorize()` calls — enforcement is route middleware only); **F-3 (High, the core Phase 2 gap) no municipality data scoping** past the role gate + `users.municipality_id` vs `user_profiles.municipality_id` authority ambiguity (F-7 blocks F-3); F-4 role-catalog drift (`staff` missing from `User::ROLES`/seeders but live as a route gate); F-5 latent `business.context` alias → nonexistent `SetBusinessContext`; F-6 dead `roles`/`user_roles` schema.
- **Step 4 tests:** `tests/Feature/Phase2RoleAuthorizationTest.php` — 13 tests / 31 assertions: office-role registration rejected (422 + zero rows) with tourist positive control; `staff` denied `/admin/*` (missing from `AdminFoundationTest`'s loop); MTA denied district-admin writes with **data-unchanged** assertions (target account stays `pending`, payout stays `pending`, tourism-destination row count unchanged); positive controls DSA→`/admin/dashboard` 200, MTA→`/tourism-office/dashboard` 200. Note: route-model binding resolves before the role gate (nonexistent id → 404 not 403) — tests use real payout rows.
- **Regression:** full Laravel suite **642 passed / 3,405 assertions / 0 failures / 2 skipped** (baseline 629 + 13 new; 2 = known environment skips). Frontend/socket untouched by this phase.
- **Safeguards 1–4 (MySQL recovery) closed:** panel restart verified live (`mysqladmin ping` alive, 90 tables / 202 migrations via XAMPP-started PID); fresh logical dump `C:\xampp\mysql\backup\track_tour_db_2026-10-20.sql` restore-tested (90/202 into scratch DB, dropped); recovery backups (`.BAK`, `.broken20261020`) retained; tracker checkpoint committed (`c89e349`).

## Local MySQL Repair + Database Re-probe — Phase 1 EXIT CLOSED (2026-10-20)

- **Trigger:** tracker 1.4 recorded DB2 as the sole 🟠 Phase 1 item (re-probe blocked — XAMPP MySQL would not start). Two user restart attempts hung after `Server socket created on IP: '::'`, never reaching "ready for connections"; clients failed with `ERROR 2013 Lost connection … handshake`.
- **Diagnosis:** Windows Event Viewer exposed what the MariaDB error log hid: `Aria engine: checkpoint failed — Can't sync file 'aria_log.00000001' (Errcode: 9 "Bad file descriptor")` plus a mysqld APPCRASH (19:07). Renaming the corrupted aria logs aside (`.broken20261020` backups kept) advanced startup further (zerofill of `mysql.plugin`/`mysql.servers`, buffer-pool load completed) but it still stalled. A `--console` launch then surfaced the true fatal error missing from the error log: `Can't open and lock privilege tables: Can't find file: '.\mysql\proxies_priv.MAI' (errno: 2)` — `proxies_priv.MAD` had been renamed to `.BAK` on 2026-07-15 and the `.MAI` was gone, so every start hung in privilege-table init.
- **Repair:** throwaway instance with `--skip-grant-tables --port=3307 --bind-address=127.0.0.1` (local only); recreated `mysql.proxies_priv` from XAMPP's `share\mysql_system_tables.sql` exact definition; verified `.frm/.MAD/.MAI` regenerated; killed throwaway; started mysqld normally — `mysqladmin ping` alive. Old `.BAK` and aria-log backups left in place as evidence; normal XAMPP starts should work from now on (current instance held by one-shot `TrackTourMySQL` scheduled task).
- **Re-probe (DB2 closed):** `track_tour_db` — **90 tables, 202/202 migrations applied, 0 pending, 0 stale** (custom probe + `php artisan migrate:status` agree). Applied the one genuinely pending file `2026_10_19_000001_add_audit_context_to_activity_logs_table` (256 ms) — local DB fully synced with the migration tree. The 4 formerly live-only tables (`business_wallets`, `business_wallet_transactions`, `menu_groups`, `menu_group_variations`) are gone from the local DB with zero references in `database/migrations` or `app/` — DB3 retired locally (production-side check folds into T2/D5); table-count drift 94→90 matches that retirement.
- **Tracker/Phase 1:** `docs/TRACKER.md` — DB2 ✅, DB3 ✅ (local), database exit row ✅ → **Phase 1 COMPLETE**. DB5 (rebuild migrations on a populated target) stays a documented open risk owned by T2/D5, not a blocker. Probe-script comparison bug (array_diff against array_flip indexes) fixed before final numbers; results confirmed independently by `migrate:status`.

## Delivery Tracker Established (Task 1.4) — COMPLETE (2026-10-20)

- **Deliverable:** `docs/TRACKER.md` — the phase-1 tracker, built from audit evidence only (1.3 Railway live probes, uncommitted-changeset audit, full suite run, PROGRESS/known-issues/roadmap checkpoints).
- **Step 1 — statuses:** every major feature carries a defensible status (✅/🟡/🟠/⚪/🔴/📦) with named evidence: core platform F1–F12 verified; ride-hailing partial (3 open defects); Admin A1 verified, A2/A3/A5–A7 not started, A4 partial (POS only); deployment D1–D2 in progress, D3–D6 pending; DB2 marked for re-probe (XAMPP MySQL was down at tracker time — connection refused :3306; tests unaffected, SQLite driver).
- **Step 2 — dependencies:** T0–T8 ordered so deployment/dashboard/migration foundations precede Admin phases and production acceptance; Admin phases sequential per `AGENTS.md` §15; verification stages (F15) explicitly depend on Admin Phase 2.
- **Step 3 — completion criteria:** gates G1–G7 (feature tests, full-suite regression, architecture preservation, DB verification, realtime isolation, docs, deployed live-probe) — no task completes on UI existence; feature-specific evidence requirements listed for payments, dispatch, realtime, admin RBAC, and deployment.
- **Phase 1 exit:** repository ✅ / tests ✅ / deployment ✅ / outstanding work ✅ / database 🟠 (last verified 2026-10-19; re-probe recorded in TRACKER when MySQL is reachable). `roadmap.md` Phase 1 checkbox reconciled to COMPLETE.

## Deployment Audit 1.3 — Railway Service/Config/Env/URL Review — VERIFIED (2026-10-20)

- **Scope:** audit step 1.3 of the deployment track — verify the implemented code for the five Railway audit steps (service inventory, deployment configuration, environment variables, URLs/connections, logs/blockers). Railway CLI is not installed on this machine, so dashboard-only items (exact service list, health-check settings, runtime logs, `SOCKET_SERVER_URL` bridge reachability) remain dashboard-verified tasks; every externally verifiable item was probed live.
- **Live service inventory (probed):** API `https://tracktour-production.up.railway.app` — `/up` **200**, `/api/landing/cards` **200** (DB-backed data), CORS preflight **204** with `access-control-allow-origin` = frontend origin and credentials allowed. Frontend `https://nurturing-creation-production-ecea.up.railway.app` — **200**, serves the built React SPA. Socket.IO `https://tracktour-socket-production.up.railway.app` — Engine.IO polling handshake **200** with `sid`. A stale name `https://tracktour-socket.up.railway.app` returns Railway edge **404** (`Application not found`) — not a real service.
- **Bug found (deployed API root 500):** the deployed API still runs HEAD (`6ee7661`), whose `routes/web.php` serves the SPA Blade shell (`Route::view('/', 'app')` + catch-all). `resources/views/app.blade.php` uses `@vite(['frontend/src/main.tsx'])` but the backend-only Docker image excludes `frontend/` and has no `public/build` manifest, so `/` (and every non-API path) **500s in production** — confirmed live before deploying the local fix. The working-tree fix (`routes/web.php` → JSON API root, no SPA catch-all; asserted by `ExampleTest`) is correct and must be committed/deployed to clear this.
- **Regression fixed (legacy Breeze auth screens):** removing the catch-all exposed six GET screen routes in `routes/auth.php` (login, register, forgot-password, reset-password/{token}, verify-email, confirm-password) whose Blade views were deleted long ago (`resources/views/auth/` does not exist) — they returned **500** (6 failing tests). They now redirect to the SPA equivalents on `config('app.frontend_url')` (query strings preserved; `reset-password/{token}` → `/reset-password?token=...` matching `ResetPasswordPage`'s `useSearchParams`), keeping every route **name** so email links (`ResetPassword` mailable builds `url(route('password.reset', …))`) keep resolving. The 6 screen tests were reconciled to assert the redirect targets (documented rationale: API service is backend-only; React owns the screens — `App.tsx:597-605`).
- **Env/secrets check (Step 3):** no secrets tracked (`.env`, `frontend/.env`, `frontend/.env.production` all gitignored; only `.env.example`/`vps.env.example`/`frontend/.env.development` versioned). Deployed frontend bundle scanned: only `https://tracktour-production.up.railway.app/api` baked in; **no** `sk_`, `whsk_`, `re_`, `base64:` or PayMongo `pk_` material present. `VITE_PAYMONGO_PUBLIC_KEY` is declared but currently unused by frontend source. Vercel remnants removed: `frontend/vercel.json` deleted, Vercel origin dropped from `config/cors.php` + `CorsConfigurationTest`, `.env.example` deployment comments retargeted to Railway.
- **Stale defaults fixed:** `frontend/Dockerfile` ARG default, `compose.vps.yaml` default, and the local `frontend/.env.production` pointed at the dead `tracktour-socket.up.railway.app`; all now use the live `tracktour-socket-production.up.railway.app`. `frontend/.env.example` now warns that image builds must set an absolute `VITE_API_URL` (the production Nginx config has no `/api` proxy).
- **Checkpoint (re-verified 2026-10-22 before commit):** full Laravel suite **642 passed / 3,405 assertions / 0 failures / 2 skipped** (2 = known SQLite-only skips: Haversine `RepositoryTest` + `TouristApiTest` dashboard). The audit-day figure **629 passed / 3,374 assertions** stays in this entry as the historical run; the +13 delta is exactly the Phase 2.1 `Phase2RoleAuthorizationTest` suite, not new failures. Frontend Vitest **128 passed / 18 files**; `vite build` clean (pre-existing chunk-size warning). Socket `npm run test:js` **52/52** — not re-run for this commit (`socket/node_modules` absent locally); no socket source is touched by this changeset.
- **Blank-`FRONTEND_URL` fallback hardened (commit-time):** `config/app.php` now resolves `frontend_url` as `env('FRONTEND_URL') ?: env('APP_URL', 'http://localhost:3000')`. Previously `env('FRONTEND_URL', …)` returned an empty string when the variable was present but blank, which made the `routes/auth.php` SPA redirect target relative (`/login` → `/login`) and could loop on the API host. Unset and blank now both fall back to `APP_URL`.
- **Stray file removed:** untracked `Dockerfile.review-backup` (a stale copy of the root `Dockerfile` — missing `COPY docker/uploads.ini` and the Apache MPM checks) was deleted instead of committed.
- **Known deferred (non-blocking, separate change):** `VerifyEmailController`, `AuthenticatedSessionController`, `RegisteredUserController`, and `ConfirmablePasswordController` still redirect to `route('home', absolute: false)`, which is now the API JSON root (`/`) rather than the SPA. Email-verification completion and the legacy web-session redirects therefore land on `{"service":"TrackTour API"}` instead of the frontend. Fix: point those redirects at `config('app.frontend_url')`. The React app's own flows are unaffected — they authenticate through `/api/*` with tokens, not these web-session routes.
- **Remaining dashboard-verified tasks:** confirm the Railway service list/regions/domains and health-check paths (`/up` API, `/socket.io/?EIO=4&transport=polling` socket, `/` frontend — no `railway.json` codifies these in-repo); pull startup/application logs for restart loops; verify `SOCKET_SERVER_URL` (3002 private bridge) + `SOCKET_BRIDGE_SECRET` match on API↔Socket.IO; volume covering `storage/app` (public **and** private); deploy this commit (clears the live `/` 500).

## Admin Module Phase 1 — Foundation (Dashboard, RBAC, Audit Log, Stats) — COMPLETE & VERIFIED (2026-10-19)

- **Scope:** first build phase of the Admin module per `AGENTS.md` §15, preceded by the Phase 1.1/1.2 codebase + database audits (route/RBAC/realtime inventory, DB integrity probes, backup + disposable-migration verification).
- **Tourists page user filtering fix (2026-10-31):** Fixed the Admin Tourists page (`frontend/src/features/admin/pages/AdminTourists.tsx`) to always include `role: 'tourist'` when fetching user data from `/admin/tourists`. Previously, the page showed ALL users (staff, tourism office, business owners, test accounts) because the `role` filter was not sent. The backend `AdminUserController@index` and `UserRepository::getPaginated()` already support the `role` filter — the frontend was simply not using it for this endpoint.

- **Municipalities card UI enhancement (2026-10-31):** Enhanced the Admin Municipalities page (`frontend/src/features/admin/pages/AdminMunicipalities.tsx`) to display municipalities in a card-like format with municipality initial avatars, province info, and barangays count. Under each barangay, the number of businesses is displayed (tourist attractions and restaurants). This improves the administrative view of the municipal structure and makes it easier to navigate the barangay-business hierarchy.

- **Municipality detail page (2026-11-01):** Municipality cards now navigate to a dedicated detail page (`/admin/municipalities/:id`, `frontend/src/features/admin/pages/AdminMunicipalityShow.tsx`) instead of an inline expand. Backend: new `AdminMunicipalityController::show()` (`GET /api/admin/municipalities/{municipality}`) returns the municipality, its barangays ordered by name, approved businesses per barangay (with category + logo), and `stats { barangays_count, businesses_count }`. The page header shows the municipality cover photo + logo (new nullable `logo`/`cover_photo` columns on `municipalities` via migration `2026_11_01_012554`, applied and verified locally; `Municipality` fillable + `MunicipalityResource` extended; initial-letter gradient fallback when unset), the name with district/province, and barangay/business count counters. Body: search filter over barangays + business names, Expand All / Collapse All, and collapsible barangay sections listing their businesses (cards link to `/admin/businesses/{id}`) with separate Tourist Attractions and Restaurants & Food groupings. Verified with the Admin API + Foundation suites (33 tests / 135 assertions, 0 failures).

- **Canonical admin identity (decided):** `users.role = 'bansud_tourism_office'` enforced by the existing exact-match `CheckRole` middleware. Verified with `php artisan route:list --path=admin --json`: **all 73 `/api/admin/*` routes** carry the identical `TokenOnlyAuth + CheckRole:bansud_tourism_office` stack — no admin route escapes the group (`routes/api.php:517`). `tourism_office` remains limited to the separate `tourism-office` group (`routes/api.php:628`). No Gate/Policy layer was introduced; route middleware + controller ownership checks stay the canonical authorization pattern. Frontend guard unchanged: `ProtectedRoute roles={['bansud_tourism_office']}` (`App.tsx:612`) over the shared `DashboardLayout` + `adminSections` sidebar — that is the shared Admin layout of §15 (the unused `shared/layouts/AdminLayout.tsx` was left untouched).
- **Audit trail (implemented):** `activity_logs` extended with nullable `type`, `model_type`, `model_id` + indexes (migration `2026_10_19_000001_add_audit_context_to_activity_logs_table`, applied to local dev DB and verified with `SHOW COLUMNS`/`SHOW INDEX`; also exercised on SQLite by the test suite). Canonical writer `ActivityLog::record(action, description, subject, type)` (types: `admin/security/settings/financial`) wired into every admin governance mutation: users `created/updated/deleted/approved/rejected/suspended/archived/restored/password_reset` (`AdminUserController`), `business.approved/rejected/suspended` + `business_document.reviewed` (`AdminBusinessController`), `rider.approved/rejected/suspended/reactivated` (`AdminRiderController`), `payout.approved/rejected/marked_paid` as `financial` (`AdminPayoutController`), `rider_fare_settings.updated` + `system.ocr_settings_updated` as `settings`. The fare-settings write was migrated from inline `ActivityLog::create()` to the canonical helper (same action string, existing test unchanged).
- **Bug fixed (audit explorer):** `AdminAuditLogController` and `AdminSystemController::securityLogs` both queried a **non-existent `activity_logs.type` column** — `GET /admin/system/security/logs` was a guaranteed 500 and the explorer's `type` filter was broken. The explorer now uses the `ActivityLog` model with `type`/`action`/`user_id`/`search` filters and returns the `user_name` the frontend `AdminAuditLogs.tsx` expects (was silently absent).
- **KPI/stats endpoint (implemented):** `AdminService::getDashboardStats()` now also returns `total_orders`, `active_deliveries` (non-terminal per §8.8: delivered/completed/cancelled excluded), `total_riders` (users with rider role), `riders_online` (`rider_details.rider_status = 'online'`), `total_revenue` (sum of `payments.status = 'paid'` — provider-confirmed gross). Exposed through `GET /api/admin/dashboard` `data.stats`; the admin dashboard stat cards were extended (`Total Orders`, `Active Deliveries`, `Registered Riders`, `Gross Revenue` with ₱ formatting) while preserving the pre-existing uncommitted `Link` card edits.
- **Tests:** new `tests/Feature/AdminFoundationTest.php` — **15 passed / 49 assertions**: KPI accuracy (seeded 2 orders / 1 active delivery / 1 online rider / ₱150 paid + ₱999 pending → exact values), dashboard 403 for tourist/business_owner/rider/tourism_office, audit rows for user approve/reject/suspend + business approve + rider approve + payout approve (`type=financial`, subject model_type/model_id), non-admin mutation blocked with no audit row, explorer listing with `user_name`, search by action and description, `type`/`action` filters on valid columns, audit-logs 403, and both security-log endpoints (the old 500 now 200).
- **Checkpoint:** full Laravel suite **622 passed / 3,342 assertions / 0 failures / 7 skipped** (607 → 622 with the 15 new tests; 7 = known 5 GD + 2 SQLite-only skips). Frontend Vitest **128 passed / 18 files**; `vite build` clean (pre-existing chunk-size warning); `oxlint` **no findings on changed files** (the 2 pre-existing `rules-of-hooks` errors are in untouched `BusinessOwnerBookingCalendar.tsx`); socket `npm run test:js` **52/52**. DB verification: migration applied to `track_tour_db` (94 tables + new columns/indexes confirmed).
- **Phase 1.2 follow-up closed:** backup restore **verified** — `backups/track_tour_db_audit_backup_20261019_205138.sql` restored into a disposable `track_tour_restore_test` (94/94 tables, exact row-count match on users/businesses/orders/order_items/deliveries/payments/municipalities/group_checkouts + the orphan `business_wallets` row), then dropped. Note: the earlier PowerShell-redirected dump (`track_tour_db_audit_backup.sql`) has a UTF-16 BOM and **cannot** be restored by the mysql client — keep the `20261019_205138` dump as the valid recovery point.
- **Known deferred:** `AdminSystemController::security()` still returns hardcoded `failed_logins_today/active_sessions/two_factor_enabled` while `AdminSystemSecurity.tsx` expects `password_min_length` etc. (pre-existing stub, outside §15 Phase 1); the Security page's `SecurityLog.event` field name doesn't match backend `action` (display polish); audit recording covers governance mutations only — category CRUD, POS, SOS and business-owner-side logging (`BusinessOwnerActivityLogController` is still an empty stub) are Phase 7/audit-explorer scope; the 4 live-only tables without migrations (`business_wallets`, `business_wallet_transactions`, `menu_groups`, `menu_group_variations`) are still pending a drop-or-migrate decision; missing FKs and the stale `orders.status` COMMENT remain recorded audit items.
- **Commit scope:** this checkpoint commits the foundation source (controllers/service/model), migration `2026_10_19_000001`, `AdminFoundationTest`, `.gitignore`, and this progress record, together with the three pre-existing working-tree edits (the `AdminDashboard.tsx` clickable stat cards, the `AdminUsers.tsx` role-filter-from-URL change, and the `package-lock.json` name fix) since the new KPI cards build directly on the dashboard edit. Database backups (`backups/`) and `backend-route-audit.txt` are deliberately **not** versioned — they are local audit artifacts and a DB dump may contain sensitive test data — and are now listed in `.gitignore`.

## Business Registration Step-4 Fields Resolved by Category NAME (Not Numeric ID) — COMPLETE & VERIFIED (2026-10-19)

- **Report:** registering a restaurant showed resort/hotel-style information instead of restaurant fields (production symptom).
- **Root cause:** `BusinessRegistrationController::getFieldsForCategory()` keyed the category-specific field definitions by hardcoded numeric ID 1–16 assuming `BusinessCategorySeeder` order. The production `business_categories` table does not match that order: `GET /api/tourist/explore/categories` on `https://tracktour-production.up.railway.app` returns only `{1 Resort, 2 Attractions, 3 Restaurant}` (all created 2026-10-19; no repo seeder creates `Attractions`). Selecting Restaurant (id 3) therefore returned the id-3 "Hotel & Restaurant Combination" fields (property type incl. "Resort with Restaurant", rooms, check-in/out, swimming pool) — lodging/resort content on a restaurant form. Local dev matched the seeder order, so the bug only reproduced on the deployed environment (local id 4 → correct).
- **Backend fix:** `getCategoryFields()` now loads the `BusinessCategory` row and resolves fields by **normalized name** (`mb_strtolower(trim())`) from a name-keyed map; unknown names return `[]` (generic "No additional details needed" instead of another category's fields); an `'attractions' → Tourist Attraction` alias covers the production name. Response shape (`{success, message, data}`) unchanged; `getCategoryDocuments` / `document-requirements` were already DB-relation-driven and are untouched. `php artisan route:list` confirms the route stack is unchanged (`api` → `TokenOnlyAuth` → `role:business_owner` → `business.approved`).
- **Frontend fix (same ID-assumption class):** new `frontend/src/shared/utils/category.ts` (`isTouristAttractionCategory(name)`, `findTouristAttractionCategoryId(categories)` — matches `Tourist Attraction` / `Attractions`). Replaces: wizard redirect `selectedCategoryId === 7` (`BusinessOwnerBusinessCreate.tsx:302`), edit/gallery routing `biz.category_id === 7` (`BusinessOwnerMyBusinesses.tsx:89,91`), `const CATEGORY_ID = 7` create payload (`TouristAttractionRegistration.tsx` — now resolves the id from the meta categories at submit and errors clearly if absent), hardcoded `business_category_id: 7` update payload (`TouristAttractionEdit.tsx:100` — now sends the business's own `business_category_id`, and the update endpoint keeps the existing category when omitted), and map pin `biz.category?.id === 7` (`TouristExploreMap.tsx:875`). All remaining `=== <n>` category matches in the frontend are now data-driven ids or unrelated (offering/destination) categories.
- **Tests:** 6 new cases in `tests/Feature/BusinessRegistrationTest.php` (restaurant-specific fields; **name resolution when IDs differ from seed order** — seeded `Restaurant` renamed and re-created at id 17; `Attractions` alias; unknown name → `[]`; unauthenticated → 401; non-owner role → 403). Proof the tests catch the bug: stashing the controller fix makes exactly `...resolve_by_name_when_ids_differ_from_seed_order` and `...alias_attractions_to_tourist_attraction_fields` fail (`seating_capacity` / `attraction_type` missing), restoring it makes them pass.
- **Checkpoint:** full Laravel suite **607 passed / 3,293 assertions / 0 failures / 7 skipped** (7 = 5 GD-environment skips + 2 known SQLite-only skips; total grew 608 → 614 with the 6 new tests). Frontend Vitest **128 passed / 18 files**; `vite build` clean; `oxlint` reports no new findings on changed files (pre-existing warning class only). No schema change, no migration.
- **Live probes (local API):** `category-fields/4` → `seating_capacity, service_type, cuisine_type, dining_facilities, available_services, indoor_seating_count, outdoor_seating_count, max_guests_per_reservation`; `/2` → resort fields; `/5` (UTF-8 `Café`) → café fields.
- **Deployment note:** the fix must be deployed to the Railway API before the production symptom clears; the production category rows themselves (3 rows, different IDs) were **not** altered — the code is now independent of their IDs. Backend name alias handles `Attractions`; a production category with a wholly unrelated name intentionally returns `[]`.
- **Known deferred (pre-existing, unchanged):** wizard step-4 required-field enforcement (`validateStep` has no `currentStep === 4` branch; `StoreBusinessRequest` validates `details` as a plain array), step-4 labels lack required markers, `create()` selects only `id,name` so category descriptions never render. Unrelated working-tree changes `AdminDashboard.tsx` / `AdminUsers.tsx` predate this work and were not touched. Nothing committed (no commit requested).

## Deployment Target Clarification (2026-10-10)

- The user confirms Railway hosting. The repository's current deployment guide specifies Railway for the Laravel API, MySQL, and Socket.IO, with Vercel for the React frontend; the live provider configuration has not been independently verified in this workspace.
- `docs/RENDER-DEPLOYMENT-PLAN.md` is historical planning, not the selected target. See `docs/DEPLOYMENT.md` and `docs/FULL-STACK-DEPLOYMENT-AUDIT.md`.
- Deployment audit follow-up: verify Railway persistence covers both `storage/app/public` and `storage/app/private`, and confirm the API uses private networking for the Socket.IO bridge on port 3002.

## Rider Order Board — Read Model + Accordion UI — COMPLETE (2026-10-12)

- **Backend (read-only):** new `GET /api/rider/dispatch/board` (`RiderDispatchController::board`, route `api/rider/dispatch/board`) returns the rider's own live offers as `looking_for_riders`, plus nearby read-only rows (`accepted_by_other`, `cancelled`). Laravel stays authoritative — state is derived from `BookingDispatchLog` (pending) and `NearestRiderService::COD_ACTIVE_STATUSES`, and eligibility reuses `getCodEligibility()`. Distance is computed in PHP via `NearestRiderService::calculateDistance()` (no haversine SQL) so it is SQLite-safe. Config: `delivery.board_radius_km` (5 km), `delivery.board_claimed_limit` (8).
- **Gates preserved:** the accept path is unchanged (`PATCH /rider/dispatch/accept` → `handleRiderResponse`; atomic one-active-delivery, offer-expiry, COD eligibility). The board only annotates each offer with advisory `can_accept` / `accept_blocked_reason` (`offline`, `unavailable`, `location_stale`, `active_delivery`, `account_not_approved`, `out_of_range`). A pending log whose delivery is no longer open is not actionable (it falls to the read-only sections).
- **Frontend:** new `RiderOrderBoard.tsx` (accordion order → nested per-restaurant accordions → items/prices → pickup/drop-off → Accept) embedded in the existing `RiderOrderInfoSheet.tsx` "Order details" panel via a shared `useRiderBoard()` query (`['rider-board']`, 5 s poll). Accept reuses the canonical endpoint and reconciles `['rider-board']`, `['rider-map-location']`, `['rider-active-trip']`, `['rider-dashboard']` plus `fetchUser()`. No second Socket.IO connection.
- **Privacy (review hardening):** read-only rows (`accepted_by_other` / `cancelled`) are trimmed to non-sensitive fields only — `order_number`, `business_name`, `restaurant_count`, `distance_km`, `duration_minutes`, status flags. No tourist data, addresses, amounts, item detail, or other-rider financials are exposed to a non-assigned rider.
- **Tests:** `RiderOrderBoardTest` — **6 passed / 30 assertions** (actionable offer with item detail; active-delivery block; other-rider read-only with no item leak; missing-location block; role authorization; cancelled surfaced read-only). `DeliveryOfferConcurrencyTest` — **+1 board-entry test** (both riders discover the same delivery as actionable, first board-initiated accept wins over HTTP, loser gets **409 Conflict**, and the loser's board degrades to read-only `accepted_by_other`), now **10 passed / 77 assertions**.
- **End-to-end (existing coverage the board now feeds):** `PurchasingCashFlowTest::test_end_to_end_multi_restaurant_cod_purchasing_flow_to_settlement` and `GroupedOrderDeliveryLifecycleTest::test_full_grouped_order_to_delivery_lifecycle` already exercise acceptance → per-restaurant purchasing cash → pickups → delivery → settlement over the same canonical `handleRiderResponse`, which atomically initializes the COD purchasing-cash rows inside the accept transaction.
- **Checkpoint:** full Laravel suite **606 passed / 3,308 assertions / 0 failures / 2 skipped** (2 known SQLite-only skips). Frontend Vitest **128 passed / 18 files** (a full run hit two flaky Windows worker crashes on the unrelated `tourist-receipt-rating` / `rider-delivery-request-alert` files; both pass 12/12 in isolation). `vite build` clean; `oxlint` reports no new findings on changed files beyond the pre-existing warning class. No schema change.
- **Verification scope (explicit):** implementation and **API-level** verification are complete. The evidence above is API/integration-level plus a clean production build — it does **not** constitute a live browser E2E. A browser smoke test is still **PENDING**: two rider sessions discover the same delivery, Rider A accepts, Rider B sees the read-only `accepted_by_other` state and cannot claim it, Rider B recovers after refresh/disconnect, then the COD path (purchasing cash → all pickups → delivery → settlement) completes with no duplicate assignment / purchasing-cash / settlement records. Do **not** describe the system as browser-E2E verified until that run passes. Browser E2E tooling available: Python 3.10 + Selenium 4.44 + Chrome (`tests/selenium_test_*.py`); ports 80/3000/8000 listening in this workspace.
- **Browser E2E artifacts (authored, NOT yet run):** `tests/seed_rider_board_e2e.php` (`php tests/seed_rider_board_e2e.php` seeds two approved riders + one open COD delivery offered to both; `--clean` tears down; `--verify` asserts one assignment, one accepted log, zero pending offers, and exactly one `cod_purchases` stop reconciling to `order.rider_financed_amount`) and `tests/selenium_test_rider_order_board.py` (two headless Chrome sessions: discover → Rider A accept → Rider B read-only `accepted_by_other` → refresh recovery → `--verify` integrity). Run: `python tests/selenium_test_rider_order_board.py` with `TRACKTOUR_E2E_BASE_URL` (default `http://localhost:3000`). The full COD lifecycle driver (admin/business UIs) is intentionally **not** automated here; it remains covered by `PurchasingCashFlowTest` at the API level. No fixture data was created — the scripts were written and statically checked only.

## Verification Document Privacy — IMPLEMENTED & LOCALLY VERIFIED

- **Policy:** rider, business-owner KYC, and business verification uploads are private; only the owning account or Tourism Office roles can retrieve them through authenticated API routes. Sensitive paths are omitted from API resources, and Apache denies legacy verification URLs under the public storage symlink.
- **Storage and migration:** new uploads use Laravel's private local disk. `verification-documents:privatize` has a read-only dry run by default; `--apply` copies legacy KYC, rider, and business files to private storage, verifies SHA-256 equality, then removes public copies. It refuses unrecognized paths and reports missing or conflicting files. No production data was migrated.
- **Frontend:** admin rider/business and business-owner document views now fetch files with the existing bearer-authenticated API client rather than linking to public files.
- **Tests:** focused access/migration suite — **9 passed / 40 assertions**; full Laravel suite — **573 passed / 3,137 assertions / 0 failures / 2 skipped**. The understood SQLite-only skips are `RepositoryTest::business repository get nearby` (SQLite lacks the Haversine functions) and `TouristApiTest::tourist can get dashboard` (the query uses unsupported non-aggregate `HAVING`). Frontend Vitest — **128 passed / 18 files**; frontend production build succeeded; changed frontend files passed Oxlint. Socket.IO — **52 passed / 0 failures**.
- **Container checks:** API, Socket.IO, and frontend images built successfully. An isolated Compose stack ran API, MySQL, Socket.IO, and frontend without publishing host ports or starting Caddy. The API and database were healthy; the Socket.IO bridge returned `200 {"status":"ok"}`; the frontend served production HTML.
- **Live privacy smoke:** against disposable MySQL/storage, dry-run left the public fixture unchanged; `--apply` moved it with matching contents; owner access returned **200**, cross-owner **404**, guest **401**, the old public URL **403**, and ordinary public media **200**. The command and fixture ran as `www-data`, matching the Apache worker; run the production file migration as the application/web-service user so private files remain readable by the API. No production database or real uploaded document was changed.
- **Disposable database:** all **201 migrations ran / 0 pending** on an empty MySQL 8.4 database, including during API container startup. This does not establish safety against a populated production schema: historical migrations `2026_07_06_000012_rebuild_business_documents_table.php`, `2026_07_15_054106_rebuild_business_documents_to_uploads_table.php`, and `2026_07_23_120000_restructure_required_documents_table.php` drop/recreate document tables. Inspect the target migration history, schema, and data before any production migration.
- **Release gate:** back up production database and files; inspect target migration history before running any migration; run `docker compose exec --user www-data api php artisan verification-documents:privatize` and inspect all reported paths; resolve failures, then add `--apply` and run as that same application/web-service user. Verify private owner/staff access and denied cross-account access before accepting real uploads. Purge any external CDN/proxy caches of prior public document URLs.

## Read-Only Database & Storage Safety Gate — COMPLETE (2026-10-09)

The 2026-10-08 "BLOCKED" handshake stall cleared on re-test: the local XAMPP
MariaDB 10.4.32 on localhost:3306 accepts connections for database
`track_tour_db` (`.env` stays `APP_ENV=local`; no production/Render target is
configured). A full read-only audit completed and a verified backup was taken.
No database or storage change, migration, repair, or file deletion was performed.

- **Classification:** `track_tour_db` is treated as a **development/test
  database** — its contents are sample/demo data (16 users, 8 businesses,
  7 orders, 1 KYC row, 0 business document rows) with no confirmed real-user
  information, and it is not a confirmed deployment target. The verified backup
  is retained anyway as a recovery point for the current schema and test data.
  Render, if it provisions a separate managed MySQL, receives its own
  migration/backup validation (see the Render deployment plan).

- **Migration history:** `track_tour_db` has 89 tables; the `migrations` table
  holds 191 rows vs 201 migration files → **13 pending**. Every pending file
  was reviewed by its `up()` path: 10 are purely additive; 3 carry data
  mutations (`offerings.status active → available`,
  `offerings.preparation_time = 25`, transport `orders.business_id → null` with
  a guarded FK drop/re-add). None of the 13 touches document tables and none
  drops schema in `up()`.
- **Stale migration rows:** 3 recorded rows have no matching file
  (`rename_rider_credits_to_rider_wallets`, `extend_rider_credit_transactions`,
  `create_rider_top_ups_table`) — artifacts of the removed rider-credit
  architecture (AGENTS.md §5.2). No corresponding tables exist on disk; they
  are benign. Do not prune them merely because the files were deleted; removing
  the rows is a separate documented operation with its own backup.
- **Document tables:** the final schema uses `business_document_uploads`
  (`business_documents` was dropped/rebuilt by the applied 2026-07 hazard
  migrations; `BusinessDocument` maps to `business_document_uploads`).
  `business_document_uploads` has 0 rows.
- **Backup — VERIFIED:** fresh full `mysqldump`
  `track_tour_db_20261009_222914.sql` (0.43 MB). Round-trip restore into a
  throwaway database proved recoverability: 89 tables, users 16, migrations
  191, orders 7, kyc 1 — identical to live; scratch dropped. The previous only
  candidate, repo-tracked `track_tour_db.sql`, is a stale 0.33 MB dump from
  2026-09-21. The verified backup still lives only on this machine; the off-box
  copy is an outstanding decision.
- **Legacy file inventory (read-only `verification-documents:privatize`):**
  the command would move **3** files (one `user_kyc` row). Separately, ~215
  **unreferenced public files** exist with no database reference — 188 under
  `storage/app/public/businesses/documents/` (~52 MB) and ~27 under
  `storage/app/public/ids/` (~27 MB) — plus 12 already-private files under
  `storage/app/private/businesses/documents/`. Unreferenced files are **not
  covered by the privatization command** and were **archived (2026-10-09)**:
  `tracktour-orphan-public-files-20261009.zip` (76.28 MB,
  SHA-256 `64EB6F47…E5BF`) plus `orphan-manifest.csv` (relative path / bytes /
  per-file SHA-256). Archive verified by extract + re-hash: **215/215 match,
  0 missing, 0 mismatch**; originals left in place, nothing deleted. The
  hardened images ship an Apache `.htaccess` denying legacy URLs, but
  `.htaccess` applies only where Apache serves those files and honors the
  config; it is not a substitute for access controls on the actual storage
  service.
- **Remaining decisions (production still BLOCKED):** confirm the actual
  deployment database/storage target — if Render uses a separate managed MySQL
  instance, that target needs its own migration-history, schema, data, and
  backup review; decide deliberate handling of the 13 pending migrations and
  the 3 stale rows for the local test DB (apply only after a reviewed,
  backed-up run) versus a fresh Render target (all 201 files, no local history
  carries over, unless the local dump is deliberately imported); complete the
  manual off-box copy of the backup + archive and confirm their checksums.

## Tourist Order Rating Persistence — COMPLETE & VERIFIED (2026-10-06)

- **Fix:** tourist ratings are accepted at the canonical `delivered` and `completed` states. The order update and associated review upsert run in a transaction with an order row lock, while a unique nullable `reviews.order_id` prevents duplicate order reviews. Both the order and review persist `delivery_rating`.
- **Schema:** migration adds nullable `reviews.order_id` with a foreign key/unique constraint and nullable `reviews.delivery_rating`. The migration ran through the test suite's fresh test database; no production/VPS database has been migrated.
- **Regression:** `TouristConfirmRatingPersistenceTest` — **6 passed / 35 assertions**; full Laravel suite — **564 passed / 3,097 assertions / 0 failures / 2 skipped**. The prepaid regression fixture now creates the existing paid GCash payment it asserts remains unchanged after rating.
- **Deployment status:** VPS deployment is still pending; Docker Compose and Caddy configuration have not been executed or validated on a Docker host.

## Order → Rider Ping Delivery — Tested End-to-End at Both Layers — COMPLETE (2026-09-25)

Requested: verify that a rider actually receives the order ping (dispatch) and fix it if the rider does not. The dispatch-reliability diagnosis (AGENTS.md §20) blamed eligibility + retry lifecycle, NOT the Socket.IO transport — this phase converts that claim into a real test at both halves of the contract.

- **Laravel → bridge half** (`tests/Feature/DispatchSocketPingContractTest.php`, 4 tests): runs the REAL `SmartDispatchService → NearestRiderService` checkout pipeline and asserts `dispatchToNearest()` actually POSTs `/dispatch` to the socket bridge naming the rider — `deliveryId`, `riderId`, `restaurantLat/Lng`, `restaurantName` — and that a pending `booking_dispatch_logs` offer exists for that rider. Covered on both candidate sources (MySQL `rider_locations` and the live socket radar fallback), multi-rider radar waves (one ping per eligible rider), and the no-candidate case (blind `riderId: null` ping + `parkForRetry` — never a dead end).
- **Bridge → rider socket half** (`tests/js/socket-dispatch-ping.test.js`, 6 tests): boots the REAL `socket-server.js` as a child process on ephemeral ports and proves a connected rider's socket actually receives `order_received_ping` for the dispatched order — preferred-rider ping, radar-fallback ping (no preferred rider), no ping to an unregistered socket, busy preferred rider skipped so the other online rider gets it, missing bridge secret → 401 (loud, not silent), and malformed payload → 400 with no ping. This is the first test to exercise the socket engine's live ping path (previously only pure helper modules were tested).
- **Findings**: no production defect found — riders receive the ping correctly through both the preferred-rider and radar-scan paths. The two initial radar-scan test failures were test-isolation artifacts (a previous test's still-connected rider was equidistant and intercepted the radar ping); fixed in the test by gating each radar case on the engine radar containing exactly its own riders. New root devDependency `socket.io-client` (server `socket.io` was already present).
- **Checkpoint**: socket JS **51/51 passed** (45 prior + 6 new). Full Laravel suite **565 tests / 3,002 assertions / 3 failures / 7 skipped / 2 PHPUnit deprecations** — the 3 failures are the same pre-existing WIP `TouristConfirmRatingPersistenceTest` rating-gate drifts already documented below (my change is additive test-only + one devDependency; no production code, schema or frontend code touched). No schema change.

## Rider "Go Online" Button — Stuck Offline Mid-Trip With Guaranteed-Fail Toggle — COMPLETE & VERIFIED (2026-09-25)

Requested: a rider mid-delivery sees the grey **Go Online** button (looks offline) and tapping it fails — "you're currently in trip, you cannot go offline".

- **Root cause**: `AuthController::logout` unconditionally wrote `rider_status='offline'` even while the rider still had an active `Deliveries` row (any logout / the earlier auto-logout bug mid-trip). After logging back in the store shows `offline` → grey "Go Online" — but `RiderController::toggleAvailability` **409s** because it applies the canonical row-based `hasActiveTrip()` guard ("You are currently on a delivery or trip. Complete it before going offline."). The 409 is the API correctly refusing to free a trip-bound rider; the bug was the stale `offline` status the logout clobbered.
- **Backend fix**:
  - `DeliveryService::riderHasActiveTrip(User)` — the authoritative row-based guard over every active `TripStatus` plus `TripStatus::DELIVERED` (delivered-but-unsettled COD still binds the rider). Single source of truth for both logout and the availability toggle.
  - `RiderController::hasActiveTrip()` now delegates to it (removed the now-unused `TripStatus` import).
  - `AuthController::logout` only writes `rider_status='offline'` when `! riderHasActiveTrip($user)` — mid-trip riders keep their status; idle riders and stuck-`busy` riders with no trip still go offline.
- **Frontend fix** — `DashboardLayout` now consumes `RiderActiveTripContext` (null outside `/rider` routes, inert for every other role) and derives `inTrip` (active delivery **or** pending COD settlement **or** `busy`) and `effectivelyOnline`. The Go Online/Offline toggle is disabled while `inTrip` (tooltip "On a trip — complete the delivery to go offline"), the availability readout shows **On a trip** instead of a grey Online, and the action grid + auto-accept visibility follow `effectivelyOnline`. The button can no longer fire a request the backend is guaranteed to reject.
- **Tests**:
  - `frontend/tests/ui/rider-chrome-trip-state.test.tsx` (3): mid-trip offline rider → `On a trip` + disabled toggle + **no** toggle request issued; idle offline rider → enabled `Go Online` that drives the real toggle call; delivered-but-unsettled COD → treated as mid-trip.
  - `tests/Feature/RiderStayOnlineForTripTest.php` +5: `dataProvider` over `assigned`/`in_transit`/`delivered` → logout does **not** drop a mid-trip rider offline; idle rider logout → offline; stuck-`busy` rider with no trip → cleared to offline.
- **Checkpoint**: backend `RiderStayOnlineForTripTest` **19 passed / 47 assertions**. Full Laravel suite **561 tests / 2,980 assertions / 3 failures / 7 skipped (2 PHPUnit deprecations)** — the 3 failures are the same **pre-existing, documented WIP** `TouristConfirmRatingPersistenceTest` rating-gate drifts already noted below at the "Per-Stop Confirm Item Pickup" checkpoint (they reproduced with unrelated controller changes stashed; this change does not touch tourist confirm/rate). Its `$orderuffy` undefined-variable **error** was fixed (typo `$order` at `TouristConfirmRatingPersistenceTest.php:278`) → previously 1 error, now 0. Frontend Vitest **128 passed / 18 files / 0 failures**; `vite build` clean; `oxlint` clean on changed files (`DashboardLayout.tsx`, `rider-chrome-trip-state.test.tsx`); the two Fast-Refresh `only-export-components` warnings on `RiderActiveTripContext.tsx` are the pre-existing class already present at HEAD. No schema change.

## Rider "Order details" Sheet Made View-Only + Per-Stop "Confirm Item Pickup" Appearing Message — COMPLETE (2026-09-25)

Requested: the rider **Order details** bottom sheet (`RiderOrderInfoSheet`) must be **read-only** — remove Navigate links and every action/confirm — and per-restaurant pickup confirmation must happen in the **appearing message** (`GlobalRiderAlert`) when the rider is within the pickup radius AND that restaurant's items are ready. After all stops are collected, the final "I Picked Up the Food" confirm must remain available.

- **Per-stop appearing message (authoritative, derived)** — `RiderActiveTripContext` now computes `pickupStopPrompt` (`PickupStopPrompt | null`) via `resolveStopArrival` (100 m `STOP_ARRIVAL_THRESHOLD_METERS`) against the authoritative `/pickup-stops` payload: non-null only while `isPickupStage`, stops exist, not fully collected, the current unconfirmed stop is within the radius AND `is_ready`. Purely derived (not one-shot) so it re-targets the next stop after each confirm and disappears when done. `GlobalRiderAlert` renders this per-stop "Confirm Item Pickup" card (restaurant, stop `X of Y`, distance, error, busy) with precedence over the arrival alert — **this is the canonical confirm action**, calling `confirmPickupStop(businessId)` and the existing backend gate + `/pickup-stops/{business}/confirm` endpoint (unchanged). Also added derived `pickupComplete` (all stops collected while still in pickup stage).
- **Final confirm can never strand the rider** — `GlobalRiderAlert` additionally keeps the "I Picked Up the Food" card on screen via `pickupComplete`, even when the one-shot `arrivalAlert` was dismissed earlier (e.g. a "Collect Food" escape while a stop was still pending). The sheet no longer holds a Start Delivery fallback button.
- **Sheet is now view-only** — `RiderOrderInfoSheet` removed: the `NavigateLink` headers (pickup/delivery), the amber Navigate anchor on the active stop, the per-stop "Confirm Item Pickup" buttons, the COD purchasing-cash display + "Confirm Cash Received" button (`receiveCashMutation`), and the "All food collected — …" / Start Delivery action block. The sheet keeps the read-only stop cards (sequence, `${n} items · ~${m} min prep`, readiness chip, item list, distance/You've arrived, reason, `Collected ✓`), the Route box with planned drop-off ETA, and the X/Y confirmed header. Unused imports removed (`useMutation`, `useQueryClient`, `post`, `Navigation`, `Truck`). The separate tourist-cash settlement screen (`RiderDeliveriesActive` "Confirm Cash Received") is the COD settlement flow and was intentionally untouched.
- **Tests updated** — `rider-order-info-sheet-pickup.test.tsx` second test now asserts the sheet is view-only (no Confirm Item Pickup / Navigate / Confirm Cash Received / Start Delivery, no `/pickup-stops/:id/confirm` post); `global-rider-alert-gate.test.tsx` mock gained the new context fields (`pickupStopPrompt`, `confirmPickupStop`, `confirmStopBusy`, `confirmStopError`, `pickupComplete`) and a new `describe` locking the per-stop message (render within radius+ready, precedence over the arrival alert, confirm-error surfacing, busy disable, confirm wired to `confirmPickupStop(businessId)`) plus the all-collected final-confirm fallback.
- **Checkpoint**: frontend Vitest **128 passed / 18 files / 0 failures**; `vite build` clean (pre-existing chunk-size warning only); `oxlint` clean on changed files (only pre-existing Fast-Refresh warnings on the context export). Socket JS **45/45 passed**. No backend/schema changes — the rider-acceptance gate, one-active-delivery rule, COD settlement, and group-checkout architecture are untouched.

## Business Owner "Food Preparation" Card — Live Time-Remaining Countdown + Per-Item Readiness (2026-09-25)

Requested: the Food Preparation card's **Time Remaining** must be a real ticking countdown (it showed `—`), shown per order item.

- **Root cause of `—`**: the detail card only rendered the `PreparationCountdown` when `order.status === 'preparing'` and keyed it off server `predicted_ready_at`. The UI's "Start Preparing" action (`accepted → preparing`) calls `PATCH /business-owner/orders/{id}/status`, but `BusinessOwnerOrderController::updateStatus` only flipped the status — it never set `preparation_started_at`/`predicted_ready_at` (those are set by `PreparationStartService::startForOrder` on the rider-acceptance path), so any order entering `preparing` through the manual button had `predicted_ready_at = null` → countdown rendered `—`.
- **Backend fix** — `BusinessOwnerOrderController::updateStatus`: when the target status is `preparing` and `predicted_ready_at` is still null, it now arms the canonical timer (`preparation_started_at`, `predicted_ready_at = now + effectivePreparationMinutes`, `predicted_preparation_seconds`, `preparation_time`) via `PreparationStartService`, so the manual start path produces a working countdown exactly like the rider-acceptance path. Additive-only; the rider-acceptance gate (§4.2) is unchanged.
- **Frontend — shared util**: new `deriveReadyAt()` in `shared/utils/index.ts` returns `predicted_ready_at` when present, else derives `preparation_started_at + preparation_time` — so a live `MM:SS` countdown shows whenever prep has started, even on legacy/edge rows. Used by the Orders list (`BusinessOwnerOrders.tsx` Time Remaining row) and the Order detail card.
- **Frontend — detail card** (`BusinessOwnerOrderShow.tsx`): Time Remaining now counts down whenever `preparation_started_at` exists (and the order is not post-prep), with the Estimated Ready row following the same deadline; the order-level **Priority** row (derived from the fast-delivery tip) was replaced by a **Item Readiness** block listing each active item with its own status chip (Ready / Preparing + per-item countdown / Pending), matching the user's request for per-item readiness.
- **Tests**: backend `RestaurantPreparationTimerTest` +1 (`test_manual_start_preparing_arms_the_countdown`: PATCH status `preparing` on an accepted pickup order arms `preparation_started_at`/`predicted_ready_at`/`predicted_preparation_seconds` and exposes `preparation_time`). Frontend `business-owner-orders-live-updates.test.tsx` +1: detail page with `predicted_ready_at: null` but prep started still shows a live `MM:SS` countdown, Estimated Ready, and the Item Readiness block with both a `preparing` and a `ready` item.
- **Checkpoint**: frontend Vitest **123 passed / 18 files / 0 failures**; `vite build` clean (pre-existing chunk-size warning only); `oxlint` clean on changed files (only the pre-existing `formatCountdown` export warning remains in `PreparationCountdown.tsx`). Backend `RestaurantPreparationTimerTest` **12 passed / 106 assertions**; gate/lifecycle suites (`PreparationStartServiceGateTest|RiderAcceptanceGateTest|GroupedOrderDeliveryLifecycleTest`) **18 passed / 188 assertions**. Full Laravel suite **556 tests / 2,968 assertions / 7 skipped / 4 failures** — the 4 failures are the same pre-existing WIP `TouristConfirmRatingPersistenceTest` issues (`$orderuffy` + rating-422 assertions; reproduced with my controller change stashed, so untouched by this fix). No schema change.

## Per-Item Preparation Timer + Manual "Ready for Pickup" on Business Owner Orders; Completed Action Removed — COMPLETE (2026-09-25)

Requested: in the business-owner Orders screens, every order item must carry **its own countdown timer** plus a **manual button** to set it `ready` for pickup (independent of the shared order-level countdown), and the **"Complete" action button must be removed** because a business owner cannot set an order to `completed`.

- **Frontend — Orders list (`BusinessOwnerOrders.tsx`)**: each expanded `ItemCard` now shows its own dish-level clock computed from that item's own window — `itemPredictedReadyAt()` = `preparation_started_at + preparation_time` minutes (per-item `preparation_started_at` is stamped by `PreparationStartService` when prep starts) — rendered as a `PreparationCountdown` under the item's `StatusBadge`, plus a "Mark Ready for Pickup" button that `PATCH`es the canonical item endpoint `/business-owner/orders/{order}/items/{item}/status` with `{ status: 'ready' }` and invalidates `['bo-orders']`. The button renders only while the order is in a preparable state (`accepted`/`preparing`) and the item is not already `ready`; the backend rider-acceptance gate (§4.2) is unchanged and still rejects item-ready on a riderless delivery order.
- **Frontend — Order detail (`BusinessOwnerOrderShow.tsx`)**: the same per-item timer renders in the Prep Status column of the items table (next to the existing per-item Mark Ready button); the `ready → completed` "Complete" transition was removed from `ORDER_TRANSITIONS`, so the Actions panel can no longer offer completion (it falls back to "No actions available for this status." when `ready`).
- **Backend rule (authoritative)**: `UpdateOrderStatusRequest` no longer accepts `completed` (`in:preparing,ready,cancelled`, message updated), and `BusinessOwnerOrderController::updateStatus` dropped its `completed_at = now()` stamping branch — a business owner can never flip an order to `completed` through any order-status endpoint. Completion remains owned by the tourist/rider/settlement flow (tourist confirm → completed for prepaid; COD `settle-cod` → completed; staff may still set `completed` via `StaffUpdateOrderStatusRequest`). Per-item status never accepted `completed`, so the item API needs no change.
- **Tests reconciled (AGENTS.md §12)**: `CompletionConsistencyTest::test_business_owner_marking_order_completed_stamps_completed_at` → renamed `test_business_owner_cannot_mark_order_completed` and now asserts a **422** + order status unchanged + `completed_at` stays `null`. New frontend UI tests in `business-owner-orders-live-updates.test.tsx`: (1) a `preparing` item renders a per-item `MM:SS` timer and a "Mark Ready for Pickup" button that posts the item status endpoint; (2) the detail page in `ready` state offers **no** Complete button and shows "No actions available for this status.".
- **Checkpoint**: full Laravel suite **544 passed / 7 skipped (known env: 5 GD + 2 SQLite-only) / 2,958 assertions / 4 failures** — the 4 failures are the same pre-existing WIP `TouristConfirmRatingPersistenceTest` issues (undefined `$orderuffy` + rating-422 assertions; reproduced with my three changed files stashed, so untouched by this change). Frontend UI **119 passed / 17 files / 0 failures**; `vite build` clean (pre-existing chunk-size warning only); `oxlint` clean on the changed files. Socket JS **45/45 passed**. No schema change.

## Admin Riders — Editable Delivery Fare Policy (Standard Fare + Additional Fees) (2026-09-25)

Requested: the standard fare and additional fees used by the rider delivery-fee calculation must be dynamic/configurable by the Tourism Office, surfaced on the Admin **Riders** page.

- **Backend provider**: new `App\Services\DeliveryFareSettings` (singleton, registered in `AppServiceProvider`) reads the fare policy from `tourism_settings` rows keyed `delivery_{field}` (`base_fare`, `included_kilometers`, `per_kilometer`, `minimum_fee`, `service_adjustment`, `surge_multiplier`), falling back to the existing `config('delivery.*')` defaults when no row exists. `save()` persists all six values atomically in one transaction, re-floors precision to 2 decimals, resets its per-request cache, and returns the effective snapshot. The canonical fee formula is unchanged; only the source of the numeric inputs changed.
- **Authoritative consumption**: `DeliveryFeeService::calculateOrderDeliveryFee` and `OrderResource::delivery_fee_details` now use `DeliveryFareSettings` getters instead of raw `config('delivery.*')` reads, so a saved fare affects new quotes, order placement, rider `rider_delivery_earnings` (= delivery fee), and every fee-breakdown render. Pre-existing orders keep their persisted `delivery_fee`; only the display breakdown reflects the current policy (same behavior as before with config).
- **Admin API** (`AdminRiderController`, inside the existing `role:bansud_tourism_office` group): `GET /api/admin/riders/fares` (current effective policy) and `PUT /api/admin/riders/fares` (validated numeric policy; `min:0` guards) — registered before `GET /riders/{rider}` so model binding never swallows `fares`. Every update writes an `activity_logs` row (`rider_fare_settings.updated`, admin id, before→after deltas, IP/UA).
- **Frontend**: the Admin Riders list page (`AdminRiders.tsx`) now leads with a **Fare Policy** card — six numeric inputs (Base Fare, Included Kilometers, Per-Kilometer Rate, Minimum Fee, Service Adjustment, Surge Multiplier) + a Save action that `PUT`s the settings, surfaces success/error alerts, and shows the fee formula for operators. `API_ENDPOINTS.ADMIN.RIDERS_FARES = '/admin/riders/fares'`.
- **Notes**: the client-side *fallback* estimate constants in `TouristFoodCart.tsx` are unchanged by design — they only render while the authoritative server quote is loading and are always overridden by the response. Ride-hailing vehicle fares (`TransportationService`) are a separate feature and were intentionally left out of scope.
- **Tests**: `AdminApiTest` gains 7 tests (18 total in the class): defaults match config, update persists + round-trips, **updated fares drive the actual `DeliveryFeeService` math** (OSRM-faked 5 km → base 60 / included 1.5 / per-km 12 / adjustment 10 / surge 1.25 → distance charge 42, delivery fee 140), zero-values persist, unknown keys ignored, negative values 422, audit log row written, non-admin 403 on GET and PUT.
- **Checkpoint**: AdminApiTest **18 passed / 85 assertions**. Full Laravel suite **544 passed / 7 skipped / 2,958 assertions / 4 failures** — the 4 failures are pre-existing in the untracked WIP `TouristConfirmRatingPersistenceTest` (undefined `$orderuffy` variable at line 278 plus rating-422 assertions; the file touches no fare/order-fee code) and are not introduced by this change. Frontend `vite build` clean; `oxlint` clean on the changed files (unchanged files keep their pre-existing `BusinessOwnerBookingCalendar.tsx` rules-of-hooks errors); Vitest 8 failures are all in unrelated untracked WIP UI tests. No schema change (reuses `tourism_settings` + `activity_logs`).

## Pickup-Stops Panel Moved Into the Rider "Order details" Panel — COMPLETE (2026-09-24)

Requested: the "Pickup Stops · X/Y confirmed" block currently floating over the rider map should live in the rider **Order details** panel — the draggable bottom sheet (`RiderOrderInfoSheet`) that renders directly below the Service Types / My Destination / Diagnostics / Auto accept quick-action grid in the shared rider layout (`DashboardLayout`).

- **Move**: the full pickup-stops content (header + X/Y counter, COD purchasing-cash blocks + "Confirm Cash Received" + `purchasing_cash` amount, Route box with planned drop-off ETA, per-restaurant stop cards with `Confirm Item Pickup` / `Collected ✓`, arrival-aware unlock, `confirmStopError`, and the `All food collected — you can now leave for delivery` + Start Delivery/Confirm Pickup action) moved verbatim from the `RiderMap` floating overlay into the expanded `RiderOrderInfoSheet` content. It reuses the exact same canonical sources: `pickupStopsData` from `RiderActiveTripContext` (no duplicate `/pickup-stops` request), `resolveStopArrival` + `formatStopDistance` for the local unlock, the context `confirmPickupStop`/`confirmStopBusy`/`confirmStopError`, `busy`/`actionError`, and the context `onArrivedPickup`/`onMarkPickedUp` (the gate-blocked `picked_up` stays enforced server-side + context-side). The drop-leg OSRM ETA (`useOsrmRoute`) moved with the Route block (the only new network the sheet owns); the map page therefore no longer issues a second OSRM request.
- **RiderMap cleanup**: removed the overlay panel + dead locals/imports (`isPickupStage`, `receiveCashMutation`, `isCod`/`purchasingCash`/`cashIssued`/`cashReceived`/`collectedCount`, `resolveStopArrival`, `pickupNextAction`/`pickupNextLabel`, drop-plan OSRM block, `Wallet`/`Package` icons, unused `queryClient`). The map keeps the cockpit, route polyline (`resolvePickupRoute` on `purchaseStops`), stop-number markers, and earnings card unchanged.
- **Tests**: new `frontend/tests/ui/rider-order-info-sheet-pickup.test.tsx` (2 tests) rendering `RiderOrderInfoSheet` inside `RiderActiveTripProvider`: (1) expanding the sheet surfaces "Pickup Stops · 1/2 confirmed" with both stop cards, prepaid wording and "Collected ✓"; (2) confirming a stop posts the canonical `/rider/deliveries/7/pickup-stops/2/confirm` and the header advances to "2/2 confirmed" with the leave-for-delivery callout.
- **Checkpoint**: frontend UI **79 passed / 13 files / 0 failures**; `vite build` clean (only the pre-existing chunk-size warning). Laravel suite unchanged — **519 passed / 7 skipped (known env: 5 GD + 2 SQLite-only) / 0 failures / 2,855 assertions**. No backend/schema changes.

## Admin Business Categories — Adding a Document 500'd on `required_fields` — Fixed (2026-09-24)

`POST /api/admin/business-categories/{category}/documents` (`AdminBusinessCategoryController::addDocument`) returned **500** `SQLSTATE[HY000]: General error: 1364 Field 'required_fields' doesn't have a default value`. The `required_documents.required_fields` JSON column is NOT NULL with no default (migration `2026_07_23_120000_restructure_required_documents_table.php`), but `addDocument` omitted it on `RequiredDocument::create(...)`. Every other creation path supplies it (e.g. `TourismOfficeDocumentController::addCategoryDocument` defaults to `['document_number','issue_date','expiration_date']`).

- **Fix (authoritative layer)**: `AdminBusinessCategoryController::addDocument` now validates `required_fields => nullable|array` and defaults it to `['document_number','issue_date','expiration_date']` on create — matching the canonical tourism-office pattern.
- **Tests**: added `AdminApiTest::test_admin_can_add_document_to_category` (posts a document without `required_fields`, asserts 200 + row persisted) — regression guard against the 1364.
- **Checkpoint**: full Laravel suite **519 passed / 7 skipped (known env: 5 GD + 2 SQLite-only) / 0 failures / 2,855 assertions** (includes the new test).

## P14 — Tourist Delivery-Confirmation Gate — COMPLETE & VERIFIED (2026-09-24)

Requirement: a food delivery may only reach `delivered` when the **tourist** confirms receipt at the drop-off. The rider may never mark a food delivery `delivered` on their own (422). Standalone transport rides stay rider-driven and never hit the gate. COD stays `delivered` + cash_due frozen until the rider settles the cash; prepaid completes (`completed`, order terminal, rider released) on confirmation.

- **Gate fix (authoritative layer)**: `RiderDeliveryController::updateStatus` (`PATCH /rider/deliveries/{d}/status`) and the defense-in-depth `RiderMapController::updateDeliveryStatus` (currently unrouted) now evaluate `NearestRiderService::requiresTouristConfirmation()` **BEFORE** the status write inside the locked transaction. Previously the check ran after the write, so a rejected rider `delivered` still committed the row to `delivered` (never reverting), which masked real tourist confirmations as idempotent no-ops and never stamped the confirmation fields. The `tourist_confirmation_required` 422 now leaves the delivery untouched at `arrived_destination`.
- **Controller + route**: `Tourist\FoodController::confirmDelivery` (`POST /tourist/food/order/{order}/confirm-delivery`, `TokenOnlyAuth` + `role:tourist`) — ownership guard (`order.user_id !== Auth::id()` → 403), calls `NearestRiderService::confirmDeliveryByTourist()` (transactional, row-locked, idempotent re-confirm, `\InvalidArgumentException` → 422), then dispatches `DeliveryStatusChanged` post-commit so `SyncOrderStatusFromDelivery` (+ realtime rooms) follow the authoritative end state (`delivered` for COD, `completed` for prepaid).
- **Model/migration**: `Delivery::$fillable` gains `delivery_confirmed_at` / `delivery_confirmed_by` (columns already defined in the surviving `2026_09_24_000006_add_delivery_confirmation_and_actual_pickup_to_deliveries_table.php` migration; the earlier duplicate `000006` file that caused a `duplicate column` cascade was removed).
- **Tests**: new `tests/Feature/TouristConfirmDeliveryTest.php` (9 tests): rider delivered 422 + delivery untouched, prepaid confirm → completed (order + completed_at + earning + rider released + confirm stamped), COD confirm → delivered (cash_due frozen, order delivered, not terminal) then settle-cod → completed, idempotent re-confirm, other-tourist 403, rider-role 403, before-arrival 422, unauthenticated 401, transport ride stays rider-driven. Reconciled per §12: `CodOrderToSettlementFlowTest`, `CompletionConsistencyTest`, `PurchasingCashFlowTest` e2e (group buyer is now a real `tourist` instead of the business owner), `ReadyToDeliveredOrderSyncTest` (added customer user + split the proximity test into a tourist-confirmation-completed event test).
- **Checkpoint**: full Laravel suite **518 passed / 7 skipped (known env: 5 GD + 2 SQLite-only) / 0 failures / 2,852 assertions**. Frontend unchanged this task — Vitest **77 passed / 12 files / 0 failures**, `vite build` clean (pre-existing chunk-size warning only). Stray `test-run.txt`/`test-run2.txt` removed.

## Bansud Test Data — Business Owner Accounts + Complete Registry Records (2026-09-24)

Seeded the Bansud business/attraction registry with one approved `business_owner` testing account per entity plus complete records, through new `database/seeders/BansudTestDataSeeder.php` (pattern-matched to `RestaurantTestSeeder` and the attraction `business_details` contract). Idempotent: existing accounts/businesses are re-used, missing details/menu are backfilled.

- **Restaurants (category `Restaurant`)** — Eksklusibo Grill & Restaurant, Green Thumb Restobar: full profile (hours, coords, price range, business days/hours, legal entity, capital, floor area, etc.), `business_details` (seating, service type, cuisine, facilities, services), and a 4-category / 18-item menu (`offering_categories` + `offerings`, status `available`). `restaurant_wallets` auto-provisioned by the existing `Business::saved` hook.
- **Tourist spots & attractions (category `Tourist Attraction`)** — Bansud Municipal Park and Plaza, Bansud Museum, Bato Viewing Hills, Batong Buwaya River, Manihala Waterfalls, Paypay Ama Waterfalls, Rosacara Rolling Hills, Sunken Cemetery: full profile + `business_details` (`attraction_type`, `entrance_fee`, `best_time_to_visit`, `activities`). Each synced its category modules via `syncModulesFromCategory()`.
- **Accounts** — `eksklusibo.grill@bansud.test`, `greenthumb.restobar@bansud.test`, `park.plaza@bansud.test`, `bansud.museum@bansud.test`, `bato.viewinghills@bansud.test`, `batong.buwaya@bansud.test`, `manihala.falls@bansud.test`, `paypayama.falls@bansud.test`, `rosacara.hills@bansud.test`, `sunken.cemetery@bansud.test` — all `approved` business owners, password `password123`, with `user_profiles`.
- **Representation decision**: tourist spots were inserted as **approved Tourist Attraction businesses** (not `tourist_destinations`) because (a) the canonical manageable entity for a log-in/testing account is a business owned by that account, and (b) the tourist-facing `/api/tourist/destinations` feed already merges approved `Tourist Attraction` businesses with legacy `tourist_destinations`, so the spots render on the tourist app without duplicating the feed. Re-run with `php artisan db:seed --class=BansudTestDataSeeder`.
- **Database verification**: 10 accounts (users 21–30) + 10 businesses (IDs 9–18), 8/8 attractions with 4 details each, 2 restaurants with 4 categories + 18 offerings + wallet rows; no migrations added.

## Business Owner Orders Now Live-Update on Rider Accept & Timer-0 Ready — Complete (2026-09-24)

Requirement: tourist order → needs rider acceptance → appears on the business-owner Orders screens → rider accepts → order becomes `preparing` and a countdown (a MAX of the item `preparation_time` snapshots, shortened by the restaurant's priority-tip tiers) starts → at 00:00 the items + order auto-flip to `ready` for pickup (manual `mark-ready` also exists). **The pipeline already existed as the canonical backend architecture** (`NearestRiderService::handleRiderResponse` calls `PreparationStartService::startForDelivery` on accept `NearestRiderService.php:924`; the minute `orders:advance-preparation` scheduler auto-completes due countdowns in `PreparationStartService::completeDuePreparations`), fully locked by `RestaurantPreparationTimerTest` / `RiderAcceptanceGateTest` / `PreparationStartServiceGateTest`. The gap was **visibility**: only the Kitchen screen subscribed to the authorized `business:{businessId}` socket room, so on the Orders list and Order detail pages a rider acceptance (→ preparing + countdown) or the timer hitting 00:00 (→ ready) stayed stale until a manual refresh.

- **Fix — wire the existing notifier**: `BusinessOwnerOrders.tsx` and `BusinessOwnerOrderShow.tsx` now mount `useBusinessSocketNotifier` (mints the HMAC business-room token, joins `business:{id}`) and invalidate `['bo-orders']` / `['bo-order', id]` on every canonical event (`order.status.changed`, `delivery.assigned`, `rider_assigned`, `delivery.status.changed`, `trip_cancelled`, `dispatch_status_update`). Rider accept and auto-ready now appear live; a small "Live" chip mirrors the Kitchen indicator. Best-effort by design: when the token/socket is unavailable the pages fall back to manual HTTP refresh exactly as before (no polling added).
- **Tests**: new `frontend/tests/ui/business-owner-orders-live-updates.test.tsx` (3 tests) driving the real pages through mocked api + fake Socket.IO: (1) `delivery.assigned` → list refetches → `preparing` + a running `MM:SS` countdown render; (2) `order.status.changed` (preparing→ready) on the detail page → refetch → countdown cleared, order + items show Ready (proves the timer-0 auto-ready is visible live); (3) no selected business → socket/token never opened, page still renders via HTTP.
- **Checkpoint**: frontend UI **77 passed / 12 files / 0 failures**; `vite build` clean (only the pre-existing chunk-size warning); `oxlint` clean on the three changed files (the two `BusinessOwnerBookingCalendar.tsx` rules-of-hooks errors are pre-existing, untouched). Laravel suite unchanged **508 passed / 7 skipped (known env: 5 GD + 2 SQLite-only) / 0 failures / 2,787 assertions**. No backend/schema changes.
- **Note on scope**: priority-tip countdown shortening remains restaurant-opt-in (`priority_preparation_reduction_enabled`, default off) per the existing tested decision; flipping it to always-on was intentionally out of scope.

## Ride-Hailing Orders Leaked Into Business Owner Orders Page — Fixed (2026-09-24)

Reported: Order `TRP-6AB4D7611BA25` (transport, "Ride: Motorcycle (1 pax)") appeared in the business owner Orders page under "Pending". Root cause: `TransportationService::createRide()` hard-coded `business_id => 1` on every ride order, so every ride was stamped onto whichever business happened to own id 1 (here "John Jobert's Restaurant"). Beyond the owner list, that fake business attribution also leaked ride cash into that restaurant's dashboard KPIs, sales/report/export queries and — worst — the COD/GCash restaurant settlement (a completed ride would credit business 1's RestaurantWallet through `settleCodDelivery`/`recordGcashSettlement`).

- **Fix A — canonical ride isolation**: `database/migrations/2026_09_24_000005_make_orders_business_id_nullable_for_transport_rides.php` makes `orders.business_id` nullable (FK guarded by `Schema::hasIndex`, since the dev schema no longer carries `orders_business_id_foreign`) and nulls every existing `order_type = 'transport'` row. `TransportationService::createRide()` now writes `business_id => null` — a ride has no owning restaurant, so owner order lists, dashboards, sales ledgers, exports and settlement are all naturally excluded (all are `whereIn('business_id', ...)`-based).
- **Fix B — settlement guards**: `OrderSettlementService::recordGcashSettlement()` returns `null` for `order_type === 'transport'` (fare is never a restaurant earning); `CodSettlementService::recordAllocations()` returns an empty collection for transport orders so a COD ride settle books its payment + rider earning but never a restaurant/Tourism Office split. Existing ride-rating guards (`if ($order->business_id)`) already prevented business reviews for rides.
- **Tests**: new `test_transport_ride_orders_are_isolated_from_business_owner_orders` in `BusinessOwnerApiTest` (ride never lists under the owner's orders, owner `show` is 403, ride `business_id` is null); `TouristTransportContractTest` ride-rating test updated to assert a ride creates **no** business review (drift reconciled per §12 — rides have no restaurant); `DispatchNoRiderRetryTest` transport fixture now uses `business_id => null` to encode the canonical rule.
- **Checkpoint**: full Laravel suite **508 passed / 7 skipped (known env: 5 GD + 2 SQLite-only) / 0 failures / 2,787 assertions**. Migration applied to the dev MySQL DB and verified (`orders.business_id` nullable; order 17 `business_id = null`).

## Unified Pickup-Stop Flow (COD + Prepaid) & "Payment Settled?" Step — COMPLETE (2026-09-24)

Requirement: per-restaurant "Confirm Item Pickup" sequence for group orders, one stop per restaurant, gated by route order + pickup radius + restaurant READY — enforced on the backend — for **both** COD and prepaid group orders, advancing the leg stop-by-stop until all stops are collected; then, after `delivered`, a COD delivery that still holds collected cash surfaces a "Payment settled?" step before the rider is released. Backend already enforced the rule; this task wired backend authority through a canonical `/pickup-stops` payload and rebuilt the rider frontend on it.

- **Backend (authoritative)** — `delivery_pickup_stops` migration + `DeliveryPickupStop` model; `app/Services/PickupSequenceService.php` (ensureStops + currentStop COD-aware + transactional `confirmStop` with route-order/radius/READY gate, mark purchases compatible); `app/Http/Controllers/Rider/RiderPickupStopController.php` (GET `/rider/deliveries/{d}/pickup-stops`, POST `.../pickup-stops/{business}/confirm`); the `picked_up` + `in_transit` gate swapped from the old repurchase gate to `PickupSequenceService::allConfirmed`. `PickupSequenceFlowTest` (5 tests / 79 asserts).
- **Frontend — shared contracts**: new `frontend/src/features/rider/pickup-stops.ts` (stop payload types + `pickupStopReasonLabel`/`pickupReadyLabel`); `gating.ts` generalized from COD-only to `{ isPickupStage, hasStops, fullyCollected }` — the pickup gate now blocks **prepaid** group orders too (stops-driven, not COD-driven); `pickup-route.ts` + `stop-arrival.ts` status unions widened to `'pending' | 'collected'`.
- **Frontend — context** (`RiderActiveTripContext.tsx`): one unified query `['rider-delivery-pickup-stops', id]` (shares the map's cache key, no duplicate requests) replaces the old purchases gate; `confirmPickupStop` → canonical POST + refetch; `/rider/deliveries/active` poll drives `pendingSettlement` (a `delivered` + `is_cod` row — the map poll drops `delivered`, the active list keeps COD pending settlement) and `settleCod` → POST `/settle-cod` (invalidates active + map-location, re-fetches `/user` to reconcile rider release).
- **Frontend — UI**: `RiderMap.tsx` rebuilt around `pickupStopsData` — "Pickup Stops · X/Y confirmed" panel with per-stop Confirm Item Pickup (enabled when `stop.can_confirm || (arrivedAtStop && stop.is_ready)`, ready chip, items, reason label; Buy/Collect legacy buttons removed), route box now shown for COD and prepaid; `GlobalRiderAlert.tsx` gained the "Payment settled?" dark overlay (COD cash entry keyed to `cash_due`, exact-amount + change preview, `settleBusy`/`settleError`, disabled until received ≥ due) — fires only for COD because prepaid completes on the backend at `delivered`.
- **Tests** — new `frontend/tests/ui/rider-pickup-stops-flow.test.tsx` (3): gate stays shut until every stop is confirmed (prepaid, patch never fires), confirm posts then refetch opens the gate, delivered-unsettled COD surfaces the payment step + `/settle-cod` posts, delivered prepaid shows none. `rider-pickup-gate.test.ts` reconciled to the hasStops contract (prepaid groups now blocked) per §12 drift rules — old `isCod` input removed.
- **Checkpoint**: full Laravel suite **508 passed / 7 skipped (known env: 5 GD + 2 SQLite-only) / 0 failures / 2,787 assertions**. Frontend UI **74 passed / 11 files / 0 failures**; `vite build` clean; `tsc --noEmit` clean for all changed rider files (remaining repo tsc noise is pre-existing and unrelated to the Vite build); `oxlint` on changed files shows only the pre-existing structural `only-export-components` warning.

## Rider Drop-Off Route Draws Instantly on Pickup Confirm — Fixed (2026-09-24)

Requirement: after confirming pickup, the map must show the route to the destination drop-off location the **moment** the rider taps confirm. The drop leg already existed (`RiderMap.tsx` `isDropLeg` → `useOsrmRoute` polyline), but `tripState` derived only from the server-polled `activeDelivery.status` (10 s poll + refetch round-trip), so the route lagged behind the confirm tap.

- **Fix A — `frontend/src/features/rider/context/RiderActiveTripContext.tsx`**: added an optimistic `picked_up` override. `pickupMutation.onMutate` sets `optimisticStatus = 'picked_up'` the instant `onMarkPickedUp()` runs (both the global arrival alert and the map purchasing panel call it); `tripState` now derives from `effectiveStatus = optimisticStatus ?? activeDelivery.status`, so `OUT_FOR_DELIVERY` (the drop leg + "Delivering" cockpit) is reached synchronously. `onError` reverts to the server truth on rejection (e.g. COD gate 422). A reconciliation effect clears the override once the authoritative status reflects the pickup or the trip ends — no gap in between. Server status stays authoritative everywhere else (arrival alerts still fire only from real status/`nearDropoff`; the map purchases panel still gates on real `isPickupStage`). Also cleaned the pre-existing unused `id` param in `completeMutation.onSuccess`.
- **Fix B — `frontend/src/features/rider/components/GlobalRiderAlert.tsx`**: the exit-animation confirm label no longer infers the leg from `tripState` (which now advances optimistically); it retains the alert kind that triggered the exit (`exitAlertKind`), so the 260 ms exit still correctly shows the pickup label.
- **Tests** — new `frontend/tests/ui/rider-optimistic-pickup-route.test.tsx` (3 tests) exercising the real provider through a mocked api: (1) flips to `OUT_FOR_DELIVERY` while the confirm PATCH is deliberately held in flight (proves the optimistic path, not the poll); (2) stays `OUT_FOR_DELIVERY` after the authoritative poll reports `picked_up`; (3) reverts to `ARRIVED_AT_PICKUP` on server rejection.
- **Checkpoint**: frontend UI **39 passed / 7 files / 0 failures**; `vite build` clean (only pre-existing chunk-size warning); `oxlint` on changed files reports only the pre-existing structural `only-export-components` warning (hook + component co-export, intentional). Backend untouched this task.

## Deployment Prep — Vercel (FRONTEND) + Railway (LARAVEL / SOCKET / MYSQL) — Ready (2026-09-24)

Made the project deployable in the requested split: **react SPA → Vercel**, **Laravel API + scheduler + queue worker + Socket.IO + MySQL → Railway**. Vercel cannot run PHP/MySQL/WebSockets, so the backend and realtime engine live on Railway (managed services).

- **Frontend (`frontend/`)**: `src/shared/services/api.ts` `baseURL` is now `VITE_API_URL || '/api'`; `src/shared/utils/index.ts` asset origin falls back to `VITE_API_URL`. Added `frontend/vercel.json` (SPA fallback rewrite, Vite build/output) and `frontend/.env.example` (`VITE_API_URL`, `VITE_SOCKET_URL`, `VITE_PAYMONGO_PUBLIC_KEY`, `VITE_API_ORIGIN`). `.env` files remain untracked — no secrets reach Vercel.
- **Laravel API (repo root)**: `Dockerfile` (PHP 8.2 + Apache + GD/zip/intl/curl + tesseract OCR) with `docker/apache-vhost.conf`, `docker/supervisord.conf` (Apache + `schedule:work` + `queue:work database`), `docker/start-container.sh` (waits for MySQL, `migrate --force`, `storage:link`, package discover, key generate-if-missing), `docker/opcache.ini`. `.env.example` gained a Deployment block (`FRONTEND_URL`, `SANCTUM_STATEFUL_DOMAINS`, Railway var list).
- **Socket.IO**: `Dockerfile.socket` (node:22-alpine, `socket.io` only, exposes 3001 browsers / 3002 Laravel bridge; shared `SOCKET_BRIDGE_SECRET`).
- **Docs**: `docs/DEPLOYMENT.md` — step-by-step Railway (MySQL data service, API, socket) + Vercel setup, env tables, PayMongo webhook URL, uploads volume, verification checklist.
- **Tests**: socket JS **45/45 pass**; frontend `vite build` clean; `npm run lint` clean of new violations (pre-existing warnings only). Full Laravel suite **478 passed / 7 skipped (known env) / 0 failures / 2,532 assertions** — no runtime PHP code touched.
- **Required at deploy time** (no code): set `VITE_*` on Vercel; set `APP_KEY/DB_*/PAYMONGO/SOCKET_*` on Railway; PayMongo webhook → API `/api/payments/webhook`; volume at `/var/www/html/storage/app/public` for uploads; seed base data if empty DB.

## Rider Still No Ping — Scheduler Not Running + Transport Retry Dead-End — Fixed (2026-09-24)

Reported: rider #14 (now on `food`, available, fresh GPS) still received no order-delivery alert. Investigation found **two distinct blockers** beyond eligibility:

1. **The Laravel scheduler was not running** on the dev box. A checkout-time dispatch failure parks the delivery at `no_rider_available` + `dispatch_retry_at` (`NearestRiderService::parkForRetry`), and only the `Schedule::command(DispatchScheduledDeliveries)` loop (`routes/console.php`) retries it. With `schedule:work`/cron absent, delivery #12 (food, `waiting_restaurant`) sat parked at retry_at 07:40 with `dispatch_attempts=0` at 08:24 — so when rider #14 came online at 08:05, no retry ever re-pinged him. `no_rider_available` is a retryable park, not terminal (`dispatch_failed`, 60-min cycle deadline, is terminal).
2. **Transport (ride-hailing) retries dead-ended in the scheduler.** `ScheduledDispatchProcessor::DISPATCHABLE_ORDER_STATUSES` only accepted `waiting_restaurant/accepted/preparing/ready`, but transport orders live at `pending` for their whole rider-wait — so a transport delivery that missed the instantaneous checkout dispatch could never be re-offered (delivery #13, order `pending`, parked forever). Additionally `processDelivery` hard-coded `'food'` as the dispatch service type, so even if selected, a transport retry polled the wrong rider cohort.

- **Fix A — `app/Services/ScheduledDispatchProcessor.php`**: new `orderIsDispatchable()` accepts a transport order in `pending` alongside the restaurant statuses; `processDelivery` now derives the service type from the order (`transport` vs `food`) so a ride retry offers its own rider cohort. `dueDeliveryIds()` `whereHas` mirrors the transport-`pending` rule.
- **Fix B — operational**: started `php artisan schedule:work` (background, PID recorded at time of fix) so the parked-retry loop actually runs; rider #14 brought online with `current_service=food`. Immediate `php artisan schedule:dispatch` pass: delivery #12 → `notified` with a `pending` offer (#39, 1.278 km) for rider 14 (`[COD Dispatch] delivery=12 eligible riders=1 riders=[14]`). Transport delivery #13 retried with its own cohort (`eligible riders=0`: rider 18/20 stale/offline, 14 on food).
- **Tests** — `tests/Feature/DispatchNoRiderRetryTest.php` +2: parked transport delivery is retried and offered to a **transport** rider only (food rider untouched); a `pending` transport order does not leak into food selection (a `pending` food order is still never dispatched; `waiting_restaurant` retries).
- **Checkpoint**: full Laravel suite **473 passed / 7 skipped (known env) / 0 failures / 2,493 assertions**. No schema or frontend changes.
- **Notes**: a rider must be (a) online, (b) on the service the order uses, and (c) within the COD GPS/radius gates for a ping. The scheduler must stay running for parked-retry recovery.

## Stationary Heartbeat Now Refreshes `recorded_at` — Fixed (2026-09-24)

A successful `POST /api/rider/map/location` returning `{ moved: false, interval: 30, delivery: null }` revealed dead code in the heartbeat feature. `RiderMapController::updateLocation` had an early return for movement < 5 m (`RiderMapController.php:139`) that skipped persistence entirely. A stationary but **online** rider therefore never refreshed `rider_locations.recorded_at`, and after `cod_location_max_age_minutes` (5 min) was silently dropped from COD eligibility and radar as `gps_stale` (`NearestRiderService.php:156`, `:1625`) — the exact GPS-freshness failure the 60 s heartbeat was built to prevent. One extra latent bug made it worse: `LocationPersistenceService::shouldSave` computed `elapsed` as a **signed** `diffInSeconds` (`now() - past` is negative under Carbon 3), so the `elapsed >= checkpoint_seconds` checkpoint was never true on any real path.

- **Fix A — `app/Http/Controllers/Rider/RiderMapController.php`**: the `< 5 m` branch now persists an elapsed-based checkpoint (`shouldSave`) when the last fix is older than `tracking.checkpoint_seconds` and accuracy is acceptable (≤ 50 m). Response contract unchanged (`moved: false`). Stationary online riders now stay fresh → never age out; a rider who was away for > 2 min and returns to the same spot also recovers immediately. Writes are bounded to ≈ 1 row/min while stationary (`CleanupRiderLocations` purges > 30 days).
- **Fix B — `app/Services/LocationPersistenceService.php`**: `elapsed` now uses `abs()` so the elapsed checkpoint is a true duration.
- **Tests** — `tests/Feature/GpsIntegrityTest.php` +3: stationary heartbeat refreshes `recorded_at` (checkpoint persisted, `moved: false`); stationary fix inside the checkpoint window does not write; stationary low-accuracy fix does not write.
- **Checkpoint**: full Laravel suite **471 passed / 7 skipped (known env: 5 GD + 2 SQLite-only) / 0 failures / 2,483 assertions**. No schema or frontend changes.

## Business Registration Wizard Black Band at Bottom — Fixed (2026-09-24)

Reported: black content at the bottom of the wizard registration form on
Business Registration (Register New Business wizard) at steps 5 (Documents &
Registration) and 6 (Review & Submit).

- **Root cause**: `frontend/index.html` styled `html, body { background-color: #0F172A }`
  (dark navy). The dashboard layout root is `h-[100dvh]` with `tourism-bg`
  (`#F7FAF7`), and `main` scrolls internally, so the dark body is normally
  covered. Steps 5 and 6 are the tallest wizard steps; when the page layout
  lets the window scroll past the viewport-height root (body-reveal condition),
  the dark navy body shows as a black band at the bottom of the form.
- **Verification of mechanism**: headless Chrome + CDP pixel analysis of the
  live dev server. Normal layout: 0 dark `#0F172A` pixels at scroll top/bottom
  on steps 5 and 6. Forced window-scroll overflow past the `100vh` root:
  **38,726 dark pixels** at the bottom; same condition with body background
  patched to `#F7FAF7`: **0 dark pixels**.
- **Fix** (`frontend/index.html`): body background changed to the app's actual
  light theme, `#F7FAF7` (matches `.tourism-bg` / `--color-tourism-bg`). Any
  future body-reveal now renders light instead of black. No component-level
  dark-mode styles exist (`dark:` variant is unused), so `class="dark"` on
  `<html>` remains inert and untouched.
- **Checkpoint**: frontend UI **23/23 passed**; `vite build` (regeneration of
  `frontend/dist`) not required for dev; re-run the Laravel-side `npm run build`
  only if the production `public/build` frontend needs the same change.
- **Deferred**: regenerating the production build artifacts is optional.

---

## Refresh/Load Auto-Logout & Dead-Token Recovery — Fixed (2026-09-24)

Follow-up to the earlier "Frontier 401 Logout Hardening". A rider whose token died **mid-session** (DB reseed, revoked in another tab/device) sat on the map with every poll 401ing (`/api/rider/map/location ... 401` in the console), then appeared to be "logged out on refresh/load" — because the authoritative `/user` check only ran at boot (`AuthInitializer`), so the first refresh finally surfaced the dead token and cleared it. Additionally, a **transient** boot `/user` failure (slow dev server / 5xx / network drop) kept the live token on disk but left `user=null`, and `ProtectedRoute` still bounced the user to `/login` — a false logout with a valid session.

- **Fix A — `frontend/src/shared/services/api.ts`**: a 401 from a **non-identity** endpoint still never wipes the token or dispatches `auth:logout` (hardening preserved), but now it schedules a debounced (150 ms) `auth:revalidate` check against the authoritative `/user` endpoint. A fluke 401 re-validates cleanly (no logout); a genuinely dead token clears exactly where it must.
- **Fix B — `frontend/src/app/App.tsx`**: `AuthEventHandler` now listens for `auth:revalidate` → `fetchUser()`. `/user` confirms the session, so the rider recovers at the first 401 instead of lingering on a stuck map and being surprised at next refresh.
- **Fix C — `frontend/src/shared/components/ProtectedRoute.tsx`**: the app never redirects to `/login` while a token is still stored. While `loading` — or a token exists but `/user` has not confirmed the user (transient boot failure) — it keeps the session spinner and retries `/user` in the background (bounded: max 5 retries @ 2.5 s). `/login` is only reached with no token (definitive logout) or after `/user` itself returns 401 and clears the token.
- **Tests**: new `frontend/tests/ui/auth-session-revalidation.test.tsx` (6 tests) driving the REAL api interceptor through a canned axios adapter — non-session 401 does not logout but schedules `auth:revalidate`; fluke 401 + valid `/user` reconciles without logout; `/user` 401 still ends the session and clears the token; no-token 401 dispatches nothing; `fetchUser` clears only on `/user` 401; transient `/user` failure keeps the stored token.
- **Checkpoint**: frontend UI **23/23 passed** (17 pre-existing + 6 new); `vite build` clean; `oxlint` no new findings (2 pre-existing unused-var warnings in `App.tsx` remain, untouched). Backend untouched — no Laravel changes.

---

## Stale-Credential 401 Guard & Session-Race Revalidation Hardening — Complete (2026-09-25)

Continued rider auto-logout reports (`POST /api/rider/map/location` and `GET /api/user` showing 401 while the rider is still logged in). Empirical backend probe (`tmp_auth_probe.php`, since removed) exonerated the server: with a fresh rider token, `/api/user`, `GET`/`POST /api/rider/map/location`, `/api/rider/deliveries/12/pickup-stops`, `/api/rider/deliveries/active`, and `/api/rider/dispatch/offers` all return 200 through the same XAMPP Apache target the browser uses. The tracked symptom is **the browser holding a credential whose personal_access_tokens row is already gone server-side** (token deleted/reseeded/orphaned — the DB contained orphaned tokens pointing at deleted users), plus the **stale-credential race**: an in-flight request still carrying the OLD token resolves a 401 only after a NEWER login already wrote a fresh token over the shared localStorage. The 401 describes the OLD credential and previously looked like a mid-use logout of a live session.

- **Fix A — `frontend/src/shared/services/api.ts`**: the request interceptor now stamps `_presentedToken` on every request. On a 401 from the identity endpoints (`/user`, `/logout`), the token is cleared + `auth:logout` dispatched **only when the presented token is the token still stored** (the definitive session). A 401 for a stale credential is ignored (the fresh session stays authoritative); a 401 with nothing on disk ends the phantom in-memory session (cross-tab logout case).
- **Fix B — `frontend/src/features/auth/services/auth-store.ts`**: `fetchUser` clears on `/user` 401 only when the on-disk credential is the same one that was checked (or already cleared by the interceptor), never when a newer login replaced it.
- **Tests**: `frontend/tests/ui/auth-session-revalidation.test.tsx` extended (9 total) — stale `/user` 401 after a re-login must not end the fresh session; stale non-session 401 only revalidates the fresh token; `fetchUser` ignores a 401 for a credential a newer login replaced.
- **Test-isolation fix**: the file drives the real interceptor through canned adapters on a shared jsdom `window`; a functional `auth:revalidate` listener leaked from one test into later tests and caused a spurious `auth:logout` (the failing test's `logoutSpy` fired). Listeners are now registered through `listen`/`listenFn` and removed in `afterEach`.
- **Verification**: live probe confirmed fresh tokens get 200 for every endpoint in the complaint. `npm run test:ui`: **82/82 passed** (13 files). Backend untouched — no Laravel changes.

---

## Cross-Role Auto-Logout Audit — Complete (2026-09-25)

Project-wide sweep ("fix it across the project, check different users") for role-specific paths that still force a logout / `/login` redirect outside the hardened session rules, in each user type: tourist, business owner, rider, tourism-office admin, and staff.

### Audit result
- **Backend**: only `AuthController::logout` revokes tokens; nothing force-logs-out any role server-side. `CheckRole`/`role:` gates return 403 (not 401), which the interceptor never treats as logout. Admin user deletion cascades tokens (the orphan-token case surfaced earlier) — but that is data churn, not a logout feature.
- **Rider / business-owner / admin / staff**: all `navigate('/login')` sites (`DashboardLayout`, `TouristSidebar`/`Header`, `TouristProfile`, `BusinessOwnerAccountStatus`, `ResetPasswordPage`) are explicit Logout button handlers or post-action redirects; the only real 401 checks in the app are in `api.ts`, `auth-store.ts`, and `TouristFoodCart.tsx`. No false-logout path exists in these roles.
- **Tourist (the bug)**: `TouristFoodCart` checkout `onError` treated ANY 401 as a hard `logout()` + `navigate('/login')` — bypassing the hardened interceptor. A stale-credential 401 (in-flight checkout carrying the pre-re-login token) or a transient dead-token 401 at checkout would boot a LIVE tourist session straight to `/login`. This was the one remaining auto-logout outside the canonical path.

### Fixes
- **`frontend/src/features/tourist/pages/TouristFoodCart.tsx`**:
  - checkout `onError`: a 401 now surfaces the server message instead of calling `logout()`/`navigate('/login')`; the interceptor's debounced `/user` revalidation is the only thing that may end the session (a confirmed-dead credential still logs out ~150 ms later through the canonical path).
  - checkout button gate: `!user && !authToken` → genuine guest → save pending order, `logout()`, go to `/login`. `!user && authToken` (credential present, profile unconfirmed) → block with a "session is still loading" message and NEVER destroy the token.
- **`frontend/src/shared/hooks/use-require-auth.ts`**: only a true guest (no credential on disk) is bounced to `/login`; a live credential with an unconfirmed profile blocks the action without navigating (so it never presents as an auto-logout).
- **Tests**: `frontend/tests/ui/tourist-checkout-401-keeps-session.test.tsx` (3 tests — checkout 401 keeps token/user/route and never calls `/logout`; transient 401 + successful retry recovers; genuine guest still goes to `/login` with the pending order saved) and `frontend/tests/ui/use-require-auth.test.tsx` (3 tests — guest redirects with pending action; credential-but-unconfirmed blocks without navigational; confirmed user passes).
- **Checkpoint**: frontend UI **88/88 passed** (15 files); `vite build` clean; `oxlint` no NEW findings (pre-existing warnings/errors in untouched files remain). Backend untouched — no Laravel changes.

---

## Cross-Role Auto-Logout Verification — All Roles Probed (2026-09-25)

"Test all users for the auto-logout bug" — both sides of the contract verified for EVERY role: **tourist, business_owner, rider, staff, tourism_office, bansud_tourism_office**.

### Backend live probe (all 6 roles)
Probe script hit the real XAMPP Apache target per role with a freshly created token:
- `/user` + the role's own endpoint all return **200** while the token row exists (session is never auto-logged-out server-side; correct role gates pass).
- After the token row is deleted, `/user` returns **401** — proving the ONLY legitimate cause of "unauthorized while still on the page" is the credential being gone (revoked/reseeded/orphaned), and it is identical for every role.
- Endpoints probed: tourist `/tourist/food`, business_owner `/business-owner/profile`, rider `/rider/deliveries/active`, staff `/staff/dashboard`, tourism_office `/tourism-office/municipalities`, bansud_tourism_office `/admin/roles`. Synthetic staff/tourism-office probe users and their tokens were removed by the script; verified no DB residue. Result: **6/6 roles, 0 auto-logout.**
- Note: staff and tourism-office users do not exist in the dev DB yet (only tourist/business_owner/rider are seeded); the probe exercised them via transient rows.

### Frontend regression suite
New `frontend/tests/ui/auth-role-session-401.test.tsx` — drives the REAL api interceptor through canned adapters for all six roles (18 tests = 6 roles × 3 contracts):
- a 401 on that role's own endpoint (`/tourist/food`, `/business-owner/dashboard`, `/rider/map/location`, `/staff/dashboard`, `/tourism-office/dashboard`, `/admin/dashboard`) never logs out — token + user survive, debounced `auth:revalidate` is scheduled;
- only a `/user` 401 definitively ends that role's session (token cleared + `auth:logout`);
- a stale `/user` 401 arriving after a re-login never boots the role's fresh session.
- Together with the tourist cart + use-require-auth + interceptor suites, the session contracts are proven identical across every user role.

### Checkpoint
Frontend UI **111/111 passed** (16 files); `vite build` clean; `oxlint` no new findings. Backend unchanged — verification probes only. No production code changed in this pass (only a dead `CART_VERSION` constant removed from `TouristFoodCart.tsx`).

---

## Ordering Flow → Dispatch Ping → Rider UI — Frontend Regression Coverage (2026-09-24)

Frontend UI test coverage for the tourist-ordering → rider-ping path (both `cash/COD` and `gcash/PayMongo` dispatch emit the same `order_received_ping` socket event; both were previously verified end-to-end in backend tests). These tests prove the rider **renders** the incoming-order UI, not just that the backend emits an event.

- **Test runner added**: `vitest@5.0.1` + `jsdom` + `@testing-library/react/jest-dom/user-event` (dev deps). New `frontend/vitest.config.ts` (jsdom, globals, `@`→`./src`, `tests/ui/**`), `frontend/src/test/setup.ts` (jest-dom + cleanup + geolocation stub), `npm run test:ui` script.
- **17 UI tests** (`frontend/tests/ui/`):
  - `rider-delivery-request-alert.test.tsx` — the "New Order" card itself (no data → nothing; full order details; Accept/Decline callbacks; auto-decline on offer expiry).
  - `use-rider-socket-receiver.test.tsx` — `order_received_ping` / `delivery_offer_cancelled` / `trip_cancelled` delivery; `driver_go_online` radar registration on (re)connect; Null Island (0,0) fixes never registered.
  - `rider-dispatch-notification.test.tsx` — end-to-end React flow: socket ping → state → "Request Incoming" drawer → receipt card with order details + Accept → `PATCH /rider/dispatch/accept` called + "Order Accepted" confirmation; **HTTP polling recovery** (no socket ping, offers poll surfaces the same card and accept works); **duplicate pings never create a second card**; wrong-rider isolation (empty offers → nothing renders even on a stray ping).
- **Checkpoint**: UI **17/17 passed**; socket JS **45/45 passed**; full Laravel suite unchanged **468 tests / 2,474 assertions / 0 failures / 7 skipped** (7 = known env skips); frontend `vite build` clean. No production app code was modified — the ping→accept flow itself was already canonical and is now UI-proven.

---

## Tourist Area Reliability & Contract Normalization — Complete (2026-09-24)

Batch of targeted tourist-area hardening fixes covering backend 500s, offering-status vocabulary consistency, landing-map data, auth-scoped booking details, and frontend alignment with the real API envelopes.

- **Backend 500s fixed**: `EventShowController` now queries `App\Models\TourismEvent` (was `Event`) so event detail no longer 500s; `ExploreController::index` removed an invalid `media` eager-load on `TourismEvent` (was also a 500 path).
- **Offering status vocabulary canonicalized**: canonical statuses are `available / unavailable / hidden`. Tourist filters (`FoodController::index`, `ExploreController` food business/counts/first-offering/`for You`) now filter `status='available'`; legacy writers that emitted `'active'` (`BusinessOwnerMenuManageController`, `BusinessOwnerFoodController`, `StaffMenuController`) now write `'available'`. New data migration `2026_09_24_000002_normalize_offering_status_vocabulary` maps legacy `offering.status='active'` → `'available'` (down() is an intentional documented no-op because rows are no longer identifiable). `staff.status='active'` and `TouristDestination.status='active'` are separate vocabularies and untouched.
- **Landing map**: `landingMap` select now includes `status` so `is_accepting_orders` computes correctly for approved businesses, and the map menu query filters `status='available'`.
- **Booking detail**: new auth-scoped `BookingController::detail` (`GET /api/tourist/booking/{id}/detail`) returns `{booking}` with `business`; scoping is `customer_email = Auth::user()->email`, other users get 404. Route registered before `/booking/{business}` to avoid binding conflicts.
- **Favorites**: index eager-loads `favoritable.category` and `favoritable.municipality` so the tourist UI can render the saved business's category/municipality.
- **Frontend envelope alignment** (standardized readers to real backend payloads): TouristEvents (`data.events` + mapping), TouristFavorites (`data.favorites` + favoritable mapping), TouristStays (`{accommodations, rentals}` merge), TouristBooking My-Bookings tab (`/tourist/history?tab=bookings` → `data.bookings.data`), TouristBookingShow (`/booking/{id}/detail` → `data.booking`, nested business), TouristFoodShow (top-level `menu_items` + `isFavorited`), TouristNotifications (`data.notifications`).
- **Frontend runtime/compile fixes**: `TouristExploreMap` removed a nested `useEffect` inside `.then()` (rules-of-hooks violation) — pending-destination effect is now top-level; `App.tsx` renders the existing `SessionTimeoutHandler` (imports + mount were missing).
- **Tests**: `TouristApiTest` +13 tests / 59 assertions covering explore-with-events, event detail, canonical food filter (legacy `active` offering excluded), favorites/notifications/stays/bookings envelopes, booking-detail owner scoping (+ 404 for another user), and landing-map accepting-orders.
- **Checkpoint**: full Laravel suite **468 tests / 2,474 assertions / 0 failures / 7 skipped** (known env skips). Frontend `vite build` clean; `oxlint` produced no new findings (2 pre-existing rules-of-hooks errors in untouched `BusinessOwnerBookingCalendar.tsx`). Migration `2026_09_24_000002` runs in the full suite; the dev MySQL DB `track_tour_db` is not present in this environment (`Unknown database`), so the data-migration write-probe against dev MySQL could not be performed here — re-run `php artisan migrate` on the dev DB when it is available.

---

## Frontier 401 Logout Hardening — Complete (2026-09-24)

Riders were being logged out (redirected to `/login`) when clicking **Go Online / Go Offline**. Browser console showed `api/rider/map/location ... 401`.

- **Root cause**: the shared `api.ts` response interceptor treated **any** single 401 as a session-ending event — it removed `auth_token` and dispatched `auth:logout`, which `App.tsx` listens for to navigate to `/login`. The backend was exonerated empirically: with a fresh rider token, `GET /api/user`, `POST /api/rider/availability/toggle`, and `GET`/`POST /api/rider/map/location` all return 200 through the same Vite proxy the browser uses. A single stale/errored request (e.g. the heartbeat `location` post racing the optimistic toggle + `navigate('/rider/map')`) destroyed the whole session.
- **Fix** (`frontend/src/shared/services/api.ts`): only a 401 from the authoritative identity endpoint (`/user`, `/logout`) ends the session. A 401 from any other endpoint now just rejects the promise to the caller — it no longer wipes the token or dispatches `auth:logout`. Genuine logout is preserved: the next `fetchUser()` / `GET /user` call surfaces a dead token and clears it (`auth-store.fetchUser` already only treats `/user` 401 as logout).
- **Recovery**: `fetchUser()` reconciliation points already exist at boot (`providers.tsx`), toggle error, trip-end, dispatch notifications, and profile pages, so a truly revoked token still logs the rider out through `/user`.
- **Verification**: `npm run build` clean; `oxlint` no new findings (pre-existing warnings remain unrelated); no code depends on `auth:logout` being dispatched from arbitrary 401s (only `App.tsx` listens). Backend untouched — full Laravel suite **452 tests / 2,383 assertions / 0 failures / 7 skipped** (7 = known env skips).

---

## COD & GCash Lifecycle Audit — POS Readiness Check (2026-09-24)

Read-only end-to-end verification of the two authoritative "paid" sinks that feed POS & SALES, before building the operational payment views (COD Settlement / Online Payments tabs).

### Verified correct

- **COD**: order -> dispatch -> rider accept -> delivered -> `POST /rider/deliveries/{delivery}/settle-cod` -> `NearestRiderService::settleCodDelivery` creates a `payments` row (`method='cash'`, `provider='rider'`, `status='paid'`, `paid_at=now()`), sets order `payment_status='paid'` + `status='completed'`, records `cod_settlements` 80/20 per business + `order_settlements` + rider earning, all inside one delivery row-locked transaction. Single settlement trigger is the rider's own confirm; no staff/admin confirm endpoint exists.
- **GCash**: order created first (`payment_status='pending'`) -> `createIntent` writes `payments` row (`method='gcash'`, `provider='paymongo'`, `status='pending'`, `provider_payment_id=cs_*`) -> PayMongo webhook (`payment.paid`/`checkout_session.*`) -> `markPayablePaid` sets `status='paid'` + `provider_source_id`, promotes the order, dispatches. Idempotent via `payment_webhook_events.provider_event_id` UNIQUE + payment row locks; failed can never downgrade paid.
- **POS alignment**: `methodExpr` maps stored `'cash'` -> `cod`, `'gcash'` -> `gcash`; `paidAtExpr` reads `payments.paid_at` (stamped by both sinks); `NON_SALE_STATUSES` excludes `cancelled/cancelled_by_tourist/rejected/refunded`. Group checkout = one canonical order -> one POS transaction (correct). Targeted lifecycle tests: **35 tests / 268 assertions passed** (SettleCod/CodSettlement/PaymentIdempotency/`AdminPosSales`).

### Findings / gaps (documented, NOT fixed here)

1. **No staff-confirm step**: the architecture's "Staff confirms" leg does not exist — the rider is the sole self-attesting COD trigger. No tourism-office/staff endpoint confirms cash receipt or triggers settlement.
2. **Stuck COD is permanent**: a delivered-but-unsettled COD order parks at `delivered`+`cash_due`+busy rider forever; `AutoCancelUndeliveredOrder` excludes `delivered` and only scans `payment_status='paid'`. No timeout/reconciliation. Prior probe `tmp_stuck_cod_audit.php` (repo root) confirms this state was already under investigation.
3. **Group COD: `group_checkouts.payment_status` never becomes `'paid'`** (`settleCodDelivery` updates child orders only), so `OrderResource.group_paid` is always false for paid COD groups — a drill-through/ledger blind spot, though POS (which reads the canonical order) is unaffected.
4. **COD `payments.amount` = full order total** (incl. delivery fee + tip) while `cod_settlements.settlement_base` = rider-financed subtotal+. Two different bases; POS reports them separately — any new UI must not conflate them.
5. **Transport/ride cash orders flow into COD settlement** with `rider_financed_amount=0` and hardcoded `business_id=1` (`TransportationService`), so `recordAllocations` falls back to subtotal as base — transport fares can pollute restaurant COD settlement ledger/reports.
6. **COD payment idempotency is lock-reliant** (delivery row lock), not DB-enforced via a unique constraint.

### Recommendation

Verified the lifecycle before adding UI as requested. Safe to build the read-only **COD Settlement** (Awaiting = delivered+COD+unsettled; Settled = `cod_settlements` rows) and **Online Payments** (from `payments` ledger) views now, provided COD settlement mutation stays in the existing settlement module — POS remains read-only. Items 1–6 are tracked here for the Admin operational phase; none blocks the read-only POS & Sales module.

---

## Admin POS & Sales Module — Complete (2026-09-24)
A multi-role tourism management platform built with **Laravel 12** (PHP 8.2), **Tailwind CSS 3**, **Alpine.js**, **MySQL** (via XAMPP), and **Firebase** (FCM for real-time notifications). The system serves five user roles: **Tourist**, **Business Owner**, **Rider**, **Staff**, and **Tourism Office/Bansud Admin**.

---

## Admin POS & Sales Module — Complete (2026-09-24)

Read-only **POS & SALES** monitoring surface for the Tourism Office (Admin module Phase 4 financial-monitoring scope entry). A "sale" is an `Order` with `payment_status = 'paid'` whose status is not `cancelled`, `cancelled_by_tourist`, `rejected`, or `refunded`. The module never mutates money state — it only aggregates the canonical `payments` ledger (`PaymentController::markPayablePaid` for GCash, provider `paymongo`; `NearestRiderService::settleCodDelivery` for COD, provider `rider`) and the `cod_settlements` 80/20 split.

- **Backend**: new `AdminPosSalesController` (`GET /api/admin/pos/sales`, `.../sales/summary`, `.../sales/transactions`, `.../sales/by-business`, `.../sales/trend`, all under the existing `role:bansud_tourism_office` admin group). Periods: `today|yesterday|weekly|monthly|yearly|all` plus `from`/`to`. Paid-at derived via `COALESCE(MAX(payments.paid_at WHERE status='paid'), completed_at, acceptance_started_at, updated_at)`; method classified as `cod`/`gcash`/`unmarked`.
- **Frontend**: `AdminPosSales.tsx` at `/admin/pos` ("Sales & POS" nav section): KPI cards, period selector, payment-method bars, order-status funnel, CSS trend chart, sales-by-restaurant, and a filterable/paginated transactions table; wired through `API_ENDPOINTS.ADMIN.POS*`. `vite build` clean.
- **Tests**: `AdminPosSalesApiTest` +9 (RBAC 403, paid-only aggregation, summary KPIs, ledger filters, by-business split, COD platform revenue, trend day buckets, read-only no-mutation). Money assertions cast to `(float)` because PHP json serializes whole floats as ints.
- **Checkpoint**: full Laravel suite **440 tests / 2,336 assertions / 0 failures / 7 skipped** (7 = known env skips: 5 GD, 2 SQLite-only); frontend build clean; the 6 new `tsc --noEmit` strict-null errors in `AdminPosSales.tsx` fixed (`Record<string, T>` lookups made concrete via `FALLBACK_METHOD_COLOR` and `?? 0`).

---

## Rider Profile Photo (Avatar) — Complete (2026-09-24)

Riders can now upload a profile picture that replaces the initials avatar across the app (rider profile page, shared dashboard header/sidebar, bottom nav).

- **Schema**: `2026_09_24_000001_add_avatar_to_user_profiles_table` adds `user_profiles.avatar` (string, nullable) — applied to the dev MySQL DB.
- **Backend**: `RiderProfileController::uploadPhoto` (`POST /api/rider/profile/photo`, field `photo`, `image|max:2048`) stores to the `public` disk under `profiles/`, deletes the previous avatar on replace, and returns the canonical `UserResource`; `UserResource.profile_photo` maps `$profile?->avatar`.
- **Frontend**: `RiderProfile.tsx` avatar upload UI (camera button + live preview + save); `DashboardLayout.tsx` renders the photo when present with initials fallback.
- **Tests**: `RiderApiTest` +4 (upload success, invalid-file 422, replace-deletes-old, non-rider 403) — PNG fixture works without the GD extension.
- **Checkpoint**: full Laravel suite **424 tests / 2,211 assertions / 0 failures / 7 skipped** (7 = known env skips: 5 GD, 2 SQLite-only).

---

## Delivery Pipeline Roadmap (P1–P10)

Checkpoint log for the multi-restaurant delivery architecture work.

### Multi-Restaurant Canonical Order Correction — Implemented

The grouped checkout flow now creates **one canonical `orders` row per tourist checkout**, with restaurant ownership carried by `order_items.business_id`. The order owns one delivery fee, one shared delivery, and one rider; participating restaurants retain independent item preparation/readiness groups inside that order. The shared delivery references the canonical order and the realtime bridge fans status events to every participating business room.

- Added `order_items.business_id` with an index and item/business API exposure.
- Group checkout creation now calculates one delivery fee and one aggregate order total.
- Business-owner order access is item-aware so each participating restaurant can manage its own order items.
- Tourist checkout and tracking now show one rider, one delivery route, and multiple restaurant pickup stops.
- Focused verification: **38 tests / 479 assertions / 0 failures** across group creation, shared delivery lifecycle, rider gate, COD settlement, and realtime fan-out.
- Legacy child-order tests were reconciled to the canonical order contract.

### Rider-Credit System Removal: Complete & Verified

The prepaid rider-credit wallet no longer exists anywhere in the codebase or database. COD is now **credit-free**: no rider balance is checked, reserved, or deducted for COD eligibility or settlement, and the rider-credit code was removed end-to-end.

- **Removed from disk**: `RiderCredit`, `RiderCreditTransaction`, `RiderTopUp` models; `RiderCreditService`; `AdminCreditsController`, `RiderCreditController`; frontend `AdminCredits`, `RiderCreditActivity`, `RiderCreditDetails`, `RiderWallet`, `TopUpSuccess` pages + their routes/nav.
- **Schema (verified + applied)**: `2026_09_22_000003_remove_rider_credit_system` drops `rider_top_ups`, `rider_credit_transactions`, `rider_credits` and `deliveries.cod_credit_reserved`. Confirmed in the live MySQL DB: all credit tables and the credit-reserve column are gone; the `cod_settlements`, `rider_payouts`, `restaurant_wallet*`, `order_settlements` ledgers and `payment_webhook_events` remain intact.
- **Grep-verified**: zero references to rider credits in `app/`, `routes/`, or `frontend/src/`; dead `/rider/wallet` UI entries removed (`RiderMap` earnings panel + `DashboardLayout` bottom nav) and `vite build` passes.
- **Test reconciliation** (drift, per AGENTS §12): `RealtimeCompletenessTest`/`RestaurantSubOrderItemsLifecycleTest` dropped `RiderCredit::create` blocks; `ScheduledDispatchProcessorTest` removed the undefined-`$usable` credit mock and asserts COD dispatch is credit-free; `CodDeliverySettlementTest` now asserts `cod_eligibility` over `available_working_credit`; `FastDeliveryTipTest` and `GroupItemRejectionRefundTest` assert the single canonical order carries the tip/remaining items.
- **Documentation**: AGENTS §5.1–5.3, §9 eligibility list, §15 Admin Phase 4, §16 regress-list, §17 rewritten to the credit-free model; `rider-wallet.md`, `known-issues.md`, `roadmap.md` updated; stale `CodSettlementService` docblock corrected.
- **Checkpoint**: full Laravel suite **311 tests / 1,493 assertions / 0 failures / 2 skipped**; socket JS **43/43**.

### P4 — Order/Delivery Regression & Rider Concurrency: Complete

The delivery pipeline was regression-tested through the existing HTTP/API architecture. Rider acceptance is protected by a database transaction and rider-row lock to enforce the **one-active-delivery** rule: accepting an offer assigns the delivery, marks the rider busy, cancels that rider's other outstanding offers, and returns those deliveries to dispatch for re-offering. Concurrent acceptance attempts resolve atomically, so a rider can hold only one active delivery.

- Result: 86 pipeline tests / 500 assertions passed.
- 3 known pre-existing pipeline failures remain outside P4 scope.
- Full suite: 163 passed, 35 deferred (unrelated Auth/Profile/OfferingManagement) failures.

Next: **P5.1 — GPS integrity** (WebSocket location validation, rider↔delivery ownership, coordinate/timestamp validation, stale-location handling), then **P5.2 — basic order size & dispatch eligibility**.

### P5.1 — GPS Integrity: Complete

Real-time and HTTP location ingress hardened so invalid or malicious fixes cannot mislead tracking or fake an arrival.

- **Pure validation module** `socket-validation.js` (coordinate/heading/speed ranges, timestamp freshness, rider identity binding, rider↔delivery ownership, implied-speed teleport guard), unit-tested with `node --test` via `npm run test:js` (12 tests).
- **Socket engine** (`socket-server.js`): `driver_go_online` rejects invalid registrations (no more `0,0` fallback); `rider_location_update` enforces socket identity + trip ownership + teleport guard and drops rejected packets; `driver_accept_order` requires an identity match; the dispatch radar excludes stale/coordinate-less riders.
- **Bridge auth**: all `:3002` endpoints (`/dispatch`, `/trip/complete`, `/trip/assign`, `/status`) require the `SOCKET_BRIDGE_SECRET` shared secret (constant-time compare); `WebsocketNotifierService` sends it on every call.
- **Authoritative assignment**: on a successful accept, `handleRiderResponse` pushes `/trip/assign`, so only the assigned rider's socket may stream into a trip room.
- **HTTP teleport guard**: `RiderMapController` rejects implausible jumps before the arrival geofence; the existing 100 m arrival radius is preserved.
- Tests: `GpsIntegrityTest` 6 passed / 20 assertions; pipeline regression 83 passed / 492 assertions. Full suite: 169 passed, 35 deferred failures.

### P5.2 — Basic Order Size & Dispatch Eligibility: Complete

Deliberately lightweight safeguard, **not** a weight/dimension vehicle-capacity engine. Orders are tagged `normal` or `large` from their live item quantity / line count; large orders are flagged for operational review but are still dispatched normally (flag-only).

- **Configurable thresholds**: `config/delivery.php → order_size.large_item_quantity` (default 12) and `order_size.large_line_items` (default 6), env-overridable (`DELIVERY_LARGE_ORDER_ITEM_QUANTITY`, `DELIVERY_LARGE_ORDER_LINE_ITEMS`).
- **`OrderSizeClassifier`** (`classify` / `isLarge` / `sync` / `dispatchEligibility`): quantity-based; excludes rejected items and cancelled quantities so a shrunk order falls back to `normal`. `dispatchEligibility()` returns `{size_class, requires_review, dispatchable: true}` as the flag-only seam for a future hard gate.
- **Persistence**: `orders.size_class` (default `normal`); an `OrderItem` saved/deleted hook keeps the tag in sync and only writes when the class changes.
- **Dispatch**: `NearestRiderService::dispatchToNearest` refreshes the tag and logs a warning for large orders — it never blocks them. One rider = one active delivery remains the only hard dispatch constraint.
- Migration `2026_09_17_000001_add_size_class_to_orders_table.php`; applied to the dev DB via tinker `Schema::table` ALTER (the dev DB has no `migrations` table).
- Tests: `OrderSizeDispatchEligibilityTest` 9 passed / 27 assertions (normal, quantity & line thresholds, cancelled/rejected exclusion, configurable thresholds, revert-on-shrink, independent orders, large still dispatchable, large flows through the real dispatch path). P4/P5.1 regression 19 passed / 184 assertions. Full suite: 178 passed, 35 deferred failures.

Next: **P6 — WebSocket tracking**.

### P6 — WebSocket Live-Tracking Hardening: Complete

Live tracking was hardened end to end: only authorized participants can watch a trip, the trip lifecycle actually releases the rider back to the radar, and the tourist map now consumes the authorized socket stream with HTTP polling as fallback.

Decisions locked in with the user: tourist map = **socket-primary with poll fallback**; room authorization = **HMAC trip token minted by Laravel**; `driver_accept_order` = **Laravel `/trip/assign` is the only writer**.

- **Trip-token authorization**: new `socket-token.js` (Node) ⇄ `app/Services/TripTokenService.php` (Laravel) — HMAC-SHA256 signed `{v, deliveryId, role, sub, exp}` tokens over the shared `SOCKET_BRIDGE_SECRET`, verified constant-time by the Zero-DB engine. Byte-identical parity asserted both ways via a shared fixture (Node + PHPUnit). `config/socket.php` adds `trip_token_ttl_seconds` (default 7200 s).
- **Authorized room joins**: `join_trip_room` now requires a valid token for the target delivery. Customers pass `tracking.token`; riders must additionally match the token subject **and** hold the current `/trip/assign`-written assignment. Unauthorized joins get `join_trip_room_rejected` and are logged.
- **Lifecycle fix**: `/trip/complete` now releases the rider (`status → available`) so they re-enter the dispatch radar, marks the trip completed before teardown (late GPS fixes rejected), emits `trip_completed`, and ejects room members. `driver_go_online` also marks a rider busy when they already hold a live assigned trip.
- **Authority fix**: `driver_accept_order` no longer writes assignment state (responds `accept_via_api`); `restaurant_accepted_order` (unauthenticated dispatch trigger) removed; declines require socket↔rider binding.
- **Abuse hardening**: rate limit on `rider_location_update` (`SOCKET_LOCATION_MIN_INTERVAL_MS`, default 1000 ms); pending dispatches expire (`SOCKET_PENDING_TRIP_TTL_MS`, default 120 s); `(0,0)` Null Island rejected everywhere (new `isSatelliteLocation`); frontend stops sending `(0,0)` on geolocation failure.
- **Tourist map**: `FoodController::orderStatus` now mints a customer token into `data.tracking` (assigned rider + non-terminal order only). `useCustomerMapSocket` joins the room with the token, exposes connection/stale/completed/rejected states; `TouristOrderStatus` renders the socket fix when fresh and falls back to HTTP-polled `rider_location`, with a state-aware Live/Waiting/Reconnecting/Track-Unavailable badge.
- Tests: `tests/js/socket-token.test.js` 10 + `socket-validation.test.js` 15 = **25 node tests passed**; `TripTokenServiceTest` 5 passed / 12 assertions (incl. cross-language fixture). P4/P5.1/P5.2 regression 33 passed / 223 assertions. Full suite: 183 passed, 35 deferred failures (unchanged set, zero new regressions).

### P7 — Fast Delivery Rider Tip: Complete

Rescoped with the user: there is **no post-delivery tipping**. Fast Delivery carries a **mandatory ₱20–₱100 rider tip** that is part of the original order transaction — charged online through the same PayMongo payment, or collected with the COD cash due — and flows into the rider's earning. Normal Delivery carries no tip. The behavior already existed end to end; P7 locks it so it cannot silently regress.

- **Mandatory at checkout**: `FoodController::orderFlat` (`:242-245`) and `GroupOrderController::store` (`:46-49`) reject a fast-delivery order whose tip is missing or outside ₱20–₱100. Removing the tip from a fast order fails with 422 before any order row is written.
- **Part of the original total**: the tip is folded into `order.total` (`FoodController.php:306`, `GroupOrderService.php:118`). Online payments therefore capture it in the single PayMongo charge (`PaymentController.php:53`, plus a "Rider Tip" line item `:72-79`); group orders get a "Rider Tips" line (`:113-120`). Standard delivery forces the tip to `0`.
- **COD**: `cash_due = order.total` (`NearestRiderService.php:799-800`, `:859-860`) so the rider collects the tip together with the cash. Group tips are split evenly across the child orders (`GroupOrderService.php:101-102`).
- **Rider earnings**: `recordEarning()` (`NearestRiderService.php:962-976`) books `order->rider_tip` into `rider_earnings.rider_tip` and `total_earning` (= delivery commission + tip), for both prepaid (`completeDelivery` `:811-815`) and COD (`settleCodDelivery` `:900`).
- Tests: new `FastDeliveryTipTest` **9 passed / 37 assertions** — missing/under/over tip rejected on single and group orders, tip in the order total, standard ignores tips, group tip split, and tip reaching rider earnings on prepaid completion and COD settlement.

Next: **P8 — rider payouts**.

---

### P8 — Rider Payouts: Complete

Rider payouts run through a **ledger-first** flow with **no live disbursement gateway**: a rider requests a payout of all available earnings, an admin approves/rejects, and an admin confirms `paid`. The money truth is the `rider_payouts` row; a separate pivot (`rider_payout_rider_earning`) locks—and idempotently prevents double-spending—each earning via `UNIQUE(rider_earning_id)`.

- **Four binding decisions locked with the user**: payout channel = *ledger now, gateway later* (in-app confirmation, no API push); trigger = *rider requests → admin approves*; ledger placement = *`rider_payouts` + pivot with `UNIQUE(rider_earning_id)` as the idempotency key* (an earning linked into a pending/approved/paid payout can never be linked again); COD interplay = *COD earnings are payable exactly like prepaid, and the `rider_credits` wallet is a separate financing ledger never touched by a payout*.
- **Service** (`app/Services/RiderPayoutService.php`): `getAvailableEarnings()` = earned earnings with **no live pivot link** (`whereDoesntHave('payouts', status IN locking)`); `requestPayout()` atomically creates the payout in a batch and `syncWithoutDetaching`s the available earnings (pivot unique key is the double-draw barrier); `approve()`/`reject()`/`markPaid()`/`cancel()` enforce the state machine; reject & cancel `detach()` earnings so they return to available.
- **Models**: `RiderPayout` (statuses pending/approved/rejected/paid/cancelled, `LOCKING_STATUSES`, `rider()`/`reviewer()`/`earnings()`); `RiderEarning::payouts()` back-relation (BelongsToMany via `rider_payout_rider_earning`, with pivots).
- **API**: rider routes `GET /rider/payouts/available`, `GET /rider/payouts`, `POST /rider/payouts/request`, `GET /rider/payouts/{payout}`, `POST /rider/payouts/{payout}/cancel`; admin routes `GET /admin/payouts`, `GET /admin/payouts/{payout}`, `POST .../approve`, `POST .../reject`, `POST .../mark-paid` (`RiderPayoutController`, `AdminPayoutController`, both on `ApiResponse`).
- **Error path**: `PayoutConflictException` → **409 Conflict** for state violations (nothing available to withdraw, wrong state transitions).
- **Writes to the earnings path are untouched**: `NearestRiderService::recordEarning` (`:962-976`), prepaid completion (`:811-815`) and COD settlement (`:900`) are unchanged — P8 is strictly downstream, reading already-earned `rider_earnings` rows.
- Tests: new `RiderPayoutTest` **7 passed / 18 assertions** — available = earned + unlocked (pending excluded), request locks earnings, locked earnings never reappear (no double-draw), approve→mark-paid locks forever, reject & cancel release earnings, request with nothing available throws. Full suite: **199 passed, 35 deferred failures (unchanged set, zero new regressions), 2 skipped**, 236 total.

Next: **P9 — dispatch & concurrency locks**.

---

### P9 — Dispatch & Concurrency Locks: Complete

The dispatch lifecycle's read-then-write races are closed at the **transaction/row-lock level with DB unique-index backstops** — the rule carried through every seam is *identify the authoritative database state transition and enforce the invariant under lock; never rely on frontend state or WebSocket timing*.

- **Four binding decisions locked with the user**: scope = *dispatch + terminal-state guards* (prepaid double-accept, one-delivery-per-order, scheduled-vs-manual dispatch, timeout-vs-accept/complete, reimbursed COD settlement, payout one-live-payout; payment-webhook idempotency explicitly out of scope); enforcement = *row locks + DB unique backstops*; one-delivery-per-order = *UNIQUE `deliveries.order_id` + locked re-check*; payout race = *lock rider row + clean 409 + one-live-payout guard*.
- **Migration `2026_09_20_000001_add_concurrency_guards.php`**: dedupes to the earliest row (`MIN(id)`) then adds UNIQUE `deliveries.order_id`, UNIQUE `(delivery_id, rider_id)` on `booking_dispatch_logs`, UNIQUE `(rider_id, order_id, status)` on `rider_earnings`, and nullable + UNIQUE `rider_payouts.active_payout_key` (app-managed marker = `rider_id` while `pending`/`approved`, `NULL` for terminal so payout history is unlimited; the payouts DB has no `migrations` table, so the ALTERs are applied to the dev DB via tinker `Schema::table`, as in P5.2).
- **`SmartDispatchService`**: `scheduleDispatch` runs in a transaction with `Order::lockForUpdate()` + re-check `delivery()` existence, catching `UniqueConstraintViolationException` so a duplicate create rolls back cleanly; `dispatchNow` locks the delivery and refuses to re-offer when `rider_id` is set or `dispatch_status` is `notified`/`dispatching`.
- **`NearestRiderService`**: the accept path in `handleRiderResponse` locks the delivery first and returns `already_assigned` (no re-offer spam) when someone won first; `processTimeouts` locks each delivery before expiry + re-dispatch; `settleCodDelivery` re-validates `delivered` + rider under the lock; new canonical `cancelDelivery()` (lock, skip delivered/completed/cancelled, release COD reserve, set cancelled + clear dispatch). `OrderRefundService` and `AutoCancelUndeliveredOrder` route through it, closing the latent unreleased-COD-reserve hole in auto-cancel.
- **Controllers**: `RiderDeliveryController::updateStatus` and `RiderMapController::updateDeliveryStatus` run in a transaction with `Delivery::lockForUpdate()`, re-validate assignment and the `from` state under the lock, run the delivered branch inside the transaction, and dispatch `DeliveryStatusChanged` post-commit; ownership checks use `$request->user()` so direct-call tests behave identically to the Bearer-token route.
- **`RiderPayoutService`**: `requestPayout` locks the rider row, rejects with a clean **409 `PayoutConflictException`** when a live payout exists, sets `active_payout_key`, and catches the unique violation as a belt-and-suspenders barrier; `reject`/`cancel`/`markPaid` clear the marker.
- Tests: new `ConcurrencyLockTest` **7 passed / 28 assertions** — double-accept claimed once, one-delivery-per-order (incl. schema backstop: a hand-rolled second `Delivery` for an order throws `UniqueConstraintViolationException`), dispatchNow single-claim guard, rider 409 after auto-cancel (no ghost earning), cancel idempotency + no resurrection, COD settle-once (single payment + single earning), one-live-payout 409 then released. Affected suites re-run clean (RiderApiTest / RiderPayoutTest / ReadyToDeliveredOrderSyncTest / OneActiveDeliveryTest / CodDeliverySettlementTest / ScheduledDispatchProcessorTest: 30 passed / 217 assertions). Full suite: **206 passed, 35 deferred failures (unchanged set, zero new regressions), 2 skipped**, 243 total (+7 new P9 tests).

### P10 — Completion & Money Invariants + Suite to Green: Complete

Closed the P10 scope — delivery→order completion consistency, the group-index money invariant, and a full sweep of the remaining suite failures — with the P10 binding decision carried through: *per-test verdict* (TEST DRIFT → update the test; REAL BUG → fix app code) with the exit criterion *full suite green*.

- **Delivery→order completion divergence (REAL BUG)**: COD delivered flush sets `DeliveryStatusChanged` (`finalStatus`); `NearestRiderService::settleCodDelivery` now marks the order **completed** in the same transaction and only sets `delivery_status=pending_payment` for prepaid; `BusinessOwnerOrderController::updateStatus` uses a `match` (dead branch removed). New `CompletionConsistencyTest` (3 tests) + updated `ReadyToDeliveredOrderSyncTest` lock the invariants (rider completes ⇒ order completed with `completed_at`; prepaid never regresses). 23/23 green with `ConcurrencyLockTest`/`RiderApiTest`/`CodDeliverySettlementTest`/`GroupedOrderDeliveryLifecycleTest` (206 assertions).
- **Group-index money invariant (REAL BUG)**: one total feeds the prepaid charge, child `paid_amount`s, and COD `cash_due` — `GroupOrderService::createGroup` now accumulates the `system_fee` in the restaurant loop and includes it in `grand_total`, persisting `group_checkouts.system_fee_total`; `PaymentController` group branch adds a "System Fees" line item. Migration `2026_09_20_000002_add_system_fee_total_to_group_checkouts_table.php` (dev MySQL has no `migrations` table, so apply the column to the dev DB via tinker `Schema::table` as in P5.2/P9). **58/58 group/payment/tip tests green**, including the previously failing `RestaurantSubOrderItemsLifecycleTest` (Σ child totals == `grand_total` now holds).
- **OCR registration crash (TEST DRIFT the seeder gap + REAL contract fixes)**: `BusinessRegistrationOcrTest` depended on a seeded `RequiredDocument` that `DatabaseSeeder` never triggers (`RequiredDocumentSeeder` truncates via MySQL-only `SET FOREIGN_KEY_CHECKS`, so it cannot join the shared seeder); the test now self-provisions the Mayor's Business Permit in `setUp`. Then two real-contract gaps surfaced and were fixed in the tests: `documents.*.file` is required when documents are present, and the rejects-key list no longer includes the fields dropped from the request (`owner_full_name`, `owner_address`, `initial_capital`, `gross_floor_area`, `number_of_employees`, `occupancy_status`). `BusinessRegistrationTest`'s 4 stale web-SSR tests were rewritten to the API contract (`postJson('/api/business-owner/businesses')`, `registrationPayload()` helper, real field names). 12/12 green across both files.
- **Business-owner offering management (REAL BUG + TEST DRIFT)**: all 12 failures were dead route names (`business-owner.offerings.*` never existed). Tests rewritten to the real paths (`/api/business-owner/offerings`, `/offerings/categories`). Fixed a REAL bug in `routes/api.php`: offering routes used `{id}` but the controller type-hints `Offering $offering`, so implicit binding never resolved (empty model, "read property owner_id on null") — changed to `{offering}` for show/update/destroy. Reverted destroy-status asserts to 200 (`noContentResponse` = 200, not 204). 12/12 green.
- **Auth drift (2 REAL BUGS + TEST DRIFT)**: `/api/register` profile-field payloads (tourist/rider) and the invalid-login error key (`password`, not `email`) updated in `ApiResponseTest`/`AuthApiTest` (16/16). Breeze cluster: `AuthenticatedSessionController::store` called `Auth::login($request->user(), …)` where `user()` is null on guest requests → the session never authenticated (fixed by re-fetching the validated user); five legacy controllers referenced the non-existent `route('dashboard')` → 500 (redirects pointed at `route('home')`). `RegistrationTest` payload updated (first/last name, DOB, mobile). `ProfileTest` (Breeze's dead SSR profile) rewritten to the real tourist API profile (GET/PUT `/api/tourist/profile`). `EmailVerificationTest`'s dead signed-web flow (the SPA catch-all swallows `/{any}` before the auth routes match) rewritten to the live API (`POST /api/email/verification-notification`). 21/21 green.
- **Data-cluster triage (TEST DRIFT)**: `RepositoryTest::test_order_repository_get_today_summary` used the stale `'pending'` literal — `OrderRepository::getTodaySummary` treats `pending_payment`/`waiting_restaurant` as pending, so the seeded order now uses `waiting_restaurant`. `TourismOfficeApiTest` expected a removed dashboard shape (`active_trips`/`recent_completed`/`guides_lookup`) — real keys are `stats`/`tourism`/`recent_businesses`/`top_municipalities`. `TouristApiTest::test_non_tourist_cannot_access` asserted 403 on `/api/tourist/explore/search`, which is publicly routable by design — now asserts 200 as `test_non_tourist_can_access_public_explore`.
- **Full suite: 244 passed-equivalent, 0 failed, 2 skipped, 1018 assertions — GREEN** (baseline 243 total / 206 pass / 35 fail / 2 skip).

### P10 Audit Follow-up — Route-Model Binding Sweep: Complete

Post-green audit of the `{id}`-vs-typed-model pattern (surfaced by the offerings fix) found **real binding mismatches in routes/api.php** — not cosmetic: implicit binding matches route segments to the controller's type-hinted variable **by name**, so a segment named `{id}` never binds a parameter typed `Model $model`, leaving an empty model (late runtime errors downstream). Fixed and covered with regression tests (`RouteModelBindingTest`, 4 tests / 17 assertions):

- `food/{id}` → `food/{offering}` — `FoodController::show(Offering $offering)` was 500 (empty `$offering` → null `business`).
- `booking/{id}` → `booking/{business}` — `Tourist\BookingController::show(Business $business)` returned an empty business.
- `promotions/{id}` → `promotions/{promotion}` for `PUT`/`DELETE` — `BusinessOwnerPromotionController::update/destroy(Promotion $promotion)` was 500 (empty `$promotion`). ALSO fixed a second latent promotions bug found en route: the FormRequest contract (`title`/`discount_percentage`/`valid_from`/`valid_until`) did not map to `Promotion`'s columns (`name`/`value`/`start_date`/`end_date`), so create/update silently dropped every field — the controller now maps explicitly and sets `type => 'percentage'` (column is NOT NULL).
- `riders/{user}` → `riders/{rider}` (show/approve/reject/suspend) — `AdminRiderController` methods type-hint `User $rider`; previously an empty model made every call return "Rider not found".
- Audit verdicts for the rest of the API: menu items, staff menu, kitchen, orders(+items), bookings, staff, trips, payouts, credits, promotions-show, prep-prediction, admin users/businesses/payouts — **all correctly named** (`int $id` + manual `findOrFail`, or matching typed segments). Dead (unrouted) typed methods noted but left: `BusinessOwnerMenuController::update/destroy(Offering $offering)` and `BusinessOwnerPromotionManageController::update/destroy(int $id)`.
- URLs are unchanged for the React client (only segment names changed — `/food/5`, `/promotions/5`, `/riders/5`, `/booking/5`); no frontend impact.
- Dev DB: `group_checkouts.system_fee_total decimal(12,2) NOT NULL DEFAULT '0.00'` applied via tinker and verified (`SHOW COLUMNS`).
- Full suite after audit fixes: **248 passed-equivalent, 0 failed, 2 skipped, 1035 assertions — GREEN** (244 + 4 regression tests).

### P11.1 — COD Credit Settlement & Tourism Office Revenue: Complete

The COD money model is now fully auditable end to end: the tourist pays the rider in cash at the drop-off **and the rider keeps that cash**; the restaurant order was financed out of the rider's TrackTour credit wallet, which is debited **once** by the pre-existing `finalizeCredits()` path. P11.1 adds the missing settlement **allocation ledger** on top of that deduction (never instead of it, never a second wallet):

```
settlement_base = delivery.cod_credit_reserved == order.rider_financed_amount  (subtotal + system_fee)
    ├── restaurant_share = base − platform_fee        (default 80%, the restaurant's receivable)
    └── platform_fee    = base × cod_platform_fee_percent (default 20%, Tourism Office revenue)
```

- **Config first, never hard-coded**: `config/delivery.php → cod_platform_fee_percent` (`COD_PLATFORM_FEE_PERCENT=20` in `.env`/`.env.example`). The split is consumed only by `CodSettlementService::split()`; changing the env immediately changes the booked split (tested).
- **Single settlement ledger** (`cod_settlements`, migration `2026_09_20_000003_create_cod_settlements_table.php`): one row per settled COD order. Serves as BOTH the restaurant receivable ledger and the Tourism Office/admin revenue ledger. Columns: `settlement_number` (unique), `order_id` (**UNIQUE** = duplicate-split backstop), `delivery_id`, `business_id`, `rider_id`, `settlement_base`, `restaurant_share`, `platform_fee`, `status` (`settled`/`paid`), `settled_at`.
- **One canonical settlement path**: `NearestRiderService::settleCodDelivery` books the settlement **inside its existing DB transaction and delivery row-lock** — atomic with the single cash `Payment`, `RiderEarning`, order completion, and the one-time credit finalization. The rider's credit deduction is untouched and happens exactly once.
- **Base integrity guard**: `CodSettlementService::settlementBaseFor()` uses the exact reserved amount (`delivery.cod_credit_reserved`) and rejects a mismatch with `order.rider_financed_amount`, or a zero base — a settlement can never be invented from unfunded cash. Split arithmetic is decimal-safe (`restaurant_share = base − fee`), and the service asserts the split reconciles to the base.
- **No remittance, earnings separate**: the rider keeps the cash (single `Payment(method=cash, provider=rider)` for the full order total); no remittance liability is created. Rider earnings remain `rider_earnings` = delivery fee + eligible tip only (`recordEarning` untouched). Fast-delivery tips are preserved and never enter the settlement base or the TO revenue.
- **Cancellation / insufficiency**: cancel before completion releases the credit reservation (`COD_RELEASE`, existing path) and books **no** settlement; an unreserved delivery can never be settled (`record()` throws), so no restaurant/TO revenue is created without rider financing.
- **Multi-restaurant independence**: each restaurant sub-order settles against its own financed base — never the group `grand_total`.
- **Visibility endpoints**: `GET /business-owner/reports/cod-settlements` (restaurant receivable ledger + totals) and `GET /admin/reports/cod-settlements` (Tourism Office revenue ledger with source order/delivery/restaurant/rider). Both return the full allocation per order from `CodSettlementService::restaurantLedger()/tourismOfficeLedger()`.
- Tests: new `CodFinancialSettlementTest` **10 passed / 112 assertions** — 80/20 split, base==reserved==financed, single deduction, cash-not-a-remittance + earnings separation, idempotency (one row/order + UNIQUE backstop), insufficient-credit blocks everything, cancellation books nothing, multi-restaurant independence, config-driven split (₱100/₱500/₱1000 → ₱80/20, ₱400/100, ₱800/200, 10% override through the live settlement path), and fast-delivery tip exclusion. `CodDeliverySettlementTest` re-runs green (2 passed / 70 assertions) with the settlement integration live.
- **Full suite verified green after P11.1 verification pass: 258 tests / 1,149 assertions / 0 failures / 2 skipped.** `RestaurantSubOrderItemsLifecycleTest` was reconciled to the P11.2 rider-gated flow (dispatch at `waiting_restaurant` creation, riders accept before restaurants prepare): it now asserts per-sub-order deliveries exist in `notified` state at creation, rider A claims sub-order A and rider B claims sub-order B (re-offered via `cancelOtherPendingOffers`), and each sub-order's delivery stays bound to its accepted rider through readiness. Its `makeRider` now funds the rider wallet (`rider_credits.total_credits=10000`, `rider_status=available`) so COD reserve eligibility holds, matching the other COD tests.
- **Deferred (LOW, spec §5 completeness):** `rider_credit_transactions` records `order_id` but not `delivery_id`. The trail is reconstructable 1:1 via the UNIQUE `deliveries.order_id` map, and the dedicated `cod_settlements` ledger already carries `delivery_id`, so no correctness gap; a nullable `delivery_id` column (migration + `RiderCredit`/`RiderCreditService`/`NearestRiderService` threading) is scoped for a later hardening pass if required.

### P11.2 — Rider-Acceptance Gate: Complete

The critical rule — **NO ACCEPTED RIDER ⇒ NO PREPARATION** — is enforced on every prep-reaching path and now formally verified end to end:

```
tourist places order → restaurant order created → rider offer (dispatch at waiting_restaurant)
    → rider accepts → restaurant prepares → ready → pickup → delivered → completed
```

- **Gate:** `Order::hasAcceptedRider()` (delivery assigned to a rider) drives `requiresAcceptedRider()` in `BusinessOwnerOrderController` — `acceptOrder`, `startPreparation`, `markReady`, `acceptAll`, `updateStatus`→`preparing`/`ready`, `updateItemStatus`→`preparing`/`ready` — and in `BusinessOwnerKitchenController` (`updateStatus`, `updateItemStatus`). `acceptItem`→`accepted` alone never reaches `preparing` (item refresh keeps the sub-order `accepted`).
- **Hole closed:** `StaffDashboardApiController::updateOrderStatus` (`PATCH /staff/orders/{order}/status`) allowed `preparing`/`ready` without a rider — now gated identically. (The legacy Blade `StaffDashboardController` is unrouted/dead and untouched.)
- **No double-dispatch:** dispatch is created/offered at order placement (`waiting_restaurant`); `SmartDispatchService::scheduleDispatch` returns early when a delivery exists and `dispatchNow` skips assigned/pending — so the accept-order re-dispatch call is a safe no-op.
- **Atomicity:** accept is serialized on the delivery row-lock with COD credit reserve inside `handleRiderResponse`; binding is 1:1 via UNIQUE `deliveries.order_id`, one offer per rider via UNIQUE `(delivery_id, rider_id)`.
- Tests: new `RiderAcceptanceGateTest` **6 tests / 78 assertions** — 422 on every prep endpoint until acceptance then authorized immediately; order-`accepted`-but-riders-null still blocked; only the offered rider can claim; multi-restaurant independence (A prepares while B waits, deliveries permanently bound, rider A cannot claim B's delivery, owner A cannot satisfy its gate via rider B's assignment); decline re-offers to the next eligible rider without a duplicate offer; `no_rider_available` blocks forever. The two-riders-same-delivery `already_assigned` race remains covered by `ConcurrencyLockTest`.
- Full suite after P11.2: **264 tests / 1,227 assertions / 0 failures / 2 skipped**.

### P11.3 — Refund-Path Hardening: Complete

Payment refunds are now **provider-authoritative and retryable**: an order is only ever marked `refunded` after PayMongo confirms `SUCCESS`, failures leave it retryable, and every `pending_refund` is settled by an idempotent webhook handler plus a snapshot reconciliation scheduler. The invariant enforced throughout: **ONE provider refund ⇒ ONE internal effect**, and internal state never claims a refund the gateway disagrees with.

- **Provider-authoritative core** (new `app/Services/PaymentRefundProcessor.php`): `initiateRefund()` runs in a transaction with `payments::lockForUpdate()`, guards (already `refunded`/`pending_refund`/not paid), refuses to run while an active provider-backed refund exists, then books the refund — `SUCCESS` finalizes `refunded` immediately, `PENDING` sets `pending_refund`, and provider failure/null records a `failed` ledger row and leaves the payment `paid` (order stays refundable). `applyProviderStatus()` is the single idempotent status applier for webhooks and reconciliation — it never downgrades a `refunded` state. New relationships/columns: `Payment::refunds()` HasMany, `refunds.provider_refund_id` (nullable, unique) + `refunds.metadata` (json) via migration `2026_09_19_000001_add_provider_refund_id_to_refunds_table.php`.
- **Webhooks**: `PaymentController` now dispatches `refund.pending|succeeded|failed|updated` and `payment.refunded` to `handleRefundWebhook()` (event-type-authoritative; `refund.updated` reads the payload status); `handlePaymentFailed` refuses to downgrade an already-`refunded` payment. Replaying a `succeeded` webhook is a no-op.
- **Reconciliation** (new `app/Console/Commands/ReconcilePendingRefunds.php`, `payments:reconcile-refunds`, scheduled `everyThirtyMinutes` in `routes/console.php`): re-queries the provider per pending refund via new `PaymongoService::retrieveRefund` / `listPaymentRefunds` (with legacy `payment.metadata.refund.id` fallback), finalizes success, reverts failure to `paid`, restores an empty provider list to `paid`, and leaves unreachable refunds `pending_refund` — never blind-flips, never issues a refund.
- **Bug fixes**: `OrderRefundService::refundPaidOrder` no longer marks the order `refunded` on a failed/null gateway call (previous HIGH finding — it had also set the payment `cancelled`); `BusinessOwnerOrderController::rejectOrder` and `Tourist\FoodController::cancelOrder`'s inline refund duplicates were rewired through `refundPaidOrder()` with status-aware responses; `processItemRefund`'s standalone path now runs through the processor (its `provider_refund_id` was silently dropped before the column existed); `AutoRejectWaitingOrder`/`AutoCancelUndeliveredOrder` now preserve the processor's `refund_status` instead of clobbering it. Group-local/`refundCancelledItem` store-credit-ledger refunds remain unchanged by design (no gateway movement, documented).
- Tests: new `RefundPathHardeningTest` **15 tests / 83 assertions** — success finalizes refunded, provider failure keeps payment paid + order unrefunded + failed ledger, pending → `pending_refund`, succeeded/failed webhooks resolve state idempotently, duplicate webhooks / duplicate requests never duplicate financial effects, late `failed` never downgrades `refunded`, already-refunded & in-flight reject re-refund (asserting no provider call), reconciliation finalizes success / reverts failure / leaves unreachable pending, cancelled-order finals (fail ⇒ never marked refunded, success ⇒ marked refunded).
- Full suite after P11.3: **279 tests / 1,310 assertions / 0 failures / 2 skipped** (264 + 15 new).

### P11.4 — Payment Idempotency: Complete

Duplicate provider events and concurrent webhook deliveries can no longer create duplicate financial effects, while legitimate payment retries keep working. Webhook handling is now **exactly-once at the database level**, and payment state can never downgrade illegally:

- **Webhook exactly-once** (new `payment_webhook_events` table, UNIQUE `provider_event_id` = the stable PayMongo event id `data.id`): `PaymentController::webhook` derives a deterministic event key (event id → `type|resource-id` for legacy payloads → payload hash), then runs the event-id insert **and** the handler inside one transaction (`processWebhookEvent`). A repeated or concurrently delivered webhook loses its insert (`UniqueConstraintViolationException`) and becomes a no-op before the handler can run — the DB is the backstop, not an `if ($alreadyProcessed)`. Handlers resolve the payment by provider refs and lock it (`lockForUpdate`), so distinct events for the same payment serialize and converge.
- **State-machine guard** (`Payment::canApplyProviderVerdict`): verdict `paid` is applied only from non-refund states (pending/authorized/failed/cancelled converge to paid; refunded/pending_refund are never resurrected); verdict `failed` only from pending/authorized. This closes the previously-live `paid → failed` downgrade in `handlePaymentFailed` and the `refunded → paid` resurrection in `verifyAndConfirmPayment`/`checkAndConfirm` (both now re-lock + guard under a transaction).
- **Duplicate intent protection**: UNIQUE `payments.provider_payment_id` and UNIQUE `payments.provider_source_id` — a provider retry (timeout / HTTP 5xx / duplicate delivery) can never create a second payment row aliasing the same PayMongo session or payment. A blanket UNIQUE `(payable_type, payable_id)` was deliberately **not** added: multiple `pending` attempts per payable are legitimate retries; the one-authoritative-paid rule is enforced at the transition — `markPayablePaid` now short-circuits when the payable is already `payment_status='paid'`, so a second paid payment (or a re-run/crash-retry) can never re-run amounts, acceptance timestamps, dispatch, or group fan-out.
- **Retry after provider crash keeps every effect single**: delivery creation stays guarded by the existing `scheduleDispatch` order-row lock + UNIQUE `deliveries.order_id` (verified again in the new tests); `PaymentReceived` broadcasts and `markPayablePaid` side effects run at most once per payable.
- Migration `2026_09_19_000002_add_payment_idempotency_guards.php` (unique provider refs + `payment_webhook_events`). **Applied to and verified on the dev MySQL DB** via a one-off Schema/bootstrap script (the dev DB has no `migrations` table, as in P5.2/P9–P11.3): pre-check confirmed `payment_webhook_events` absent and **0 duplicate** `provider_payment_id`/`provider_source_id` values; `up()` applied; `SHOW CREATE TABLE payments` + `payment_webhook_events` verified `UNIQUE KEY payments_provider_payment_id_unique`, `payments_provider_source_id_unique`, `payment_webhook_events_provider_event_id_unique`; a live MySQL probe confirmed a duplicate `provider_event_id` insert raises `UniqueConstraintViolationException` (rolled back, no test rows persisted).
- Tests: new `PaymentIdempotencyTest` **13 tests / 59 assertions** — same webhook twice = one effect + single event row; concurrent duplicate event-id insert blocked by the UNIQUE backstop; already-committed event = no-op; three distinct events for one payment converge with a single finalization (stable acceptance/dispatch timestamps, one delivery); paid can't be downgraded by late `payment.failed`; failed → retry-paid stays possible; refunded/pending-refund can't be resurrected (webhook and checkAndConfirm); duplicate provider intent rejected at DB; duplicate `checkAndConfirm` applies once; webhook transaction rollback (crash leaves no event row and no transition, redelivery succeeds); legacy no-event-id payloads deduped by type+resource.
- Full suite after P11.4: **292 tests / 1,369 assertions / 0 failures / 2 skipped** (279 + 13 new). **P11.4 verified end-to-end**: dev MySQL schema applied + UNIQUE constraints live-tested.

### P11.5 — Realtime Completeness: Complete

The canonical order/delivery state transitions now reach every authorized consumer in real time through a **single bridge path** (event → listener → HTTP `/event` → audience rooms), with cancellation bridged as a terminal trip event and the socket engine's transient RAM cleaned up. The existing Zero-DB Socket.IO/GPS architecture was extended — never rebuilt.

- **Canonical bridge** (`app/Listeners/ForwardStatusEventsToBridge.php`): listens to `OrderStatusChanged`, `DeliveryAssigned`, `DeliveryStatusChanged` and forwards each to the socket engine via `WebsocketNotifierService::notifyStatusEvent`, computing the **audience rooms** `business:{business_id}`, `user:{user_id}`, `rider:{rider_id}`, `trip:{delivery_id}` + an enriched payload (order/business/user/rider/delivery ids, new status, `trip` for assigned trips). `notifyTripCancelled()` bridges cancellation as a terminal event.
- **Authoritative dispatch points**: `DeliveryAssigned` fires on successful rider acceptance in `NearestRiderService` (right after the ON-state/trip-assign notification, not on offers); `OrderStatusChanged` fires at the real status transitions in `BusinessOwnerOrderController` (accept→preparing, assign-rider→accepted, start-prepare→preparing, mark-ready→ready, acceptAll, acceptItem, reject→rejected) and `BusinessOwnerKitchenController::updateStatus`; `Order::refreshStatusFromItems` broadcasts item-driven `OrderStatusChanged`; `cancelDelivery()` (the canonical cancel path used by reject/auto-cancel/refund) bridges `notifyTripCancelled` only when it truly cancels. `DeliveryStatusChanged` was already dispatched post-commit at `NearestRiderService`, `RiderMapController`, `RiderDeliveryController` (verified, unchanged).
- **Channels & tokens**: `SocketChannelAuthorizer` + `SocketTokenController` mint role-scoped tokens: `POST /api/socket/user-token` (user:{id}) and `POST /api/business-owner/socket/token?business_id=` (business:{id}); `routes/channels.php` carries the Laravel channel definitions; `BroadcastServiceProvider` rewritten (Laravel 12.62 dropped the legacy base class) to route broadcasts + load channels. `TripTokenService::issueUserToken` extends the existing HMAC token schema to `user:{id}` rooms.
- **Socket engine** (Zero-DB): new `socket-events.js` exposes `validateAudienceRooms` (whitelisted `business/user/rider/trip` room shapes, de-duped), `routeStatusEvent` (event-name validation → one emit per room, each it-the-eventName+data), and `applyTripTerminal` (mark trip terminal in RAM, **release the radar rider back to `available`**, emit `trip_completed`/`trip_cancelled` + `dispatch_status_update`, evict the room members and RAM trip — idempotent on duplicates). `socket-server.js` gains `join_user_room` (HMAC-verified against `user:{id}`) and the `/event` HTTP endpoint (`verifyServerToken` + `routeStatusEvent`; invalid → 400, nothing emitted); the `/trip/complete` + `/trip/cancel` shared handler now uses `applyTripTerminal`. `socket-token.js` adds `issueUserToken`/`verifyUserToken`/`canJoinUserRoom`.
- **Frontend wiring**: new `useBusinessSocketNotifier` (mints `/business-owner/socket/token?business_id=` and joins `business:{id}`, invalidates kitchen queries on state events, connection-aware "Live/Polling" indicator) wired into `BusinessOwnerKitchen`; new `useUserSocketNotifier` (mints `/socket/user-token`, joins `user:{id}`) wired into `TouristOrderStatus` (invalidates the order-status query, live "Delivery Cancelled" on terminal cancel, hides Live Tracking) — the **cancellation exit behavior**; `useCustomerMapSocket` now surfaces `tripCancelled` and clears telemetry on a `trip_cancelled` receipt. HTTP polling remains the recovery/fallback for every view (never socket-authoritative).
- **Root-cause fix — duplicate events**: every listener fired **twice** because Laravel 12's `Application::configure()` enables event **discovery** while all 12 `app/Listeners` are also registered explicitly in `$listen` (raw listener counts = 4 per event). `bootstrap/app.php` now calls `->withEvents(false)` (with an explanatory comment), so each event reaches its listener exactly once. Without this, `delivery.assigned` was bridged twice per accept.
- **Dead code retired**: the old `useMerchantSocketNotifier` (private-unsubscribed, half-broken) is superseded by `useBusinessSocketNotifier` (no remaining consumers).
- Tests: `RealtimeCompletenessTest` **7 tests / 49 assertions** (HTTP-faked bridge) — rider accept fans out to `rider/trip/business/user` rooms with the enriched payload; duplicate acceptance = a single event (and re-accept no-ops at the DB); restaurant prepare→ready ordering and the preparation gate remain intact around the event dispatch; multi-restaurant/group orders emit per-restaurant rooms that stay isolated; canonical cancel (reject + `cancelDelivery`) bridges `trip_cancelled` + `order.status.changed`, is a no-op on terminal, and releases the COD reserve; token endpoints authorize per role (403/422 on cross-role/hostile use). JS: `socket-realtime.test.js` (7 tests: room validation/dedup, per-room fan-out, unauthorized rooms never emitted, terminal completion/cancel emit + RAM eviction + rider release, duplicate-terminal no-op) and user-token cases added to `socket-token.test.js` (6 tests) — **43 node tests pass**. Near-miss fixed in `applyTripTerminal`: radar key normalization (`String(freedRiderId)`) so a numeric bridge `riderId` releases a string-keyed RAM rider.
- Full suite after P11.5: **297 passed / 1,418 assertions / 0 failures / 2 skipped** (292 + 7 new PHP; 1,369 + 49 new assertions). **Regressed fully green** — including the `withEvents(false)` change re-running the entire suite (no listener-count-dependent tests exist).

### P11.6 — Acceptance-Gate Regression: Complete

Closed the item-level state-transition holes around the rider-acceptance gate so `preparing` is only ever reached when the kitchen is actually cooking:

- **`Order::refreshStatusFromItems` rule-3 fix (REAL BUG):** the item-refresh previously mapped `pendingCount > 0` to `preparing` whenever a rider was accepted. Two flows exploited it: `rejectItem` on one of several pending items flipped a `waiting_restaurant` order straight to `preparing` (a **rejection** authorized cooking), and `acceptItem` of one item (with a pending sibling still unacked) also jumped the whole sub-order to `preparing` — breaking the documented P11.2 invariant "item-accept alone never reaches preparing" for multi-item orders. Now `preparing` requires **at least one active item actually `preparing`**; accepted/pending-only item sets settle on `accepted` (or stay `waiting_restaurant` when nothing was accepted). All real prep paths still work (acceptOrder/acceptAll/startPreparation/kitchen explicitly set items to `preparing` first — verified by the existing lifecycle suites).
- **`acceptItem` payment-status fix (REAL BUG):** the `waiting_restaurant` branch stamped `payment_status='paid'` unconditionally, which marked a **COD** order paid the moment one item was accepted (before the rider collects cash at delivery). Now `paid` is only written when an actually-`authorized` online payment is captured (identical semantics to `acceptOrder`); COD waits until cash settlement.
- **`acceptAll` payment-status fix (same defect, MED from recon §2):** same conditioning — COD `acceptAll` no longer stamps `paid`.
- **Tests:** 5 new regression tests in `RiderAcceptanceGateTest` (`test_multi_item_accept_with_accepted_rider_stays_accepted_until_actually_preparing`, `test_multi_item_reject_with_accepted_rider_never_causes_preparing`, `test_cod_item_accept_keeps_payment_pending`, `test_cod_accept_all_keeps_payment_pending`, `test_prepaid_item_accept_captures_authorized_payment` — the last is the positive control that a real authorized payment still captures to `paid`). Combined with the existing no-rider multi-item regressions, every `preparing`-capable path is now covered: no-rider (all prep endpoints 422), with-rider item-accept/reject (stays non-preparing), and authorised-prep transition.
- Full suite after P11.6: **305 passed / 1,479 assertions / 0 failures / 2 skipped** (**300 + 5 new gate tests**; the rider-gate suite is now 14 tests / 139 assertions).

### P11.7 — Final System Verification: Complete

Post-P11.6 verification sweep across every subsystem, per the regression rule (targeted → full → docs → checkpoint):

- **Full Laravel suite**: 305 passed / 1,479 assertions / 0 failures / 2 skipped; JS socket suite: **43/43 passed**.
- **Targeted regression matrix** (105 passed / 743 assertions): dispatch concurrency (`ConcurrencyLockTest`), COD reservation/settlement (`CodDeliverySettlementTest` + `CodFinancialSettlementTest`), payment idempotency (`PaymentIdempotencyTest`), refund hardening (`RefundPathHardeningTest`), payouts (`RiderPayoutTest`), group checkout (`GroupedOrderDeliveryLifecycleTest`, `GroupItemRejectionRefundTest`, `RestaurantSubOrderItemsLifecycleTest`, `FastDeliveryTipTest`), dispatch scheduling/eligibility (`ScheduledDispatchProcessorTest`, `OrderSizeDispatchEligibilityTest`, `OneActiveDeliveryTest`, `ReadyToDeliveredOrderSyncTest`), GPS/telemetry (`GpsIntegrityTest`), route-model binding (`RouteModelBindingTest`), and realtime rooms (`RealtimeCompletenessTest`).
- **Route/API audit**: `route:list` verified the realtime token endpoints (`api/socket/user-token`, `api/business-owner/socket/token`) and the full business-owner order surface (accept / accept-all / assign-rider / item accept|reject|status / mark-ready / reject / start-preparation / update-status + kitchen item/order status + staff status). Implicit-route-model binding covered by the P10 audit + `RouteModelBindingTest`.
- **Architecture invariants re-verified**: no path can produce `preparing` without an accepted rider; one active delivery per rider; delivery ownership permanent; COD money flow (reserve → settle → single deduction → 80/20 split → cash kept by rider); provider-authoritative payment/refund idempotency; socket engine transient-only with HTTP recovery; admin/boundary never weakens these rules.
- **Documentation synchronized**: `docs/PROGRESS.md` (P11.6/P11.7 checkpoints), `docs/P11-recon.md` (item-gate + payment-status findings resolved).

The **delivery/dispatch/payment/realtime phase is declared complete (P11.1 → P11.7)**. Remaining P11-recon candidates 6 (state-machine hardening) and 7 (payout transition atomicity) are documented but intentionally deferred to the Admin-phase maintenance window. **Admin module (Tourism Office governance/monitoring) is the next build phase** (Phases 1–7 as outlined).

### P11.5 Gap Audit Follow-up — Item Accept/Reject Rider-Gate Drift: Fixed

During the P11.5 realtime completeness audit, an untested bypass of the P11.2 preparation gate was verified in `Order::refreshStatusFromItems()` rule 3: `BusinessOwnerOrderController::acceptItem()` / `rejectItem()` (and `updateItemStatus`/kitchen item status) allowed an item-level status change before rider assignment, and the shared item-status recalculation flipped the whole **order** status to `preparing` whenever a sibling item remained `pending` — an invalid preparation-authorizing state with `delivery.rider_id = NULL`.

- **Root cause**: the P11.2 gate checked only the direct prep endpoints. The item accept/reject path fed the shared recalculation, whose rule 3 treated a lingering `pending` sibling as "preparing" with no awareness of the rider gate. The existing `RiderAcceptanceGateTest` missed it because its relevant test used a single-item order (item accept leaves that order at `accepted`, never `preparing`).
- **Smallest canonical fix** (model-level, closes the bypass for every caller, not just the two endpoints): rule 3 in `app/Models/Order.php` now only permits the `preparing` transition when `preparationUnlocked = order_type !== 'delivery' || hasAcceptedRider()`. Otherwise the order stays at its pre-preparation state (`accepted` when items are accepted, `waiting_restaurant` otherwise). Item-level accept/reject before rider assignment **remains allowed** — item `accepted`/`rejected` alone does not authorize cooking, matching the existing P11.2 contract; only the order-level preparation transition is blocked.
- **Realtime invariant**: `OrderStatusChanged` is never emitted as a `preparing` transition from an invalid item operation — the backend state transition itself is prevented (the broadcast follows the persisted transition).
- Tests: `RiderAcceptanceGateTest` +3 tests / 22 assertions — multi-item accept pre-rider and reject pre-rider never produce `preparing` nor an invalid `OrderStatusChanged(preparing)` event; post-rider-acceptance multi-item workflow still proceeds normally (guard is a pure gate, not a workflow change). Existing single-item and all reflection-based lifecycle suites (`GroupedOrderDeliveryLifecycleTest`, `CodFinancialSettlementTest`, `CodDeliverySettlementTest`, `GroupItemRejectionRefundTest`) re-ran green.
- Full suite after fix: **300 passed / 1,447 assertions / 0 failures / 2 skipped** (pre-existing skips unchanged).

### P12.1 — Restaurant Wallet Foundation: Implementation Complete; Development Schema Pending

This P12 checkpoint supersedes the earlier statement that Admin was the next build phase: the next phase is **P12 — Restaurant Wallet & Financial Settlement**.

Established the restaurant-side account and immutable-ledger foundation without changing any existing payment, COD, refund, rider-credit, or payout behavior.

- **Wallet account:** `restaurant_wallets` is unique per business and stores cached `available_balance`, `pending_balance`, `total_earned`, and `total_withdrawn`, all decimal(12,2).
- **Immutable ledger foundation:** `restaurant_wallet_transactions` records a unique transaction number, wallet/business ownership, type, source reference, signed amount, and before/after snapshots for both available and pending balances. Supported types are `ORDER_EARNING`, `REFUND_DEDUCTION`, `ADJUSTMENT`, `WITHDRAWAL`, and `WITHDRAWAL_REVERSAL`.
- **Eligibility and provisioning:** `RestaurantWalletService::ensureForBusiness()` provisions exactly one empty wallet only for an approved food business (`Business::isRestaurant()`). The `Business` saved hook invokes this provisioning seam; it creates no monetary transaction and does not touch non-food or unapproved businesses.
- **Boundaries preserved:** `CodSettlement`, `CodSettlementService`, `NearestRiderService::settleCodDelivery()`, rider credit, PayMongo processing, refunds, and payouts are unchanged. P12.2 will introduce the common `order_settlements` record and the only money-moving wallet-posting service.
- **Database verification:** the two migrations and the one-wallet-per-business database unique constraint were exercised by Laravel's `RefreshDatabase` test database. The development database was inspected with `migrate:status`, but its application is intentionally pending: it already has two unrelated P11 migrations pending (`2026_09_19_000001_add_provider_refund_id_to_refunds_table` and `2026_09_19_000002_add_payment_idempotency_guards`), followed by the two P12 migrations. No broad `migrate` was run, so this checkpoint is not marked development-schema verified.
- **Tests:** new `RestaurantWalletFoundationTest` — 3 passed / 11 assertions (approved restaurant provisioning, non-food/unapproved exclusion, application duplicate prevention, and the database unique constraint).
- **Full Laravel suite:** **308 passed / 1,490 assertions / 0 failures / 2 skipped**.

### P12.2 — Common Settlement Record & Atomic COD Wallet Posting: Implementation Complete; Development Schema Pending

Added the common financial-effect layer while retaining `cod_settlements` as the authoritative COD allocation ledger. GCash allocation, refunds, withdrawals, and all financial UI remain deliberately out of scope.

- **Common settlement:** `order_settlements` has one database-enforced row per order and, for COD, one database-enforced link to its `cod_settlements` source. It records the source, persisted payment method, settlement base, restaurant amount, platform amount, and status.
- **Single writer:** `OrderSettlementService::recordCodSettlement()` locks the completed order and restaurant wallet, creates the common settlement plus exactly one `ORDER_EARNING` ledger entry, then updates cached wallet totals in the same database transaction. The wallet ledger has a unique `order_settlement_id` effect key as a second database backstop.
- **Canonical COD extension:** `NearestRiderService::settleCodDelivery()` still finalizes rider credit and records the existing COD allocation first. Once the order is atomically marked `completed`, it calls the P12 service in that same transaction. No rider-credit, cash, rider-earning, or COD-split calculation was changed or repeated.
- **Guards:** an incomplete order cannot create a common settlement; repeat calls return the existing common settlement without a second wallet entry; each business wallet is locked during the balance update; `UNIQUE(order_id)`, `UNIQUE(cod_settlement_id)`, and `UNIQUE(restaurant_wallet_transactions.order_settlement_id)` provide database-level duplicate protection.
- **Tests:** `CodFinancialSettlementTest` now has 11 tests / 131 assertions. It verifies COD common-settlement creation, allocation parity, one `ORDER_EARNING`, cached-wallet consistency, idempotent repeat posting, incomplete-order rejection, independent multi-restaurant wallet credits, the database duplicate-settlement backstop, and the existing single rider-credit deduction. Combined P12.1/P12.2 targeted run: 14 tests / 142 assertions.
- **Full Laravel suite:** **309 passed / 1,509 assertions / 0 failures / 2 skipped**. One prior run hit an unrelated one-second `PreparationPredictionTest` timestamp-boundary flake; the immediate full re-run passed cleanly.
- **Database status:** all four P12 migrations are verified through `RefreshDatabase` in the isolated test database. Development-schema application remains pending and was not attempted, because the development database still has unrelated pending P11 migrations; P12.2 is therefore not marked development-schema verified.

## Current Status (July 2026)

### P12.4 — COD Settlement Integration Verification: Complete

Verification-only checkpoint; no COD production logic was rewritten. The canonical `NearestRiderService::settleCodDelivery()` transaction remains: delivery/order lock → one rider-credit finalization → one authoritative `cod_settlements` allocation → completed order → one common `order_settlements` effect → one restaurant `ORDER_EARNING`/wallet update.

- Verified invariant: `delivery.cod_credit_reserved = order.rider_financed_amount = one rider-credit deduction = cod settlement base = restaurant share + platform share`.
- Verified allocation: restaurant wallet receives only the configured COD restaurant share (default 80%); Tourism Office/platform remains the 20% `cod_settlements.platform_fee`; cash is not rider earnings, while rider earnings remain delivery fee plus eligible tip.
- Verified duplicate/cancellation/group isolation through the existing COD financial, delivery, concurrency, and completion suites.
- Targeted matrix: 23 passed / 252 assertions. Full Laravel suite: **311 passed / 1,520 assertions / 0 failures / 2 skipped**. Development migrations remain unapplied.

### P12.3 — GCash Settlement Allocation: Implementation Complete; Development Schema Pending

- `OrderSettlementService::recordGcashSettlement()` is the existing settlement writer's GCash branch. It requires a completed order plus a PayMongo `paid` GCash payment (order-level or group-checkout payment).
- The allocation uses persisted checkout values only: restaurant amount is `subtotal`; delivery fee and rider tip are excluded; persisted `system_fee` is platform amount. Non-zero discounts or non-reconciling components are rejected rather than assigned by a new formula.
- `SyncOrderStatusFromDelivery` invokes this path after the canonical prepaid delivery completion transition. Existing COD settlement remains unchanged.
- Tests: `GcashOrderSettlementTest` covers provider confirmation, completion gate, duplicate no-op, and exclusion of delivery/tip/system components. Full Laravel suite: **311 passed / 1,520 assertions / 0 failures / 2 skipped**.
- Development schema remains pending because of the pre-existing pending P11 migrations; no broad migrate was run.

### Menu Groups Removal & Simplified Menu Creation: Complete

Maintenance change outside the P11/P12 financial scope: the **Menu Groups** feature (menu groups + menu group variations) was fully removed, and the business-owner **create-menu** flow was simplified to a single-item form.

- **Menu Groups removed end-to-end**: `BusinessOwnerMenuGroupController`, `MenuGroup` + `MenuGroupVariation` models, migrations `2026_08_25_100000`/`2026_08_25_100001` (deleted from disk), the `/business-owner/menu-groups*` API routes, the backend tables + migration records dropped from the dev DB and `track_tour_db.sql`, the two React pages (`BusinessOwnerMenuGroups`, `BusinessOwnerMenuGroupForm`), and their nav items / routes in `frontend/src/app/App.tsx`.
- **Create-menu simplified**: `BusinessOwnerMenuCreate.tsx` no longer offers variants/types — each menu item is one individual identity with its own name/price (create the same dish under different names/prices instead of using variations). The `has_variations`/`variations` editor and discount-preview gates were removed. The form still posts through the existing canonical `BusinessOwnerMenuManageController::store` (which ignores `has_variations`/`variations` anyway). The **Edit** page was intentionally left unchanged, and the tourist `offering_variations` flow was not touched.
- **Pre-existing refund bug fixed while here** (found by the full-suite regression): `PaymentRefundProcessor::recordLedger()` referenced an undefined `$forOrder` at line ~273, 500-ing every refund/cancel path. Fixed by accepting `$forOrder` as an optional parameter and passing it from the two `initiateRefund` call sites; `applyProviderStatus` falls back to `$payableId`.
- **Tests**: full Laravel suite **311 passed / 1,520 assertions / 0 failures / 2 skipped**; socket JS **43/43**. Frontend `vite build` succeeds (pre-existing tsc/oxlint warnings in untouched files remain).

### Group Delivery Unified Trip (Design Steps 3–5): One Group = One Delivery = One Rider: Complete

Rescoped the COD/group architecture with the user to steps 3–5 only: **credit-free COD eligibility**, **one physical delivery per group checkout**, **one rider per group delivery** — with all affected tests and migrations rewritten to the new model. Settlement/purchase records stay on the interim legacy base (persisted `order.rider_financed_amount`); the future formula ("actual purchase cost paid by rider" via a new `cod_purchases` table) is deferred.

- **One delivery per group checkout**: migration `2026_09_21_000010_add_group_delivery_anchor_to_deliveries_table.php` adds nullable `deliveries.group_checkout_id` with a UNIQUE group anchor and makes `deliveries.order_id` nullable. The per-order `UNIQUE(order_id)` backstop already existed from `2026_09_20_000001_add_concurrency_guards.php`; the new migration declares no duplicate index (sqlite rebuild and mysql branches both verified through `RefreshDatabase`).
- **Dispatch points**: `GroupOrderService::createGroup` fires `scheduleGroupDispatch` immediately for COD groups; `PaymentController`'s group-paid branch fires it for GCash groups once the checkout is paid. Child orders never spawn a delivery — `SmartDispatchService::scheduleDispatch` no-ops for group children, and `createOrGetGroupDelivery` creates/returns the single group trip (pickup anchored on the first/pickup restaurant, `order_id=null`, `rider_commission=40` split evenly across child orders).
- **Resolution helpers**: `Delivery::primaryOrder()/childOrders()`, `Order::activeDelivery()`, and the existing `hasAcceptedRider()` resolve the rider-preparation gate for every restaurant sub-order **through the shared trip**, so no per-restaurant delivery exists to bind (4.2/4.4 preserved).
- **Credit-free COD eligibility**: order acceptance no longer debits rider credit. `reserveCodCredit()` freezes `cash_due` (= order `total`, or group `grand_total` via `codAmountDue()`) with `cod_credit_reserved = 0` and never calls the legacy credit-reserve path; the dispatch gate is now `passesCodActiveOrderLimit` (active-order limit only). A low-credit rider stays COD-eligible and the ₱200 protected reserve is untouched.
- **Interim settlement base**: `CodSettlementService::settlementBaseFor()` uses `cod_credit_reserved` when > 0, otherwise the persisted `order.rider_financed_amount`; per-child cash payments amount to the child `total`. Settlement still records the single restaurant/platform 80/20 split and a single rider-credit deduction never occurs.
- **Tests rewritten to the new model** (session): `CodFinancialSettlementTest` 11/143 and `CodDeliverySettlementTest` 2/120 (credit-untouched, low-credit eligibility, cancelled-COD no-settlement, multi-restaurant COD settles per restaurant on one shared trip, shared-trip lifecycle + cash settlement); `RiderAcceptanceGateTest` 14/137 (prep gate resolves via the shared trip, single-trip ownership/binding, decline/reoffer, no-rider block); `GroupedOrderDeliveryLifecycleTest`, `RestaurantSubOrderItemsLifecycleTest`, and `RealtimeCompletenessTest` reconciled to the one-trip model (realtime room isolation now *per-restaurant business rooms riding a shared trip room*). Standalone-order suites (`ConcurrencyLockTest`, `OneActiveDeliveryTest`, `ScheduledDispatchProcessorTest`, `FastDeliveryTipTest`, `GpsIntegrityTest`, `OrderSizeDispatchEligibilityTest`, `GroupOrderServiceTest`) verified unaffected — non-group orders still bind per-order deliveries.
- **Full Laravel suite**: **311 passed / 1,571 assertions / 0 failures / 2 skipped** (a clean full-suite run — the earlier documented refund-path failures are all green). Socket JS **43/43**. Frontend `tsc --noEmit` reports only the pre-existing untouched-file errors.
- **Database**: the migration is verified via `RefreshDatabase` (sqlite `:memory:`); the development MySQL schema is **not** applied (pending-migration backlog), so this checkpoint is not marked development-schema verified.
- **Deferred**: `rider_credit_transactions.delivery_id` (AGENTS.md §17) remains future/low-priority. The `cod_purchases` ledger is **now implemented** (see the Purchasing-Cash checkpoint below) under the professor model with the amount anchored to the exact `CodSettlementService` allocation (settlement base), so the deferred "actual-cost" formula is superseded: the purchase ledger already reconciles to `order.rider_financed_amount`.
### COD Purchasing-Cash Flow (Professor Model): Complete & Verified

Implements the professor-required cash purchasing pipeline inside the existing credit-free COD architecture (AGENTS §5.1–5.3), without reintroducing a wallet and without changing dispatch, settlement, payments, refunds, or realtime:

```text
Tourist places multi-restaurant COD order
    ↓
ONE order + ONE shared delivery + ONE rider (existing)
    ↓
Rider accepts  →  cod_purchases per-restaurant stop rows created (atomic)
    ↓
Tourism Office issues purchasing cash (admin endpoint, RBAC) → ActivityLog audit
    ↓
Rider confirms cash receipt → buys/collects food at every restaurant
    ↓
ALL COLLECTED gate → rider may leave pickup area (picked_up)
    ↓
Delivery → tourist pays cash → settle-cod → settlement 80/20 → completed
```

- **`cod_purchases` ledger** (new table): one row per `(delivery, business)` — `purchase_number`, `purchase_amount`, `status` `pending → purchased → collected`, `purchased_at`, `collected_at`, plus `UNIQUE(delivery_id, business_id)` and index `(delivery_id, status)`. DB constraint verified in the live MySQL dev schema.
- **Money invariant**: `Σ purchase_amount = deliveries.purchasing_cash = order.rider_financed_amount = settlement base`. Each `purchase_amount` reuses the exact `CodSettlementService` allocation formula (business subtotal + system-fee share), so the purchasing ledger is guaranteed to reconcile to the restaurant 80% / Tourism Office 20% split booked at settlement. No rider credit/wallet is read, reserved, or deducted anywhere in the flow.
- **Issuance**: `PurchasingCashService::issuePurchasingCash()` (admin `POST /admin/deliveries/{delivery}/issue-purchasing-cash`, gated by `role:bansud_tourism_office`) validates COD + assigned rider + issueable stage (`assigned`/`en_route_pickup`/`arrived_pickup`), refuses duplicate issuance, and writes an `ActivityLog` (`purchasing_cash.issued`). `deliveries` gained `purchasing_cash`, `purchasing_cash_issued_at`, `purchasing_cash_issued_by`, `purchasing_cash_received_at`. Rider confirmation is `POST /rider/deliveries/{delivery}/purchasing-cash/receive` (idempotent).
- **Per-stop progression**: rider-only endpoints `GET /rider/deliveries/{delivery}/purchases` and `POST .../purchases/{purchase}/mark` (`purchased` then `collected`), each under a delivery row-lock; `purchased`/`collected` require the cash to be issued first, and `collected` requires `purchased`. Duplicate marks are rejected at the API layer (message-level guard) and are harmless no-ops in the DB (no effect rows).
- **ALL-COLLECTED departure gate**: `RiderDeliveryController::updateStatus('picked_up')` returns **422 "Collect food from every restaurant…"** until every `cod_purchases` stop for the delivery is `collected` (checked inside the existing delivery row-lock transaction; COD-only, via the canonical `isCodDelivery`). This enforces the professor's "all food collected" step as a hard backend gate, not UI state.
- **Accept-time initialization**: `NearestRiderService::handleRiderResponse` creates the per-restaurant stop rows atomically with assignment (idempotent — safe for double-taps/race re-runs).
- **Frontend**: `RiderMap` gains a pickup-stage **Purchasing Cash cockpit** (cash-issued state, Confirm-Cash-Received, per-restaurant Buy → Collect buttons, "All food collected — you can now leave for delivery" banner) that queries `/rider/deliveries/{id}/purchases`; `AdminLiveDeliveries` gains a **Purchasing Cash** column with an "Issue Cash" action for COD deliveries in the pickup stage. `DeliveryResource` exposes the purchasing-cash fields and per-stop ledger.
- **Tests**: `PurchasingCashFlowTest` 5 passed / 89 assertions — acceptance ledger reconciliation to `rider_financed_amount`, admin issuance + audit trail + duplicate-issuance rejection + RBAC (403 for a rider), rider confirm/mark API guard ordering (not-issued / wrong order / duplicate / invalid status), the `picked_up` gate until all collected, and a **full end-to-end multi-restaurant COD demo scenario** (accept → issue → receive → buy/collect both restaurants → picked_up → deliver → cash settle → completed with 2 restaurant allocations reconciling to the handed-out cash).
- **Full Laravel suite**: **316 passed / 1,582 assertions / 0 failures / 2 skipped** (pre-existing skips unchanged). Frontend `vite build` passes.
- **Database** (development, live MySQL): migration `2026_09_22_000010_create_cod_purchases_and_purchasing_cash_tables` applied via `php artisan migrate`; `SHOW COLUMNS` verified for `cod_purchases` and the four `deliveries` purchasing-cash columns.
- **Deterministic demo + live verification**: `CodDemoSeeder` (`php artisan db:seed --class=CodDemoSeeder`) creates 2 approved restaurants (A: Adobo ₱120 + Iced Tea ₱80; B: BBQ ₱100 + Calamansi ₱50), riders A/B (online, available, food service, fresh GPS), a tourist, and a Tourism Office account (password `Demo12345!`), then places ONE in-flight 2-restaurant COD order (one group checkout, one canonical order, one delivery) with the dispatch offer deterministically pending on **Rider A** — nothing pre-completed. Re-runs reuse the active delivery and refresh the offer (timed-out dispatch log rows are cleared before re-dispatch, since expired offers block `alreadyDispatchedRiderIds`). Live end-to-end validation against the running API on the **real MySQL dev DB** (`php` bootstrapped script driving real `Http` requests) passed **17/17 checks**: one delivery per group; offer → accept; Rider B 422 on the same delivery; stops A ₱220 / B ₱165; issuance ₱385 once + duplicate 422; cash-receipt confirmation; `picked_up` 422 until both stops `collected`; full trip to `delivered`; `settle-cod` completes; final ledger reconciles `Σ cod_purchases = purchasing_cash = rider_financed_amount = settlement base = ₱385` with **restaurant ₱308 (80%) / Tourism Office ₱77 (20%)**.

### P11.8 — Simultaneous Rider Offers & Atomic Acceptance: Complete

Hardened the dispatch/offer/acceptance layer so **every eligible rider gets an offer at once**, the rider may **accept any one of their pending offers**, a rider holds **only one active delivery**, and acceptance is **atomic** (an offer waves — being pinged is not being assigned). Built on the existing credit-free COD dispatch and the `booking_dispatch_logs` offer ledger — no new tables, no rebuilt dispatch engine.

- **Multi-ping offer wave**: `NearestRiderService::dispatchToNearest` now offers **simultaneously** to every eligible candidate (one `booking_dispatch_logs` row per rider, `UNIQUE (delivery_id, rider_id)` backstop already in place from P9, so a repeated wave can never duplicate an offer). The MySQL candidate query is the primary source; the coordinates-radar fallback remains for SQLite-restricted test contexts and DB-unsupported setups. Dispatch sets `dispatch_status = waiting_for_rider` — a wave, not an assignment.
- **Rider chooses among pending offers**: new `RiderDispatchController::offers()` (`GET /rider/dispatch/offers`, live riders only) returns every pending/notified offer for the authenticated rider with a shared `buildOfferPayload` (delivery/order context, pickup/dropoff, distance/estimate, `cod_amount`, `stops`, `restaurant_count`, per-offer expiry, payout). Frontend `RiderDispatchNotification` polls it every 4s: one offer → the existing alert machine, several → new `RiderOffersPanel` chooser with per-offer countdown/accept.
- **Atomic acceptance**: `handleRiderResponse` re-checks the offer **under the delivery row-lock** inside the existing transaction — an already-assigned delivery, an already-active rider, an expired offer, or a no-longer-pending log returns **409 Conflict** (only ineligibility is 422, the P11.2 contract). Double-tap / double-click resolves with the first accept winning and the second getting a clean 409. Declining/ignoring a wave (`handleNonAcceptResponse`) leaves the delivery on the radar for other offers.
- **Wave cancellation + socket notify**: the moment a rider claims a delivery, `cancelOtherRidersOffersForDelivery()` marks every same-delivery loser offer `cancelled` and `notifyOfferCancelled` bridges `delivery_offer_cancelled` → `rider:{id}` rooms through the existing `/event` path (`routeStatusEvent` already validates any `rider:\d+` room — **zero socket-server change**). `cancelOtherPendingOffers()` withdraws the accepting rider's own other offers; `redispatchIfOffered()` re-offers only when a delivery is unclaimed, in `notified|waiting_for_rider`, and has **no other pending offers** left in the wave.
- **Per-offer expiry + wave-guarded timeout**: each offer expires at `min(dispatched_at + DISPATCH_TIMEOUT_SECONDS(120), delivery.dispatch_expires_at)` (`offerExpiresAt`/`offerIsExpired`). `processTimeouts` locks the delivery row, leaves the wave alone while live offers remain, marks an expired log `timeout`, and re-dispatch only after the last offer lapses — so timeout cannot race an accept or spam a predated wave.
- **Frontend**: new `RiderOffersPanel` (multi-offer chooser: payout/stops/countdown per offer), rewritten `RiderDispatchNotification` (offers poll, 409 → drop the stale offer + toast + immediate `syncOffers()`, socket `delivery_offer_cancelled` → refetch + toast, local toast UI), `useRiderSocketReceiver` gains `onOfferCancelled`, and the delivery-request payload gains optional `stops`/`restaurant_count`/`cod_amount`.
- **Test seam**: new `DeliveryOfferConcurrencyTest` (9 tests / A–H) drives the **real** `dispatchToNearest` wave and **real** `handleRiderResponse` transaction, with a `NearestRiderService` subclass overriding only the two SQLite-unsafe SQL candidate finders and `WebsocketNotifierService` mocked to assert `delivery_offer_cancelled` fan-out — A: winner/loser 409 + cancelled + socket notify; B: choose-one → other re-offered + second accept now 409; C: three riders, two losers cancelled + notified; D: stale/never-offered accept → 409; E: offline/ineligible rider never offered; F: offers endpoint live-only and clears after accept; G: double-click first-wins/second-409; H: expired offer → 409 + `timeout` log + fresh wave re-offered. Reconciled drift (documented in-test per AGENTS §12): `RiderAcceptanceGateTest` 4× 422→**409** (accepted = conflict, not validation), `OneActiveDeliveryTest` loser log `'declined'`→`'cancelled'` (wave cancellation semantics), `ConcurrencyLockTest` loser accept now surfaces as offer-gone `conflict` (the `already_assigned` branch still fires under genuine row-lock overlap).
- **Full Laravel suite**: **325 passed / 1,643 assertions / 0 failures / 2 skipped** (316 + 9 new). Socket JS: **45/45** (+2 `delivery_offer_cancelled` fan-out/isolation tests). Frontend `vite build` passes; no new lint/type errors in the touched files.
- **Database**: no schema change (the `booking_dispatch_logs` UNIQUE `(delivery_id, rider_id)` backstop already shipped in `2026_09_20_000001_add_concurrency_guards.php`).

### COD Purchasing-Cash Flow (Professor Model): Complete & Verified

Implements the professor-required cash purchasing pipeline inside the existing credit-free COD architecture (AGENTS §5.1–5.3), without reintroducing a wallet and without changing dispatch, settlement, payments, refunds, or realtime:

```text
Tourist places multi-restaurant COD order
    ↓
ONE order + ONE shared delivery + ONE rider (existing)
    ↓
Rider accepts  →  cod_purchases per-restaurant stop rows created (atomic)
    ↓
Tourism Office issues purchasing cash (admin endpoint, RBAC) → ActivityLog audit
    ↓
Rider confirms cash receipt → buys/collects food at every restaurant
    ↓
ALL COLLECTED gate → rider may leave pickup area (picked_up)
    ↓
Delivery → tourist pays cash → settle-cod → settlement 80/20 → completed
```

- **`cod_purchases` ledger** (new table): one row per `(delivery, business)` — `purchase_number`, `purchase_amount`, `status` `pending → purchased → collected`, `purchased_at`, `collected_at`, plus `UNIQUE(delivery_id, business_id)` and index `(delivery_id, status)`. DB constraint verified in the live MySQL dev schema.
- **Money invariant**: `Σ purchase_amount = deliveries.purchasing_cash = order.rider_financed_amount = settlement base`. Each `purchase_amount` reuses the exact `CodSettlementService` allocation formula (business subtotal + system-fee share), so the purchasing ledger is guaranteed to reconcile to the restaurant 80% / Tourism Office 20% split booked at settlement. No rider credit/wallet is read, reserved, or deducted anywhere in the flow.
- **Issuance**: `PurchasingCashService::issuePurchasingCash()` (admin `POST /admin/deliveries/{delivery}/issue-purchasing-cash`, gated by `role:bansud_tourism_office`) validates COD + assigned rider + issueable stage (`assigned`/`en_route_pickup`/`arrived_pickup`), refuses duplicate issuance, and writes an `ActivityLog` (`purchasing_cash.issued`). `deliveries` gained `purchasing_cash`, `purchasing_cash_issued_at`, `purchasing_cash_issued_by`, `purchasing_cash_received_at`. Rider confirmation is `POST /rider/deliveries/{delivery}/purchasing-cash/receive` (idempotent).
- **Per-stop progression**: rider-only endpoints `GET /rider/deliveries/{delivery}/purchases` and `POST .../purchases/{purchase}/mark` (`purchased` then `collected`), each under a delivery row-lock; `purchased`/`collected` require the cash to be issued first, and `collected` requires `purchased`. Duplicate marks are rejected at the API layer (message-level guard) and are harmless no-ops in the DB (no effect rows).
- **ALL-COLLECTED departure gate**: `RiderDeliveryController::updateStatus('picked_up')` returns **422 "Collect food from every restaurant…"** until every `cod_purchases` stop for the delivery is `collected` (checked inside the existing delivery row-lock transaction; COD-only, via the canonical `isCodDelivery`). This enforces the professor's "all food collected" step as a hard backend gate, not UI state.
- **Accept-time initialization**: `NearestRiderService::handleRiderResponse` creates the per-restaurant stop rows atomically with assignment (idempotent — safe for double-taps/race re-runs).
- **Frontend**: `RiderMap` gains a pickup-stage **Purchasing Cash cockpit** (cash-issued state, Confirm-Cash-Received, per-restaurant Buy → Collect buttons, "All food collected — you can now leave for delivery" banner) that queries `/rider/deliveries/{id}/purchases`; `AdminLiveDeliveries` gains a **Purchasing Cash** column with an "Issue Cash" action for COD deliveries in the pickup stage. `DeliveryResource` exposes the purchasing-cash fields and per-stop ledger.
- **Tests**: `PurchasingCashFlowTest` 5 passed / 89 assertions — acceptance ledger reconciliation to `rider_financed_amount`, admin issuance + audit trail + duplicate-issuance rejection + RBAC (403 for a rider), rider confirm/mark API guard ordering (not-issued / wrong order / duplicate / invalid status), the `picked_up` gate until all collected, and a **full end-to-end multi-restaurant COD demo scenario** (accept → issue → receive → buy/collect both restaurants → picked_up → deliver → cash settle → completed with 2 restaurant allocations reconciling to the handed-out cash).
- **Full Laravel suite**: **316 passed / 1,582 assertions / 0 failures / 2 skipped** (pre-existing skips unchanged). Frontend `vite build` passes.
- **Database** (development, live MySQL): migration `2026_09_22_000010_create_cod_purchases_and_purchasing_cash_tables` applied via `php artisan migrate`; `SHOW COLUMNS` verified for `cod_purchases` and the four `deliveries` purchasing-cash columns.
- **Deterministic demo + live verification**: `CodDemoSeeder` (`php artisan db:seed --class=CodDemoSeeder`) creates 2 approved restaurants (A: Adobo ₱120 + Iced Tea ₱80; B: BBQ ₱100 + Calamansi ₱50), riders A/B (online, available, food service, fresh GPS), a tourist, and a Tourism Office account (password `Demo12345!`), then places ONE in-flight 2-restaurant COD order (one group checkout, one canonical order, one delivery) with the dispatch offer deterministically pending on **Rider A** — nothing pre-completed. Re-runs reuse the active delivery and refresh the offer (timed-out dispatch log rows are cleared before re-dispatch, since expired offers block `alreadyDispatchedRiderIds`). Live end-to-end validation against the running API on the **real MySQL dev DB** (`php` bootstrapped script driving real `Http` requests) passed **17/17 checks**: one delivery per group; offer → accept; Rider B 422 on the same delivery; stops A ₱220 / B ₱165; issuance ₱385 once + duplicate 422; cash-receipt confirmation; `picked_up` 422 until both stops `collected`; full trip to `delivered`; `settle-cod` completes; final ledger reconciles `Σ cod_purchases = purchasing_cash = rider_financed_amount = settlement base = ₱385` with **restaurant ₱308 (80%) / Tourism Office ₱77 (20%)**.

### P11.8 — Simultaneous Rider Offers & Atomic Acceptance: Complete

Hardened the dispatch/offer/acceptance layer so **every eligible rider gets an offer at once**, the rider may **accept any one of their pending offers**, a rider holds **only one active delivery**, and acceptance is **atomic** (an offer waves — being pinged is not being assigned). Built on the existing credit-free COD dispatch and the `booking_dispatch_logs` offer ledger — no new tables, no rebuilt dispatch engine.

- **Multi-ping offer wave**: `NearestRiderService::dispatchToNearest` now offers **simultaneously** to every eligible candidate (one `booking_dispatch_logs` row per rider, `UNIQUE (delivery_id, rider_id)` backstop already in place from P9, so a repeated wave can never duplicate an offer). The MySQL candidate query is the primary source; the coordinates-radar fallback remains for SQLite-restricted test contexts and DB-unsupported setups. Dispatch sets `dispatch_status = waiting_for_rider` — a wave, not an assignment.
- **Rider chooses among pending offers**: new `RiderDispatchController::offers()` (`GET /rider/dispatch/offers`, live riders only) returns every pending/notified offer for the authenticated rider with a shared `buildOfferPayload` (delivery/order context, pickup/dropoff, distance/estimate, `cod_amount`, `stops`, `restaurant_count`, per-offer expiry, payout). Frontend `RiderDispatchNotification` polls it every 4s: one offer → the existing alert machine, several → new `RiderOffersPanel` chooser with per-offer countdown/accept.
- **Atomic acceptance**: `handleRiderResponse` re-checks the offer **under the delivery row-lock** inside the existing transaction — an already-assigned delivery, an already-active rider, an expired offer, or a no-longer-pending log returns **409 Conflict** (only ineligibility is 422, the P11.2 contract). Double-tap / double-click resolves with the first accept winning and the second getting a clean 409. Declining/ignoring a wave (`handleNonAcceptResponse`) leaves the delivery on the radar for other offers.
- **Wave cancellation + socket notify**: the moment a rider claims a delivery, `cancelOtherRidersOffersForDelivery()` marks every same-delivery loser offer `cancelled` and `notifyOfferCancelled` bridges `delivery_offer_cancelled` → `rider:{id}` rooms through the existing `/event` path (`routeStatusEvent` already validates any `rider:\d+` room — **zero socket-server change**). `cancelOtherPendingOffers()` withdraws the accepting rider's own other offers; `redispatchIfOffered()` re-offers only when a delivery is unclaimed, in `notified|waiting_for_rider`, and has **no other pending offers** left in the wave.
- **Per-offer expiry + wave-guarded timeout**: each offer expires at `min(dispatched_at + DISPATCH_TIMEOUT_SECONDS(120), delivery.dispatch_expires_at)` (`offerExpiresAt`/`offerIsExpired`). `processTimeouts` locks the delivery row, leaves the wave alone while live offers remain, marks an expired log `timeout`, and re-dispatch only after the last offer lapses — so timeout cannot race an accept or spam a predated wave.
- **Frontend**: new `RiderOffersPanel` (multi-offer chooser: payout/stops/countdown per offer), rewritten `RiderDispatchNotification` (offers poll, 409 → drop the stale offer + toast + immediate `syncOffers()`, socket `delivery_offer_cancelled` → refetch + toast, local toast UI), `useRiderSocketReceiver` gains `onOfferCancelled`, and the delivery-request payload gains optional `stops`/`restaurant_count`/`cod_amount`.
- **Test seam**: new `DeliveryOfferConcurrencyTest` (9 tests / A–H) drives the **real** `dispatchToNearest` wave and **real** `handleRiderResponse` transaction, with a `NearestRiderService` subclass overriding only the two SQLite-unsafe SQL candidate finders and `WebsocketNotifierService` mocked to assert `delivery_offer_cancelled` fan-out — A: winner/loser 409 + cancelled + socket notify; B: choose-one → other re-offered + second accept now 409; C: three riders, two losers cancelled + notified; D: stale/never-offered accept → 409; E: offline/ineligible rider never offered; F: offers endpoint live-only and clears after accept; G: double-click first-wins/second-409; H: expired offer → 409 + `timeout` log + fresh wave re-offered. Reconciled drift (documented in-test per AGENTS §12): `RiderAcceptanceGateTest` 4× 422→**409** (accepted = conflict, not validation), `OneActiveDeliveryTest` loser log `'declined'`→`'cancelled'` (wave cancellation semantics), `ConcurrencyLockTest` loser accept now surfaces as offer-gone `conflict` (the `already_assigned` branch still fires under genuine row-lock overlap).
- **Full Laravel suite**: **325 passed / 1,643 assertions / 0 failures / 2 skipped** (316 + 9 new). Socket JS: **45/45** (+2 `delivery_offer_cancelled` fan-out/isolation tests). Frontend `vite build` passes; no new lint/type errors in the touched files.
- **Database**: no schema change (the `booking_dispatch_logs` UNIQUE `(delivery_id, rider_id)` backstop already shipped in `2026_09_20_000001_add_concurrency_guards.php`).

### Development Database Migration Reconciliation & Schema Verification: Complete

A full audit of the development MySQL database (`track_tour_db`) against `database/migrations/` found a **pending-migration backlog**, which was then applied and verified. This is the first checkpoint that marks the development schema as **verified**, closing the "Development Schema Pending" caveat left open by P12.1–P12.4, the Group Delivery, and COD Purchasing-Cash checkpoints.

**Audit before the run**

- **188 migration files / 180 recorded / 13 pending**; pending also included `2026_09_19_000002_add_payment_idempotency_guards`, whose schema was already present (applied earlier via a one-off bootstrap script) but never recorded — i.e. 1 genuinely unapplied-but-recorded-less migration plus 12 genuinely unapplied migrations.
- **Real schema drift confirmed**, not just bookkeeping: `refunds.provider_refund_id`/`metadata`/`order_id`, `restaurant_wallets`, `restaurant_wallet_transactions`, `order_settlements`, `deliveries.group_checkout_id` (with `deliveries.order_id` still NOT NULL), `order_items.business_id`, the `cod_settlements` `UNIQUE(order_id)` → `UNIQUE(order_id, business_id)` rework, the whole rider-credit system (`rider_credits`, `rider_credit_transactions`, `rider_top_ups`, `deliveries.cod_credit_reserved`, `rider_details.working_credit`/`reserved_working_credit`), and `cod_purchases` + the four `deliveries.purchasing_cash*` columns were all absent from the live DB.

**Applied**

- `php artisan migrate --force` ran **13/13 migrations, all DONE, no errors and no warnings**. These **13 requested migrations were the only database changes made** in this checkpoint — no other DDL, no data edits, no index/constraint changes beyond what those files declare. The five historical orphan `migrations` rows were deliberately **left untouched** (see below).
- Migration applied: `2026_09_19_000001`, `2026_09_19_000002`, `2026_09_21_000001`–`000006`, `2026_09_21_000010`, `2026_09_22_000001`–`000003`, `2026_09_22_000010`.

**Verification (SHOW CREATE TABLE pass on all 11 affected tables)**

- **Migrations: 188/188 files recorded → pending = 0.**
- **Column presence: 16/16 OK. Index assertions: 14/14 OK → schema/index drift = 0.**
- DDL spot-checks: `refunds` carries `UNIQUE refunds_provider_refund_id_unique` + `refunds_order_id_foreign … ON DELETE SET NULL`; `payments` carries both provider UNIQUEs; `payment_webhook_events` carries `UNIQUE provider_event_id` (the §6.1 backstop); `restaurant_wallets`/`order_settlements`/`cod_purchases` carry their declared UNIQUE keys (`business_id`, `order_id`, `cod_settlement_id`, `delivery_id + business_id`); `restaurant_wallet_transactions` carries the unique `order_settlement_id` and `refund_id` effect keys.
- `deliveries.order_id` verified `IS_NULLABLE = YES` with `UNIQUE deliveries_group_checkout_id_unique` added; `UNIQUE deliveries_order_id_unique` is **retained by design** as the one-order/one-delivery backstop declared in `2026_09_21_000010`'s docblock (§4.1).
- `cod_settlements` verified: `UNIQUE (order_id, business_id)` present, plain `KEY (order_id)` present, old `UNIQUE (order_id)` gone.
- Rider-credit removal verified: `rider_credits`, `rider_credit_transactions`, `rider_top_ups` all absent; `deliveries.cod_credit_reserved`, `rider_details.working_credit`, `rider_details.reserved_working_credit` all absent.

**Test results**

- **Full suite before the GD guard: 320 passed / 1,606 assertions / 4 failed / 3 skipped.**
- All 4 failures were a single environment root cause — `Call to undefined function imagecreatetruecolor()` in `tests/Feature/BusinessRegistrationOcrTest.php:61` (PHP 8.2.12, `GD loaded: NO`). **Confirmed the four failures occur before any DB access**: each one throws inside the `createTestImage()` helper (`imagecreatetruecolor` is the first statement), which runs before any request is dispatched or assertion is made — so the failures are provably unrelated to the migration.
- **GD guard added** to all four GD-dependent tests in `BusinessRegistrationOcrTest`, matching the existing `OfferingManagementTest:250-252` pattern verbatim (`if (! extension_loaded('gd')) { $this->markTestSkipped('GD extension is required to create fake images.'); }`). The suite now reports an environment prerequisite instead of four misleading failures; the non-GD test in that file (`test_business_creation_rejects_without_required_fields`) is untouched and still runs.
- **3 skipped, all understood** (test DB is in-memory SQLite per `phpunit.xml`): `TouristApiTest` — SQLite does not support `HAVING` on non-aggregate queries; `RepositoryTest` — Haversine (`acos`/`sin`/`cos`) functions not in SQLite; `OfferingManagementTest` — GD extension required to create fake images.
- The suite runs on `DB_CONNECTION=sqlite` / `DB_DATABASE=:memory:`, so all 320 passing tests migrate the schema from scratch independently of `track_tour_db` — confirming the migration set is internally consistent, not merely applied to the dev DB.

**Remaining (non-functional) mismatch, deliberately left alone**

- **5 historical orphan `migrations` rows** — rows exist for migration files that were deleted from disk: `2026_08_25_100000_create_menu_groups_table`, `2026_08_25_100001_create_menu_group_variations_table` (Menu Groups feature removal), `2026_09_14_000001_rename_rider_credits_to_rider_wallets`, `2026_09_14_000002_extend_rider_credit_transactions`, `2026_09_14_000003_create_rider_top_ups_table` (superseded by the current `2026_09_14_000001`/`000002` files). They are harmless to `migrate` (they simply never re-run) and cause **no functional or schema problem**, but they make `recorded` (193) ≠ `files` (188) and mean a fresh clone's migration history will not match this DB's. **Not deleted** in this checkpoint: removing them rewrites recorded migration history without fixing anything functional. Reconciling repository migration history for fresh-clone consistency is a separate decision.
- Consequently the "tables in DB with no create-migration" finding is fully explained: `offerings`/`offering_categories` (renamed from `products`/`product_categories` by `2026_07_07_070558`) and `menu_groups`/`menu_group_variations`. **Correction to the Menu Groups Removal checkpoint above:** that checkpoint records "the backend tables + migration records dropped from the dev DB and `track_tour_db.sql`". Re-verified in this checkpoint: the **SQL dump is clean** (`track_tour_db.sql` contains no `menu_group` CREATE statement), but the **development MySQL database still has both tables** (`Schema::hasTable('menu_groups') === true`, `menu_group_variations === true`) **and both migration rows** (batch 4). So the removal was completed in code and in the dump, but not in the dev DB — the two leftover tables are inert (no model, route, or controller references them) and are reported here rather than dropped, since dropping them is a schema change outside this checkpoint's 13-migration scope. The four migration-created tables absent from the DB are also intentional: `products`/`product_categories` (renamed), `business_documents` (dropped by the rebuild-to-uploads migration), `business_category_documents` (dropped by `2026_07_23_120000`).

**Full Laravel suite after the GD guard: 327 tests / 1,604 assertions / 0 failures / 7 skipped — GREEN** (4 failed → 0 failed; the 7 skips are the 3 pre-existing SQLite/GD skips + the 4 newly guarded OCR tests). Assertion delta 1,606 → 1,604 is fully accounted for: `test_business_created_with_documents_and_ocr_data` executed its 2 `assertNotNull` seeding checks *before* hitting the GD error, and those 2 assertions disappear once the test skips up front.

Socket JS suite: **45/45** (unchanged; not re-run in this checkpoint).

---

### Rider Stale-`busy` Release on Delivery Cancellation: Complete

**Symptom** — `POST /api/rider/availability/toggle` answered **409 Conflict** (from `frontend/src/shared/layouts/DashboardLayout.tsx:206`, surfacing as an uncaught `AxiosError` at `:215`). The route has exactly one 409 source: `RiderController::toggleAvailability()` → `errorResponse('You are currently on a delivery. Complete it before going offline.', 409)`, fired whenever `rider_details.rider_status = 'busy'`.

**Root cause** — `NearestRiderService::cancelDelivery()` changed only `deliveries.status → cancelled` and never released the rider. The `busy` state is set atomically with the assignment on accept (`NearestRiderService`, accept transaction: `rider_id` + `rider_status = 'busy'`), but is only cleared by success paths: prepaid `delivered` (`RiderDeliveryController`, `RiderMapController`), COD `settle-cod` (`NearestRiderService`), and guide trip end (`TripTrackingController`). Every cancellation entry point — tourist cancel, restaurant reject, `AutoRejectWaitingOrder`, `AutoCancelUndeliveredOrder`, refund-driven cancel — funnels through `cancelDeliveryForOrder()` → `cancelDelivery()`, so a rider whose delivery was cancelled stayed `busy` indefinitely:

```text
delivery.status = cancelled     rider_status = busy     → toggle = 409 forever
```

**Fix (smallest authoritative layer)** — inside the existing `cancelDelivery()` transaction, immediately after the status flip:

- **Conditional release** via new helper `riderBusyStateOwnedBy()`: release only when (a) the rider is still `busy`, and (b) the rider has **no other non-terminal delivery**. A COD delivery parked at `delivered` until `settle-cod` counts as occupying, so the intentional "busy until cash is collected" rule is preserved and a genuinely occupied rider is never blindly set `available`.
- The release runs **inside the same transaction** as the cancellation, so the invariant is atomic — no crash window can re-create the stale state.
- **Race safety:** the accept path writes `rider_id` + `busy` in one transaction, so a concurrent accept is either already visible here (release skipped) or commits after us (overwrites back to `busy`). Both orderings stay correct without extra locks.
- **Post-commit, best-effort** `firebase->setRiderStatus(..., AVAILABLE, ...)` mirrors the release to the socket radar so dispatch stops treating the rider as busy.
- The legitimate conflict is untouched: `busy` + an active delivery still returns 409, and `cancelDelivery()` still refuses `delivered`/`completed`/`cancelled` deliveries.

**Deliberately not changed** — frontend error handling (separate UX follow-up), and no acceptance/dispatch/COD/one-active-delivery logic.

**Tests** — new `tests/Feature/RiderBusyReleaseTest.php`, 6 tests / 17 assertions: (1) cancelling the owning delivery releases the rider → toggle 200; (2) genuine 409 preserved while on a delivery; (3) rider with another active delivery is *not* released; (4) a non-`busy` rider is never promoted to `available`; (5) the shared `cancelDeliveryForOrder()` caller inherits the release; (6) COD `delivered` is not cancelled and keeps the rider busy (409).

**Full suite: 333 tests (326 passed + 7 skipped) / 1,621 assertions / 0 failures — GREEN.** Δ vs the previous checkpoint = +6 tests / +17 assertions, exactly the new file; the 7 skips are the same known environment skips (4 GD-guarded OCR, `OfferingManagementTest` GD, `TouristApiTest` SQLite HAVING, `RepositoryTest` Haversine).

**Deferred follow-ups**

- **Frontend:** `toggleRiderAvailability()` still has no `try/catch` (`DashboardLayout.tsx:205-215`) — any non-2xx becomes an unhandled promise rejection. UX-only fix, pending decision; it must not mask the backend message.
- **Data repair:** riders already stuck at `busy` in `track_tour_db` stay stuck until they complete/settle or are reset manually — the fix prevents new occurrences but does not retroactively clean rows (repair SQL offered, not run).
- **Related, separate:** PING delivery reliability checkpoint — `docs/architecture/delivery-offer-atomic-acceptance.md` and `docs/architecture/dispatch-ping-reliability-spec.md`.

---

### Firebase Realtime DB Fully Removed (rider "Go Online" timeout root cause): Complete & Verified

**Symptom** — clicking **Go Online** in the rider sidebar showed `Unable to change availability right now.` (`frontend/src/shared/layouts/DashboardLayout.tsx:252`). That string is the *fallback* used only when the error carries **no `message`**, i.e. no JSON body at all — a 409/403/422 would have surfaced the backend's own text.

**Root cause (measured, not guessed)** — `POST /api/rider/availability/toggle` performed **2–3 sequential Firebase RTDB HTTP calls** (each `Http::timeout(5)`) *before* returning, while the shared axios client aborted at **10s**:

```text
live timings before the fix: 6.1s / 7.4s / 8.8s / 9.5s   (3 × ~3s RTDB round trips)
axios timeout:               10s  →  ECONNABORTED, no response body  →  generic fallback
```

`FirebaseService` targets `track-tour-cce1e-default-rtdb.firebaseio.com`, which this environment reaches in ~1.7s/401 and regularly times out at 5s (`laravel.log`: `Firebase patch failed: cURL error 28`), so any spike pushed the request past 10s. The DB write had already committed — the rider *was* online while the UI reported failure.

**Decision** — full removal of `FirebaseService` (user decision; consistent with ADR 003, where Socket.IO was already chosen over Firebase):

```text
deleted:  app/Services/FirebaseService.php, config/firebase.php,
          firebase.rules.json, FIREBASE_RULES.md
.env:     FIREBASE_* and VITE_FIREBASE_* (15 lines) removed
```

**Call sites removed (all were best-effort mirrors; MySQL was already authoritative):**

- `RiderController` — `toggleAvailability`, `toggleAvailable`, `switchService` status/location mirrors; unused `RiderLocation` import.
- `AuthController::logout` — `removeRider` / `setOnlineStatus`.
- `NearestRiderService` — constructor dependency, the dead `findNearestFromFirebase()` candidate finder, dispatch `createRiderRequest`/`createBookingRequest` (gated on `firebase.dispatch_enabled`, already `false`), accept/decline/timeout `removeRiderRequest` cleanup (5 sites), `no_rider_available` + accept status mirrors, and the cancellation release mirror (incl. the now-unused `$releasedRiderId` plumbing). `findNearestAvailableRiders()` still resolves **only** from MySQL — unchanged.
- `TripTrackingController` — guide trip start/location/end RTDB nodes; `location_sequence` increment (only consumer was the RTDB payload) and `tourist_uid` / `tracking_path` / `guide.firebase_uid` payload keys.
- `ChatController` — `broadcastToFirebase()` (controller is unrouted; the live message screens use `/tourist/messages`, `/rider/messages`).
- `RiderMapController` — `firebase_config` payload key (no frontend consumer).
- `DeliveryService` — unused constructor dependency.
- `BusinessOwnerGuideController` — `firebase_uid` payload key.

**Kept deliberately:** `users.firebase_uid` column and its migration (nullable, unwritten — dropping it is a separate schema decision); Socket.IO/GPS/dispatch/COD/acceptance-gate architecture untouched.

**Verification**

- **Live endpoint, same rider/token as the diagnosis:** `9.5s → 2.96s (cold) → 0.77s (warm)` per toggle, HTTP 200, status flips correctly. Comfortably inside any client timeout.
- **Full Laravel suite: 337 tests / 1,654 assertions / 0 failures / 7 skipped — GREEN** (Δ = +4 tests vs the 333-checkpoint; the 7 skips are the known environment skips: 4 GD-guarded OCR, `OfferingManagementTest` GD, `TouristApiTest` SQLite HAVING, `RepositoryTest` Haversine).
- **Socket JS suite: 45/45.**
- Test updates: the 11 anonymous `NearestRiderService` subclasses now construct with no arguments (`new class() extends NearestRiderService`), `DeliveryOfferConcurrencyTest` no longer sets `firebase.dispatch_enabled`, and the stale `use App\Services\FirebaseService;` import was dropped from `CodFinancialSettlementTest`. Because the mirrors are gone, those tests no longer fire real outbound HTTP.
- `php -l` clean on `app/` and `tests/`.

**Incidental fix found during the lint sweep:** `app/Http/Controllers/StaffDashboardController.php` had `use Carbon;` next to `use Illuminate\Support\Carbon;` — a PHP fatal ("Cannot use Carbon as Carbon") that broke the file the moment it was loaded. Line removed; `Carbon::today()` now resolves through the `Illuminate\Support\Carbon` import.

**Docs updated:** `README.md` (service section now describes `WebsocketNotifierService`, NearestRiderService bullets corrected), `docs/decisions/003-websocket-not-firebase.md` (amendment recording the removal), `docs/architecture/dispatch-ping-reliability-spec.md` (channel 1 struck out; only WebSocket ping + HTTP polling remain).

**Known deferred items**

- `users.firebase_uid` column retention (schema cleanup, low priority).
- `delivers.location_sequence` is now write-only (its sole consumer was the RTDB payload) — left in place, no migration.

---

### Landing Card Feed — Realtime DB-Backed Filter Tabs: Complete & Verified

**Feature** — the landing page's card grid (White Beach, Tamaraw Falls, …) was a hardcoded `DEFAULT_SPOTS` array, and the filter tabs (All / Tourist Spots / Food / Businesses / Resorts) were inert: `activeTab` was set by the buttons but never used to filter, so every tab rendered the same six fake cards.

- **New public endpoint** `GET /api/landing/cards` (`LandingContentController::cards()`), read from MySQL on every request: active `tourist_destinations` first, then approved `businesses`, newest first, normalised to `{ key, types[], title, location, category, rating, image }`. `types` = filter-tab membership, classified by business category name (`CARD_TABS_BY_CATEGORY`); a `Hotel & Restaurant Combination` lands in both **Food** and **Resorts**, unclassified categories fall back to **Businesses**. Optional `?limit=` (default 200, max 500).
- **Frontend** (`frontend/src/pages/LandingPage.tsx`): `useQuery(['landing-cards'])` with `refetchInterval: 30s` + refetch-on-focus (the app default is 5-min staleTime / no focus refetch, so both are overridden here), `TAB_TYPE` map wired to the five tabs, search still filters client-side, real cover images via `toAssetUrl()`, rating star rendered only when a rating exists, per-tab empty state. `DEFAULT_SPOTS` / `LandingSpot` removed from the page.
- **Known drift, intentional:** the Tourism Office *Landing Content* editor's `spots_json` fields no longer drive this grid (hero + categories still do). Destinations are now managed through Tourism Management → Destinations; the admin endpoint still accepts/stores `landing_spots` untouched.
- **Dev DB state at verification:** `active destinations = 0`, `approved businesses = 7` — so *Tourist Spots* correctly renders its empty state until destinations are created.

**Tests** — new `tests/Feature/LandingCardsTest.php`, 8 tests / 25 assertions: public/no-auth, active-vs-inactive destination, approved-vs-unapproved business, card field shape, tab classification incl. the dual-tab combined hotel, `attraction_type` badge, rating null-vs-4.8, limit bounds.

**23:59 suite flake — fixed (test-only).** An earlier full run produced 13 failures, all `InvalidArgumentException: Restaurant A is currently closed (Opens tomorrow at 12:00 AM)` from `GroupOrderService::createGroup()`. Cause: `Business::isInsidePeriods()` tests `$currentMin < $close` (**close is exclusive**), so fixtures declaring "open 24/7" as `[['00:00','23:59']]` read as **closed during the single minute 23:59 Manila**. The run crossed midnight, landing 13 `createGroup` calls in that minute.

- **Fix:** 11 fixtures changed to `[['00:00','23:59'], ['23:59','00:00']]` — the second period is taken by the existing overnight branch (`open 1439 > close 0`), covering the boundary minute. Verified side effects: the previous-day spillover filter picks the period up but its `isInsidePeriods(..., $isOvernightSet = true)` test (`currentMin < 0`) is a harmless no-op, and no test asserts schedule/availability text.
- **Production deliberately untouched:** making close inclusive would change when real restaurants stop accepting orders — an authoritative business rule, not a test defect.
- **New guard:** `tests/Unit/BusinessHoursBoundaryTest.php`, 3 tests / 8 assertions — proves the old fixture returns `isOpenNow() === false` at a frozen 23:59 Manila (reproduces the flake deterministically), that the new fixture is open at 00:00/08:30/12:00/23:58/23:59, and that `isAcceptingOrders()` — the exact gate `createGroup()` uses — is true at the boundary.

**Regression checkpoint — GREEN:**

```text
Tests:       344 total → 337 passed / 7 skipped / 0 failures
Assertions:  1,654
Duration:    463.83s
23:59 flake reproduced: No
```

Δ vs the previous checkpoint (333 tests / 1,621 assertions / 0 failures / 7 skipped) = +11 tests / +33 assertions = 8 (`LandingCardsTest`) + 3 (`BusinessHoursBoundaryTest`). The 7 skips are the same known environment skips (4 GD-guarded OCR, `OfferingManagementTest` GD, `TouristApiTest` SQLite HAVING, `RepositoryTest` Haversine).

**Independent corroboration of the wall-clock diagnosis:** the immediate post-midnight rerun (before the fixture fix) was already `334 passed / 7 skipped / 0 failures` — it simply never executed during the bad minute.

Socket JS suite: 45/45 (unchanged; not re-run in this checkpoint). Frontend `npm run build` ✓ clean (`tsc` reports no errors in `LandingPage.tsx`; the repo has pre-existing type errors elsewhere that `vite build` does not check).

---

### Rider Auto Accept — First-Ping Auto Acceptance: Complete & Verified

**Problem.** The **Auto accept** tile in the rider status panel was a dead `<button>` — no `onClick`, no state, no column anywhere in the codebase. Tapping it did nothing.

**Decisions (user-confirmed):**
1. *Server-persisted flag + the rider's device does the accepting* — not a localStorage-only flag, and not server-side acceptance inside dispatch (which would mean editing canonical `NearestRiderService`).
2. *Stays armed* — every new ping is taken while the rider is free, not a single one-shot.

**Implementation**

| Layer | Change |
|---|---|
| Schema | `rider_details.auto_accept` — `boolean NOT NULL DEFAULT 0` after `current_service` (`2026_09_23_000001`) |
| Endpoint | `PATCH /api/rider/auto-accept` (`role:rider`) → `RiderController::switchAutoAccept()` — `required\|boolean`, `updateOrCreate` (respects `UNIQUE(user_id)`), returns the stored value |
| Exposure | `UserResource.auto_accept`, so `/api/user`, login, and refresh all carry it |
| Toggle UI | `DashboardLayout.tsx` — the tile now calls the endpoint: `aria-pressed`, active/emerald state, `On`/`Off`/`…`, in-flight guard, inline error + `fetchUser()` reconcile |
| Accepting | `RiderDispatchNotification.tsx` — while the flag is ON and the rider is online, takes the **first ping** (earliest `dispatched_at`) through the *same* `PATCH /rider/dispatch/accept` the manual button uses |

**Architectural decisions**
- **Dispatch does not know the flag exists.** `NearestRiderService` is untouched — candidate eligibility, offer wave, 120s window, COD eligibility, and re-dispatch are unchanged (AGENTS.md §9/§16). Documented in `docs/business-rules/rider-dispatch.md` §5.
- **The toggle is state only.** Acceptance stays the exclusive job of the canonical atomic accept path, so one-active-delivery, expiry, COD eligibility, and 409/422 semantics all apply to an auto-accept exactly as to a tap.
- **No poll loop.** A delivery already attempted once is remembered in a ref `Set`; a rejected attempt (409 claimed / 422 ineligible) degrades to the normal manual offer UI instead of re-firing every 4s.
- **`whenLoaded()` trap.** Laravel's `ConditionallyLoadsAttributes::whenLoaded()` returns `null` when the related row doesn't exist (line 267), so a rider who had never created a `rider_details` row would read `auto_accept: null` ("unknown"). Switched to `when(relationLoaded(...))` so it emits a real `false`, and omits the key entirely when the relation isn't loaded (no N+1).
- Works on every rider page: `RiderDispatchNotification` is mounted at the `/rider` route element (`App.tsx:763`), not inside a single page — including the settings page.
- The rider must be online with the app open — which it already must be for GPS. Closed app ⇒ no auto-accept, identical to a rider who never taps.

**Tests** — new `tests/Feature/RiderAutoAcceptTest.php`, 10 tests / 32 assertions:
guest 401 · non-rider 403 · default off (no `rider_details` row yet) · enable · disable without duplicating the `UNIQUE` row · value survives a fresh request · non-boolean → 422 · missing field → 422 · **enabling never accepts a pending offer** (delivery stays `TripStatus::WAITING`, `rider_id` null, dispatch log `pending`, `rider_status` still `offline`) · **disabling never releases an active delivery** (stays `ASSIGNED` + `busy`).

**Regression checkpoint — GREEN:**

```text
Tests:       354 total → 347 passed / 7 skipped / 0 failures
Assertions:  1,686
Duration:    205.37s
```

Δ vs the previous checkpoint (344 tests / 1,654 assertions / 0 failures / 7 skipped) = **+10 tests / +32 assertions** = exactly `RiderAutoAcceptTest`. The 7 skips are the same known environment skips (4 GD-guarded OCR, `OfferingManagementTest` GD, `TouristApiTest` SQLite HAVING, `RepositoryTest` Haversine).

**Database verification (per §11):** migration ran on the dev DB (`2026_09_23_000001 … DONE`), `SHOW CREATE TABLE rider_details` confirms `` `auto_accept` tinyint(1) NOT NULL DEFAULT 0 `` positioned after `current_service`, and `UNIQUE KEY rider_details_user_id_unique (user_id)` intact.

**Frontend verification:** `npm run build` ✓; oxlint 0 errors (1 pre-existing warning in an untouched effect); the unused `MapPin` import in `RiderDeliveryRequestAlert.tsx` was removed (`tsc` TS6133). Remaining `tsc` errors in `DashboardLayout.tsx:735`, `RiderDashboard.tsx`, `RiderMap.tsx`, `useOsrmRoute.ts`, `RiderActiveTripContext.tsx` are pre-existing and unrelated. Socket JS suite not re-run (no socket changes; 45/45 last known).

**Known minor:** flipping the toggle on device A is picked up by device B on its next `fetchUser()` (socket connect, trip cancel, or error reconcile), not instantly.

**Follow-up fix — false "Failed to update auto accept".** The toggle reported failure even though the write succeeded. Diagnosed by probing the real browser path (`localhost:3000` → Vite proxy → `php artisan serve :8000`): `PATCH /api/rider/auto-accept` answers `200` both direct and through the proxy, and `GET /api/user`, `/rider/dashboard`, `/rider/dispatch/offers` all answer `200`. Root cause was axios' `timeout: 10000` (`api.ts`) against the **single-request-at-a-time** dev server while the rider app polls offers every 4s and posts GPS — an abort has **no `response`**, so the catch fell through to the generic fallback even though MySQL had already committed. Fixed the same way `toggleRiderAvailability` already handles it: explicit `{ timeout: 30000 }`, a distinct no-response message ("The server took too long to respond…") instead of a false failure claim, and `fetchUser()` reconcile so the tile shows whatever the server actually stored.

**Follow-up — Rider Status readout panel.** Added a `role="status"` / `aria-live="polite"` panel between the Go Online toggle and the quick-actions grid: green panel (`bg-[#16803C]`) with white text and a pulsing white dot while online; white panel with **gray** text (`#6B7280`) and a **fading gray** dot (`#9CA3AF`, `animate-pulse`) while offline — grey replacing the initially requested green, per the follow-up instruction; `…` while the availability request is in flight. It derives purely from `riderOnline`, which `toggleRiderAvailability` only ever sets from the server-returned `rider_status`, so it can never disagree with the button above it. The action region was re-labelled `Rider quick actions` — it previously carried the now-misleading `Rider status panel` label.

### Ride-Hailing Service Gating — Transport Bookings Now Acceptable: Complete & Verified

**Reported:** a rider offering Ride Hailing (`rider_details.current_service = 'transport'`) could not accept a transportation booking.

**Root causes — two, both in `TransportationService::createRide()`:**

1. **Ride booking never persisted at all (hard failure).** The ride order item was created with `description` / `price`, but `OrderItem::$fillable` exposes `product_name` / `unit_price` and both columns are `NOT NULL`. Mass assignment silently dropped the unknown keys, so the insert threw `SQLSTATE[HY000] General error: 1364 Field 'product_name' doesn't have a default value` — every ride booking 500'd. `createRide()` also ran unguarded (no transaction), so the `orders` row committed before the failure and would have been left orphaned.
2. **`order_type` was written as `'delivery'` instead of `'transport'`.** The accept gate (`NearestRiderService::validateRiderAcceptance()`) and the re-offer path (`redispatchIfOffered()`) both derive the required service as `order_type === 'transport' ? 'transport' : 'food'`. With `'delivery'`, a non-COD ride demanded `current_service === 'food'`, so a ride-hailing rider's accept resolved to `ineligible`. The same mismatch meant `TransportController::index` / `HistoryController` (`where('order_type','transport')`) never returned rides, and `redispatchIfOffered()` re-offered declined rides to **food** riders.

Note the COD branch of the gate skips the service check entirely (it only checks `available` + active limit), so cash rides behaved differently from GCash/Maya/Card rides — the same `order_type` fix resolves that inconsistency because both branches now agree on the service.

**Fix (minimal, at the authoritative layer):**
- `createRide()` persists `order_type => 'transport'`, writes `product_name` / `unit_price`, and creates order + item + delivery inside one `DB::transaction` so a partial failure can no longer leave an orphaned order. `dispatchToNearest($delivery, 'transport')` stays outside the transaction, unchanged.
- `AutoCancelUndeliveredOrder` widened from `where('order_type','delivery')` to `whereIn('order_type', ['delivery','transport'])` — rides only inherited that protection because they were mislabeled, so the fix must not silently drop it.
- **No schema change and no data migration.**

**Verified unchanged (not weakened):** `validateRiderAcceptance()` service gate, the `dispatchToNearest()` candidate filter, the COD acceptance branch, `SmartDispatchService::scheduleDispatch()` (its `order_type !== 'delivery'` early-return now correctly skips rides, which already dispatch directly and would otherwise have been re-dispatched to **food** riders after payment), the `PaymentController` post-payment dispatch hook, `OrderRefundService` (rides carry `delivery_fee = 0`), and the kitchen/preparation gates.

**Tests** — new `tests/Feature/RideHailingAcceptanceTest.php`, **5 tests / 25 assertions** (real dispatch wave + real atomic accept transaction; only the SQLite-unsafe candidate finders overridden, `WebsocketNotifierService` mocked):
ride persists as `transport` with a valid item + delivery and reaches `notified` · **transport rider is offered AND accepts a GCash ride** · a food rider is offered nothing *and* a forged offer is refused at the accept gate · a transport rider is still refused a food delivery · the ride lists under `?tab=transport` and never `?tab=food`.

**Regression checkpoint — GREEN:**

```text
Tests:       359 total → 352 passed / 7 skipped / 0 failures
Assertions:  1,711
Duration:    244.77s
```

Δ vs the previous checkpoint (354 tests / 1,686 assertions / 0 failures / 7 skipped) = **+5 tests / +25 assertions** = exactly `RideHailingAcceptanceTest`. The 7 skips are the same known environment skips (4 GD-guarded OCR, `OfferingManagementTest` GD, `TouristApiTest` SQLite HAVING, `RepositoryTest` Haversine).

**Database verification (per §11):** `SHOW CREATE TABLE orders` run against the dev MySQL DB — `order_type varchar(255) NOT NULL DEFAULT 'pickup'`, i.e. a column comment (`delivery, pickup, dine_in`), **not** an enum/CHECK, so `'transport'` is storable without DDL. The dev DB holds **0 `TRP-%` rides**, confirmed before and after a rolled-back live probe of the pre-fix code, so there is no legacy data to backfill.

**Known deferred (out of scope):** `createRide()` hardcodes `business_id = 1` and creates ride items without `business_id`, so rides still attach to business 1's order lists/reports. Correcting ride ownership is a separate decision and is not required for service gating.


### `no_rider_available` Dispatch Recovery — Immediate Failures Now Retry: Complete & Verified

**Reported:** a tourist placed a cash order and the rider never received a ping alert.

**Root cause — two stacked problems:**

1. **Zero eligible riders at checkout.** The order was `payment_method = cash`, so the strict COD candidate query ran (`available` + service `food` + a GPS fix **≤5 min old** + **≤5 km** from pickup + active orders < 2). Against the dev riders: rider 14's last `rider_locations` row is **2026-08-26** (28 days stale, ~10.7 km from the pickup) ✗, riders 18/19 have **no location rows at all** ✗, rider 18 is on `transport` ✗ → `eligible MySQL riders {"delivery_id":6,"count":0,"ids":[]}`. With no candidates **no `booking_dispatch_logs` offer row exists**, so `/rider/dispatch/offers` returns `[]` and the socket `order_received_ping` (which only triggers that HTTP refetch) had nothing to show — the rider UI was correct: there was no offer. The same order paid with GCash would have pinged rider 14 (50 km radius, no freshness window).
2. **`no_rider_available` was a terminal dead end.** `ScheduledDispatchProcessor::dueDeliveryIds()` only selected `scheduled` / stale-`dispatching` rows; dispatch-on-ready (`BusinessOwnerOrderController`, `Order::refreshStatusFromItems`) is gated on `=== 'scheduled'`; `SmartDispatchService::dispatchNow()` would have accepted the state but is only reached from order creation and those scheduled-gated sites. Evidence: delivery 6 sat unchanged for a day (`dispatch_attempts = 0`, `dispatch_retry_at = NULL`) even though the processor docblock promised "no rider available → retry". Additionally **no scheduler process was running at all** on Windows (only `artisan serve` + the socket server), so no time-based task fired.

**Fix (minimal — reuses the canonical `ScheduledDispatchProcessor` loop, no new dispatch system, AGENTS §9):**

- `NearestRiderService` parks `dispatch_retry_at = now + retry_after_minutes` at **both** failure sites: the checkout-time no-candidate park in `dispatchToNearest()` and the wave-exhaustion park in `processTimeouts()`.
- `ScheduledDispatchProcessor::dueDeliveryIds()` also selects due `no_rider_available` rows (`dispatch_retry_at` null **or** past — null heals legacy stuck rows like delivery 6; the attempt cap bounds them so they cannot loop forever).
- `processDelivery()` accepts the parked state under the row lock, captures the **pre-claim** state, and restores `no_rider_available` after a still-failing retry so the merchant-visible state stays accurate (`scheduled` rows still return to `scheduled`); `dispatch_failed` now also clears `dispatch_retry_at`.
- Untouched by design: candidate eligibility, COD gates, offer creation, the atomic accept transaction, `SmartDispatchService` claim guards.

**Environment:** `php artisan schedule:work` started in background (Windows has no cron) so `schedule:dispatch`, `orders:auto-reject-waiting`, `orders:auto-cancel-undelivered`, `payments:reconcile-refunds`, `tracking:cleanup-locations`, `documents:check-expired` actually fire. Disclosed before starting: the first tick auto-rejects order **TT-04436** (paid GCash, `acceptance_deadline` expired ~27 h ago) — intended production behavior; the cash orders (`payment_status = pending`) are not matched by auto-reject and were untouched. **Persistence caveat (checkpoint note):** this `schedule:work` runs inside the agent session only — once the session/terminal closes, nothing runs the schedule. For retries (and every other time-based task) to keep firing, run it persistently: Windows Task Scheduler invoking `php artisan schedule:run` every minute, or a dedicated long-lived console on `php artisan schedule:work`. Recorded in `docs/current-status/known-issues.md` → Deployment / Environment Notes.

**Tests** — new `tests/Feature/DispatchNoRiderRetryTest.php`, **6 tests / 41 assertions**, exercising the REAL `SmartDispatchService` + `ScheduledDispatchProcessor` + `NearestRiderService` end-to-end (COD order so the strict gates apply; `Http::fake` keeps the socket bridge out): checkout failure parks a retry timestamp · backoff window respected · a due retry re-claims and stays `no_rider_available` on continued failure · **recovery proof: a rider who comes online later receives the real pending offer** · exhaustion → `dispatch_failed` terminal · legacy `dispatch_retry_at = NULL` row still claimed.

**Regression checkpoint — GREEN:**

```text
Tests:       365 total → 358 passed / 7 skipped / 0 failures
Assertions:  1,752
Duration:    162.50s
```

Δ vs the previous checkpoint (352 tests / 1,711 assertions / 0 failures / 7 skipped) = **+6 tests / +41 assertions** = exactly `DispatchNoRiderRetryTest`. The 7 skips are the same known environment skips (4 GD-guarded OCR, `OfferingManagementTest` GD, `TouristApiTest` SQLite HAVING, `RepositoryTest` Haversine).

**Operational note (how to see a ping):** a rider must be eligible *at dispatch time* — for cash orders a GPS fix ≤5 min old within 5 km of the restaurant pickup; GCash orders accept any location row within 50 km. Keep the rider app open (socket) with Go Online + the matching service type.

**Dev DB data cleanup (dangling offer rows).** While verifying the live retry, `booking_dispatch_logs` was found to contain **15 impossible rows** from an earlier deliveries reseed that did not clear the log: 11 rows point at delivery IDs that no longer exist, and 4 rows (ids 1, 2, 3, 26 — all `dispatched_at = 2026-08-26`) predate their reseeded delivery by weeks (delivery 6 was created 2026-09-22). Because `dispatchToNearest()` skips candidates found in `$alreadyDispatchedRiderIds` (`WHERE delivery_id = ?`), those rows **silently blocked rider 14 from deliveries 2, 4, 5 and 6** — including the very order that produced the "no ping" report. Deleted with `DELETE bdl ... WHERE d.id IS NULL OR bdl.dispatched_at < d.created_at` (19 → 4 rows; the 4 survivors are legitimate: d1, d3, and the real 2026-09-22 offers to riders 18/19 on d5). Deliveries 5 and 6 were then reset (`dispatch_attempts = 0`, `dispatch_retry_at = NULL`) to start a clean window. No production code change was made for this — the data was factually impossible, so the data layer is the correct fix layer (AGENTS §19).

**Retry bound (by design):** each delivery gets `1 + max_retries` = **5 attempts at 5-minute intervals (~25 min)** of eligibility searching, then `dispatch_failed` (terminal). If no rider is eligible within that window, place a fresh order to test — or add the manual merchant/admin **Re-dispatch** action (now formally deferred as a separate product requirement).

**Live end-to-end confirmation (post-cleanup).** With the rider page open and GPS streaming, the retry at **18:54:24** found rider 14 eligible (fresh fix, ≈4.3 km < the 5 km COD radius) and created a **real offer** — `booking_dispatch_logs` id 35, delivery 6 → rider 14. **Corrected the next day after investigation: the socket ping for that offer was never delivered** — every `POST /dispatch` was answering HTTP 500 `eligibleRiders is not defined` (defect recorded below), so the offer reached the rider UI only through the 4-second `/rider/dispatch/offers` poll — proven live by the `timeout` this same endpoint wrote at exactly 18:56:24. It went unaccepted within the 120-second window and was marked `timeout`, whereupon `processTimeouts()` exercised the second new park site and re-parked the delivery (`no_rider_available` + `dispatch_retry_at = 19:01:24`). Because `$alreadyDispatchedRiderIds` permanently skips riders already offered a given delivery (anti-ping-spam, by design), rider 14 will not be re-offered delivery 6; absent a newly eligible rider the delivery walks its bounded 5 attempts to `dispatch_failed` (~19:16) — expected bounded behavior, not a regression. The clean accept-path test from here is a **fresh order while the rider is ready**.

**Socket bridge defect found & fixed — `eligibleRiders` ReferenceError (realtime ping was 100% dead).** Chasing the unanswered question "did the rider actually see offer #35?", `laravel.log` showed every `POST /dispatch` since the rider page opened failing with HTTP 500 `{"message":"eligibleRiders is not defined"}` — including the 18:54:24 ping for offer #35 (`riderId: 14`). Root cause in `socket-server.js` → `startDispatchChallenge()`: `const eligibleRiders` was declared **inside** the `if (!targetRider)` block but referenced at function scope in the `activeTrips.set(...)` trip record → `ReferenceError` whenever execution reached that line, i.e. (a) a preferred rider was honored (block skipped entirely) or (b) the radar scan found ≥1 rider (binding was block-scoped). The `order_received_ping` emit sits *after* that line, so **no realtime ping was ever emitted in those cases**. The bug was masked historically because an *empty* radar takes the early "no eligible riders" `return` before reaching the crash — which is why the 2026-09-22 18:25 bridge call had answered 200. The file was git-clean (unchanged since the initial commit); it surfaced only now because the rider page was finally open and on the radar after the server restart (2026-09-22 22:52). **Fix (approved minimal scope, 2 statements):** hoist `let eligibleRiders = []` to function scope and *assign* (not re-declare) inside the block — re-declaring would have left the preferred path still undeclared and made the radar path store an empty fallback list. Socket server restarted with the same plain `node socket-server.js` command (`.env` self-load supplies the bridge secret). **Verification:** `npm run test:js` → **45/45**; live bridge probe replaying the exact crash payload (`preferredRiderId: 14`) → `200 {"success":true,"message":"Dispatch ping sent."}` with the server console proving the honored path, `Phase C Match`, and `emitting "order_received_ping"` to rider 14's live socket. HTTP polling worked throughout (4 s poll) and was the only channel carrying #35 — consistent with AGENTS §8.7 (socket = transport, HTTP = recovery). **Known test gap:** `startDispatchChallenge` has no unit seam (`socket-server.js` has no exports and binds its ports on import); extracting the trip-challenge decision into a pure module (the `socket-events.js` pattern) would turn this class of scope bug into a regression test — offered as follow-up.




### Dispatch Reliability P0–P3 — Radar Eligibility Consistency, Live-GPS Freshness, 60-Minute Cycle Deadline: Complete & Verified

**Spec:** master rider-dispatch implementation specification, Priorities 0–3 (B1/B2 fixes). Scope confirmed with the user: P0–P3 this round; B2 = **Option C** (live socket radar as the freshness source); ghost COD delivery #3 left unsettled for the user to settle later with the real cash — the B1 fix makes it non-blocking at limit 2.

**Verified failure recap (three stacked causes — delivery #8 / order #13, 2026-09-23 05:51:38):**
1. Rider 14 became `available` 18 s AFTER checkout → primary COD query = 0 eligible riders.
2. The radar fallback then blanket-excluded rider 14 via `getBusyRiderIds()` because unsettled COD delivery #3 still bound them — a rule the primary COD path does NOT apply (it only enforces `cod_active_order_limit = 2`). Inconsistent rules for the same rider.
3. No scheduler process was running → `dispatch_retry_at = 05:56:40` never executed. Additionally `dispatchNow()` returned silently BEFORE `dispatch_started_at` was recorded when business coordinates were null (a second, previously-undocumented dead end: `waiting_for_rider` is a status `dueDeliveryIds()` never selects).

**Fixes**

| Layer | Change |
|---|---|
| **B1** — radar loop in `NearestRiderService::dispatchToNearest()` | Blanket `getBusyRiderIds()` exclusion now applies to **non-COD only** (it mirrors the non-COD primary query's one-active-delivery rule). COD radar candidates go through the same gates as `findNearestEligibleCodRiders()`: approved → available → food service → ≤5 km on **live** coordinates → `passesCodActiveOrderLimit()`. `$isCod` hoisted out of the per-rider loop. |
| **B2 (Option C)** — GPS freshness | MySQL `rider_locations` stays the persistent source with its 5-min gate; the live radar is the freshness **source** when `updatedAt` is within the new `delivery.radar_location_max_age_seconds` (default **120 s**, mirroring `socket-validation.js` `LIMITS.radarStaleMs`). `/status` returns raw unfiltered entries, so Laravel now applies this window itself; null `updatedAt` = never stamped → treated fresh (the entry still must pass every COD gate). |
| **P3** — cycle deadline (§17/§19/§49/§54) | Derived deadline: `orders.dispatch_started_at + delivery.scheduler.dispatch_deadline_minutes` (default **60**, env `DISPATCH_DEADLINE_MINUTES`). Enforced at ONE authoritative layer — the `dispatchToNearest()` entry — so scheduler retries, decline/timeout re-offers (`redispatchIfOffered`) and dispatch-on-ready all inherit it; `ScheduledDispatchProcessor` additionally checks pre-claim (no attempt burned) and post-attempt. |
| **P3** — no silent dead ends | `dispatchNow()` records `dispatch_started_at` BEFORE any coordinate guard and no longer early-returns on null business coordinates; null pickup coordinates park via `parkForRetry()` instead of a bare `return`. |
| **P3** — observable termination | Migration `2026_09_23_000001_add_dispatch_end_fields_to_deliveries_table` adds `deliveries.dispatch_ended_at` + `deliveries.dispatch_end_reason`. Terminal reasons wired at the canonical sites: `rider_accepted` (accept transaction), `order_cancelled` (`cancelDelivery`), `no_rider_accepted` (attempt cap / deadline), `invalid_pickup_coordinates` (derived at terminal time). `failDispatch()` writes terminal state under a `rider_id IS NULL` + not-already-failed guard. |
| Retry window sizing | `delivery.scheduler.max_retries` default 4 → **11** (1 + 11 × 5 min ≈ 60 min) so the retry loop can actually span the deadline instead of dying at ~25 min. Suites that pin `max_retries = 3` are unaffected. |
| Diagnostics (§57/§58) | `[COD Dispatch] delivery=N eligible riders=N riders=[…]` on every attempt; when 0, `logCodExclusionDiagnostics()` evaluates every rider account in PHP and logs per-rider reasons (`gps_stale(60.4min)`, `wrong_service(transport)`, `too_far(…)`, `active_order_limit`, `not_available(…)`, `gps_missing`, `wrong_municipality`, `already_offered`). Radar-loop skips logged as `[COD Dispatch] radar exclusions`. Rider browser: `[Rider] order_received_ping received — fetching dispatch offers` / `[Rider] dispatch offers received N`. |

**Deliberate spec deviation (recorded):** `deliveries.dispatch_expires_at` was **not** repurposed to the 60-minute cycle. It already carries the **wave/offer deadline** — `offerExpiresAt()` bounds offers by it, `AdminMapController` uses `whereNull` as "actively dispatching", and ~10 test fixtures assert its wave semantics — and every wave overwrites it. Repurposing would break working components the same spec says to preserve. The cycle deadline is therefore **derived** from `orders.dispatch_started_at`; all §17 required fields exist (`dispatch_started_at`, `dispatch_expires_at` [wave], `dispatch_retry_at`, `dispatch_ended_at`, `dispatch_end_reason`).

**Tests** — new files, **+16 tests / +138 assertions** (isolated runs):
- `DispatchRadarEligibilityConsistencyTest` **10 / 50** (§62/§63): stale-DB + live-radar offer (the field case) · missing-DB + live-radar offer · stale radar entry not trusted · **below-limit COD rider with one unsettled delivered COD still gets the radar offer** (B1 regression — pre-fix: excluded) · at-limit excluded on radar · above-limit excluded on radar · at-limit excluded on the **primary** path too (consistency) · terminal unrelated delivery stays eligible · non-COD active delivery still excluded on radar (one-active-delivery preserved) · non-COD free rider gets a radar offer (control). The non-COD cases stub only `findNearestAvailableRiders()` — its raw `ACOS/COS/RADIANS` distance SQL is MySQL-only (SQLite cannot run it; every existing non-COD test stubs the same seam) — while the **real radar loop** runs.
- `DispatchDeadlineTest` **6 / 88** (§17/§19/§64): null-coords business parks with retry **and records the cycle anchor** (pre-fix: silent return, no anchor, stranded `waiting_for_rider`) · null-coords → terminal `invalid_pickup_coordinates` at the attempt cap · expired cycle terminated pre-claim by the scheduler with `no_rider_accepted` and **no attempt burned** · direct `dispatchToNearest()` respects the deadline (covers decline/timeout re-offers) · accept records `rider_accepted` + `ended_at` · cancel records `order_cancelled`.
- §64's "retry due + deadline active + rider appears later" remains covered by `DispatchNoRiderRetryTest::test_parked_delivery_recovers_once_a_rider_becomes_eligible` (preserved, green).

**Regression checkpoint — GREEN:**

```text
Tests:       381 total → 374 passed / 7 skipped / 0 failures
Assertions:  1,846
Duration:    144.28s
```

Δ vs the previous checkpoint (365 tests / 1,752 assertions / 0 failures / 7 skipped) = **+16 tests** = exactly the two new files. The 7 skips are the same known environment skips (4 GD-guarded OCR, `OfferingManagementTest` GD, `TouristApiTest` SQLite HAVING, `RepositoryTest` Haversine). Protected suites re-run green before the full run — `DispatchNoRiderRetryTest` + `ScheduledDispatchProcessorTest` + `DeliveryOfferConcurrencyTest` + `RiderBusyReleaseTest` + `OrderSizeDispatchEligibilityTest` + `RideHailingAcceptanceTest` + `CodFinancialSettlementTest` + `CodDeliverySettlementTest` = **56 passed / 454 assertions**: retry loop, offer concurrency/atomic accept, one-active-delivery, order-size gating, ride-hailing and both COD settlement suites untouched-green — **settlement code was not modified** (per instruction; the bug was before rider acceptance). Socket JS suite re-run clean: **46/46 passed / 0 failed** (no `socket-server.js` changes); frontend `npm run build` clean (covers the `RiderDispatchNotification.tsx` logging change).

**Database verification (per §11):** `php artisan migrate --force` → `2026_09_23_000001_add_dispatch_end_fields_to_deliveries_table … DONE` on dev MySQL (`track_tour_db`); `SHOW CREATE TABLE deliveries` shows `` `dispatch_ended_at` timestamp NULL `` after `dispatch_failed_at` and `` `dispatch_end_reason` varchar(255) NULL ``; a zero-row `UPDATE` write probe against both columns was accepted (no data mutated); `deliveries_order_id_unique` was incidentally re-verified when the first probe form hit it. Note: this migration shares the `2026_09_23_000001` numeric prefix with the auto-accept migration — harmless, rows are recorded by full filename and each ran exactly once.

**Live verification of the whole P3 chain (dev environment):**
- §58 diagnostics are live: `[COD Dispatch] exclusion diagnostics {"delivery_id":8,"exclusions":{"14":"gps_stale(60.4min)","18":"wrong_service(transport)","19":"gps_stale(1198.1min)"}}` — "0 eligible riders" now explains itself.
- The original field-failure **delivery #8** was terminated by the running scheduler at the first post-deadline tick: retry due 06:56:08 → `schedule:dispatch` 06:57:02 → `dispatch_failed`, `dispatch_ended_at=06:57:03`, `dispatch_end_reason=no_rider_accepted`, `retry_at=NULL`, attempts stayed **8** (pre-claim, no attempt burned), `offers ever created = 0`. Previously it looped invisibly forever.
- Legacy parked delivery #2 (2026-09-04) stays parked **by design**: its order is `cancelled_by_tourist` → outside `DISPATCHABLE_ORDER_STATUSES` → `dueDeliveryIds()` never selects it.
- `php artisan schedule:work` is running **in this agent session only** (repeat of the persistence caveat): for retries to keep firing after the session closes, use Windows Task Scheduler → `php artisan schedule:run` every minute (recorded in `docs/current-status/known-issues.md`).

**Operational fast-path to see a live ping (spec §56):** scheduler running → settle any delivered-unsettled COD with the real cash (`POST /rider/deliveries/{id}/settle-cod`; delivery #3 left for the user by decision) → rider `available` + rider app open (socket) + GPS fresh ≤5 min within 5 km → place a COD order → expect `eligible riders > 0` → `booking_dispatch_logs` row → `POST /dispatch` 200 → `order_received_ping` → offer card (or the 4 s poll fallback).

**Known deferred (P4–P6):** pickup geofence + explicit pickup confirmation, grouped pickup sequencing + preparation-aware/dynamic routing (preparation-time **ordering** now shipped in the Manual Purchasing Cash + Prep-Time Pickup Routing checkpoint; dynamic re-sequencing and grouped pickup **routing** remain open), and a §22 multi-rider-wave policy review (current wave = simultaneous offers to all eligible candidates within the 120 s window — unchanged this round).

**Probe scripts left in repo root (uncommitted, diagnostics only, safe to delete):** `tmp_cod_probe.php`, `tmp_cod_gate_autopsy.php`, `tmp_cod_why_zero.php`, `tmp_dispatch_end_verify.php`.

---

### Manual Purchasing Cash + Prep-Time Pickup Routing: Reconciliation In Progress

Preserves Tourism Office issuance as a manual action for each COD delivery and routes the rider's pickup leg by restaurant preparation time, with the last pickup as the drop-off origin and visible time/distance/destination.

**1. Manual purchasing cash issuance**
- `PurchasingCashService::initializeForDelivery()` creates or reuses the per-restaurant `cod_purchases` stop rows at rider acceptance; it does not issue cash.
- Tourism Office issuance remains available through the authorized `POST /admin/deliveries/{id}/issue-purchasing-cash` action, with audit logging and duplicate-issuance protection.
- The assigned rider must confirm receipt after issuance. Purchase-stop completion and COD pickup confirmation are both blocked until issuance and receipt are recorded; the `picked_up` ALL-COLLECTED gate is unchanged.

**2. Prep-time pickup ordering + drop-off origin**
- `PurchasingCashService` gains `businessPrepTimes()` (per-business **MAX of that restaurant's `order_items.preparation_time`** snapshot), `pickupStops()` (stops ordered **ascending prep** — shortest prep picked up first), and `pickupOrigin()` (**last stop / longest prep** becomes the pickup-side origin of the drop-off leg, falling back to the delivery's pickup coordinates/address).
- `RiderPurchasingController::purchases()` now returns each stop with `sequence`, `preparation_time`, `pickup_lat/lng`, `pickup_address`, plus a `pickup_origin` block and `dropoff { latitude, longitude, address }` from `deliveries.delivery_*` (business coords/address from `businesses.*`).

**3. Frontend routing by prep order**
- `useOsrmRoute` rewritten as multi-waypoint (`waypoints: [lng,lat][], enabled`) returning `{ points, distanceKm, durationMin }`, keyed by the joined coordinate string (no array-ref dep churn). OSRM base unchanged.
- `RiderMap` builds the pickup leg as **rider → every stop in prep order** and, after all pickups are confirmed, the live drop-off leg as **rider → destination**; the planned drop-off preview during the pickup stage remains **last pickup → destination** (time + distance + address). ETA labels appear on the trip-status banner; stop rows show a **sequence badge + ~X min prep**; numbered amber stop markers render in prep order; the rider sees the Tourism Office issuance/receipt state.
- `TouristTransportTracking` updated to the new hook API (`[riderPos, liveTarget]` → `liveRoute.points`); its live-rider live segment behavior is unchanged.

**4. Tests**
- `PurchasingCashFlowTest` and `CodOrderToSettlementFlowTest` now cover manual issuance, rider receipt, collection/pickup gates, and the end-to-end settlement path.
- `GroupItemRejectionRefundTest` verifies the retired item-rejection route returns 404 and that the generic status endpoint rejects `rejected` without mutating paid group items or recording refunds.

**5. Regression checkpoint — COD flow green; known rating-suite failures remain**

```text
Full Laravel suite: 561 passed / 3 failed / 2 skipped
Assertions:        3,080
Targeted COD and item-status suites: 35 passed / 597 assertions / 0 failures
Frontend UI:       128 passed / 18 files / 0 failures
Socket JS:         51 passed / 0 failures
Frontend build:    passed
```

The three full-suite failures remain in the previously documented `TouristConfirmRatingPersistenceTest` rating flow (rating requests receive 422 instead of 200, and the expected persisted delivery rating is absent); they are outside this COD merge change. The two skips were reported by PHPUnit; this run did not enumerate their names. No schema change is required — the existing `cod_purchases` and `deliveries.purchasing_cash*` schema is reused.

**Known deferred (P4–P6)** now: pickup **geofence** + explicit pickup confirmation (P4) and a **multi-rider wave** policy (P6) remain; prep-aware pickup sequencing is now partially delivered (prep-time ordering), with dynamic/grouped pickup **routing** refinements still open (P5).

---

#### 1. Authentication & Authorization
- User registration, login, email verification, password reset
- Role-based access control via `CheckRole` middleware
- Account status checks (`CheckAccountStatus` middleware — pending/rejected/suspended)
- Staff-specific middleware
- Sanctum API tokens for mobile/API auth
- Firebase UID linking for push notifications

#### 2. Role System
- 5 roles: `tourist`, `business_owner`, `rider`, `staff`, `tourism_office`, `bansud_tourism_office`
- Staff role assignments with granular permissions via `RolePermission` model
- Role-based UI routing (role selection page, dashboard redirects)

#### 3. Municipality & Barangay Management
- CRUD for municipalities (admin)
- Barangay assignment to municipalities
- Municipality admin assignment
- Coordinates (lat/lng) on municipalities for map features

#### 4. Business Registration & Management
- Multi-step business registration wizard (with session persistence)
- Business categories with dynamic fields and required documents
- Business documents upload (with DTI/SEC/Mayor's Permit tracking)
- Business media gallery (images with sort order)
- Business status lifecycle: `draft` → `pending_review` → `approved` / `rejected` / `suspended`
- Business verification workflow (submit for review)
- Business modules (features/settings per business category)
- Soft deletes and archiving

#### 5. Business Owner Dashboard & Operations
- Dashboard with KPIs (total orders, bookings, revenue, ratings)
- Offerings (products/services) CRUD with categories, featured toggle, bulk actions, analytics
- Menu management (with soft deletes)
- Orders management (status updates, rider assignment, delivery tracking)
- Bookings management (calendar view, status workflow)
- Promotions management (create/edit/toggle/destroy)
- Reports: sales, orders, bookings
- Staff management (create/edit/deactivate riders)
- Activity logs and notifications
- Chat (messaging with tourists/riders)
- Account settings and profile management
- Business switching (multi-business ownership)

#### 6. Tourist Dashboard & Experience
- Explore page (browse businesses by municipality/category with map)
- Business detail view (info, gallery, reviews, services)
- Map view with Leaflet (interactive business markers)
- Food ordering (place orders, track status, cancel, rate)
- Tour/activity booking (calendar-based availability)
- Transport booking (tricycle/tour guide with fare estimation)
- Events page
- Favorites (save businesses)
- Reviews and ratings
- Notifications
- Messages/Chat
- Order/booking history
- Profile management (with photo upload)

#### 7. Rider Module
- Dashboard with earnings and delivery stats
- Delivery management: pending (accept/reject), active (status updates), completed
- Real-time map navigation with Leaflet
- GPS location tracking (periodic updates via `RiderLocation` model)
- Service switching (food delivery vs. tour guide)
- Availability toggling
- Dispatch system (pending dispatch requests)
- Trip logging (`TripLog` model with location sequences)
- Chat with business owners and tourists
- Rider reviews

#### 8. Admin (Bansud Tourism Office) Panel
- Dashboard with platform-wide KPIs
- User management (CRUD, approve/reject/suspend/archive/restore)
- Role management
- Municipality management (CRUD + admin assignment)
- Business management (approve/reject/suspend)
- Business categories (CRUD, archive, required documents)
- Business modules (CRUD, archive, category-module assignments)
- Rider management (approve/reject/suspend/activate)
- Tourist listing
- System management: backup, config, security, audit logs, notifications
- Live operations: tours, deliveries, map, SOS
- Reports & Analytics: system, tourism, business, rider, customer

#### 9. Staff Dashboard
- Order dashboard (view and update order status)
- Booking dashboard (view and update booking status)
- Staff-specific role-based access

#### 10. Tourism Office Panel
- Dashboard
- Reports
- Business owner account approval workflow (approve/reject/suspend/archive/restore)

#### 11. Database — 80+ Migrations
- Users, profiles, KYC, roles, permissions
- Municipalities, barangays
- Businesses, categories, modules, documents, media, details, status logs
- Offerings (products/services), categories
- Orders, order items
- Bookings, booking items
- Promotions
- Deliveries, dispatch logs, rider locations, trip logs
- Reviews, rider reviews
- Favorites
- Chat rooms, participants, messages, read receipts
- Notifications, activity logs, approval requests
- Required documents
- Soft deletes on major tables
- Tracking indexes for performance

#### 12. Services
- **GpsService** — GPS coordinate handling
- **LocationPersistenceService** — rider location persistence
- **NearestRiderService** — nearest rider matching algorithm
- **PolylineEncoder** — route encoding for maps
- **TransportationService** — fare estimation and transport logic

#### 13. Frontend Components
- Shared `app-card`, `food-card`, `promotion-carousel`, `chat-widget`, `tracking-component`
- Admin layouts/components
- Tourism-specific components
- Reusable UI: modals, dropdowns, alerts, buttons, nav-links, text inputs, input labels

#### 14. Testing
- PHPUnit `TestCase` base class
- Selenium tests: business registration, staff creation, forgot password flow

#### 15. Other
- Firestore/Firebase Realtime DB rules configured
- Vite build setup with Tailwind CSS 4
- Axios for HTTP client
- Concurrent dev server (PHP artisan, queue worker, logs, Vite)
- Console command: `CleanupRiderLocations`

---

### Restaurant Order Redesign — Automatic Preparation Lifecycle: Complete & Verified (2026-09-23)

**Scope:** Restaurants no longer Accept/Reject orders. A delivery order sits in `waiting_restaurant` (*Finding Rider*) until a rider accepts; rider acceptance then auto-transitions the order to `preparing` and arms a countdown derived from owner-configured per-food `preparation_time`, auto-flipping to `ready` at 00:00. Pickup orders start preparation at placement (no rider). Orders with no rider wait indefinitely — never auto-cancelled.

**Implementation summary — backend**

- Removed the order-level accept / reject / accept-all and item-level accept / reject routes and controller methods entirely (per-dish out-of-stock reject/refund flow retired); removed all frontend callers.
- New canonical `PreparationStartService` owns `waiting_restaurant → preparing` (including payment capture moved out of the removed accept endpoints) and `preparing → ready`; row-locked and idempotent.
- Prep-start hooks: `NearestRiderService::handleRiderResponse` (before `DeliveryAssigned`), `FoodController::store`, `GroupOrderService`, `PaymentController::markPayablePaid`; `BusinessOwnerOrderController::startPreparation` delegates to the service.
- Timer math: `effective = max(1, MAX(order_items.preparation_time snapshot) − reduction)`, snapshotted to `orders.preparation_time` / `predicted_preparation_seconds` / `predicted_ready_at`; quantity never multiplies; menu edits never mutate an in-flight timer.
- Priority tips: `restaurant_settings.priority_preparation_reduction_enabled` + per-tier minutes (defaults off), configured via `GET /restaurants/{id}/preparation-settings` and `PATCH /restaurants/{id}/settings/preparation` (owner-only → 403).
- Scheduler: `orders:advance-preparation` every minute (promote eligible waiting orders + complete due timers). `AutoRejectWaitingOrder` and its schedule entry deleted (`never auto-cancel`).
- Dispatch priority: `ScheduledDispatchProcessor::dueDeliveryIds()` orders `COALESCE(orders.rider_tip,0) DESC, deliveries.scheduled_at` (no `SmartDispatchService` rewrite).
- `preparation_time` validation (nullable integer 0–240) on offering/food/menu store+update; exposed through `OfferingResource` / `OrderResource`.
- `Offering`, `OrderItem`, `Order`, `RestaurantSetting` models updated.

**Database verification (done)**

- 3 migrations created, applied to the development database, and verified with `SHOW CREATE TABLE` + a live write probe (probe deleted afterward):
  - `2026_09_23_100000_add_preparation_time_to_offerings_table`
  - `2026_09_23_100001_add_preparation_time_snapshots_to_orders_table`
  - `2026_09_23_100002_add_priority_preparation_reduction_to_restaurant_settings`

**Implementation summary — frontend**

- `STATUS_LABELS` map (`waiting_restaurant → Finding Rider`) applied in `StatusBadge`; backend vocabulary untouched.
- `BusinessOwnerOrders` rewritten: tabs (All, Pending, Preparing, Ready, Picked Up, Out For Delivery, Delivered, Completed, Cancelled), server-side status filter, Preparation countdown column, Priority column; View-only row actions.
- `BusinessOwnerOrderShow`: "Food Preparation" card (Preparation Time, live Time Remaining, Estimated Ready, Priority) + finding-rider guidance; accept/reject mutations removed.
- Shared `PreparationCountdown` component (ticks against server `predicted_ready_at`).
- `TouristFoodCart`: ₱25 / ₱50 / ₱100 tip presets with selection gate (tips feed dispatch priority).
- Preparation Time inputs added to food/menu/offering create + edit forms.

**Tests added / reconciled**

- New: `RestaurantPreparationTimerTest` (11 tests) and `PreparationStartServiceGateTest` (5 tests).
- Reconciled: `RiderAcceptanceGateTest` (accept-driven flows rebased on rider acceptance; `preparing` is now a single rider-acceptance-triggered transition), `RealtimeCompletenessTest` (business-reject realtime bridge test retired — no producer remains), `RestaurantSubOrderItemsLifecycleTest` (restaurant accepts → 404 + auto-start).
- Deleted: `GroupItemRejectionRefundTest` — the entire per-dish reject/refund flow it covered was retired by decision; its invariants (reject never causes preparing, refund integrity) are covered by the removed-endpoint 404 tests and the refund-hardening suite.

**Regression results**

```text
Laravel: 386 passed / 1,937 assertions / 0 failures / 7 skipped (393 total)
         (7 skipped = known environment skips: 5 GD, 2 SQLite-only)
Socket JS: 45/45 pass (tests/js/socket-realtime.test.js carries prior uncommitted additions)
Frontend:  npm run build clean (pre-existing chunk-size warning only)
```

The 5 `PreparationStartServiceGateTest` tests are included in the totals above (+5 tests / +41 assertions vs the 381 / 1,896 pre-gate figure): no test had previously referenced `PreparationStartService` by name, so the §4.2 gate was only reachable indirectly through HTTP — the new file pins the canonical layer every caller funnels through. Two further defects found and fixed while reconciling the retired-route tests: `ScheduledDispatchProcessor::dueDeliveryIds()` used an unqualified `updated_at` (ambiguous after the `leftJoin('orders')` → `deliveries.updated_at`), and `PaymentApiTest` expected a paid pickup order to remain `waiting_restaurant` (reconciled to `preparing` — the gate is delivery-only).

**Architectural decisions**

- Labels are display-only; no DB status renames or vocabulary changes.
- Canonical fields reused (`predicted_ready_at`, `predicted_preparation_seconds`, `preparation_started_at`, `food_ready_at`, `rider_tip`); no new timer table.
- `PreparationStartService` is the single canonical prep lifecycle owner — the minute scheduler is a backstop, not a second implementation.
- Never auto-cancel: riderless orders wait indefinitely (auto-reject removed rather than re-parameterized).

**Known deferred items**

- Admin module (AGENTS §15) and P12.5 wallet backfill remain planned and untouched by this phase.
- Ledger-delivery audit enhancement stays LOW priority (AGENTS §17).

---

### COD Ping Root Causes — GPS Heartbeat, Radar Liveness, Timed-Out Re-Offer, Socket Reconnect: Complete & Verified (2026-09-23)

**Context.** The reported symptom was "the rider never receives the COD order ping." Diagnosis established that Socket.IO **transport was never the failure point** — no offer row existed to ping, and the one offer that did exist (id 37) timed out and could not be reissued. Four independent root causes, all confirmed in code before any change.

**Root causes & fixes**

| # | Root cause | Evidence | Fix |
|---|---|---|---|
| **A** | **MySQL GPS aged out → `gps_stale`.** COD eligibility drops a rider whose latest `rider_locations.recorded_at` is older than `cod_location_max_age_minutes` (5 min). The only MySQL writer was `RiderMap`'s `watchPosition`, which runs only while `/rider/map` is mounted and never fires for a **stationary** rider; socket telemetry is explicitly *zero-DB-write* and cannot help. | `socket-server.js:250`, `RiderMap.tsx:294`, `NearestRiderService.php` (5-min gate) | **Heartbeat in `DashboardLayout`**: while `roleLabel === 'Rider'` and `riderOnline`, POST `/rider/map/location` every **60 s** (`RIDER_LOCATION_HEARTBEAT_MS`). `DashboardLayout` is mounted for every `/rider/*` route, so freshness no longer depends on the map page or on movement. |
| **B** | **Radar entries always stale.** `driver_go_online` is the only thing that stamps radar `updatedAt` for an idle rider — `rider_location_update` is ownership-gated to the *assigned* rider, so a rider with no delivery can never refresh it. `useRiderSocketReceiver` registered **once per connect**, then never again; `isRadarEntryEligible()` drops entries after `LIMITS.radarStaleMs` (120 s), and Laravel's radar fallback applies the same window → every online-but-parked rider aged out after 2 min as `radar_gps_stale`. | `useRiderSocketReceiver.ts`, `socket-validation.js:17`, `socket-server.js:264` | **Periodic re-registration**: re-emit `driver_go_online` every **60 s** (`RADAR_REFRESH_MS`) while connected + online — comfortably inside the 120 s window. |
| **C** | **`already_offered` was permanent.** `alreadyDispatchedRiderIds` matched **every** prior offer row regardless of `response`, so one TIMED-OUT offer excluded that rider from the delivery forever — and `UNIQUE(delivery_id, rider_id)` forbade a second row, leaving **no path back**. A single-candidate town dead-ended while diagnostics reported `already_offered`. | `NearestRiderService.php` (offer filter, wave loop, radar skip, diagnostics) | **Re-offer after timeout**: `response = 'timeout'` rows are re-offerable; the reopen is `BookingDispatchLog::updateOrCreate` (an UPDATE of the one row, never a second insert). Wave sequencing and the state machine are untouched: `pending`/`declined`/`accepted` still block, so live offers are left alone and a decline stays final. Reopening removes **only** the already-offered blocker — all other COD gates still apply. Diagnostics no longer labels a re-offerable rider `already_offered`. |
| **D** | **Socket gave up after 3 attempts.** `reconnectionAttempts: 3` × 2 s exhausted in ~6 s, after which the socket stayed dark until a full page reload — the rider silently vanished from the radar (the observed connect/disconnect cycle). | `useRiderSocketReceiver.ts:86-88` | `reconnectionAttempts: Infinity` + `reconnectionDelayMax: 30000` (backoff). |

**Finding recorded (no change):** `useRiderSocketDispatch.ts` — source of the often-cited 180 s idle telemetry interval, which itself exceeds the 120 s radar window — is **never imported anywhere**. It is dead code; fix B was therefore applied to the live hook (`useRiderSocketReceiver`) instead.

**Tests** — new file, **+5 tests / +31 assertions**:
- `DispatchTimedOutReofferTest` **5 / 31** — timed-out offer reopened for the same rider (row reverted to `pending`, `dispatched_at` re-armed, `dispatch_expires_at` restored) · reopen **reuses the single row** (UNIQUE backstop verified by asserting the same `id`) · `declined` never re-offered · an in-flight `pending` offer is never duplicated nor re-armed · reopening does **not** bypass the other COD gates (rider taken offline → no offer, row stays `timeout`).

**Reconciled test (AGENTS §12 — drift documented):** `DeliveryOfferConcurrencyTest::test_accept_after_offer_expiry_times_out_and_reoffers` asserted that a timed-out rider stays excluded forever. That was the implementation artifact behind the dead end, not a documented rule — `docs/business-rules/rider-dispatch.md` governs **wave sequencing** ("re-offered to the next candidate only once the wave is exhausted; live offers are left alone"), which is preserved. Assertion updated to `pending`, with the reasoning written inline; every other assertion in that test is unchanged (accept still 409-times-out, no rider assigned, fresh rider B still receives the offer).

**Business rule documented:** `docs/business-rules/rider-dispatch.md` now states the timeout-re-offer rule explicitly, including that it stays bounded by the 60-minute dispatch deadline and `1 + max_retries`.

**Regression checkpoint — GREEN:**

```text
Laravel:  391 passed / 1,968 assertions / 0 failures / 7 skipped (398 total)
Socket JS: 45/45 passed / 0 failed
Frontend:  npm run build clean (pre-existing chunk-size warning only)
Lint:      oxlint on both touched frontend files → 0 errors
           (2 pre-existing `set-state-in-effect` warnings in an unrelated menu effect)
```

Δ vs the previous checkpoint (386 passed / 1,937 assertions) = **+5 tests / +31 assertions** = exactly `DispatchTimedOutReofferTest`.

**Architectural decisions**

- Fixes target the **eligibility/liveness** layer only. The spec's separate **PING-honesty** workstream (G1–G6: honest notification state, honest bridge response, ping persistence, retries, Level-3 client ack) is **untouched** and still awaits its checkpoint (`docs/architecture/dispatch-ping-reliability-spec.md`).
- No change to atomic acceptance, delivery ownership, the offer state machine, cancellation, the ALL-COLLECTED gate, COD settlement, `SmartDispatchService`, or Socket.IO infrastructure (spec §9 / AGENTS §9).
- The re-offer is bounded by existing P0–P3 machinery (60-min cycle deadline, `1 + max_retries`, `dispatch_end_reason`) rather than by any new limit.
- The original failure diagnosis stands: **eligibility + offer lifecycle, not the socket transport.** Preserve it for future "rider never got a ping" reports — a transport-level investigation would have missed all four causes.

**Known deferred**

- `dispatch-ping-reliability-spec.md` G1/G3 and its P1–P12 test matrix — awaiting checkpoint agreement.
- `known-issues.md` MED item 4 — offer timeout remains **poll-driven** (`processTimeouts()` has no scheduled runner). Note the interaction: with fix C a timed-out offer now reopens on the next cycle, but the *transition* to `timeout` still waits for a rider poll.
- `useRiderSocketDispatch.ts` left in place as dead code (deletion is a separate cleanup decision).

---

### Rider Availability Toggle — False Failure Was Dev-Server Saturation, Not the API: Complete & Verified (2026-09-23)

**Reported:** every tap on the rider **Go Online / Go Offline** button showed `Unable to change availability right now.` Browser on `http://localhost:3000`, failing **every single tap**.

**Ruled out first (measured, not guessed):**

| Probe | Result |
|---|---|
| `POST /rider/availability/toggle` → direct `:8000` | **200** in 4,014 ms |
| same request → Vite proxy `:3000` | **200** in 2,631 ms |
| Any controller path returning no `message` | none — 409 and 200 both carry one |
| Laravel log entry for the failure | none (only my own failed tinker command) |
| ngrok URL | dead — 404 for `/`, `/login` and `/api/*`, no process, no `:4040` listener |

The endpoint was **healthy on every hop**. The message is `err.response?.data?.message || 'Unable to change availability right now.'`, so it can *only* appear when there is **no response at all** (timeout/abort) or a **non-JSON error body** (`.message` undefined).

**Root cause — single-threaded `php -S` saturation:**

```text
php -S capacity     0.87 req/s   (1,148 ms/request, serialized)
rider-app demand    ~0.9–1.0 req/s
    offers poll 4s → 0.25/s · GPS post 3s → 0.33/s · map queries 10s → 0.3/s · misc
        ↓  demand > capacity
queue grows without bound
        ↓
30 queued requests = 34,451 ms  >  axios timeout 30,000 ms
        ↓
err.response === undefined  →  catch-all message
```

Two factors made it **every** tap rather than intermittent: an axios timeout aborts only the *client* while the server keeps processing the abandoned request, so each failed tap **added** load instead of releasing it; and React Query retries compounded it.

**`PHP_CLI_SERVER_WORKERS` does not work on Windows** — this was the fix originally chosen, and it is a no-op. PHP *receives* the variable (verified `getenv()` returns `4`) but the built-in server never forks (worker forking needs `fork()`): a 12-way burst measured **12,585 ms with it set vs 12,589 ms without**, 1 PID either way. Verified before applying rather than shipped as a silent non-fix.

**Fix — proxy the frontend to XAMPP Apache** (`mpm_winnt`, `ThreadsPerChild 150`), which was already running and already had `php_module` loaded via `conf/extra/httpd-xampp.conf`. Only the Vite proxy target changed; **no Apache config, no frontend URL, no backend code change.**

| Scenario (12 / 30 concurrent through `:3000`) | Before `php -S` | After Apache |
|---|---|---|
| 12-way burst | 13,894 ms | **7,396 ms** |
| 30-way burst (the timeout trigger) | **34,451 ms** → tail > 30 s | **11,614 ms**, 30/30 ok |
| 30-way with an explicit 30 s client timeout | guaranteed timeouts | **16,832 ms, 0 timeouts** |
| Steady-state throughput | 0.87 req/s (**<** demand) | **1.59 req/s** (**>** demand) |

Synthetic 12 × 1 s probe: `php -S` 12,585 ms/1 PID vs Apache **2,639 ms** (`apache2handler`) ≈ 4.8× capacity. The toggle itself now returns `200 available` → `200 offline` through the real browser path in 7,619 ms / 1,316 ms.

**Costly diagnosis gotcha — `frontend/vite.config.js` was the config Vite loads.** Both `vite.config.js` and `vite.config.ts` existed; Vite resolves `.js` first, so a corrected `.ts` was **silently ignored** while `.js` kept proxying to `:8000`. Confirmed by stopping `php -S` and watching the proxy return `502`. **Resolved 2026-09-23:** `.js` had drifted back to `:8000` a second time (re-introducing the `php -S` path that caused the original false toggle failures), so **`vite.config.js` was deleted** — `vite.config.ts` is now the sole config. Deleting the loaded config made Vite 8.1.5 re-resolve **in-process** (same PID, proxy target flipped `php -S` → Apache) with no manual restart; restart Vite if a config edit ever appears to have no effect.

**Demand side surveyed, deliberately left alone:** global React Query is already `retry: 1` / `staleTime: 5 min`, and the rider queries use `retry: false` — there is no retry-storm amplifier. Remaining demand (offers 4 s, GPS 3 s) is spec-mandated dispatch/tracking behaviour, and capacity now exceeds it, so no polling was changed.

**Topology change:** `php artisan serve :8000` stopped and is now **redundant**; the browser → Vite `:3000` → Apache `:80` → `public/`. Apache must be running or API calls return `502`. Revert path: restore `target: 'http://localhost:8000'` in **`vite.config.ts`** (the only config since `vite.config.js` was deleted), restart Vite, restart `php artisan serve` — use only if Apache is unavailable.

**Regression checkpoint — GREEN:**

```text
Laravel:   394 passed / 2,131 assertions / 0 failures / 7 skipped (401 total)
Socket JS: not re-run (no socket changes; 45/45 last known)
Frontend:  npm run build clean (pre-existing chunk-size warning only)
Lint:      oxlint on DashboardLayout.tsx → 0 warnings, 0 errors
```

Δ vs the previous checkpoint (391 passed / 1,968 assertions) = **+3 tests / +163 assertions**, from your `d66992d` commit, not from this change. The 7 skips are the documented environment skips (4 GD OCR, 1 GD offering, SQLite HAVING, SQLite Haversine).

**Architectural decisions**

- Only the **dev-server capacity** layer changed. No change to `toggleAvailability`, the optimistic UI, the offer state machine, dispatch, or Socket.IO.
- The earlier "optimistic UI only, no `PHP_CLI_SERVER_WORKERS`" constraint was honoured for the *slowness* complaint; lifting it was necessary only because this was proven to be a **functional** failure, and the measurement showed that exact knob cannot work on Windows regardless.
- `DashboardLayout` error handling was made self-diagnosing (timeout vs unreachable vs non-JSON `N`) so this failure class is reportable next time instead of collapsing into one string.

**Known deferred**

- ~~Duplicate `frontend/vite.config.ts` — inert but misleading; deletion is a cleanup decision.~~ **Closed 2026-09-23:** the duplicate that actually caused trouble was **`vite.config.js`** (it resolves first and had drifted back to `:8000`), so **`.js` was deleted** and `vite.config.ts` is the sole config.
- `php artisan serve :8000` left stopped; restart it only if reverting the proxy.
- Apache is now a **hard dependency** of the dev frontend (no independent fallback if XAMPP is closed).

---

### Rider "Go Online" — Page-Remount "Refresh" + Stale Proxy Regression: Complete (2026-09-23)

**Reported:** tapping **Go Online / Go Offline** made the page look like it had refreshed (content area blanked, map redrew) and the button sat in a slow "loading" state before flipping.

**Three separate causes:**

1. **Unconditional navigate + keyed outlet = full page remount.** `DashboardLayout.toggleRiderAvailability()` always called `navigate('/rider/map')` — even when already standing on it — and the content outlet is keyed by path: `<Suspense fallback={<div />}><Outlet key={location.pathname + location.search} /></Suspense>`. Any path change unmounts the outgoing page and the **empty fallback renders a blank content area** while the lazy `RiderMap` chunk suspends, which reads exactly as "the page refreshed".
   *Fix:* navigate only when `location.pathname !== '/rider/map'` (both the optimistic and the busy/409 path), and replaced the empty `<div />` fallback with a labelled skeleton (`role="status"`, heading block + `h-[55vh]` panel). A genuine navigation still remounts (intended — that is a page change) but now shows a skeleton instead of white.
2. **`frontend/vite.config.js` had drifted back to `target: http://localhost:8000`.** `.js` resolves before `.ts`, so the whole API was again going through the single-threaded `php -S` — the exact regression that caused the original false "Unable to change availability right now." failures. **Deleted `frontend/vite.config.js`**; `vite.config.ts` (Apache) is now the only config. Removing the loaded file made Vite 8.1.5 re-resolve **in-process** (same PID 1304) and the proxy target flipped `php -S` → Apache with no manual restart, so the open dev session survived. `php -S :8000` now refuses connections (`code=000`) and is dead, as documented above.
3. **Dominant remaining slowness = Laravel boot, not the transport.** OPcache is commented out in `C:\xampp\php\php.ini` (`;zend_extension=opcache`, `;opcache.enable=1`) and no `config`/`route` cache exists (`bootstrap/cache/` holds only `packages.php` + `services.php`). **Not applied — needs explicit approval** (system-level php.ini edit + Apache restart, and `config:cache` changes the config-edit workflow). Recorded in `docs/current-status/known-issues.md` as OPEN.

**Measurements (2026-09-23):**

| Probe | stale `.js` → `php -S` | after deletion → Apache |
|---|---|---|
| 12-way burst through Vite proxy | 5,471 ms | 5,552 ms |
| single `/api/user` via proxy | — | 896 / 1,111 / 932 ms |
| single `/api/user` direct Apache | — | 974 / 803 / 787 ms |
| bare Laravel 404, direct Apache | — | 1,769 / 1,673 / 5,046 / 5,277 / 1,990 ms |

The burst is unchanged by the swap **because Laravel boot (point 3) is now the bottleneck** — the swap still matters because it removes the dead `php -S` path and its unbounded queue.

**Toggle verified through the real proxy path:** `POST /api/rider/availability/toggle` → `2,728 ms "You are now offline."` → `987 ms "You are now online."`, and `rider_details.rider_status` was restored to `available` in MySQL afterwards (demo state untouched).

**Verification:** `npm run build` clean (pre-existing chunk-size warning only); `tsc --noEmit` and `oxlint` → 0 findings on `DashboardLayout.tsx`. No PHP source changed, but the full suite was run anyway for the regression rule:

```text
Laravel: 394 passed / 2,131 assertions / 0 failures / 7 skipped (401 total)
          7 skipped = known environment skips (5 GD, 2 SQLite-only)
```

**Known limitation:** no desktop browser was connected to the session, so the *button-tap* reload could not be observed live — cause 1 explains the blank/remount and cause 2 explains a real document reload whenever either `vite.config.*` was saved (Vite restarts → `location.reload()` on every open tab). Confirm by tapping Go Offline → Go Online and checking DevTools → Network for a `document` request.

### Business Settings — Payment Methods (Cash / Online): Complete (2026-09-24)

The Business Settings **Payments** tab (previously "This section is coming soon.") is now a working payment-preference surface, and orders record **cash vs online** payment exactly as configured.

The `businesses.payment_methods` JSON column existed end-to-end (DB → model cast → `BusinessResource`) but was inert: never editable by the owner, never enforced at checkout, and never rendered. This phase activates the canonical column instead of adding a new settings table.

- **Backend — persistence:** new `PUT /api/business-owner/businesses/{business}/payment-methods` → `BusinessOwnerBusinessManageController::updatePaymentMethods`. Validates `payment_methods` as a non-empty array of `in:cash,gcash,card`, normalizes to lowercase + de-dupes, persists, and returns `BusinessResource` (which already includes `payment_methods`). Mirrors the existing dedicated `/hours`, `/profile`, `/logo` settings endpoints, so payment changes do **not** trigger the re-approval reset that the general `update()` flow applies.
- **Backend — model helper:** `Business::acceptsPaymentMethod(string $method)` next to `isAcceptingOrders()`. **Null/empty `payment_methods` = accepts all methods** (backward-compatible default: existing businesses are unaffected until the owner explicitly restricts).
- **Backend — checkout enforcement** (authoritative layer, both order paths):
  - `FoodController::orderFlat` rejects 422 when the single restaurant does not accept the chosen method.
  - `GroupOrderService::createGroup` rejects 422 for a group checkout when **any** participating restaurant does not accept the chosen method — per-restaurant acceptance is checked, consistent with §4 group checkout rules.
  - Order recording itself already existed (`orders.payment_method` / `group_checkouts.payment_method` = `cash`/`gcash`/`card`) and is unchanged.
- **Backend — latent-bug fix:** `FoodController::orderFlat` used `$validated['business_id']` unconditionally, throwing 500 when no `business_id` was supplied; now `($validated['business_id'] ?? null)` so the offering-owned fallback path works.
- **Frontend:** rewritten `PaymentSettingsSection` split into two sidebar destinations. The Accepted Payment Methods surface (toggle cards for Cash on Delivery / GCash (Online) / Card (Online), at-least-one validation, Save via the dedicated endpoint with success/error Alert feedback, read-only method explanations) now lives on its own **Settings → Payment Methods** sidebar button (`/business-owner/settings?tab=payment-methods`, new `PaymentMethodsSection`). The Payment Tracking table moved to **Finance → Payment Tracking** (`/business-owner/settings?tab=payments`). Dead `PAYMENT_OPTIONS` constant removed; all other settings tabs untouched.
- **Tests:** new `tests/Feature/BusinessPaymentMethodPreferenceTest.php` — **11 tests / 30 assertions**: owner saves + reads back; restrict-to-online; empty/invalid values rejected and not persisted; other-owner 403; tourist RBAC 403; unset = accept-all; single order rejected when method disallowed (and no order row written); single order accepted once enabled (records `payment_method`); group order rejected when one restaurant disallows (no order row); group order accepted when all accept; order records `gcash` vs `cash`.

Architectural decisions:

- **No new table/DDL** — the dormant `businesses.payment_methods` column is the single source of truth, matching AGENTS §19 ("reuse canonical implementation").
- **Default stays permissive** — null list = accept everything, so the enforcement cannot strand an existing business that never configured payment methods.
- **COD / dispatch untouched** — no change to `NearestRiderService`, credit-free COD eligibility, dispatch, or settlement; the business preference only gates which payment methods may be *chosen at checkout*.

Verification:

```text
Targeted: 11 passed / 30 assertions (BusinessPaymentMethodPreferenceTest)
Laravel full suite: 406 passed / 2,163 assertions / 0 failures / 10 skipped
                     skipped = known environment skips (5 GD, 3 SQLite-only, 2 historical)
Frontend: npm run build clean (pre-existing chunk-size warning only)
Lint:     oxlint — no new findings; only the pre-existing unrelated errors/warnings remain
```

### Business Settings — Payment Tracking (Cash / Online): Complete (2026-09-24)

The Payments tab is now a **payment tracking** surface as well as a preference surface. Every order placed with the selected business is listed as a payment record (cash vs online), with the amount received and — once the order settles — the restaurant's own settlement share, recorded in Business Settings under the Payments tab → Payment Tracking.

- **Backend — read-only ledger:** new `GET /api/business-owner/businesses/{business}/payments` → `BusinessOwnerPaymentController::index`. Ownership RBAC on the target business, paginated (max 100/page), optional filters `payment_method` (`cash`/`online`), `order_status`, `search` (order number).
  - Records scope = `orders.business_id = business` **or** any `order_items.business_id = business`, so a restaurant sees its own rows inside a group checkout while never seeing a sibling restaurant's rows (AGENTS §4.4 ownership).
  - Each record carries: order number, group reference, customer, `placed_at`, `payment_method`/`payment_label` (Cash/Online), `payment_status`, `order_status`, `total`, `paid_amount`, and the per-business settlement snapshot (`settlement_number`, `settlement_amount`, `settlement_status`, `settled_at`) pulled from `order_settlements` keyed by `(order_id, business_id)` — the multi-business unique pair.
  - `meta.summary` = all-time aggregates over the same scope: `orders_count`, `total_received`, `cash_count`/`cash_total`, `online_count`/`online_total`, `paid_count`, `settled_amount` (sum of the business's own `order_settlements.restaurant_amount`). Read-only — no mutation of payment or money state.
- **Frontend:** the Payments settings tab now hosts only the live **Payment Tracking** card (sidebar: Finance → Payment Tracking): 4 summary tiles (Total Received, Cash on Delivery, Online Payments, Settled Earnings), a Cash/Online filter select, a record table (order, date, customer, method badge, status, amount, settlement share), and proper loading/empty states. Fetches via `['bo-payments', businessId, filter]` query key. The Accepted Payment Methods toggles moved to Settings → Payment Methods (`tab=payment-methods`). The settings page header title is now dynamic per active tab (Payment Tracking / Payment Methods / Operating Hours, etc.) with the shared subtitle "Configure your business preferences".
- **View action (transaction detail):** each payment-record row has a **View** button opening a read-only transaction modal. The modal fetches `GET /api/business-owner/businesses/{business}/payments/{order}` → `BusinessOwnerPaymentController::show` and renders: order/customer card (placed, type, speed, group ref, contact), the items belonging **only to this business** (filtered by `order_items.business_id` so group-checkout rows never leak a sibling restaurant's items), an amount breakdown (subtotal, delivery fee, rider tip, system fee, discount, total, paid amount, refunded), the delivery card (status, dispatch status, rider, address, delivered at) when present, and the settlement card (number, base, restaurant share, platform share, status, settled at) or a "not settled" note.
- **Tests:** new `tests/Feature/BusinessOwnerPaymentTrackingTest.php` — **12 tests / 59 assertions** (8 list + 4 detail): records + summary math; cash/online filter isolation; settlement amount/status surface; group-checkout records scoped per owning business (with per-business settlement share); other-owner 403; tourist 403; unauthenticated 401; cross-business order isolation; full transaction detail; detail includes settlement; group detail exposes only own business items; non-owner 403 + unowned-order 404.

Architectural decisions:

- **Reuse existing ledgers** — the endpoint is a pure read over `orders` + `order_settlements`; no new tables, no new settlement logic, COD settlement/rider earnings untouched (AGENTS §19).
- **$$ per-business amounts** — settlement figures always use the `(order_id, business_id)` row so group-checkout restaurants see only their own 80% share.
- **No wallet/payout mutation** — this surface is monitoring only; money state changes remain in the canonical settlement/payout services.

Verification:

```text
Targeted: 12 passed / 59 assertions (BusinessOwnerPaymentTrackingTest — 8 list + 4 detail)
Laravel full suite: 440 passed / 2,336 assertions / 0 failures / 7 skipped
                     7 skipped = known environment skips (5 GD, 2 SQLite-only)
Frontend: npm run build clean (pre-existing chunk-size warning only)
Lint:     oxlint — 0 new findings (5 pre-existing unrelated warnings remain)
```

### Tourist Ride-Hailing — Phase 1 (Broken Integration Fix): Complete & Verified (2026-09-24)

Phase 1 of the approved ride-hailing plan (`docs/ride-hailing-plan.md`). The `tourist/transport/*` frontend↔backend contract had drifted: booking produced 404/500 (dead route names, `/tourist/transport/request` vs canonical `/book`), `tripStatus` returned a bare `Order`, and the tracking page consumed a camelCase shape that never existed anywhere in the backend. Scope was MVP (§46) + bug fixes only, per the plan; the canonical `tourist/transport/*` routes were kept (no `/api/rides` aliases), and all four vehicle types remain (motorcycle/tricycle/car/van).

**Backend fixes**

- `TransportationService::createRide()` — **server-authoritative fare** (closes the last open R1 blocker): the fare, distance and duration are re-derived from the canonical coordinates + vehicle type via `estimateFare()` inside `createRide()`, ignoring any client-supplied values. This guards every caller of the service, not just the HTTP `book()` route; an invalid vehicle type now throws instead of producing a ride. `BookTransportRequest` demoted `fare`/`distance_km`/`duration_min` to optional (advisory); `book()` returns the authoritative `fare` in the 201 payload.
- `TransportationService::getRideStatus()` — ride status now derives from the **delivery lifecycle first**; order-level `cancelled`/`completed` remain terminal overrides. Without this, every transport ride read as `searching` forever because `orders.status` stays `pending` for transport until completion. Status map extended: `arrived_pickup → driver_arrived`, `cancelled`, and delivery keys (`assigned/en_route_pickup → arriving`, `picked_up/in_transit/en_route_destination → in_progress`, `arrived_destination/completed → completed`). Eager-loaded `delivery.rider.riderDetail` so the payload's rider block reads fresh data.
- `Tourist/TransportController`:
  - `index()` JSON-only — removed dead `route('tourist.map')` branch (the 500 source).
  - `book()` JSON-only; `redirect` is now a plain string `/tourist/transport/tracking/{id}` (replacing the `RouteNotFoundException` 500); message `"Ride requested! Looking for a nearby rider."`; response includes the authoritative `fare`.
  - `tripStatus()` filters `order_type = 'transport'` and returns the **rich ride-status contract** (id, order_number, status, ride_pin, pickup/destination addresses + lat/lng, vehicle_type/color, passenger_count, payment_method, fare, distance_km, duration_min, eta_minutes, booking_notes, `rider {id, name, rating, contact_number, photo, vehicle_type, vehicle_make, vehicle_model, plate_number} | null`, is_rated, rating, review, created_at/started_at/completed_at/cancelled_at, cancellation_reason, cancellation_fee). Rider fields read from the canonical sources (`UserProfile.mobile_number`, `UserProfile.avatar`, `RiderDetail.vehicle_*` — the old `tracking()` was stale dead code that read non-existent `User` columns).
  - `cancelTrip()` lifecycle guard: allowed only in `searching|arriving|driver_arrived`, else 422; delegates to `cancelRide()` and returns `{status: 'cancelled', cancellation_fee: 0}`.

**Frontend fixes**

- `BookRideSheet.tsx` — posts `/tourist/transport/book` with the canonical payload (`pickup_lat/lng`, `destination_lat/lng`, `destination_address`, `vehicle_type`, `passenger_count`, `fare`, `distance_km`, `duration_min`, `payment_method`, `booking_notes`), parses the estimate `fares[vehicle].fare_text`, navigates to the returned `data.redirect`.
- `TouristTransport.tsx` — rewritten as the booking hub consuming the paginated `GET /tourist/transport` response.
- `TouristTransportTracking.tsx` — aligned to the rich snake_case `tripStatus` contract: `pickup_latitude/longitude` markers, `rider.photo/name/vehicle_type/plate_number/contact_number`, `is_rated`, `started_at/completed_at/cancellation_reason`, `fare/distance_km/duration_min/eta_minutes`, new statuses `searching` + `driver_arrived`, cancellation gated on `searching|arriving|driver_arrived`, clamp progress at 0 for `searching`, ride-PIN verify callout when the driver arrives.

**Tests — `tests/Feature/TouristTransportContractTest.php` (12 tests / 46 assertions)**

JSON `book` → 201 + string redirect + creates transport order/delivery; `book` recomputes the authoritative fare and ignores a client's bogus lower value (and still 201 when the client omits fare fields entirely); `estimate` 200 on canonical field names and 422 on legacy `dest_lat`; `tripStatus` rich payload for owner (incl. `arriving` right after rider accept — regression for the delivery-first precedence fix, and `driver_arrived` on `arrived_pickup` with a ride PIN); `tripStatus` 404 for a non-owner; `cancelTrip` success pre-start (order **and** delivery cancelled, dispatch released, `cancellation_fee: 0`); 422 once the trip starts (`picked_up`) and for a completed trip; ownership 404 enforced. Uses the same mocked-finder harness as `RideHailingAcceptanceTest` so the real dispatch/accept code runs unmocked. `RideHailingAcceptanceTest` re-run green (5/25) — its hard-coded client-fare assertion (150) was reconciled to assert the server-authoritative fare instead (AGENTS §12).

**Regression checkpoint — GREEN:**

```text
Targeted: TouristTransportContractTest 12 passed / 46 assertions
          RideHailingAcceptanceTest    5  passed / 25 assertions
Laravel full suite: 443 passed / 2,350 assertions / 0 failures / 7 skipped
                    7 skipped = known environment skips (5 GD, 2 SQLite-only)
Socket JS: 45/45 passed (tests/js/**; unchanged — no socket files touched)
Frontend:  npm run build clean (pre-existing chunk-size warning only)
```

Δ vs the prior Phase 1 checkpoint (440 passed / 2,336 assertions): this session closes the client-fare gap with +2 contract tests (+2 tests / +10 assertions) and reconciles the old fare assertion in `RideHailingAcceptanceTest`; the `RideHailingAcceptanceTest:314` change adds +4 assertions (order total + commission via `expectedMotorcycleFare()`).

**Architectural decisions**

- Phase 1 is deliberately **integration-only**: dispatch, `NearestRiderService`, COD eligibility/settlement, refunds, payments, and the Socket.IO infra are untouched (acceptance suite proves the backbone).
- No status vocabulary changes — ride statuses map behind the API; `orders.status` continues to use the existing vocabulary with the terminal-override precedence documented in `getRideStatus()`.
- The legacy `tracking()` / `cancel()` / `rate()` controller methods remain as inert dead code (they are not routed anywhere); removing them is a cleanup decision for a later phase, not part of Phase 1.

**Known deferred**

- Phases 3–6 of `docs/ride-hailing-plan.md` (route preview, fare breakdown, live tracking, notifications) not started — awaiting explicit approval per the plan's checkpoint policy.
- The `rateTrip` / `GET transport` filters and mobile edge cases remain unexercised by contract tests (Phase 4/5 scope).

### Tourist Ride-Hailing — Phase 2 (Pickup & Destination Selection): Complete & Verified (2026-09-24)

Phase 2 of the approved ride-hailing plan (`docs/ride-hailing-plan.md`). Adds real destination/pickup selection from the local registry — no external geocoder — and a multi-step booking sheet. Phase 1 contract (`TouristTransportContractTest` 12/46, `RideHailingAcceptanceTest` 5/25) untouched and re-run green.

**Backend**

- `TransportationService::searchLocations(string $q)` → local registry search: active `TouristDestination` (type `attraction`), approved restaurant/accommodation `Business` **with coordinates only** (`restaurant`/`stay` via `isRestaurant()`/`isAccommodation()`), `Municipality`, and `Barangay` (barangay matches its own name **or its parent municipality name** — a tourist searching "Bansud" finds "Poblacion"). Relevance sort: name starts-with first, then name-contains, then address; `limit(20)`. Only records with usable lat/lng.
- `TransportationService::reverseGeocodeLocation(float $lat, float $lng, float $radiusKm = 2.0)` → nearest registered place within 2 km (PHP-side haversine `calculateDistance`), else fallback `{id: null, type: 'custom', name: 'Picked location', address: ''}`.
- `Tourist/TransportLocationController` (thin) + two routes in the tourist group: `GET /tourist/transport/locations/search?q=` and `GET /tourist/transport/locations/reverse-geocode?lat&lng` (invalid coords → 422 via `validate()`). All 8 transport routes verified by `php artisan route:list --path=tourist/transport`.

**Frontend**

- `BookRideSheet.tsx` rewritten as a 3-step modal: **Destination → Pickup → Trip summary**. Live search via `/locations/search`; Leaflet `PinMap` (react-leaflet v5, `useMapEvents` click-to-pin, recentered view) with reverse-geocoded label; "Use current location" (geolocation + reverse label); manual address entry (map pin still needed for fare); recent destinations persisted to `localStorage tracktour_recent_locations` (max 4, deduped). Props contract preserved (`isOpen/onClose/destination/destinationCoords`) + new optional `initialQuery`. Book payload unchanged (canonical `/book`), estimate auto-fires when both ends have coordinates.
- `TouristTransport.tsx` CTA now opens the sheet with `initialQuery` (no more navigate-to-explore).

**Tests — `tests/Feature/TouristTransportLocationContractTest.php` (9 tests / 33 assertions)**

Attraction search returns active destinations; approved restaurant search excludes unapproved diners; approved accommodation maps to `stay`; municipality + barangay results with coords (incl. the parent-municipality barangay match); empty `q` → `[]`; auth 401 required; reverse-geocode resolves the nearest registered place (exact-coords destination) and distance-sorted; far point → `Picked location` fallback; invalid lat/lng → 422. Note: the test file uses an **instance** `User $owner` (created per `setUp`) — a `static` finder would survive `RefreshDatabase` rollbacks across methods and trip the `businesses.owner_id` FK (hit live, fixed).

**Regression checkpoint — GREEN:**

```text
Targeted: TouristTransportLocationContractTest 9 passed / 33 assertions
          TouristTransportContractTest    12 passed / 46 assertions
          RideHailingAcceptanceTest       5  passed / 25 assertions
Laravel full suite: 452 passed / 2,383 assertions / 0 failures / 7 skipped
                    7 skipped = known environment skips (5 GD, 2 SQLite-only)
Socket JS: 45/45 passed (tests/js/**; unchanged — no socket files touched)
Frontend:  npm run build clean (pre-existing chunk-size warning only)
```

**Architectural decisions**

- Location search is registry-only (no external geocoder), matching the plan; `Municipality` provides its own centroid, `Barangay` borrows its municipality centroid (barangays carry no coords).
- Reverse-geocode is a **PHP-side** haversine scan (no raw SQL distance) so the service stays portable over SQLite test runs; 2 km matches the plan radius.
- Dispatch, COD, payments, and Socket.IO infrastructure untouched.

**Known deferred**

- Phase 3+ of `docs/ride-hailing-plan.md` not started — awaiting explicit approval.
- Visual map tiles depend on OSM (no API key); pin UX uses `Picked location` fallback when off-registry.
- `service_fee` ship flag: with `config/delivery.php` default 0 the breakdown renders the base + distance lines only; flipping `DELIVERY_SERVICE_FEE` on is intended for a later phase once billing rails are ready.

### Tourist Ride-Hailing — Phase 3 (Route Preview, Fare Breakdown, Confirmation): Complete & Verified (2026-09-24)

Phase 3 of the approved ride-hailing plan (`docs/ride-hailing-plan.md`). Fare model unchanged (`base_fare + per_km × distance`); adds explicit estimate line items, a config-driven `service_fee` (default 0, not billed in MVP), and an OSRM route-preview polyline with a straight-line fallback. Phase 1/2 contracts untouched and re-run green.

**Backend**

- `estimateFare()` — each vehicle fare block now carries explicit line items `{base_fare, per_km, distance_km, duration_min, distance_fare, fare, total_fare, service_fee, fare_text}`. `total_fare === fare` (bookable amount = base + distance). Top-level `service_fee` added (new `config/delivery.php 'service_fee'`, `DELIVERY_SERVICE_FEE` env, default 0); **not added to `orders.total`** in MVP (createRide unchanged).
- `DeliveryFeeService::routePolyline()` — OSRM full-geometry client via the existing `config('delivery.routing_url')` (`overview=full&geometries=geojson`), decodes coordinates to `[[lat, lng], ...]`, same success/catch pattern as `calculateRouteDistance()`.
- `TransportationService::getRoute()` — returns OSRM polyline + distance + duration (`source: 'osrm'`) when the router responds; otherwise `source: 'straight_line'` (2-point) so the frontend always renders. `TransportationService` now constructor-injects `DeliveryFeeService` (autowired; no manual construction exists anywhere).
- `POST /tourist/transport/route` (validated coords, 422 on missing) → `{polyline, distance_km, duration_min, source}`.

**Frontend (`BookRideSheet.tsx`)**

- Summary step renders a **RoutePreview** Leaflet map: green `#087F3F` polyline when `source: 'osrm'`, grey `#9CA3AF` dashed line when `straight_line`; pickup/destination divIcon pins (same convention as `TouristTransportTracking`); `FitRoute` auto-fit-bounds.
- Itemized **fare breakdown**: Base fare + Distance (`distance_fare`) [+ Service fee only when > 0] = Total (`total_fare`); distance/duration caption retained.
- Route fetched via `useQuery` → `POST /tourist/transport/route` (enabled only when both ends have coordinates); book payload, phase-2 props, and estimate/route contract unchanged.

**Tests — `tests/Feature/TouristTransportRouteContractTest.php` (6 tests / 40 assertions)**

Estimate exposes explicit line items with internal consistency (`total_fare = base_fare + distance_fare`) and top-level `service_fee = 0`; legacy `fare`/`fare_text` keys preserved for Phase 1 consumers (all 4 vehicles); OSRM route decodes GeoJSON (2.5 km / 10 min / `osrm` source with reordered lat/lng polyline); OSRM failure → `straight_line` 2-point fallback with >0 distance; 401 unauthenticated; 422 missing coords. Prior transport suites re-run green — `TouristTransportContractTest`, `TouristTransportLocationContractTest`, `RideHailingAcceptanceTest` — 32 transport tests / 148 assertions total.

**Regression checkpoint — GREEN:**

```text
Targeted: TouristTransportRouteContractTest 6 passed / 40 assertions
          (all transport suites)           32 passed / 148 assertions
Laravel full suite: 458 passed / 2,426 assertions / 0 failures / 7 skipped
                    7 skipped = known environment skips (5 GD, 2 SQLite-only)
Socket JS: 45/45 passed (tests/js/**; unchanged — no socket files touched)
Frontend:  npm run build clean (pre-existing chunk-size warning only)
```

**Architectural decisions**

- OSRM stays a **preview-only** input: `createRide()` still derives the authoritative fare from the haversine distance via `estimateFare()`; the route endpoint never feeds dispatch or pricing. This preserves spec §64 server-authoritative fare and the credit-free dispatch rules.
- Line items are additive, never breaking: legacy `fare`/`fare_text` remain, so Phase 1 consumers (tracking page, hub) work unchanged.
- `DeliveryFeeService` is the canonical OSRM client; `TransportationService` reuses it rather than duplicating the HTTP call.
- Dispatch, COD, payments, and Socket.IO infrastructure untouched.

**Known deferred**

- Phase 4+ of `docs/ride-hailing-plan.md` not started — awaiting explicit approval.
- Real OSRM geometry only appears when the shared `DELIVERY_ROUTING_URL` is reachable; otherwise the dashed `Approximate route` fallback renders.

### Tourist Ride-Hailing — Phase 4 (Live Tracking Map + Active Ride States): Complete & Verified (2026-09-24)

Phase 4 of the approved ride-hailing plan (`docs/ride-hailing-plan.md`, spec §11–22). The ride-tracking screen is rewritten so the map, markers and road-following (OSRM) route line match the food-delivery tracking page exactly, while keeping the ride-hailing status flow (`searching / arriving / driver_arrived / in_progress / completed / cancelled`). Phases 1–3 contracts untouched and re-run green.

**Backend (canonical live-tracking support)**

- `TransportationService::createRide()` now sets `user_id => Auth::id()` on the ride `Order`, so the HMAC trip-token subject resolves to the booking tourist.
- New `app/Services/OrderTrackingService.php` — `customerBlock(Order $order, ?Delivery $delivery): ?array` returns `{delivery_id, room: 'trip:{id}', token, role: 'customer'}` and is **null-safe** (null when no rider, terminal delivery, missing `user_id`, or missing `socket.bridge_secret`).
- `FoodController` order-status block refactored onto the shared service (removed the duplicate private method); `TransportController::tripStatus()` now returns `rider_location` (latest `RiderLocation` for the delivery rider) and the `tracking` block.
- Realtime: the frontend reuses the P11.5 `useCustomerMapSocket` (joins `trip:<deliveryId>` with the HMAC token, consumes `rider_location_stream`); HTTP-polled `rider_location` remains the recovery/fallback. No Socket.IO transport changes.

**Tests — `TouristTransportContractTest` (+4: 16 tests / 67 assertions)**

`createRide` sets `user_id` on the ride order (token subject); `tripStatus` exposes a live tracking block + `rider_location` only after a rider accepts (`socket.bridge_secret` fixture); `tracking` is null while `searching`; `tracking` is null when the bridge secret is missing.

**Frontend**

- New `frontend/src/shared/utils/map-markers.ts` — canonical rider (`#087F3F`) / pickup amber (`#D97706`) / destination red (`#DC2626`) divIcons, extracted so `TouristOrderStatus` (delivery), `RiderMap`, and `TouristTransportTracking` share one definition.
- `TouristTransportTracking.tsx` rewritten (light brand theme, same OSM tiles as the delivery screen):
  - pickup/destination markers + green-arrow rider marker, live rider position from socket telemetry with HTTP `rider_location` fallback.
  - Full-trip route via `POST /tourist/transport/route` — green `#087F3F` OSRM polyline, grey dashed straight-line fallback; live rider→target segment via `useOsrmRoute` (road-following, 200 m min-move, target = pickup while arriving, destination once in progress).
  - Ride-only flow: searching spinner, Assigned→Arriving→In Progress→Completed stepper, driver card (photo/name/rating/plate/call), driver-arrived Verify PIN card, fare/ETA panel, cancelled state card, completed receipt.
  - Cancelled shows the backend-guarded cancel modal (only while `searching|arriving|driver_arrived`), share (Web Share/copy link), safety modal (911 + call driver + report), rating (stars+review), post-trip GCash redirect. Status updates consume `useUserSocketNotifier` (order/delivery/trip events) with the 5 s HTTP poll as the source of truth.
- `TouristTransport.tsx` — active-ride banner deep-links to the tracking screen; booking copy covers all four vehicle types; ride status labels surfaced on the list.
- `MyTrips.tsx` — transport rows now deep-link to `/tourist/transport/tracking/:id`; Active tab filter includes ride statuses `searching`/`driver_arrived`.

**Regression checkpoint — GREEN:**

```text
Targeted: TouristTransportContractTest  16 passed / 67 assertions
          (all transport suites)        32+4 =  36 passed / 148+26 assertions
Laravel full suite: 485 passed / 2,532 assertions / 0 failures / 7 skipped
                    7 skipped = known environment skips (5 GD, 2 SQLite-only)
Socket JS: 45/45 passed (tests/js/**; unchanged — no socket files touched)
Frontend:  npm run build clean (pre-existing chunk-size warning only);
           npm run lint clean for all touched files (pre-existing warnings/errors elsewhere unchanged)
```

(Transport suites re-run green: `TouristTransportContractTest` 16, `TouristTransportLocationContractTest` 9, `TouristTransportRouteContractTest` 6, `RideHailingAcceptanceTest` 5 = 36 tests / 174 assertions.)

**Architectural decisions**

- Ride tracking reuses the delivery map/marker/route primitives and the P11.5 `trip:{deliveryId}` socket room + `OrderTrackingService` token block instead of introducing a separate ride socket system — one canonical live-tracking path.
- OSRM stays a preview/tracking-only input; pricing and dispatch remain server-authoritative (haversine) per spec §64.
- No dispatch, COD, payments, or Socket.IO transport changes; 404/null-safe tracking when no rider or no bridge secret.

**Known deferred**

- Phase 6 (notifications/polish) of `docs/ride-hailing-plan.md` — not started.
- The `no_driver_found` frontend treatment is minimal (cancelled card shows the reason); pre-assignment cancel reason text passes through the existing payload.

### Tourist Ride-Hailing — Phase 5 (Payment, Receipt, Rating Tags): Complete & Verified (2026-09-24)

Phase 5 of the approved ride-hailing plan (`docs/ride-hailing-plan.md` §142–147, spec S80). The rating-tags backend and the ride-aware PayMongo label were already pre-staged from the Phase 1–4 window and pinned by contract tests; this checkpoint completes the missing receipt fare-breakdown fields, the S80 receipt rendering, and the rating tag chips.

**Backend**

- Pre-existing (verified, not rewritten): `rateTrip` at `POST /tourist/transport/trip/{id}/rate` accepts `{rating, review, tags?}`, validates `tags` via `Rule::in(TransportationService::RATING_TAGS)` (max 5 distinct), persists `orders.rating_tags` (migration `2026_09_24_000003_add_rating_tags_to_orders_table`), completed-ride-only + idempotent against double-rating. `tripStatus` already returned `is_rated/rating/review/rating_tags/allowed_rating_tags/payment_status/paid_amount`. `PaymentController::createIntent` already renders the ride-aware `'Ride Fare'` line item for transport orders; `'Food Subtotal'` remains food/group-only.
- New `TransportationService::getFareBreakdown($vehicleType, $totalFare)` — deterministic S80 receipt split with the invariant **base + distance === total**. The distance leg is derived as `total − base` because the booked fare is computed from the unrounded route distance; recomputing `distance × per_km` from the stored rounded distance drifts by sub-cent rounding and broke exact reconciliation (caught live by the new contract test). `service_fee` is config-driven, shown only when > 0, and never part of `orders.total` (MVP).
- `TransportController::tripStatus` — now returns `base_fare`, `distance_fare`, `service_fee`, `estimate_fare` (equal to `fare` in the single-fare MVP; the UI renders the estimate-vs-final explanation row only when they differ).

**Tests — `TouristTransportContractTest` (29 tests / 114 assertions)**

- `test_trip_status_receipt_math_line_items_sum_to_fare` — `base_fare + distance_fare === fare`; `estimate_fare === fare`; `service_fee` matches config and stays out of the total.
- Payment-state + hardening suite — `tripStatus` exposes `payment_status` / `paid_amount` / `rating_tags` / `allowed_rating_tags` (pending → 0 before settlement; reflects the recorded `paid_amount` after). `rateTrip`: 422 before completion, 422 on duplicate, 422 on unknown tag (`Rule::in(TransportationService::RATING_TAGS)`), 404 for a non-owner, persists `rating_tags` and mirrors the food `Review` (pending). `cancelRide` records `cancelled_at`. `createIntent`: transport orders render the single `'Ride Fare'` line item (amount = `orders.total`); a cancelled ride cannot open a new checkout (422). Webhooks: a transport ride's `checkout_session.completed` records `payment_status='paid'` + `paid_amount` WITHOUT entering the kitchen flow (`status` untouched); a webhook delivered after cancellation marks the payment paid but never resurrects the cancelled ride.

**Frontend**

- New `frontend/src/features/tourist/components/TripReceipt.tsx` — S80 receipt: order number + completion date, Base fare, Distance (x km) leg, Service fee (only when > 0), Total, estimate-vs-final gray explanation row (only when they differ), Payment line (hidden for cash; `Paid · amount` vs `Payment pending`).
- New `frontend/src/features/tourist/components/RatingSheet.tsx` — stars + tag chips from `allowed_rating_tags` (Friendly / Safe driving / Clean vehicle / Good communication / Arrived on time) + optional comment + Skip/Submit; submits `{rating, review, tags}`; non-blocking (`is_rated` still suppresses the button).
- `TouristTransportTracking.tsx` — the inline completed-receipt block and the inline rating modal are replaced by the two components; `rateMutation` is now payload-driven; page-level rating state (`rating`/`review`/`ratingTags`) removed (single-sourced inside `RatingSheet`). An inline rating-tag stub that had appeared in the page was reconciled onto `RatingSheet` so the tags UI and its state management are not duplicated.
- No changes to `useOsrmRoute`, dispatch, COD, or payments; the restaurant cash/pickup-sequencing track is untouched.

**Tests — `frontend/tests/ui/tourist-receipt-rating.test.tsx` (7 tests)**

- TripReceipt: breakdown reconciles (Base + Distance = Total); service-fee row renders only when > 0; estimate-vs-final row only when estimate differs; `Paid · amount` after settlement.
- RatingSheet: tag chips render/toggle and the submit payload carries `{rating, review, tags}`; star selection drives the rating; Skip closes without submitting; empty comment submits `review: undefined`.

**Regression checkpoint — GREEN:**

```text
Targeted: TouristTransportContractTest  29 passed / 114 assertions
Laravel full suite: 496 passed / 2,664 assertions / 0 failures / 7 skipped
                    7 skipped = known environment skips (5 GD, 2 SQLite-only)
Socket JS: 45/45 passed (tests/js/** — no socket files touched)
Frontend:  npm run build clean (pre-existing chunk-size warning only);
           npm run test:ui 70 passed / 10 files / 0 failures;
           oxlint clean on all touched files; tsc clean for touched files
Database: migration 2026_09_24_000003_add_rating_tags_to_orders_table applied
          + write-probed (SHOW COLUMNS: rating_tags varchar(500) NULL;
          JSON array round-trips through the model cast)
```

**Architectural decisions**

- Receipt math uses the authoritative booked fare as the source of truth; the distance leg absorbs booking-time rounding rather than risking a receipt that does not add up.
- Rating tags persist on the `orders` row (single `rating_tags` field — approved Phase 5 migration, no separate table). No rider-tip table (AGENTS §5.4: tips are food-only, never part of a ride settlement).
- Payment finalization for rides is decoupled from the food lifecycle: `PaymentController::markPayablePaid()`'s transport branch records `paid_amount`/`payment_status` only — it never flips ride order status, never triggers the prep/dispatch fan-out, and a late webhook after cancellation marks the payment paid without resurrecting the cancelled ride. `createIntent` refuses to open a new checkout for a cancelled ride.
- S80 "optional seats stepper / saved places" (UI-spec phasing list) stay out of scope for this checkpoint — they are not part of the approved plan §142–147.

**Known deferred**

- Phase 6 (notifications + polish) of `docs/ride-hailing-plan.md` — not started.

### Tourist Ride-Hailing — Phase 6 (Notifications + Polish): Complete & Verified (2026-09-24)

Phase 6 of the approved ride-hailing plan (`docs/ride-hailing-plan.md` §151–155, spec S80 / notifications). Ride transitions now surface through the existing canonical `Notification` rows and event pipeline with no new event system, and the driver has a transport-only cancel handler that releases the rider atomically.

**Implementation summary**

- **Ride-aware notifications (tourist):** `SendDeliveryAssignedNotification` writes a `Ride Status Updated` / `ride_status_changed` row ("Your driver {name} is on the way to your pickup location.") for transport orders while leaving the rider row unchanged; `SendDeliveryStatusNotification` gains a ride wording map across `assigned`/`en_route_pickup`/`arrived_pickup`/`picked_up`/`in_transit`/`arrived_destination`/`completed` (food orders keep the existing `Delivery Status Updated` wording and the restaurant-owner row); `SendOrderStatusNotification` maps a transport cancellation to a ride-aware "Your ride has been cancelled." row. Notifications continue to ride the existing `OrderStatusChanged`/`DeliveryAssigned`/`DeliveryStatusChanged` events and `user:{userId}` socket room — no listener duplicates, no bridge changes.
- **Driver-cancelled handler:** `TransportationService::cancelRideByDriver()` — transport-only gate; transaction (`lockForUpdate`) cancels the order (`cancelled` + reason/timestamp) and delivery (`cancelled`, dispatch status cleared), releases the rider to `available`, then fires `OrderStatusChanged` and a best-effort `notifyTripCancelled`. Exposed as `POST /rider/deliveries/{delivery}/cancel-ride` under the rider group: 403 when the caller is not the assigned rider, 422 once pickup has happened. `DeliveryResource` now exposes `order_type` so the UI can gate the control.
- **Frontend:** `RiderDeliveriesActive` renders a "Cancel Ride" action only for transport deliveries still in `assigned`/`arrived_pickup` with an aria-labelled confirm modal (mutation posts the cancel route, refreshes rider + delivery queries). `Delivery.order_type` added to the shared types.
- **Accessibility pass (`TouristTransportTracking`):** aria-label on the icon-only Back and Call controls; `role="dialog"` / `aria-modal="true"` / `aria-labelledby` on the Cancel Ride and Safety modals; Escape closes any open modal (cancel / safety / rating); the toast is `role="status"`. Reconnect recovery requires no change — the 5s HTTP polling fallback already exists.

**Tests added**

- `tests/Feature/TransportRideNotificationsTest.php` (6 tests / 38 assertions): assignment persists a tourist ride notification; driver-cancels-accepted-ride lifecycle (order + delivery cancelled, rider released, tourist cancel notice, `OrderStatusChanged` fired); block-after-pickup 422; non-assigned rider 403; food-delivery rejection 422; transition wording across `arrived_pickup`/`picked_up`/`arrived_destination`.

**Verified checkpoint**

```text
Laravel:  502 passed / 2,702 assertions / 0 failures / 7 skipped
          7 skipped = known environment skips (5 GD, 2 SQLite-only)
Socket JS: 45/45 passed (tests/js/** — no socket files touched)
Frontend:  npm run build clean (pre-existing chunk-size warning only);
           npm run test:ui 70 passed / 10 files / 0 failures;
           oxlint clean on touched files; tsc shows no new errors
Database: no DDL in this phase (notifications + endpoints only)
```

**Regression fixed during verification**

- The Phase 6 listener change initially dropped the generic `$message` resolution for non-transport orders in `SendDeliveryStatusNotification`, surfacing as 20 food/COD/ready-to-deliver suite failures (undefined variable). Restored: the food/customer + restaurant-owner branches resolve `Delivery Status Updated` wording independently of the transport branch. Targeted + full suite re-run green.

**Architectural decisions**

- Ride notifications reuse the existing `Notification` rows + event pipeline (AGENTS §8.1). No new notification event, no new `Notification` discriminator, no bridge/Socket.IO change.
- Driver cancellation travels the canonical `OrderStatusChanged` path (order remains the authoritative ride state) and releases the rider in the same locked transaction to guarantee the one-active-delivery invariant.
- The ride-cancellation message uses the standard `cancelled_by` / `cancellation_reason` / `cancelled_at` order fields the tourist already shows.

**Known deferred**

- None for this phase. Out-of-plan polish (seats stepper, saved places) remains as before; P12.5 wallet backfill and the Admin module plan (§15) are unchanged.

### Local Dev Seed — "Ekslusibo Grill and Restaurant" (Business Owner): Complete & Verified (2026-10-22)

Creates a fully populated, approved business listing in the local `track_tour_db` for the business owner `johnjobertcalapatia@gmail.com` (`users.id = 7`), named **Ekslusibo Grill and Restaurant** (Restaurant category, Barangay Pag-asa, Bansud). Everything was produced through the canonical application code path — no hand-written INSERT for the business itself — so all derived rows (modules, EAV details, media, documents, wallet, status log, activity log) match what the app itself produces.

**Implementation summary**

- **Owner account** — already present, not re-created: `users.id = 7`, `role = business_owner`, `account_status = approved`, registered 2026-10-22 13:43:04; `user_profiles.id = 4` (Johnjobert Jasa Calapatia, Pag-asa, Bansud, mobile 09124827253); `user_kyc.id = 1` (`national_id` 3965098351643148, `verification_status = pending`).
- **Business creation** — `POST /api/business-owner/businesses` → `BusinessOwnerBusinessManageController::store()` (`app/Http/Controllers/BusinessOwnerBusinessManageController.php:27`) validated by `StoreBusinessRequest`. The controller set `status = under_review` and produced, through the real code path:
  - the `businesses` row (`businesses.id = 2`),
  - `syncModulesFromCategory()` → **25** `business_module_assignments` rows (Restaurant template),
  - **9** EAV `business_details` rows,
  - **4** `business_media` rows (1 × `Logo`, 3 × `Gallery`),
  - **2** `business_document_uploads` rows (stored on the `local` disk = private storage).
- **Restaurant detail fields** use the canonical Restaurant category schema from `BusinessRegistrationController::getFieldsForCategory()` (`app/Http/Controllers/BusinessRegistrationController.php:411`): `seating_capacity` (60), `service_type` (Full-Service Restaurant), `cuisine_type`, `dining_facilities`, `available_services`, `indoor_seating_count` (40), `outdoor_seating_count` (20), `max_guests_per_reservation` (24).
- **Remaining canonical owner endpoints** — `PUT /api/business-owner/businesses/2/hours` (per-day `business_hours`, lowercase day keys as `Business::getScheduleForDay()` expects), `PUT /api/business-owner/businesses/2/payment-methods` (cash/gcash/card), `PUT /api/business-owner/businesses/2/profile` (`welcome_message`, `signature_dishes`, `featured_banner`), `POST /api/business-owner/businesses/2/cover-photo`.
- **Approval via the canonical admin flow** — `PUT /api/admin/businesses/2/documents/{1,2}/review` (`verification_status = verified`) then `POST /api/admin/businesses/2/approve` → `AdminBusinessController::approve()`. Approval produced: `businesses.status = approved`, one `business_status_logs` row (reviewed_by = Tourism Office user 1), three `activity_logs` rows (2 × `business_document.reviewed`, 1 × `business.approved`), a re-sync of the 25 category modules, and the `restaurant_wallets` row (₱0) created by `RestaurantWalletService::ensureForBusiness()` on the approved `saved` event.
- **Normalized profile rows** — `business_profiles` and `restaurant_profiles` populated through the existing `BusinessProfile` / `RestaurantProfile` models. These are the canonical schema home for `welcome_message` / `about_us` / `mission` / `vision` / `featured_banner` / `theme_settings` and for `dining_style` / `average_wait_time` / `chef_message` / `restaurant_story` (the matching `businesses` columns no longer exist — see migration `2026_08_03_130335_migrate_business_data_to_normalized_tables.php`). `restaurant_settings` was created through `Business::getOrCreateRestaurantSetting()`.

**Media & documents**

Generated locally with the GD extension (no binary assets added to the repository):

```text
storage/app/public/businesses/logos/*.png    logo
storage/app/public/businesses/gallery/*.png  3 gallery images
storage/app/public/businesses/covers/*.png   cover photo
storage/app/private/businesses/documents/*.png  Barangay Business Permit + DTI Registration Certificate
```

**Local API transport notes (dev environment)**

- Laravel does not parse `multipart/form-data` bodies on `PUT`. The frontend therefore sends `POST` + `_method=PUT` (`frontend/src/shared/services/api.ts`), and JSON bodies must be written to a file when sent from the Windows shell — `--data-raw "{...}"` is mangled by PowerShell's native-argument quoting (embedded double quotes are stripped), which silently produces an empty request body and a `422` on the API side. This cost several misleading "success" responses during verification.
- `businesses` has **no** `dining_style` / `average_wait_time` / `special_offers` columns even though `Business::$fillable` still lists them; writing them raises `Unknown column`. `BusinessRegistrationController::store()` (the un-routed legacy web path) still assigns them and would fail if re-enabled — see *Known deferred*.

**Tests added**

- None. This phase changed no application code — it is a local development data seed verified against the live schema.

**Verified checkpoint**

```text
Laravel:  642 passed / 3,405 assertions / 0 failures / 2 skipped
          2 skipped = known SQLite-only skips (Haversine SQL in RepositoryTest;
          HAVING on non-aggregate queries in TouristApiTest) — the 5 historical
          GD skips now pass because the GD extension is enabled in this environment
Socket JS: 52/52 passed (tests/js/** — no socket files touched)
Frontend:  not run — no frontend files changed
Database:  verified against the live `track_tour_db` schema; no DDL applied
```

**Runtime verification**

- `GET /api/business-owner/businesses` → the listing is present, `status = approved`, category Restaurant.
- `GET /api/business-owner/businesses/2` → 4 media, 2 documents (`verified`), all 9 detail keys present.
- `GET /api/map/businesses` (public landing map) → the business appears with coordinates, cover photo, gallery images and its 25 `module_codes`.
- `GET /api/tourist/explore/2` → 200 (public tourist browse).
- Schedule logic confirmed: `open_status` = "Opens tomorrow at 8:00 AM" at 22:12 Manila time (closing time 22:00) — `isOpenNow()` / `isWithinScheduleNow()` resolve `business_hours` correctly.

**Architectural decisions**

- The business was created through the real API rather than direct SQL so that module sync, EAV detail encoding (`json_encode` for multi-value fields), private-disk document storage, media sort order, the OCR/manual consistency flag check and the approval side effects are all exercised exactly as in production (AGENTS §19).
- `restaurant_profiles` / `business_profiles` were written through the existing Eloquent models rather than raw inserts, keeping them consistent with the normalization migration that owns those tables.
- The temporary Sanctum tokens used for the seeding (`tt-seed-owner`, `tt-seed-admin`) were revoked after verification.

**Known deferred**

- `BusinessRegistrationController::store()` assigns `dining_style`, `average_wait_time` and `special_offers` — columns that no longer exist on `businesses`. The method is **not routed** (only its read helpers `getCategoryFields`, `getCategoryDocuments`, `getDocumentRequirements`, `getBarangays` are), so it is currently dead code and cannot affect runtime behaviour. Left unchanged to avoid touching a subsystem outside this phase's scope.
- No menu items, offerings or products were seeded — the business has no catalog yet. `signature_dishes` holds dish names via the canonical profile endpoint (the `signature_dishes` / `featured_menu_items` pivot tables expect `menu_item_id` and stay empty until a menu exists). **Superseded by the menu catalog seed below.**

### Local Dev Seed — "Ekslusibo Grill and Restaurant" Menu Catalog: Complete & Verified (2026-10-22)

Transcribes the restaurant's full menu card into the live catalog of the already-approved business (`businesses.id = 2`) through the canonical owner API — **15 menu groups / 85 offerings**, prices exactly as supplied.

**Implementation summary**

- **Menu groups** — `POST /api/business-owner/offerings/categories` → `BusinessOwnerOfferingCategoryController::store()`. 15 `offering_categories` rows for `business_id = 2`, created in card order (ids 1-15), `is_available = 1`.
- **Menu items** — `POST /api/business-owner/menu` → `BusinessOwnerMenuManageController::store()` (`app/Http/Controllers/BusinessOwnerMenuManageController.php:28`, route `routes/api.php:326`). The canonical create route used by the frontend form (`BusinessOwnerMenuCreate.tsx`). The controller itself set `offering_type = 'menu'`, `status = 'available'` and `bestseller` from `is_featured`; `stock = 0` is the codebase's "unlimited stock" convention (`StaffMenuController.php:92`).
- **Catalog contents**

  | # | Menu group | Items | Price range |
  |---|---|---|---|
  | 1 | Combo Meals | 6 | ₱169 - ₱189 |
  | 2 | Best Sellers | 2 | ₱199 - ₱1,599 |
  | 3 | Platters | 2 | ₱1,000 - ₱1,399 |
  | 4 | Pyesta Bilao | 6 | ₱750 - ₱1,500 |
  | 5 | Bilao Special | 12 | ₱550 - ₱1,500 |
  | 6 | All-Day Breakfast | 6 | ₱149 |
  | 7 | Snacks | 5 | ₱199 |
  | 8 | Rice | 8 | ₱25 - ₱350 |
  | 9 | Sizzling | 6 | ₱189 - ₱279 |
  | 10 | Sinabawan | 6 | ₱259 - ₱549 |
  | 11 | Vegetables | 5 | ₱190 - ₱210 |
  | 12 | Pork | 5 | ₱199 - ₱800 |
  | 13 | Chicken | 6 | ₱170 - ₱599 |
  | 14 | Seafoods | 5 | ₱150 - ₱350 |
  | 15 | Beverages | 5 | ₱25 - ₱120 |

  Total **85 offerings**, overall price range **₱25 - ₱1,599**.
- **Two-price lines became two offerings** (Bilao Special, Rice). The canonical create route ignores `offering_variations` and the documented "Menu Groups Removal & Simplified Menu Creation" decision states that one menu item is one identity with one name and one price, so each paired price was created as its own offering (`Palabok (Large)` / `Palabok (Small)`, `Plain Rice (Small)` / `Plain Rice (Large)`). No `offering_variations` rows were written.
- **Display order** — `offering_categories.sort_order` and `offerings.sort_order` are not exposed by any routed endpoint (`BusinessOwnerMenuManageController::store()`/`update()` only accept `name`, `description`, `price`, `compare_price`, `offering_category_id`, `is_available`, `stock`, `unit`), so the card order was applied through the canonical `OfferingCategory` / `Offering` models: categories 1-15, items 1-85. The tourist listing (`Tourist\FoodController::index`) orders by `bestseller desc, sort_order asc`, so the card order is what a tourist sees.
- **Featured items** — the two "Best Sellers" dishes (`Pork/Chicken Sisig` ₱199, `Binange ng Mamay` ₱1,599) were created with `is_featured = 1` → `bestseller = 1`, so they lead the tourist listing.
- **Profile alignment** — `businesses.signature_dishes` still held the placeholder dish names written during the business seed (none of them exist on the menu card). It was re-pointed through the canonical endpoint `PUT /api/business-owner/businesses/2/profile` to five real menu items: `Barkada Platter`, `Binange ng Mamay`, `Combilao`, `Pork/Chicken Sisig`, `Palabok (Large)`. `welcome_message` and `featured_banner` were untouched by that call.
- **Descriptions** — only the card's own clarifying text was used (`Barkada Platter` → "Crispy Pata, Grilled Liempo, Chicken BBQ, Chicken Wings"; `Seafood Platter` → "Shrimp, Fish, Squid"). No dish descriptions were invented.

**Tests added**

- None. This phase changed no application code — it is a local development data seed verified against the live schema and the existing suite.

**Verified checkpoint**

```text
Laravel:  642 passed / 3,405 assertions / 0 failures / 2 skipped
          2 skipped = known SQLite-only skips (Haversine SQL in RepositoryTest;
          HAVING on non-aggregate queries in TouristApiTest)
Socket JS: 52/52 passed (tests/js/** — no socket files touched)
Frontend:  not run — no frontend files changed
Database:  verified against the live `track_tour_db` schema; no DDL applied
```

**Runtime verification**

- `GET /api/tourist/food` → 200, `meta.total = 85`, 8 pages at 12 per page, `categories` = all 15 group names in card order. Page 1 leads with the two best sellers, then follows the card order.
- `GET /api/tourist/food?category=Bilao%20Special` → 12 items (both sizes of all six dishes); `GET /api/tourist/food?search=Binange` → 1 hit; `GET /api/tourist/food/1` → 200 (`Chicken BBQ`, ₱169, category `Combo Meals`).
- `GET /api/business-owner/menu?business_id=2` → 200, 85 items, `meta.stats = {total 85, available 85, unavailable 0, hidden 0, archived 0, featured 2}`, `meta.categories` = the 15 groups in card order, each item carrying its `category` object for the owner table.
- Data checks: every offering has `offering_type = 'menu'`, `status = 'available'`, `is_available = 1`; `sort_order` contiguous 1-85; no offerings for any other business; the 6 repeated dish names are the intended cross-group duplicates (e.g. `Chicken BBQ` in Combo Meals ₱169, Pyesta Bilao ₱800 and Chicken ₱199).

**Architectural decisions**

- The catalog was created through the real owner API rather than direct SQL so that `offering_type`, `status`, `bestseller`, timestamps and validation all match what the app itself produces (AGENTS §19).
- Paired prices were split into separate offerings instead of `offering_variations`, because no routed endpoint can create variations and the documented decision is one item = one identity + one price.
- The obsolete normalized tables (`menus`, `menu_items`, `signature_dishes` pivot, `featured_menu_items` pivot) were deliberately left empty — no application code reads them; the live catalog is `offerings` + `offering_categories`.
- The temporary Sanctum tokens used for the seed and verification (`tt-menu-seed`, `tt-menu-verify`, `tt-menu-verify2`, `tt-mv3`, `tt-sig-seed`) were revoked after verification.

**Known deferred / needs confirmation**

- **Rice size labels are provisional.** The card shows two prices per rice line (₱25/₱250, ₱30/₱300, ₱35/₱350) with **no labels**. They were created as `(Small)` / `(Large)` with the description "… size label pending confirmation with the restaurant." Confirm the real labels (e.g. per-serving vs family pack) and rename the eight rice offerings.
- **Bilao Special size labels still need confirmation.** `Large` / `Small` were read off the card image; the same pending-confirmation note is on those twelve descriptions.
- **Group name spelling.** "Pyesta Bilao" was transcribed exactly as supplied — confirm whether the intended name is "Fiesta Bilao".
- **Slash dishes kept verbatim.** "Pansit Canton / Canton Bihon", "Miki / Bihon" and "Sotanghon / Canton" were each kept as one offering per size with the card's slash in the name, because the card presents them as one line with one price pair. Split them into separate dishes if the restaurant treats them as distinct dishes.
- **No item photos and no dish descriptions** — no dish images were supplied and none were invented; both can be added through `POST /api/business-owner/menu` (multipart) and `PUT /api/business-owner/menu/{id}`.
- **`preparation_time` cannot be set through the routed menu API** — `BusinessOwnerMenuManageController::store()` omits it from its validation rules, so it is silently dropped. Not set here (no prep times were supplied, and `restaurant_settings.auto_preparation_prediction_enabled = 0`).
- **`BusinessResource` does not expose `featured_banner`** even though the column holds the cover-photo path — a pre-existing resource gap, out of scope for this phase.

### 🚧 In Progress / Planned

- **P12.5 — Restaurant Wallet Foundation Backfill** (planned, next small phase) — one-time idempotent `wallets:backfill` Artisan command: approved restaurants missing a wallet → `RestaurantWalletService::ensureForBusiness()` → one ₱0 wallet each, no transactions, no funds, no DDL. 5 tests; guards the `delivered-but-unsettled → rider busy → no ping` failure class (rider 14 / delivery #3, 2026-09-23). Plan: `docs/current-status/wallet-backfill-plan.md`
- **Mobile application** (Ionic?) — API routes are defined, Sanctum auth ready
- **Real-time tracking enhancements** — deeper WebSocket/pusher integration
- **Automated test coverage expansion** — more feature/unit tests
- **SOS/Emergency alert system** — admin live SOS page exists (stub)
- **Advanced reporting dashboards** — with data export (CSV/PDF)
- **Payment gateway integration**
- **Multi-language support**

---

## Tech Stack

| Layer | Technology |
|-------|-----------|
| Backend | Laravel 12, PHP 8.2 |
| Frontend | Blade, Tailwind CSS 3, Alpine.js |
| Build | Vite 7 |
| Database | MySQL (XAMPP) |
| Auth | Laravel Breeze + Sanctum |
| Real-time | Firebase Cloud Messaging (FCM) |
| Maps | Leaflet.js (self-hosted tiles) |
| Dev Tools | Laravel Pail (logs), Queue listener, Selenium |

## Project Structure (Key Directories)

```
app/
├── Console/Commands/        # Artisan commands
├── Enums/                   # GuideStatus, PriceRange, TripStatus
├── Http/
│   ├── Controllers/
│   │   ├── Admin/           # 11 admin controllers
│   │   ├── Api/             # Auth + Trip Tracking
│   │   ├── Auth/            # Breeze auth controllers
│   │   ├── Rider/           # 4 rider controllers
│   │   ├── Tourist/         # 12 tourist controllers
│   │   └── ...              # BusinessOwner, Staff, TourismOffice controllers
│   ├── Middleware/           # CheckRole, CheckAccountStatus, StaffMiddleware, SetBusinessContext
│   └── Requests/            # Form request validation
├── Models/                  # 43 Eloquent models
├── Notifications/            # ResetPassword, RiderAccountStatusChanged
├── Observers/               # BookingObserver, FavoriteObserver, ReviewObserver
├── Services/                # GPS, Transport, Dispatch, Websocket bridge, etc.
└── View/Components/         # AppLayout, GuestLayout
database/
├── migrations/              # 85 migration files
├── factories/
└── seeders/
resources/views/
├── admin/                   # 13 subdirectories
├── business-owner/          # 16 subdirectories
├── rider/                   # 7 views
├── tourist/                 # 13 subdirectories
├── staff/                   # dashboard + components
├── tourism-office/          # 3 views
├── auth/                    # login, register, etc.
├── components/              # shared Blade components
└── layouts/                 # app, guest, navigation
routes/
├── web.php                  # 529 lines — all role-based web routes
├── api.php                  # Sanctum auth + trip tracking
├── auth.php                 # Auth routes (Breeze)
└── console.php
```

## Dynamic Resort System, Stage 1: resort types and facilities (2026-11-06)

* Architecture and Stage 0 audit: `docs/resort-reservation-architecture.md`.
  Decisions: reuse businesses, bookings, booking_items and payments; keep
  resort_offerings separate from food offerings; Resort category first.
* Implemented: migration `2026_11_06_000002_create_resort_classification_tables`
  (resort_types, business_resort_types, resort_facilities,
  business_resort_facilities, business_resort_custom_facilities, all with
  UNIQUE keys), the seeded catalogue, the backfill from business_details,
  the public catalogue API, the owner resort-profile API, and the resort
  types and facilities on the tourist place page.
* DB verified: SHOW CREATE TABLE checked, and a live UNIQUE probe hit error
  1062 and was rolled back.
* Tests: ResortClassificationTest, 5 tests and 29 assertions.
  * Laravel: 790 passed, 2 skipped (known environment skips), 0 failures.
  * Frontend: 375 passed. Build clean.

## Dynamic Resort System, Stage 2: resort cards and filters (2026-11-06)

* Stays & Deals cards show the resort types and facilities from Stage 1.
  Cottage count and starting price stay null until real data exists.
* Filters: resort types (any of), facilities (all of, including
  owner-created ones), location, and minimum rating (only offered once
  reviews exist). Filter options and counts come from `/tourist/stays`
  `filters`.
* Changed: `app/Http/Controllers/Tourist/StaysController.php` and
  `frontend/src/features/tourist/pages/TouristStays.tsx`.
* Tests: TouristStaysResortFiltersTest has 4 tests; the frontend has 5 new
  tests.
  * Laravel: 794 passed, 2 skipped (known environment skips), 0 failures.
  * Frontend: 380 passed. Build clean.
* No schema change in this stage.

## Dynamic Resort System, Stage 3: reusable resort detail page (2026-11-07)

* `ResortDetail` is rendered for Resort businesses on
  `/tourist/explore/:id`. Sections appear only with real content: gallery
  and overview, facilities, about, activities, availability, reviews,
  location (in-app route) and contact.
* Offerings and reservations are not shown until Stages 4–7. Other
  categories are unchanged.
* Tests: `resort-detail-page.test.tsx` (3 tests).
  * Laravel: 794 passed, 2 skipped (known environment skips), 0 failures.
  * Frontend: 383 passed. Build clean.
* No schema change in this stage.

## Dynamic Resort System, Stage 4: bookable offerings (2026-11-07)

* New tables `resort_offerings` and `resort_offering_images` (migration
  `2026_11_07_000001`), applied to dev MySQL and verified with SHOW CREATE
  TABLE and live FK and unsigned probes (1452, 1264, 1452), rolled back.
* Owner CRUD API with structured booking configuration and coherence rules,
  one-level dependencies, photos (up to 8), and soft delete blocked by
  dependents.
* Tourists see published offerings on the resort page. Stays cards show the
  real cottage count and "From ₱X / unit".
* Tests: ResortOfferingTest (6) and 2 frontend tests.
  * Laravel: 800 passed, 2 skipped (known environment skips), 0 failures.
  * Frontend: 385 passed. Build clean.


## Dynamic Resort System, Stage 5: owner screens (2026-11-07)

* Frontend only: it uses the Stage 1 and Stage 4 APIs, with no migrations or
  endpoints.
* Resort owners get sidebar "Resort — Setup" links and three pages:
  * Resort Types & Facilities (types, catalogue facilities, custom
    facilities);
  * Cottages & Offerings list (publish toggle, edit, delete with
    confirmation);
  * an offering form that offers only coherent booking, pricing and
    inventory combinations, one-level "only available with" choices, and up
    to 8 photos.
* Non-resort businesses are gated in the UI. Restaurants, food ordering,
  attractions and hotels are unchanged.
* Tests: `business-owner-resort-setup.test.tsx` (17).
  * Frontend: 405 passed. Build clean.
  * Laravel: 800 passed, 2 skipped (known environment skips), 0 failures. The first full run had 1 intermittent failure in `EmailVerificationTest` (line 76, a mail count); it passes alone and on the rerun. No backend code changed.


## Rider Available Deliveries cards + delivery offer page (2026-11-07)

* Cards on the Available Deliveries page show:
  * the order number (it was blank because `DeliveryResource` has no
    `order_id`);
  * a Priority or Standard badge, from `orders.delivery_speed`;
  * the pickup restaurant(s), pickup address and drop-off address;
  * distance, delivery fee, customer tip and food item count.
* Each card opens `/rider/deliveries/offer/:id`. That page shows the order
  number and type, an overview (distance, fee, tip, items, estimated time,
  payment), each pickup restaurant with its address, the destination, and
  ordered items (photo, quantity, line total, notes, food total).
* Accept uses the canonical `PATCH /rider/dispatch/accept`. Decline
  (`/rider/dispatch/decline`) appears only for a live ping
  (`offered_to_me`); open board offers show "Back to offers". A 409 or 422
  explains why the accept failed. A rider who already accepted gets an
  "Open trip" link.
* Backend:
  * new read-only `RiderOfferPresenter` (summary and detail), which adds the
    summary fields to `GET /rider/deliveries/pending`;
  * new `GET /rider/deliveries/{delivery}/offer`, visible only when the
    canonical pending query lists the delivery for this rider, or the rider
    already accepted it; otherwise 404.
  * Money comes only from `deliveries.delivery_fee` and `orders.rider_tip`.
    Cancelled item lines are excluded. Multi-restaurant orders list each
    pickup with its own items.
  * No dispatch, acceptance or schema changes.
* Test reconciliation: `rider-deliveries-pending.test.tsx` accepted
  directly from the list. Accepting now happens on the offer page, so the
  test was rewritten for list → offer → accept → map (7 tests).
* Tests: `RiderDeliveryOfferTest` (7): summary fields, detail payload,
  multi-restaurant pickups, ping flag, visibility (other rider, out of
  range, owner), role gate, and read-only (no dispatch state change).
* Laravel: 807 passed, 2 skipped (known environment skips), 0 failures (4,988 assertions). Frontend: 411 passed. Build clean.


## Rider trip flow — Stage C: Overview / Navigation views (2026-11-08)

* The rider map gets **Overview** and **Navigation** buttons above the
  map-type button, plus a **Start** button for each trip leg.
* Navigation view: heading-up, a 3D tilt like the ground (CSS perspective on
  the rotated plane), a horizon fade, street zoom, and a Google-style puck 30
  px above the Go Online button.
* Overview frames the whole route leg. Only the remaining route is drawn, and
  collected restaurants disappear.
* `NavigationCamera` is now shared by the tourist and rider maps.
* Fixed: the GPS watch was re-created on every render (an unstable
  `useMutation` dependency).
* Tests: +10 frontend. Frontend 454 passed; build clean. Full record:
  `docs/rider-trip-flow-plan.md` (Stage C).


## Rider trip flow — Stage B: COD "paid before ready" (2026-11-08)

* For COD, a restaurant's food may only become ready after the
  **restaurant** confirms "Payment received". The rider must have checked in
  at that restaurant (≤ 50 m).
* One authority (`CodPickupPaymentGuard`), enforced in three layers:
  * `Order`/`OrderItem` saving guards cover every path, present and future;
  * explicit pre-checks run before bulk item updates;
  * the preparation timer readies only paid restaurants.
* The confirmation is stored separately from the rider's ledger
  (`cod_purchases.payment_confirmed_at/_by`), so the rider can't unlock ready.
* Owner and staff endpoints, the rider `waiting_payment` reason with the
  pickup confirm refused, and the restaurant UI (Payment received, Ready
  locks, error display).
* Also fixed: the staff web status path lacked the AGENTS.md §4.2
  rider-accepted gate.
* Migration `2026_11_08_000002` applied to dev MySQL and verified (FK probe
  1452, rolled back).
* Tests: `CodPaidBeforeReadyTest` (10). 8 suites reconciled to the rule; the
  COD e2e flow was restructured to arrive → pay → confirm → ready → collect.
* Final: Laravel 839 passed, 2 skipped (known environment skips), 0 failures (5,259 assertions); frontend 444 passed; build clean.
* Full record: `docs/rider-trip-flow-plan.md` (Stage B).


## Rider trip flow — Stage A: delivery completion with proof photo (2026-11-08)

* Full plan, approved decisions and stages: `docs/rider-trip-flow-plan.md`.
* The rider completes a food delivery at the drop-off:
  * within 50 m, judged from the rider's own fresh saved GPS;
  * with a photo of the delivered food (`POST
    /rider/deliveries/{d}/complete`).
* Confirming means the tourist paid. COD is settled for exactly the cash due
  in the same transaction via the existing `settleCodDelivery`. Prepaid uses
  the existing completion.
* The tourist confirm-delivery endpoint is retired (422, no state change).
  The tourist sees the proof photo on Order details.
* Migration `2026_11_08_000001_add_delivery_proof_to_deliveries` applied to
  dev MySQL and verified.
* Tests:
  * `TouristConfirmDeliveryTest` rewritten (9);
  * 5 suites reconciled (CodOrderToSettlementFlow, CompletionConsistency,
    PurchasingCashFlow, ReadyToDeliveredOrderSync,
    TouristConfirmRatingPersistence) via
    `Tests\Concerns\CompletesDeliveriesWithProof`;
  * frontend: rider photo flow, My Orders, proof on details.
* Laravel: 829 passed, 2 skipped, 0 failures (5,171 assertions). Frontend:
  441 passed. Build clean.
* Next: B (COD payment before ready), C (navigation/overview views + tilt),
  D (rating-based popularity), E (dispatch board Stage 3).


## Rider accepts an offer → map shows the route to the restaurant (2026-11-08)

* Accepting on the offer page already went to `/rider/map`. The route now
  appears reliably:
  * it is drawn only from a real position (device GPS, or the last saved
    location), never the placeholder;
  * once both the rider and the next target are known, the map frames them
    once (`RiderMapFollow` overview, padded above the bottom panel). Then it
    keeps following;
  * the same happens when the drop-off leg starts.
* **Defect fixed (data integrity):** before the device reported GPS,
  `RiderActiveTripContext` used a placeholder (Bansud town centre, 12.8667,
  121.45) for proximity.
  * A restaurant at those coordinates (e.g. "Pag-asa, Bansud") made the
    rider look "near pickup" right after accepting.
  * The context then POSTed the placeholder to `/rider/map/location`, so the
    server moved the delivery to `arrived_pickup` without the rider being
    there. This likely explains delivery 6 stuck at `arrived_pickup`.
  * Fix: a new `positionKnown` (true only after a real fix; 0,0 ignored)
    gates nearPickup/nearDropoff, arrival prompts, location nudges and the
    info-sheet distance.
* Tests:
  * `rider-trip-placeholder-position.test.tsx` (3): fails on the old
    behaviour, passes now;
  * `rider-map-follow.test.tsx`: overview framing (+1).
  * Frontend: 440 passed. Build clean.


## Fix: rider power button looked like it shrank when offline (2026-11-08)

* The button is the same size (48 px) online and offline. It looked smaller
  offline because the green pulse rings (8 px around it) disappeared, and
  the near-black offline fill (#17201B) blended into the dark map once
  shadows were removed.
* Offline is now a light surface (#F8FAF6) with a dark border and icon,
  plus a static `.offline-ring` with the same 8 px footprint as the online
  pulse ring. Online is unchanged.
* Test: `rider-chrome-trip-state.test.tsx` asserts the offline size,
  surface and ring. Frontend: 436 passed. Build clean.


## Rider map zoom-out limit: the whole Philippines (2026-11-08)

* The rider map could zoom out to the whole world (minZoom 2, world
  bounds).
* New `MapZoomOutLimit`:
  * `PHILIPPINES_BOUNDS` covers Batanes to Tawi-Tawi and Palawan to Davao;
  * the minimum zoom is `getBoundsZoom(bounds)`, so the farthest view fits
    the whole country, recomputed on resize because it depends on screen
    size;
  * panning is kept inside the Philippines plus a 15% margin;
  * a map zoomed out too far snaps back.
* Tests: `map-zoom-out-limit.test.tsx` (5). Frontend: 436 passed. Build
  clean.


## Rider map: flat controls, no shadows (2026-11-08)

* On the rider map (especially the dark map) the clay/neumorphic shadows
  read as dark halos and white glows around the status chips, avatar, map
  buttons, power button, Rider Status bar and quick-action panel.
* `DashboardLayout` adds `rider-map-flat` on `/rider/map` only. CSS removes
  `box-shadow`/`text-shadow` there and drops only the drop-shadow part of
  Tailwind's filter.
* The online pulse ring (drawn with a border) and the dark-map tile filter
  are unaffected. Other pages keep their styling.
* Frontend: 431 passed. Build clean.


## Fix: square glow around map markers and the profile avatar (2026-11-08)

* Three causes, fixed globally in `index.css`:
  1. The mobile tap highlight (a translucent square flash on any tapped
     element) is now transparent.
  2. Leaflet markers are focusable, so a tap/click left a square focus box.
     That outline is removed for pointer focus; keyboard focus shows a round
     green ring (`:focus-visible`).
  3. Leaflet's default `.leaflet-div-icon` white square with a grey border
     was rendering behind the pickup/delivery markers. It is now reset for
     all custom markers; every app marker draws its own visuals.
* No marker shapes changed. Frontend: 431 passed. Build clean.
* Follow-up ("remove the shadow"): all marker and avatar shadows removed:
  * the rider arrow's SVG/CSS drop-shadow;
  * pickup/destination `box-shadow` (shared markers and RiderMap's own
    pickup icon);
  * the grey shadow shape under the restaurant pins and the pin-label shadow;
  * the profile-photo pin shadow;
  * `shadow-glass` on the header profile avatar.

  The business-owner location pickers keep Leaflet's default pin.


## Rider map types: Standard / Dark / Satellite (2026-11-08)

* The rider map has a "Map type" button above "My location" with three
  options:
  * **Standard**: OpenStreetMap.
  * **Dark**: CARTO Dark Matter with a subtle navy night tint on the tiles
    only, for the night-navigation look requested.
  * **Satellite**: Esri World Imagery.
* The choice is remembered per device (`localStorage.rider_map_style`).
* Presets live in `shared/utils/map-tiles.ts` for reuse. Google/Mapbox
  navigation styles were not used: their tiles can't be loaded in Leaflet
  without their SDK or key. CARTO free use requires attribution; heavy
  commercial traffic needs a CARTO plan.
* The dark class sits on the map wrapper because react-leaflet applies the
  `MapContainer` className only once.
* Tests: `rider-map-style.test.tsx` (5). Frontend: 431 passed. Build clean.
* Follow-up (same day, "use free dark map"): Dark no longer uses CARTO. It
  is the same free OpenStreetMap tiles, inverted into a navy night style by
  CSS (`.map-style-dark .leaflet-tile-pane` filter). No extra provider, key or
  plan; OSM attribution only. Markers, routes and popups keep their colours.
* Follow-up: the Standard map is dimmed. `.map-style-standard
  .leaflet-tile-pane { filter: brightness(0.82) contrast(1.06)
  saturate(0.92) }` applies to the tiles only; markers, routes and controls
  keep full colour. Satellite is unchanged.


## Daily cash advance replaces per-delivery purchasing cash; Tourism Office "Rider Cash" board (2026-11-08)

**Decision (product owner, 2026-11-08):** the rider already holds the
Tourism Office's purchasing cash for the day. The office records it once
per day; there is no per-delivery issue, and pickups never wait for cash.

- **Ledger:**
  - A daily advance is a `cash_issued` row in the rider's open
    `rider_cash_funds` with **no delivery**. It is recorded as received at
    hand-over, idempotent on `idempotency_key`, and municipality-scoped like
    every cash-fund action. Activity log: `rider_cash.advance_issued`.
  - The office balance formula is unchanged and shared
    (`RiderCashFundService::officeCashBalance`): issued − verified office
    spending − returns. An advance is counted once.
  - Each COD delivery draws on the advance
    (`PurchasingCashService::linkDailyAdvance`): it links the fund and sets
    `purchasing_cash` / `issued_at` / `received_at`, with **no second
    cash-issued row**. It links on acceptance, when an advance is recorded
    later for a rider's active deliveries, and at pickup / purchase /
    receipt submission.
- **Gate removed:** pickup confirm (`PickupSequenceService`) and
  `markPurchase` no longer call `assertCashReceived`.
  - With no advance recorded yet, the pickup still proceeds.
  - Submitting a purchase receipt still needs the advance ("The Tourism
    Office has not recorded your cash advance yet.").
  - The legacy per-delivery issue, additional issue and receipt endpoints
    still work, for existing records.
- **COD settlement (80/20), credit-free COD and the remittance formula are
  untouched.**
- **Office API:**
  - `GET /admin/cash-advances?date=` returns per rider: the day's advances,
    cash still with the rider, returned to date and COD deliveries, plus the
    policy status;
  - `POST /admin/riders/{rider}/cash-fund/advances` records an advance.
- **Office UI:** Admin → Live Operations → **Rider Cash** (`AdminRiderCash`):
  - date picker, totals, and a card per rider with the advance list;
  - a "Record advance" form (amount and note, one idempotency key per
    advance), for today only;
  - a link to the rider's existing **Daily receipt & remittance** page,
    which now accepts `?date=`.
- **Remittance stays behind the daily COD cash policy (§5.1).** Cash
  returns and COD remittances are refused while it is inactive.
  - `config/cod_cash.php` was hard-coded off. It now reads
    `COD_CASH_RECONCILIATION_ENABLED` / `COD_CASH_EFFECTIVE_DATE` (still off
    by default; documented in `.env.example`).
  - The board shows "Remittance recording is off" until the policy is
    active.
  - **Not activated:** activation needs the authorized effective-date
    approval.
- **Rider UI:**
  - the map's "Purchasing Cash … Waiting for the Tourism Office" panel was
    removed, with its Buy/Collect controls; pickup confirm already records
    the purchase as bought and collected;
  - the trip status page's cash banner and the pickup prompt's cash
    condition were removed.
- **Tests:**
  - `PurchasingCashFlowTest` +5:
    - one advance with harmless retries and a 409 on key reuse;
    - delivery linking with no second cash-issued row, and a pickup that
      isn't held;
    - linking an advance recorded after acceptance;
    - the overview, and a return bringing the balance to 0;
    - RBAC and municipality scope.
  - 3 assertions reconciled to the decision: `PickupSequenceFlowTest` ×1 and
    `PurchasingCashFlowTest` ×2. They asserted the per-delivery cash gate;
    the legacy issue/receipt steps are still exercised.
  - Frontend: `admin-rider-cash.test.tsx` (3); the trip-steps COD case was
    rewritten.
- **Suites:**
  - Laravel 858 passed, 2 skipped, 0 failures (5,395 assertions);
  - frontend 478 passed;
  - build clean.
  - No migration.
- **Known, pre-existing:** two TS errors in
  `AdminRiderCashReconciliation.tsx` (`discrepancies.*` possibly undefined)
  predate this change.

## Rider trip status page: stage by stage after accepting (2026-11-08)

- New page `/rider/deliveries/:id/status` (`RiderTripStatus`). Accepting on
  the offer page opens it. The map's "Orders" button opens it while a trip
  is active.
- **Header:**
  - order number, distance, Group Order, restaurant count and one tourist
    destination;
  - status (In Progress, Delivered or Cancelled);
  - "Pickup at" and "Deliver to".
- **Stages** (`features/rider/trip-steps.ts`, derived from server state only):
  1. **Order Accepted**, with the accepted time.
  2. **Pickup at Restaurants**: one row per restaurant with its food photo
     (falling back to the restaurant logo). The current stop's button goes
     Confirm Arrival → Confirm Pick Up → Picked Up (with time). Other stops
     are disabled with the reason: route order, too far, not ready, or
     waiting for payment. COD shows a "Cash received" step for the
     purchasing cash.
  3. **In Transit**: "I've Arrived".
  4. **Confirm Delivery**: take a photo (camera), preview it, then
     **Confirm Delivered**. It is locked until arrival (status, or GPS
     within the drop-off geofence).
- **Footer:** Rider Earnings / Customer Tip / Delivery Fee; Contact Tourist
  (`tel:`) and View on Map.
- **One set of actions:** the page has no actions of its own. It uses the
  same `RiderActiveTripContext` actions and endpoints as the map, so the
  server still enforces:
  - route order;
  - the pickup radius;
  - the restaurant being ready;
  - COD "Payment received";
  - the 50 m photo proof.
- **Backend:** `RiderOfferPresenter::assignedExtras` adds `assigned_at`,
  `rider_earnings`, `customer_name`, `customer_phone` and `order_status`.
  Only the assigned rider's offer response carries them; other riders never
  get them.
- **Tests:**
  - `RiderDeliveryOfferTest` +1 (assigned extras, and none for other
    riders);
  - `rider-trip-status.test.tsx` (9);
  - the offer-accept test now expects the status page.
- **Suites:**
  - Laravel 853 passed, 2 skipped, 0 failures (5,356 assertions);
  - frontend 475 passed;
  - build clean.

## Rider UI: offer popup redesign, bottom bar spacing, Available Deliveries back loop (2026-11-08)

- **Offer popup** (`RiderDeliveryRequestAlert`) was rebuilt as a white bottom card:
  - a "New Delivery Offer" pill and an `hh:mm:ss` countdown pill;
  - food photo, restaurant name, address and distance, and the tourist
    location;
  - chips for items, Group Order and COD (or Paid online);
  - a "Pickup: N min • Drop-off: N min" bar; tapping it shows the order
    number, items, food subtotal and payout;
  - outlined Decline and filled Accept buttons.
  The countdown auto-decline and the Accept/Decline handlers are unchanged.
- **Offer data** (`RiderDispatchController::offerCardFacts`, additive) adds
  `image`, `items_count`, `payment_method`, `is_cod`, `is_group`,
  `pickup_minutes` and `dropoff_minutes`:
  - pickup minutes = the rider's distance to the first pickup at
    `delivery.sequential.offer_eta_speed_kmh` (default 25 km/h), an estimate
    only;
  - drop-off minutes = the stored route duration.
- **Rider bottom bar** sits 24 px + 20 px + the safe area above the screen
  edge (`.rider-bottom-bar`). An arbitrary Tailwind calc/env class
  compiled to nothing and pushed the bar off screen; plain CSS replaced it.
  The map buttons and Start are measured to sit 8 px above the Rider Status
  panel (`useAboveRiderStatus`, CSS fallback).
- **Back loop fixed:** the Available Deliveries Back button went one step
  back in history, and the offer page's "Available deliveries" link opened
  the list as a new page, so the two bounced between each other. The list's
  Back now goes to the Live Map, and the offer page's links replace the
  offer page in history.
- **Tests:**
  - `SequentialDispatchTest` +1 (offer card facts);
  - popup tests rewritten for the new layout (9);
  - `rider-dispatch-notification` updated;
  - +2 back-loop tests;
  - `rider-controls-above-status` (3).
- **Suites:**
  - Laravel 852 passed, 2 skipped, 0 failures (5,347 assertions);
  - frontend 466 passed;
  - build clean.

## Popular food by ratings + sales; dispatch manual board (Stage 3) (2026-11-08)

### Stage D: ratings + sales rank "Popular" food

- The tourist Food page's default "Popular" sort uses
  `offerings.popularity_score`: a Bayesian food rating plus log sales.
  - A single 5-star review can't jump to the top.
  - The bestseller flag is now a tie-breaker.
- The score is updated:
  - when a review is saved, approved or deleted (`ReviewObserver`);
  - every 10 minutes (`food:recompute-popularity`).
- Migration `2026_11_08_000003` was applied and verified with
  `SHOW CREATE TABLE`. Details: `docs/rider-trip-flow-plan.md`, Stage D
  record.

### Stage E: dispatch Stage 3, the manual board

- During targeted offers a delivery is off Available Deliveries, and other
  riders' claims are refused server-side.
- After 4 offers it is on the board for every rider in range, sorted
  nearest first by distance to the first pickup.
- Card line: "0.8 km to first pickup · Restaurant C · 3 items · 2 pickup
  stops".
- Won offers leave the board at once (D3); the offer page still explains.
- Details: `docs/dispatch-escalation-plan.md` §8.

### Tests

- New:
  - `FoodPopularityRankingTest` (7);
  - `SequentialDispatchTest` +5;
  - `board-summary-line.test.ts` (3) plus one card assertion.
- Reconciled: 2 `RiderDeliveryOfferTest` board assertions (decision D3).
- Suites:
  - Laravel 851 passed, 2 skipped (known environment skips), 0 failures (5,337 assertions);
  - frontend 457 passed;
  - build clean.

## Fix: rider map not centred on the rider (2026-11-08)

* Symptoms: the rider map didn't focus on the rider, and the marker sat low
  on the screen instead of in the centre.
* Causes:
  * The map started on a hard-coded Bansud point and treated it as a real
    location.
  * The first GPS fix only panned, staying at zoom 12.
  * Following ignored movements under 150 m.
  * GPS errors were silent.
  * The `fixed inset-0` container spans the area behind mobile browser bars
    while Leaflet kept a stale size, so its "centre" was below the middle of
    the visible screen.
* Fix:
  * New `RiderMapFollow` (replaces `RecenterMap`):
    * no focusing until a real location exists (device GPS, else the rider's
      last saved server location);
    * the first fix zooms to street level (17) on the rider;
    * it then follows as the rider moves, with a 5 m threshold;
    * dragging pauses following;
    * a "Center map on my location" button, or going online, re-centres and
      resumes.
  * Leaflet is re-measured (`invalidateSize`) before every focus and on
    visual-viewport resize or rotation.
  * The map container is sized to `100dvh`.
  * GPS errors show a hint ("Location access is blocked…").
* Tests: `rider-map-follow.test.tsx` (6). Frontend: 422 passed. Build clean.
* Follow-up (same day): zooming (scroll wheel, pinch, double-tap) zoomed
  around the cursor or finger, pushing the marker left or right.
  * While following, these now zoom around the map centre (Leaflet
    `scrollWheelZoom`/`touchZoom`/`doubleClickZoom = 'center'`), and the map
    snaps the rider back to the exact centre on `zoomend`.
  * While exploring (after a drag), zoom behaves normally.
  * Tests: +3 (9 total).


## Dispatch & Offer Escalation — Stage 2: pickup sequence + sequential 30 s offers (2026-11-07)

* Stage 1 approved; all recommendations D1–D10 accepted. Full record:
  `docs/dispatch-escalation-plan.md` §7.
* **Audit defect fixed first:** a cancelled order can no longer be accepted.
  * Tourist cancel locks the delivery and order, is refused after rider
    acceptance, and withdraws all offers.
  * The ping-accept path refuses cancelled or non-dispatchable orders under
    its lock.
* Pickup sequence:
  * farthest from the tourist first (OSRM with fallback), planned before
    dispatch;
  * the delivery's pickup point becomes stop 1;
  * `routeStops` follows the planned order.
* Food dispatch:
  * one nearest eligible rider at a time, **30 s** server timer (product
    decision), at most 4 attempts, never the same rider twice;
  * then the manual board;
  * new `dispatch:process-offer-timeouts` worker every 5 s, which also keeps
    the 60-minute deadline;
  * transport keeps the wave.
* Review page: no visible timer (product decision). A heartbeat renews the
  hold every 30 s while open.
* Migration `2026_11_07_000003_add_sequential_dispatch_columns` applied to
  dev MySQL and verified: SHOW CREATE TABLE; FK probe 1452; repeat rider
  1062; rolled back.
* Tests:
  * `SequentialDispatchTest` (14), deadline expiry (+2), heartbeat (+1);
  * 7 dispatch suites reconciled to the approved rules (annotated in each
    test).
* Laravel: 829 passed, 2 skipped (known environment skips), 0 failures (5,188 assertions). Frontend: 416 passed. Build clean.


## Dispatch & Offer Escalation — Stage 1 audit (2026-11-07)

* Audit and transition plan only, in `docs/dispatch-escalation-plan.md`. No
  dispatch, payment or schema code changed.
* Gaps found:
  * offers fan out to 5 riders at once for 120 s;
  * timeouts advance only when riders poll;
  * timed-out riders are re-offered;
  * pickup stops are ordered by preparation time and seeded after
    acceptance;
  * the 60-minute deadline fails the dispatch but does not cancel or refund
    the order (a documented decision);
  * the existing refund processor already supports partial amounts.
* **Confirmed defect** (temporary probe test, since deleted): after a tourist
  cancels a single-restaurant order, a pending ping can still be accepted
  (HTTP 200, rider assigned). `cancelOrder` doesn't withdraw offers, and ping
  accept doesn't re-check order status. Fix scheduled at the start of
  Stage 4.
* 10 decisions (D1–D10) await product-owner review before Stage 2.


## Rider offers: "already accepted" status + exclusive review hold (2026-11-07)

* Product rules:
  * an offer another rider accepted can't be accepted and shows "Already
    accepted by another rider";
  * while one rider reviews an offer, other riders can neither view nor
    accept it. The reviewer accepts or finds another offer.
* Migration `2026_11_07_000002_add_offer_review_hold_to_deliveries`:
  * adds `deliveries.review_rider_id` (FK users, ON DELETE SET NULL) and
    `review_expires_at`;
  * applied to dev MySQL with `--path`;
  * verified with SHOW CREATE TABLE and a live FK probe (1452 rejected,
    valid write ok), all rolled back.
* `OfferReviewService` handles acquire and release under the delivery row
  lock: 90 s, one hold per rider, re-opening doesn't extend, holds lapse on
  their own.
* Both accept paths (`NearestRiderService` ping accept and direct claim)
  refuse when another rider holds the review. That check is inside the
  existing delivery lock, returns 409, and leaves the blocked rider's ping
  pending. A successful assignment clears the hold.
  * Targeted guard; the dispatch engine is otherwise unchanged
    (AGENTS.md §16).
* API:
  * `POST` and `DELETE /rider/deliveries/{id}/review`;
  * `/offer` and `/pending` report `availability`: available, reviewing,
    taken or mine;
  * recently taken offers (last 10 minutes, pinged or within 25 km) stay
    listed with no customer details.
* UI:
  * opening an offer claims the hold, with a "Reserved for you · m:ss left
    to decide" countdown;
  * Accept; "Find other offers" (or Decline for pings) releases the hold,
    and leaving the page also releases it;
  * when time runs out, Accept is replaced by "Review again" / "Find other
    offers";
  * other riders see inert "Being reviewed by another rider" or "Accepted
    by another rider" cards and a "Check again" option;
  * the list polls every 10 s.
* Tests:
  * `RiderDeliveryOfferTest`: 13 total, 6 new — taken race, recent-nearby
    limit, exclusive hold with list/offer/accept refusal, ping blocked then
    accepted after release, release and expiry, one hold per rider, and no
    extension.
  * Frontend: `rider-deliveries-pending.test.tsx` (11).
* Docs: business-rules/rider-dispatch.md §6.
* Laravel: 812 passed, 2 skipped, 1 timing flake (`PreparationPredictionTest` dispatch-time assertion off by 1 s across a second boundary; passes 3/3 when rerun; unrelated code). Frontend: 415 passed. Build clean.


## Fix: rider tab 401/403 after a session change in another tab (2026-11-07)

* Symptom: the rider console showed `401` on `/rider/map/location`, then
  `403` on `/rider/deliveries/6/purchases` and `/pickup-stops`.
* DB check: delivery 6 belongs to rider #8 and has been at `arrived_pickup`
  since 2026-10-30. The 403s came from the ownership check in
  `RiderPurchasingController` and `RiderPickupStopController`, which is
  correct behaviour.
* Cause (frontend):
  * The bearer token sits in localStorage, which every tab shares, and the
    API client reads it on every request.
  * When another tab logged out, the rider tab's location polls returned
    401. When that tab signed in as another account, the rider tab sent the
    new token.
  * Meanwhile the rider tab still held rider #8 in memory and delivery 6 in
    the React Query cache (failed queries keep their last data, and nothing
    cleared the cache when the account changed). It requested delivery 6 as
    the wrong account, so the server returned 403.
  * No data leaked, because the server refused every request.
* Fix (`app/providers.tsx`):
  * a `storage` listener on `auth_token` refetches `/user`, so a tab follows
    logouts and sign-ins made in other tabs;
  * an auth-store subscription clears the query cache on logout, and resets
    and refetches it when the account changes.
* Tests: `auth-cross-tab-session.test.tsx` (3). The two cross-tab tests fail
  without the fix and pass with it. The existing 401 and revalidation suites
  still pass.
* Frontend: 405 passed. Laravel: 800 passed, 2 skipped, 0 failures.


## Fix: random 500 "no such table: businesses" under XAMPP Apache (2026-11-07)

* Symptom: `/api/tourist/stays`, `/api/tourist/for-you` and other endpoints
  sometimes answered 500 through the Vite proxy. The log showed the
  **sqlite** connection on `database/database.sqlite` (58 occurrences over
  time), although `.env` says mysql.
* Cause: the frontend proxies to XAMPP Apache (mod_php, mpm_winnt, threaded;
  see `frontend/vite.config.ts`). Laravel loaded `.env` with putenv()/getenv(),
  which share one process environment across Apache threads and are not
  thread-safe. Concurrent requests could miss `DB_CONNECTION`, and
  `config/database.php` then fell back to its default `sqlite`.
* Fix: `bootstrap/app.php` calls `Env::disablePutenv()` only when
  `PHP_SAPI === 'apache2handler'` on Windows. `.env` values stay in the
  per-request `$_ENV`/`$_SERVER`. CLI, tests and production are unchanged,
  and no app code uses getenv() directly.
* Verified with a burst of 60 concurrent requests to /tourist/stays and
  /tourist/for-you through Apache:

  | Run | 200 | 500 | New sqlite log errors |
  | --- | --- | --- | --- |
  | Without the fix | 56 | 4 | 8 |
  | With the fix | 60 | 0 | 0 |
  | With the fix, 100-request burst | 100 | 0 | 0 |

  Laravel suite: 800 passed, 2 skipped (known environment skips), 0 failures.

## Ride Chat Backend — assignment-scoped text messaging (2026-11-28)

* Added private text conversations per accepted transport-ride rider
  assignment. The conversation is created in the existing assignment
  transaction; replacement assignments supersede the prior conversation.
* Added tourist and assigned-rider HTTP APIs for conversation summaries,
  paged messages, sending, and read receipts. Messages remain writable until
  ride completion/cancellation; the tourist retains read-only history, and a
  superseded rider loses access. Food-order chat is unchanged.
* Migration: covered by Laravel `RefreshDatabase` feature tests. No production
  MySQL migration or live-schema verification was performed.
* Realtime delivery, tourist/rider chat UI, and voice calling remain deferred.
  HTTP is the current recovery path.
* Tests: focused chat/acceptance/open-claim suites — 34 passed (146
  assertions). Full Laravel suite — 1,588 passed, 10,906 assertions, 0
  failures, 2 skipped. The skips are existing SQLite incompatibilities:
  Haversine SQL functions and `HAVING` on non-aggregate queries.
