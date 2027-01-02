<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use App\Cash\Application\DTO\CashTransactionDTO;
use App\Cash\Application\Service\Category\CashflowCategoryTreeBuilder;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Company\Entity\ProjectDirection;
use OpenApi\Attributes as OA;
use Symfony\Component\Form\FormInterface;

/** Варианты выбора формы операции — те же, что принимает CashTransactionType. Контрагентов ищет /api/counterparties/search. */
#[OA\Schema(
    schema: 'CashTransactionFormResponse',
    required: ['default_date', 'accounts', 'categories', 'projects', 'responsibility_centers'],
    properties: [
        new OA\Property(property: 'default_date', type: 'string', format: 'date'),
        new OA\Property(property: 'accounts', type: 'array', items: new OA\Items(required: ['id', 'name', 'currency', 'is_default'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'is_default', type: 'boolean'),
            new OA\Property(property: 'currency', type: 'string', example: 'RUB'),
        ], type: 'object')),
        new OA\Property(property: 'categories', description: 'Статьи в порядке дерева', type: 'array', items: new OA\Items(required: ['id', 'name', 'level', 'parent_id', 'flow', 'disabled'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'level', type: 'integer'),
            new OA\Property(property: 'parent_id', type: 'string', format: 'uuid', nullable: true),
            new OA\Property(property: 'flow', type: 'string', enum: ['in', 'out', 'both']),
            new OA\Property(property: 'disabled', description: 'Группа', type: 'boolean'),
        ], type: 'object')),
        new OA\Property(property: 'projects', description: 'Проекты в порядке дерева', type: 'array', items: new OA\Items(required: ['id', 'name', 'level', 'parent_id', 'disabled'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'level', type: 'integer'),
            new OA\Property(property: 'parent_id', type: 'string', format: 'uuid', nullable: true),
            new OA\Property(property: 'disabled', description: 'Узел с дочерними', type: 'boolean'),
        ], type: 'object')),
        new OA\Property(property: 'responsibility_centers', description: 'Действующие ЦФО; архивный ЦФО операции — в её карточке', type: 'array', items: new OA\Items(required: ['id', 'label'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'label', type: 'string'),
        ], type: 'object')),
    ],
)]
final readonly class CashTransactionFormResponse
{
    /**
     * @param list<MoneyAccount> $accounts
     * @param list<CashflowCategory> $categories
     * @param array<string, bool> $selectable
     * @param list<ProjectDirection> $projects
     * @param array<string, string> $centers подпись => id
     */
    private function __construct(private string $defaultDate, private array $accounts, private array $categories, private array $projects, private array $selectable, private array $centers)
    {
    }

    /**
     * @param FormInterface<CashTransactionDTO> $form
     * @param array<string, bool> $selectable
     */
    public static function fromForm(FormInterface $form, \DateTimeImmutable $defaultDate, array $selectable): self
    {
        $choices = static fn (string $field): array => $form->get($field)->getConfig()->getOption('choices');

        return new self(
            $defaultDate->format('Y-m-d'),
            array_values($choices('moneyAccount')),
            array_values($choices('cashflowCategory')),
            array_values($choices('projectDirection')),
            $selectable,
            $choices('responsibilityCenterId'),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $selectable = $this->selectable;

        return [
            'default_date' => $this->defaultDate,
            'accounts' => array_map(static fn (MoneyAccount $account): array => ['id' => (string) $account->getId(), 'name' => $account->getName(), 'currency' => $account->getCurrency(), 'is_default' => $account->isDefault()], $this->accounts),
            'categories' => array_map(static fn (CashflowCategory $category): array => [
                'id' => (string) $category->getId(),
                'name' => $category->getName(),
                'level' => $category->getLevel(),
                'parent_id' => $category->getParent()?->getId(),
                'flow' => CashflowCategoryTreeBuilder::flow($category),
                'disabled' => !$category->getChildren()->isEmpty(),
            ], $this->categories),
            'projects' => array_map(static fn (ProjectDirection $project): array => [
                'id' => (string) $project->getId(),
                'name' => $project->getName(),
                'level' => $project->getLevel(),
                'parent_id' => $project->getParent()?->getId(),
                'disabled' => !($selectable[(string) $project->getId()] ?? false),
            ], $this->projects),
            'responsibility_centers' => array_map(static fn (string $label, string $id): array => ['id' => $id, 'label' => $label], array_keys($this->centers), array_values($this->centers)),
        ];
    }
}
