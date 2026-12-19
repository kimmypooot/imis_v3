<?php

namespace App\Enums;

/**
 * Sectors of the government agencies in the Region VIII directory
 * (the same nine as the legacy PSED directory).
 */
enum AgencySector: string
{
    case NgaAttachedAgency = 'NGA-Attached Agency';
    case NgaLocalHospital = 'NGA-Local Hospital';
    case NgaRegionalOffice = 'NGA-Regional Office';
    case NgaSchoolsDivisionOffice = 'NGA-Schools Division Office';
    case LguCity = 'LGU-City';
    case LguMunicipality = 'LGU-Municipality';
    case LguProvince = 'LGU-Province';
    case Suc = 'SUC';
    case GoccWaterDistrict = 'GOCC-Water District';

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $case) => ['value' => $case->value, 'label' => $case->value], self::cases());
    }
}
