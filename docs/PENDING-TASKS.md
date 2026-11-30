# Pending tasks (as of 2026-11-30)

Everything still open from the registration, SMS, address-form and UI work.
Nothing below is approved to start: each item waits for an explicit go.

**State of the code:** all of this work is **uncommitted** on branch
`feature/tourist-map-panel-nav-payments`. Nothing has been deployed. Committing,
deploying and production migrations each need separate approval.

Related records: `docs/EMAIL-OTP.md` (registration, SMS and address form),
`docs/DESIGN_SYSTEM.md` (the current, outdated design doc).

---

## 1. Stage 7: browser tests T2 and T3 (next up)

Tested on the current code, including the new address form. Local only;
keep the test accounts; never paste codes into chat.

- [ ] **T2, business owner:** `+tt-owner` alias of the sender Gmail, first test
      number, the new address fields (Street/Sitio/Purok required, ZIP
      optional), all three ID photos, email code, SMS code. Expected:
      the account status page, and no account until both codes are right.
- [ ] **T3, rider + SMS expiry:** `+tt-rider` alias, a **different** number not
      on any account (a rider number must be unique across all accounts).
      Verify the email, send the SMS, wait until it expires (5 minutes),
      check the old code is refused, resend, verify, finish before the email
      code's 10 minutes run out. Expected: the rider onboarding page.
- **SMS codes locally** are written to `storage/logs/sms.log` (newest line at
  the bottom), not sent to a phone.
- **Watcher:** a read-only watcher script (`stage7_watch_v2.php`) lived in the
  session's temp folder and may be gone; ask for it to be recreated before
  the tests.
- Already passed earlier: mail failure (503), tourist sign-ups, lockout after 5
  wrong codes, resend replacing the code.

## 2. Stage 8: Sanctum tokens (not started)

- [ ] Token storage and expiry.
- [ ] Revocation (decision P4): a password reset revokes all tokens; a password
      change revokes the others and keeps the current one.

## 3. Stage 10: OTP limits, login lockout, OTP passwords (not started)

- [ ] Merge `RegistrationEmailCodeService` and `MobileVerificationCodeService`
      into one purpose-based code service (audit first, no blind rewrite).
- [ ] **S9-3 (High):** count wrong guesses atomically (`Cache::increment` or a
      lock in `verify()`); parallel guesses can currently pass the 5-try limit.
- [ ] Login: 3 wrong attempts → 15-minute lockout, per-IP limits, no permanent
      disable, no account enumeration.
- [ ] Forgot password and change password by OTP.
- Decisions already made:
  - P1: forgot-password OTP works during a login lockout; a successful reset
    clears it; no passwordless login.
  - P2: same reply for registered and unregistered emails.
  - P3: unverified accounts get no recovery OTP; admin-assisted identity check
    instead; never auto-verify.
  - P4: Stage 8 owns token revocation.
  - P5: remove the legacy web forgot/reset POST routes after confirming no
    callers.
  - P6: staff and admin recovery move to OTP; nobody sees or sets plaintext
    passwords.

## 4. Stage 9 SMS: before production

Stage 9 and its follow-up (S9-1, S9-2, F1, F2) are built and tested locally,
but **not production-ready**.

**Must do:**

- [ ] **Real PhilSMS test:** approved sender ID (2–3 days), credits, token in
      `.env` (never in chat), a real delivery test.
- [ ] **Confirm real billing (S9-11):** price per SMS, multi-part messages,
      whether failed sends are charged. The app assumes ₱0.35, one part, and
      free failures.
- [ ] **H2, budget drain:** 30 SMS/hour × 24 h exceeds the monthly budget
      (~857 SMS), and the per-email limit is bypassed by Gmail "+" aliases and
      catch-all domains. Add a daily overall cap tied to the budget, alerts,
      and consider a CAPTCHA before the SMS step.
- [ ] **M1, proxy trust:** `trustProxies(at: '*')` trusts whatever connects
      directly. Confirm the VPS proxy layout, list the real proxy IPs, and make
      sure the backend is not reachable directly. Otherwise every per-IP limit
      can be faked (or becomes one shared limit behind a CDN).

**Should do:**

- [ ] M2: profile screens reveal whether a number is registered (rider: any
      account) and are not rate-limited. Add a rate limit and a generic message,
      or require SMS re-verification first.
- [ ] M3 / S9-4: anyone can use up a victim email's 5 codes a day, or a victim
      number's SMS and lockout. Make limits depend on more than the target.
- [ ] M4: the hourly cap itself can be used to block sign-ups for an hour.
- [ ] S9-5 (L1): budget check and record under one lock (small overspend).
- [ ] S9-6 (L2): use a keyed HMAC instead of plain SHA-256 for numbers in
      `sms_messages` and cache keys, and stop storing the plain number in the
      email-to-number tie.
- [ ] S9-7 (L3): make the resend lock last longer than the PhilSMS timeout
      (now both 10 s; a slow reply can send two SMS).
- [ ] S9-8 (L4): don't send a new SMS when the old SMS code is still valid.
- [ ] S9-9: don't reveal at the SMS step whether a number is registered.
- [ ] S9-10: notify an admin about spending (warnings only go to the log);
      admin spending screen (M2b).
- [ ] L5: decide whether `/register` must always require the email-to-number
      tie (today only when one exists).
- [ ] L6: re-check the D3 duplicate rule when an admin changes an account's
      role; decide whether a rider's number is protected from other roles.
- [ ] L7: tourist and rider profiles can remove a number that registration
      required.
- [ ] L8–L10: clearer message when details change within the email cooldown;
      throttle refused-SMS log rows; remove `mobile_verified_at` from
      `UserProfile` fillable.
- [ ] M3 (feature): re-verify a changed mobile number by SMS (deferred).
- [ ] Tests still missing: real parallel requests (guesses, tie, hourly cap,
      budget), MySQL instead of SQLite for cache behaviour, faked
      `X-Forwarded-For`, slow provider double send.

**Deployment checklist (when approved):** migrations
`2026_11_29_000003_create_sms_messages_table` and
`2026_11_29_000004_add_mobile_verified_at_to_user_profiles`; SMS settings in
`.env` (`SMS_DRIVER=philsms`, token, sender ID, budget, cost,
`SMS_HOURLY_CAP`); deploy frontend and backend together; clear and rebuild the
config cache. Never mark existing VPS accounts as verified in bulk, the way
the (now neutralized) migration `2026_11_29_000002` once did locally (D2).

## 5. Address form follow-ups

The shared address form (business owner and rider) is built. Open:

- [ ] **ZIP codes:** none in the database, so ZIP is typed by hand. Supply a
      verified PHLPost list for the 7 towns to enable auto-fill.
- [ ] **Barangay data:** counts not checked against the official list (Bansud 13,
      Bongabong 36, Bulalacao 15, Gloria 27, Mansalay 17, Pinamalayan 37,
      Roxas 21). Bulalacao and Roxas each have a plain "Poblacion" next to
      named "(Pob.)" barangays (from `BarangaySeeder`); Roxas may have one
      too many. No records were changed.
- [ ] Only one province (Oriental Mindoro) exists; a provinces table is needed
      if coverage grows.
- Decided: tourists have no address at sign-up; house number and street stay
  together in `house_no_street`.

## 6. UI/UX consistency (awaiting decisions)

The audit and proposal were delivered; nothing was changed. Before P1 starts,
five decisions are needed:

1. Colours: `#2E8B57` for accents and `#246F46` for text and buttons (AA), gold
   `#FFD700` as an accent only?
2. Switch the whole app from Figtree to Poppins?
3. Remove the global CSS overrides gradually (recommended) or at once?
4. Browser checks: add Playwright as a dev dependency for screenshots, or
   check pages by hand?
5. Start with P1 (tokens, font, design doc, shared components, sign-up
   pages)?

Phases after approval: P1 Foundation, P2 Shells and navigation, P3 Tourism
Office (Bansud and municipal), P4 Business owner, P5 Rider, P6 Tourist,
P7 Cleanup (overrides, unused layouts, `alert()`/`confirm()`, doc rewrite).

## 7. Separate issues (not part of any stage yet)

- [ ] Business owner `PUT /api/business-owner/profile` and `/account-settings`
      change the email with no duplicate check and without clearing
      `email_verified_at`.
- [ ] 88 frontend TypeScript errors that `npm run build` (vite only) does not
      catch.
- [ ] Orphan `personal_access_tokens` for deleted test users 17, 18 and 19
      (clean up only if asked).
- [ ] Four local migrations still pending, unrelated to this work:
      `2026_11_28_000004_add_cafe_business_category`,
      `2026_11_28_000005_move_cafes_from_restaurant_to_cafe`,
      `2026_11_28_000006_add_municipality_to_sos_alerts`,
      `2026_11_29_000001_create_ride_chat_tables`.

## Standing decisions to keep

- **D1:** legacy web registration routes are deleted.
- **D2:** never mark accounts email- or mobile-verified without proof; any
  verification-status change needs an auditable list and separate approval.
- **D3:** mobile unique within role for tourists and business owners, across
  all accounts for riders; stored as `09XXXXXXXXX`; no unique index until
  existing duplicates are reviewed; never auto-modify duplicate accounts.
- Never log, store or paste OTPs or passwords.
