<?php

declare(strict_types=1);

namespace App\Cash\Http;

use App\Cash\Application\DTO\CashTransferFormData;
use App\Cash\Entity\Transfer\CashTransfer;
use App\Cash\Enum\Accounts\MoneyAccountType;
use App\Cash\Form\Transfer\CashTransferType;
use App\Company\Entity\Company;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;

/** Общее для страниц и JSON API перевода; запрос API защищает CashApiCsrfListener, а не токен формы. */
final readonly class CashTransferPage
{
    public function __construct(private FormFactoryInterface $forms)
    {
    }

    /** @return FormInterface<CashTransferFormData> */
    public function form(Company $company, CashTransferFormData $data): FormInterface
    {
        return $this->forms->create(CashTransferType::class, $data, ['company' => $company, 'csrf_protection' => false]);
    }

    /** Почему перевод нельзя изменить: архивного и крипто-счёта в форме нет, без причины поле было бы пустым. */
    public static function editBlockedReason(CashTransfer $transfer): ?string
    {
        if ($transfer->isDeleted()) {
            return 'Удалённый перевод редактировать нельзя.';
        }
        foreach ([$transfer->getSourceTransaction(), $transfer->getTargetTransaction()] as $leg) {
            $account = $leg->getMoneyAccount();
            if (MoneyAccountType::CRYPTO_WALLET === $account->getType()) {
                return sprintf('Счёт «%s» — криптокошелёк: переводы ДДС его не поддерживают.', $account->getName());
            }
            if (!$account->isActive()) {
                return sprintf('Счёт «%s» неактивен: перевод можно изменить после его восстановления.', $account->getName());
            }
        }

        return null;
    }
}
