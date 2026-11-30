# Email verification

## New accounts: verify first, then the account is created

Tourists, business owners and riders all prove their email **before** any
account data is saved. Until the code is entered, nothing is written to the
database: no `users` row, no profile, no KYC record, and no uploaded ID file.

1. The sign-up form calls `POST /api/auth/registration-code` with `email` and
   `role`. The server checks the address (valid, not already registered, and
   `@gmail.com` for tourists) and emails a 6-digit code.
2. The applicant types the code. `POST /api/auth/registration-code/verify`
   checks it without using it up (the rider form does this inside its Contact
   step).
3. The form sends the full registration to `POST /api/register` with
   `otp_code`. The server uses up the code **before** any write, then creates
   the user, profile and KYC/rider/tourist records in one transaction, with
   `email_verified_at` set, and returns a token. If anything fails, uploaded ID
   files are deleted.

`POST /api/register` is the only way to create an account yourself. The old
session-based web routes (`POST /register`, `register/save-step`,
`register/check-unique`, `register/session-data`) were removed in Stage 3.
`GET /register` still redirects to the app's sign-up page.

Code rules (`App\Services\RegistrationEmailCodeService`):

- six digits, stored hashed in the cache, never returned by the API;
- bound to the email it was sent to: a code for another address is refused;
- expires after 10 minutes and can be used once;
- one email per 60 seconds per address;
- five wrong tries lock that address for 15 minutes (sending, checking and
  registering are all refused), and the live code is discarded;
- a guess only counts while a code is live: guesses against an address with
  no code (never sent, expired or used) are refused without counting, so
  nobody can lock someone else's address before they ask for a code;
- at most 5 codes per address and 20 per IP address per day, on top of the
  per-minute route limit (5 sends, 10 checks) and the 60-second cooldown. A
  cooldown reply sends nothing and does not count;
- `POST /api/register` is limited to 10 requests per minute per IP address;
- a form mistake on `/register` (for example an invalid barangay) does not use
  up the code, because validation runs first;
- if the mail transport fails, the API answers `503` and no code is kept.

On the frontend, once the tourist or business owner form passes its checks,
the person moves to a separate "Check your email" page, `/register/verify`
(`RegisterVerifyPage`), to enter the code. The form details travel there in
memory only (`usePendingRegistration`), never in browser storage. "Change email
or details" goes back to the form with everything restored, including the
password and ID photos. Refreshing or opening the code page directly loses the
details on purpose, and the page asks the person to submit the form again; a
code already received stays valid. The rider sign-up keeps its inline code
step.
`/register?role=rider` redirects to `/register/rider`.

## Mobile verification by SMS (Stage 9)

After the email code, every self-registration proves the mobile number with
an SMS code. Nothing is saved until **both** codes are right.

1. The email code is entered and checked (`/api/auth/registration-code/verify`,
   not used up).
2. `POST /api/auth/registration-mobile-code` with `role`, `email`, the email
   `otp_code` and `mobile_number`. The server sends an SMS only after checking
   the email code again (without using it up) and the number's format and
   uniqueness for the role (D3). This saves money on bots with fake emails.
3. `POST /api/register` needs `otp_code` and `mobile_otp_code`. It checks both
   under both locks and uses up both only when both are right. A wrong SMS code
   never burns the email code, and the reverse. The profile gets
   `mobile_verified_at`.

SMS code rules (`App\Services\MobileVerificationCodeService`): six digits,
stored hashed, valid 5 minutes, single use, bound to the number; one SMS per
60 seconds, at most 3 per hour and 5 per day per number, and 10 per day per IP
(route limit 3 per minute); guesses count only while a code is live; five
wrong guesses lock the number for 15 minutes and discard its code.

The message is `TrackTour code: 123456. Valid for 5 minutes. Do not share this
code.` (plain text, under 160 characters, no link).

**Provider** (`config/sms.php`, `SMS_DRIVER`):

- `philsms`: `POST https://app.philsms.com/api/v3/sms/send` with the Bearer
  token, `recipient` as `639XXXXXXXXX`, `sender_id`, `type: plain`. Needs an
  approved sender ID (2–3 days) and credits.
- `log` (default, local development): writes the SMS to
  `storage/logs/sms.log`, where you can read the code. It refuses to send when
  `APP_ENV=production`.
- `array`: tests.

If the provider fails or the budget is used up, the API answers 503
("Mobile verification is temporarily unavailable"), the number stays
unverified, no account is created, and nothing falls back to email.

**Spending control:** every attempt is stored in `sms_messages` (purpose,
SHA-256 of the number, provider, status, cost; never the text or the code).
Sends stop once this month's estimated spend would pass
`SMS_MONTHLY_BUDGET_PHP` (default 300) at `SMS_COST_PER_SMS_PHP` (default
0.35), and warnings are logged at 70% and 90%.

Existing profiles keep `mobile_verified_at = NULL` and are not blocked from
logging in (M4, following D2). Changing the mobile number from the profile with
a new SMS code is planned for a later stage (M3).

### Stage 9 follow-up (S9-1, S9-2, F1, F2)

**One email code verifies one number (S9-1).** The first SMS ties the email
code to its number (`RegistrationEmailCodeService::bindMobile`, an atomic
`Cache::add`). Another number with the same email code is refused (422 on
`otp_code`: "This email code was already used for a different mobile number…"),
and `/register` refuses a number other than the tied one. A new email code
clears the tie, so changing the number means requesting a new email code; the
rider page's "Change number" / "Use a different number" now start again from
the email code.

Extra limits, on top of the per-number and per-IP ones:

- at most **3 SMS per email address per day** (any number);
- an overall cap of **`SMS_HOURLY_CAP` SMS per hour** (default 30, all users
  together; 0 pauses SMS). It is enforced in `SmsSender` by incrementing first
  and then comparing, so parallel requests cannot all pass. A refused send is
  recorded as `blocked_hourly` in `sms_messages` and answers 429 with
  `retry_after`.

**A changed number is no longer verified (S9-2).** `UserProfile` clears
`mobile_verified_at` on any save that changes the digits (a change of format
only, `+639…` to `09…`, keeps it). Every endpoint that writes a profile number
checks the registration format and the D3 duplicate rule
(`App\Rules\PhilippineMobileNumber`) and stores `09XXXXXXXXX`:

| Endpoint | Rule |
|---|---|
| `PUT /api/tourist/profile` | format; unique among tourists |
| `PUT /api/rider/profile` (`phone`) | format; unique across all accounts |
| `PUT /api/staff/profile` | format (no D3 rule for staff) |
| `POST /api/business-owner/staff`, `PUT /api/business-owner/staff/{staff}` | format |
| `POST /api/admin/municipalities/{m}/admins` | format |
| `ProfileController@update` (not routed) | format; unique among business owners |

An unchanged number passes as is, so older accounts with a legacy or shared
number can still save their other details (D3: never changed automatically).
Profile numbers must be saved through the model: a query-builder update
(`profile()->update([...])`) would skip the event.

**Waits and lockouts (F1, F2).** The rider page treats a 429 as a lockout only
when it answers a code check; a refused send (daily limit, hourly cap) only
holds the Send button. Both show the server's message and its `retry_after`,
formatted with hours for long waits (`formatWait`: `45s`, `15:00`,
`22 h 47 min`). The wrong code that triggers a lock now answers 429 ("Too many
failed attempts…") at once on `/register` (email or SMS code) and on the SMS
step's email check, instead of "invalid or expired".

## Registration rules (Stage 3)

`RegisterRequest` and the three sign-up forms enforce the same rules:

- **Age:** tourist 13 or older; business owner and rider 18 or older. The
  birthdate must be a real date and not in the future. Each form's date picker
  is capped at the latest allowed birthdate.
- **Mobile number:** a Philippine mobile, typed as `09XXXXXXXXX` or
  `+639XXXXXXXXX` (spaces, dashes, dots and brackets allowed). It is stored as
  `09XXXXXXXXX` (`App\Support\PhilippineMobile`).
- **Mobile uniqueness:** riders, across every account. Tourists, only among
  tourist accounts; business owners, only among business owner accounts. So
  one person may hold a tourist and a business account with the same number.
  Stored numbers are compared in normalized form, so `+639…` and `0917 …` count
  as the same number. There is no database unique index yet, because existing
  data has duplicates (2 locally) that must be reviewed first. Existing
  accounts are never changed by these rules.
- Business owner barangays must belong to the chosen municipality (by name);
  rider barangays likewise (by ID).
- **Names:** each word starts with a capital, applied as the person types and
  again on the server ("juan carlos" → "Juan Carlos"). Tourist and business
  owner names may contain letters (including ñ and accents), spaces, hyphens,
  apostrophes and periods; rider names stay letters and spaces only.

The forms check each field as it is typed (react-hook-form `mode: 'onChange'`),
so a problem such as an age under the minimum shows immediately, not only
after the submit button. Required fields have a red `*` after their label
(drawn with CSS, so it is not part of the accessible name) and
`aria-required="true"`, and each form starts with "Fields marked * are
required."

## Sign-up address form (business owner and rider)

Both sign-ups use one component, `PhAddressFields`: Country (Philippines,
fixed), Province, Municipality, Barangay, House No. (optional),
Street/Sitio/Purok (required) and ZIP Code (optional). Tourists have no
address at sign-up.

- Province, municipality and barangay come from the database
  (`GET /api/municipalities` now includes each town's `province`); each list is
  filtered by the one before. Changing the province clears the municipality,
  barangay and ZIP; changing the municipality clears the barangay and ZIP.
- Only "House No., Street/Sitio/Purok" is stored, in `house_no_street`. The
  barangay, municipality and province are their own fields and are never
  copied into it (the old business owner form prepended them, sometimes
  twice). The full address is built for display in one order:
  House No., Street, Barangay, Municipality, Province, ZIP, Philippines.
- **ZIP codes are typed by hand**: the database has no verified ZIP list, so
  nothing is filled in. The server accepts 4 digits or nothing. Auto-fill can
  be added once a verified (PHLPost) list is supplied.
- Riders now send `house_no_street` (required) and `zip_code`; business owners
  keep sending `barangay` by name.

## Drafts never keep passwords or codes

The sign-up and business forms save drafts as you type (browser
`sessionStorage`, plus the server for signed-in users). `password`,
`password_confirmation`, `current_password`, `new_password`,
`new_password_confirmation`, `otp` and `otp_code` are never saved: the shared
draft code strips them before writing, cleans older drafts when they are read,
and scrubs every browser draft when the app starts. `FormDraftController`
strips the same fields on save and on read, as a server-side backstop. It does
not rewrite rows already stored. Any such rows on production need a separately
approved cleanup (none exist locally).

## Accounts created before this change

Migration `2026_11_29_000002_mark_existing_users_email_verified` was
**neutralized** in Stage 3 (decision D2): its `up()` now does nothing. An
account must not be marked verified without evidence that its owner verified
the inbox, so it must not mark anyone verified on the production VPS.

Before it was neutralized, it ran once, on the local development database
only (batch 51), and set `email_verified_at` (to `created_at`) for six
accounts:

| User ID | Role | Notes |
|---|---|---|
| 5 | rider | profile, rider details |
| 7 | business owner | profile, KYC, 3 businesses |
| 8 | rider | profile, rider details |
| 9 | tourist | profile, tourist record |
| 12 | staff (archived) | profile |
| 16 | tourist | profile, tourist record |

The list was reconstructed, not logged. The migration recorded nothing, and
no backup from before it exists. It is based on users whose
`email_verified_at` equals `created_at`, matched against the per-role counts
taken just before it ran (1 business owner, 2 riders, 1 staff, 2 tourists).
Users 1–3 also match, but were made by seeders that set the verified time when
they were created. None of the six had verified an inbox. These local records
were left as they are.

Any future change to verification status must list exactly which accounts it
changes and be approved separately.

## Tourist email change: signed link

Login still refuses a tourist whose `email_verified_at` is empty. After the
change above, that only happens when a tourist changes their email from the
profile. That clears `email_verified_at` and sends a signed verification link
(60 minutes; resend once per 60 seconds through `POST /api/email/verification-link`).
The link is generated on the Laravel API host, so `APP_URL` must be the public
API address. `FRONTEND_URL` is where the browser lands afterwards.

## Authenticated email OTP

`POST /api/email/verification-notification` and
`POST /api/email/verification-otp` remain for a signed-in user whose email is
not yet verified (for example, an account created by staff or an admin). Same
code rules: 10 minutes, one resend per minute, five failures lock for 15
minutes.

## Mail transport

Email delivery uses Laravel's mail transport. To send through your Gmail
account, configure the Laravel environment locally or in the deployment secret
store:

```dotenv
MAIL_MAILER=smtp
MAIL_SCHEME=null
MAIL_HOST=smtp.gmail.com
MAIL_PORT=587
MAIL_ENCRYPTION=tls
MAIL_USERNAME=your-address@gmail.com
MAIL_PASSWORD=your_google_app_password
MAIL_FROM_ADDRESS=your-address@gmail.com
MAIL_FROM_NAME="TrackTour"
```

Create a Google App Password from the Google Account security settings after
enabling 2-Step Verification. Do not use the account's normal password, commit
the App Password, or send it in chat. Restart Laravel workers and clear cached
configuration after changing deployment variables. With `MAIL_MAILER=log`, the
code is written to Laravel's log instead of being sent, which is useful for
local testing.

Email verification and Google Sign-In are separate features. This implementation
does not add Google Sign-In.
