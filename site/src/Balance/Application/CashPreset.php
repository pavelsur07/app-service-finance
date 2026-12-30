<?php

declare(strict_types=1);

namespace App\Balance\Application;

use App\Company\Enum\BusinessProfile;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Yaml;

final readonly class CashPreset
{
    public const VERSION = 1;

    public function __construct(#[Autowire('%kernel.project_dir%/config')] private string $config)
    {
    }

    /** @return array<string,list<string>> */
    public function read(BusinessProfile $profile): array
    {
        $path = $this->config.'/balance/cash_posting_templates/';
        $common = Yaml::parseFile($path.'common.yaml');
        if (self::VERSION !== $common['version']) {
            throw new \LogicException('Неподдерживаемая версия правил ДДС.');
        }

        return array_replace($common['rules'], Yaml::parseFile($path.strtolower($profile->value).'.yaml'));
    }
}
