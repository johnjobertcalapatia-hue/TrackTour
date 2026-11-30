<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BookingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'booking_number' => $this->booking_number,
            'business' => new BusinessResource($this->whenLoaded('business')),
            'customer_name' => $this->customer_name,
            'customer_phone' => $this->customer_phone,
            'customer_email' => $this->customer_email,
            'booking_date' => $this->check_in_date,
            'booking_type' => $this->booking_type,
            // Hotels Phase 1: hotel and resort reservations share booking_type 'resort'
            // (one engine); this says which kind of business took it.
            // Reports and lists show this instead of booking_type ('hotel' for a hotel stay).
            'type_label' => $this->relationLoaded('business') ? $this->resource->reportType() : $this->booking_type,
            'business_kind' => $this->whenLoaded('business', fn () => $this->business
                ? \App\Services\ResortClassificationService::engineKind($this->business->loadMissing('category'))
                : null),
            'check_in_date' => $this->check_in_date,
            'check_out_date' => $this->check_out_date,
            'check_in_time' => $this->check_in_time,
            'number_of_guests' => $this->guests,
            'special_requests' => $this->notes,
            'status' => $this->status,
            'subtotal' => $this->subtotal,
            'total_amount' => $this->total_amount,
            'paid_amount' => $this->paid_amount,
            'payment_status' => $this->payment_status,
            'payment_option' => $this->payment_option,
            'cancellation_policy' => $this->cancellation_policy,
            'confirmed_at' => $this->confirmed_at,
            'cancellation_reason' => $this->cancellation_reason,
            'cancelled_at' => $this->cancelled_at,
            'completed_at' => $this->completed_at,
            'items' => BookingItemResource::collection($this->whenLoaded('items')),
            'status_logs' => $this->whenLoaded('statusLogs', fn () => $this->statusLogs->map(fn ($log) => [
                'from_status' => $log->from_status,
                'to_status' => $log->to_status,
                'actor_type' => $log->actor_type,
                'reason' => $log->reason,
                'created_at' => $log->created_at,
            ])->values()),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
