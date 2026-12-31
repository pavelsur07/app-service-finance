<?php

declare(strict_types=1);

namespace App\Balance\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/** Назначение счёта операциям одной группы. Ключи правил строит сервер. */
#[OA\Schema(required: ['revision', 'scope', 'inflow', 'categoryId', 'partyId', 'sourceIds', 'accountId'])]
final readonly class BalanceCashAssignRequest
{
    /**
     * @param int $revision версия настроек, которую видел пользователь
     * @param list<string> $sourceIds операции группы, не больше 100
     * @param string|null $accountId null — убрать назначение
     */
    public function __construct(
        public int $revision,
        #[Assert\Choice(choices: ['operation', 'party', 'category'], message: 'Выберите, для чего действует назначение.')]
        #[OA\Property(enum: ['operation', 'party', 'category'])]
        public string $scope,
        public bool $inflow,
        #[Assert\Uuid(message: 'Проверьте данные операции.', strict: false)]
        public ?string $categoryId,
        #[Assert\Uuid(message: 'Проверьте данные операции.', strict: false)]
        public ?string $partyId,
        #[Assert\Count(min: 1, max: 100, minMessage: 'Выберите хотя бы одну операцию.', maxMessage: 'За один раз — не больше {{ limit }} операций.')]
        #[Assert\All([new Assert\NotBlank(), new Assert\Uuid(message: 'Проверьте данные операции.', strict: false)])]
        #[OA\Property(type: 'array', items: new OA\Items(type: 'string'))]
        public array $sourceIds,
        #[Assert\Uuid(message: 'Проверьте счёт.', strict: false)]
        public ?string $accountId,
    ) {
    }
}
