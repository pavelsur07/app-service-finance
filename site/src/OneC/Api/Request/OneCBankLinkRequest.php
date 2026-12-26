<?php

declare(strict_types=1);

namespace App\OneC\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

/** Привязка банковского счёта 1С; поле обязательно, null — снять привязку. */
#[OA\Schema(required: ['money_account_id'])]
final readonly class OneCBankLinkRequest
{
    public function __construct(
        #[SerializedName('money_account_id')]
        #[Assert\Uuid(message: 'Выберите денежный счёт из списка.')]
        public ?string $moneyAccountId,
    ) {
    }
}
