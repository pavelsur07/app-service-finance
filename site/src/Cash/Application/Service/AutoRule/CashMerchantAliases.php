<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\AutoRule;

use App\Cash\Domain\Policy\CashAutoRuleText;
use App\Cash\Infrastructure\Repository\CashMerchantAliasRepository;
use App\Company\Facade\CounterpartyFacade;
use Symfony\Contracts\Service\ResetInterface;

final class CashMerchantAliases implements ResetInterface
{
    /** @var array<string, array<string, array<string, string>>> */
    private array $companySnapshots = [];

    public function __construct(
        private readonly CashMerchantAliasRepository $repository,
        private readonly CounterpartyFacade $counterparties,
    ) {
    }

    /** @return array<string, string> counterparty ID => label */
    public function candidates(string $companyId, string $merchant): array
    {
        $key = CashAutoRuleText::normalize($merchant);
        $this->companySnapshots[$companyId] ??= $this->load($companyId);

        return $this->companySnapshots[$companyId][$key] ?? [];
    }

    public function reset(): void
    {
        $this->companySnapshots = [];
    }

    /** @return array<string, array<string, string>> */
    private function load(string $companyId): array
    {
        $rows = $this->repository->listForCompany($companyId);
        $labels = $this->counterparties->getLabelsByIds($companyId, array_values(array_unique(array_column($rows, 'counterparty_id'))), activeOnly: true);
        $map = [];
        foreach ($rows as $row) {
            $id = $row['counterparty_id'];
            if (isset($labels[$id])) {
                $map[$row['normalized_name']][$id] = $labels[$id];
            }
        }

        return $map;
    }
}
