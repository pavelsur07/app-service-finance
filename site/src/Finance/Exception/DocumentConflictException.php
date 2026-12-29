<?php

declare(strict_types=1);

namespace App\Finance\Exception;

/** Запрос расходится с сохранённым документом ОПиУ — 409. */
final class DocumentConflictException extends \DomainException
{
    private function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    /** Повтор создания с тем же ключом, но с другими данными. */
    public static function alreadySaved(): self
    {
        return new self('document_already_saved', 'Документ уже создан с другими данными. Последние правки не сохранены.');
    }

    /** Документ изменили после того, как открыли форму. */
    public static function changed(): self
    {
        return new self('document_changed', 'Документ изменён другим пользователем — откройте его заново.');
    }
}
