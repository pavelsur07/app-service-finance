<?php

declare(strict_types=1);

namespace App\Finance\Facade;

use App\Cash\Application\DTO\CreateDocumentCommand;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Company\Entity\Company;
use App\Company\Enum\BusinessProfile;
use App\Company\Facade\CompanyFacade;
use App\Company\Repository\CounterpartyRepository;
use App\Company\Repository\ProjectDirectionRepository;
use App\Finance\Application\Command\CreatePLDocumentCommand;
use App\Finance\Application\Command\CreatePLDocumentOperationCommand;
use App\Finance\Application\CreatePLDocumentAction;
use App\Finance\Application\DeletePLDocumentAction;
use App\Finance\Application\DTO\AccrualCategory;
use App\Finance\Application\DTO\AccrualDocument;
use App\Finance\Application\DTO\PlPreviewColumn;
use App\Finance\Application\DTO\PlPreviewResult;
use App\Finance\Application\Service\AccrualDocuments;
use App\Finance\Application\Service\FinanceDocumentResponsibilityCenterNormalizer;
use App\Finance\Application\Service\PLRegisterUpdater;
use App\Finance\Entity\Document;
use App\Finance\Entity\DocumentOperation;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\DocumentStatus;
use App\Finance\Enum\DocumentType;
use App\Finance\Enum\PLCategoryType;
use App\Finance\Enum\PLDocumentSource;
use App\Finance\Enum\PLDocumentStream;
use App\Finance\Enum\PlNature;
use App\Finance\Exception\PLCategoryCodeAssignmentException;
use App\Finance\Infrastructure\Provider\DefaultPLCategoryTreeProvider;
use App\Finance\Infrastructure\Query\PlFactMonthlyAmountsQuery;
use App\Finance\Report\PlPreviewCalculator;
use App\Finance\Report\PlReportPeriod;
use App\Finance\Repository\DocumentRepository;
use App\Finance\Repository\PLCategoryRepository;
use App\Finance\Repository\PLDailyTotalRepository;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

/**
 * Публичный API модуля Finance для других модулей.
 *
 * Finance НЕ знает про маркетплейсы, таблицы Marketplace, маппинги.
 * Принимает универсальные скалярные данные: категория, сумма, период.
 *
 * Использует существующий CreatePLDocumentAction + CreatePLDocumentCommand.
 */
final class FinanceFacade
{
    public function __construct(
        private readonly \App\Finance\Infrastructure\Query\FinanceSettlementSourceQuery $settlementSourceQuery,
        private readonly \App\Finance\Application\SoftDeleteDocumentAction $softDelete,
        private readonly CreatePLDocumentAction $createAction,
        private readonly DeletePLDocumentAction $deleteAction,
        private readonly CounterpartyRepository $counterpartyRepository,
        private readonly ProjectDirectionRepository $projectDirectionRepository,
        private readonly PLCategoryRepository $plCategoryRepository,
        private readonly DocumentRepository $documentRepository,
        private readonly PLRegisterUpdater $plRegisterUpdater,
        private readonly FinanceDocumentResponsibilityCenterNormalizer $responsibilityCenterNormalizer,
        private readonly EntityManagerInterface $entityManager,
        private readonly PlPreviewCalculator $plPreviewCalculator,
        private readonly DefaultPLCategoryTreeProvider $plTemplates,
        private readonly CompanyFacade $companyFacade,
        private readonly PlFactMonthlyAmountsQuery $plFactMonthlyAmounts,
        private readonly PLDailyTotalRepository $dailyTotals,
        private readonly AccrualDocuments $accruals,
    ) {
    }

    /**
     * Действующие документы ОПиУ периода (границы включительно) как начисления, по дате и id. Только чтение.
     *
     * @param list<string>|null $ids null — все документы
     * @param AccrualDocument|null $after последний документ прошлой порции
     *
     * @return list<AccrualDocument>
     */
    public function accrualDocuments(string $companyId, string $from, string $to, ?array $ids = null, ?AccrualDocument $after = null, ?int $limit = null): array
    {
        return $this->accruals->read($companyId, $from, $to, $ids, $after, $limit);
    }

    /** @return list<AccrualCategory> статьи ввода, строки которых начисляются */
    public function accrualCategories(string $companyId): array
    {
        return $this->accruals->categories($companyId);
    }

    /** @return list<array{id:string,day:string,amount:string,currency:string}> */
    public function salaryCashDocuments(string $companyId): array
    {
        return $this->documentRepository->salaryCashDocuments($companyId);
    }

    /** @param list<array{category:string,center:string,project:string,kind:string,amount:string}> $entries */
    public function postPayroll(string $companyId, \DateTimeImmutable $day, array $entries): string
    {
        $operations = [];
        foreach ($entries as $entry) {
            $operations[] = new CreatePLDocumentOperationCommand(
                amount: $entry['amount'], categoryId: $entry['category'], projectDirectionId: $entry['project'],
                responsibilityCenterId: $entry['center'] ?: null, comment: 'fixed' === $entry['kind'] ? 'Фикс' : 'Премия',
            );
        }

        return ($this->createAction)(new CreatePLDocumentCommand(
            companyId: $companyId, date: $day, type: DocumentType::PAYROLL, status: DocumentStatus::ACTIVE,
            description: 'Начисление ЗП за '.$day->format('m.Y'), operations: $operations, source: PLDocumentSource::PAYROLL,
        ));
    }

    public function postDealSale(string $companyId, string $partyId, \DateTimeImmutable $day, string $number, string $net, string $categoryId, ?string $projectId, ?string $centerId, bool $correction = false): string
    {
        if (!$this->entityManager->getConnection()->fetchOne("SELECT id FROM pl_categories WHERE company_id=? AND id=? AND type='LEAF_INPUT' AND flow='INCOME' FOR SHARE", [$companyId, $categoryId])) {
            throw new \DomainException('Выберите статью ввода доходов компании.');
        }

        return ($this->createAction)(new CreatePLDocumentCommand(
            companyId: $companyId, date: $day, type: DocumentType::DEAL_SALE, status: DocumentStatus::ACTIVE,
            description: ($correction ? 'Корректировка реализации №' : 'Реализация №').$number, counterpartyId: $partyId, projectDirectionId: $projectId,
            responsibilityCenterId: $centerId, source: PLDocumentSource::DEALS,
            operations: [new CreatePLDocumentOperationCommand($net, $categoryId, $projectId, $centerId)],
        ));
    }

    /** @param list<string> $ids */
    public function lockExpenseCategories(string $companyId, array $ids): void
    {
        $locked = $this->entityManager->getConnection()->fetchFirstColumn(<<<'SQL'
            SELECT id FROM pl_categories WHERE company_id=? AND id IN (?) AND type='LEAF_INPUT' AND flow='EXPENSE' AND is_visible ORDER BY id FOR SHARE
            SQL, [$companyId, $ids], [\Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ArrayParameterType::STRING]);
        if ([] === $ids || count($ids) !== count($locked)) {
            throw new \DomainException('Выберите доступную статью ввода прямых расходов.');
        }
    }

    /** @param array<string,string> $amounts */
    public function postDealCost(string $companyId, \DateTimeImmutable $day, string $number, array $amounts, ?string $projectId, ?string $centerId): string
    {
        $this->lockExpenseCategories($companyId, array_keys($amounts));
        $operations = [];
        foreach ($amounts as $categoryId => $amount) {
            $operations[] = new CreatePLDocumentOperationCommand($amount, $categoryId, $projectId, $centerId);
        }

        return ($this->createAction)(new CreatePLDocumentCommand(
            companyId: $companyId, date: $day, type: DocumentType::OTHER, status: DocumentStatus::ACTIVE,
            description: 'Прямые расходы по реализации №'.$number, projectDirectionId: $projectId,
            responsibilityCenterId: $centerId, source: PLDocumentSource::DEALS,
            operations: $operations,
        ));
    }

    public function cancelDealSale(string $companyId, string $documentId, string $actor): void
    {
        $this->softDelete->cancelDealSale($companyId, $documentId, $actor);
    }

    public function cancelPayroll(string $companyId, string $documentId, string $actor): void
    {
        $this->softDelete->cancelPayroll($companyId, $documentId, $actor);
    }

    /** @param ?list<string> $prelockedCashIds */
    public function getSettlementSourceForUpdate(string $companyId, string $documentId, ?array $prelockedCashIds = null): \App\Finance\Application\DTO\FinanceSettlementSource
    {
        return $this->settlementSourceQuery->getForUpdate($companyId, $documentId, $prelockedCashIds);
    }

    /** @param list<string> $documentIds
     * @return list<string>
     */
    public function getSettlementSourceCashIds(string $companyId, array $documentIds): array
    {
        return $this->settlementSourceQuery->getCashIds($companyId, $documentIds);
    }

    /**
     * Нужно ли дереву ОПиУ компании «Базовый» дополнение статьями маркетплейса: профиль «Базовый»,
     * статьи есть, но не все статьи шаблона «Базовый + маркетплейсы». Подсказка на странице подключений.
     */
    public function needsMarketplacePlExtension(string $companyId): bool
    {
        if (BusinessProfile::UNIVERSAL !== $this->companyFacade->getBusinessProfile($companyId)
            || !$this->plCategoryRepository->existsByCompanyId($companyId)
        ) {
            return false;
        }
        $company = $this->companyFacade->findById($companyId);
        if (null === $company) {
            return false;
        }
        $codes = array_flip($this->plCategoryRepository->findCodesByCompany($company));
        // Только дерево «Базового» (своё дерево дополнение отклонит) и только статьи, которых в
        // «Базовом» нет: удалённая своя статья шаблона не должна держать подсказку вечно.
        if (!isset($codes['GROSS_PROFIT'], $codes['REV_SALES_TOTAL'])) {
            return false;
        }
        $universal = [];
        foreach ($this->plTemplates->nodes(BusinessProfile::UNIVERSAL) as $node) {
            $universal[(string) $node->code] = true;
        }
        foreach ($this->plTemplates->marketplaceExtension() as $node) {
            if (null !== $node->code && !isset($universal[$node->code]) && !isset($codes[$node->code])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Создаёт документ ОПиУ с набором строк.
     *
     * @param string $companyId UUID компании
     * @param PLDocumentSource $source Источник данных (WB, Ozon, manual...)
     * @param PLDocumentStream $stream Поток (revenue, costs, storno)
     * @param string $periodFrom Начало периода (Y-m-d)
     * @param string $periodTo Конец периода (Y-m-d)
     * @param array $entries Массив PLEntryDTO[]
     * @param string|null $projectDirectionId UUID проекта ОПиУ для документа и строк (nullable)
     *
     * @return string documentId (UUID созданного документа)
     */
    public function createPLDocument(
        string $companyId,
        PLDocumentSource $source,
        PLDocumentStream $stream,
        string $periodFrom,
        string $periodTo,
        array $entries,
        ?string $projectDirectionId = null,
    ): string {
        $description = sprintf(
            '%s | %s | %s – %s',
            $source->getDisplayName(),
            $stream->getDisplayName(),
            $periodFrom,
            $periodTo,
        );

        // Строка marketplace_pl — значение для отчёта: доход +, расход −. Затраты уже в этом знаке
        // (is_negative маппинга затрат и сторно). Этап выручки — по природе статьи: флаг
        // is_negative маппинга продаж противоречив, величина строки всегда в природе статьи.
        $natures = [];
        if (PLDocumentStream::REVENUE === $stream) {
            $ids = array_values(array_unique(array_map(static fn ($e): string => (string) $e->plCategoryId, $entries)));
            /** @var list<PLCategory> $categories */
            $categories = $this->plCategoryRepository->findBy(['id' => $ids, 'company' => $companyId]);
            foreach ($categories as $category) {
                $natures[(string) $category->getId()] = $category->nature();
            }
        }

        // Проект строки: берём из PLEntryDTO.projectId, fallback — проект документа
        $operations = [];
        foreach ($entries as $entry) {
            $amount = $entry->amount;
            $nature = $natures[$entry->plCategoryId] ?? null;

            if (null !== $nature) {
                $magnitude = ltrim(bcadd($amount, '0', 2), '-');
                $amount = PlNature::EXPENSE === $nature ? bcmul($magnitude, '-1', 2) : $magnitude;
            } elseif ($entry->isNegative) {
                $amount = bcmul($amount, '-1', 2);
            }

            $operations[] = new CreatePLDocumentOperationCommand(
                amount: $amount,
                categoryId: $entry->plCategoryId,
                projectDirectionId: $entry->projectId ?? $projectDirectionId,
                responsibilityCenterId: null,
                comment: $entry->description,
            );
        }

        $command = new CreatePLDocumentCommand(
            companyId: $companyId,
            date: new \DateTimeImmutable($periodTo),
            type: DocumentType::MARKETPLACE_PL,
            status: DocumentStatus::ACTIVE,
            number: null,
            description: $description,
            counterpartyId: null,
            projectDirectionId: $projectDirectionId,
            responsibilityCenterId: null,
            operations: $operations,
            source: $source,
            stream: $stream,
        );

        return ($this->createAction)($command);
    }

    /**
     * Предпросмотр ОПиУ: дерево статей компании со значениями по колонкам, как если бы суммы
     * колонок провели документом marketplace_pl. Ничего не пишет.
     *
     * Суммы — в знаке строк документа (после is_negative). Сумма на статье, которой нет в
     * компании, которая не строка ввода или без кода, в отчёт не попадёт — она возвращается в
     * PlPreviewResult::$unplaced.
     *
     * @param list<PlPreviewColumn> $columns
     * @param string|null $natureBaseColumn колонка-итог: знак статьи по ней, остальные колонки —
     *                                      линейные доли, складываются в итог
     */
    public function calculatePlPreview(
        string $companyId,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
        array $columns,
        ?string $natureBaseColumn = null,
    ): PlPreviewResult {
        $company = $this->entityManager->getReference(Company::class, $companyId)
            ?? throw new \InvalidArgumentException(sprintf('Компания %s не найдена.', $companyId));

        return $this->plPreviewCalculator->calculate(
            $company,
            PlReportPeriod::forRange($from, $to),
            $columns,
            $natureBaseColumn,
        );
    }

    /**
     * Дерево ОПиУ компании по колонкам из сумм, которые уже значения отчёта (доход − расход) —
     * например, плановые суммы бюджета. Итоги, формулы и KPI — тем же калькулятором, что отчёт;
     * в отличие от calculatePlPreview() знак не переводится по flow статьи. Сумма на статье не
     * своей компании, не строке ввода или без кода — в PlPreviewResult::$unplaced. Ничего не пишет.
     *
     * @param list<PlPreviewColumn> $columns
     */
    public function calculatePlTree(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, array $columns): PlPreviewResult
    {
        $company = $this->entityManager->getReference(Company::class, $companyId)
            ?? throw new \InvalidArgumentException(sprintf('Компания %s не найдена.', $companyId));

        return $this->plPreviewCalculator->calculate($company, PlReportPeriod::forRange($from, $to), $columns, reportValues: true);
    }

    /**
     * Факт ОПиУ компании по статьям и месяцам календарного года — суммы в знаке значения
     * отчёта (доход − расход), готовые для calculatePlTree(). Проект и ЦФО — точное совпадение
     * (план бюджета хранится по точной паре; дочерний проект — своя пара); null — без фильтра. Месяцы и статьи без оборота не возвращаются.
     * `includeUnassignedCenter` — к ЦФО добавить строки без ЦФО (вызывающий решает, что ЦФО их
     * принимает: Budget — для системного «Общего»).
     *
     * @return array<string, array<string, string>> `Y-m` → plCategoryId → сумма
     */
    public function getPlFactAmountsByMonth(string $companyId, int $year, ?string $projectDirectionId = null, ?string $responsibilityCenterId = null, bool $includeUnassignedCenter = false): array
    {
        return $this->plFactMonthlyAmounts->fetch($companyId, $year, $projectDirectionId, $responsibilityCenterId, $includeUnassignedCenter);
    }

    /**
     * Факт ОПиУ по статьям и месяцам года для среза «списки проектов × списки ЦФО» (Budget: план–факт
     * с мультивыбором). Проекты — точные id, поддерево разворачивает вызывающий; null — без фильтра,
     * пустой список — ничего. `includeUnassignedCenter` — плюс операции без ЦФО (системный «Общий»).
     *
     * @param list<string>|null $projectDirectionIds
     * @param list<string>|null $responsibilityCenterIds
     *
     * @return array<string, array<string, string>> `Y-m` → plCategoryId → сумма в знаке отчёта
     */
    public function getPlFactAmountsByMonthForSlice(string $companyId, int $year, ?array $projectDirectionIds, ?array $responsibilityCenterIds, bool $includeUnassignedCenter = false): array
    {
        return $this->plFactMonthlyAmounts->fetchSlice($companyId, $year, $projectDirectionIds, $responsibilityCenterIds, $includeUnassignedCenter);
    }

    /**
     * Есть ли у компании ненулевой факт ОПиУ за календарный год хотя бы в одной ячейке
     * «проект × ЦФО × статья × месяц» (Budget: доступность «Заполнить из факта»).
     */
    public function hasPlFactInYear(string $companyId, int $year): bool
    {
        return $this->plFactMonthlyAmounts->hasAmounts($companyId, $year);
    }

    /**
     * Присваивает код строке ввода ОПиУ без кода. Код нужен формулам и шаблонам маппинга; отчёт
     * ОПиУ берёт факт строки ввода по ID статьи и без кода.
     *
     * Только persist: flush — у вызывающего Action/Command.
     *
     * @return bool true — код присвоен; false — у статьи уже этот код
     *
     * @throws PLCategoryCodeAssignmentException
     */
    public function assignPlCategoryCode(string $companyId, string $categoryId, string $code): bool
    {
        /** @var PLCategory|null $category */
        $category = $this->plCategoryRepository->findOneBy(['id' => $categoryId, 'company' => $companyId]);
        if (null === $category) {
            throw PLCategoryCodeAssignmentException::notFound($categoryId);
        }

        $currentCode = trim((string) $category->getCode());
        if ($currentCode === $code) {
            return false;
        }
        if ('' !== $currentCode) {
            throw PLCategoryCodeAssignmentException::hasOtherCode($categoryId, $currentCode);
        }
        if (PLCategoryType::LEAF_INPUT !== $category->getType()) {
            throw PLCategoryCodeAssignmentException::notLeafInput($categoryId);
        }

        /** @var PLCategory|null $other */
        $other = $this->plCategoryRepository->findOneBy(['company' => $companyId, 'code' => $code]);
        if (null !== $other) {
            throw PLCategoryCodeAssignmentException::codeTaken($code, (string) $other->getId());
        }

        $category->setCode($code);
        $this->entityManager->persist($category);

        return true;
    }

    /**
     * Удаляет документ ОПиУ и пересчитывает PL-регистр за день документа.
     *
     * Идемпотентен: если документ уже удалён — молча возвращает управление.
     * Используется при переоткрытии этапа «Закрытие месяца».
     *
     * @throws \DomainException если документ не принадлежит компании
     */
    public function deletePLDocument(string $companyId, string $documentId): void
    {
        ($this->deleteAction)($companyId, $documentId);
    }

    /**
     * Создаёт Document + DocumentOperation из транзакции ДДС.
     *
     * Транзакцию передаёт вызывающий Action Cash, уже загрузившим её в рамках
     * компании: Finance не читает репозитории Cash (этап 7.2 плана Cash). Связь
     * Document ↔ CashTransaction остаётся ORM-связью сущностей.
     *
     * Без flush() — flush выполняется в вызывающем Action.
     *
     * @throws \DomainException если транзакция не принадлежит компании или не совпадает с командой
     * @throws \DomainException при IDOR-нарушении по контрагенту, проекту или категории
     */
    public function createDocumentFromCashTransaction(
        string $companyId,
        CashTransaction $tx,
        CreateDocumentCommand $command,
    ): string {
        if ($tx->getId() !== $command->cashTransactionId || $tx->getCompany()->getId() !== $companyId) {
            throw new \DomainException('Транзакция ДДС не найдена или не принадлежит компании.');
        }

        $counterparty = null;
        if (null !== $command->counterpartyId) {
            $counterparty = $this->counterpartyRepository->find($command->counterpartyId);
            if (!$counterparty || $counterparty->getCompany()->getId() !== $companyId) {
                throw new \DomainException('Контрагент не найден или не принадлежит компании.');
            }
        }

        $projectDirection = null;
        if (null !== $command->projectDirectionId) {
            $projectDirection = $this->projectDirectionRepository->find($command->projectDirectionId);
            if (!$projectDirection || $projectDirection->getCompany()->getId() !== $companyId) {
                throw new \DomainException('Направление проекта не найдено или не принадлежит компании.');
            }
        }

        $plCategory = null;
        if (null !== $command->plCategoryId) {
            $plCategory = $this->plCategoryRepository->find($command->plCategoryId);
            if (!$plCategory || $plCategory->getCompany()->getId() !== $companyId) {
                throw new \DomainException('Категория ОПиУ не найдена или не принадлежит компании.');
            }
        }

        $document = new Document(Uuid::uuid4()->toString(), $tx->getCompany());
        $document->setDate($command->occurredAt);
        $document->setType(DocumentType::CASHFLOW_EXPENSE);
        $document->setDescription($tx->getDescription());
        $document->setCounterparty($counterparty);
        $document->setProjectDirection($projectDirection);
        $document->setResponsibilityCenterId($command->responsibilityCenterId);

        if ($command->createdWithViolation) {
            $document->markAsCreatedWithViolation();
            $tx->markAsHavingViolatedDocument();
        }

        $operation = new DocumentOperation();
        $operation->setAmount($command->amount);
        $operation->setProjectDirection($projectDirection);
        $operation->setResponsibilityCenterId($command->responsibilityCenterId);
        $operation->setCategory($plCategory);
        $document->addOperation($operation);

        $this->responsibilityCenterNormalizer->prepareExplicitDocument($document, $tx->getCompany());

        $tx->assertCanAllocateAmount((float) $command->amount);

        $tx->addDocument($document);

        $this->entityManager->persist($document);

        return $document->getId();
    }

    /**
     * Обновляет PL-регистр за день документа.
     * Вызывать после flush() в Action.
     *
     * @throws \DomainException если документ не найден
     */
    public function updatePLRegisterForDocument(string $documentId): void
    {
        $document = $this->documentRepository->find($documentId);

        if (!$document) {
            throw new \DomainException('Документ не найден.');
        }

        $this->plRegisterUpdater->updateForDocument($document);
    }

    /**
     * Сбросить кэш дашборда компании после commit транзакции, в которой вызывался
     * updatePLRegisterForDocument(): сброс внутри транзакции виден раньше новых сумм.
     */
    public function invalidatePLRegisterCache(string $companyId): void
    {
        $this->plRegisterUpdater->invalidateCacheForCompanyId($companyId);
    }

    /**
     * Read-only comparison using the register's canonical calculator and full
     * date/category/project/responsibility-center key. A mutating caller owns
     * the transaction and recalculation lock; standalone callers own their snapshot.
     */
    public function isPLRegisterConsistent(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to): bool
    {
        $company = $this->companyFacade->findById($companyId);
        if (null === $company) {
            return false;
        }
        $actual = [];
        foreach ($this->dailyTotals->findRowsForRange($companyId, $from, $to) as $row) {
            if (null !== $row->categoryId) {
                $actual[$row->key()] = $row;
            }
        }
        foreach ($this->plRegisterUpdater->calculateRows($company, $from, $to) as $row) {
            if (null === $row->categoryId) {
                continue;
            }
            $stored = $actual[$row->key()] ?? null;
            if (null === $stored || 0 !== bccomp($row->income, $stored->income, 2) || 0 !== bccomp($row->expense, $stored->expense, 2)) {
                return false;
            }
            unset($actual[$row->key()]);
        }

        return [] === $actual;
    }
}
