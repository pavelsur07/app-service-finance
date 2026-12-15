<?php

declare(strict_types=1);

namespace App\Cash\Form\Transaction;

use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Transaction\CashTransactionAutoRuleCondition;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionGroup;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator;
use App\Company\Form\Type\CounterpartyPickerType;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class CashTransactionAutoRuleConditionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('group', EnumType::class, [
                'class' => CashTransactionAutoRuleConditionGroup::class,
                'label' => 'Группа',
                'empty_data' => CashTransactionAutoRuleConditionGroup::REQUIRED->value,
                'choice_label' => static fn (CashTransactionAutoRuleConditionGroup $group): string => $group->label(),
                'row_attr' => ['class' => 'condition-group-row'],
            ])
            ->add('field', EnumType::class, [
                'class' => CashTransactionAutoRuleConditionField::class,
                'choice_attr' => static fn (CashTransactionAutoRuleConditionField $field): array => [
                    'data-legacy-operators' => implode(',', array_map(static fn (CashTransactionAutoRuleConditionOperator $operator): string => $operator->value, $field->operators(false))),
                    'data-normalized-operators' => implode(',', array_map(static fn (CashTransactionAutoRuleConditionOperator $operator): string => $operator->value, $field->operators(true))),
                ],
                'label' => 'Поле операции',
                'row_attr' => ['class' => 'condition-field-row'],
                'choice_label' => static function (CashTransactionAutoRuleConditionField $choice) {
                    return match ($choice) {
                        CashTransactionAutoRuleConditionField::COUNTERPARTY => 'Контрагент (точное совпадение)',
                        CashTransactionAutoRuleConditionField::COUNTERPARTY_NAME => 'Название контрагента',
                        CashTransactionAutoRuleConditionField::INN => 'ИНН контрагента (точно)',
                        CashTransactionAutoRuleConditionField::DATE => 'Дата операции',
                        CashTransactionAutoRuleConditionField::AMOUNT => 'Сумма',
                        CashTransactionAutoRuleConditionField::DESCRIPTION => 'Назначение платежа',
                        CashTransactionAutoRuleConditionField::CURRENCY => 'Валюта (точное совпадение)',
                        CashTransactionAutoRuleConditionField::IMPORT_SOURCE => 'Источник импорта (точное совпадение)',
                        CashTransactionAutoRuleConditionField::IS_TRANSFER => 'Внутренний перевод',
                        CashTransactionAutoRuleConditionField::DOCUMENT_TYPE => 'Тип документа (точное совпадение)',
                        CashTransactionAutoRuleConditionField::MONEY_ACCOUNT => 'Денежный счёт (точное совпадение)',
                        default => $choice->label(),
                    };
                },
            ])
            ->add('operator', EnumType::class, [
                'class' => CashTransactionAutoRuleConditionOperator::class,
                'choice_attr' => static fn (CashTransactionAutoRuleConditionOperator $operator): array => [
                    'data-valueless' => $operator->isValueless() ? '1' : '0',
                    'data-phrase-list' => in_array($operator, [CashTransactionAutoRuleConditionOperator::ANY_PHRASE, CashTransactionAutoRuleConditionOperator::NONE_PHRASES], true) ? '1' : '0',
                ],
                'label' => 'Оператор',
                'row_attr' => ['class' => 'condition-operator-row'],
                'choice_label' => static function (CashTransactionAutoRuleConditionOperator $choice) {
                    return match ($choice) {
                        CashTransactionAutoRuleConditionOperator::EQUAL => 'Точно равно',
                        CashTransactionAutoRuleConditionOperator::GREATER_THAN => 'Больше',
                        CashTransactionAutoRuleConditionOperator::LESS_THAN => 'Меньше',
                        CashTransactionAutoRuleConditionOperator::BETWEEN => 'Между',
                        CashTransactionAutoRuleConditionOperator::NOT_CONTAINS => 'Не содержит',
                        CashTransactionAutoRuleConditionOperator::CONTAINS => 'Содержит',
                        default => mb_ucfirst($choice->label()),
                    };
                },
            ])
            ->add('counterparty', CounterpartyPickerType::class, [
                'company_id' => $options['company_id'],
                'keep_id' => $builder->getData()?->getCounterparty()?->getId(),
                'value_type' => 'entity',
                'search_url' => '/api/counterparties/search',
                'row_attr' => ['class' => 'condition-counterparty-row flex-fill'],
            ])
            ->add('moneyAccount', EntityType::class, [
                'class' => MoneyAccount::class,
                'choices' => $options['moneyAccounts'],
                'choice_label' => static fn (MoneyAccount $account): string => sprintf(
                    '%s (%s)',
                    $account->getName(),
                    $account->getCurrency(),
                ),
                'required' => false,
                'label' => 'Денежный счёт',
                'row_attr' => ['class' => 'condition-money-account-row flex-fill'],
            ])
            ->add('value', TextType::class, [
                'required' => false,
                'label' => 'Значение',
                'attr' => ['maxlength' => 255],
                'row_attr' => ['class' => 'condition-value-row flex-fill'],
            ])
            ->add('valueTo', TextType::class, [
                'required' => false,
                'label' => 'Значение до',
                'row_attr' => ['class' => 'condition-value-to-row flex-fill'],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired('company_id');
        $resolver->setAllowedTypes('company_id', 'string');
        $resolver->setDefaults([
            'data_class' => CashTransactionAutoRuleCondition::class,
            'moneyAccounts' => [],
        ]);
    }
}
