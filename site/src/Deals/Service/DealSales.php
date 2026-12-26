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
    ) {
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
        if (null === $request->expenseCategories) {
            unset($fields['expenseCategories']);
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
        if ($this->db->fetchOne('SELECT 1 FROM deal_sales WHERE company_id=? AND deal_id=? AND cancelled_at IS NULL', [$companyId, $dealId])) {
            throw new InvalidDealState('Реализация уже проведена.');
        }
        if ($this->db->fetchOne('SELECT 1 FROM deal_sales WHERE company_id=? AND counterparty_id=? AND kind=? AND number=? AND signed_at=? AND cancelled_at IS NULL', [$companyId, $party, $request->kind, trim($request->number), $request->signedAt])) {
            throw new ValidationFailed('Документ с таким номером и датой уже проведён по другой сделке.');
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
            if (null === $item->getVatAmount() || (!in_array($item->getVatRate(), $rates, true) && !$this->exemptService($item, $mode))) {
                throw new ValidationFailed('Проверьте условия НДС по позиции «'.$item->getName().'».');
            }
            $vat = $vat->add(Money::fromString($item->getVatAmount(), 'RUB'));
            $sum = $sum->add(Money::fromString($item->getAmount(), 'RUB'));
        }
        if (!$gross->equals($sum) || !$gross->equals(Money::fromString($deal->getTotalAmount(), 'RUB'))) {
            throw new ValidationFailed('Сумма документа с НДС отличается от суммы сделки.');
        }
        if ($this->db->fetchOne('SELECT 1 FROM deal_payments WHERE company_id=? AND deal_id=? AND paid_at>? AND detached_at IS NULL', [$companyId, $dealId, $request->recognizedAt])) {
            throw new ValidationFailed('Отвяжите платежи после даты реализации и привяжите их после проведения.');
        }
        $costDocument = null;
        if (!$deal->getCharges()->isEmpty()) {
            if (null === $request->confirmedCost || (null === $request->expenseCategoryId) === (null === $request->expenseCategories) || 0 !== bccomp($request->confirmedCost, $deal->getTotalDirectCost(), 2)) {
                throw new ValidationFailed('Подтвердите сумму ещё не учтённых прямых расходов и выберите статью.');
            }
            $costMode = $this->profiles->taxProfileOn($companyId, $day)?->vatMode;
            $amounts = [];
            $types = [];
            $total = '0.00';
            foreach ($deal->getCharges() as $charge) {
                $type = (string) $charge->getChargeType()?->getId();
                $types[$type] = true;
                $category = $request->expenseCategoryId ?? $request->expenseCategories[$type] ?? null;
                if (null === $category) {
                    throw new ValidationFailed('Выберите статью для каждого типа расхода.');
                }
                $category = strtolower($category);
                $amounts[$category] = bcadd($amounts[$category] ?? '0', $charge->cost(), 2);
                $total = bcadd($total, $charge->cost(), 2);
                if ($charge->getRecognizedAt()->format('Y-m-d') !== $request->recognizedAt) {
                    throw new ValidationFailed('Дата расхода отличается от даты реализации. Требуется отдельное разнесение.');
                }
                if (bccomp($charge->getDeductibleVat() ?? '0', '0', 2) > 0 && VatMode::GENERAL !== $costMode) {
                    throw new ValidationFailed('Налоговый профиль не допускает вычет входного НДС.');
                }
            }
            if ((null !== $request->expenseCategories && count($types) !== count($request->expenseCategories)) || 0 !== bccomp($total, $request->confirmedCost, 2)) {
                throw new ValidationFailed('Проверьте разбивку прямых расходов.');
            }
            $costDocument = $this->finance->postDealCost($companyId, $day, trim($request->number), $amounts, $request->projectId, $request->centerId);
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
        ]);
        $result = $this->settlements->postDealReceivable($companyId, $actor, $request->requestId, $financeId, $gross, $day, new \DateTimeImmutable($request->dueDate));
        $this->db->update('deal_sales', ['settlement_id' => $result->documentId, 'item_id' => $result->itemId], ['company_id' => $companyId, 'id' => $request->requestId]);
        $this->offset($companyId, $dealId, $actor);
    }

    public function linkPayment(Deal $deal, string $actor, LinkPaymentRequest $request): void
    {
        $companyId = (string) $deal->getCompany()->getId();
        $dealId = (string) $deal->getId();
        $cash = $this->cash->dealPayment($companyId, $request->cashId);
        if (!$deal->isConfirmed() || null === $cash->counterpartyId || $cash->counterpartyId !== $deal->getCounterparty()?->getId()) {
            throw new ValidationFailed('Проверьте покупателя и статус сделки.');
        }
        $existing = $this->db->fetchOne('SELECT id FROM deal_payments WHERE company_id=? AND cash_id=? AND deal_id=? AND detached_at IS NULL', [$companyId, $cash->id, $dealId]);
        if ($existing === strtolower($request->requestId)) {
            return;
        }
        if ($this->db->fetchOne('SELECT 1 FROM deal_payments WHERE company_id=? AND cash_id=? AND detached_at IS NULL', [$companyId, $cash->id])) {
            throw new ValidationFailed('Платёж уже привязан.');
        }
        $paidAt = $cash->occurredAt->format('Y-m-d');
        if ($this->db->fetchOne('SELECT 1 FROM deal_payments WHERE company_id=? AND deal_id=? AND paid_at>? AND detached_at IS NULL', [$companyId, $dealId, $paidAt])) {
            throw new ValidationFailed('Привязывайте платежи по порядку дат. Сначала отвяжите более поздние платежи.');
        }
        $balance = $this->db->fetchOne('SELECT s.gross - COALESCE(SUM(o.gross),0) FROM deal_sales s LEFT JOIN deal_offsets o ON o.company_id=s.company_id AND o.sale_id=s.id AND o.reversed_at IS NULL WHERE s.company_id=? AND s.deal_id=? AND s.cancelled_at IS NULL AND s.recognized_at<=? GROUP BY s.id', [$companyId, $dealId, $paidAt]);
        $due = Money::fromString(false === $balance ? '0' : (string) $balance, 'RUB');
        $advance = $cash->amount->compareTo($due) > 0 ? $cash->amount->subtract($due) : Money::fromMinor(0, 'RUB');
        $rate = null;
        if ($advance->isPositive()) {
            $rates = [];
            $profile = $this->profiles->taxProfileOn($companyId, $cash->occurredAt)->vatMode ?? throw new ValidationFailed('Укажите налоговый профиль на дату аванса.');
            foreach ($deal->getItems() as $item) {
                if (null === $item->getVatMode()) {
                    throw new ValidationFailed('Для аванса нужны условия НДС по договору.');
                }
                if (null === $item->getVatRate() && VatMode::EXEMPT !== $profile && !$this->exemptService($item, $profile)) {
                    throw new ValidationFailed('Сверьте освобождение от НДС по позиции.');
                }
                $rates[$item->getVatRate() ?? 'exempt'] = $item->getVatRate();
            }
            if (1 !== count($rates)) {
                throw new ValidationFailed('Уточните распределение аванса по ставкам НДС.');
            }
            $rate = array_values($rates)[0];
            if (VatMode::GENERAL === $profile && in_array($rate, [18, 20, 22], true)) {
                $rate = $profile->ratePercentOn($cash->occurredAt);
            } elseif (!match ($profile) {
                VatMode::EXEMPT => null === $rate,
                VatMode::GENERAL => in_array($rate, [null, 0, 10], true),
                default => $rate === $profile->ratePercentOn($cash->occurredAt),
            }) {
                throw new ValidationFailed('Сверьте ставку НДС с профилем компании на дату аванса.');
            }
        }
        $result = $this->settlements->registerDealPayment($companyId, $actor, $request->requestId, $cash->id, $cash->occurredAt, $advance->isPositive());
        $this->db->insert('deal_payments', [
            'id' => $request->requestId, 'company_id' => $companyId, 'deal_id' => $dealId,
            'cash_id' => $cash->id, 'actor_id' => $actor, 'paid_at' => $paidAt, 'gross' => $cash->amount->toDecimalString(),
            'vat_rate' => $rate, 'advance_vat' => $advance->includedVat($rate ?? 0)->toDecimalString(),
            'settlement_id' => $result->documentId, 'item_id' => $result->itemId,
        ]);
        $this->offset($companyId, $dealId, $actor);
    }

    private function exemptService(\App\Deals\Entity\DealItem $item, VatMode $profile): bool
    {
        return VatMode::GENERAL === $profile && \App\Deals\Enum\DealItemKind::SERVICE === $item->getKind() && 'exempt' === $item->getVatMode() && null === $item->getVatRate();
    }

    private function offset(string $companyId, string $dealId, string $actor): void
    {
        $sale = $this->db->fetchAssociative('SELECT * FROM deal_sales WHERE company_id=? AND deal_id=? AND cancelled_at IS NULL', [$companyId, $dealId]);
        if (!$sale) {
            return;
        }
        $total = $this->db->fetchOne('SELECT COALESCE(SUM(gross),0) FROM deal_offsets WHERE company_id=? AND sale_id=? AND reversed_at IS NULL', [$companyId, $sale['id']]);
        $due = Money::fromString($sale['gross'], 'RUB')->subtract(Money::fromString((string) $total, 'RUB'));
        $payments = $this->db->fetchAllAssociative('SELECT p.* FROM deal_payments p WHERE company_id=? AND deal_id=? AND detached_at IS NULL AND NOT EXISTS (SELECT 1 FROM deal_offsets o WHERE o.company_id=p.company_id AND o.payment_id=p.id AND o.reversed_at IS NULL) ORDER BY paid_at, created_at, id', [$companyId, $dealId]);
        foreach ($payments as $payment) {
            if (!$due->isPositive()) {
                break;
            }
            $paid = Money::fromString($payment['gross'], 'RUB');
            $amount = $due->compareTo($paid) < 0 ? $due : $paid;
            $date = max($sale['recognized_at'], $payment['paid_at']);
            $allocation = $this->settlements->offsetDealPayment($companyId, $actor, $sale['item_id'], $payment['item_id'], $amount, new \DateTimeImmutable($date));
            $vat = $payment['paid_at'] < $sale['recognized_at'] || ($payment['paid_at'] === $sale['recognized_at'] && $payment['created_at'] < $sale['created_at']) ? $amount->includedVat((int) $payment['vat_rate']) : Money::fromMinor(0, 'RUB');
            $this->db->insert('deal_offsets', ['company_id' => $companyId, 'id' => $allocation, 'sale_id' => $sale['id'], 'payment_id' => $payment['id'], 'effective_at' => $date, 'gross' => $amount->toDecimalString(), 'vat' => $vat->toDecimalString()]);
            $due = $due->subtract($amount);
        }
    }

    public function cancel(Deal $deal, string $actor, CancelSaleRequest $request): void
    {
        $companyId = (string) $deal->getCompany()->getId();
        $sale = $this->db->fetchAssociative('SELECT * FROM deal_sales WHERE company_id=? AND deal_id=? AND id=?', [$companyId, $deal->getId(), $request->saleId]);
        if (!$sale) {
            throw new ValidationFailed('Реализация не найдена.');
        }
        if (null !== $sale['cancelled_at']) {
            return;
        }
        $day = new \DateTimeImmutable($sale['recognized_at']);
        $lock = $this->companies->getFinanceLockBefore($companyId);
        if (null !== $lock && min($sale['tax_date'], $sale['recognized_at']) < $lock->format('Y-m-d')) {
            throw new ValidationFailed('Период закрыт.');
        }
        if ($this->db->fetchOne('SELECT 1 FROM deal_payments WHERE company_id=? AND deal_id=? AND created_at>? AND detached_at IS NULL', [$companyId, $deal->getId(), $sale['created_at']])) {
            throw new ValidationFailed('Сначала отвяжите платежи, добавленные после проведения.');
        }
        $this->finance->getSettlementSourceForUpdate($companyId, $sale['finance_id']);
        foreach ($this->db->fetchAllAssociative('SELECT id, effective_at FROM deal_offsets WHERE company_id=? AND sale_id=? AND reversed_at IS NULL ORDER BY effective_at DESC, id', [$companyId, $sale['id']]) as $offset) {
            if ($offset['effective_at'] > $sale['recognized_at']) {
                throw new ValidationFailed('Сначала отвяжите последующие платежи.');
            }
            $this->settlements->reverseDealOffset($companyId, $actor, $offset['id'], $day, $request->reason);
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
        if ($this->db->fetchOne('SELECT 1 FROM deal_payments WHERE company_id=? AND deal_id=? AND (paid_at, created_at, id) > (?,?,?) AND detached_at IS NULL', [$companyId, $deal->getId(), $row['paid_at'], $row['created_at'], $row['id']])) {
            throw new ValidationFailed('Сначала отвяжите последующие платежи.');
        }
        $this->cash->getSettlementSourceForUpdate($companyId, $row['cash_id']);
        $offset = $this->db->fetchAssociative('SELECT id, effective_at FROM deal_offsets WHERE company_id=? AND payment_id=? AND reversed_at IS NULL', [$companyId, $row['id']]);
        if ($offset) {
            $day = new \DateTimeImmutable($offset['effective_at']);
            $this->settlements->reverseDealOffset($companyId, $actor, $offset['id'], $day, $request->reason);
            $this->db->executeStatement('UPDATE deal_offsets SET reversed_at=now() WHERE company_id=? AND id=?', [$companyId, $offset['id']]);
        }
        $this->db->executeStatement('UPDATE deal_payments SET detached_at=now(), detached_by=?, detach_reason=? WHERE company_id=? AND id=?', [$actor, $request->reason, $companyId, $row['id']]);
    }
}
