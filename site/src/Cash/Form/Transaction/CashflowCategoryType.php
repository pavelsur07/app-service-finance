<?php

declare(strict_types=1);

namespace App\Cash\Form\Transaction;

use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Enum\Transaction\CashflowCategoryStatus;
use App\Cash\Enum\Transaction\CashflowFlowKind;
use App\Finance\Entity\PLCategory;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;

/** Разбор и проверка запроса JSON API (Http\CashflowCategoryForm); на странице не рендерится. */
class CashflowCategoryType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        if (!$options['protected_system_fields']) {
            $builder
                ->add('name', TextType::class, [
                    'constraints' => [new NotBlank(message: 'Введите наименование.')],
                    // Пустое значение отклоняет проверка выше: в сущность null не записать.
                    'setter' => static fn (CashflowCategory $category, ?string $name) => null === $name ? $category : $category->setName($name),
                ])
                ->add('code', TextType::class, [
                    'required' => false,
                ]);

            $builder->get('code')->addModelTransformer(new CashflowCategoryCodeTransformer());
        }

        $builder
            ->add('description', TextareaType::class, [
                'required' => false,
            ])
            ->add('status', EnumType::class, [
                'class' => CashflowCategoryStatus::class,
            ]);

        if ($options['allow_flow_kind_edit']) {
            $builder->add('flowKind', ChoiceType::class, [
                'choices' => [
                    CashflowFlowKind::OPERATING->label() => CashflowFlowKind::OPERATING,
                    CashflowFlowKind::INVESTING->label() => CashflowFlowKind::INVESTING,
                    CashflowFlowKind::FINANCING->label() => CashflowFlowKind::FINANCING,
                ],
                'choice_value' => static fn (?CashflowFlowKind $flowKind) => $flowKind?->value,
            ]);
            $builder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event): void {
                $data = $event->getData();
                $category = $event->getForm()->getData();
                if (!\is_array($data) || !$category instanceof CashflowCategory || '' !== ($data['flowKind'] ?? '')) {
                    return;
                }

                $data['flowKind'] = $category->getFlowKind()->value;
                $event->setData($data);
            });
        }

        if (!$options['protected_system_fields']) {
            $builder->add('sort', IntegerType::class, [
                'constraints' => [new NotNull(message: 'Введите число.')],
                'setter' => static fn (CashflowCategory $category, ?int $sort) => null === $sort ? $category : $category->setSort($sort),
            ]);
        }

        // Статью базового дерева (с кодом консолидации) не переносят: сущность это запрещает.
        if (!$options['protected_system_fields'] && !$options['lock_parent']) {
            $builder
                ->add('parent', CashflowCategoryTreeType::class, [
                    'choices' => $options['parents'],
                ]);
        }

        $builder
            ->add('allowPlDocument', CheckboxType::class, [
                'required' => false,
            ])
            // ChoiceType, не EntityType: список статей ОПиУ приходит из PLCategoryFacade,
            // форма в БД Finance не ходит; значения — id, как у EntityType.
            ->add('plCategory', ChoiceType::class, [
                'choices' => $options['plCategories'],
                'choice_value' => static fn (?PLCategory $item): ?string => $item?->getId(),
                'required' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => CashflowCategory::class,
            'parents' => [],
            'plCategories' => [],
            'allow_flow_kind_edit' => false,
            'protected_system_fields' => false,
            'lock_parent' => false,
        ]);
    }
}
