<?php

declare(strict_types=1);

namespace App\Company\Api\Request;

use App\Company\Application\DTO\CounterpartyFormData;
use App\Company\Enum\CounterpartyType;
use OpenApi\Attributes as OA;
use Symfony\Component\Form\Util\StringUtil;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/** Создание и правка контрагента. Правила полей — `CounterpartyFormData`. */
#[OA\Schema(required: ['id', 'name', 'inn', 'kpp', 'type'])]
final readonly class CounterpartyFormRequest
{
    /** Контекст разбора: пропущенное поле не подменяется null. */
    public const array REQUIRE_ALL = [AbstractNormalizer::REQUIRE_ALL_PROPERTIES => true];

    /** @param string|null $id создание: UUIDv7, один на открытую форму (ключ повтора); правка: null */
    public function __construct(
        #[Assert\NotBlank(message: 'Нужен ключ повтора.', allowNull: true)]
        #[Assert\Uuid(message: 'Неверный ключ повтора.', versions: [Assert\Uuid::V7_MONOTONIC])]
        public ?string $id,
        public string $name,
        public ?string $inn,
        public ?string $kpp,
        #[OA\Property(type: 'string', enum: CounterpartyType::class)]
        #[Assert\Choice(callback: [self::class, 'types'], message: 'Выберите тип.')]
        public string $type,
    ) {
    }

    #[Assert\Callback]
    public function validateForm(ExecutionContextInterface $context): void
    {
        foreach ($context->getValidator()->validate($this->toFormData()) as $violation) {
            $context->buildViolation((string) $violation->getMessage())->atPath($violation->getPropertyPath())->addViolation();
        }
    }

    public function toFormData(): CounterpartyFormData
    {
        $data = new CounterpartyFormData();
        $data->name = StringUtil::trim($this->name);
        $data->inn = self::orNull($this->inn);
        $data->kpp = self::orNull($this->kpp);
        $data->type = CounterpartyType::tryFrom($this->type) ?? CounterpartyType::LEGAL_ENTITY;

        return $data;
    }

    /** @return list<string> */
    public static function types(): array
    {
        return array_column(CounterpartyType::cases(), 'value');
    }

    private static function orNull(?string $value): ?string
    {
        $value = StringUtil::trim((string) $value);

        return '' === $value ? null : $value;
    }
}
