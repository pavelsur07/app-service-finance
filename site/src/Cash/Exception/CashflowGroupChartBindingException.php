<?php

declare(strict_types=1);

namespace App\Cash\Exception;

/** Ручная привязка статьи ДДС к эталону группы отклонена; сообщение — для пользователя. */
final class CashflowGroupChartBindingException extends \RuntimeException implements CashApiExceptionInterface
{
    public function httpStatus(): int
    {
        return 422;
    }

    public function errorCode(): string
    {
        return 'cashflow_group_code_refused';
    }

    public function publicMessage(): string
    {
        return $this->getMessage();
    }
}
