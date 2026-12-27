<?php

declare(strict_types=1);

namespace App\Cash\Domain\Policy;

/**
 * Смысл назначения платежа для группировки: реквизиты одного платежа (номер и дата счёта,
 * номер поручения) убираются, а «возврат», «проценты», «основной долг» и номера договоров остаются.
 * null — устойчивого признака нет, операция показывается отдельно.
 */
final class CashPurposeKey
{
    private const string PAYMENT_DETAILS = '/(?<![\pL\pN])(?:'
        // Номер обязан содержать цифру: «счёт клиента» — слова, а не реквизит.
        .'(?:сч[её]т(?:[ау]|ом)?|сч\.?|инвойс(?:[ау]|ом)?|invoice)(?:[-\s]*фактур[аеуы])?\s*(?:на\s+оплату\s*)?(?:№|n|no\.?)?\s*(?=[\pL\pN\/_-]*\d)[\pL\pN][\pL\pN\/_-]*'
        .'|(?:п\/п|плат[её]жн(?:ое|ого|ым)\s+поручени(?:е|я|ем))\s*(?:№|n)?\s*\d+'
        .'|(?:от\s+)?\d{1,2}\.\d{1,2}\.\d{2,4}(?:\s*г(?:ода|\.)?)?'
        .')(?![\pL\pN])/ui';

    public static function of(?string $description): ?string
    {
        $text = preg_replace(self::PAYMENT_DETAILS, ' ', (string) $description) ?? (string) $description;
        $key = CashAutoRuleText::normalize($text);

        return 1 === preg_match('/\pL{3,}/u', $key) ? $key : null;
    }
}
