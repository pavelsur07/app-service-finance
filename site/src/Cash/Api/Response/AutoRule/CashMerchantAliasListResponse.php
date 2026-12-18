<?php

declare(strict_types=1);

namespace App\Cash\Api\Response\AutoRule;

use App\Cash\Http\CashMerchantAliasListView;
use OpenApi\Attributes as OA;

/** Привязки «название продавца в выписке → контрагент» (25 на страницу) и название для формы привязки. */
#[OA\Schema(
    schema: 'CashMerchantAliasListResponse',
    required: ['merchant', 'can_write', 'items', 'total', 'page', 'limit'],
    properties: [
        new OA\Property(property: 'merchant', description: 'Название продавца операции из ?transaction= для поля формы; пусто — без операции', type: 'string'),
        new OA\Property(property: 'can_write', description: 'Форма привязки и кнопки снятия', type: 'boolean'),
        new OA\Property(property: 'items', description: 'Пусто — «Привязок пока нет.»', type: 'array', items: new OA\Items(required: ['merchant', 'normalized_name', 'counterparty_id', 'counterparty_label', 'active_count', 'recognition', 'ambiguous'], properties: [
            new OA\Property(property: 'merchant', description: 'Название в выписке', type: 'string'),
            new OA\Property(property: 'normalized_name', type: 'string'),
            new OA\Property(property: 'counterparty_id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'counterparty_label', description: 'Метка или «Контрагент недоступен»', type: 'string'),
            new OA\Property(property: 'active_count', description: 'Действующих привязок у названия', type: 'integer'),
            new OA\Property(property: 'recognition', type: 'string'),
            new OA\Property(property: 'ambiguous', description: 'Больше одной действующей привязки — предупреждение', type: 'boolean'),
        ], type: 'object')),
        new OA\Property(property: 'total', type: 'integer'),
        new OA\Property(property: 'page', description: 'Страница вне диапазона нормализована', type: 'integer'),
        new OA\Property(property: 'limit', type: 'integer'),
    ],
)]
final readonly class CashMerchantAliasListResponse
{
    /** @param array<string, mixed> $body */
    private function __construct(private array $body)
    {
    }

    public static function fromView(CashMerchantAliasListView $view, string $merchant, bool $canWrite): self
    {
        $items = [];
        foreach ($view->rows as $row) {
            $active = $view->activeCounts[$row['normalized_name']] ?? 0;
            $items[] = [
                'merchant' => $row['display_name'],
                'normalized_name' => $row['normalized_name'],
                'counterparty_id' => $row['counterparty_id'],
                'counterparty_label' => $view->labels[$row['counterparty_id']] ?? 'Контрагент недоступен',
                'active_count' => $active,
                'recognition' => CashMerchantAliasListView::recognition($active),
                'ambiguous' => $active > 1,
            ];
        }

        return new self([
            'merchant' => $merchant,
            'can_write' => $canWrite,
            'items' => $items,
            'total' => $view->pager->getNbResults(),
            'page' => $view->pager->getCurrentPage(),
            'limit' => $view->pager->getMaxPerPage(),
        ]);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->body;
    }
}
