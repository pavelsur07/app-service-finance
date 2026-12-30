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

    public function testFormsUseTreePickerForCashflowCategory(): void
    {
        $src = \dirname(__DIR__, 4).'/src';
        $offenders = [];
        foreach ((new Finder())->files()->in($src)->path('/Form\//')->name('*.php') as $file) {
            $relative = str_replace('\\', '/', $file->getRelativePathname());
            if (1 === preg_match(self::PATTERN, $file->getContents())) {
                $offenders[] = $relative;
            }
        }

        self::assertSame([], $offenders, 'Статью ДДС в форме выбирают через CashflowCategoryTreeType, не EntityType.');
    }
}
