<?php

declare(strict_types=1);

namespace App\Company\Api\Response;

use App\Company\Entity\Counterparty;
use App\Company\Enum\CounterpartyDisplayNameSource;
use App\Company\Enum\CounterpartyType;
use OpenApi\Attributes as OA;

/** Контрагент справочника: строка списка и карточка. */
final readonly class CounterpartyRow
{
    /**
     * @param string $shownName название в списках и при выборе: отображаемое, без него — исходное
     * @param string $name исходное название
     * @param bool $manualName отображаемое название задано вручную
     * @param string|null $suggestion название по правилам, если оно отличается от показанного
     */
    public function __construct(
        public string $id,
        public string $shownName,
        public string $name,
        public bool $manualName,
        public ?string $suggestion,
        public ?string $inn,
        public ?string $kpp,
        #[OA\Property(type: 'string', enum: CounterpartyType::class)]
        public string $type,
        public bool $archived,
    ) {
    }

    public static function of(Counterparty $item, ?string $suggestion): self
    {
        return new self(
            $item->getId(),
            $item->getDisplayName() ?? $item->getName(),
            $item->getName(),
            null !== $item->getDisplayName() && CounterpartyDisplayNameSource::MANUAL === $item->getDisplayNameSource(),
            $suggestion,
            $item->getInn(),
            $item->getKpp(),
            $item->getType()->value,
            $item->isArchived(),
        );
    }
}
