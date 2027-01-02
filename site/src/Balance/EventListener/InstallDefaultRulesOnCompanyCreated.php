<?php

declare(strict_types=1);

namespace App\Balance\EventListener;

use App\Balance\Application\InstallDefaultRulesAction;
use App\Company\Event\CompanyCreatedEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Правила проводок новой компании. Priority ниже остальных подписчиков: правила связывают уже созданные
 * счета баланса, денежные счета, статьи ДДС (-10) и дерево ОПиУ.
 */
#[AsEventListener(priority: -20)]
final readonly class InstallDefaultRulesOnCompanyCreated
{
    public function __construct(private InstallDefaultRulesAction $install)
    {
    }

    public function __invoke(CompanyCreatedEvent $event): void
    {
        ($this->install)($event->companyId);
    }
}
