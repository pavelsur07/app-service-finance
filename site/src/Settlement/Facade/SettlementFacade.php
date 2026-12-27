<?php

declare(strict_types=1);

namespace App\Settlement\Facade;

use App\Settlement\Application\AllocateSettlementAction;
use App\Settlement\Application\ClassifySettlementPaymentAction;
use App\Settlement\Application\CreateSettlementFromFinanceAction;
use App\Settlement\Application\DTO\AllocateSettlementInput;
use App\Settlement\Application\DTO\CreateSettlementFromFinanceInput;
use App\Settlement\Application\DTO\RegisterCashSettlementInput;
use App\Settlement\Application\DTO\ReverseSettlementInput;
use App\Settlement\Application\DTO\SettlementCardPage;
use App\Settlement\Application\DTO\SettlementReportFilter;
use App\Settlement\Application\DTO\SettlementReportPage;
use App\Settlement\Application\DTO\SettlementResult;
use App\Settlement\Application\PostSettlementDocumentAction;
use App\Settlement\Application\RegisterCashSettlementAction;
use App\Settlement\Application\ReverseSettlementDocumentAction;
use App\Settlement\Application\Service\SettlementRegisterUpdater;
use App\Settlement\Domain\SettlementMutationPolicy;
use App\Settlement\Enum\SettlementBucket;
use App\Settlement\Query\SettlementReportQuery;
use App\Settlement\Repository\SettlementRepository;
use App\Shared\Domain\ValueObject\Money;

final readonly class SettlementFacade implements SettlementFacadeInterface
{
    public function __construct(
        private \Doctrine\DBAL\Connection $db,
        private SettlementMutationPolicy $mutation,
        private SettlementRegisterUpdater $updater,
        private SettlementRepository $repository,
        private RegisterCashSettlementAction $register,
        private ClassifySettlementPaymentAction $classify,
        private AllocateSettlementAction $allocate,
        private SettlementReportQuery $query,
        private CreateSettlementFromFinanceAction $create,
        private PostSettlementDocumentAction $post,
        private ReverseSettlementDocumentAction $reverse,
        private \App\Settlement\Application\CorrectSettlementItemAction $correct,
        private \App\Settlement\Application\CreateSettlementDocumentAction $manual,
    ) {
    }

    public function dealAssignmentDate(string $companyId, string $actor, string $cashId, \DateTimeImmutable $paid, bool $additional = false): \DateTimeImmutable
    {
        $book = $this->mutation->lock($companyId, $actor);
        $this->mutation->assertDate($companyId, $book, $paid);
        // Дозаполнение использует свободный остаток. Поздние зачёты других авансов его дату не меняют.
        $date = $this->db->fetchOne(<<<'SQL'
            SELECT max(m.effective_date)
            FROM settlement_source_links l
            JOIN settlement_items i ON i.company_id=l.company_id AND i.document_id=l.active_document_id
            JOIN settlement_movements m ON m.company_id=i.company_id AND m.item_id=i.id
            WHERE l.company_id=? AND l.source_type='cash' AND l.source_id=?
            AND (?=0 OR (m.bucket='unallocated_in' AND m.delta_amount_minor>0))
            SQL, [$companyId, $cashId, (int) $additional]);
        $day = $date && $date > $paid->format('Y-m-d') ? new \DateTimeImmutable($date) : $paid;
        $this->mutation->assertDate($companyId, $book, $day);

        return $day;
    }

    public function registerDealPayment(string $companyId, string $actor, string $requestId, string $cashId, \DateTimeImmutable $day, bool $advance): SettlementResult
    {
        $book = $this->mutation->lock($companyId, $actor);
        $this->mutation->assertDate($companyId, $book, $day);
        $documentId = $this->db->fetchOne("SELECT active_document_id FROM settlement_source_links WHERE company_id=? AND source_type='cash' AND source_id=?", [$companyId, $cashId]);
        if ($documentId) {
            $item = $this->repository->findItemByDocument($companyId, $documentId) ?? throw new \DomainException('Не найдена позиция оплаты.');
            $bucket = $advance ? SettlementBucket::ADVANCE_RECEIVED : SettlementBucket::UNALLOCATED_IN;
            $balances = $this->updater->balancesAt($companyId, $item->getId(), new \DateTimeImmutable('9999-12-31'));
            $other = $advance ? SettlementBucket::UNALLOCATED_IN : SettlementBucket::ADVANCE_RECEIVED;
            if ($item->getEffectiveDate()->format('Y-m-d') !== $day->format('Y-m-d') || !$balances[$bucket->value]->add($balances[$other->value])->equals($item->getAmount())) {
                throw new \DomainException('Проверьте классификацию платежа и свободный остаток во взаиморасчётах.');
            }

            if ($balances[$other->value]->isPositive()) {
                $this->classifyDealShare($companyId, $actor, $item->getId(), $balances[$other->value], $this->lastPaymentMovement($companyId, $item->getId()), $advance, 'Повторное назначение свободного поступления');
            }

            return new SettlementResult($documentId, $item->getId(), $this->repository->getDocumentForUpdate($companyId, $documentId)->getVersion(), true);
        }

        return ($this->register)($companyId, $actor, new RegisterCashSettlementInput($requestId, $cashId, $advance, $day));
    }

    public function offsetDealPayment(string $companyId, string $actor, string $debt, string $payment, Money $amount, \DateTimeImmutable $day, bool $fromUnallocated = false): string
    {
        return ($this->allocate)($companyId, $actor, new AllocateSettlementInput(\Ramsey\Uuid\Uuid::uuid7()->toString(), $debt, $payment, $amount, $day), true, $fromUnallocated);
    }

    public function classifyDealShare(string $companyId, string $actor, string $item, Money $amount, \DateTimeImmutable $day, bool $advance, string $reason): void
    {
        ($this->classify)($companyId, $actor, $item, $advance, new ReverseSettlementInput(\Ramsey\Uuid\Uuid::uuid7()->toString(), $day, $reason), $amount);
    }

    public function lastPaymentMovement(string $companyId, string $item): \DateTimeImmutable
    {
        $date = $this->db->fetchOne('SELECT max(effective_date) FROM settlement_movements WHERE company_id=? AND item_id=?', [$companyId, $item]);
        if (!$date) {
            throw new \DomainException('Не найдены движения поступления.');
        }

        return new \DateTimeImmutable($date);
    }

    public function dealRemainder(string $companyId, string $actor, string $item, \DateTimeImmutable $day, bool $advance): Money
    {
        $this->mutation->assertDate($companyId, $this->mutation->lock($companyId, $actor), $day);
        $balances = $this->updater->balancesAt($companyId, $item, new \DateTimeImmutable('9999-12-31'));

        return $balances[($advance ? SettlementBucket::ADVANCE_RECEIVED : SettlementBucket::UNALLOCATED_IN)->value];
    }

    public function reverseDealOffset(string $companyId, string $actor, string $allocationId, \DateTimeImmutable $day, string $reason, bool $hold = false): void
    {
        $allocation = $this->repository->getAllocation($companyId, $allocationId);
        ($this->reverse)($companyId, $actor, $allocation->getDocumentId(), new ReverseSettlementInput(\Ramsey\Uuid\Uuid::uuid7()->toString(), $day, $reason), true);
        if ($hold) {
            $snapshot = $this->repository->getDocumentForUpdate($companyId, $allocation->getDocumentId())->getSourceSnapshot();
            if (SettlementBucket::ADVANCE_RECEIVED->value === ($snapshot['paymentBucket'] ?? null)) {
                $this->classifyDealShare($companyId, $actor, $allocation->getPaymentItemId(), $allocation->getAmount(), $day, false, $reason);
            }
        }
    }

    public function correctDealDebt(string $company, string $actor, string $item, Money $delta, \DateTimeImmutable $day, string $reason): string
    {
        $input = new \App\Settlement\Application\DTO\CorrectSettlementItemInput(\Ramsey\Uuid\Uuid::uuid7()->toString(), $item, $delta->abs(), $delta->isPositive(), $day, $reason);

        return ($this->correct)($company, $actor, $input, true)->documentId;
    }

    public function dealPayable(string $company, string $actor, string $party, Money $amount, \DateTimeImmutable $day, string $reason): string
    {
        $draft = ($this->manual)($company, $actor, new \App\Settlement\Application\DTO\CreateSettlementDocumentInput(
            \Ramsey\Uuid\Uuid::uuid7()->toString(), \App\Settlement\Enum\SettlementDocumentKind::OBLIGATION, $party, SettlementBucket::PAYABLE, $amount, $day, $day, $reason
        ));

        return ($this->post)($company, $actor, $draft->documentId, $draft->version)->itemId ?? throw new \DomainException('Обязательство не создано.');
    }

    /** @return array{item_id:string, allocation_id:string} */
    public function refundDeal(string $company, string $actor, string $cash, string $basis, Money $amount, \DateTimeImmutable $day, bool $advance): array
    {
        $payment = ($this->register)($company, $actor, new RegisterCashSettlementInput(\Ramsey\Uuid\Uuid::uuid7()->toString(), $cash, false, $day));
        $item = $payment->itemId ?? throw new \DomainException('Выплата не зарегистрирована.');
        $input = new AllocateSettlementInput(\Ramsey\Uuid\Uuid::uuid7()->toString(), $basis, $item, $amount, $day);

        return ['item_id' => $item, 'allocation_id' => ($this->allocate)($company, $actor, $input, true, false, $advance)];
    }

    public function postDealReceivable(string $companyId, string $actorId, string $requestId, string $financeId, Money $gross, \DateTimeImmutable $day, \DateTimeImmutable $due): SettlementResult
    {
        $draft = ($this->create)($companyId, $actorId, new CreateSettlementFromFinanceInput(
            $requestId, $financeId, SettlementBucket::RECEIVABLE, $gross, $day, $due, 'Реализация по сделке',
        ), true);

        return ($this->post)($companyId, $actorId, $draft->documentId, $draft->version);
    }

    public function reverseDealDocument(string $companyId, string $actorId, string $documentId, string $requestId, \DateTimeImmutable $day, string $reason): void
    {
        ($this->reverse)($companyId, $actorId, $documentId, new ReverseSettlementInput($requestId, $day, $reason), true);
    }

    public function report(string $companyId, SettlementReportFilter $filter): SettlementReportPage
    {
        return $this->query->report($companyId, $filter);
    }

    public function card(string $companyId, string $counterpartyId, SettlementReportFilter $filter): SettlementCardPage
    {
        return $this->query->card($companyId, $counterpartyId, $filter);
    }
}
