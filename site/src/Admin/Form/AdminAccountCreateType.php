<?php

declare(strict_types=1);

namespace App\Admin\Form;

use App\Company\Entity\User;
use App\Company\Enum\BusinessProfile;
use App\Company\Enum\CompanyModule;
use App\Company\Form\BusinessProfileType;
use App\Company\Form\RegistrationFormType;
use App\Company\Form\UserEmailType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class AdminAccountCreateType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('email', UserEmailType::class)
            ->add('companyName', TextType::class, [
                'label' => 'Имя компании',
                'mapped' => false,
                'required' => true,
                'attr' => [
                    'placeholder' => 'ООО Ромашка',
                ],
                'constraints' => RegistrationFormType::companyNameConstraints(),
            ])
            ->add('businessProfile', BusinessProfileType::class, [
                'mapped' => false,
                'data' => BusinessProfile::DEFAULT,
            ])
            ->add('modules', CompanyModulesType::class, [
                'mapped' => false,
                'data' => array_values(CompanyModule::choices()),
            ])
            ->add('modulesPresented', HiddenType::class, ['mapped' => false, 'data' => '1'])
            ->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event): void {
                $data = $event->getData();
                if (\is_array($data) && !isset($data['modulesPresented']) && !isset($data['modules'])) {
                    $event->setData($data + ['modules' => array_values(CompanyModule::choices())]);
                }
            })
            ->add('plainPassword', PasswordType::class, [
                'mapped' => false,
                'attr' => ['autocomplete' => 'new-password'],
                'constraints' => RegistrationFormType::plainPasswordConstraints(),
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => User::class,
        ]);
    }
}
