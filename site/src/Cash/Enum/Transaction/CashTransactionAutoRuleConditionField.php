<?php

declare(strict_types=1);

namespace App\Cash\Enum\Transaction;

use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator as Operator;

enum CashTransactionAutoRuleConditionField: string
{
    case COUNTERPARTY = 'COUNTERPARTY';
    case COUNTERPARTY_NAME = 'COUNTERPARTY_NAME';
    case INN = 'INN';
    case DATE = 'DATE';
    case AMOUNT = 'AMOUNT';
    case DESCRIPTION = 'DESCRIPTION';
    case CURRENCY = 'CURRENCY';
    case IMPORT_SOURCE = 'IMPORT_SOURCE';
    case IS_TRANSFER = 'IS_TRANSFER';
    case DOCUMENT_TYPE = 'DOCUMENT_TYPE';
    case MONEY_ACCOUNT = 'MONEY_ACCOUNT';

    public function isText(): bool
    {
        return in_array($this, [self::DESCRIPTION, self::COUNTERPARTY_NAME], true);
    }

    /** @return list<Operator> */
    public function operators(bool $normalized): array
    {
        if ($normalized && $this->isText()) {
            return [
                Operator::CONTAINS, Operator::NOT_CONTAINS, Operator::EQUAL,
                Operator::ANY_PHRASE, Operator::ALL_WORDS, Operator::NONE_PHRASES,
                Operator::STARTS_WITH, Operator::ENDS_WITH, Operator::EMPTY, Operator::NOT_EMPTY,
            ];
        }

        return match ($this) {
            self::COUNTERPARTY_NAME, self::INN => [Operator::CONTAINS],
            self::DESCRIPTION => [Operator::CONTAINS, Operator::NOT_CONTAINS, Operator::EQUAL],
            self::DATE => [Operator::EQUAL, Operator::BETWEEN],
            self::AMOUNT => [Operator::EQUAL, Operator::GREATER_THAN, Operator::LESS_THAN, Operator::BETWEEN],
            default => [Operator::EQUAL],
        };
    }

    /** Подпись поля в тексте условия: «Назначение содержит «…»». */
    public function label(): string
    {
        return match ($this) {
            self::COUNTERPARTY => 'Контрагент',
            self::COUNTERPARTY_NAME => 'Название контрагента',
            self::INN => 'ИНН',
            self::DATE => 'Дата',
            self::AMOUNT => 'Сумма',
            self::DESCRIPTION => 'Назначение',
            self::CURRENCY => 'Валюта',
            self::IMPORT_SOURCE => 'Источник импорта',
            self::IS_TRANSFER => 'Перевод',
            self::DOCUMENT_TYPE => 'Тип документа',
            self::MONEY_ACCOUNT => 'Счёт',
        };
    }
}
