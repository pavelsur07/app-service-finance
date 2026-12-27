<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\Transaction;

use App\Cash\Application\Service\CashSettlementSourceLifecycle;
use App\Cash\Application\Service\Document\CashTransactionToDocumentService;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionSplit;
use App\Cash\Enum\Transaction\CashTransactionSplitSource;
use App\Cash\Infrastructure\Query\CashRefundQuery;
use App\Deals\Facade\DealsFacade;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Entity\AuditLog;
use App\Shared\Enum\AuditLogAction;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Запись статьи пакетом и возврат прежней. Строки уже заблокированы и проверены вызывающим Action, он же коммитит.
 * Меняются только статья и её источник: сумма, дата, счёт, НДС и описание выписки не трогаются.
 *
 * @phpstan-type Previous array{category: string|null, source: string|null, links: list<string>}
 */
final readonly class CashAssignmentWriter
{
    public function __construct(
        private EntityManagerInterface $em,
        private CashSettlementSourceLifecycle $lifecycle,
        private CashTransactionSplitSynchronizer $splits,
        private CashTransactionToDocumentService $documents,
        private DealsFacade $deals,
        private CashRefundQuery $refunds,
        private AuditContextProvider $audit,
    ) {
    }

    /**
     * @param list<string> $links связи операции до назначения
     *
     * @return Previous
     */
    public function assign(CashTransaction $tx, CashflowCategory $category, array $links): array
    {
        $previous = [
            'category' => $tx->getCashflowCategory()?->getId(),
            'source' => $tx->splitsAuditSnapshot()[0]['source'] ?? null,
            'links' => $links,
        ];
        $this->lifecycle->changing($tx, false);
        $wasSalary = $tx->includesSalaryPayment();
        $tx->setCashflowCategory($category);
        // Аудит статьи пишет CashTransactionSplitSynchronizer.
        $this->splits->sync($tx, CashTransactionSplitSource::MANUAL);
        $this->documents->assertSalaryReclassification($tx, $wasSalary);

        return $previous;
    }

    /** Прежняя статья возвращается вместе с источником: синхронизатор записал бы её как ручную. */
    public function restore(CashTransaction $tx, ?CashflowCategory $category, ?string $source): void
    {
        $this->lifecycle->changing($tx, false);
        $before = $tx->splitsAuditSnapshot();
        $tx->setCashflowCategory($category);
        if (null === $category) {
            $tx->clearSplits();
        } else {
            $tx->replaceSplits([new CashTransactionSplit($tx, $category, $tx->getAmount(), CashTransactionSplitSource::from((string) $source))]);
        }
        $this->em->persist(new AuditLog(
            (string) $tx->getCompany()->getId(),
            CashTransaction::class,
            (string) $tx->getId(),
            AuditLogAction::UPDATE,
            ['splits' => [$before, $tx->splitsAuditSnapshot()]],
            $this->audit->getActorUserId(),
        ));
    }

    /** Всё, что видел пользователь и что меняет смысл назначения. */
    public static function fingerprint(CashTransaction $tx): string
    {
        $documents = [];
        foreach ($tx->getDocuments() as $document) {
            if (!$document->isDeleted()) {
                $documents[] = (string) $document->getId();
            }
        }
        sort($documents);
        $splits = array_values(array_map(static fn (CashTransactionSplit $split): string => (string) $split->getId(), $tx->getSplits()->toArray()));
        sort($splits);

        return hash('sha256', json_encode([
            $tx->isDeleted(),
            $tx->getOccurredAt()->format('Y-m-d'),
            (string) $tx->getMoneyAccount()->getId(),
            $tx->getDirection()->value,
            bcadd($tx->getAmount(), '0', 2),
            $tx->getCurrency(),
            $tx->getDescription(),
            $tx->getCounterparty()?->getId(),
            $tx->getProjectDirection()?->getId(),
            $tx->getResponsibilityCenterId(),
            $tx->getCashflowCategory()?->getId(),
            array_map(static fn (array $row): array => [$row['category'], $row['amount'], $row['source']], $tx->splitsAuditSnapshot()),
            // Снятая и снова назначенная статья — новая строка разбивки: это уже чужое решение.
            $splits,
            $documents,
        ], \JSON_THROW_ON_ERROR));
    }

    /**
     * Связи с возвратами, сделками и взаиморасчётами до и после назначения. Возвраты и сделки читаются одним
     * запросом на пакет; взаиморасчёты отвечают через событие, которым защищают операцию от правки.
     *
     * @param array<string, CashTransaction> $rows
     *
     * @return array<string, list<string>>
     */
    public function links(string $companyId, array $rows): array
    {
        $ids = array_map('strval', array_keys($rows));
        $links = array_fill_keys($ids, []);
        foreach ($this->refunds->pairs($companyId, $ids) as $id => $pairs) {
            if (isset($links[$id])) {
                $links[$id] = $pairs;
            }
        }
        foreach ($this->deals->cashLinks($companyId, $ids) as $id => $dealLinks) {
            foreach ($dealLinks as $link) {
                $links[$id][] = 'deal:'.$link;
            }
        }
        foreach ($rows as $id => $tx) {
            try {
                $this->lifecycle->changing($tx, true);
            } catch (\DomainException $e) {
                $links[$id][] = $e->getMessage();
            }
        }

        return $links;
    }
}
