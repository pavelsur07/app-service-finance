<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Application;

use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFileRow;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanImportResult;
use App\MarketplaceSalesPlan\Application\Service\SalesPlanWriter;
use App\MarketplaceSalesPlan\Domain\RubleAmount;
use App\MarketplaceSalesPlan\Domain\SalesPlanCell;
use App\MarketplaceSalesPlan\Exception\InvalidSalesPlanException;
use App\MarketplaceSalesPlan\Exception\SalesPlanImportOutdatedException;
use App\MarketplaceSalesPlan\Infrastructure\Query\SalesPlanQuery;
use App\MarketplaceSalesPlan\Infrastructure\Xlsx\SalesPlanXlsxReader;
use Doctrine\DBAL\Connection;
use Webmozart\Assert\Assert;

/**
 * План продаж из файла по дням: без `$applyFingerprint` — предпросмотр без записи, с ним — применение
 * ровно того, что было показано.
 *
 * Строка — «ID листинга × Дата». Пустые «Продажи, шт» — строка ничего не меняет; 0 — удалить план
 * дня; больше 0 — нужны чек и себестоимость за единицу. Дни, которых нет в файле, не трогаются.
 * Строки с ошибкой (не наш листинг, неверная дата или число, повтор ячейки) пропускаются и показываются.
 *
 * Точка входа, коммитит сама: применение — транзакция соединения, первым — блокировка плана компании,
 * затем план пересчитывается и сверяется с отпечатком предпросмотра.
 */
final class ImportSalesPlanAction
{
    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    public function __construct(
        private readonly Connection $connection,
        private readonly SalesPlanWriter $writer,
        private readonly SalesPlanQuery $query,
    ) {
    }

    /**
     * @param list<SalesPlanFileRow> $rows
     */
    public function __invoke(string $companyId, array $rows, ?string $applyFingerprint = null): SalesPlanImportResult
    {
        Assert::uuid($companyId);
        if (\count($rows) > SalesPlanXlsxReader::MAX_ROWS) {
            throw new InvalidSalesPlanException(sprintf('Больше %d строк. Разбейте файл на части.', SalesPlanXlsxReader::MAX_ROWS));
        }
        if (null === $applyFingerprint) {
            return $this->plan($companyId, $rows)[0];
        }

        return $this->connection->transactional(function () use ($companyId, $rows, $applyFingerprint): SalesPlanImportResult {
            $this->writer->lock($companyId);
            [$plan, $cells, $channels] = $this->plan($companyId, $rows);
            if (!hash_equals($applyFingerprint, $plan->fingerprint)) {
                // Повторное «Применить» (двойной клик, F5): план уже выполнен — это не устаревание.
                if ($plan->isEmpty()) {
                    return new SalesPlanImportResult([], $plan->unchanged, $plan->errors, $plan->fingerprint, true);
                }

                throw new SalesPlanImportOutdatedException();
            }
            $this->writer->write($companyId, $cells, $channels);

            return new SalesPlanImportResult($plan->changes, $plan->unchanged, $plan->errors, $plan->fingerprint, true);
        });
    }

    /**
     * @param list<SalesPlanFileRow> $rows
     *
     * @return array{SalesPlanImportResult, list<SalesPlanCell>, array<string, string>}
     */
    private function plan(string $companyId, array $rows): array
    {
        $errors = [];
        /** @var array<string, array{row: int, cell: SalesPlanCell}> $parsed */
        $parsed = [];
        foreach ($rows as $row) {
            if ('' === $row->qty) {
                continue;
            }
            $error = null;
            $cell = $this->cell($row, $error);
            if (null === $cell) {
                $errors[] = ['row' => $row->rowNumber, 'message' => (string) $error];
                continue;
            }
            if (isset($parsed[$cell->key()])) {
                $errors[] = ['row' => $row->rowNumber, 'message' => sprintf('Этот листинг и дата уже есть в строке %d.', $parsed[$cell->key()]['row'])];
                continue;
            }
            $parsed[$cell->key()] = ['row' => $row->rowNumber, 'cell' => $cell];
        }

        $listingIds = array_values(array_unique(array_map(static fn (array $item): string => $item['cell']->listingId, $parsed)));
        $listings = $this->writer->listings($companyId, $listingIds);
        $keys = [];
        foreach ($parsed as ['cell' => $cell]) {
            if (isset($listings[$cell->listingId])) {
                $keys[] = [$cell->listingId, $cell->date];
            }
        }
        $current = $this->query->cellsByKeys($companyId, $keys);

        $changes = [];
        $cells = [];
        $unchanged = 0;
        foreach ($parsed as $key => ['row' => $rowNumber, 'cell' => $cell]) {
            $listing = $listings[$cell->listingId] ?? null;
            if (null === $listing) {
                $errors[] = ['row' => $rowNumber, 'message' => 'Листинг не найден в компании или не на Ozon/WB.'];
                continue;
            }
            $old = $current[$key] ?? null;
            $kind = self::kind($cell, $old);
            if (null === $kind) {
                ++$unchanged;
                continue;
            }
            $cells[] = $cell;
            $changes[] = [
                'row' => $rowNumber,
                'listingId' => $cell->listingId,
                'name' => $listing['name'],
                'date' => $cell->date,
                'qty' => $cell->salesQty,
                'amountMinor' => $cell->salesAmountMinor,
                'costMinor' => $cell->costAmountMinor,
                'kind' => $kind,
                'oldQty' => $old['qty'] ?? null,
                'oldAmountMinor' => $old['amountMinor'] ?? null,
                'oldCostMinor' => $old['costMinor'] ?? null,
            ];
        }
        usort($errors, static fn (array $a, array $b): int => $a['row'] <=> $b['row']);

        return [
            new SalesPlanImportResult($changes, $unchanged, $errors, self::fingerprint($changes), false),
            $cells,
            array_map(static fn (array $listing): string => $listing['channel'], $listings),
        ];
    }

    private function cell(SalesPlanFileRow $row, ?string &$error): ?SalesPlanCell
    {
        $listingId = mb_strtolower(trim($row->listingId));
        if (1 !== preg_match(self::UUID_PATTERN, $listingId)) {
            $error = 'Не распознан ID листинга.';

            return null;
        }
        if (1 !== preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $row->date, $match) || !checkdate((int) $match[2], (int) $match[3], (int) $match[1])) {
            $error = 'Дата — в виде ГГГГ-ММ-ДД.';

            return null;
        }
        if (1 !== preg_match('/^\d{1,7}$/', $row->qty) || (int) $row->qty > SalesPlanCell::MAX_QTY) {
            $error = 'Продажи, шт — целое число от 0.';

            return null;
        }
        $qty = (int) $row->qty;
        if (0 === $qty) {
            return new SalesPlanCell($listingId, $row->date, 0, 0, 0);
        }
        $check = RubleAmount::parse($row->check);
        if (null === $check) {
            $error = '' === trim($row->check) ? 'Укажите средний чек до СПП.' : 'Средний чек — число от 0 до 100 млн ₽, не больше двух знаков после запятой.';

            return null;
        }
        $unitCost = RubleAmount::parse($row->unitCost);
        if (null === $unitCost) {
            $error = '' === trim($row->unitCost) ? 'Укажите себестоимость единицы (0, если её нет).' : 'Себестоимость — число от 0 до 100 млн ₽, не больше двух знаков после запятой.';

            return null;
        }

        return SalesPlanCell::fromUnitPrices($listingId, $row->date, $qty, $check, $unitCost);
    }

    /**
     * @param array{qty: int, amountMinor: int, costMinor: int}|null $current
     */
    private static function kind(SalesPlanCell $cell, ?array $current): ?string
    {
        if ($cell->isDeletion()) {
            return null === $current ? null : 'deleted';
        }
        if (null === $current) {
            return 'new';
        }

        return [$cell->salesQty, $cell->salesAmountMinor, $cell->costAmountMinor] === [$current['qty'], $current['amountMinor'], $current['costMinor']]
            ? null
            : 'changed';
    }

    /**
     * Отпечаток показанного плана: целевые и прежние значения каждой изменяемой ячейки. Правка ячейки
     * после предпросмотра меняет прежнее значение — применение такого плана отклоняется.
     *
     * @param list<array{row: int, listingId: string, name: string, date: string, qty: int, amountMinor: int, costMinor: int, kind: string, oldQty: ?int, oldAmountMinor: ?int, oldCostMinor: ?int}> $changes
     */
    private static function fingerprint(array $changes): string
    {
        $lines = array_map(
            static fn (array $change): string => implode(':', [
                $change['date'], $change['listingId'], $change['kind'], $change['qty'], $change['amountMinor'], $change['costMinor'],
                $change['oldQty'] ?? '-', $change['oldAmountMinor'] ?? '-', $change['oldCostMinor'] ?? '-',
            ]),
            $changes,
        );
        sort($lines);

        return hash('sha256', implode("\n", $lines));
    }
}
