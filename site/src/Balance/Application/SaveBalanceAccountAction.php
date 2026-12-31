<?php

declare(strict_types=1);

namespace App\Balance\Application;

use App\Balance\Exception\BalanceFieldsException;
use App\Balance\Infrastructure\Query\LedgerQuery;

/** Сохранение счёта из формы: занятый код — ошибка поля с названием счёта, остальное решает сервис под блокировкой. */
final readonly class SaveBalanceAccountAction
{
    public function __construct(private BalanceStructureService $structure, private LedgerQuery $query)
    {
    }

    public function __invoke(string $companyId, string $actorId, string $articleId, string $name, string $code, bool $allowNegative, ?string $id = null): string
    {
        $owner = $this->query->accountNameByCode($companyId, $code, $id);
        if (null !== $owner) {
            throw new BalanceFieldsException(['code' => sprintf('Код уже занят счётом «%s».', $owner)]);
        }

        return $this->structure->saveAccount($companyId, $actorId, $articleId, $name, $code, $allowNegative, $id);
    }
}
