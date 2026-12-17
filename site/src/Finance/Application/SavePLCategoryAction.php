<?php

declare(strict_types=1);

namespace App\Finance\Application;

use App\Finance\Application\Service\PLRegisterUpdater;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\PLFlow;
use App\Finance\Exception\DocumentFxRateMissingException;
use App\Finance\Exception\PLCategoryFlowLockedException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Статья ОПиУ из формы (создание и правка), граница транзакции здесь, а не в контроллере.
 * Сменилось движение — регистр ОПиУ за дни документов статьи пересчитывается тем же commit.
 */
final readonly class SavePLCategoryAction
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private PLRegisterUpdater $plRegisterUpdater,
    ) {
    }

    /**
     * @param PLFlow|null $initialFlow движение до применения формы; null — новая статья, документов у неё нет
     *
     * @throws PLCategoryFlowLockedException|DocumentFxRateMissingException транзакция откатывается
     */
    public function __invoke(PLCategory $category, ?PLFlow $initialFlow = null): void
    {
        $flowChanged = null !== $initialFlow && $initialFlow !== $category->getFlow();

        $this->entityManager->wrapInTransaction(function () use ($category, $flowChanged): void {
            $this->entityManager->persist($category);
            $this->entityManager->flush();
            if ($flowChanged) {
                $this->plRegisterUpdater->recalcForCategories($category->getCompany(), [(string) $category->getId()]);
            }
        });

        if ($flowChanged) {
            $this->plRegisterUpdater->invalidateCacheForCompanyId((string) $category->getCompany()->getId());
        }
    }
}
