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
     * Whether renters must also photograph the back: every card ID does, since the
     * back carries details such as the address, signature or restrictions. A
     * passport is checked on its photo page only.
     */
    public function needsBackPhoto(): bool
    {
        return in_array($this, self::governmentIds(), true) && $this !== self::Passport;
    }

    /**
     * What the main photo shows: the photo page of a passport, otherwise the front.
     */
    public function frontLabel(): string
    {
        return $this === self::Passport ? __('Photo page') : __('Front');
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
