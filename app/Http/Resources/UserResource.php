<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $profile = $this->profile;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->role,
            'account_status' => $this->account_status,
            'email_verified_at' => $this->email_verified_at,
            'created_at' => $this->created_at,
            'municipality_id' => $this->municipality_id,
            'municipality' => $this->whenLoaded('municipality', fn () => $this->municipality->name),
            'first_name' => $profile?->first_name,
            'last_name' => $profile?->last_name,
            'phone' => $profile?->mobile_number,
            'address' => $profile?->address,
            'profile_photo' => $profile?->avatar,
            'rider_status' => $this->whenLoaded('riderDetail', fn () => $this->riderDetail?->rider_status),
            'current_service' => $this->whenLoaded('riderDetail', fn () => $this->riderDetail?->current_service),
            // Registered vehicle (decides ride-hailing: motor vehicles only).
            'vehicle_type' => $this->whenLoaded('riderDetail', fn () => $this->riderDetail?->vehicle_type),
            'vehicle_plate' => $this->whenLoaded('riderDetail', fn () => $this->riderDetail?->vehicle_plate_number),
            'vehicle_make' => $this->whenLoaded('riderDetail', fn () => $this->riderDetail?->vehicle_make),
            'vehicle_model' => $this->whenLoaded('riderDetail', fn () => $this->riderDetail?->vehicle_model),
            'vehicle_year' => $this->whenLoaded('riderDetail', fn () => $this->riderDetail?->vehicle_year),
            'can_ride_hail' => $this->when(
                $this->relationLoaded('riderDetail'),
                fn () => \App\Services\RideVehicles::canRideHail($this->riderDetail?->vehicle_type)
            ),
            'license_number' => $this->whenLoaded('riderDetail', fn () => $this->riderDetail?->license_number),
            'license_expiry' => $this->whenLoaded('riderDetail', fn () => $this->riderDetail?->license_expiry?->toDateString()),
            // NOT whenLoaded(): that helper returns null whenever the related
            // row is absent, which would read as "unknown" for a rider who has
            // never created a rider_details row. Auto accept has a definite
            // default — OFF — so emit a real boolean when the relation is
            // loaded, and omit the key entirely when it is not.
            'auto_accept' => $this->when(
                $this->relationLoaded('riderDetail'),
                fn () => (bool) ($this->riderDetail?->auto_accept ?? false)
            ),
            'documents' => $this->whenLoaded('riderDetail', function () {
                if (! $this->riderDetail) {
                    return [];
                }

                return collect([
                    'drivers_license_front' => ['Driver license (front)', 'drivers-license-front'],
                    'drivers_license_back' => ['Driver license (back)', 'drivers-license-back'],
                    'or_cr_image' => ['Vehicle registration', 'vehicle-registration'],
                    'or_image' => ['Official Receipt (OR)', 'official-receipt'],
                    'cr_image' => ['Certificate of Registration (CR)', 'certificate-of-registration'],
                    'vehicle_photo' => ['Vehicle photo', 'vehicle-photo'],
                    'temporary_plate_photo' => ['Temporary plate photo', 'temporary-plate'],
                    'nbi_clearance' => ['NBI clearance', 'nbi-clearance'],
                ])->filter(fn ($details, $field) => filled($this->riderDetail->getAttribute($field)))
                    ->map(fn ($details) => [
                        'name' => $details[0],
                        'file_url' => route('api.rider-documents.file', [$this->riderDetail->id, $details[1]]),
                    ])->values();
            }),
            'profile' => new UserProfileResource($this->whenLoaded('profile')),
            'businesses' => BusinessResource::collection($this->whenLoaded('businesses')),
            'staff' => StaffResource::collection($this->whenLoaded('staff')),
        ];
    }
}
