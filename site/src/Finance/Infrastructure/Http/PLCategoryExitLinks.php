<?php

declare(strict_types=1);

namespace App\Finance\Infrastructure\Http;

use App\Company\Enum\CompanyModule;
use App\Company\Security\ActiveCompanyModules;
use App\Company\Security\ModuleAccess;
use App\Finance\Api\Response\PLCategoryExitLink;
use App\Finance\Application\DTO\PLCategoryUsage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Ссылки-выходы диалога «Статью нельзя удалить»: куда идти за каждой причиной запрета.
 * В отключённый у компании или недоступный пользователю модуль ссылки нет.
 */
final readonly class PLCategoryExitLinks
{
    private const NAMED_REFS = 3;

    public function __construct(
        private UrlGeneratorInterface $urls,
        private ActiveCompanyModules $modules,
        private AuthorizationCheckerInterface $access,
    ) {
    }

    public function visibleSummary(PLCategoryUsage $usage): string
    {
        return (new PLCategoryUsage(
            $usage->children,
            $usage->documentOperations,
            $usage->deletedDocumentOperations,
            $usage->cashflowCategories,
            $usage->loans > 0 && $this->modules->enabled(CompanyModule::LOANS) ? $usage->loans : 0,
            $usage->saleMappings > 0 && $this->canSeeMarketplace() ? $usage->saleMappings : 0,
        ))->summary();
    }

    private function canSeeMarketplace(): bool
    {
        return $this->access->isGranted(ModuleAccess::MARKETPLACE_READ) && $this->modules->enabled(CompanyModule::MARKETPLACE);
    }

    /**
     * @param bool $withList вести вложенные статьи в список статей (на самом списке не нужно)
     *
     * @return list<PLCategoryExitLink>
     */
    public function build(string $categoryId, PLCategoryUsage $usage, bool $withList = false): array
    {
        $links = [];
        if ($withList && $usage->children > 0) {
            $links[] = $this->link('Вложенные статьи — в списке статей', 'pl_category_index');
        }
        if ($usage->documentOperations > 0) {
            $links[] = $this->link('Документы со статьёй', 'document_index', ['category' => $categoryId]);
        }
        if ($usage->deletedDocumentOperations > 0) {
            $links[] = $this->link('Удалённые документы со статьёй', 'document_deleted_index', ['category' => $categoryId]);
        }
        foreach (\array_slice($usage->cashflowCategoryRefs, 0, self::NAMED_REFS) as $ref) {
            $links[] = $this->link('Статья ДДС «'.$ref['name'].'»', 'cashflow_category_edit', ['id' => $ref['id']]);
        }
        if (\count($usage->cashflowCategoryRefs) > self::NAMED_REFS) {
            $links[] = $this->link('Все статьи ДДС', 'cashflow_category_index');
        }
        if ([] !== $usage->loanRefs && $this->modules->enabled(CompanyModule::LOANS)) {
            foreach (\array_slice($usage->loanRefs, 0, self::NAMED_REFS) as $ref) {
                $links[] = $this->link('Кредит «'.$ref['name'].'»', 'loan_edit', ['id' => $ref['id']]);
            }
            if (\count($usage->loanRefs) > self::NAMED_REFS) {
                $links[] = $this->link('Все кредиты', 'loan_index');
            }
        }
        if ($usage->saleMappings > 0 && $this->canSeeMarketplace()) {
            $links[] = $this->link('Правила продаж маркетплейсов', 'marketplace_pl_mappings_index');
        }

        return $links;
    }

    /** @param array<string, string> $parameters */
    private function link(string $label, string $route, array $parameters = []): PLCategoryExitLink
    {
        return new PLCategoryExitLink($this->urls->generate($route, $parameters), $label);
    }
}
