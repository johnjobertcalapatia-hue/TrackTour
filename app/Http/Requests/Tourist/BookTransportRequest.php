<?php

namespace App\Http\Requests\Tourist;

use Illuminate\Foundation\Http\FormRequest;

class BookTransportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'pickup_lat' => ['required', 'numeric'],
            'pickup_lng' => ['required', 'numeric'],
            'pickup_address' => ['nullable', 'string', 'max:500'],
            'destination_lat' => ['required', 'numeric'],
            'destination_lng' => ['required', 'numeric'],
            'destination_address' => ['nullable', 'string', 'max:500'],
            // Only vehicle types that registered, ride-hailing riders actually have.
            'vehicle_type' => ['required', 'string', 'in:motorcycle,tricycle,car,van', function (string $attribute, mixed $value, \Closure $fail) {
                if (! in_array($value, app(\App\Services\RideVehicles::class)->bookableSlugs(), true)) {
                    $fail('No registered ride-hailing rider uses this vehicle type yet. Please choose another vehicle.');
                }
            }],
            // Per-vehicle capacity: motorcycle 1, tricycle 3, car 4, van 8.
            'passenger_count' => ['required', 'integer', 'min:1', 'max:8', function (string $attribute, mixed $value, \Closure $fail) {
                $vehicle = (string) $this->input('vehicle_type');
                $capacity = \App\Services\TransportationService::maxPassengers($vehicle);
                if ($capacity !== null && is_numeric($value) && (int) $value > $capacity) {
                    $fail(\App\Services\TransportationService::capacityMessage($vehicle, $capacity));
                }
            }],
            'fare' => ['sometimes', 'numeric', 'min:0'],
            'distance_km' => ['sometimes', 'numeric', 'min:0'],
            'duration_min' => ['sometimes', 'integer', 'min:1'],
            // Rides: cash to the driver, or GCash online through PayMongo (2026-11-10).
            'payment_method' => ['required', 'string', 'in:cash,gcash', \App\Support\OnlinePayments::rule()],
            'booking_notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
