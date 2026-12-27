<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Application;

use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFileRow;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanImportResult;
use App\MarketplaceSalesPlan\Application\DTO\SaveSalesPlanDaysCommand;
use App\MarketplaceSalesPlan\Domain\RubleAmount;
use App\MarketplaceSalesPlan\Exception\InvalidSalesPlanException;
use App\MarketplaceSalesPlan\Exception\SalesPlanConflictException;
use App\MarketplaceSalesPlan\Exception\SalesPlanImportOutdatedException;

/**
 * «Сохранить дни» боковой панели «План»: дни месяца одного листинга идут тем же путём, что строки файла
 * плана, — предпросмотр, затем применение с его отпечатком (блокировка плана компании, проверки). Пусто или
 * 0 — день убрать. Дни вне месяца не трогаются.
 *
 * Пишутся только дни с другим количеством, а при новом чеке или себестоимости — все дни (цена — одна на месяц).
 * День, который успели изменить в другом месте (файлом, другой вкладкой), не перезаписывается: ничего не пишется,
 * панель надо открыть заново. Изменённые продажи месяца (вручную или «Подставить» по месяцу-основе) не пишутся:
 * их раскладывает «Разложить по дням», иначе Enter записал бы новый чек при старых штуках.
 *
 * Своей транзакции нет: единственная запись — применение в {@see ImportSalesPlanAction}, коммитит оно.
 */
final readonly class SaveSalesPlanDaysAction
{
    public function __construct(private ImportSalesPlanAction $import)
    {
    }

    public function __invoke(SaveSalesPlanDaysCommand $command): SalesPlanImportResult
    {
        if (self::qty($command->qty) !== self::qty($command->wasQty)) {
            throw new InvalidSalesPlanException('План не записан: продажи за месяц изменены — их записывает «Разложить по дням».');
        }
        $newPrice = RubleAmount::parse($command->check) !== RubleAmount::parse($command->wasCheck)
            || RubleAmount::parse($command->cost) !== RubleAmount::parse($command->wasCost);
        $was = [];
        $rows = [];
        foreach ($command->days as $day) {
            $qty = self::qty($day['qty']);
            $was[$day['date']] = self::qty($day['was']);
            if (str_starts_with($day['date'], $command->month->month.'-') && ($newPrice || $qty !== $was[$day['date']])) {
                $rows[] = new SalesPlanFileRow((int) substr($day['date'], 8), $command->listingId, $day['date'], $qty, $command->check, $command->cost);
            }
        }

        $preview = ($this->import)($command->companyId, $rows);
        if ([] !== $preview->errors) {
            $errors = array_map(static fn (array $error): string => sprintf('%02d.%s — %s', $error['row'], substr($command->month->month, 5), $error['message']), \array_slice($preview->errors, 0, 3));
            throw new InvalidSalesPlanException('План не записан: '.implode(' ', $errors));
        }
        foreach ($preview->changes as $change) {
            if ((string) ($change['oldQty'] ?? 0) !== ($was[$change['date']] ?? '0')) {
                throw new SalesPlanConflictException(sprintf('План не записан: план изменился, пока панель была открыта (день %s). Откройте её заново.', (new \DateTimeImmutable($change['date']))->format('d.m')));
            }
        }
        if ($preview->isEmpty()) {
            return $preview;
        }

        try {
            return ($this->import)($command->companyId, $rows, $preview->fingerprint);
        } catch (SalesPlanImportOutdatedException) {
            throw new SalesPlanConflictException('План не записан: план изменился во время сохранения. Откройте панель заново.');
        }
    }

    /**
     * Количество из поля: пусто — 0, ведущие нули не в счёт; не число — как есть (ошибку покажет предпросмотр).
     */
    private static function qty(string $value): string
    {
        $value = trim($value);

        return match (true) {
            '' === $value => '0',
            ctype_digit($value) && \strlen($value) <= 6 => (string) (int) $value,
            default => $value,
        };
    }
}
