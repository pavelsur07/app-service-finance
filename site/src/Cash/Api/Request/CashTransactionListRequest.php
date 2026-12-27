<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use App\Cash\Application\DTO\CashTransactionFilters;
use App\Cash\Enum\FiatCurrency;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Фильтры и страница списка операций ДДС (GET /api/cash/transactions).
 *
 * Имена — как в адресе HTML-страницы: остров держит состояние в адресе, ссылки и экспорт
 * работают с теми же параметрами. Пустая строка — «без фильтра», как после «Сбросить».
 */
final readonly class CashTransactionListRequest
{
    // Суммы хранятся без знака, decimal(18,2): копейки через точку, не больше двух знаков.
    private const AMOUNT = '/^\d{1,16}(\.\d{1,2})?$/';

    public function __construct(
        #[Assert\Date]
        public ?string $dateFrom = null,
        #[Assert\Date]
        public ?string $dateTo = null,
        #[Assert\Uuid(strict: false)]
        public ?string $accountId = null,
        #[Assert\Uuid(strict: false)]
        public ?string $categoryId = null,
        /** `1` — со вложенными статьями; другое значение — без них (как у страницы и экспорта). */
        public ?string $includeChildren = null,
        #[Assert\Uuid(strict: false)]
        public ?string $counterpartyId = null,
        #[Assert\Choice(['INFLOW', 'OUTFLOW', ''])]
        public ?string $direction = null,
        #[Assert\Choice(callback: 'currencies')]
        public ?string $currency = null,
        #[Assert\Regex(self::AMOUNT, message: 'Сумма — число с точкой, не больше двух знаков после неё.')]
        public ?string $amountMin = null,
        #[Assert\Regex(self::AMOUNT, message: 'Сумма — число с точкой, не больше двух знаков после неё.')]
        public ?string $amountMax = null,
        #[Assert\Length(max: 200)]
        public ?string $q = null,
        public ?string $onlyUnallocated = null,
        #[Assert\Choice(['date', 'amount'])]
        public ?string $sort = null,
        #[Assert\Choice(['asc', 'desc'])]
        public ?string $dir = null,
        public ?string $projectIds = null,
        public ?string $centerIds = null,
        #[Assert\Positive]
        public int $page = 1,
        #[Assert\Range(min: 1, max: 200)]
        public int $limit = 20,
        #[Assert\Choice(['onec', ''])]
        public ?string $importSource = null,
        #[Assert\Uuid(strict: false)]
        public ?string $importId = null,
    ) {
    }

    /** Списки проектов и ЦФО — тем же разбором, что у страницы и экспорта: выборки по одной ссылке совпадают. */
    #[Assert\Callback]
    public function validateUuidLists(ExecutionContextInterface $context): void
    {
        foreach (['projectIds' => $this->projectIds, 'centerIds' => $this->centerIds] as $field => $value) {
            try {
                CashTransactionFilters::uuidList($value ?? '');
            } catch (\InvalidArgumentException) {
                $context->buildViolation('Ожидается список UUID через запятую.')->atPath($field)->addViolation();
            }
        }
    }

    /**
     * Choice, в отличие от остальных проверок, пустую строку не пропускает.
     *
     * @return list<string>
     */
    public static function currencies(): array
    {
        return [...FiatCurrency::values(), ''];
    }

    /**
     * Фильтры в формате репозитория — через тот же разбор, что у HTML-страницы и экспорта.
     *
     * @return array<string, string|null>
     */
    public function filters(): array
    {
        return CashTransactionFilters::fromQuery([
            'dateFrom' => $this->dateFrom,
            'dateTo' => $this->dateTo,
            'accountId' => $this->accountId,
            'importSource' => $this->importSource,
            'importId' => $this->importId,
            'categoryId' => $this->categoryId,
            'includeChildren' => '1' === $this->includeChildren ? '1' : null,
            'counterpartyId' => $this->counterpartyId,
            'direction' => $this->direction,
            'currency' => $this->currency,
            'amountMin' => $this->amountMin,
            'amountMax' => $this->amountMax,
            'sort' => $this->sort,
            'dir' => $this->dir,
            'onlyUnallocated' => $this->onlyUnallocated,
            'q' => $this->q,
            'projectIds' => $this->projectIds,
            'centerIds' => $this->centerIds,
        ]);
    }
}
