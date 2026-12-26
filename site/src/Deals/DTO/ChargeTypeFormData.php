<?php

declare(strict_types=1);

namespace App\Deals\DTO;

use App\Deals\Entity\ChargeType;
use App\Deals\Enum\ChargeKind;
use Symfony\Component\Validator\Constraints as Assert;

final class ChargeTypeFormData
{
    #[Assert\NotBlank(message: 'Укажите код.')]
    #[Assert\Length(max: 64, maxMessage: 'Код — не длиннее {{ limit }} символов.')]
    #[Assert\Regex('/^[A-Z0-9_]{1,64}$/D', message: 'Используйте A–Z, цифры и подчёркивание.')]
    public ?string $code = null;

    #[Assert\NotBlank(message: 'Укажите название.')]
    #[Assert\Length(max: 255, maxMessage: 'Название — не длиннее {{ limit }} символов.')]
    public ?string $name = null;

    #[Assert\NotBlank, Assert\Choice(['service', 'material', 'goods'])]
    public ?string $kind = null;

    #[Assert\Uuid, Assert\NotBlank(allowNull: true)]
    public ?string $expenseCategoryId = null;

    public bool $isActive = true;

    public static function fromEntity(ChargeType $entity): self
    {
        $data = new self();
        $data->kind = $entity->getKind()->value;
        $data->code = $entity->getCode();
        $data->name = $entity->getName();
        $data->isActive = $entity->isActive();

        return $data;
    }

    public function applyToEntity(ChargeType $entity): void
    {
        $entity->setKind(ChargeKind::from($this->kind ?? 'service'));
        $entity->setCode((string) $this->code)
            ->setName((string) $this->name)
            ->setIsActive($this->isActive);
    }
}
