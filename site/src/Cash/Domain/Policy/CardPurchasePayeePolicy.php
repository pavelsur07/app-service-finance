<?php

declare(strict_types=1);

namespace App\Cash\Domain\Policy;

/**
 * Оплата картой: противоположной стороной в выписке стоит банк (получатель при оплате,
 * плательщик при возврате), хотя расчёт идёт с продавцом. Банк здесь посредник, а не контрагент операции.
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
        '/покупка\s+товара\s*\(терминал/isu', // Точка
    ];

    // «банк» только концом слова (с падежным окончанием): «Сбербанк», «Банка ВТБ», но не «Банкет».
    // ponytail: продавец с названием на «…банк» («Фотобанк») в строке оплаты картой тоже останется
    // без контрагента — его назначит правило или человек. Латинские названия банков в выписках не встречаются.
    private const BANK_NAME_PATTERN = '/банк(?:а|у|ом|е)?(?![а-яё])/iu';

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
