<?php

declare(strict_types=1);

namespace App\Tests\Support\Cash;

/**
 * Ответ `XML_dynamic.asp` ЦБ РФ в том виде, в каком его отдаёт банк (снят 13.12.2026):
 * windows-1251 в заголовке XML, десятичная запятая, `VunitRate` без хвостовых нулей.
 */
final class CbrXml
{
    /**
     * @param list<array{string, string, string, string}> $records дата `dd.mm.yyyy`, номинал, курс за номинал, курс за единицу
     */
    public static function valCurs(string $code, array $records): string
    {
        $body = '';
        foreach ($records as [$date, $nominal, $value, $unitRate]) {
            $body .= sprintf('<Record Date="%s" Id="%s"><Nominal>%s</Nominal><Value>%s</Value><VunitRate>%s</VunitRate></Record>', $date, $code, $nominal, $value, $unitRate);
        }

        return sprintf('<?xml version="1.0" encoding="windows-1251"?><ValCurs ID="%s" DateRange1="01.12.2026" DateRange2="13.12.2026" name="Foreign Currency Market Dynamic">%s</ValCurs>', $code, $body);
    }
}
