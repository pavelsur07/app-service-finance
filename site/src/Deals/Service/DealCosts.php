<?php

declare(strict_types=1);

namespace App\Deals\Service;

use App\Company\Facade\CompanyFacade;
use App\Deals\Api\Request\AllocateCostRequest;
use App\Deals\Api\Request\UnlinkCostRequest;
use App\Deals\Entity\Deal;
use App\Deals\Exception\InvalidDealState;
use App\Deals\Exception\ValidationFailed;
use App\Finance\Domain\Event\FinanceSettlementSourceChanging;
use App\Finance\Facade\DealExpenseFacade;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

final readonly class DealCosts
{
    public function __construct(private Connection $db, private CompanyFacade $companies, private DealExpenseFacade $expenses, private DealSales $sales, private \App\Deals\Facade\DealsFacade $deals)
    {
    }

    #[AsEventListener]
    public function protectCash(\App\Cash\Domain\Event\CashSettlementSourceChanging $event): void
    {
        if ($event->materialChange) {
            $this->deals->assertUnallocatedCash($event->companyId, $event->sourceId);
        }
    }

    #[AsEventListener]
    public function protectSource(FinanceSettlementSourceChanging $event): void
    {
        if ($event->materialChange && $this->db->fetchOne('SELECT 1 FROM deal_cost_allocations WHERE company_id=? AND document_id=? AND detached_at IS NULL', [$event->companyId, $event->sourceId])) {
            throw new \DomainException('Расход распределён по сделкам. Сначала снимите распределение в карточках сделок.');
        }
    }

    /** @param list<string> $ids
     * @return array<string,string> */
    private function used(string $companyId, array $ids): array
    {
        return [] === $ids ? [] : $this->db->fetchAllKeyValue('SELECT operation_id,sum(amount) FROM deal_cost_allocations WHERE company_id=? AND operation_id IN (?) AND detached_at IS NULL GROUP BY operation_id', [$companyId, $ids], [ParameterType::STRING, ArrayParameterType::STRING]);
    }

    /** @return array{items:list<array<string,mixed>>,more:bool} */
    public function sources(string $companyId, string $query, int $page): array
    {
        $items = $this->expenses->search($companyId, $query, $page);
        $more = \count($items) > 50;
        if ($more) {
            array_pop($items);
        }
        $used = $this->used($companyId, array_column($items, 'operation_id'));
        foreach ($items as &$row) {
            $row['available'] = bcsub($row['amount'], $used[$row['operation_id']] ?? '0', 2);
        }

        return ['items' => $items, 'more' => $more];
    }

    /** Под блокировкой компании и сделки в DealManager. */
    public function change(Deal $deal, string $actor, AllocateCostRequest|UnlinkCostRequest $input): void
    {
        $companyId = (string) $deal->getCompany()->getId();
        $dealId = (string) $deal->getId();
        $this->sales->requireWrite($companyId, $actor);
        $key = $input instanceof AllocateCostRequest ? $input->requestId : $input->allocationId;
        $where = ['company_id' => $companyId, 'deal_id' => $dealId, 'id' => $key];
        $prior = $this->db->fetchAssociative('SELECT document_id,operation_id,amount,detached_at,reason FROM deal_cost_allocations WHERE company_id=? AND deal_id=? AND id=?', array_values($where));
        if ($input instanceof AllocateCostRequest && $prior) {
            if (null !== $prior['detached_at'] || $prior['operation_id'] !== strtolower($input->operationId) || $prior['document_id'] !== strtolower($input->documentId) || 0 !== bccomp($prior['amount'], $input->amount, 2)) {
                throw new ValidationFailed('Распределение изменилось. Обновите карточку.');
            }

            return;
        }
        if ($input instanceof UnlinkCostRequest) {
            if (!$prior) {
                throw new ValidationFailed('Распределение не найдено.');
            }
            if (null !== $prior['detached_at']) {
                if (trim($input->reason) !== $prior['reason']) {
                    throw new InvalidDealState('Связь уже снята.');
                }

                return;
            }
        }
        if (!$deal->isConfirmed() || 'RUB' !== ($deal->getCurrency() ?? 'RUB')) {
            throw new InvalidDealState('Выберите подтверждённую рублёвую сделку.');
        }
        $date = $this->db->fetchOne('SELECT recognized_at FROM deal_sales WHERE company_id=? AND deal_id=? AND cancelled_at IS NULL AND breakdown IS NULL', [$companyId, $dealId]);
        if ($input instanceof UnlinkCostRequest && $this->db->fetchOne("SELECT 1 FROM deal_sales WHERE company_id=? AND deal_id=? AND cancelled_at IS NULL AND (breakdown->'sources'->CAST(? AS text)->>'amount')::numeric>0", [$companyId, $dealId, strtolower($key)])) {
            throw new ValidationFailed('Расход включён в проведённый акт. Сначала отмените этот акт.');
        }
        if ($input instanceof AllocateCostRequest && $this->db->fetchOne('SELECT 1 FROM deal_sales WHERE company_id=? AND deal_id=? AND cancelled_at IS NULL AND breakdown IS NOT NULL GROUP BY deal_id HAVING sum(gross)>=?', [$companyId, $dealId, $deal->getTotalAmount()])) {
            throw new ValidationFailed('Все позиции уже реализованы. Для распределения нового расхода требуется открытая позиция.');
        }
        $lock = $this->companies->getFinanceLockBefore($companyId);
        if (false !== $date && null !== $lock && $date < $lock->format('Y-m-d')) {
            throw new ValidationFailed('Период признания выручки закрыт.');
        }
        if ($input instanceof UnlinkCostRequest) {
            $this->db->update('deal_cost_allocations', ['detached_at' => (new \DateTimeImmutable())->format(\DATE_ATOM), 'detached_by' => $actor, 'reason' => trim($input->reason)], $where);

            return;
        }
        // После ожидания блокировки документа читаем свежий остаток по всем сделкам компании.
        $source = $this->expenses->lock($companyId, $input->documentId, $input->operationId);
        $operation = $source['operation_id'];
        $used = $this->used($companyId, [$operation])[$operation] ?? '0';
        if (bccomp($input->amount, bcsub($source['amount'], $used, 2), 2) > 0) {
            throw new ValidationFailed('Сумма превышает нераспределённый остаток строки ОПиУ.');
        }
        if ($this->db->fetchOne('SELECT 1 FROM deal_cost_allocations WHERE company_id=? AND deal_id=? AND operation_id=? AND detached_at IS NULL', [$companyId, $dealId, $operation])) {
            throw new InvalidDealState('Строка уже включена в эту сделку. Для изменения снимите распределение.');
        }
        $deal->setCurrency('RUB');
        $this->db->insert('deal_cost_allocations', $where + ['actor_id' => $actor, 'amount' => $input->amount] + $source);
    }
}
