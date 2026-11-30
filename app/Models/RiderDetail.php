<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RiderDetail extends Model
{
    protected $table = 'rider_details';

    protected $fillable = [
        'user_id',
        'referral_code',
        'vehicle_type',
        'vehicle_make',
        'vehicle_model',
        'vehicle_plate_number',
        'vehicle_year',
        'license_number',
        'license_expiry',
        'or_cr_number',
        'drivers_license_front',
        'drivers_license_back',
        'or_cr_image',
        'nbi_clearance',
        'drug_test_result',
        'rider_status',
        'rider_status_updated_at',
        'current_service',
        'auto_accept',
        'active_order_limit',
        'destination_label',
        'destination_latitude',
        'destination_longitude',
        'destination_set_at',
        'destination_expires_at',
        'requested_services',
        'application_reference',
        'application_submitted_at',
        'application_status',
        'requirements_verified_at',
        'requirements_verified_by',
        'requirements_remarks',
        // Rider onboarding Phase A: vehicle details, plate handling, documents, override.
        'vehicle_plate_original',
        'vehicle_plate_key',
        'vehicle_mv_file_number',
        'vehicle_temporary_id_type',
        'temporary_plate_photo',
        'vehicle_make_unlisted',
        'vehicle_engine_cc',
        'vehicle_color',
        'vehicle_fuel_type',
        'vehicle_chassis_number',
        'vehicle_registration_status',
        'vehicle_registration_expiry',
        'vehicle_photo',
        'or_image',
        'cr_image',
        'vehicle_form_version',
        'plate_override_key',
        'plate_override_reason',
        'plate_override_by',
        'plate_override_at',
        'registration_updated_at',
    ];

    protected $casts = [
        'vehicle_year' => 'integer',
        'vehicle_make_unlisted' => 'boolean',
        'vehicle_engine_cc' => 'integer',
        'vehicle_registration_expiry' => 'date',
        'vehicle_form_version' => 'integer',
        'plate_override_at' => 'datetime',
        'registration_updated_at' => 'datetime',
        'license_expiry' => 'date',
        'rider_status_updated_at' => 'datetime',
        'auto_accept' => 'boolean',
        'active_order_limit' => 'integer',
        'destination_latitude' => 'decimal:7',
        'destination_longitude' => 'decimal:7',
        'destination_set_at' => 'datetime',
        'destination_expires_at' => 'datetime',
        'requested_services' => 'array',
        'application_submitted_at' => 'datetime',
        'requirements_verified_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

}
