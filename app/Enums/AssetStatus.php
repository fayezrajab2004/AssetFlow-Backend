<?php

namespace App\Enums;

enum AssetStatus: string
{
    case Operational = 'operational';
    case UnderMaintenance = 'under_maintenance';
    case OutOfService = 'out_of_service';
}
