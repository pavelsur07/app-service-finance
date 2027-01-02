<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use App\Cash\Enum\Accounts\MoneyAccountType;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(required: ['name', 'type', 'currency', 'opening_balance_date', 'opening_balance', 'is_default'])]
final readonly class SaveMoneyAccountRequest
{
    public function __construct(
        public bool $is_default,
        #[Assert\NotBlank(normalizer: 'trim', message: 'Укажите название.')]
        #[Assert\Length(max: 150)]
        public string $name = '',
        #[Assert\Choice(callback: [self::class, 'types'])]
        public string $type = '',
        #[Assert\Regex('/^[A-Z]{3}$/D')]
        #[Assert\NotBlank]
        public string $currency = '',
        #[Assert\NotBlank]
        #[Assert\Date]
        public string $opening_balance_date = '',
        #[Assert\NotBlank]
        #[Assert\Regex('/^-?\d{1,16}(?:\.\d{1,2})?$/D', message: 'Введите сумму с точностью до копеек.')]
        public string $opening_balance = '',
        #[Assert\Regex('/^\d{1,12}(?:\.\d{1,2})?$/D', message: 'Введите неотрицательную сумму.')]
        public string $minimum_safe_balance = '',
        #[Assert\Length(max: 150)]
        public ?string $bank_name = null,
        #[Assert\Length(max: 64)]
        public ?string $account_number = null,
        #[Assert\Length(max: 34)]
        public ?string $iban = null,
        #[Assert\Length(max: 20)]
        public ?string $bic = null,
        #[Assert\Length(max: 64)]
        public ?string $corr_account = null,
        #[Assert\Length(max: 150)]
        public ?string $location = null,
        #[Assert\Length(max: 150)]
        public ?string $responsible_person = null,
        #[Assert\Length(max: 100)]
        public ?string $provider = null,
        #[Assert\Length(max: 100)]
        public ?string $wallet_id = null,
    ) {
    }

    /** @return list<string> */
    public static function types(): array
    {
        return array_column(MoneyAccountType::cases(), 'value');
    }
}
