<?php

declare(strict_types=1);

namespace App\Deals\Form;

use App\Company\Entity\Company;
use App\Deals\DTO\DealItemFormData;
use App\Deals\Enum\DealItemKind;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class DealItemType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('requestId', HiddenType::class)
            ->add('name', TextType::class, [
                'label' => 'Наименование',
                'required' => true,
            ])
            ->add('kind', ChoiceType::class, [
                'invalid_message' => 'Выберите значение из списка.',
                'label' => 'Тип',
                'choices' => DealItemKind::cases(),
                'choice_label' => static fn (DealItemKind $kind): string => $kind->label(),
                'choice_value' => static fn (?DealItemKind $kind) => $kind?->value,
                'required' => true,
            ])
            ->add('unit', TextType::class, [
                'label' => 'Ед. изм.',
                'required' => false,
            ])
            ->add('qty', NumberType::class, [
                'invalid_message' => 'Введите число.',
                'label' => 'Количество',
                'scale' => 2,
                'input' => 'string',
                'required' => true,
            ])
            ->add('price', NumberType::class, [
                'invalid_message' => 'Введите число.',
                'label' => 'Цена',
                'scale' => 2,
                'input' => 'string',
                'required' => true,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => DealItemFormData::class,
            'csrf_message' => 'Страница устарела. Обновите её и попробуйте ещё раз.',
            'company' => null,
        ]);
        $resolver->setAllowedTypes('company', [Company::class, 'null']);
    }
}
