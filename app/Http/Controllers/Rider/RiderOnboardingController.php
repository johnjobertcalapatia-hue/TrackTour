<?php

namespace App\Http\Controllers\Rider;

use App\Exceptions\OnboardingException;
use App\Http\Controllers\Controller;
use App\Models\RiderReview;
use App\Models\RiderTrainingSchedule;
use App\Models\User;
use App\Services\RiderOnboardingService;
use App\Support\RiderVehicleRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The applicant's own onboarding: application, appointment, tracker. */
class RiderOnboardingController extends Controller
{
    public function __construct(private RiderOnboardingService $onboarding) {}

    public function show(Request $request): JsonResponse
    {
        return $this->successResponse($this->payload($request->user()));
    }

    public function submitApplication(Request $request): JsonResponse
    {
        $rider = $request->user();
        $detail = $rider->riderDetail;
        $vehicle = (string) $request->input('vehicle_type');
        // A bicycle (food delivery only) needs no plate, engine CC, driver's license, OR or CR.
        // Anything else (including a missing or unknown type) gets the motorized rules: fail safe.
        $bicycle = $vehicle === 'bicycle';
        $motorized = ! $bicycle;
        // R2 (revised): "no plate yet" = REGISTERED, physical plate not released yet. A
        // registration still in process may apply (no plate needed) but is never activated.
        $noPlate = $motorized && $request->boolean('no_plate_yet');
        $inProcess = $request->input('vehicle_registration_status') === 'in_process';
        $fuel = (string) $request->input('vehicle_fuel_type');
        // Sent with the earlier form: no rider re-uploads only because the form changed (R5).
        $earlierForm = $detail?->application_submitted_at !== null && $detail?->vehicle_form_version === null;
        $hasCombinedOrCr = filled($detail?->or_cr_image) || $request->hasFile('or_cr_image');
        $docRule = fn (string $field, bool $required) => [
            $required && ! filled($detail?->getAttribute($field)) ? 'required' : 'nullable',
            'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:8192',
        ];
        $brands = array_merge(RiderVehicleRules::brandsFor($vehicle), [RiderVehicleRules::OTHER]);

        $validated = $request->validate([
            'requested_services' => ['required', 'array', 'min:1', function (string $attribute, mixed $value, \Closure $fail) use ($vehicle) {
                if (is_array($value) && array_diff($value, RiderVehicleRules::eligibleServices($vehicle)) !== []) {
                    $fail('A bicycle can be used for food delivery only, not ride-hailing.');
                }
            }],
            'requested_services.*' => ['string', Rule::in(RiderOnboardingService::SERVICES)],
            'vehicle_type' => ['required', Rule::in(RiderOnboardingService::VEHICLES)],
            // Brand from the curated list, or "Other" with the brand typed (flagged for review).
            // A bicycle needs no brand, model or color (product owner, 2026-11-30).
            // (Sent for a bicycle anyway, e.g. by an older app: ignored, never stored.)
            'vehicle_make' => $motorized ? ['required', 'string', Rule::in($brands)] : ['nullable'],
            'vehicle_make_other' => $motorized ? ['nullable', 'required_if:vehicle_make,'.RiderVehicleRules::OTHER, 'string', 'max:50', 'regex:/^[\pL\pN][\pL\pN .&\'\/-]*$/u'] : ['nullable'],
            'vehicle_model' => $motorized ? ['required', 'string', 'max:50'] : ['nullable'],
            'vehicle_year' => [$motorized ? 'required' : 'nullable', 'integer', 'between:'.RiderVehicleRules::YEAR_MIN.','.(now()->year + 1)],
            'vehicle_color' => $motorized ? ['required', 'string', 'max:30', 'regex:/^[\pL][\pL \/-]*$/u'] : ['nullable'],
            'vehicle_fuel_type' => [$motorized ? 'required' : 'nullable', Rule::in(array_keys(RiderVehicleRules::FUEL_TYPES))],
            'vehicle_engine_cc' => [$motorized && $fuel !== 'electric' ? 'required' : 'nullable', 'integer', 'between:'.RiderVehicleRules::CC_MIN.','.RiderVehicleRules::CC_MAX],
            'vehicle_chassis_number' => ['nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9\-]+$/'],
            'vehicle_registration_status' => [$motorized ? 'required' : 'nullable', Rule::in(array_keys(RiderVehicleRules::REGISTRATION_STATUSES)), function (string $attribute, mixed $value, \Closure $fail) use ($noPlate) {
                if ($noPlate && $value !== 'registered') {
                    $fail('A vehicle waiting for its physical plate must already be registered. If the registration is not complete, choose "Registration in process".');
                }
            }],
            'vehicle_registration_expiry' => [$motorized && in_array($request->input('vehicle_registration_status'), ['registered', 'expired'], true) ? 'required' : 'nullable', 'date'],
            'no_plate_yet' => ['nullable', 'boolean'],
            // R1: refused only when clearly invalid; an unrecognised format is flagged, not refused.
            'vehicle_plate_number' => [$motorized && ! $noPlate && ! $inProcess ? 'required' : 'nullable', 'string', 'max:30', function (string $attribute, mixed $value, \Closure $fail) use ($motorized, $noPlate) {
                if ($motorized && ! $noPlate && filled($value) && ($problem = RiderVehicleRules::plateProblem((string) $value))) {
                    $fail($problem);
                }
            }],
            // R2: the temporary plate's MV File / conduction sticker number (never a plate).
            'vehicle_temporary_id_type' => [$noPlate ? 'required' : 'nullable', Rule::in(array_keys(RiderVehicleRules::TEMPORARY_ID_TYPES))],
            'vehicle_mv_file_number' => [$noPlate ? 'required' : 'nullable', 'string', 'max:30', function (string $attribute, mixed $value, \Closure $fail) use ($noPlate, $request) {
                if ($noPlate && ($problem = RiderVehicleRules::temporaryIdProblem((string) $request->input('vehicle_temporary_id_type'), (string) $value))) {
                    $fail($problem);
                }
            }],
            'temporary_plate_photo' => [
                $noPlate && ! filled($detail?->temporary_plate_photo) ? 'required' : 'nullable',
                'image', 'mimes:jpg,jpeg,png,webp', 'max:8192',
            ],
            'license_number' => [$motorized ? 'required' : 'nullable', 'string', 'max:30'],
            'license_expiry' => [$motorized ? 'required' : 'nullable', 'date', 'after:today'],
            'drivers_license_front' => $docRule('drivers_license_front', $motorized),
            'drivers_license_back' => $docRule('drivers_license_back', $motorized),
            // R5: separate OR and CR; the combined file of the earlier form is still accepted.
            'or_image' => $docRule('or_image', $motorized && ! $hasCombinedOrCr),
            'cr_image' => $docRule('cr_image', $motorized && ! $hasCombinedOrCr),
            'or_cr_image' => $docRule('or_cr_image', false),
            'vehicle_photo' => [
                ! $earlierForm && ! filled($detail?->vehicle_photo) ? 'required' : 'nullable',
                'image', 'mimes:jpg,jpeg,png,webp', 'max:8192',
            ],
            'nbi_clearance' => $docRule('nbi_clearance', false),
        ], [
            'requested_services.required' => 'Choose at least one rider service.',
            'vehicle_make.required' => 'Choose the brand.',
            'vehicle_make.in' => 'Choose a brand from the list, or choose Other and type it.',
            'vehicle_make_other.required_if' => 'Type the brand.',
            'vehicle_model.required' => 'Enter the model.',
            'vehicle_year.required' => 'Enter the year of manufacture.',
            'vehicle_color.required' => 'Enter the color.',
            'vehicle_color.regex' => 'Use letters only for the color.',
            'vehicle_fuel_type.required' => 'Choose the fuel type.',
            'vehicle_engine_cc.required' => 'Enter the engine displacement (CC) from your OR/CR.',
            'vehicle_engine_cc.between' => 'Enter the engine displacement in CC ('.RiderVehicleRules::CC_MIN.' to '.RiderVehicleRules::CC_MAX.').',
            'vehicle_registration_status.required' => 'Choose the registration status.',
            'vehicle_registration_expiry.required' => 'Enter the registration expiry date from your OR.',
            'vehicle_plate_number.required' => 'Enter the plate number. If your registered vehicle is still waiting for its plate, tick the box below the plate.',
            'vehicle_temporary_id_type.required' => 'Choose MV File Number or conduction sticker number.',
            'temporary_plate_photo.required' => 'Upload a photo of your temporary plate.',
            'license_expiry.after' => 'Your driver\'s license must not be expired.',
            'drivers_license_front.required' => 'Upload the front of your driver\'s license.',
            'drivers_license_back.required' => 'Upload the back of your driver\'s license.',
            'or_image.required' => 'Upload your Official Receipt (OR).',
            'cr_image.required' => 'Upload your Certificate of Registration (CR).',
            'vehicle_photo.required' => $bicycle ? 'Upload a photo of your bicycle.' : 'Upload a photo of your vehicle.',
            'vehicle_photo.image' => 'The vehicle photo must be an image (JPG, PNG or WebP).',
        ]);

        try {
            $this->onboarding->submitApplication($rider, $validated, $request->allFiles());
        } catch (OnboardingException $e) {
            return $this->errorResponse($e->getMessage(), $e->status);
        }

        return $this->successResponse($this->payload($rider->fresh('riderDetail')), 'Application submitted. The Tourism Office will verify your requirements, then schedule your training.');
    }

    /** Registration policy: update the registration while it blocks activation. */
    public function updateRegistration(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'vehicle_registration_status' => ['required', Rule::in(array_keys(RiderVehicleRules::REGISTRATION_STATUSES))],
            'vehicle_registration_expiry' => [in_array($request->input('vehicle_registration_status'), ['registered', 'expired'], true) ? 'required' : 'nullable', 'date'],
            'vehicle_plate_number' => ['nullable', 'string', 'max:30', function (string $attribute, mixed $value, \Closure $fail) {
                if (filled($value) && ($problem = RiderVehicleRules::plateProblem((string) $value))) {
                    $fail($problem);
                }
            }],
            'vehicle_temporary_id_type' => ['nullable', 'required_with:vehicle_mv_file_number', Rule::in(array_keys(RiderVehicleRules::TEMPORARY_ID_TYPES))],
            'vehicle_mv_file_number' => ['nullable', 'string', 'max:30', function (string $attribute, mixed $value, \Closure $fail) use ($request) {
                if (filled($value) && ($problem = RiderVehicleRules::temporaryIdProblem((string) $request->input('vehicle_temporary_id_type'), (string) $value))) {
                    $fail($problem);
                }
            }],
            'or_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:8192'],
            'cr_image' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:8192'],
            'temporary_plate_photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
        ], ['vehicle_registration_expiry.required' => 'Enter the registration expiry date from your OR.']);

        try {
            $this->onboarding->updateRegistration($request->user(), $validated, $request->allFiles());
        } catch (OnboardingException $e) {
            return $this->errorResponse($e->getMessage(), $e->status);
        }

        return $this->successResponse($this->payload($request->user()->fresh('riderDetail')), 'Registration updated. The Tourism Office will check it.');
    }

    public function slots(Request $request): JsonResponse
    {
        $rider = $request->user();
        $municipality = $rider->municipality;
        if (! $municipality) {
            return $this->errorResponse('Set your municipality in your profile first.', 422);
        }

        return $this->successResponse([
            'office' => $this->onboarding->officeFor($municipality),
            'slots' => $this->onboarding->openSlots($municipality->id)->map(fn ($s) => $this->onboarding->presentSlot($s))->values(),
        ]);
    }

    public function book(Request $request): JsonResponse
    {
        $validated = $request->validate(['schedule_id' => ['required', 'integer', 'exists:rider_training_schedules,id']]);

        try {
            $this->onboarding->book($request->user(), RiderTrainingSchedule::findOrFail($validated['schedule_id']));
        } catch (OnboardingException $e) {
            return $this->errorResponse($e->getMessage(), $e->status);
        }

        return $this->successResponse($this->payload($request->user()->fresh()), 'Appointment confirmed.');
    }

    public function cancel(Request $request): JsonResponse
    {
        try {
            $this->onboarding->cancel($request->user());
        } catch (OnboardingException $e) {
            return $this->errorResponse($e->getMessage(), $e->status);
        }

        return $this->successResponse($this->payload($request->user()->fresh()), 'Appointment cancelled.');
    }

    private function payload(User $rider): array
    {
        $rider->loadMissing('riderDetail', 'municipality');
        $detail = $rider->riderDetail;

        return [
            'reference' => $detail?->application_reference,
            'account_status' => $rider->account_status,
            'application_status' => $detail?->application_status,
            'application_status_label' => $detail?->application_status ? (RiderOnboardingService::STATUS_LABELS[$detail->application_status] ?? null) : null,
            'notices' => $this->onboarding->notices($rider),
            // Phase 1 → 2: training is scheduled once the office verifies the requirements.
            'requirements' => [
                'verified' => $detail?->requirements_verified_at !== null,
                'verified_at' => $detail?->requirements_verified_at?->toIso8601String(),
                'remarks' => $detail?->requirements_remarks,
            ],
            'rejection_remarks' => $rider->account_status === User::ACCOUNT_STATUS_REJECTED
                ? RiderReview::where('rider_id', $rider->id)->where('decision', 'rejected')->latest('id')->value('remarks')
                : null,
            'office' => $rider->municipality ? $this->onboarding->officeFor($rider->municipality) : null,
            'application' => [
                'submitted' => (bool) $detail?->application_submitted_at,
                'submitted_at' => $detail?->application_submitted_at?->toIso8601String(),
                'requested_services' => $detail?->requested_services ?? [],
                'vehicle_type' => $detail?->vehicle_type,
                'vehicle_make' => $detail?->vehicle_make,
                'vehicle_model' => $detail?->vehicle_model,
                'vehicle_plate_number' => $detail?->vehicle_plate_number,
                'vehicle_year' => $detail?->vehicle_year,
                'license_number' => $detail?->license_number,
                'license_expiry' => $detail?->license_expiry?->toDateString(),
                // Phase A: full vehicle / bicycle details.
                'vehicle_make_unlisted' => (bool) $detail?->vehicle_make_unlisted,
                'vehicle_mv_file_number' => $detail?->vehicle_mv_file_number,
                'vehicle_temporary_id_type' => $detail?->vehicle_temporary_id_type,
                'vehicle_engine_cc' => $detail?->vehicle_engine_cc,
                'vehicle_color' => $detail?->vehicle_color,
                'vehicle_fuel_type' => $detail?->vehicle_fuel_type,
                'vehicle_chassis_number' => $detail?->vehicle_chassis_number,
                'vehicle_registration_status' => $detail?->vehicle_registration_status,
                'vehicle_registration_expiry' => $detail?->vehicle_registration_expiry?->toDateString(),
                'form_version' => $detail?->vehicle_form_version,
                'documents' => collect(RiderOnboardingService::DOCUMENTS)
                    // The combined OR/CR is shown only to riders who sent it with the earlier form.
                    ->reject(fn ($label, $field) => $field === 'or_cr_image' && ! filled($detail?->or_cr_image))
                    ->map(fn ($label, $field) => [
                        'key' => $field,
                        'name' => $label,
                        'uploaded' => filled($detail?->getAttribute($field)),
                        'required' => in_array($field, $this->onboarding->requiredDocuments($detail), true),
                    ])->values(),
            ],
            // Registration policy: why the vehicle cannot be activated yet (null when it can).
            'activation_blocker' => $detail?->application_submitted_at ? $this->onboarding->activationBlocker($detail) : null,
            // Phase A: what the vehicle form offers and allows (the server's rules).
            'vehicle_options' => RiderVehicleRules::options(),
            'appointment' => $this->onboarding->presentAppointment($this->onboarding->activeAppointment($rider)),
            'stages' => $this->onboarding->stages($rider),
        ];
    }
}
