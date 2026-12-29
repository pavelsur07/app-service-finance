<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Query;

use App\Cash\Api\Request\CashPageRequest;
use App\Cash\Api\Response\CashTransactionAuditListResponse;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Company\Facade\CompanyFacade;
use App\Shared\Entity\AuditLog;
use App\Shared\Repository\AuditLogRepository;

/** Страница журнала изменений операций ДДС, авторы — одним запросом. */
final readonly class CashTransactionAuditQuery
{
    public function __construct(private AuditLogRepository $logs, private CompanyFacade $companies)
    {
    }

    public function page(string $companyId, int $page): CashTransactionAuditListResponse
    {
        $pager = $this->logs->paginateForEntityClass($companyId, CashTransaction::class, $page, CashPageRequest::LIMIT);
        /** @var list<AuditLog> $logs */
        $logs = array_values(iterator_to_array($pager->getCurrentPageResults()));
        $emails = $this->companies->userEmails(array_values(array_filter(array_map(static fn (AuditLog $log): ?string => $log->getActorUserId(), $logs))));

        return new CashTransactionAuditListResponse(
            array_map(static fn (AuditLog $log): array => [
                'id' => $log->getId(),
                'created_at' => $log->getCreatedAt()->format(\DateTimeInterface::ATOM),
                'action' => $log->getAction()->value,
                // Учётная запись удалена — остаётся её id, иначе действие человека выглядело бы системным.
                'actor' => null === $log->getActorUserId() ? null : ($emails[$log->getActorUserId()] ?? $log->getActorUserId()),
                'transaction_id' => $log->getEntityId(),
                'diff' => $log->getDiff() ?: null,
            ], $logs),
            $pager->getNbResults(),
            $page,
            CashPageRequest::LIMIT,
        );
    }
}
