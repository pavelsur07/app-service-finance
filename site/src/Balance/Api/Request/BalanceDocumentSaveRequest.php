<?php

declare(strict_types=1);

namespace App\Balance\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Черновик документа баланса. Правила проведения, точность сумм и ключ повтора проверяет `BalanceLedgerService`.
 */
#[OA\Schema(required: ['requestKey', 'kind', 'date', 'reason', 'lines', 'version', 'post', 'confirmZero'])]
final readonly class BalanceDocumentSaveRequest
{
    /** Контекст разбора: пропущенное поле не подменяется значением по умолчанию. */
    public const array REQUIRE_ALL = [AbstractNormalizer::REQUIRE_ALL_PROPERTIES => true];

    /** @param list<BalanceDocumentLineRequest> $lines */
    public function __construct(
        #[Assert\NotBlank(message: 'Укажите ключ запроса.')]
        #[OA\Property(description: 'Один на открытую форму: повтор создания возвращает тот же документ')]
        public string $requestKey,
        #[Assert\Choice(choices: ['opening', 'operation', 'correction'], message: 'Выберите вид документа.')]
        #[OA\Property(enum: ['opening', 'operation', 'correction'])]
        public string $kind,
        #[Assert\Sequentially([new Assert\NotBlank(message: 'Укажите дату.'), new Assert\Date(message: 'Укажите дату.')])]
        #[OA\Property(format: 'date')]
        public string $date,
        public string $reason,
        #[Assert\Valid]
        public array $lines,
        #[OA\Property(description: 'Версия изменяемого документа; у нового — null')]
        public ?int $version,
        #[OA\Property(description: 'Сохранить и сразу провести')]
        public bool $post,
        #[OA\Property(description: 'Подтверждение начала учёта с нулевыми остатками')]
        public bool $confirmZero,
    ) {
    }

    /** @return list<array{accountId: string, direction: string, amount: string}> строки в виде `BalanceLedgerService` */
    public function ledgerLines(): array
    {
        return array_map(static fn (BalanceDocumentLineRequest $line): array => ['accountId' => $line->accountId, 'direction' => $line->direction, 'amount' => $line->amount], $this->lines);
    }
}
