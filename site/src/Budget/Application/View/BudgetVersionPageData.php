<?php

declare(strict_types=1);

namespace App\Budget\Application\View;

use App\Budget\Entity\BudgetVersion;

/** Данные варианта для React-страниц бюджета. */
final readonly class BudgetVersionPageData
{
    public string $id;
    public string $name;
    public string $status;
    public string $statusLabel;
    public int $year;
    public ?string $copiedFromId;
    public string $updatedAt;

    public function __construct(BudgetVersion $version)
    {
        $this->id = $version->getId();
        $this->name = $version->getName();
        $this->status = $version->getStatus()->value;
        $this->statusLabel = $version->getStatus()->label();
        $this->year = $version->getYear();
        $this->copiedFromId = $version->getCopiedFromId();
        $this->updatedAt = $version->getUpdatedAt()->format('d.m.Y H:i');
    }
}
