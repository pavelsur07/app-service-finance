<?php

declare(strict_types=1);

namespace App\Finance\Form;

use App\Finance\Entity\PLCategory;
use App\Finance\Enum\PLCategoryType as PLCategoryTypeEnum;
use App\Finance\Enum\PLExpenseType;
use App\Finance\Enum\PLFlow;
use App\Finance\Enum\PLValueFormat;
use App\Finance\Formula\Tokenizer;
use App\Finance\Report\PlFormulaVariables;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\Regex;

class PLCategoryFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label' => 'Наименование',
            ])
            ->add('sortOrder', IntegerType::class, [
                'label' => 'Сортировка',
                'help' => 'Меньше — выше в списке',
            ])
            ->add('parent', EntityType::class, [
                'class' => PLCategory::class,
                'choices' => $options['parents'],
                'choice_label' => static function (PLCategory $item) {
                    return str_repeat('—', $item->getLevel() - 1).' '.$item->getName();
                },
                'required' => false,
                'label' => 'Родитель',
            ])
            ->add('code', TextType::class, [
                'label' => 'Код (уникален в компании)',
                'required' => false,
                'help' => 'Латинские буквы, цифры и _. Уникален в компании, используется в формулах.',
                'attr' => ['placeholder' => 'REV_WB, COGS, EBITDA ...'],
                'constraints' => [new Regex(
                    pattern: '/^\s*('.implode('|', PlFormulaVariables::NAMES).')\s*$/i',
                    message: 'Код зарезервирован под переменную формул.',
                    match: false,
                ), new Regex(
                    pattern: '/^\s*'.Tokenizer::IDENT_PATTERN.'\s*$/',
                    message: 'Код может содержать только латинские буквы, цифры и _ и не может начинаться с цифры.',
                ), new Length(max: 64, maxMessage: 'Код не может быть длиннее {{ limit }} символов.')],
            ])
            ->add('type', ChoiceType::class, [
                'label' => 'Тип строки',
                'choice_value' => static fn (?PLCategoryTypeEnum $type): ?string => $type?->value,
                'choice_attr' => static fn (PLCategoryTypeEnum $type): array => ['data-kind' => $type->value],
                'choices' => [
                    'Лист (из фактов)' => PLCategoryTypeEnum::LEAF_INPUT,
                    'Итог (subtotal)' => PLCategoryTypeEnum::SUBTOTAL,
                    'Показатель (KPI)' => PLCategoryTypeEnum::KPI,
                ],
            ])
            ->add('flow', ChoiceType::class, [
                'choice_value' => static fn (?PLFlow $value): ?string => $value?->value,
                'choice_attr' => static fn (PLFlow $value): array => ['data-kind' => $value->value],
                'label' => 'Движение',
                'choices' => [
                    'Доход' => PLFlow::INCOME,
                    'Расход' => PLFlow::EXPENSE,
                    'Нейтральная / составная' => PLFlow::NONE,
                ],
            ])
            ->add('expenseType', ChoiceType::class, [
                'choice_value' => static fn (?PLExpenseType $value): ?string => $value?->value,
                'choice_attr' => static fn (PLExpenseType $value): array => ['data-kind' => $value->value],
                'label' => 'Тип расхода',
                'choices' => $options['expanded_choices'] ? [
                    'Переменные' => PLExpenseType::VARIABLE,
                    'Операционные' => PLExpenseType::OPEX,
                    'Прочие' => PLExpenseType::OTHER,
                ] : [
                    'VARIABLE' => PLExpenseType::VARIABLE,
                    'OPEX' => PLExpenseType::OPEX,
                    'OTHER' => PLExpenseType::OTHER,
                ],
                'help' => 'variable — переменные, opex — операционные, other — прочее',
            ])
            ->add('format', ChoiceType::class, [
                'choice_value' => static fn (?PLValueFormat $value): ?string => $value?->value,
                'choice_attr' => static fn (PLValueFormat $value): array => ['data-kind' => $value->value],
                'label' => 'Формат',
                'choices' => [
                    'Деньги' => PLValueFormat::MONEY,
                    '%' => PLValueFormat::PERCENT,
                    'Коэф.' => PLValueFormat::RATIO,
                    'Кол-во' => PLValueFormat::QTY,
                ],
            ])
            ->add('weightInParent', NumberType::class, [
                'label' => 'Вес в родителе',
                'html5' => true,
                'scale' => 4,
                'required' => false,
                'help' => 'Множитель для расчётов в родителе',
            ])
            ->add('isVisible', CheckboxType::class, [
                'label' => 'Показывать',
                'required' => false,
            ])
            ->add('formula', TextareaType::class, [
                'label' => 'Формула (для KPI/особых итогов)',
                'required' => false,
                'help' => 'Пример: REV_TOTAL - VAR_COSTS_TOTAL. Ставки из налогового профиля, %: VAT_RATE — НДС, TAX_RATE — налог УСН/АУСН (REV_TOTAL * TAX_RATE / 100). FX_DIFFERENCE — курсовая разница периода из отчёта ДДС, ₽.',
                'attr' => ['rows' => 5, 'placeholder' => 'Напр.: REV_TOTAL - VAR_COSTS_TOTAL', 'class' => 'font-monospace'],
            ])
            ->add('calcOrder', IntegerType::class, [
                'label' => 'Порядок расчёта',
                'required' => false,
                'help' => 'Порядок вычисления, если есть формулы/итоги',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => PLCategory::class,
            'parents' => [],
            'expanded_choices' => false,
        ]);
        $resolver->setAllowedTypes('expanded_choices', 'bool');
    }
}
