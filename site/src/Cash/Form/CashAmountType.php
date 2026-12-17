<?php

declare(strict_types=1);

namespace App\Cash\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Сохраняет точность ввода до валидации суммы.
 *
 * @extends AbstractType<string>
 */
final class CashAmountType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->addModelTransformer(new CallbackTransformer(
            static fn (?string $amount): ?string => $amount,
            static fn (?string $amount): string => str_replace(["\u{00a0}", "\u{202f}", ' ', ','], ['', '', '', '.'], trim($amount ?? '')),
        ));
    }

    public function getParent(): string
    {
        return TextType::class;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['attr' => ['inputmode' => 'decimal']]);
    }
}
