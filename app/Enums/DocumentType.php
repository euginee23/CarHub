<?php

namespace App\Enums;

enum DocumentType: string
{
    case DriversLicense = 'drivers_license';
    case Passport = 'passport';
    case NationalId = 'national_id';
    case Umid = 'umid';
    case PrcId = 'prc_id';
    case PostalId = 'postal_id';
    case VotersId = 'voters_id';
    case BusinessPermit = 'business_permit';

    /**
     * A live photo of the person holding one of their IDs, taken with the camera,
     * so a reviewer can see the face on the ID belongs to the person submitting it.
     */
    case Selfie = 'selfie';

    /**
     * Only on applications submitted before companies replaced private owners.
     */
    case VehicleRegistration = 'vehicle_registration';

    /**
     * The human-readable name of the document.
     */
    public function label(): string
    {
        return match ($this) {
            self::DriversLicense => __('Driver\'s license'),
            self::Passport => __('Passport'),
            self::NationalId => __('National ID (PhilSys)'),
            self::Umid => __('UMID'),
            self::PrcId => __('PRC ID'),
            self::PostalId => __('Postal ID'),
            self::VotersId => __('Voter\'s ID'),
            self::BusinessPermit => __('Mayor\'s / Business permit'),
            self::VehicleRegistration => __('Vehicle OR/CR'),
            self::Selfie => __('Selfie holding ID'),
        };
    }

    /**
     * The government-issued identity documents a person can submit.
     *
     * @return array<int, self>
     */
    public static function governmentIds(): array
    {
        return [
            self::DriversLicense,
            self::Passport,
            self::NationalId,
            self::Umid,
            self::PrcId,
            self::PostalId,
            self::VotersId,
        ];
    }
}
