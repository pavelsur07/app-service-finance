<?php

declare(strict_types=1);

namespace App\Cash\Enum\Transaction;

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
