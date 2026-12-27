<?php

declare(strict_types=1);

namespace App\Finance\Application\Service;

use App\Analytics\Infrastructure\Cache\SnapshotCacheInvalidator;
use App\Company\Entity\Company;
use App\Company\Entity\ProjectDirection;
use App\Finance\Application\DTO\PLRegisterRow;
use App\Finance\Entity\Document;
use App\Finance\Entity\DocumentOperation;
use App\Finance\Entity\PLCategory;
use App\Finance\Entity\PLDailyTotal;
use App\Finance\Enum\DocumentStatus;
use App\Finance\Enum\PlNature;
use App\Finance\Exception\PLCategoryFlowChangeException;
use App\Finance\Repository\DocumentRepository;
use App\Finance\Repository\PLDailyTotalRepository;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;

final class PLRegisterUpdater
{
    /** @return list<PLRegisterRow> */
    public function previewFlow(PLCategory $category, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $company = $category->getCompany();
        $companyId = (string) $company->getId();
        $ids = [(string) $category->getId()];
        $days = $this->documentRepository->findRegisterDaysByCategories($companyId, $ids);
        $lock = $company->getFinanceLockBefore();
        if (null !== $lock && [] !== $days && array_key_first($days) < $lock->format('Y-m-d')) {
            throw new \DomainException('Документы статьи есть в закрытом периоде.');
        }
        if ($this->documentRepository->hasDealFlowConflict($companyId, $ids) || $this->documentRepository->hasRefundConflictForFlows($companyId, $ids, $category->getFlow())) {
            throw new \DomainException('Движение нельзя менять из-за связанных сделок или возвратов.');
        }

        return $this->flattenRows($this->aggregateDocuments($this->loadDocuments($company, $from, $to), $ids, $category));
    }

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PLDailyTotalRepository $dailyTotals,
        private readonly DocumentRepository $documentRepository,
        private readonly PlNatureResolver $natureResolver,
        private readonly SnapshotCacheInvalidator $snapshotCacheInvalidator,
        private readonly DocumentRubValuation $rubValuation,
    ) {
    }

    public function updateForDocument(Document $document): void
    {
        $day = $document->getDate()->setTime(0, 0);

        $this->recalcDays($document->getCompany(), $day, $day);
    }

    public function recalcRange(Company $company, \DateTimeImmutable $from, \DateTimeImmutable $to): void
    {
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        $this->recalcDays($company, $from->setTime(0, 0), $to->setTime(0, 0));
    }

    /**
     * У статей сменилось движение (доход, расход): пересчитать их строки регистра — только их,
     * соседние статьи и «без статьи» не трогаются. Вызывать в транзакции, сохраняющей статьи, после
     * flush(); кэш после commit сбрасывает вызывающий. Документ статьи в закрытом периоде — отказ:
     * его ОПиУ меняться не должен.
     *
     * @param list<string> $categoryIds
     *
     * @throws PLCategoryFlowChangeException
     */
    public function recalcForCategories(Company $company, array $categoryIds): void
    {
        $companyId = (string) $company->getId();

        try {
            // FOR SHARE строки компании держит закрытие периода до commit, дата закрытия — уже из БД.
            $this->em->refresh($company, LockMode::PESSIMISTIC_READ);
            $this->dailyTotals->acquireRecalculationLock($companyId);

            $days = $this->documentRepository->findRegisterDaysByCategories($companyId, $categoryIds);
            $lockBefore = $company->getFinanceLockBefore();
            $firstDay = array_key_first($days);
            if (null !== $lockBefore && null !== $firstDay && $firstDay < $lockBefore->format('Y-m-d')) {
                throw PLCategoryFlowChangeException::closedPeriod($days[$firstDay], $lockBefore);
            }

            if (null !== $firstDay) {
                $this->recalcDays($company, new \DateTimeImmutable($firstDay), new \DateTimeImmutable((string) array_key_last($days)), $categoryIds);
            }
            // Сохраняем приоритет ошибок курса. При конфликте транзакция откатит и пересчёт.
            if ($this->documentRepository->hasDealFlowConflict($companyId, $categoryIds)) {
                throw new PLCategoryFlowChangeException('Смена движения статьи затронет документы сделок или распределённые расходы. Проверьте связи в сделках.');
            }
            if ($this->documentRepository->hasRefundConflictForFlows($companyId, $categoryIds)) {
                throw new PLCategoryFlowChangeException('Смена движения статьи затронет связанный возврат или создаст отдельное сторно. Проверьте документы ОПиУ.');
            }
        } catch (DeadlockException $e) {
            // UPDATE кода статьи и вставка в регистр параллельного пересчёта ждут друг друга.
            throw PLCategoryFlowChangeException::concurrentChange($e);
        }
    }

    /**
     * Строки регистра, которые пересчёт записал бы за окно, — без записи. Источник сверки
     * `app:finance:verify-pl-register`: тот же отбор документов и та же агрегация, что у пересчёта.
     *
     * @return list<PLRegisterRow>
     */
    public function calculateRows(Company $company, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        return $this->flattenRows($this->aggregateDocuments(
            $this->loadDocuments($company, $from->setTime(0, 0), $to->setTime(0, 0)),
        ));
    }

    /**
     * Замена окна регистра: DELETE, чтение документов и upsert — одной транзакцией под блокировкой
     * регистра компании. Во внешней транзакции вызывающего (документ + регистр одним commit)
     * DBAL вкладывает её точкой сохранения, блокировка держится до внешнего commit. Без внешней
     * транзакции окно всё равно заменяется атомарно, и кэш сбрасывается уже после commit. flush() здесь нет: записи — DBAL, а UnitOfWork
     * вызывающего сохраняет он сам.
     *
     * @param list<string>|null $categoryIds заменить строки только этих статей; null — всё окно
     */
    private function recalcDays(Company $company, \DateTimeImmutable $fromDay, \DateTimeImmutable $toDay, ?array $categoryIds = null): void
    {
        $companyId = $company->getId()
            ?? throw new \LogicException('Unable to recalculate PL register without company id.');

        $this->em->getConnection()->transactional(function () use ($company, $companyId, $fromDay, $toDay, $categoryIds): void {
            $this->dailyTotals->acquireRecalculationLock($companyId);
            $this->clearTotals($company, $fromDay, $toDay, $categoryIds);
            $documents = $this->loadDocuments($company, $fromDay, $toDay);
            $this->refreshCategories($documents);
            $this->persistRows($company, $this->flattenRows($this->aggregateDocuments($documents, $categoryIds)));
        });

        // Во внешней транзакции это ещё до её commit: владелец сценария повторяет сброс
        // после commit (invalidateCacheForCompanyId), иначе параллельный запрос дашборда
        // закеширует старые суммы под новой версией.
        $this->snapshotCacheInvalidator->invalidateForCompany($company);
    }

    /**
     * Сброс кэша дашборда после commit транзакции, в которой пересчитан регистр.
     */
    public function invalidateCacheForCompanyId(string $companyId): void
    {
        $this->snapshotCacheInvalidator->invalidateForCompanyId($companyId);
    }

    /**
     * @return list<Document>
     */
    private function loadDocuments(Company $company, \DateTimeImmutable $fromDay, \DateTimeImmutable $toDay): array
    {
        return $this->documentRepository->createQueryBuilder('d')
            ->addSelect('o', 'c', 'pd', 'opd', 'ct')
            ->leftJoin('d.projectDirection', 'pd')
            ->leftJoin('d.cashTransaction', 'ct')
            ->leftJoin('d.operations', 'o')
            ->leftJoin('o.category', 'c')
            ->leftJoin('o.projectDirection', 'opd')
            ->where('d.company = :company')
            ->andWhere('d.date BETWEEN :from AND :to')
            ->andWhere('d.status = :status')
            ->andWhere('d.deletedAt IS NULL')
            ->setParameter('company', $company)
            ->setParameter('status', DocumentStatus::ACTIVE)
            ->setParameter('from', $fromDay->setTime(0, 0), Types::DATETIME_IMMUTABLE)
            ->setParameter('to', $toDay->setTime(23, 59, 59), Types::DATETIME_IMMUTABLE)
            ->orderBy('d.date', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * Статьи документов могли загрузить до блокировки регистра (форма документа грузит всё дерево), и
     * движение, смененное параллельно, осталось бы прежним. Несохранённых правок статей здесь нет:
     * вызывающие делают flush() до пересчёта.
     *
     * @param list<Document> $documents
     */
    private function refreshCategories(array $documents): void
    {
        $ids = [];
        foreach ($documents as $document) {
            foreach ($document->getOperations() as $operation) {
                $id = $operation->getCategory()?->getId();
                if (null !== $id) {
                    $ids[$id] = true;
                }
            }
        }

        if ([] !== $ids) {
            $this->em->createQuery('SELECT c FROM '.PLCategory::class.' c WHERE c.id IN (:ids)')
                ->setParameter('ids', array_keys($ids))
                ->setHint(Query::HINT_REFRESH, true)
                ->getResult();
        }
    }

    /**
     * Суммы — в рублях: документ с валютным основанием ДДС пересчитывается по курсу ЦБ на дату оплаты.
     *
     * @param list<Document> $documents
     * @param list<string>|null $categoryIds только эти статьи; null — все
     *
     * @return array<string, array{
     *   date: \DateTimeImmutable,
     *   projects: array<string, array{
     *     project: ProjectDirection,
     *     responsibilityCenters: array<string, array{
     *       responsibilityCenterId: ?string,
     *       categories: array<string, array{
     *         category: PLCategory,
     *         income: float,
     *         expense: float,
     *       }>,
     *     }>,
     *   }>,
     * }>
     */
    private function aggregateDocuments(array $documents, ?array $categoryIds = null, ?PLCategory $preview = null): array
    {
        $result = [];
        $rates = $this->rubValuation->forDocuments($documents);

        foreach ($documents as $document) {
            if (!$document instanceof Document) {
                continue;
            }

            $date = $document->getDate()->setTime(0, 0);
            $dateKey = $date->format('Y-m-d');

            if (!isset($result[$dateKey])) {
                $result[$dateKey] = [
                    'date' => $date,
                    'projects' => [],
                ];
            }

            foreach ($document->getOperations() as $operation) {
                if (!$operation instanceof DocumentOperation) {
                    continue;
                }

                // FIX: если проект не указан на операции — берём проект документа.
                // Ранее операции без projectDirection молча пропускались через continue,
                // из-за чего документы ОПиУ без проекта на операции не попадали в PLDailyTotal
                // и, как следствие, не отображались в отчёте /finance/report/preview.
                $project = method_exists($operation, 'getProjectDirection')
                    ? $operation->getProjectDirection()
                    : null;

                if (!$project instanceof ProjectDirection) {
                    $project = $document->getProjectDirection();
                }

                if (!$project instanceof ProjectDirection) {
                    continue;
                }

                $category = method_exists($operation, 'getPlCategory')
                    ? $operation->getPlCategory()
                    : (method_exists($operation, 'getCategory') ? $operation->getCategory() : null);

                if (!$category instanceof PLCategory || (null !== $categoryIds && !\in_array($category->getId(), $categoryIds, true))) {
                    continue;
                }

                if (null !== $preview && $preview->getId() === $category->getId()) {
                    $operation = (clone $operation)->setCategory($preview);
                }
                $nature = $this->natureResolver->forOperation($operation);

                if (!$nature instanceof PlNature) {
                    continue;
                }

                $projectKey = $project->getId() ?? (string) spl_object_id($project);
                $responsibilityCenterId = $operation->getResponsibilityCenterId() ?? $document->getResponsibilityCenterId();
                $responsibilityCenterKey = $responsibilityCenterId ?? '';
                $categoryKey = $category->getId() ?? (string) spl_object_id($category);

                if (!isset($result[$dateKey]['projects'][$projectKey])) {
                    $result[$dateKey]['projects'][$projectKey] = [
                        'project' => $project,
                        'responsibilityCenters' => [],
                    ];
                }

                if (!isset($result[$dateKey]['projects'][$projectKey]['responsibilityCenters'][$responsibilityCenterKey])) {
                    $result[$dateKey]['projects'][$projectKey]['responsibilityCenters'][$responsibilityCenterKey] = [
                        'responsibilityCenterId' => $responsibilityCenterId,
                        'categories' => [],
                    ];
                }

                if (!isset($result[$dateKey]['projects'][$projectKey]['responsibilityCenters'][$responsibilityCenterKey]['categories'][$categoryKey])) {
                    $result[$dateKey]['projects'][$projectKey]['responsibilityCenters'][$responsibilityCenterKey]['categories'][$categoryKey] = [
                        'category' => $category,
                        'income' => 0.0,
                        'expense' => 0.0,
                    ];
                }

                // Обычный документ — модуль суммы, возврат — с минусом; marketplace_pl — значение для отчёта со знаком,
                // итог статьи за день может быть отрицательным (сторно перевесило начисления).
                $amount = (float) DocumentPlContribution::contribution($document->getType(), $nature, $rates->toRubOrFail($document, $operation->getAmount()), DocumentPlContribution::isRefund($operation));

                if (PlNature::INCOME === $nature) {
                    $result[$dateKey]['projects'][$projectKey]['responsibilityCenters'][$responsibilityCenterKey]['categories'][$categoryKey]['income'] += $amount;
                } else {
                    $result[$dateKey]['projects'][$projectKey]['responsibilityCenters'][$responsibilityCenterKey]['categories'][$categoryKey]['expense'] += $amount;
                }
            }
        }

        return $result;
    }

    /**
     * @param array<string, array{
     *   date: \DateTimeImmutable,
     *   projects: array<string, array{
     *     project: ProjectDirection,
     *     responsibilityCenters: array<string, array{
     *       responsibilityCenterId: ?string,
     *       categories: array<string, array{
     *         category: PLCategory,
     *         income: float,
     *         expense: float,
     *       }>,
     *     }>,
     *   }>,
     * }> $aggregated
     *
     * @return list<PLRegisterRow>
     */
    private function flattenRows(array $aggregated): array
    {
        $rows = [];

        foreach ($aggregated as $data) {
            $date = $data['date'];

            foreach ($data['projects'] as $projectData) {
                $projectDirectionId = $projectData['project']->getId();

                foreach ($projectData['responsibilityCenters'] as $responsibilityCenterData) {
                    foreach ($responsibilityCenterData['categories'] as $categoryData) {
                        $income = $categoryData['income'];
                        $expense = $categoryData['expense'];

                        if (0.0 === $income && 0.0 === $expense) {
                            continue;
                        }

                        $categoryId = $categoryData['category']->getId();

                        if (null === $categoryId || null === $projectDirectionId) {
                            throw new \LogicException('Unable to upsert PL daily total without identifiers.');
                        }

                        $rows[] = new PLRegisterRow(
                            $date->format('Y-m-d'),
                            $categoryId,
                            $projectDirectionId,
                            $responsibilityCenterData['responsibilityCenterId'],
                            $this->formatAmount($income),
                            $this->formatAmount($expense),
                        );
                    }
                }
            }
        }

        return $rows;
    }

    /**
     * @param list<PLRegisterRow> $rows
     */
    private function persistRows(Company $company, array $rows): void
    {
        $companyId = $company->getId();

        if (null === $companyId) {
            throw new \LogicException('Unable to upsert PL daily total without identifiers.');
        }

        $timestamp = new \DateTimeImmutable();

        foreach ($rows as $row) {
            $this->dailyTotals->upsert(
                $companyId,
                $row->categoryId,
                new \DateTimeImmutable($row->date),
                $row->projectDirectionId,
                $row->income,
                $row->expense,
                true,
                $timestamp,
                responsibilityCenterId: $row->responsibilityCenterId,
            );
        }
    }

    /**
     * @param list<string>|null $categoryIds
     */
    private function clearTotals(Company $company, \DateTimeImmutable $from, \DateTimeImmutable $to, ?array $categoryIds): void
    {
        $delete = $this->em->createQueryBuilder()
            ->delete(PLDailyTotal::class, 't')
            ->where('t.company = :company')
            ->andWhere('t.date BETWEEN :from AND :to')
            ->setParameter('company', $company)
            ->setParameter('from', $from, Types::DATE_IMMUTABLE)
            ->setParameter('to', $to, Types::DATE_IMMUTABLE);
        if (null !== $categoryIds) {
            $delete->andWhere('t.plCategory IN (:categories)')->setParameter('categories', $categoryIds);
        }

        $delete->getQuery()->execute();
    }

    private function formatAmount(float $value): string
    {
        return number_format($value, 2, '.', '');
    }
}
