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
    case MERCHANT_NAME = 'MERCHANT_NAME';
    case MERCHANT_COUNTERPARTY = 'MERCHANT_COUNTERPARTY';
    case MERCHANT_MCC = 'MERCHANT_MCC';
    case MERCHANT_TERMINAL = 'MERCHANT_TERMINAL';
    case CARD_OPERATION = 'CARD_OPERATION';

    public function isCardSignal(): bool
    {
        return in_array($this, [self::MERCHANT_NAME, self::MERCHANT_COUNTERPARTY, self::MERCHANT_MCC, self::MERCHANT_TERMINAL, self::CARD_OPERATION], true);
    }

    public function isText(): bool
    {
        return in_array($this, [self::DESCRIPTION, self::COUNTERPARTY_NAME, self::MERCHANT_NAME], true);
    }

    /** @return list<Operator> */
    public function operators(bool $normalized): array
    {
        if (!$normalized && $this->isCardSignal()) {
            return [];
        }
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
            self::MERCHANT_NAME => 'Название продавца в выписке',
            self::MERCHANT_COUNTERPARTY => 'Распознанный продавец',
            self::MERCHANT_MCC => 'MCC',
            self::MERCHANT_TERMINAL => 'Идентификатор терминала',
            self::CARD_OPERATION => 'Вид карточной операции',
        };
    }
}
