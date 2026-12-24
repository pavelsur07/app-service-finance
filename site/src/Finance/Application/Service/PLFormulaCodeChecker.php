<?php

declare(strict_types=1);

namespace App\Finance\Application\Service;

use App\Finance\Report\PlFormulaVariables;

/**
 * Коды статей в формулах ОПиУ: какие из известных использованы и каких не существует.
 *
 * ponytail: токенизация регуляркой, а не Formula\Tokenizer: тот не знает кодов с дефисом и кириллицей.
 * Поэтому среди неизвестных попадаются имена функций (FUNCTIONS) — вызывающий, которому они не
 * нужны, передаёт их известными.
 */
final readonly class PLFormulaCodeChecker
{
    /** Функции формул — как в Formula\Evaluator. */
    public const FUNCTIONS = ['SUM', 'SAFE_DIV', 'IF'];

    /**
     * Токены формул, которых нет среди известных кодов и системных переменных.
     *
     * @param list<string> $formulas
     * @param list<string> $knownCodes
     *
     * @return list<string> по алфавиту, без повторов
     */
    public function unknownCodes(array $formulas, array $knownCodes): array
    {
        // Системные переменные — не статьи, но в формулах законны.
        $maskPatterns = array_map(self::pattern(...), self::longestFirst([...$knownCodes, ...PlFormulaVariables::NAMES]));

        $unknown = [];
        foreach ($formulas as $formula) {
            // Известные коды вымарываются из формулы целиком до токенизации.
            // Иначе не разделить два смысла дефиса: «NET-PROFIT» может быть кодом
            // (code нормализуется только trim + upper, дефис в нём допустим), а
            // «REVENUE-COGS» — вычитанием двух кодов. Границы токена в шаблоне не
            // дают короткому коду съесть часть длинного имени.
            $rest = (string) preg_replace($maskPatterns, ' ', $formula);

            preg_match_all('/[\p{Lu}\p{N}_]{1,64}/u', $rest, $matches);
            foreach ($matches[0] as $token) {
                // Числа (включая 1E10) и голые разделители кодами быть не могут.
                if (is_numeric($token) || 1 !== preg_match('/\p{Lu}/u', $token)) {
                    continue;
                }

                $unknown[$token] = true;
            }
        }

        $unknown = array_map(strval(...), array_keys($unknown));
        sort($unknown);

        return $unknown;
    }

    /**
     * Известные коды, на которые ссылается формула.
     *
     * @param list<string> $knownCodes
     *
     * @return list<string>
     */
    public function usedCodes(string $formula, array $knownCodes): array
    {
        $used = [];
        foreach (self::longestFirst($knownCodes) as $code) {
            $formula = (string) preg_replace(self::pattern($code), ' ', $formula, -1, $count);
            if ($count > 0) {
                $used[] = $code;
            }
        }

        return $used;
    }

    public function references(string $formula, string $code): bool
    {
        return 1 === preg_match(self::pattern($code), $formula);
    }

    private static function pattern(string $code): string
    {
        return '/(?<![\p{Lu}\p{N}_])'.preg_quote($code, '/').'(?![\p{Lu}\p{N}_])/u';
    }

    /**
     * Длинные коды маскируются первыми: дефис для границы токена прозрачен, поэтому известный «NET»
     * иначе выел бы середину столь же известного «NET-PROFIT» и оставил ложный «PROFIT».
     *
     * @param list<string> $codes
     *
     * @return list<string>
     */
    private static function longestFirst(array $codes): array
    {
        usort($codes, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        return $codes;
    }
}
