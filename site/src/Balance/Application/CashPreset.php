<?php

declare(strict_types=1);

namespace App\Balance\Application;

use App\Company\Enum\BusinessProfile;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Yaml;

final readonly class CashPreset
{
    public const VERSION = 2;
    /** Валюта денежных счетов новой компании: до настройки книги правила ставятся для неё. */
    public const DEFAULT_CURRENCY = 'RUB';

    public function __construct(#[Autowire('%kernel.project_dir%/config')] private string $config)
    {
    }

    /** @return array{rules:array<string,list<string>>,accruals:array<string,?string>,payments:array<string,list<string>>,sources:array<string,string>} */
    public function read(BusinessProfile $profile): array
    {
        $path = $this->config.'/balance/cash_posting_templates/';
        $common = Yaml::parseFile($path.'common.yaml');
        if (self::VERSION !== $common['version']) {
            throw new \LogicException('Неподдерживаемая версия правил ДДС.');
        }

        $own = Yaml::parseFile($path.strtolower($profile->value).'.yaml');

        return ['rules' => array_replace($common['rules'], $own['rules']), 'accruals' => array_replace($common['accruals'], $own['accruals']), 'payments' => $common['payments'], 'sources' => $own['sources']];
    }
}
