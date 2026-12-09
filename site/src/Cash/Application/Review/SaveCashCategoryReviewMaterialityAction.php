<?php

declare(strict_types=1);

namespace App\Cash\Application\Review;

use App\Cash\Entity\Review\CashCategoryReviewSetting;
use App\Cash\Repository\Review\CashCategoryReviewSettingRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Ручной порог существенности компании; null — вернуть расчёт от оборота.
 */
final class SaveCashCategoryReviewMaterialityAction
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CashCategoryReviewSettingRepository $settings,
        private readonly ClockInterface $clock,
    ) {
    }

    public function __invoke(string $companyId, ?string $threshold, string $userId): void
    {
        $this->entityManager->wrapInTransaction(function () use ($companyId, $threshold, $userId): void {
            // Под блокировкой проверки: первая настройка компании из двух вкладок не упадёт на первичном ключе.
            CloseCashCategoryReviewAction::lock($this->entityManager, $companyId);
            $now = $this->clock->now();
            $setting = $this->settings->findForCompany($companyId);
            if (null === $setting) {
                $setting = new CashCategoryReviewSetting($companyId, $now);
                $this->entityManager->persist($setting);
            }
            $setting->changeMaterialityThreshold($threshold, $userId, $now);
            $this->entityManager->flush();
        });
    }
}
