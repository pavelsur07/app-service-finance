<?php

declare(strict_types=1);

namespace App\Cash\Form\Transfer;

use App\Cash\Application\DTO\CashTransferFormData;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Enum\Accounts\MoneyAccountType;
use App\Cash\Enum\FiatCurrency;
use App\Cash\Repository\Accounts\MoneyAccountRepository;
use App\Company\Entity\Company;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/** Проверка полей перевода для JSON API; форма не рендерится. */
final class CashTransferType extends AbstractType
{
    public function __construct(private readonly MoneyAccountRepository $accountRepository)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var Company $company */
        $company = $options['company'];
        $accounts = array_values(array_filter(
            $this->accountRepository->findByFilters(
                $company,
                null,
                FiatCurrency::values(),
                true,
                null,
                ['name' => \SortDirection::Ascending],
            ),
            static fn (MoneyAccount $account): bool => MoneyAccountType::CRYPTO_WALLET !== $account->getType(),
        ));
        $accountOptions = [
            'choices' => $accounts,
            'choice_value' => 'id',
            'invalid_message' => 'Счёт недоступен для перевода: выберите другой.',
        ];

        $builder
            ->add('occurredAt', DateType::class, [
                'widget' => 'single_text',
                'invalid_message' => 'Укажите дату.',
            ])
            ->add('sourceAccount', ChoiceType::class, $accountOptions)
            ->add('sourceAmount', TextType::class)
            ->add('targetAccount', ChoiceType::class, $accountOptions)
            ->add('targetAmount', TextType::class)
            ->add('description', TextareaType::class, ['required' => false]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => CashTransferFormData::class]);
        $resolver->setRequired('company');
        $resolver->setAllowedTypes('company', Company::class);
    }
}
