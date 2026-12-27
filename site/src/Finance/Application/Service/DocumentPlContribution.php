<?php

declare(strict_types=1);

namespace App\Finance\Application\Service;

use App\Cash\Enum\FiatCurrency;
use App\Finance\Application\DTO\DocumentRubRates;
use App\Finance\Entity\Document;
use App\Finance\Entity\DocumentOperation;
use App\Finance\Enum\DocumentType;
use App\Finance\Enum\PlNature;

/**
 * Доход и расход документа так, как их считает регистр ОПиУ (PLRegisterUpdater): операция
 * без статьи не входит; природа — flow статьи, у статьи без flow — знак суммы. Обычный
 * документ — модуль каждой операции. Строка marketplace_pl — значение для отчёта (доход +,
 * расход −, сторно — обратный знак той же статьи): вклад в расход — −amount, в доход — amount,
 * без модуля, поэтому итог статьи бывает отрицательным (сторно перевесило начисления).
 *
 * Суммы — в рублях, как в регистре: валютный документ пересчитан по курсу ЦБ на дату оплаты,
 * исходная сумма и курс — в `foreign`. Курса нет (`rate` = null) — суммы остаются в валюте
 * документа (`currency`), в рубли один к одному они не превращаются.
 */
final readonly class DocumentPlContribution
{
    public function __construct(
        private PlNatureResolver $natureResolver,
    ) {
    }

    /**
     * @return array{
     *     income: string,
     *     expense: string,
     *     result: string,
     *     currency: string,
     *     foreign: array{currency: string, amount: string, rate: string|null}|null,
     *     refund: bool,
     *     operations: array<string, array{nature: string, amount: string, refund: bool}>
     * }
     */
    public function forDocument(Document $document, DocumentRubRates $rates): array
    {
        $totals = [PlNature::INCOME->value => '0.00', PlNature::EXPENSE->value => '0.00'];
        $operations = [];
        $foreignResult = '0.00';
        foreach ($document->getOperations() as $operation) {
            $contribution = $this->forOperation($operation, $rates);
            if (null === $contribution) {
                continue;
            }
            $totals[$contribution['nature']] = bcadd($totals[$contribution['nature']], $contribution['amount'], 2);
            $operations[(string) $operation->getId()] = ['nature' => $contribution['nature'], 'amount' => $contribution['amount'], 'refund' => $contribution['refund']];
            $foreign = $contribution['foreign']['amount'] ?? '0';
            $foreignResult = PlNature::INCOME->value === $contribution['nature'] ? bcadd($foreignResult, $foreign, 2) : bcsub($foreignResult, $foreign, 2);
        }

        return [
            'income' => $totals[PlNature::INCOME->value],
            'expense' => $totals[PlNature::EXPENSE->value],
            'result' => bcsub($totals[PlNature::INCOME->value], $totals[PlNature::EXPENSE->value], 2),
            'currency' => self::displayCurrency($document, $rates),
            'foreign' => DocumentRubRates::isForeign($document)
                ? ['currency' => DocumentRubRates::currencyOf($document), 'amount' => $foreignResult, 'rate' => $rates->rateFor($document)]
                : null,
            'refund' => self::hasRefund($document),
            'operations' => $operations,
        ];
    }

    /**
     * Вклад строки: обычный документ — модуль операции, возврат — с минусом; marketplace_pl — amount в доход,
     * −amount в расход. Без статьи или с нулевой суммой у статьи без потока — null.
     *
     * @return array{
     *     nature: string,
     *     amount: string,
     *     currency: string,
     *     foreign: array{currency: string, amount: string, rate: string|null}|null,
     *     refund: bool
     * }|null
     */
    public function forOperation(DocumentOperation $operation, DocumentRubRates $rates): ?array
    {
        $document = $operation->getDocument();
        if (null === $operation->getPlCategory() || null === $document) {
            return null;
        }

        $nature = $this->natureResolver->forOperation($operation);
        if (null === $nature) {
            return null;
        }

        $amount = bcadd($operation->getAmount(), '0', 2);

        $isRefund = self::isRefund($operation);

        return [
            'nature' => $nature->value,
            'amount' => self::contribution($document->getType(), $nature, $rates->toRub($document, $amount) ?? $amount, $isRefund),
            'currency' => self::displayCurrency($document, $rates),
            'foreign' => DocumentRubRates::isForeign($document)
                ? [
                    'currency' => DocumentRubRates::currencyOf($document),
                    'amount' => self::contribution($document->getType(), $nature, $amount, $isRefund),
                    'rate' => $rates->rateFor($document),
                ]
                : null,
            'refund' => $isRefund,
        ];
    }

    /**
     * Возврат: деньги по операции ДДС пришли по расходной статье или ушли по доходной — вклад
     * вычитается. Отрицательная сумма — удержание внутри платежа (комиссия из поступления), не возврат.
     */
    public static function isRefund(DocumentOperation $operation): bool
    {
        $document = $operation->getDocument();
        if (DocumentType::DEAL_SALE === $document?->getType() && \App\Finance\Enum\PLDocumentSource::DEALS === $document->getSource()) {
            return bccomp($operation->getAmount(), '0', 2) < 0;
        }
        $direction = $operation->getDocument()?->getCashTransaction()?->getDirection();
        if (null === $direction || DocumentType::MARKETPLACE_PL === $operation->getDocument()->getType() || 1 !== bccomp($operation->getAmount(), '0', 2)) {
            return false;
        }

        return $operation->getPlCategory()?->getFlow()->isRefundFor($direction) ?? false;
    }

    public static function hasRefund(Document $document): bool
    {
        return $document->getOperations()->exists(static fn (int $key, DocumentOperation $operation): bool => self::isRefund($operation));
    }

    private static function displayCurrency(Document $document, DocumentRubRates $rates): string
    {
        return null === $rates->rateFor($document) ? DocumentRubRates::currencyOf($document) : FiatCurrency::RUB->value;
    }

    /**
     * Вклад суммы строки в доход или расход её природы — общее правило для регистра и итогов.
     */
    public static function contribution(DocumentType $type, PlNature $nature, string $amount, bool $isRefund = false): string
    {
        if (DocumentType::MARKETPLACE_PL !== $type) {
            return $isRefund ? self::negate(self::abs($amount)) : self::abs($amount);
        }

        return PlNature::EXPENSE === $nature ? self::negate($amount) : $amount;
    }

    private static function isNegative(string $value): bool
    {
        return -1 === bccomp($value, '0', 2);
    }

    private static function abs(string $value): string
    {
        return self::isNegative($value) ? self::negate($value) : $value;
    }

    private static function negate(string $value): string
    {
        return bcmul($value, '-1', 2);
    }
}
