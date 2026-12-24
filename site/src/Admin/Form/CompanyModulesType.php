<?php

declare(strict_types=1);

namespace App\Admin\Form;

use App\Company\Enum\CompanyModule;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\OptionsResolver\OptionsResolver;

/** @extends AbstractType<list<string>> */
final class CompanyModulesType extends AbstractType
{
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'choices' => CompanyModule::choices(),
            'expanded' => true,
            'multiple' => true,
            'required' => false,
            'label' => 'Подключённые модули',
        ]);
    }

    public function getParent(): string
    {
        return ChoiceType::class;
    }
}
