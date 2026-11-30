# Rider onboarding: vehicle, plate and driver's license — audit and plan (2026-11-30)

Status: **audit only. Nothing built.** Waiting for decisions R1–R12 and a "go" per phase.

## 1. What exists today (verified in code)

**Flow.** `/rider/onboarding` → `frontend/src/features/onboarding/pages/RiderOnboardingPage.tsx`
(645 lines). The application is one page in two parts: **Vehicle** (services, vehicle type, plate,
year, make, model, license number and expiry) and **Documents** (uploads). It is submitted to
`POST /api/rider/onboarding/application` →
`App\Http\Controllers\Rider\RiderOnboardingController::submitApplication` →
`App\Services\RiderOnboardingService::submitApplication`. After that, the Tourism Office verifies or
returns the requirements (`verifyRequirements` / `returnRequirements`, reason required), then
the interview and training are scheduled automatically, and the final approval is per service.

**Already correct:**
- All five vehicles are shown as chips: motorcycle, tricycle, car, van, bicycle (`RideVehicles::RIDER_VEHICLES`).
- Bicycle = food delivery only, enforced **on both sides**. The frontend disables ride-hailing and
  explains why; the backend validator refuses `transport` for a bicycle. Dispatch also checks it
  (`RideVehicles::RIDE_HAILING`, `canRideHail`).
- A bicycle needs no plate, license or OR/CR (validator and `missingDocuments()`).
- License expiry must be after today (validator).
- Documents are stored on the **private `local` disk** (`riders/{id}/…`). They are served only by
  `VerificationDocumentController::rider`: the rider themselves, the Bansud office, or the
  municipal office covering the rider. The response is `no-store` and `nosniff`. There are no public URLs.
- The office sees vehicle and license data and missing documents
  (`OnboardingOfficeController::applicant`), and can verify or return with a reason.

**Missing or weak:**

| Area | Today |
|---|---|
| Plate | Any `[A-Za-z0-9- ]{1,20}`, uppercased. No LTO formats, no duplicate check, original value not kept. |
| Vehicle info | No engine CC, color, chassis number, fuel type, registration status or expiry, vehicle photo. Make and model are free text and optional. |
| OR/CR | One combined `or_cr_image` upload. The `or_cr_number` column exists but is unused. |
| Bicycle | No make, model, color, frame or serial number, or photo. |
| License | Number is any string up to 30 characters. No name. No format check. |
| OCR / image quality | None in onboarding. |
| Office review | No extracted data, discrepancy list or OCR status. |

**Data.** One vehicle per rider, in columns on `rider_details`. Dev database: 3 rider rows,
0 plates stored, so no duplicates.

## 2. OCR: what can be used

- Tesseract **5.5.3 is installed** on this machine (`C:\Program Files\Tesseract-OCR`) with only
  the `eng` language. `thiagoalessio/tesseract_ocr` is in `composer.json`.
- `App\Services\OcrService` and `DocumentOcrController` (`POST /api/documents/extract`) already exist.
- **Existing bug:** `OcrService` asks for `eng+fil`, and `fil` is not installed. Tesseract
  answers `Failed loading language 'fil'`, so this service is unreliable here. It should not be
  reused as is.
- Everything can run **locally**: Tesseract plus GD image checks (sharpness from the variance
  of edges, glare from the share of blown-out pixels, minimum size). No external OCR service.
- **Deployment dependency:** the VPS needs Tesseract installed. If it is missing, OCR status
  becomes "unavailable → manual review", never an approval.
- **Limits:** Tesseract with only English, on phone photos of a laminated card, will often read
  partially. OCR here only **helps the office review**. It never proves a license is genuine.

## 3. Plate formats: what the sources say

| Format | Example | Used for | Source |
|---|---|---|---|
| `LLL DDDD` (3 letters, 4 digits) | ABC 1234 | 4-wheel vehicles, current series | [Wikipedia: Vehicle registration plates of the Philippines](https://en.wikipedia.org/wiki/Vehicle_registration_plates_of_the_Philippines) |
| `LLL DDD` (3 letters, 3 digits) | ABC 123 | 4-wheel vehicles, older series, still on the road | same |
| `DDD LLL` (3 digits, 3 letters) | 123 ABC | Motorcycle and tricycle, 2020 series | **[LTO MC 2020-2218](https://lto.gov.ph/wp-content/uploads/2023/10/MC_2020_2218.pdf)** (official) |
| `L DDD LL`, `LL DDD L` | A 123 BC, AB 123 C | Motorcycle, other arrangements | Wikipedia (not confirmed by an LTO issuance) |
| MV File Number on temporary plates | (agency code + digits) | New vehicles without a plate yet | [LTO VDM-2024-2721 guidance](https://www.topgear.com.ph/news/motoring-news/lto-temporary-improvised-license-plates-2024-guidelines-a2578-20240822) |

Open questions:
- An LTO issuance dated 15 Apr 2026 about certain motorcycle plate formats appears in the
  [LTO issuances list](https://lto.gov.ph/issuances/), but its content was not found.
- RA 12209 (2025) reportedly changes the motorcycle plate format. Not confirmed.
- **The motorcycle formats need confirmation before strict validation.**

Format validity never proves registration.

## 4. Driver's license number: what the sources say

- Printed as **`L##-##-######`** (1 letter, 2 digits, 2 digits, 6 digits), e.g. `N01-23-456789`.
  That is 11 characters without dashes
  ([Top Gear license explainer](https://www.topgear.com.ph/features/feature-articles/lto-drivers-license-explainer-a4682-20230731-lfrm),
  [LTMS portal sample](https://ltmsportals.ph/)).
- No check digit is documented, so a well-formed number **cannot be proven real**.
- Older license formats and student permits: not researched or confirmed.
- The LTO Client ID (15 digits) is a different number and must not be accepted as the license number.

## 5. Plan (each phase: targeted tests, full suites, browser check desktop and mobile, then review)

| Phase | Scope |
|---|---|
| **A. Vehicle details and plate** | Selection cards for all 5 vehicles with the eligibility table. Brand (searchable list plus "Other", flagged for review), model, CC (motorized), year, color, fuel type, chassis number, registration status and expiry, vehicle photo. Bicycle: make, model, color, optional frame or serial number, photo. Structured plate input: normalize spaces and case, check the formats confirmed in R1, keep the original value, duplicate check per R6. Separate OR and CR uploads (existing `or_cr_image` kept for riders who already applied). Same rules in a shared PHP class and a mirrored TS module. Office view shows all of it. Additive migration on `rider_details`. |
| **B. Driver's license check** | Full name on the license plus number (`L##-##-######`) and expiry. Upload: front and back (existing). Local image-quality check (size, sharpness, glare). Local Tesseract OCR on the front. Extracted name, number and expiry are compared with what the rider entered (normalized for comparison only; originals kept; nothing overwritten). Result stored as an OCR status, confidence, matched and conflicting fields. Office panel: image, entered values, extracted values, matches and conflicts, status, approve or return with a reason. OCR failure is never an approval. |
| **C. OR/CR comparison (optional)** | The same idea for OR/CR: extract brand, model, year, CC, plate and chassis, and flag differences for the office. Lower accuracy expected (dense forms). Only if wanted. |

Not touched: tourist, owner and admin registration, the email and mobile codes, payments,
commissions, delivery and ride calculations. No rider records or documents are deleted.

## 6. Decisions needed

| # | Question | Recommendation |
|---|---|---|
| R1 | Which plate formats to accept? | 4-wheel `ABC 1234` and `ABC 123`; motorcycle/tricycle `123 ABC`. Accept `A 123 BC` and `AB 123 C` only if you confirm they're valid. Anything else is refused with a clear message. |
| R2 | New vehicles still without a plate (temporary plate / MV File Number)? | Allow "No plate yet" with the MV File Number, flagged for office review. Never treat it as verified. |
| R3 | Tricycle: is an LGU franchise (MTOP) required? | Not in this task unless you confirm it's a TrackTour rule. Don't invent it. |
| R4 | Bicycle: is a photo required? | Photo required; make, model and color required; frame or serial number optional. |
| R5 | Separate OR and CR uploads? | Yes for new applications. Riders who already sent one combined file keep it valid. |
| R6 | Duplicate plate | Refuse if another active or pending rider has the same normalized plate; the office can override with a reason. |
| R7 | License image unreadable | Image-quality failures (blur, glare, too small) must be re-uploaded. If OCR can't read the number after **2** clear uploads, allow submission flagged "manual review". Fully blocking would stop riders whenever Tesseract fails. |
| R8 | License name vs account name | Compare the name read from the license with both the entered license name and the account name; differences are flagged, not blocked. |
| R9 | Brand and model list | A curated list of brands common in the Philippines, with models free text (plus suggestions), and "Other" flagged. A full official model catalogue doesn't exist in the app. |
| R10 | CC required? | Required for motorized vehicles, never for a bicycle. Checked against OR/CR in Phase C, or by the office. |
| R11 | Tesseract on the VPS | Install `tesseract-ocr` (and only `eng`) on the server before Phase B is deployed. |
| R12 | Fix the existing `eng+fil` OCR bug? | Yes, separately and small: use `eng` unless `fil` is installed. |

## 7. Phase A checkpoint (2026-11-30): built, not committed, not deployed

Decisions as accepted: R1 (no invented formats; normalize, keep the original, refuse only
clearly invalid plates, flag unrecognized formats; MC 2020-2218 `123AAA` is the only official
pattern), R2 revised (only a *registered* vehicle awaiting its physical plate may apply with
an MV File or conduction sticker number plus a temporary-plate photo; activated only after the
Tourism Office verifies OR/CR and the temporary plate), R3 (no MTOP), R4 revised by the
product owner (a bicycle needs only a photo: no brand, model, color or serial number),
R5, R6 (office override with a reason, audit record), R9, R10.

Registration policy: no motorized vehicle is activated without a valid registration.
Registration in process or expired: the rider may apply and train, but every activation
path refuses (onboarding final decision, quick approve, admin rider approve, admin account
approve, municipal rider approve/reactivate). The rider updates the registration from the
application page. Applications from the earlier form have no blocker (unchanged).

Database: one additive migration, `2026_11_30_000005_add_vehicle_details_to_rider_details`
(nullable columns and one index; `down` drops them). Applied only to tests and the scratch
SQLite database. Not on the dev or production database.

Verification: targeted tests, full Laravel suite (1768 passed, 2 skipped), full frontend
suite (170 files, 1217 tests), production build, TypeScript errors at the baseline (88).
Browser check on the scratch database, desktop and mobile: bicycle, registered awaiting
plate, registration in process, office review (flags, blocker, override form), quick
approve refused. Fixed during the check: field messages now clear when the field is
filled; the rider page heading was dark on dark green (an existing bug); the waiting-for-plate
card no longer says the registration is invalid; the office view shows labels, not keys.

Open, not built:
- E-bike classification (LTO AO 2021-039) with manual review: needs a decision.
- Active riders whose registration expires: decided 2026-11-30 as **warn only for now**
  (rider and office warnings, no automatic suspension, no dispatch change). Not built;
  needs a plan and a go. Automatic suspension may be revisited later.
- The admin rider vehicle edit still uses its own plate handling.
- Phase B (R7, R8, R11, R12) and Phase C: not authorized.

Decided 2026-11-30 after the checkpoint: keep the activation blocker in
`AccountModerationService` and `AdminUserController` (outside the original file list) as
part of Phase A.
