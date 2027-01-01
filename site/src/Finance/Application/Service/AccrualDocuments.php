<?php

declare(strict_types=1);

namespace App\Finance\Application\Service;

use App\Finance\Application\DTO\AccrualCategory;
use App\Finance\Application\DTO\AccrualDocument;
use App\Finance\Application\DTO\AccrualLine;
use App\Finance\Application\DTO\DocumentRubRates;
use App\Finance\Entity\Document;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\PLDocumentSource;
use App\Finance\Enum\PlNature;
use App\Finance\Repository\DocumentRepository;
use App\Finance\Repository\PLCategoryRepository;

/** Документы ОПиУ как начисления. Суммы и знак — те же, что у регистра (DocumentPlContribution). */
final readonly class AccrualDocuments
{
    private const string COST_OF_GOODS = 'COGS_PRODUCT';

    public function __construct(
        private DocumentRepository $documents,
        private PLCategoryRepository $categories,
        private DocumentPlContribution $contribution,
        private DocumentRubValuation $valuation,
    ) {
    }

    /**
     * @param list<string>|null $ids
     *
     * @return list<AccrualDocument>
     */
    public function read(string $companyId, string $from, string $to, ?array $ids, ?AccrualDocument $after, ?int $limit): array
    {
        return $this->documents->mapActiveForAccruals($companyId, $from, $to, $ids, $after?->date, $after?->id, $limit, function (array $documents) use ($companyId): array {
            /** @var list<PLCategory> $tree */
            $tree = $this->categories->findBy(['company' => $companyId]);
            $profit = ProfitCategories::of($tree);
            $rates = $this->valuation->forDocuments($documents);

            return array_map(fn (Document $document): AccrualDocument => $this->document($document, $profit, $rates), $documents);
        });
    }

    /** @return list<AccrualCategory> статьи ввода, которые начисляются; пусто — состав прибыли не определён */
    public function categories(string $companyId): array
    {
        /** @var list<PLCategory> $tree */
        $tree = $this->categories->findBy(['company' => $companyId], ['sortOrder' => 'ASC', 'name' => 'ASC']);
        $profit = ProfitCategories::of($tree) ?? [];
        $result = [];
        foreach ($tree as $category) {
            if (isset($profit[(string) $category->getId()]) && !self::isCostOfGoods($category)) {
                $result[] = new AccrualCategory((string) $category->getId(), $category->getCode(), $category->getName());
            }
        }

        return $result;
    }

    /** @param array<string, bool>|null $profit */
    private function document(Document $document, ?array $profit, DocumentRubRates $rates): AccrualDocument
    {
        $lines = [];
        $issue = match (true) {
            null === $profit => 'В дереве ОПиУ нет статьи с кодом NET_PROFIT: состав прибыли не определён.',
            default => null,
        };
        $priced = !DocumentRubRates::isForeign($document) || null !== $rates->rateFor($document);
        $manual = match (true) {
            PLDocumentSource::DEALS === $document->getSource() => 'Реализация по сделке проводится вручную.',
            !$priced => 'Документ по валютной оплате: проведите его вручную. На дату оплаты нет курса, в сумму он не вошёл.',
            DocumentRubRates::isForeign($document) => 'Документ по валютной оплате: проведите его вручную.',
            default => null,
        };
        // Такой документ сервис не проведёт и после исправления строк: неполные пропускаем.
        $skipIncomplete = null !== $manual;
        foreach (null === $issue && $priced ? $document->getOperations() : [] as $operation) {
            $category = $operation->getPlCategory();
            if ($skipIncomplete && (null === $category || null === ($operation->getProjectDirection() ?? $document->getProjectDirection()))) {
                continue;
            }
            if (null === $category) {
                $issue = 'Укажите статью ОПиУ в каждой строке документа.';
                break;
            }
            // Строку без проекта регистр не учитывает: начислять то, чего нет в отчёте, нельзя.
            if (null === ($operation->getProjectDirection() ?? $document->getProjectDirection())) {
                $issue = 'Укажите проект документа ОПиУ.';
                break;
            }
            $part = $this->contribution->forOperation($operation, $rates);
            if (null === $part || 0 === bccomp($part['amount'], '0', 2)) {
                continue;
            }
            $whole = $profit[(string) $category->getId()] ?? null;
            if (false === $whole && !self::isCostOfGoods($category)) {
                $manual ??= sprintf('Статья «%s» входит в прибыль не полной суммой: проверьте формулы и веса ОПиУ или проведите документ вручную.', $category->getName());
            }
            $lines[] = new AccrualLine(
                (string) $category->getId(),
                $category->getCode(),
                $category->getName(),
                PlNature::INCOME->value === $part['nature'] ? $part['amount'] : bcmul($part['amount'], '-1', 2),
                null !== $whole,
                self::isCostOfGoods($category),
            );
        }

        return new AccrualDocument(
            (string) $document->getId(),
            $document->getDate()->format('Y-m-d'),
            $document->getSource(),
            $document->getCashTransaction()?->getId(),
            $issue,
            null === $issue ? $lines : [],
            null === $issue ? $manual : null,
        );
    }

    private static function isCostOfGoods(PLCategory $category): bool
    {
        for ($node = $category; null !== $node; $node = $node->getParent()) {
            if (self::COST_OF_GOODS === $node->getCode()) {
                return true;
            }
        }

        return false;
    }
}
