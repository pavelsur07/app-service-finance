<?php

declare(strict_types=1);

namespace App\Deals\Service;

use App\Cash\Facade\CashFacade;
use App\Company\Facade\CompanyFacade;
use App\Deals\Api\Request\CorrectSaleRequest;
use App\Deals\Api\Request\RefundDealRequest;
use App\Deals\Entity\Deal;
use App\Deals\Exception\ValidationFailed;
use App\Finance\Facade\FinanceFacade;
use App\Settlement\Facade\SettlementFacade;
use App\Shared\Domain\ValueObject\Money;
use Doctrine\DBAL\Connection;

final readonly class DealReturns
{
    public function __construct(private Connection $db, private CompanyFacade $companies, private CashFacade $cash, private FinanceFacade $finance, private SettlementFacade $settlements)
    {
    }

    /** DealManager держит блокировку сделки до проведения всех связанных документов. */
    public function post(Deal $deal, string $actor, CorrectSaleRequest|RefundDealRequest $request): ?Money
    {
        $company = (string) $deal->getCompany()->getId();
        $id = (string) $deal->getId();
        if (!$deal->isConfirmed() || 'RUB' !== $deal->getCurrency()) {
            throw new ValidationFailed('Выберите подтверждённую рублёвую сделку.');
        }
        $table = $request instanceof CorrectSaleRequest ? 'deal_corrections' : 'deal_refunds';
        $payload = json_encode($request, \JSON_THROW_ON_ERROR);
        $prior = $this->db->fetchAssociative("SELECT request=CAST(? AS jsonb) AS matches FROM $table WHERE company_id=? AND deal_id=? AND id=?", [$payload, $company, $id, $request->requestId]);
        if ($prior) {
            if (!$prior['matches']) {
                throw new ValidationFailed('Ключ повтора уже использован для других данных.');
            }

            return null;
        }
        $row = $request instanceof CorrectSaleRequest ? $this->correct($company, $id, $actor, $deal, $request) : $this->refund($company, $id, $actor, $deal, $request);
        $this->db->insert($table, $row + ['id' => $request->requestId, 'company_id' => $company, 'deal_id' => $id, 'actor_id' => $actor, 'request' => $payload]);

        return isset($row['debt_delta']) ? self::rub($row['debt_delta']) : null;
    }

    /** @return array<string,mixed> */
    private function correct(string $company, string $id, string $actor, Deal $deal, CorrectSaleRequest $request): array
    {
        $sale = $this->db->fetchAssociative(<<<'SQL'
            SELECT s.*, s.gross-coalesce(sum(o.gross),0) AS balance, greatest(s.signed_at,s.recognized_at,s.tax_date,max(o.effective_at)) AS earliest
            FROM deal_sales s LEFT JOIN deal_offsets o ON o.company_id=s.company_id AND o.sale_id=s.id AND o.reversed_at IS NULL
            WHERE s.company_id=? AND s.deal_id=? AND s.id=? AND s.cancelled_at IS NULL GROUP BY s.id
            SQL, [$company, $id, $request->saleId]);
        if (!$sale || $request->signedAt < $sale['earliest']) {
            throw new ValidationFailed('Проверьте акт и дату последнего зачёта.');
        }
        $day = new \DateTimeImmutable($request->signedAt);
        $this->assertOpen($company, $day);
        $previous = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT c.id,c.signed_at,c.debt_delta,c.lines,c.payable_item_id,max(r.paid_at) AS last_refund,
                c.payable-coalesce(sum(r.gross),0)-coalesce((SELECT sum((later.credits->(c.id::text)->>'amount')::numeric)
                    FROM deal_corrections later WHERE later.company_id=c.company_id AND later.sale_id=c.sale_id),0) AS available
            FROM deal_corrections c LEFT JOIN deal_refunds r ON r.company_id=c.company_id AND r.correction_id=c.id
            WHERE c.company_id=? AND c.sale_id=? GROUP BY c.id ORDER BY c.signed_at,c.created_at,c.id
            SQL, [$company, $sale['id']]);
        $balance = self::rub($sale['balance']);
        $lines = json_decode($sale['breakdown'] ?? '{}', true, 512, \JSON_THROW_ON_ERROR)['lines'] ?? null;
        $totals = [];
        foreach ($deal->getItems() as $item) {
            $key = (string) $item->getId();
            if (null === $lines || isset($lines[$key])) {
                $totals[$key] = [self::rub($lines[$key]['gross'] ?? $item->getAmount()), self::rub($lines[$key]['vat'] ?? (string) $item->getVatAmount()), $item->getVatRate()];
            }
        }
        foreach ($previous as $entry) {
            if ($request->signedAt < $entry['signed_at']) {
                throw new ValidationFailed('Проводите корректировки в порядке дат.');
            }
            $balance = $balance->add(self::rub($entry['debt_delta']));
            foreach (json_decode($entry['lines'], true, 512, \JSON_THROW_ON_ERROR) as $key => $part) {
                [$base, $left, $rate] = $totals[$key] ?? throw new ValidationFailed('Не найдена исходная позиция корректировки.');
                $totals[$key] = [$base->add(self::rub($part['gross'])), $left->add(self::rub($part['vat'])), $rate];
            }
        }
        $gross = $vat = self::rub('0');
        $diff = [];
        foreach ($request->lineAmounts as $key => $amount) {
            [$base,$left,$rate] = $totals[$key] ?? throw new ValidationFailed('Позиция не входит в акт.');
            $part = self::rub($amount);
            $tax = $request->increase ? $part->includedVat((int) $rate) : DealSales::offsetVat($part, $base, $left, (int) $rate);
            if (!$request->increase) {
                $part = $part->negate();
                $tax = $tax->negate();
            }
            $diff[$key] = ['gross' => $part->toDecimalString(), 'vat' => $tax->toDecimalString(), 'rate' => $rate];
            $gross = $gross->add($part);
            $vat = $vat->add($tax);
        }
        if ($gross->abs()->compareTo(self::rub('9999999999999.99')) > 0) {
            throw new ValidationFailed('Сумма корректировки превышает лимит документа.');
        }
        $credits = [];
        $used = self::rub('0');
        foreach ($previous as $entry) {
            if (!$gross->isPositive() || $gross->equals($used)) {
                break;
            }
            if ($entry['last_refund'] > $request->signedAt) {
                throw new ValidationFailed('Увеличение раньше возврата по корректировке. Проверьте даты.');
            }
            $available = self::rub($entry['available']);
            if (!$available->isPositive()) {
                continue;
            }
            $part = $gross->subtract($used);
            if ($part->compareTo($available) > 0) {
                $part = $available;
            }
            $credits[$entry['id']] = ['amount' => $part->toDecimalString(), 'document' => $this->settlements->correctDealDebt($company, $actor, $entry['payable_item_id'], $part->negate(), $day, $request->reason)];
            $used = $used->add($part);
        }
        $remaining = $balance->add($gross);
        $payable = $remaining->isNegative() ? $remaining->negate() : self::rub('0');
        $debt = $gross->add($payable)->subtract($used);
        $net = $gross->subtract($vat);
        $source = json_decode($sale['request'], true, 512, \JSON_THROW_ON_ERROR);
        $party = $sale['counterparty_id'];
        $number = trim($request->number);

        return [
            'sale_id' => $sale['id'], 'counterparty_id' => $party, 'number' => $number, 'signed_at' => $request->signedAt,
            'lines' => json_encode($diff, \JSON_THROW_ON_ERROR), 'gross' => $gross->toDecimalString(), 'vat' => $vat->toDecimalString(),
            'credits' => json_encode($credits, \JSON_THROW_ON_ERROR), 'credit_used' => $used->toDecimalString(),
            'debt_delta' => $debt->toDecimalString(), 'payable' => $payable->toDecimalString(),
            'finance_id' => $net->isZero() ? null : $this->finance->postDealSale($company, $party, $day, $number, $net->toDecimalString(), $source['categoryId'], $source['projectId'] ?? null, $source['centerId'] ?? null, true),
            'settlement_id' => $debt->isZero() ? null : $this->settlements->correctDealDebt($company, $actor, $sale['item_id'], $debt, $day, $request->reason),
            'payable_item_id' => $payable->isZero() ? null : $this->settlements->dealPayable($company, $actor, $party, $payable, $day, $request->reason),
        ];
    }

    /** @return array<string,mixed> */
    private function refund(string $company, string $id, string $actor, Deal $deal, RefundDealRequest $request): array
    {
        if ((null === $request->paymentId) === (null === $request->correctionId)) {
            throw new ValidationFailed('Укажите ровно одно основание возврата.');
        }
        $cash = $this->cash->dealRefund($company, $request->cashId);
        if (null === $cash->counterpartyId || $cash->counterpartyId !== $deal->getCounterparty()?->getId() || $this->db->fetchOne('SELECT 1 FROM deal_refunds WHERE company_id=? AND cash_id=?', [$company, $cash->id])) {
            throw new ValidationFailed('Проверьте покупателя и повтор выплаты.');
        }
        $day = $cash->occurredAt;
        $this->assertOpen($company, $day);
        $date = $day->format('Y-m-d');
        $advance = null !== $request->paymentId;
        $vat = self::rub('0');
        if ($advance) {
            $row = $this->db->fetchAssociative(<<<'SQL'
                SELECT p.item_id,p.vat_rate,coalesce(p.assigned_at,p.paid_at) AS earliest,
                    p.gross-p.reassigned-p.unallocated-coalesce(sum(o.gross),0)-coalesce((SELECT sum(r.gross) FROM deal_refunds r WHERE r.company_id=p.company_id AND r.payment_id=p.id),0) AS available,
                    p.advance_vat-coalesce(sum(o.vat),0)-coalesce((SELECT sum(r.vat) FROM deal_refunds r WHERE r.company_id=p.company_id AND r.payment_id=p.id),0) AS tax
                FROM deal_payments p LEFT JOIN deal_offsets o ON o.company_id=p.company_id AND o.payment_id=p.id AND o.reversed_at IS NULL
                WHERE p.company_id=? AND p.deal_id=? AND p.id=? AND p.detached_at IS NULL GROUP BY p.id
                SQL, [$company, $id, $request->paymentId]);
        } else {
            $row = $this->db->fetchAssociative(<<<'SQL'
                SELECT c.payable_item_id AS item_id,c.signed_at AS earliest,c.payable-coalesce(sum(r.gross),0)
                    -coalesce((SELECT sum((later.credits->(c.id::text)->>'amount')::numeric) FROM deal_corrections later WHERE later.company_id=c.company_id AND later.sale_id=c.sale_id),0) AS available
                FROM deal_corrections c LEFT JOIN deal_refunds r ON r.company_id=c.company_id AND r.correction_id=c.id
                WHERE c.company_id=? AND c.deal_id=? AND c.id=? GROUP BY c.id
                SQL, [$company, $id, $request->correctionId]);
        }
        if (!$row || $date < $row['earliest'] || $cash->amount->compareTo(self::rub($row['available'])) > 0) {
            throw new ValidationFailed('Проверьте основание, дату и доступный остаток возврата.');
        }
        if ($advance) {
            $vat = DealSales::offsetVat($cash->amount, self::rub($row['available']), self::rub($row['tax']), (int) $row['vat_rate']);
        }

        return $this->settlements->refundDeal($company, $actor, $cash->id, $row['item_id'], $cash->amount, $day, $advance) + [
            'payment_id' => $request->paymentId, 'correction_id' => $request->correctionId, 'cash_id' => $cash->id, 'paid_at' => $date,
            'gross' => $cash->amount->toDecimalString(), 'vat' => $vat->toDecimalString(),
        ];
    }

    private function assertOpen(string $company, \DateTimeImmutable $day): void
    {
        $lock = $this->companies->getFinanceLockBefore($company);
        if (null !== $lock && $day->format('Y-m-d') < $lock->format('Y-m-d')) {
            throw new ValidationFailed('Период закрыт.');
        }
    }

    private static function rub(string $amount): Money
    {
        return Money::fromString($amount, 'RUB');
    }
}
