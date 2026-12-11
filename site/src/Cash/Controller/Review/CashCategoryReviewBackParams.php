<?php

declare(strict_types=1);

namespace App\Cash\Controller\Review;

use App\Cash\Application\DTO\CashCategoryReviewMonth;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Request;

/**
 * Куда вернуться после решения: тот же месяц, страница и фильтр. `partial=1` (экран с JS) — только решённая строка.
 */
final class CashCategoryReviewBackParams
{
    /**
     * @param list<int|string> $ids операции решения
     *
     * @return array<string, string|int>
     */
    public static function of(Request $request, ?CashCategoryReviewMonth $month, array $ids): array
    {
        $id = 1 === count($ids) && Uuid::isValid((string) $ids[0]) ? (string) $ids[0] : null;
        $partial = '1' === $request->request->get('partial');

        return array_filter([
            'month' => $month?->key(),
            'page' => $request->query->getInt('page'),
            'show' => CashCategoryReviewIndexController::SHOW_ALL === $request->query->get('show') ? CashCategoryReviewIndexController::SHOW_ALL : null,
            'row' => $partial ? $id : null,
            '_fragment' => !$partial && null !== $id ? 'tx-'.$id : null,
        ]);
    }
}
