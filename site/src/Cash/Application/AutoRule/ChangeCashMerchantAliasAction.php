<?php

declare(strict_types=1);

namespace App\Cash\Application\AutoRule;

use App\Cash\Application\Service\AutoRule\CashMerchantAliases;
use App\Cash\Domain\Policy\CashAutoRuleText;
use App\Cash\Infrastructure\Repository\CashMerchantAliasRepository;
use App\Company\Facade\CounterpartyFacade;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;

final readonly class ChangeCashMerchantAliasAction
{
    public function __construct(
        private Connection $connection,
        private CashMerchantAliasRepository $repository,
        private CounterpartyFacade $counterparties,
        private CashMerchantAliases $aliases,
    ) {
    }

    public function __invoke(string $companyId, string $merchant, string $counterpartyId, bool $link): void
    {
        $label = trim($merchant);
        $key = CashAutoRuleText::normalize($label);
        if ('' === $key || mb_strlen($label) > 160 || mb_strlen($key) > 160 || !Uuid::isValid($counterpartyId)) {
            throw new \DomainException('Укажите вариант названия до 160 символов и контрагента.');
        }

        $this->connection->transactional(function () use ($companyId, $counterpartyId, $key, $label, $link): void {
            // Та же блокировка компании, что при подтверждении автоправила.
            $this->connection->fetchOne('SELECT id FROM companies WHERE id = ? FOR UPDATE', [$companyId]);
            if (!$link) {
                $this->repository->unlink($companyId, $key, $counterpartyId);

                return;
            }

            $counterparty = $this->counterparties->findEntityByIdAndCompany($counterpartyId, $companyId, forUpdate: true);
            if (null === $counterparty || $counterparty->isArchived()) {
                throw new \DomainException('Выберите действующего контрагента этой компании.');
            }
            $this->repository->link($companyId, $key, $label, $counterpartyId);
        });

        $this->aliases->reset();
    }
}
