<?php

declare(strict_types=1);

namespace App\Deals\Entity;

use App\Company\Entity\Company;
use App\Deals\Enum\ChargeKind;
use Doctrine\ORM\Mapping as ORM;
use Webmozart\Assert\Assert;

#[ORM\Entity]
#[ORM\Table(name: 'deal_charge_types')]
#[ORM\UniqueConstraint(name: 'uniq_deal_charge_type_company_code', columns: ['company_id', 'code'])]
#[ORM\Index(name: 'idx_deal_charge_type_company_active', columns: ['company_id', 'is_active'])]
class ChargeType
{
    #[ORM\Column(length: 16, enumType: ChargeKind::class, options: ['default' => 'service'])]
    private ChargeKind $kind = ChargeKind::SERVICE;

    public function getKind(): ChargeKind
    {
        return $this->kind;
    }

    public function setKind(ChargeKind $kind): void
    {
        $this->kind = $kind;
    }

    #[ORM\Id]
    #[ORM\Column(type: 'guid', unique: true)]
    private ?string $id = null;

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Company $company;

    #[ORM\Column(length: 64)]
    private string $code;

    #[ORM\Column(length: 255)]
    private string $name;

    #[ORM\Column(type: 'boolean', options: ['default' => true])]
    private bool $isActive = true;

    #[ORM\Column(type: 'guid', nullable: true)]
    private ?string $expenseCategoryId = null;

    public function expenseCategoryId(): ?string
    {
        return $this->expenseCategoryId;
    }

    public function setExpenseCategoryId(?string $id): void
    {
        $this->expenseCategoryId = $id;
        $this->updatedAt = new \DateTimeImmutable();
    }

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $updatedAt;

    public function __construct(string $id, Company $company, string $code, string $name)
    {
        Assert::uuid($id);

        $this->id = $id;
        $this->company = $company;
        $this->code = $code;
        $this->name = $name;
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): ?string
    {
        return $this->id;
    }

    public function getCompany(): Company
    {
        return $this->company;
    }

    public function setCompany(Company $company): self
    {
        $this->company = $company;

        return $this;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function setCode(string $code): self
    {
        $this->code = $code;

        return $this;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = $name;

        return $this;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function setIsActive(bool $isActive): self
    {
        $this->isActive = $isActive;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): self
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(\DateTimeImmutable $updatedAt): self
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }
}
