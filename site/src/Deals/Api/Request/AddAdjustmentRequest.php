<?php

declare(strict_types=1);

namespace App\Deals\Api\Request;

use App\Deals\Enum\DealAdjustmentType;
use App\Deals\Service\Request\AddDealAdjustmentRequest;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/** Новая корректировка (POST /api/deals/{id}/adjustments). */
final readonly class AddAdjustmentRequest
{
    private const STALE = 'Страница устарела. Обновите её и попробуйте ещё раз.';
    private const AMOUNT = '/^-?\d{1,12}(\.\d{1,2})?$/D';

    public function __construct(
        /** UUID создаваемой записи: повтор запроса с ним возвращает уже созданное. */
        #[Assert\NotBlank(message: self::STALE)]
        #[Assert\Uuid(message: self::STALE)]
        public ?string $requestId = null,
        #[Assert\NotBlank(message: 'Выберите тип корректировки.')]
        #[Assert\Choice(callback: [self::class, 'types'], message: 'Выберите тип корректировки из списка.')]
        public ?string $type = null,
        #[Assert\NotBlank(message: 'Укажите дату признания.')]
        #[Assert\Date(message: 'Укажите корректную дату.')]
        public ?string $recognizedAt = null,
        #[Assert\NotBlank(message: 'Укажите сумму.')]
        #[Assert\Regex(self::AMOUNT, message: 'Сумма — число до 12 цифр, не больше двух знаков после запятой.')]
        public ?string $amount = null,
        #[Assert\Length(max: 255, maxMessage: 'Комментарий — не длиннее {{ limit }} символов.')]
        public ?string $comment = null,
    ) {
    }

    /** Знак выбирает только исправление: возврат и скидка сами уменьшают сумму сделки. */
    #[Assert\Callback]
    public function validateSign(ExecutionContextInterface $context): void
    {
        if (null === $this->amount || 1 !== preg_match(self::AMOUNT, $this->amount)) {
            return;
        }
        $sign = bccomp($this->amount, '0', 2);
        $correction = DealAdjustmentType::CORRECTION->value === $this->type;
        if (0 === $sign || ($sign < 0 && !$correction)) {
            $context->buildViolation($correction ? 'Сумма не должна быть нулевой.' : 'Сумма должна быть больше нуля.')
                ->setCode('deal_adjustment_sign')
                ->atPath('amount')
                ->addViolation();
        }
    }

    /** @return list<string> */
    public static function types(): array
    {
        return array_column(DealAdjustmentType::cases(), 'value');
    }

    public function toCommand(): AddDealAdjustmentRequest
    {
        return new AddDealAdjustmentRequest(
            recognizedAt: new \DateTimeImmutable((string) $this->recognizedAt),
            amount: (string) $this->amount,
            type: DealAdjustmentType::from((string) $this->type),
            comment: TextInput::orNull($this->comment),
            id: strtolower((string) $this->requestId),
        );
    }
}
