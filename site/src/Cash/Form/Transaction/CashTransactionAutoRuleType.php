<?php

declare(strict_types=1);

namespace App\Cash\Form\Transaction;

use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleComparisonVersion;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleMode;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Company\Entity\ProjectDirection;
use App\Company\Form\Type\CounterpartyPickerType;
use App\Shared\Form\Type\ProjectDirectionPickerType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotNull;

class CashTransactionAutoRuleType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $rule = $builder->getData();
        $version = $rule instanceof CashTransactionAutoRule ? $rule->getComparisonVersion() : CashTransactionAutoRuleComparisonVersion::LEGACY;
        $mode = $rule instanceof CashTransactionAutoRule ? $rule->getMode() : CashTransactionAutoRuleMode::AUTOMATIC;
        $action = $rule instanceof CashTransactionAutoRule ? $rule->getAction() : CashTransactionAutoRuleAction::FILL;
        $builder
            ->add('mode', EnumType::class, [
                'class' => CashTransactionAutoRuleMode::class,
                'label' => 'Режим правила',
                'empty_data' => $mode->value,
                'choice_label' => static fn (CashTransactionAutoRuleMode $choice): string => $choice->label(),
                'help' => 'Для широких условий начните с предложений. В этом режиме финансист подтверждает только статью ДДС.',
            ])
            ->add('comparisonVersion', EnumType::class, [
                'class' => CashTransactionAutoRuleComparisonVersion::class,
                'label' => 'Сравнение текста',
                'empty_data' => (string) $version->value,
                'choice_label' => static fn (CashTransactionAutoRuleComparisonVersion $version): string => match ($version) {
                    CashTransactionAutoRuleComparisonVersion::LEGACY => 'Прежнее (версия 1)',
                    CashTransactionAutoRuleComparisonVersion::NORMALIZED => 'С нормализацией (версия 2)',
                },
                'attr' => [
                    'data-auto-rule-conditions-target' => 'version',
                    'data-action' => 'change->auto-rule-conditions#refresh',
                ],
            ])
            ->add('name', TextType::class, [
                'label' => 'Название автоправила',
                // Без явного empty_data пустое поле приходит как null, а setName()
                // принимает только string: пользователь получал 500 вместо NotBlank.
                'empty_data' => '',
            ])
            ->add('priority', IntegerType::class, [
                'label' => 'Приоритет',
                'help' => 'Чем больше число, тем выше приоритет.',
            ])
            ->add('action', EnumType::class, [
                'class' => CashTransactionAutoRuleAction::class,
                'choices' => CashTransactionAutoRuleAction::UPDATE === $action ? CashTransactionAutoRuleAction::cases() : [CashTransactionAutoRuleAction::FILL],
                'empty_data' => $action->value,
                'label' => 'Действие с операцией ДДС',
                'choice_label' => static function (CashTransactionAutoRuleAction $choice) {
                    return match ($choice) {
                        CashTransactionAutoRuleAction::FILL => 'Безопасно заполнить пустые поля',
                        CashTransactionAutoRuleAction::UPDATE => 'Безопасно заполнить пустые поля (legacy UPDATE)',
                    };
                },
            ])
            ->add('operationType', EnumType::class, [
                'class' => CashTransactionAutoRuleOperationType::class,
                'label' => 'Тип операции',
                'choices' => [
                    CashTransactionAutoRuleOperationType::OUTFLOW,
                    CashTransactionAutoRuleOperationType::INFLOW,
                    CashTransactionAutoRuleOperationType::ANY,
                ],
                'choice_label' => static fn (CashTransactionAutoRuleOperationType $choice): string => $choice->label(),
            ])
            // Пустой вариант — чтобы новое правило не получало первую статью молча. Пусто —
            // ошибка формы (NotNull), а не 500: setCashflowCategory() не принимает null.
            ->add('cashflowCategory', CashflowCategoryTreeType::class, [
                'choices' => $options['categories'],
                'required' => true,
                'placeholder' => 'Выберите статью',
                'constraints' => [new NotNull(message: 'Выберите статью ДДС.')],
                'setter' => static function (CashTransactionAutoRule $rule, ?CashflowCategory $category): void {
                    if (null !== $category) {
                        $rule->setCashflowCategory($category);
                    }
                },
                'direction_field' => 'operationType',
                'label' => 'Статья ДДС',
                'picker' => ['empty_note' => ''],
            ])
            ->add('projectDirection', ProjectDirectionPickerType::class, [
                'choices' => $options['projectDirections'],
                'choice_label' => static function (ProjectDirection $item) {
                    return str_repeat('—', $item->getLevel() - 1).' '.$item->getName();
                },
                'choice_attr' => static fn (ProjectDirection $item) => !$item->getChildren()->isEmpty() ? ['disabled' => 'disabled'] : [],
                'placeholder' => 'Не выбрано',
                'required' => false,
                'label' => 'Направление / проект',
            ])
            ->add('responsibilityCenterId', ChoiceType::class, [
                'choices' => $options['responsibilityCenterChoices'],
                'placeholder' => 'Не выбран',
                'required' => false,
                'label' => 'ЦФО',
                'help' => 'Для выбранного проекта укажите совместимый ЦФО.',
            ])
            ->add('counterparty', CounterpartyPickerType::class, [
                'company_id' => $options['company_id'],
                'keep_id' => $builder->getData()?->getCounterparty()?->getId(),
                'value_type' => 'entity',
                'placeholder' => 'Не выбран',
                'search_url' => '/api/counterparties/search',
            ])
            ->add('conditions', CollectionType::class, [
                'entry_type' => CashTransactionAutoRuleConditionType::class,
                'entry_options' => [
                    'company_id' => $options['company_id'],
                    'moneyAccounts' => $options['moneyAccounts'],
                ],
                'allow_add' => true,
                'allow_delete' => true,
                'by_reference' => false,
                'label' => 'Правила',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired('company_id');
        $resolver->setAllowedTypes('company_id', 'string');
        $resolver->setDefaults([
            'data_class' => CashTransactionAutoRule::class,
            'categories' => [],
            'moneyAccounts' => [],
            'projectDirections' => [],
            'responsibilityCenterChoices' => [],
        ]);
    }
}
