<?php

declare(strict_types=1);

namespace App\Budget\Exception;

final class BudgetFillPreviewChangedException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('План или факт изменился. Вернитесь назад и проверьте суммы ещё раз.');
    }
}
