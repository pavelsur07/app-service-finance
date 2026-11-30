<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Exception;

/**
 * План изменился между предпросмотром файла и применением — показанное больше не то, что запишется.
 */
final class SalesPlanImportOutdatedException extends \DomainException
{
    public function __construct()
    {
        parent::__construct('План изменился после предпросмотра. Загрузите файл заново.');
    }
}
