<?php

declare(strict_types=1);

namespace App\Finance\Infrastructure\Http;

use App\Company\Entity\Company;
use App\Company\Entity\ProjectDirection;
use App\Company\Facade\CompanyFacade;
use App\Company\Facade\CounterpartyFacade;
use App\Company\Facade\FinancialResponsibilityCenterFacade;
use App\Company\Security\ModuleAccess;
use App\Finance\Api\Response\DocumentCardResponse;
use App\Finance\Api\Response\DocumentFormOptionsResponse;
use App\Finance\Application\DTO\DocumentRubRates;
use App\Finance\Application\Service\DocumentFingerprint;
use App\Finance\Application\Service\DocumentPlContribution;
use App\Finance\Application\Service\DocumentRubValuation;
use App\Finance\Application\Service\PlNatureResolver;
use App\Finance\Entity\Document;
use App\Finance\Entity\DocumentOperation;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\DocumentType;
use App\Finance\Enum\PLDocumentSource;
use App\Finance\Enum\PlNature;
use App\Finance\Repository\PLCategoryRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/** Ответы API документа ОПиУ: карточка и варианты формы. */
final readonly class DocumentCard
{
    public function __construct(
        private PLCategoryRepository $categories,
        private CompanyFacade $companies,
        private FinancialResponsibilityCenterFacade $centers,
        private CounterpartyFacade $counterparties,
        private DocumentRubValuation $rubValuation,
        private DocumentPlContribution $contribution,
        private PlNatureResolver $natures,
        private Security $security,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function options(Company $company): DocumentFormOptionsResponse
    {
        $projects = $this->companies->listProjectDirectionEntities((string) $company->getId(), true);
        $parents = array_flip(self::ids(array_map(static fn (ProjectDirection $project): ?string => $project->getParent()?->getId(), $projects)));

        return new DocumentFormOptionsResponse([
            'defaultDate' => (new \DateTimeImmutable())->format('Y-m-d'),
            'types' => array_map(static fn (DocumentType $type): array => ['value' => $type->value, 'label' => $type->label()], DocumentType::cases()),
            'categories' => array_map(static fn (PLCategory $category): array => [
                'id' => (string) $category->getId(),
                'name' => $category->getName(),
                'level' => $category->getLevel(),
                'parentId' => $category->getParent()?->getId(),
                'flow' => $category->getFlow()->value,
            ], array_values($this->categories->findTreeByCompany($company))),
            'projects' => array_map(static fn (ProjectDirection $project): array => [
                'id' => (string) $project->getId(),
                'name' => $project->getName(),
                'level' => $project->getLevel(),
                'parentId' => $project->getParent()?->getId(),
                'disabled' => isset($parents[(string) $project->getId()]),
            ], $projects),
            'responsibilityCenters' => array_map(
                static fn ($center): array => ['id' => $center->id, 'label' => \sprintf('%s [%s]', $center->name, $center->code)],
                $this->centers->getActiveChoices((string) $company->getId()),
            ),
        ]);
    }

    public function card(Document $document): DocumentCardResponse
    {
        $company = $document->getCompany();
        $companyId = (string) $company->getId();
        $this->categories->findTreeByCompany($company); // Статьи операций — одним запросом.
        $operations = array_values($document->getOperations()->toArray());
        $rates = $this->rubValuation->forDocuments([$document]);
        $hasRate = null !== $rates->rateFor($document);
        $names = $this->counterparties->getLabelsByIds($companyId, self::ids([
            $document->getCounterparty()?->getId(),
            ...array_map(static fn (DocumentOperation $operation): ?string => $operation->getCounterparty()?->getId(), $operations),
        ]));
        $active = array_column($this->centers->getActiveChoices($companyId), null, 'id');
        $centers = [];
        foreach (self::ids([
            $document->getResponsibilityCenterId(),
            ...array_map(static fn (DocumentOperation $operation): ?string => $operation->getResponsibilityCenterId(), $operations),
        ]) as $id) {
            // Действующие загружены одним запросом; по одному читается только архивный.
            $center = $active[$id] ?? $this->centers->findByIdAndCompany($id, $companyId);
            if (null !== $center) {
                $centers[$id] = ['id' => $id, 'name' => \sprintf('%s [%s]', $center->name, $center->code)];
            }
        }
        $counterpartyId = $document->getCounterparty()?->getId();
        $nature = $this->natures->forDocument($document);
        $refund = DocumentPlContribution::hasRefund($document);
        $canWrite = $this->security->isGranted(ModuleAccess::FINANCE_WRITE);
        $editable = $canWrite && !$document->isDeleted() && !\in_array($document->getSource(), [PLDocumentSource::DEALS, PLDocumentSource::PAYROLL], true);

        return new DocumentCardResponse([
            'id' => (string) $document->getId(),
            'version' => DocumentFingerprint::version($document),
            'date' => $document->getDate()->format('Y-m-d'),
            'number' => $document->getNumber(),
            'type' => $document->getType()->value,
            'typeLabel' => $document->getType()->label(),
            'status' => $document->getStatus()->value,
            'statusLabel' => $document->getStatus()->label(),
            'unmapped' => $document->isCreatedWithViolation(),
            'nature' => $nature instanceof PlNature ? $nature->value : $nature,
            'refund' => $refund,
            'description' => $document->getDescription(),
            // Чужая ссылка (данные испорчены в обход приложения) не раскрывает название.
            'counterparty' => isset($names[(string) $counterpartyId]) ? ['id' => (string) $counterpartyId, 'name' => $names[(string) $counterpartyId]] : null,
            'project' => self::project($document->getProjectDirection(), $company),
            'responsibilityCenter' => $centers[(string) $document->getResponsibilityCenterId()] ?? null,
            'currency' => DocumentRubRates::currencyOf($document),
            'fx' => self::fx($document, $rates),
            'basis' => self::basis($document),
            'operations' => array_map(fn (DocumentOperation $operation): array => [
                'id' => (string) $operation->getId(),
                'category' => null === $operation->getPlCategory() || $operation->getPlCategory()->getCompany() !== $company ? null : ['id' => (string) $operation->getPlCategory()->getId(), 'name' => $operation->getPlCategory()->getName()],
                'nature' => $this->natures->forOperation($operation)?->value,
                'refund' => DocumentPlContribution::isRefund($operation),
                'amount' => $operation->getAmount(),
                'amountRub' => $hasRate ? $this->contribution->forOperation($operation, $rates)['amount'] ?? null : null,
                'counterparty' => $names[(string) $operation->getCounterparty()?->getId()] ?? null,
                'project' => self::project($operation->getProjectDirection(), $company),
                'responsibilityCenter' => $centers[(string) $operation->getResponsibilityCenterId()] ?? null,
                'comment' => $operation->getComment(),
            ], $operations),
            'actions' => ['edit' => $editable, 'copy' => $editable && !$refund, 'delete' => $editable],
            'links' => [
                'settlementSource' => $canWrite ? $this->urls->generate('settlement_source_finance', ['id' => $document->getId()]) : null,
                'settlementCard' => isset($names[(string) $counterpartyId]) ? $this->urls->generate('settlement_card', ['id' => $counterpartyId]) : null,
                'payroll' => PLDocumentSource::PAYROLL === $document->getSource() && $canWrite && $this->security->isGranted(ModuleAccess::ADMIN_WRITE)
                    ? $this->urls->generate('payroll_index', ['month' => $document->getDate()->format('Y-m')])
                    : null,
            ],
        ]);
    }

    /** @return array{rate: ?string, rateDate: ?string, basisRub: ?string}|null */
    private static function fx(Document $document, DocumentRubRates $rates): ?array
    {
        $transaction = $document->getCashTransaction();

        return null === $transaction || !DocumentRubRates::isForeign($document) ? null : [
            'rate' => $rates->rateFor($document),
            'rateDate' => $rates->rateDateFor($document),
            'basisRub' => $rates->toRub($document, $transaction->getAmount()),
        ];
    }

    /** @return array<string, string>|null */
    private static function basis(Document $document): ?array
    {
        $transaction = $document->getCashTransaction();
        if (null === $transaction) {
            return null;
        }
        $transaction->recalculateAllocatedAmount();

        return [
            'id' => (string) $transaction->getId(),
            'date' => $transaction->getOccurredAt()->format('Y-m-d'),
            'account' => $transaction->getMoneyAccount()->getName(),
            'direction' => $transaction->getDirection()->value,
            'amount' => $transaction->getAmount(),
            'allocated' => $transaction->getAllocatedMoney()->toDecimalString(),
            'remaining' => $transaction->getRemainingMoney()->toDecimalString(),
            'available' => $transaction->getRemainingMoney($document)->toDecimalString(),
        ];
    }

    /** @return array{id: string, name: string}|null */
    private static function project(?ProjectDirection $project, Company $company): ?array
    {
        return null === $project || $project->getCompany() !== $company ? null : ['id' => (string) $project->getId(), 'name' => $project->getName()];
    }

    /**
     * @param list<string|null> $ids
     *
     * @return list<string>
     */
    private static function ids(array $ids): array
    {
        return array_values(array_unique(array_filter($ids, static fn (?string $id): bool => null !== $id)));
    }
}
