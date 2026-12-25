<?php

declare(strict_types=1);

namespace App\Deals\DTO;

use App\Deals\Entity\ChargeType;
use Symfony\Component\Validator\Constraints as Assert;

final class ChargeTypeFormData
{
    #[Assert\NotBlank(message: 'Укажите код.')]
    #[Assert\Length(max: 64, maxMessage: 'Код — не длиннее {{ limit }} символов.')]
    public ?string $code = null;

    #[Assert\NotBlank(message: 'Укажите название.')]
    #[Assert\Length(max: 255, maxMessage: 'Название — не длиннее {{ limit }} символов.')]
    public ?string $name = null;

    public bool $isActive = true;

    public static function fromEntity(ChargeType $entity): self
    {
        $data = new self();
        $data->code = $entity->getCode();
        $data->name = $entity->getName();
        $data->isActive = $entity->isActive();

        return $data;
    }

    public function applyToEntity(ChargeType $entity): void
    {
        $entity->setCode((string) $this->code)
            ->setName((string) $this->name)
            ->setIsActive($this->isActive);
    }
}
