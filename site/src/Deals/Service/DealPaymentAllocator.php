<?php

declare(strict_types=1);

namespace App\Deals\Service;

use App\Cash\Application\DTO\CashSettlementSource;
use App\Cash\Facade\CashFacade;
use App\Company\Enum\VatMode;
use App\Company\Facade\CompanyTaxProfileFacadeInterface;
use App\Deals\Api\Request\DetachPaymentRequest;
use App\Deals\Api\Request\LinkPaymentRequest;
use App\Deals\Entity\Deal;
use App\Deals\Exception\ValidationFailed;
use App\Deals\Repository\DealRepository;
use App\Settlement\Facade\SettlementFacade;
use App\Shared\Domain\ValueObject\Money;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;

final readonly class DealPaymentAllocator
{
    public function __construct(
        private Connection $db,
        private DealRepository $deals,
        private CompanyTaxProfileFacadeInterface $profiles,
        private SettlementFacade $settlements,
        private CashFacade $cash,
    ) {
    }

    public function apply(Deal $anchor, string $actor, CashSettlementSource $cash, LinkPaymentRequest $request): void
    {
        $split = new PaymentDistribution($request->saleAmounts ?? [], $request->advances ?? []);
        $companyId = $cash->companyId;
        $hash = hash('sha256', json_encode([$anchor->getId(), $cash->id, $split->sales, $split->advances], \JSON_THROW_ON_ERROR));
        $prior = $this->db->fetchAssociative('SELECT distribution_hash,detached_at FROM deal_payments WHERE company_id=? AND id=?', [$companyId, $request->requestId]);
        if ($prior) {
            if ($hash !== $prior['distribution_hash'] || null !== $prior['detached_at']) {
                throw new ValidationFailed('Запрос уже использован для другого или отменённого распределения.');
            }

            return;
        }
        // Сначала блокируем все затронутые сделки, затем читаем актуальные зачёты.
        $this->db->fetchFirstColumn(<<<'SQL'
            SELECT id FROM deals WHERE company_id=? AND counterparty_id=? AND
                (id IN (?) OR id IN (SELECT deal_id FROM deal_sales WHERE company_id=? AND id IN (?))
                OR id IN (SELECT deal_id FROM deal_payments WHERE company_id=? AND cash_id=? AND detached_at IS NULL))
            ORDER BY id FOR UPDATE
            SQL, [$companyId, $cash->counterpartyId, array_keys($split->advances), $companyId, array_keys($split->sales), $companyId, $cash->id],
            [ParameterType::STRING, ParameterType::STRING, ArrayParameterType::STRING, ParameterType::STRING, ArrayParameterType::STRING, ParameterType::STRING, ParameterType::STRING]);
        $sales = $this->db->fetchAllAssociativeIndexed(<<<'SQL'
            SELECT s.id,s.deal_id,s.item_id,s.recognized_at,s.gross+coalesce((SELECT sum(c.debt_delta) FROM deal_corrections c WHERE c.company_id=s.company_id AND c.sale_id=s.id),0)-coalesce(sum(o.gross),0) AS due
            FROM deal_sales s LEFT JOIN deal_offsets o ON o.company_id=s.company_id AND o.sale_id=s.id AND o.reversed_at IS NULL
            WHERE s.company_id=? AND s.counterparty_id=? AND s.cancelled_at IS NULL AND s.id IN (?)
            GROUP BY s.id ORDER BY s.recognized_at,s.id
            SQL, [$companyId, $cash->counterpartyId, array_keys($split->sales)], [ParameterType::STRING, ParameterType::STRING, ArrayParameterType::STRING]);
        $parts = [];
        foreach ($split->sales as $id => $amount) {
            if (!isset($sales[$id]) || bccomp($amount, $sales[$id]['due'], 2) > 0) {
                throw new ValidationFailed('Проверьте покупателя, дату и остаток долга по выбранному акту.');
            }
            $parts[$sales[$id]['deal_id']][$id] = $amount;
        }
        $ids = array_keys($parts + $split->advances);
        $targets = $this->deals->paymentTargets($companyId, $cash->counterpartyId ?? '', $ids);
        if (count($targets) !== count($ids)) {
            throw new ValidationFailed('Выберите подтверждённую рублёвую сделку того же покупателя.');
        }
        $active = $this->active($companyId, $cash->id);
        $day = $this->settlements->dealAssignmentDate($companyId, $actor, $cash->id, $cash->occurredAt, [] !== $active);
        $date = $day->format('Y-m-d');
        $schedule = $this->schedule($companyId, $sales, $date);
        if ($this->db->fetchOne('SELECT 1 FROM deal_payments WHERE company_id=? AND deal_id IN (?) AND paid_at>? AND gross>reassigned AND detached_at IS NULL', [$companyId, $ids, $date], [ParameterType::STRING, ArrayParameterType::STRING, ParameterType::STRING])) {
            throw new ValidationFailed('Сначала отвяжите более поздние платежи по выбранным сделкам.');
        }
        if ([] === $active) {
            $result = $this->settlements->registerDealPayment($companyId, $actor, $request->requestId, $cash->id, $cash->occurredAt, false);
            $item = $result->itemId ?? throw new ValidationFailed('Не найдена позиция оплаты.');
            $document = $result->documentId;
        } else {
            $item = $active[0]['item_id'];
            $document = $active[0]['settlement_id'];
        }
        $free = $this->settlements->dealRemainder($companyId, $actor, $item, $day, false);
        if ($split->total->compareTo($free) > 0) {
            throw new ValidationFailed('Доступно для распределения '.$free->toDecimalString().' ₽. Обновите карточку и проверьте суммы.');
        }
        // Сначала используем высвободившиеся суммы отменённых актов, сохраняя исходные доли в истории.
        $left = $split->total;
        foreach ($active as $previous) {
            $held = Money::fromString($previous['unallocated'], 'RUB');
            if (!$held->isPositive() || !$left->isPositive()) {
                continue;
            }
            $used = $left->compareTo($held) > 0 ? $held : $left;
            $this->db->executeStatement('UPDATE deal_payments SET unallocated=unallocated-?, reassigned=reassigned+? WHERE company_id=? AND id=?', [$used->toDecimalString(), $used->toDecimalString(), $companyId, $previous['id']]);
            $left = $left->subtract($used);
        }
        $paymentId = $request->requestId;
        foreach ($targets as $deal) {
            $id = (string) $deal->getId();
            $deal->setCurrency('RUB');
            $advance = Money::fromString($split->advances[$id] ?? '0', 'RUB');
            $gross = $advance;
            $chosen = [];
            foreach (array_intersect_key($sales, $parts[$id] ?? []) as $saleId => $sale) {
                $requested = Money::fromString($parts[$id][$saleId], 'RUB');
                $gross = $gross->add($requested);
                foreach ($schedule[$saleId] as $entry) {
                    $part = Money::fromString($entry['due'], 'RUB');
                    if ($part->compareTo($requested) > 0) {
                        $part = $requested;
                    }
                    $chosen[] = $entry + ['part' => $part, 'sale_id' => $saleId];
                    if ($entry['recognized_at'] > $date) {
                        $advance = $advance->add($part);
                    }
                    $requested = $requested->subtract($part);
                    if ($requested->isZero()) {
                        break;
                    }
                }
            }
            $rate = $advance->isPositive() ? $this->advanceRate($deal, $day) : null;
            $vatLeft = $advance->includedVat($rate ?? 0);
            $this->db->insert('deal_payments', [
                'id' => $paymentId, 'company_id' => $companyId, 'deal_id' => $id,
                'cash_id' => $cash->id, 'actor_id' => $actor, 'paid_at' => $cash->occurredAt->format('Y-m-d'), 'assigned_at' => $date, 'gross' => $gross->toDecimalString(),
                'vat_rate' => $rate, 'advance_vat' => $vatLeft->toDecimalString(),
                'settlement_id' => $document, 'item_id' => $item, 'distribution_hash' => $hash, 'source_gross' => $cash->amount->toDecimalString(),
            ]);
            if ($advance->isPositive()) {
                $this->settlements->classifyDealShare($companyId, $actor, $item, $advance, $day, true, 'Аванс по сделке '.$deal->getNumber());
            }
            foreach ($chosen as $sale) {
                $part = $sale['part'];
                $saleId = $sale['sale_id'];
                $prepaid = $sale['recognized_at'] > $date;
                $effective = max($date, $sale['recognized_at']);
                $vat = Money::fromMinor(0, 'RUB');
                if ($prepaid) {
                    $vat = DealSales::offsetVat($part, $advance, $vatLeft, (int) $rate);
                    $advance = $advance->subtract($part);
                    $vatLeft = $vatLeft->subtract($vat);
                }
                $offset = $this->settlements->offsetDealPayment($companyId, $actor, $sale['item_id'], $item, $part, new \DateTimeImmutable($effective), !$prepaid);
                $this->db->insert('deal_offsets', ['company_id' => $companyId, 'id' => $offset, 'sale_id' => $saleId, 'payment_id' => $paymentId, 'effective_at' => $effective, 'gross' => $part->toDecimalString(), 'vat' => $vat->toDecimalString()]);
            }
            $paymentId = Uuid::uuid7()->toString();
        }
    }

    /**
     * Уже зачтённые деньги закрывают старший долг. Остаток раскладываем с конца,
     * чтобы предоплата за увеличение не гасила долг раньше подписи корректировки.
     *
     * @param array<string,array<string,mixed>> $sales
     *
     * @return array<string,list<array<string,mixed>>>
     */
    public function schedule(string $companyId, array $sales, string $date): array
    {
        $parts = [];
        $balances = array_map(static fn (array $sale): string => $sale['due'], $sales);
        // Зачёт на дату повышения уже мог погасить новый долг. На более раннюю
        // дату можно назначить только минимум свободного долга на всём интервале.
        foreach ($this->db->fetchAllAssociative(<<<'SQL'
            WITH events AS (
                SELECT sale_id,signed_at AS day,debt_delta AS delta,gross<0 AS reduction FROM deal_corrections
                WHERE company_id=:company AND sale_id IN (:ids) AND signed_at>:day
                UNION ALL
                SELECT sale_id,effective_at,-gross,false FROM deal_offsets
                WHERE company_id=:company AND sale_id IN (:ids) AND effective_at>:day AND reversed_at IS NULL
            )
            SELECT sale_id,day,sum(delta) AS delta,bool_or(reduction) AS reduction FROM events
            GROUP BY sale_id,day ORDER BY day DESC,sale_id
            SQL, ['company' => $companyId, 'ids' => array_keys($sales), 'day' => $date], ['ids' => ArrayParameterType::STRING]) as $change) {
            $id = $change['sale_id'];
            if ($change['reduction']) {
                throw new ValidationFailed('Оплата раньше уменьшения стоимости. Проверьте порядок документов и выберите другое назначение.');
            }
            $sale = $sales[$id];
            $balances[$id] = bcsub($balances[$id], $change['delta'], 2);
            $amount = bcsub($sale['due'], $balances[$id], 2);
            if (bccomp($amount, '0', 2) > 0) {
                $parts[$id][] = ['due' => $amount, 'recognized_at' => $change['day']] + $sale;
                $sales[$id]['due'] = $balances[$id];
            }
        }
        foreach ($sales as $id => $sale) {
            if (bccomp($sale['due'], '0', 2) > 0) {
                $parts[$id][] = $sale;
            }
            $parts[$id] = array_reverse($parts[$id] ?? []);
        }

        return $parts;
    }

    /** @return list<array<string,mixed>> */
    private function active(string $companyId, string $cashId): array
    {
        return $this->db->fetchAllAssociative('SELECT p.*, (SELECT string_agg(o.id::text, \',\' ORDER BY o.id) FROM deal_offsets o WHERE o.company_id=p.company_id AND o.payment_id=p.id AND o.reversed_at IS NULL) AS offset_ids FROM deal_payments p WHERE company_id=? AND cash_id=? AND detached_at IS NULL ORDER BY created_at,id FOR UPDATE', [$companyId, $cashId]);
    }

    /** @param array<string,mixed> $row */
    public function detachDistribution(Deal $deal, string $actor, array $row, DetachPaymentRequest $request): bool
    {
        $companyId = (string) $deal->getCompany()->getId();
        $cashId = $row['cash_id'];
        $this->db->fetchFirstColumn('SELECT id FROM deals WHERE company_id=? AND id IN (SELECT deal_id FROM deal_payments WHERE company_id=? AND cash_id=? AND detached_at IS NULL) ORDER BY id FOR UPDATE', [$companyId, $companyId, $cashId]);
        $active = $this->active($companyId, $cashId);
        if (1 === count($active) && null === $row['distribution_hash']) {
            return false;
        }
        if ($request->distributionVersion !== self::version($active)) {
            throw new ValidationFailed('Обновите карточку и подтвердите отмену всего распределения платежа.');
        }
        $this->cash->getSettlementSourceForUpdate($companyId, $cashId);
        if ($this->db->fetchOne(<<<'SQL'
            SELECT 1 FROM deal_payments p JOIN deal_payments later ON later.company_id=p.company_id AND later.deal_id=p.deal_id
            WHERE p.company_id=? AND p.cash_id=? AND later.cash_id<>p.cash_id AND p.detached_at IS NULL AND later.detached_at IS NULL
            AND p.gross>p.reassigned AND later.gross>later.reassigned AND later.paid_at>p.paid_at
            SQL, [$companyId, $cashId])) {
            throw new ValidationFailed('Сначала отвяжите последующие платежи затронутых сделок.');
        }
        $offsets = $this->db->fetchAllAssociative('SELECT o.id,o.effective_at FROM deal_offsets o JOIN deal_payments p ON p.company_id=o.company_id AND p.id=o.payment_id WHERE p.company_id=? AND p.cash_id=? AND p.detached_at IS NULL AND o.reversed_at IS NULL ORDER BY o.effective_at DESC,o.id', [$companyId, $cashId]);
        foreach ($offsets as $offset) {
            $this->settlements->reverseDealOffset($companyId, $actor, $offset['id'], new \DateTimeImmutable($offset['effective_at']), $request->reason);
            $this->db->update('deal_offsets', ['reversed_at' => (new \DateTimeImmutable())->format('c')], ['company_id' => $companyId, 'id' => $offset['id']]);
        }
        $day = new \DateTimeImmutable($row['paid_at']);
        $advance = $this->settlements->dealRemainder($companyId, $actor, $row['item_id'], $day, true);
        if ($advance->isPositive()) {
            // Уже обращённые зачёты тоже участвуют в проверке хронологии регистра.
            $released = $this->settlements->lastPaymentMovement($companyId, $row['item_id']);
            $this->settlements->classifyDealShare($companyId, $actor, $row['item_id'], $advance, $released, false, $request->reason);
        }
        $this->db->executeStatement('UPDATE deal_payments SET detached_at=now(), detached_by=?, detach_reason=? WHERE company_id=? AND cash_id=? AND detached_at IS NULL', [$actor, $request->reason, $companyId, $cashId]);

        return true;
    }

    /** @param list<array<string,mixed>> $rows */
    public static function version(array $rows): ?string
    {
        if (1 === count($rows) && null === $rows[0]['distribution_hash']) {
            return null;
        }

        return hash('sha256', implode(',', array_map(static fn (array $row): string => $row['id'].'/'.$row['offset_ids'].'/'.$row['unallocated'], $rows)));
    }

    public function advanceRate(Deal $deal, \DateTimeImmutable $day): ?int
    {
        $companyId = (string) $deal->getCompany()->getId();
        $rates = [];
        $profile = $this->profiles->taxProfileOn($companyId, $day)->vatMode ?? throw new ValidationFailed('Укажите налоговый профиль на дату аванса.');
        foreach ($deal->getItems() as $item) {
            if (null === $item->getVatMode()) {
                throw new ValidationFailed('Для аванса нужны условия НДС по договору.');
            }
            if (null === $item->getVatRate() && VatMode::EXEMPT !== $profile && !DealSales::exemptService($item, $profile)) {
                throw new ValidationFailed('Сверьте освобождение от НДС по позиции.');
            }
            $rates[$item->getVatRate() ?? 'exempt'] = $item->getVatRate();
        }
        if (1 !== count($rates)) {
            throw new ValidationFailed('Уточните распределение аванса по ставкам НДС.');
        }
        $rate = array_values($rates)[0];
        if (VatMode::GENERAL === $profile && in_array($rate, [18, 20, 22], true)) {
            $rate = $profile->ratePercentOn($day);
        } elseif (!match ($profile) {
            VatMode::EXEMPT => null === $rate,
            VatMode::GENERAL => in_array($rate, [null, 0, 10], true),
            default => $rate === $profile->ratePercentOn($day),
        }) {
            throw new ValidationFailed('Сверьте ставку НДС с профилем компании на дату аванса.');
        }

        return $rate;
    }
}
