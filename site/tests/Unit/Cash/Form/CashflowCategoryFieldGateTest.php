<?php

declare(strict_types=1);

namespace App\Tests\Unit\Cash\Form;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * Выбор статьи ДДС в формах — только `CashflowCategoryTreeType` (виджет-дерево с поиском),
 * не `EntityType` с обычным select. Эвристика по исходнику: `EntityType::class` с
 * `CashflowCategory::class` в массиве опций того же поля.
 */
final class CashflowCategoryFieldGateTest extends TestCase
{
    private const PATTERN = '/EntityType::class,\s*\[[^\]]*?CashflowCategory::class/s';

    /** Файл → причина. Новые записи — только решением Владельца. */
    private const EXEMPT = [
        'Cash/Form/PaymentPlan/PaymentPlanType.php' => 'платёжный календарь отложен Владельцем 12.12.2026',
    ];

    public function testFormsUseTreePickerForCashflowCategory(): void
    {
        $src = \dirname(__DIR__, 4).'/src';
        $offenders = [];
        foreach ((new Finder())->files()->in($src)->path('/Form\//')->name('*.php') as $file) {
            $relative = str_replace('\\', '/', $file->getRelativePathname());
            if (isset(self::EXEMPT[$relative])) {
                continue;
            }
            if (1 === preg_match(self::PATTERN, $file->getContents())) {
                $offenders[] = $relative;
            }
        }

        self::assertSame([], $offenders, 'Статью ДДС в форме выбирают через CashflowCategoryTreeType, не EntityType.');
    }

    public function testExemptionsStillExist(): void
    {
        $src = \dirname(__DIR__, 4).'/src';
        foreach (array_keys(self::EXEMPT) as $relative) {
            self::assertMatchesRegularExpression(self::PATTERN, (string) file_get_contents($src.'/'.$relative), $relative.': исключение больше не нужно — удалить из EXEMPT.');
        }
    }
}
