<?php

declare(strict_types=1);

namespace App\Deals\Service;

use App\Cash\Facade\CashFacade;
use App\Company\Enum\CompanyModule;
use App\Company\Enum\VatMode;
use App\Company\Facade\CompanyFacade;
use App\Company\Facade\CompanyModules;
use App\Company\Facade\CompanyTaxProfileFacadeInterface;
use App\Deals\Api\Request\CancelSaleRequest;
use App\Deals\Api\Request\DetachPaymentRequest;
use App\Deals\Api\Request\LinkPaymentRequest;
use App\Deals\Api\Request\PostSaleRequest;
use App\Deals\Entity\Deal;
use App\Deals\Exception\AccessDenied;
use App\Deals\Exception\InvalidDealState;
use App\Deals\Exception\ValidationFailed;
use App\Finance\Facade\FinanceFacade;
use App\Settlement\Facade\SettlementFacade;
use App\Shared\Domain\ValueObject\Money;
use Doctrine\DBAL\Connection;

final readonly class DealSales
{
    public function __construct(
        private Connection $db,
        private CompanyModules $modules,
        private CashFacade $cash,
        private CompanyFacade $companies,
        private CompanyTaxProfileFacadeInterface $profiles,
        private FinanceFacade $finance,
        private SettlementFacade $settlements,
        private SaleBreakdown $breakdowns,
        private DealPaymentAllocator $allocator,
        private DealReturns $returns,
    ) {
    }

    public function adjust(Deal $deal, string $actor, \App\Deals\Api\Request\CorrectSaleRequest|\App\Deals\Api\Request\RefundDealRequest $request): void
    {
        $delta = $this->returns->post($deal, $actor, $request);
        if ($request instanceof \App\Deals\Api\Request\CorrectSaleRequest && $delta?->isPositive()) {
            $this->offset((string) $deal->getCompany()->getId(), (string) $deal->getId(), $actor, $request->saleId, increase: $delta, signedAt: $request->signedAt);
        }
    }

    public function checkProject(string $companyId, string $projectId): void
    {
        $available = array_column($this->companies->allocationProjects($companyId), 'selectable', 'id');
        if (false === ($available[strtolower($projectId)] ?? null)) {
            $message = 'Выберите конкретный проект. Для общих сумм есть проект „Общий“';
            throw new ValidationFailed($message, ['projectId' => $message]);
        }
    }

    public function checkDeduction(string $companyId, \DateTimeImmutable $day, string $amount): void
    {
        $lock = $this->companies->getFinanceLockBefore($companyId);
        if (null !== $lock && $day->format('Y-m-d') < $lock->format('Y-m-d')) {
            throw new ValidationFailed('Период закрыт.');
        }
        if (bccomp($amount, '0', 2) > 0 && VatMode::GENERAL !== $this->profiles->taxProfileOn($companyId, $day)?->vatMode) {
            throw new ValidationFailed('Проверьте налоговый профиль на дату расхода.');
        }
    }

    public function requireWrite(string $companyId, string $actor): void
    {
        if (!$this->companies->financialAccess($companyId, $actor, true)['write'] || in_array(CompanyModule::DEALS->value, $this->modules->disabled($companyId), true)) {
            throw new AccessDenied('Нет прав на проведение.');
        }
    }

    /** Вызывается после блокировки сделки в DealManager. */
    public function post(Deal $deal, string $actor, PostSaleRequest $request): void
    {
        $companyId = (string) $deal->getCompany()->getId();
        $dealId = (string) $deal->getId();
        $party = $deal->getCounterparty()?->getId();
        $fields = (array) $request;
        foreach (['expenseCategories', 'quantities', 'lineAmounts', 'costAmounts', 'costItems', 'previewVersion', 'termsVersion'] as $key) {
            if (!isset($fields[$key])) {
                unset($fields[$key]);
            }
        }
        $payload = json_encode($fields, \JSON_THROW_ON_ERROR);
        $prior = $this->db->fetchAssociative('SELECT request = CAST(? AS jsonb) AS matches, cancelled_at FROM deal_sales WHERE company_id=? AND deal_id=? AND id=?', [$payload, $companyId, $dealId, $request->requestId]);
        if (false !== $prior) {
            if (!$prior['matches'] || null !== $prior['cancelled_at']) {
                throw new ValidationFailed('Документ изменён или отменён. Обновите карточку.');
            }

            return;
        }
        if (!$deal->isConfirmed() || null === $party || $deal->getItems()->isEmpty()) {
            throw new InvalidDealState('Подтвердите сделку с покупателем и позициями.');
        }
        if (null !== $request->projectId) {
            $this->checkProject($companyId, $request->projectId);
        }
        $breakdown = $this->breakdowns->calculate($deal, $request);
        if (null !== $request->previewVersion && ($breakdown['version'] ?? null) !== $request->previewVersion) {
            throw new ValidationFailed('Распределение изменилось. Повторите предварительный расчёт.');
        }
        $lines = $breakdown['lines'] ?? null;
        $partial = null !== $lines;
        if ($this->db->fetchOne('SELECT 1 FROM deal_sales WHERE company_id=? AND counterparty_id=? AND kind=? AND number=? AND signed_at=? AND cancelled_at IS NULL', [$companyId, $party, $request->kind, trim($request->number), $request->signedAt])) {
            throw new ValidationFailed('Документ с таким номером и датой уже проведён.');
        }
        if (!$deal->getAdjustments()->isEmpty()) {
            throw new ValidationFailed('Распределите корректировки по строкам перед проведением.');
        }
        $day = new \DateTimeImmutable($request->recognizedAt);
        $taxDay = new \DateTimeImmutable($request->taxDate);
        $lock = $this->companies->getFinanceLockBefore($companyId);
        $today = new \DateTimeImmutable('today', new \DateTimeZone('Europe/Moscow'));
        if (max($request->signedAt, $request->recognizedAt, $request->taxDate) > $today->format('Y-m-d') || (null !== $lock && min($request->taxDate, $request->recognizedAt) < $lock->format('Y-m-d'))) {
            throw new ValidationFailed('Дата документа в будущем или период закрыт.');
        }
        $mode = $this->profiles->taxProfileOn($companyId, $taxDay)->vatMode ?? throw new ValidationFailed('Настройте налоговый профиль на дату реализации.');
        $rates = match ($mode) {
            VatMode::GENERAL => [0, 10, $mode->ratePercentOn($taxDay)],
            VatMode::EXEMPT => [null],
            default => [$mode->ratePercentOn($taxDay)],
        };
        $gross = Money::fromString($request->gross, 'RUB');
        $vat = Money::fromMinor(0, 'RUB');
        $sum = $vat;
        foreach ($deal->getItems() as $item) {
            $line = $lines[(string) $item->getId()] ?? null;
            if ($partial && null === $line) {
                continue;
            }
            if (null === $item->getVatAmount() || (!in_array($item->getVatRate(), $rates, true) && !self::exemptService($item, $mode))) {
                throw new ValidationFailed('Проверьте условия НДС по позиции «'.$item->getName().'».');
            }
            $vat = $vat->add(Money::fromString($line['vat'] ?? $item->getVatAmount(), 'RUB'));
            $sum = $sum->add(Money::fromString($line['gross'] ?? $item->getAmount(), 'RUB'));
        }
        if (!$gross->equals($sum) || (!$partial && !$gross->equals(Money::fromString($deal->getTotalAmount(), 'RUB')))) {
            throw new ValidationFailed('Сумма документа с НДС отличается от суммы выбранных позиций.');
        }
        if ($this->db->fetchOne('SELECT 1 FROM deal_payments WHERE company_id=? AND deal_id=? AND coalesce(assigned_at,paid_at)>? AND gross>reassigned AND detached_at IS NULL', [$companyId, $dealId, $request->recognizedAt])) {
            throw new ValidationFailed('Отвяжите платежи после даты реализации и привяжите их после проведения.');
        }
        $costDocument = null;
        if (!$deal->getCharges()->isEmpty()) {
            if (null === $request->confirmedCost || (null !== $request->expenseCategoryId && null !== $request->expenseCategories) || 0 !== bccomp($request->confirmedCost, $breakdown['manual'] ?? $deal->getTotalDirectCost(), 2)) {
                throw new ValidationFailed('Подтвердите сумму ещё не учтённых прямых расходов и выберите статью.');
            }
            $costMode = $this->profiles->taxProfileOn($companyId, $day)?->vatMode;
            $amounts = [];
            $types = [];
            $total = '0.00';
            foreach ($deal->getCharges() as $charge) {
                $type = (string) $charge->getChargeType()?->getId();
                if (null === $charge->expenseCategoryId()) {
                    $types[$type] = true;
                }
                $category = $charge->expenseCategoryId() ?? $request->expenseCategoryId ?? $request->expenseCategories[$type] ?? null;
                if (null === $category) {
                    throw new ValidationFailed('Выберите статью для каждого типа расхода.');
                }
                $category = strtolower($category);
                $part = $breakdown['charges'][(string) $charge->getId()] ?? null;
                $cost = $part['amount'] ?? $charge->cost();
                if (0 === bccomp($cost, '0', 2)) {
                    continue;
                }
                $amounts[$category] = bcadd($amounts[$category] ?? '0', $cost, 2);
                $total = bcadd($total, $cost, 2);
                if (!$partial && $charge->getRecognizedAt()->format('Y-m-d') !== $request->recognizedAt) {
                    throw new ValidationFailed('Дата расхода отличается от даты реализации. Требуется отдельное разнесение.');
                }
                if (bccomp($part['deductible'] ?? $charge->getDeductibleVat() ?? '0', '0', 2) > 0 && VatMode::GENERAL !== $costMode) {
                    throw new ValidationFailed('Налоговый профиль не допускает вычет входного НДС.');
                }
            }
            if ((null !== $request->expenseCategories && count($types) !== count($request->expenseCategories)) || 0 !== bccomp($total, $request->confirmedCost, 2)) {
                throw new ValidationFailed('Проверьте разбивку прямых расходов.');
            }
            try {
                $costDocument = [] === $amounts ? null : $this->finance->postDealCost($companyId, $day, trim($request->number), $amounts, $request->projectId, $request->centerId);
            } catch (\DomainException $e) {
                if ('Выберите доступную статью ввода прямых расходов.' !== $e->getMessage()) {
                    throw $e;
                }
                throw new ValidationFailed('Статья не найдена');
            }
        }
        $financeId = $this->finance->postDealSale($companyId, $party, $day, trim($request->number), $gross->subtract($vat)->toDecimalString(), $request->categoryId, $request->projectId, $request->centerId);
        $this->db->insert('deal_sales', [
            'id' => $request->requestId, 'company_id' => $companyId, 'deal_id' => $dealId,
            'counterparty_id' => $party, 'actor_id' => $actor, 'kind' => $request->kind,
            'number' => trim($request->number), 'signed_at' => $request->signedAt, 'recognized_at' => $request->recognizedAt,
            'tax_date' => $request->taxDate, 'due_date' => $request->dueDate,
            'gross' => $gross->toDecimalString(), 'vat' => $vat->toDecimalString(),
            'cost_document_id' => $costDocument,
            'finance_id' => $financeId, 'request' => $payload,
            'breakdown' => null === $breakdown ? null : json_encode($breakdown, \JSON_THROW_ON_ERROR),
        ]);
        $result = $this->settlements->postDealReceivable($companyId, $actor, $request->requestId, $financeId, $gross, $day, new \DateTimeImmutable($request->dueDate));
        $this->db->update('deal_sales', ['settlement_id' => $result->documentId, 'item_id' => $result->itemId], ['company_id' => $companyId, 'id' => $request->requestId]);
        $this->offset($companyId, $dealId, $actor, $request->requestId);
    }

    public function linkPayment(Deal $deal, string $actor, LinkPaymentRequest $request): void
    {
        $companyId = (string) $deal->getCompany()->getId();
        $dealId = (string) $deal->getId();
        $cash = $this->cash->dealPayment($companyId, $request->cashId);
        if (!$deal->isConfirmed() || null === $cash->counterpartyId || $cash->counterpartyId !== $deal->getCounterparty()?->getId()) {
            throw new ValidationFailed('Проверьте покупателя и статус сделки.');
        }
        if (null !== $request->saleAmounts || null !== $request->advances) {
            $this->allocator->apply($deal, $actor, $cash, $request);

            return;
        }
        $existing = $this->db->fetchOne('SELECT id FROM deal_payments WHERE company_id=? AND cash_id=? AND deal_id=? AND detached_at IS NULL AND distribution_hash IS NULL', [$companyId, $cash->id, $dealId]);
        if ($existing === strtolower($request->requestId)) {
            return;
        }
        if ($this->db->fetchOne('SELECT 1 FROM deal_payments WHERE company_id=? AND cash_id=? AND detached_at IS NULL', [$companyId, $cash->id])) {
            throw new ValidationFailed('Платёж уже привязан.');
        }
        $paidAt = $cash->occurredAt->format('Y-m-d');
        if ($this->db->fetchOne('SELECT 1 FROM deal_payments WHERE company_id=? AND deal_id=? AND paid_at>? AND gross>reassigned AND detached_at IS NULL', [$companyId, $dealId, $paidAt])) {
            throw new ValidationFailed('Привязывайте платежи по порядку дат. Сначала отвяжите более поздние платежи.');
        }
        $assigned = $this->settlements->dealAssignmentDate($companyId, $actor, $cash->id, $cash->occurredAt);
        $scheduled = $this->allocator->schedule($companyId, $this->outstanding($companyId, $dealId, null), $assigned->format('Y-m-d'));
        $sales = array_merge([], ...array_values($scheduled));
        usort($sales, static fn (array $a, array $b): int => [$a['recognized_at'], $a['created_at'], $a['id']] <=> [$b['recognized_at'], $b['created_at'], $b['id']]);
        $due = Money::fromMinor(0, 'RUB');
        foreach ($sales as $entry) {
            if ($entry['recognized_at'] <= $assigned->format('Y-m-d')) {
                $due = $due->add(Money::fromString($entry['due'], 'RUB'));
            }
        }
        $advance = $cash->amount->compareTo($due) > 0 ? $cash->amount->subtract($due) : Money::fromMinor(0, 'RUB');
        $rate = $advance->isPositive() ? $this->allocator->advanceRate($deal, $assigned) : null;
        $result = $this->settlements->registerDealPayment($companyId, $actor, $request->requestId, $cash->id, $cash->occurredAt, $advance->isPositive());
        $this->db->insert('deal_payments', [
            'id' => $request->requestId, 'company_id' => $companyId, 'deal_id' => $dealId,
            'cash_id' => $cash->id, 'actor_id' => $actor, 'paid_at' => $paidAt, 'assigned_at' => $assigned->format('Y-m-d'), 'gross' => $cash->amount->toDecimalString(),
            'vat_rate' => $rate, 'advance_vat' => $advance->includedVat($rate ?? 0)->toDecimalString(),
            'settlement_id' => $result->documentId, 'item_id' => $result->itemId,
        ]);
        $this->offset($companyId, $dealId, $actor, paymentId: $request->requestId, sales: $sales);
    }

    public static function exemptService(\App\Deals\Entity\DealItem $item, VatMode $profile): bool
    {
        return VatMode::GENERAL === $profile && \App\Deals\Enum\DealItemKind::SERVICE === $item->getKind() && 'exempt' === $item->getVatMode() && null === $item->getVatRate();
    }

    public static function offsetVat(Money $amount, Money $paid, Money $vatLeft, int $rate): Money
    {
        if (!$amount->isPositive() || $amount->compareTo($paid) > 0 || $vatLeft->isNegative() || $vatLeft->compareTo($paid) > 0) {
            throw new ValidationFailed('Проверьте сумму и остаток НДС по основанию.');
        }
        // После серии частичных списаний налог не может превышать оставшуюся сумму с НДС.
        $minimum = $vatLeft->subtract($paid->subtract($amount));
        $vat = $amount->includedVat($rate);
        if ($vat->compareTo($minimum) < 0) {
            return $minimum;
        }

        return $paid->equals($amount) || $vat->compareTo($vatLeft) > 0 ? $vatLeft : $vat;
    }

    /** @return array<string,array<string,mixed>> */
    private function outstanding(string $companyId, string $dealId, ?string $saleId): array
    {
        $rows = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT s.id,s.item_id,s.recognized_at,s.created_at,s.gross+coalesce((SELECT sum(c.debt_delta) FROM deal_corrections c WHERE c.company_id=s.company_id AND c.sale_id=s.id),0)-coalesce(sum(o.gross),0) AS due
            FROM deal_sales s LEFT JOIN deal_offsets o ON o.company_id=s.company_id AND o.sale_id=s.id AND o.reversed_at IS NULL
            WHERE s.company_id=? AND s.deal_id=? AND s.cancelled_at IS NULL AND (CAST(? AS uuid) IS NULL OR s.id=?)
            GROUP BY s.id
            ORDER BY s.recognized_at,s.created_at,s.id
            SQL, [$companyId, $dealId, $saleId, $saleId]);

        return array_column($rows, null, 'id');
    }

    /** @param list<array<string,mixed>>|null $sales */
    private function offset(string $companyId, string $dealId, string $actor, ?string $saleId = null, ?string $paymentId = null, ?Money $increase = null, ?string $signedAt = null, ?array $sales = null): void
    {
        $sales ??= array_values($this->outstanding($companyId, $dealId, $saleId));
        if ([] === $sales) {
            return;
        }
        $payments = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT p.item_id,p.id,coalesce(p.assigned_at,p.paid_at) AS assigned_at,p.created_at,p.vat_rate,p.gross-p.reassigned-p.unallocated-coalesce((SELECT sum(r.gross) FROM deal_refunds r WHERE r.company_id=p.company_id AND r.payment_id=p.id),0)-coalesce(sum(o.gross),0) AS available,
                p.advance_vat-coalesce((SELECT sum(r.vat) FROM deal_refunds r WHERE r.company_id=p.company_id AND r.payment_id=p.id),0)-coalesce(sum(o.vat),0) AS vat_left
            FROM deal_payments p LEFT JOIN deal_offsets o ON o.company_id=p.company_id AND o.payment_id=p.id AND o.reversed_at IS NULL
            WHERE p.company_id=? AND p.deal_id=? AND p.detached_at IS NULL AND (CAST(? AS uuid) IS NULL OR p.id=?)
            GROUP BY p.id HAVING p.gross-p.reassigned-p.unallocated-coalesce((SELECT sum(r.gross) FROM deal_refunds r WHERE r.company_id=p.company_id AND r.payment_id=p.id),0)>coalesce(sum(o.gross),0)
            ORDER BY coalesce(p.assigned_at,p.paid_at),p.paid_at,p.created_at,p.id
            SQL, [$companyId, $dealId, $paymentId, $paymentId]);
        $i = 0;
        foreach ($sales as $sale) {
            $due = $increase ?? Money::fromString($sale['due'], 'RUB');
            while ($due->isPositive() && isset($payments[$i])) {
                $payment = $payments[$i];
                $paid = Money::fromString($payment['available'], 'RUB');
                $amount = $due->compareTo($paid) < 0 ? $due : $paid;
                $date = max($signedAt ?? $sale['recognized_at'], $payment['assigned_at']);
                $allocation = $this->settlements->offsetDealPayment($companyId, $actor, $sale['item_id'], $payment['item_id'], $amount, new \DateTimeImmutable($date));
                $vatLeft = Money::fromString($payment['vat_left'], 'RUB');
                $vat = Money::fromMinor(0, 'RUB');
                if ($vatLeft->isPositive() && (null !== $increase || [$payment['assigned_at'], $payment['created_at']] < [$sale['recognized_at'], $sale['created_at']])) {
                    $vat = self::offsetVat($amount, $paid, $vatLeft, (int) $payment['vat_rate']);
                }
                $this->db->insert('deal_offsets', ['company_id' => $companyId, 'id' => $allocation, 'sale_id' => $sale['id'], 'payment_id' => $payment['id'], 'effective_at' => $date, 'gross' => $amount->toDecimalString(), 'vat' => $vat->toDecimalString()]);
                $due = $due->subtract($amount);
                $payments[$i]['available'] = $paid->subtract($amount)->toDecimalString();
                $payments[$i]['vat_left'] = $vatLeft->subtract($vat)->toDecimalString();
                if ($amount->equals($paid)) {
                    ++$i;
                }
            }
        }
    }

    public function cancel(Deal $deal, string $actor, CancelSaleRequest $request): void
    {
        $companyId = (string) $deal->getCompany()->getId();
        $sale = $this->db->fetchAssociative('SELECT * FROM deal_sales WHERE company_id=? AND deal_id=? AND id=?', [$companyId, $deal->getId(), $request->saleId]);
        if (!$sale) {
            throw new ValidationFailed('Реализация не найдена.');
        }
        if ($this->db->fetchOne('SELECT 1 FROM deal_corrections WHERE company_id=? AND sale_id=?', [$companyId, $sale['id']])) {
            throw new ValidationFailed('Есть подписанные корректировки. Оформите новую корректировку.');
        }
        if ($this->db->fetchOne("SELECT 1 FROM deal_amendments WHERE company_id=? AND deal_id=? AND jsonb_exists(after_state->'protectedSales', CAST(? AS text))", [$companyId, $deal->getId(), $sale['id']])) {
            throw new ValidationFailed('Остаток по акту закреплён дополнительным соглашением. Оформите корректировку.');
        }
        if (null !== $sale['cancelled_at']) {
            return;
        }
        $lock = $this->companies->getFinanceLockBefore($companyId);
        if (null !== $lock && min($sale['tax_date'], $sale['recognized_at']) < $lock->format('Y-m-d')) {
            throw new ValidationFailed('Период закрыт.');
        }
        $this->finance->getSettlementSourceForUpdate($companyId, $sale['finance_id']);
        $offsets = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT o.id,o.effective_at,o.payment_id,o.gross,p.created_at,coalesce(p.assigned_at,p.paid_at) AS assigned_at
            FROM deal_offsets o JOIN deal_payments p ON p.company_id=o.company_id AND p.id=o.payment_id
            WHERE o.company_id=? AND o.sale_id=? AND o.reversed_at IS NULL ORDER BY o.effective_at DESC,o.id
            SQL, [$companyId, $sale['id']]);
        foreach ($offsets as $offset) {
            // Возвращаем именно прежний аванс. Оплата погашенного долга ждёт решения финансиста.
            $hold = [$offset['assigned_at'], $offset['created_at']] >= [$sale['recognized_at'], $sale['created_at']];
            $this->settlements->reverseDealOffset($companyId, $actor, $offset['id'], new \DateTimeImmutable($offset['effective_at']), $request->reason, $hold);
            if ($hold) {
                $this->db->executeStatement('UPDATE deal_payments SET unallocated=unallocated+? WHERE company_id=? AND id=?', [$offset['gross'], $companyId, $offset['payment_id']]);
            }
        }
        $lastOffset = $this->db->fetchOne('SELECT MAX(effective_at) FROM deal_offsets WHERE company_id=? AND sale_id=?', [$companyId, $sale['id']]);
        $debtDay = new \DateTimeImmutable(max($sale['recognized_at'], (string) $lastOffset));
        $this->settlements->reverseDealDocument($companyId, $actor, $sale['settlement_id'], $request->requestId, $debtDay, $request->reason);
        $this->finance->cancelDealSale($companyId, $sale['finance_id'], $actor);
        if (null !== $sale['cost_document_id']) {
            $this->finance->cancelDealSale($companyId, $sale['cost_document_id'], $actor);
        }
        $this->db->executeStatement('UPDATE deal_offsets SET reversed_at=now() WHERE company_id=? AND sale_id=? AND reversed_at IS NULL', [$companyId, $sale['id']]);
        $this->db->executeStatement('UPDATE deal_sales SET cancelled_at=now(), cancelled_by=?, cancellation_reason=? WHERE company_id=? AND id=?', [$actor, $request->reason, $companyId, $sale['id']]);
    }

    public function detach(Deal $deal, string $actor, DetachPaymentRequest $request): void
    {
        $companyId = (string) $deal->getCompany()->getId();
        $row = $this->db->fetchAssociative('SELECT * FROM deal_payments WHERE company_id=? AND deal_id=? AND id=?', [$companyId, $deal->getId(), $request->paymentId]);
        if (!$row) {
            throw new ValidationFailed('Платёж не найден.');
        }
        if (null !== $row['detached_at']) {
            return;
        }
        $lock = $this->companies->getFinanceLockBefore($companyId);
        if (null !== $lock && $row['paid_at'] < $lock->format('Y-m-d')) {
            throw new ValidationFailed('Период платежа закрыт.');
        }
        if ($this->db->fetchOne(<<<'SQL'
            SELECT 1 FROM deal_payments p WHERE p.company_id=? AND p.cash_id=? AND p.detached_at IS NULL AND (
                EXISTS (SELECT 1 FROM deal_refunds r WHERE r.company_id=p.company_id AND r.payment_id=p.id)
                OR EXISTS (SELECT 1 FROM deal_offsets o JOIN deal_corrections c ON c.company_id=o.company_id AND c.sale_id=o.sale_id
                    WHERE o.company_id=p.company_id AND o.payment_id=p.id AND o.reversed_at IS NULL))
            SQL, [$companyId, $row['cash_id']])) {
            throw new ValidationFailed('Есть возврат или корректировка по распределению платежа.');
        }
        if ($this->allocator->detachDistribution($deal, $actor, $row, $request)) {
            return;
        }
        if ($this->db->fetchOne('SELECT 1 FROM deal_payments WHERE company_id=? AND deal_id=? AND (paid_at, created_at, id) > (?,?,?) AND gross>reassigned AND detached_at IS NULL', [$companyId, $deal->getId(), $row['paid_at'], $row['created_at'], $row['id']])) {
            throw new ValidationFailed('Сначала отвяжите последующие платежи.');
        }
        $this->cash->getSettlementSourceForUpdate($companyId, $row['cash_id']);
        foreach ($this->db->fetchAllAssociative('SELECT id, effective_at FROM deal_offsets WHERE company_id=? AND payment_id=? AND reversed_at IS NULL ORDER BY effective_at DESC,id DESC', [$companyId, $row['id']]) as $offset) {
            $day = new \DateTimeImmutable($offset['effective_at']);
            $this->settlements->reverseDealOffset($companyId, $actor, $offset['id'], $day, $request->reason);
            $this->db->executeStatement('UPDATE deal_offsets SET reversed_at=now() WHERE company_id=? AND id=?', [$companyId, $offset['id']]);
        }
        $this->db->executeStatement('UPDATE deal_payments SET detached_at=now(), detached_by=?, detach_reason=? WHERE company_id=? AND id=?', [$actor, $request->reason, $companyId, $row['id']]);
    }
}
