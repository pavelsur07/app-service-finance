<?php

declare(strict_types=1);

namespace App\Balance\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Validator\Constraints as Assert;

/** Создание и правка счёта учёта. Закреплённые поля использованного счёта проверяет `BalanceStructureService`. */
#[OA\Schema(required: ['articleId', 'name', 'code', 'allowNegative'])]
final readonly class BalanceAccountFormRequest
{
    /** Контекст разбора: пропущенное поле не подменяется значением по умолчанию. */
    public const array REQUIRE_ALL = [AbstractNormalizer::REQUIRE_ALL_PROPERTIES => true];

    #[Assert\NotBlank(message: 'Укажите название.')]
    #[Assert\Length(max: 255, maxMessage: 'Не больше {{ limit }} символов.')]
    public string $name;
    #[Assert\NotBlank(message: 'Укажите код.')]
    #[Assert\Length(max: 64, maxMessage: 'Не больше {{ limit }} символов.')]
    public string $code;

    public function __construct(
        #[Assert\Sequentially([new Assert\NotBlank(message: 'Выберите статью.'), new Assert\Uuid(message: 'Выберите статью.', strict: false)])]
        public string $articleId,
        string $name,
        string $code,
        public bool $allowNegative,
    ) {
        $this->name = trim($name);
        $this->code = trim($code);
    }
}
