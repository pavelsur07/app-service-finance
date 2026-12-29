<?php

declare(strict_types=1);

namespace App\Cash\Http;

use App\Cash\Application\DTO\CashTransactionDTO;
use App\Cash\Form\Transaction\CashTransactionType;
use App\Company\Entity\Company;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;

/** CashTransactionType для JSON API: те же варианты и проверки; запрос защищает CashApiCsrfListener, а не токен формы. */
final readonly class CashTransactionForm
{
    public function __construct(private FormFactoryInterface $forms)
    {
    }

    /** @return FormInterface<CashTransactionDTO> */
    public function create(Company $company, CashTransactionDTO $dto, bool $withKey = false): FormInterface
    {
        return $this->forms->create(CashTransactionType::class, $dto, ['company' => $company, 'csrf_protection' => false, 'idempotency_key' => $withKey]);
    }
}
