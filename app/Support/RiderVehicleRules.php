<?php

namespace App\Support;

use App\Services\RideVehicles;

/**
 * Rider onboarding Phase A: the one place that defines vehicle details, plate
 * handling and what each vehicle needs. The rider page receives the lists from
 * the server ({@see options()}) and mirrors the plate rules for instant
 * feedback (frontend/src/features/onboarding/services/vehicle-rules.ts).
 *
 * Plates (decision R1, 2026-11-30): normalised (upper case, spaces and dashes
 * removed) and kept as typed for audit. A plate is refused only when clearly
 * invalid (wrong characters, too short or too long, no digit). It is NOT
 * refused for not matching a listed format: an unrecognised format is flagged
 * for the Tourism Office instead. A well-formed plate never proves that the
 * vehicle is registered. References: docs/rider-onboarding-vehicle-audit.md §3.
 */
final class RiderVehicleRules
{
    public const MOTORIZED = ['motorcycle', 'tricycle', 'car', 'van'];

    /** Curated brands sold in the Philippines (R9). "Other" is flagged for review. */
    public const BRANDS = [
        'two_wheel' => [
            'Bajaj', 'Benelli', 'CFMoto', 'Euro Motor', 'Honda', 'Kawasaki', 'Keeway', 'KTM', 'Kymco',
            'Motorstar', 'Piaggio', 'Racal', 'Royal Enfield', 'Rusi', 'Skygo', 'Suzuki', 'SYM', 'TVS', 'Vespa', 'Yamaha',
        ],
        'four_wheel' => [
            'BYD', 'Changan', 'Chery', 'Chevrolet', 'Ford', 'Foton', 'GAC', 'Geely', 'Honda', 'Hyundai', 'Isuzu',
            'JAC', 'Kia', 'Mazda', 'MG', 'Mitsubishi', 'Nissan', 'Subaru', 'Suzuki', 'Toyota',
        ],
        // A bicycle needs no brand (product owner, 2026-11-30).
        'bicycle' => [],
    ];

    public const OTHER = 'Other';

    /**
     * R2 (revised 2026-11-30): identifiers of a registered vehicle whose physical plate
     * is not released yet (LTO allows a temporary plate with the conduction sticker
     * number or the MV File Number, as applicable). Never a plate number.
     */
    public const TEMPORARY_ID_TYPES = ['mv_file' => 'MV File Number', 'conduction_sticker' => 'Conduction sticker number'];

    public const FUEL_TYPES = ['gasoline' => 'Gasoline', 'diesel' => 'Diesel', 'electric' => 'Electric', 'hybrid' => 'Hybrid', 'lpg' => 'LPG', 'other' => 'Other'];

    public const REGISTRATION_STATUSES = [
        'registered' => 'Registered (current)',
        'expired' => 'Registration expired',
        'in_process' => 'New vehicle, registration in process',
    ];

    /**
     * Plate patterns recognised, on the comparison key. Recognition only labels a
     * plate; nothing is refused for failing to match (R1).
     */
    public const PLATE_FORMATS = [
        // Official: LTO Memorandum Circular No. 2020-2218, new motorcycle series (example 123AAA).
        'mc_2020_series' => ['pattern' => '/^\d{3}[A-Z]{3}$/', 'label' => '3 digits + 3 letters (LTO MC 2020-2218 motorcycle series, e.g. 123AAA)', 'source' => 'official'],
        // Secondary source (Wikipedia: Vehicle registration plates of the Philippines); not
        // confirmed against an LTO issuance, so recognised for labelling only.
        'letters3_digits4' => ['pattern' => '/^[A-Z]{3}\d{4}$/', 'label' => '3 letters + 4 digits (e.g. ABC1234)', 'source' => 'secondary'],
        'letters3_digits3' => ['pattern' => '/^[A-Z]{3}\d{3}$/', 'label' => '3 letters + 3 digits, older series (e.g. ABC123)', 'source' => 'secondary'],
    ];

    public const PLATE_MIN = 4;

    public const PLATE_MAX = 8;

    public const CC_MIN = 49;

    public const CC_MAX = 9999;

    public const YEAR_MIN = 1980;

    public static function isMotorized(?string $vehicle): bool
    {
        return in_array($vehicle, self::MOTORIZED, true);
    }

    /** Which services a vehicle may do (backend authority; the page mirrors it). */
    public static function eligibleServices(?string $vehicle): array
    {
        return RideVehicles::canRideHail($vehicle) ? ['food', 'transport'] : ['food'];
    }

    public static function brandGroup(?string $vehicle): string
    {
        return match ($vehicle) {
            'car', 'van' => 'four_wheel',
            'bicycle' => 'bicycle',
            default => 'two_wheel',
        };
    }

    /** @return list<string> */
    public static function brandsFor(?string $vehicle): array
    {
        return self::BRANDS[self::brandGroup($vehicle)];
    }

    /** Upper case with spaces and dashes removed: the comparison key. */
    public static function plateKey(?string $plate): string
    {
        return strtoupper((string) preg_replace('/[\s\-]+/', '', trim((string) $plate)));
    }

    /** The value stored and shown: upper case, spaces and dashes removed (consistent display). */
    public static function plateDisplay(?string $plate): string
    {
        return self::plateKey($plate);
    }

    /** Null when acceptable, otherwise why it is clearly invalid. */
    public static function plateProblem(?string $plate): ?string
    {
        $raw = trim((string) $plate);
        if ($raw === '') {
            return 'Enter the plate number.';
        }
        if (! preg_match('/^[A-Za-z0-9\s\-]+$/', $raw)) {
            return 'Use letters, numbers, spaces or dashes only.';
        }
        $key = self::plateKey($raw);
        if (strlen($key) < self::PLATE_MIN || strlen($key) > self::PLATE_MAX) {
            return 'A plate number has '.self::PLATE_MIN.' to '.self::PLATE_MAX.' letters and numbers. Check that it is complete.';
        }
        if (! preg_match('/\d/', $key)) {
            return 'A plate number includes numbers. Check that it is complete.';
        }

        return null;
    }

    /** The recognised format key, or null (flagged for review, never refused). */
    public static function plateFormat(?string $plate): ?string
    {
        $key = self::plateKey($plate);
        foreach (self::PLATE_FORMATS as $name => $format) {
            if (preg_match($format['pattern'], $key)) {
                return $name;
            }
        }

        return null;
    }

    /** MV File Number: digits (dashes allowed while typing); never a plate (R2). */
    public static function mvFileProblem(?string $value): ?string
    {
        $raw = trim((string) $value);
        if ($raw === '') {
            return 'Enter the MV File Number from your vehicle documents.';
        }
        if (! preg_match('/^[0-9\s\-]+$/', $raw)) {
            return 'The MV File Number has numbers only (dashes allowed).';
        }
        $digits = preg_replace('/\D/', '', $raw);
        if (strlen($digits) < 8 || strlen($digits) > 20) {
            return 'The MV File Number looks incomplete. Copy it exactly from your documents.';
        }

        return null;
    }

    /** Conduction sticker number: letters and digits (spaces or dashes allowed while typing). */
    public static function temporaryIdProblem(?string $type, ?string $value): ?string
    {
        if ($type === 'mv_file') {
            return self::mvFileProblem($value);
        }
        $raw = trim((string) $value);
        if ($raw === '') {
            return 'Enter the conduction sticker number.';
        }
        if (! preg_match('/^[A-Za-z0-9\s\-]+$/', $raw)) {
            return 'Use letters, numbers, spaces or dashes only.';
        }
        $key = strtoupper((string) preg_replace('/[\s\-]+/', '', $raw));
        if (strlen($key) < 4 || strlen($key) > 12 || ! preg_match('/\d/', $key)) {
            return 'The conduction sticker number looks incomplete. Copy it exactly from the sticker or your documents.';
        }

        return null;
    }

    public static function mvFileDisplay(?string $value): string
    {
        return trim((string) preg_replace('/\s+/', '', (string) $value));
    }

    /** CC is required for motorized vehicles; not applicable to bicycles or electric vehicles (no engine displacement). */
    public static function needsEngineCc(?string $vehicle, ?string $fuel): bool
    {
        return self::isMotorized($vehicle) && $fuel !== 'electric';
    }

    /** Everything the rider page needs to render the form (single source of truth). */
    public static function options(): array
    {
        return [
            'vehicles' => array_map(fn (string $v) => [
                'key' => $v,
                'label' => RideVehicles::LABELS[$v],
                'motorized' => self::isMotorized($v),
                'services' => self::eligibleServices($v),
                'brand_group' => self::brandGroup($v),
            ], RideVehicles::RIDER_VEHICLES),
            'brands' => self::BRANDS,
            'fuel_types' => self::FUEL_TYPES,
            'registration_statuses' => self::REGISTRATION_STATUSES,
            'temporary_id_types' => self::TEMPORARY_ID_TYPES,
            'plate' => ['min' => self::PLATE_MIN, 'max' => self::PLATE_MAX, 'formats' => array_map(fn ($f) => ['label' => $f['label'], 'source' => $f['source']], self::PLATE_FORMATS)],
            'engine_cc' => ['min' => self::CC_MIN, 'max' => self::CC_MAX],
            'year' => ['min' => self::YEAR_MIN, 'max' => (int) now()->year + 1],
        ];
    }
}
