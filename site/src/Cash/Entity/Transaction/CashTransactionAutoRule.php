<?php

declare(strict_types=1);

namespace App\Cash\Entity\Transaction;

use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleComparisonVersion;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionGroup;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleMode;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Cash\Repository\Transaction\CashTransactionAutoRuleRepository;
use App\Company\Entity\Company;
use App\Company\Entity\Counterparty;
use App\Company\Entity\ProjectDirection;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as AssertConstraint;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Webmozart\Assert\Assert;

#[ORM\Entity(repositoryClass: CashTransactionAutoRuleRepository::class)]
#[ORM\Table(name: 'cash_transaction_auto_rule')]
#[ORM\Index(name: 'idx_ctar_company', columns: ['company_id'])]
#[ORM\Index(name: 'idx_ctar_category', columns: ['cashflow_category_id'])]
#[ORM\Index(name: 'idx_ctar_counterparty', columns: ['counterparty_id'])]
#[ORM\Index(name: 'idx_ctar_company_active_priority', columns: ['company_id', 'is_active', 'priority'])]
class CashTransactionAutoRule
{
    #[ORM\Id]
    #[ORM\Column(type: 'guid', unique: true)]
    private ?string $id = null;

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(nullable: false)]
    private Company $company;

    #[ORM\Column(length: 255)]
    #[AssertConstraint\NotBlank(message: 'Укажите название автоправила.')]
    #[AssertConstraint\Length(max: 255, maxMessage: 'Название не должно быть длиннее {{ limit }} символов.')]
    private string $name;

    #[ORM\Column(enumType: CashTransactionAutoRuleAction::class)]
    private CashTransactionAutoRuleAction $action;

    #[ORM\Column(enumType: CashTransactionAutoRuleOperationType::class)]
    private CashTransactionAutoRuleOperationType $operationType;

    #[ORM\Column(options: ['default' => 100])]
    private int $priority = 100;

    #[ORM\Column(options: ['default' => true])]
    private bool $isActive = true;

    #[ORM\Column(options: ['default' => false])]
    private bool $suggestionOnly = false;

    #[ORM\Version]
    #[ORM\Column(type: 'integer', options: ['default' => 1])]
    private int $revision = 1;

    #[ORM\Column(type: 'smallint', enumType: CashTransactionAutoRuleComparisonVersion::class, options: ['default' => 1])]
    private CashTransactionAutoRuleComparisonVersion $comparisonVersion = CashTransactionAutoRuleComparisonVersion::LEGACY;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $disabledAt = null;

    #[ORM\Column(type: 'guid', nullable: true)]
    private ?string $createdByUserId = null;

    #[ORM\Column(type: 'guid', nullable: true)]
    private ?string $updatedByUserId = null;

    #[ORM\Column(type: 'guid', nullable: true)]
    private ?string $disabledByUserId = null;

    #[ORM\ManyToOne(targetEntity: Counterparty::class)]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?Counterparty $counterparty = null;

    #[ORM\ManyToOne(targetEntity: CashflowCategory::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    #[AssertConstraint\NotNull(message: 'Выберите статью ДДС.')]
    private ?CashflowCategory $cashflowCategory = null;

    #[ORM\ManyToOne(targetEntity: ProjectDirection::class)]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?ProjectDirection $projectDirection = null;

    #[ORM\Column(type: 'guid', nullable: true)]
    private ?string $responsibilityCenterId = null;

    /** @var Collection<int, CashTransactionAutoRuleCondition> */
    #[ORM\OneToMany(mappedBy: 'autoRule', targetEntity: CashTransactionAutoRuleCondition::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[AssertConstraint\Count(min: 1, minMessage: 'Добавьте хотя бы одно условие.')]
    #[AssertConstraint\Valid]
    private Collection $conditions;

    public function __construct(
        string $id,
        Company $company,
        string $name,
        CashTransactionAutoRuleAction $action,
        CashTransactionAutoRuleOperationType $operationType,
        ?CashflowCategory $cashflowCategory = null,
        ?Counterparty $counterparty = null,
        ?string $createdByUserId = null,
    ) {
        Assert::uuid($id);
        if (null !== $createdByUserId) {
            Assert::uuid($createdByUserId);
        }

        $now = new \DateTimeImmutable();
        $this->id = $id;
        $this->company = $company;
        $this->name = $name;
        $this->action = $action;
        $this->operationType = $operationType;
        if ($cashflowCategory) {
            $this->cashflowCategory = $cashflowCategory;
        }
        if ($counterparty) {
            $this->counterparty = $counterparty;
        }
        $this->createdAt = $now;
        $this->updatedAt = $now;
        $this->createdByUserId = $createdByUserId;
        $this->updatedByUserId = $createdByUserId;
        $this->conditions = new ArrayCollection();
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
        Assert::same($company->getId(), $this->company->getId(), 'Компания автоправила не может быть изменена.');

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

    public function getAction(): CashTransactionAutoRuleAction
    {
        return $this->action;
    }

    public function setAction(CashTransactionAutoRuleAction $action): self
    {
        $this->action = $action;

        return $this;
    }

    public function getOperationType(): CashTransactionAutoRuleOperationType
    {
        return $this->operationType;
    }

    public function setOperationType(CashTransactionAutoRuleOperationType $operationType): self
    {
        $this->operationType = $operationType;

        return $this;
    }

    public function getPriority(): int
    {
        return $this->priority;
    }

    public function setPriority(int $priority): self
    {
        $this->priority = $priority;

        return $this;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function setIsActive(bool $isActive): self
    {
        if ($isActive) {
            $this->enable();
        } else {
            $this->disable();
        }

        return $this;
    }

    public function getMode(): CashTransactionAutoRuleMode
    {
        return match (true) {
            $this->isActive => CashTransactionAutoRuleMode::AUTOMATIC,
            $this->suggestionOnly => CashTransactionAutoRuleMode::SUGGEST,
            default => CashTransactionAutoRuleMode::DISABLED,
        };
    }

    public function setMode(CashTransactionAutoRuleMode $mode, ?string $actorUserId = null): self
    {
        if ($mode === $this->getMode()) {
            return $this;
        }

        $this->assertActorUserId($actorUserId);
        $now = new \DateTimeImmutable();
        $disabled = CashTransactionAutoRuleMode::DISABLED === $mode;
        $this->isActive = CashTransactionAutoRuleMode::AUTOMATIC === $mode;
        $this->suggestionOnly = CashTransactionAutoRuleMode::SUGGEST === $mode;
        $this->disabledAt = $disabled ? $now : null;
        $this->disabledByUserId = $disabled ? $actorUserId : null;
        $this->recordUpdate($actorUserId, $now);

        return $this;
    }

    public function enable(?string $actorUserId = null): bool
    {
        if ($this->isActive) {
            return false;
        }
        $this->setMode(CashTransactionAutoRuleMode::AUTOMATIC, $actorUserId);

        return true;
    }

    public function disable(?string $actorUserId = null): bool
    {
        if (CashTransactionAutoRuleMode::DISABLED === $this->getMode()) {
            return false;
        }
        $this->setMode(CashTransactionAutoRuleMode::DISABLED, $actorUserId);

        return true;
    }

    public function recordUpdate(?string $actorUserId = null, ?\DateTimeImmutable $updatedAt = null): self
    {
        $this->assertActorUserId($actorUserId);
        $this->updatedAt = $updatedAt ?? new \DateTimeImmutable();
        $this->updatedByUserId = $actorUserId;

        return $this;
    }

    public function getRevision(): int
    {
        return $this->revision;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getDisabledAt(): ?\DateTimeImmutable
    {
        return $this->disabledAt;
    }

    public function getCreatedByUserId(): ?string
    {
        return $this->createdByUserId;
    }

    public function getUpdatedByUserId(): ?string
    {
        return $this->updatedByUserId;
    }

    public function getDisabledByUserId(): ?string
    {
        return $this->disabledByUserId;
    }

    public function getCounterparty(): ?Counterparty
    {
        return $this->counterparty;
    }

    public function setCounterparty(?Counterparty $counterparty): self
    {
        $this->counterparty = $counterparty;

        return $this;
    }

    public function getCashflowCategory(): ?CashflowCategory
    {
        return $this->cashflowCategory;
    }

    public function setCashflowCategory(CashflowCategory $cashflowCategory): self
    {
        $this->cashflowCategory = $cashflowCategory;

        return $this;
    }

    public function getProjectDirection(): ?ProjectDirection
    {
        return $this->projectDirection;
    }

    public function setProjectDirection(?ProjectDirection $projectDirection): self
    {
        $this->projectDirection = $projectDirection;

        return $this;
    }

    public function getResponsibilityCenterId(): ?string
    {
        return $this->responsibilityCenterId;
    }

    public function setResponsibilityCenterId(?string $responsibilityCenterId): self
    {
        if (null !== $responsibilityCenterId) {
            Assert::uuid($responsibilityCenterId);
        }

        $this->responsibilityCenterId = $responsibilityCenterId;

        return $this;
    }

    /** @return Collection<int, CashTransactionAutoRuleCondition> */
    public function getConditions(): Collection
    {
        return $this->conditions;
    }

    public function addCondition(CashTransactionAutoRuleCondition $condition): self
    {
        if (!$this->conditions->contains($condition)) {
            $this->conditions->add($condition);
            $condition->setAutoRule($this);
        }

        return $this;
    }

    public function removeCondition(CashTransactionAutoRuleCondition $condition): self
    {
        if ($this->conditions->removeElement($condition)) {
            if ($condition->getAutoRule() === $this) {
                $condition->setAutoRule(null);
            }
        }

        return $this;
    }

    /** Detached form data. Symfony may change existing condition objects during handleRequest(). */
    public function editableDraft(): self
    {
        $draft = clone $this;
        $draft->conditions = new ArrayCollection();
        foreach ($this->conditions as $condition) {
            $draft->addCondition(clone $condition);
        }

        return $draft;
    }

    public function targetId(string $field): ?string
    {
        return match ($field) {
            'cashflowCategory' => $this->cashflowCategory?->getId(),
            'projectDirection' => $this->projectDirection?->getId(),
            'responsibilityCenterId' => $this->responsibilityCenterId,
            'counterparty' => $this->counterparty?->getId(),
            default => null,
        };
    }

    public function hasCardSignals(): bool
    {
        return $this->conditions->exists(static fn ($key, CashTransactionAutoRuleCondition $condition): bool => $condition->isCardSignal());
    }

    public function getComparisonVersion(): CashTransactionAutoRuleComparisonVersion
    {
        return $this->comparisonVersion;
    }

    public function setComparisonVersion(CashTransactionAutoRuleComparisonVersion $version): self
    {
        $this->comparisonVersion = $version;

        return $this;
    }

    public function specificity(): int
    {
        $required = [];
        $alternatives = [];
        foreach ($this->conditions as $condition) {
            if (CashTransactionAutoRuleConditionGroup::REQUIRED === $condition->getGroup()) {
                $required[] = $condition;
            } elseif (CashTransactionAutoRuleConditionGroup::ALTERNATIVE === $condition->getGroup()) {
                $alternatives[] = $condition;
            }
        }

        $addsAlternative = [] !== $alternatives;
        if ($addsAlternative && [] !== $required) {
            // Обязательная строка гарантирует совпадение альтернатив, если повторяется в них.
            $requiredKeys = array_filter(array_map(static fn (CashTransactionAutoRuleCondition $condition): ?string => $condition->comparisonKey(), $required));
            $addsAlternative = !array_any(
                $alternatives,
                static fn (CashTransactionAutoRuleCondition $condition): bool => in_array($condition->comparisonKey(), $requiredKeys, true),
            );
        }

        return count($required) + (int) $addsAlternative + (int) (CashTransactionAutoRuleOperationType::ANY !== $this->operationType);
    }

    /** @return array{id: ?string, revision: int, name: string, operation_type: string, priority: int, specificity: int, action: string, comparison_version: int, targets: list<array{field: string, id: string, label: ?string}>, conditions: list<array{field: string, group: string, operator: string, value: ?string, value_to: ?string, ref_id: ?string}>} */
    public function explanation(): array
    {
        $conditions = [];
        foreach ($this->conditions as $condition) {
            $conditions[] = [
                'field' => $condition->getField()->value,
                'operator' => $condition->getOperator()->value,
                'group' => $condition->getGroup()->value,
                'value' => $condition->getCounterparty()?->getName() ?? $condition->getMoneyAccount()?->getName() ?? $condition->getValue(),
                'value_to' => $condition->getValueTo(),
                'ref_id' => $condition->getCounterparty()?->getId() ?? $condition->getMoneyAccount()?->getId(),
            ];
        }

        $targets = [];
        foreach ([
            'cashflowCategory' => $this->cashflowCategory?->getName(),
            'projectDirection' => $this->projectDirection?->getName(),
            'responsibilityCenterId' => null,
            'counterparty' => $this->counterparty?->getName(),
        ] as $field => $label) {
            $id = $this->targetId($field);
            if (null !== $id) {
                $targets[] = ['field' => $field, 'id' => $id, 'label' => $label];
            }
        }

        return [
            'id' => $this->getId(),
            'targets' => $targets,
            'action' => $this->action->value,
            'revision' => $this->getRevision(),
            'name' => $this->getName(),
            'operation_type' => $this->operationType->value,
            'priority' => $this->priority,
            'specificity' => $this->specificity(),
            'comparison_version' => $this->comparisonVersion->value,
            'conditions' => $conditions,
        ];
    }

    public function matchingDefinitionHash(): string
    {
        $keys = [];
        foreach ($this->conditions as $condition) {
            $key = $condition->comparisonKey();
            if (null === $key) {
                $keys = $this->conditionDefinitions();

                break;
            }
            $keys[] = $condition->getGroup()->value.':'.$key;
        }
        sort($keys, \SORT_STRING);

        return hash('sha256', json_encode([
            $this->comparisonVersion->value,
            $this->operationType->value,
            array_values(array_unique($keys)),
        ], \JSON_THROW_ON_ERROR));
    }

    public function definitionHash(): string
    {
        $definition = [
            $this->name, $this->priority, $this->action->value, $this->operationType->value,
            $this->cashflowCategory?->getId(), $this->projectDirection?->getId(),
            $this->responsibilityCenterId, $this->counterparty?->getId(), $this->conditionDefinitions(),
        ];
        if (CashTransactionAutoRuleComparisonVersion::LEGACY !== $this->comparisonVersion) {
            $definition[] = $this->comparisonVersion->value;
        }

        if (CashTransactionAutoRuleMode::AUTOMATIC !== $this->getMode()) {
            $definition[] = $this->getMode()->value;
        }

        return hash('sha256', json_encode($definition, \JSON_THROW_ON_ERROR));
    }

    public function approveDraft(self $draft, string $actorUserId): void
    {
        Assert::same($this->id, $draft->id);
        Assert::same($this->company->getId(), $draft->company->getId());
        if ($this->definitionHash() !== $draft->definitionHash()) {
            $this->name = $draft->name;
            $this->priority = $draft->priority;
            $this->action = $draft->action;
            $this->operationType = $draft->operationType;
            $this->comparisonVersion = $draft->comparisonVersion;
            $this->cashflowCategory = $draft->cashflowCategory;
            $this->projectDirection = $draft->projectDirection;
            $this->responsibilityCenterId = $draft->responsibilityCenterId;
            $this->counterparty = $draft->counterparty;
            if ($this->conditionDefinitions() !== $draft->conditionDefinitions()) {
                foreach ($this->conditions->toArray() as $condition) {
                    $this->removeCondition($condition);
                }
                foreach ($draft->conditions as $condition) {
                    $this->addCondition(clone $condition);
                }
            }
            $this->recordUpdate($actorUserId);
        }
        $this->setMode($draft->getMode(), $actorUserId);
    }

    /** @return list<string> */
    private function conditionDefinitions(): array
    {
        $conditions = [];
        foreach ($this->conditions as $condition) {
            $definition = [
                $condition->getField()->value, $condition->getOperator()->value,
                $condition->getCounterparty()?->getId(), $condition->getMoneyAccount()?->getId(),
                $condition->getValue(), $condition->getValueTo(),
            ];
            if (CashTransactionAutoRuleConditionGroup::REQUIRED !== $condition->getGroup()) {
                $definition[] = $condition->getGroup()->value;
            }
            $conditions[] = json_encode($definition, \JSON_THROW_ON_ERROR);
        }
        // Порядок условий внутри группы не влияет на её смысл.
        sort($conditions, \SORT_STRING);

        return $conditions;
    }

    /** @return list<CashTransactionAutoRuleCondition> */
    public function duplicateConditions(): array
    {
        $seen = [];
        $duplicates = [];
        foreach ($this->conditions as $condition) {
            $key = $condition->comparisonKey();
            if (null !== $key) {
                $key = $condition->getGroup()->value.':'.$key;
                if (isset($seen[$key])) {
                    $duplicates[] = $condition;
                }
                $seen[$key] = true;
            }
        }

        return $duplicates;
    }

    #[AssertConstraint\Callback]
    public function validateUniqueConditions(ExecutionContextInterface $context): void
    {
        if ([] !== $this->duplicateConditions()) {
            $context->buildViolation('Условие повторяется. Оставьте одну строку и проверьте результат.')
                ->atPath('conditions')
                ->addViolation();
        }
    }

    #[AssertConstraint\Callback]
    public function validateConditionGroups(ExecutionContextInterface $context): void
    {
        if (CashTransactionAutoRuleOperationType::ANY === $this->operationType && $this->hasCardSignals()) {
            $context->buildViolation('Для карточных признаков выберите направление операции.')
                ->atPath('operationType')
                ->addViolation();
        }

        $blocked = [];
        $required = [];
        $alternatives = [];
        foreach ($this->conditions as $condition) {
            $key = $condition->comparisonKey();
            if (null === $key) {
                continue;
            }

            switch ($condition->getGroup()) {
                case CashTransactionAutoRuleConditionGroup::REQUIRED:
                    $required[$key] = true;
                    $opposite = match ($condition->getOperator()) {
                        CashTransactionAutoRuleConditionOperator::CONTAINS => CashTransactionAutoRuleConditionOperator::NOT_CONTAINS,
                        CashTransactionAutoRuleConditionOperator::NOT_CONTAINS => CashTransactionAutoRuleConditionOperator::CONTAINS,
                        CashTransactionAutoRuleConditionOperator::ANY_PHRASE => CashTransactionAutoRuleConditionOperator::NONE_PHRASES,
                        CashTransactionAutoRuleConditionOperator::NONE_PHRASES => CashTransactionAutoRuleConditionOperator::ANY_PHRASE,
                        CashTransactionAutoRuleConditionOperator::EMPTY => CashTransactionAutoRuleConditionOperator::NOT_EMPTY,
                        CashTransactionAutoRuleConditionOperator::NOT_EMPTY => CashTransactionAutoRuleConditionOperator::EMPTY,
                        default => null,
                    };
                    if (null !== $opposite) {
                        $oppositeKey = $condition->comparisonKey($opposite);
                        if (null !== $oppositeKey) {
                            $blocked[$oppositeKey] = true;
                        }
                    }
                    break;
                case CashTransactionAutoRuleConditionGroup::ALTERNATIVE:
                    $alternatives[$key] = true;
                    break;
                case CashTransactionAutoRuleConditionGroup::EXCLUSION:
                    $blocked[$key] = true;
                    break;
            }
        }

        if ([] !== array_intersect_key($required, $blocked)
            || ([] !== $alternatives && [] === array_diff_key($alternatives, $blocked))) {
            $context->buildViolation('Условия противоречат друг другу. Правило не сможет сработать.')
                ->atPath('conditions')
                ->addViolation();
        }
    }

    #[AssertConstraint\Callback]
    public function validateCompanyScope(ExecutionContextInterface $context): void
    {
        $associations = [
            'cashflowCategory' => $this->cashflowCategory,
            'projectDirection' => $this->projectDirection,
            'counterparty' => $this->counterparty,
        ];

        foreach ($associations as $path => $association) {
            if (null !== $association && $association->getCompany()->getId() !== $this->company->getId()) {
                $context->buildViolation('Выбранное значение должно принадлежать компании автоправила.')
                    ->atPath($path)
                    ->addViolation();
            }
        }
    }

    private function assertActorUserId(?string $actorUserId): void
    {
        if (null !== $actorUserId) {
            Assert::uuid($actorUserId);
        }
    }
}
