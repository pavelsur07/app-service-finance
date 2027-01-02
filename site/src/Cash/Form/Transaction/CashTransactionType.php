<?php

declare(strict_types=1);

namespace App\Cash\Form\Transaction;

use App\Cash\Application\DTO\CashTransactionDTO;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Enum\FiatCurrency;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Form\CashAmountType;
use App\Cash\Repository\Accounts\MoneyAccountRepository;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Company\Application\DTO\FinancialResponsibilityCenterDTO;
use App\Company\Entity\Company;
use App\Company\Entity\ProjectDirection;
use App\Company\Facade\CompanyFacade;
use App\Company\Facade\FinancialResponsibilityCenterFacade;
use App\Company\Form\Type\CounterpartyPickerType;
use App\Shared\Form\Type\ProjectDirectionPickerType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;

class CashTransactionType extends AbstractType
{
    public function __construct(
        private MoneyAccountRepository $accountRepo,
        private CashflowCategoryRepository $categoryRepo,
        private CompanyFacade $companyFacade,
        private FinancialResponsibilityCenterFacade $responsibilityCenterFacade,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var Company $company */
        $company = $options['company'];
        $data = $builder->getData();
        $currentResponsibilityCenterId = $data instanceof CashTransactionDTO
            ? $data->responsibilityCenterId
            : null;
        $currentCounterpartyId = $data instanceof CashTransactionDTO
            ? $data->counterpartyId
            : null;

        $builder
            ->add('occurredAt', DateType::class, ['widget' => 'single_text'])
            ->add('moneyAccount', ChoiceType::class, [
                'choices' => array_values(array_filter($this->accountRepo->findBy(['company' => $company]), static fn (MoneyAccount $account): bool => $account->isActive() || ($data instanceof CashTransactionDTO && $account->getId() === ($data->moneyAccountId ?? null)))),
                'choice_label' => static fn (MoneyAccount $a) => $a->getName(),
                'choice_value' => 'id',
                'choice_attr' => static fn (MoneyAccount $a) => ['data-currency' => $a->getCurrency()],
                'mapped' => false,
            ])
            ->add('direction', ChoiceType::class, [
                'choices' => ['Приток' => CashDirection::INFLOW, 'Отток' => CashDirection::OUTFLOW],
            ])
            ->add('amount', CashAmountType::class)
            ->add('currency', ChoiceType::class, [
                'choices' => FiatCurrency::choices(),
                'disabled' => true,
                'mapped' => false,
            ])
            ->add('cashflowCategory', CashflowCategoryTreeType::class, [
                'choices' => $this->categoryRepo->findTreeByCompany($company),
                'direction_field' => 'direction',
                'mapped' => false,
            ])
            ->add('projectDirection', ProjectDirectionPickerType::class, [
                'required' => false,
                'choices' => $this->companyFacade->listProjectDirectionEntities((string) $company->getId(), treeOrder: true),
                'choice_label' => static fn (ProjectDirection $projectDirection) => str_repeat("\u{a0}", $projectDirection->getLevel() - 1).$projectDirection->getName(),
                'choice_attr' => static fn (ProjectDirection $projectDirection) => !$projectDirection->getChildren()->isEmpty() ? ['disabled' => 'disabled'] : [],
                'mapped' => false,
            ])
            ->add('responsibilityCenterId', ChoiceType::class, [
                'required' => false,
                'choices' => $this->getResponsibilityCenterChoices($company, $currentResponsibilityCenterId),
                'placeholder' => 'Не выбран',
                'label' => 'ЦФО',
            ])
            ->add('counterpartyId', CounterpartyPickerType::class, [
                'company_id' => (string) $company->getId(),
                'keep_id' => $currentCounterpartyId,
                'search_url' => $options['local_choices'] ? null : '/api/counterparties/search',
                // Окно как у пилюли «Контрагент» (docs/design-system/components/entity-picker.md).
                'browse' => !$options['local_choices'],
            ])
            ->add('description', TextareaType::class, ['required' => false]);

        if ($options['idempotency_key']) {
            $builder->add('idempotencyKey', HiddenType::class);
        }

        $builder->addEventListener(FormEvents::SUBMIT, static function (FormEvent $event) use ($company) {
            /** @var CashTransactionDTO $data */
            $data = $event->getData();
            $form = $event->getForm();
            $account = $form->get('moneyAccount')->getData();
            if (!$account instanceof MoneyAccount || null === $account->getId()) {
                $form->addError(new \Symfony\Component\Form\FormError('Выберите счёт компании.'));

                return;
            }

            $data->companyId = $company->getId();
            $data->moneyAccountId = $account->getId();
            $data->currency = $account->getCurrency();

            $cat = $form->get('cashflowCategory')->getData();
            $projectDirection = $form->get('projectDirection')->getData();
            $data->cashflowCategoryId = $cat?->getId();
            $data->projectDirectionId = $projectDirection?->getId();
        }, 1);
    }

    /**
     * @return array<string, string>
     */
    private function getResponsibilityCenterChoices(?Company $company, ?string $currentId): array
    {
        if (null === $company) {
            return [];
        }

        $choices = array_reduce(
            $this->responsibilityCenterFacade->getActiveChoices((string) $company->getId()),
            static function (array $choices, FinancialResponsibilityCenterDTO $center): array {
                $choices[sprintf('%s [%s]', $center->name, $center->code)] = $center->id;

                return $choices;
            },
            [],
        );

        if (null !== $currentId && !\in_array($currentId, $choices, true)) {
            $current = $this->responsibilityCenterFacade->findByIdAndCompany($currentId, (string) $company->getId());
            if (null !== $current) {
                $choices[sprintf('%s [%s]', $current->name, $current->code)] = $current->id;
            }
        }

        return $choices;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => CashTransactionDTO::class,
            // Только форма создания: ключ повтора = ID будущей транзакции.
            'idempotency_key' => false,
            'local_choices' => false,
        ]);
        $resolver->setAllowedTypes('idempotency_key', 'bool');
        // company обязателен: виджет контрагента требует валидный company_id,
        // а пустая строка раньше молча давала пустой список.
        $resolver->setRequired('company');
        $resolver->setAllowedTypes('company', Company::class);
    }
}
