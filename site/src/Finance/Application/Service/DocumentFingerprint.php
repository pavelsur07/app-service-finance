<?php

declare(strict_types=1);

namespace App\Finance\Application\Service;

use App\Finance\Entity\Document;
use App\Finance\Entity\DocumentOperation;

/** Отпечаток документа ОПиУ. Порядок операций в БД не задан и на отпечаток не влияет. */
final class DocumentFingerprint
{
    /** Содержание без ID операций: повтор создания несёт те же данные, но новые ID. */
    public static function content(Document $document): string
    {
        return self::of($document, false);
    }

    /** Версия сохранённого документа для правки: вместе с ID операций. */
    public static function version(Document $document): string
    {
        return self::of($document, true);
    }

    private static function of(Document $document, bool $withIds): string
    {
        $operations = array_map(static fn (DocumentOperation $operation): string => json_encode([
            $withIds ? $operation->getId() : null,
            $operation->getCategory()?->getId(),
            bcadd($operation->getAmount(), '0', 2),
            $operation->getProjectDirection()?->getId(),
            $operation->getResponsibilityCenterId(),
            $operation->getComment(),
        ], \JSON_THROW_ON_ERROR), array_values($document->getOperations()->toArray()));
        sort($operations);

        return hash('sha256', json_encode([
            $document->getDate()->format('Y-m-d'),
            $document->getNumber(),
            $document->getType()->value,
            $document->getStatus()->value,
            $document->getCounterparty()?->getId(),
            $document->getProjectDirection()?->getId(),
            $document->getResponsibilityCenterId(),
            $document->getDescription(),
            $operations,
        ], \JSON_THROW_ON_ERROR));
    }
}
