<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use App\Cash\Application\DTO\CashAutoRuleRunFilter;
use App\Cash\Application\DTO\CashTransactionAutoRulePreviewFilter;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleApplyMode;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/** Выборка пересчёта автоправил (POST /api/cash/auto-rule-runs). Все поля обязательны: пустой список значит «все». */
#[OA\Schema(schema: 'CashAutoRuleRunRequest', required: ['from', 'to', 'mode', 'accounts', 'rules'], properties: [
    new OA\Property(property: 'from', type: 'string', format: 'date'),
    new OA\Property(property: 'to', description: 'Включительно, период до 366 дней', type: 'string', format: 'date'),
    new OA\Property(property: 'mode', type: 'string', enum: ['safe', 'replace_auto_assigned']),
    new OA\Property(property: 'accounts', description: 'Пусто — все счета', type: 'array', items: new OA\Items(type: 'string', format: 'uuid')),
    new OA\Property(property: 'rules', description: 'Пусто — все активные правила', type: 'array', items: new OA\Items(type: 'string', format: 'uuid')),
])]
final readonly class CashAutoRuleRunRequest
{
    /**
     * @param list<string> $accounts
     * @param list<string> $rules
     */
    public function __construct(
        public string $from,
        public string $to,
        #[Assert\Choice(callback: 'modes', message: 'Выберите режим применения автоправил.')]
        public string $mode,
        #[Assert\All([new Assert\NotBlank(), new Assert\Uuid(strict: false)])]
        public array $accounts,
        #[Assert\All([new Assert\NotBlank(), new Assert\Uuid(strict: false)])]
        public array $rules,
    ) {
    }

    /** @return list<string> */
    public static function modes(): array
    {
        return array_column(CashTransactionAutoRuleApplyMode::cases(), 'value');
    }

    #[Assert\Callback]
    public function validatePeriod(ExecutionContextInterface $context): void
    {
        try {
            $this->dates();
        } catch (\InvalidArgumentException $exception) {
            $context->buildViolation($exception->getMessage())->atPath('from')->addViolation();
        }
    }

    public function filter(): CashAutoRuleRunFilter
    {
        $dates = $this->dates();

        return new CashAutoRuleRunFilter(
            $dates->dateFrom, $dates->dateTo, CashTransactionAutoRuleApplyMode::from($this->mode),
            array_values(array_unique($this->accounts)), array_values(array_unique($this->rules)),
        );
    }

    private function dates(): CashTransactionAutoRulePreviewFilter
    {
        return CashTransactionAutoRulePreviewFilter::fromStrings($this->from, $this->to, '50');
    }
}
