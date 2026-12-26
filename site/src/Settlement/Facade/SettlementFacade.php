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
    ) {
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
            if (!$balances[$bucket->value]->equals($item->getAmount()) || $item->getEffectiveDate()->format('Y-m-d') !== $day->format('Y-m-d')) {
                throw new \DomainException('Проверьте классификацию платежа и свободный остаток во взаиморасчётах.');
            }

            return new SettlementResult($documentId, $item->getId(), $this->repository->getDocumentForUpdate($companyId, $documentId)->getVersion(), true);
        }

        return ($this->register)($companyId, $actor, new RegisterCashSettlementInput($requestId, $cashId, $advance, $day));
    }

    public function offsetDealPayment(string $companyId, string $actor, string $debt, string $payment, Money $amount, \DateTimeImmutable $day): string
    {
        return ($this->allocate)($companyId, $actor, new AllocateSettlementInput(\Ramsey\Uuid\Uuid::uuid7()->toString(), $debt, $payment, $amount, $day), true);
    }

    public function reverseDealOffset(string $companyId, string $actor, string $allocationId, \DateTimeImmutable $day, string $reason, bool $hold = false): void
    {
        $allocation = $this->repository->getAllocation($companyId, $allocationId);
        ($this->reverse)($companyId, $actor, $allocation->getDocumentId(), new ReverseSettlementInput(\Ramsey\Uuid\Uuid::uuid7()->toString(), $day, $reason), true);
        if ($hold) {
            $snapshot = $this->repository->getDocumentForUpdate($companyId, $allocation->getDocumentId())->getSourceSnapshot();
            if (SettlementBucket::ADVANCE_RECEIVED->value === ($snapshot['paymentBucket'] ?? null)) {
                ($this->classify)($companyId, $actor, $allocation->getPaymentItemId(), false, new ReverseSettlementInput(\Ramsey\Uuid\Uuid::uuid7()->toString(), $day, $reason), $allocation->getAmount());
            }
        }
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
