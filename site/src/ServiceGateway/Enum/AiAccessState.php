<?php

declare(strict_types=1);

namespace App\ServiceGateway\Enum;

enum AiAccessState: string
{
    case OFF = 'off';
    case ON = 'on';
    case EXHAUSTED = 'exhausted';
    case SERVICE_OFF = 'service_off';

    public static function resolve(bool $granted, bool $serviceEnabled, bool $exhausted): self
    {
        return match (true) {
            !$granted => self::OFF,
            !$serviceEnabled => self::SERVICE_OFF,
            $exhausted => self::EXHAUSTED,
            default => self::ON,
        };
    }
}
