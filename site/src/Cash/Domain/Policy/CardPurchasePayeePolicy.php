<?php

declare(strict_types=1);

namespace App\Cash\Domain\Policy;

use App\Cash\Enum\Transaction\CashDirection;

/**
 * Оплата картой: противоположной стороной в выписке стоит банк (получатель при оплате,
 * плательщик при возврате), хотя расчёт идёт с продавцом. Банк здесь посредник, а не контрагент операции.
 *
 * @phpstan-type CardEvidence array{merchant: ?string, mcc: ?string, terminalId: ?string, kind: 'PURCHASE'|'REFUND'}
 */
final readonly class CardPurchasePayeePolicy
{
    // ponytail: список форматов назначения по банкам, новый банк или формат — новая строка.
    // Когда в raw_data накопится счёт получателя (statementParty.accountClass),
    // признак можно заменить на счёт расчётов по картам 30232/30233.
    private const PURPOSE_PATTERNS = [
        '/расч[её]ты\s+через\s+ту\s.*по\s+карте/isu', // Альфа
        '/(?:отражение|возврат)\s+операции\s+оплаты\s+по\s+карте/isu', // ТБанк: оплата и возврат
        '/покупка\s.*\sв\s+ту\s.*по\s+карте/isu', // Сбер
        '/покупка\s+товара\s*\(\s*терминал/isu', // Точка
    ];

    // «банк» только концом слова (с падежным окончанием): «Сбербанк», «Банка ВТБ», но не «Банкет».
    // ponytail: продавец с названием на «…банк» («Фотобанк») в строке оплаты картой тоже останется
    // без контрагента — его назначит правило или человек. Латинские названия банков в выписках не встречаются.
    private const BANK_NAME_PATTERN = '/банк(?:а|у|ом|е)?(?![а-яё])/iu';

    private const ALFA_PAYMENT = <<<'REGEX'
~^\s*расч[её]ты\s+через\s+ту\s+(?:(?<terminal>\d{1,32})(?:\\|\s+))?RU\\[^\\\r\n]{1,80}\\(?<merchant>[^\\\r\n]{1,160}?)\s+по\s+чеку\b.*?\bпо\s+карте\b(?<tail>.*)$~isuD
REGEX;

    /** @return CardEvidence|null */
    public function extract(?string $purpose, CashDirection $direction, bool $alfaOnly = false): ?array
    {
        if (null === $purpose || '' === $purpose) {
            return null;
        }

        if (CashDirection::OUTFLOW === $direction && 1 === preg_match(self::ALFA_PAYMENT, $purpose, $alfa)) {
            preg_match('/(?:^|[\s.])MCC\s*:?\s*(\d{4})\b/iu', $alfa['tail'], $mcc);

            return $this->evidence('PURCHASE', $alfa['merchant'], $mcc[1] ?? null, $alfa['terminal'] ?: null);
        }

        if ($alfaOnly) {
            return null;
        }

        if (1 === preg_match('/^\s*(?<type>отражение|возврат)\s+операции\s+оплаты\s+по\s+карте\s+номер\s+[0-9]{4}[.+*Xx]{3,18}[0-9]{4}(?=\s|$)(?<tail>.*)$/isuD', $purpose, $tbank)) {
            $refund = 'возврат' === mb_strtolower($tbank['type'], 'UTF-8');
            if ($refund !== (CashDirection::INFLOW === $direction)) {
                return null;
            }
            preg_match('/^\s+(.{1,160}?)\s+RUS\.\s+Договор\b/iu', $tbank['tail'], $descriptor);

            return $this->evidence($refund ? 'REFUND' : 'PURCHASE', $descriptor[1] ?? null);
        }

        if (CashDirection::OUTFLOW !== $direction) {
            return null;
        }

        if (1 === preg_match('/^\s*покупка\s+товара\s*\(\s*терминал\s*:\s*["«]([^"»\r\n]{1,160})["»]/iu', $purpose, $tochka)) {
            return $this->evidence('PURCHASE', $tochka[1]);
        }

        return 1 === preg_match('/^\s*покупка\s+PURCHASE_CB\s+в\s+ТУ\s+Сбербанка\b.*\s+по\s+карте\b/isu', $purpose)
            ? $this->evidence('PURCHASE')
            : null;
    }

    /**
     * @param 'PURCHASE'|'REFUND' $kind
     *
     * @return CardEvidence
     */
    private function evidence(string $kind, ?string $merchant = null, ?string $mcc = null, ?string $terminalId = null): array
    {
        $merchant = trim((string) $merchant);

        return ['merchant' => '' === $merchant ? null : $merchant, 'mcc' => $mcc, 'terminalId' => $terminalId, 'kind' => $kind];
    }

    public function isBankStandIn(?string $purpose, ?string $payeeName): bool
    {
        if (null === $purpose || null === $payeeName || 1 !== preg_match(self::BANK_NAME_PATTERN, $payeeName)) {
            return false;
        }

        foreach (self::PURPOSE_PATTERNS as $pattern) {
            if (1 === preg_match($pattern, $purpose)) {
                return true;
            }
        }

        return false;
    }
}
