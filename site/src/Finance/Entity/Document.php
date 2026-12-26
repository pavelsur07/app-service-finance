<?php

declare(strict_types=1);

namespace App\Finance\Entity;

use App\Cash\Entity\Transaction\CashTransaction;
use App\Company\Entity\Company;
use App\Company\Entity\Counterparty;
use App\Company\Entity\ProjectDirection;
use App\Finance\Enum\DocumentStatus;
use App\Finance\Enum\DocumentType;
use App\Finance\Enum\PLDocumentSource;
use App\Finance\Enum\PLDocumentStream;
use App\Finance\Exception\DocumentForeignReferenceException;
use App\Finance\Repository\DocumentRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Webmozart\Assert\Assert;

#[ORM\Entity(repositoryClass: DocumentRepository::class)]
#[ORM\Table(name: 'documents')]
#[ORM\Index(name: 'idx_documents_company_deleted_at', columns: ['company_id', 'deleted_at'])]
class Document
{
    #[ORM\Id]
    #[ORM\Column(type: 'guid', unique: true)]
    private ?string $id = null;

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(nullable: false)]
    private Company $company;

    #[ORM\ManyToOne(targetEntity: CashTransaction::class, inversedBy: 'documents')]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?CashTransaction $cashTransaction = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $date;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $number = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $description = null;

    #[ORM\ManyToOne(targetEntity: Counterparty::class)]
    #[ORM\JoinColumn(nullable: true)]
    private ?Counterparty $counterparty = null;

    #[ORM\ManyToOne(targetEntity: ProjectDirection::class)]
    #[ORM\JoinColumn(nullable: true)]
    private ?ProjectDirection $projectDirection = null;

    #[ORM\Column(type: Types::GUID, nullable: true)]
    private ?string $responsibilityCenterId = null;

    #[ORM\Column(enumType: DocumentType::class, options: ['default' => DocumentType::OTHER->value])]
    private DocumentType $type = DocumentType::OTHER;

    #[ORM\Column(enumType: DocumentStatus::class, options: ['default' => DocumentStatus::ACTIVE->value])]
    private DocumentStatus $status = DocumentStatus::ACTIVE;

    #[ORM\OneToMany(mappedBy: 'document', targetEntity: DocumentOperation::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $operations;

    #[ORM\Column(enumType: PLDocumentSource::class, nullable: true, length: 32)]
    private ?PLDocumentSource $source = null;

    #[ORM\Column(enumType: PLDocumentStream::class, nullable: true, length: 32)]
    private ?PLDocumentStream $stream = null;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $createdWithViolation = false;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $deletedAt = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $deletedBy = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $deleteReason = null;

    public function __construct(string $id, Company $company)
    {
        Assert::uuid($id);
        $this->id = $id;
        $this->company = $company;
        $this->date = new \DateTimeImmutable();
        $this->operations = new ArrayCollection();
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
        $previous = $this->company;
        $this->company = $company;
        // Справочники документа и операций обязаны остаться своей компании и после смены;
        // при отказе документ остаётся в прежней компании.
        try {
            $this->assertOwnReference('counterparty', $this->counterparty?->getCompany(), $this->counterparty?->getId());
            $this->assertOwnReference('project direction', $this->projectDirection?->getCompany(), $this->projectDirection?->getId());
            $this->assertOwnReference('cash transaction', $this->cashTransaction?->getCompany(), $this->cashTransaction?->getId());
            foreach ($this->operations as $operation) {
                $operation->assertReferencesBelongTo($this);
            }
        } catch (DocumentForeignReferenceException $exception) {
            $this->company = $previous;

            throw $exception;
        }

        return $this;
    }

    public function getCashTransaction(): ?CashTransaction
    {
        return $this->cashTransaction;
    }

    public function setCashTransaction(?CashTransaction $cashTransaction): self
    {
        $this->assertOwnReference('cash transaction', $cashTransaction?->getCompany(), $cashTransaction?->getId());
        $this->cashTransaction = $cashTransaction;

        return $this;
    }

    public function getDate(): \DateTimeImmutable
    {
        return $this->date;
    }

    public function setDate(\DateTimeImmutable $date): self
    {
        $this->date = $date;

        return $this;
    }

    public function getNumber(): ?string
    {
        return $this->number;
    }

    public function setNumber(?string $number): self
    {
        $this->number = $number;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): self
    {
        $this->description = $description;

        return $this;
    }

    public function getCounterparty(): ?Counterparty
    {
        return $this->counterparty;
    }

    public function setCounterparty(?Counterparty $counterparty): self
    {
        $this->assertOwnReference('counterparty', $counterparty?->getCompany(), $counterparty?->getId());
        $this->counterparty = $counterparty;
        // Один документ — один контрагент: операции всегда несут контрагента шапки.
        foreach ($this->operations as $operation) {
            $operation->inheritCounterparty();
        }

        return $this;
    }

    public function getProjectDirection(): ?ProjectDirection
    {
        return $this->projectDirection;
    }

    public function setProjectDirection(?ProjectDirection $projectDirection): self
    {
        $this->assertOwnReference('project direction', $projectDirection?->getCompany(), $projectDirection?->getId());
        $this->projectDirection = $projectDirection;

        return $this;
    }

    public function getResponsibilityCenterId(): ?string
    {
        return $this->responsibilityCenterId;
    }

    public function setResponsibilityCenterId(?string $responsibilityCenterId): self
    {
        $this->responsibilityCenterId = $responsibilityCenterId;

        return $this;
    }

    public function getType(): DocumentType
    {
        return $this->type;
    }

    public function setType(DocumentType $type): self
    {
        $this->type = $type;

        return $this;
    }

    public function getStatus(): DocumentStatus
    {
        return $this->status;
    }

    public function setStatus(DocumentStatus $status): self
    {
        $this->status = $status;

        return $this;
    }

    /** @return Collection<int, DocumentOperation> */
    public function getOperations(): Collection
    {
        return $this->operations;
    }

    public function addOperation(DocumentOperation $op): self
    {
        if (!$this->operations->contains($op)) {
            // Операцию форма и импорт заполняют до привязки к документу: её справочники
            // проверяются здесь, до того как она станет частью документа.
            $op->assertReferencesBelongTo($this);
            $this->operations->add($op);
            $op->setDocument($this);
        }

        return $this;
    }

    public function removeOperation(DocumentOperation $op): self
    {
        if ($this->operations->removeElement($op)) {
            if ($op->getDocument() === $this) {
                $op->setDocument(null);
            }
        }

        return $this;
    }

    public function getTotalAmount(): float
    {
        $total = 0.0;

        foreach ($this->operations as $operation) {
            if ($operation instanceof DocumentOperation) {
                $total += (float) $operation->getAmount();
            }
        }

        return $total;
    }

    // + геттеры/сеттеры
    public function assertNotManagedRevision(): void
    {
        if (PLDocumentSource::DEALS === $this->source) {
            throw new \DomainException('Изменить реализацию можно только через сделку.');
        }
        if (PLDocumentSource::PAYROLL === $this->source) {
            throw new \DomainException('Изменить начисление можно только через ведомость зарплаты.');
        }
    }

    public function getSource(): ?PLDocumentSource
    {
        return $this->source;
    }

    public function setSource(?PLDocumentSource $source): self
    {
        $this->source = $source;

        return $this;
    }

    public function getStream(): ?PLDocumentStream
    {
        return $this->stream;
    }

    public function setStream(?PLDocumentStream $stream): self
    {
        $this->stream = $stream;

        return $this;
    }

    public function isCreatedWithViolation(): bool
    {
        return $this->createdWithViolation;
    }

    public function markAsCreatedWithViolation(): void
    {
        $this->createdWithViolation = true;
    }

    public function isDeleted(): bool
    {
        return null !== $this->deletedAt;
    }

    public function getDeletedAt(): ?\DateTimeImmutable
    {
        return $this->deletedAt;
    }

    public function getDeletedBy(): ?string
    {
        return $this->deletedBy;
    }

    public function getDeleteReason(): ?string
    {
        return $this->deleteReason;
    }

    public function markDeleted(?string $userId, ?string $reason = null): void
    {
        if ($this->isDeleted()) {
            return;
        }

        $this->deletedAt = new \DateTimeImmutable();
        $this->deletedBy = $userId;
        $this->deleteReason = $reason;
    }

    public function restore(): void
    {
        $this->deletedAt = null;
        $this->deletedBy = null;
        $this->deleteReason = null;
    }

    /**
     * Справочник документа — только своей компании: FK компанию не несут. Сравнение по id:
     * одна компания может прийти разными экземплярами (прокси Doctrine и загруженный объект).
     *
     * @internal для DocumentOperation — тот же инвариант для справочников операции
     */
    public function assertOwnReference(string $reference, ?Company $referenceCompany, ?string $referenceId): void
    {
        if (null === $referenceCompany) {
            return;
        }

        $companyId = (string) $this->company->getId();
        if ((string) $referenceCompany->getId() !== $companyId) {
            throw new DocumentForeignReferenceException($reference, (string) $referenceId, $companyId);
        }
    }
}
