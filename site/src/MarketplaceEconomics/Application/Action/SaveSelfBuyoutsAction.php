<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Application\Action;

use App\Marketplace\Facade\MarketplaceFacade;
use App\MarketplaceEconomics\Application\DTO\SelfBuyoutInput;
use App\MarketplaceEconomics\Application\DTO\SelfBuyoutState;
use App\MarketplaceEconomics\Domain\SelfBuyoutPurpose;
use App\MarketplaceEconomics\Exception\InvalidSelfBuyoutException;
use App\MarketplaceEconomics\Exception\SelfBuyoutNotFoundException;
use App\MarketplaceEconomics\Infrastructure\Query\EconomicsStore;
use App\MarketplaceEconomics\Infrastructure\Query\SelfBuyoutAudit;
use App\MarketplaceEconomics\Infrastructure\Query\SelfBuyoutStore;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\ClockInterface;
use Webmozart\Assert\Assert;

/**
 * Записать отметки самовыкупа пакетом (форма — одна, импорт файла — много): значение заменяет прежнее для
 * листинга, дня, цены продажи и цели, повтор пакета ничего не меняет. Строка без цели сохраняет цель отметки, которую
 * заменяет, а новую заводит как «Продвижение». За день у товара либо одна отметка без цены, либо
 * отметки с ценами (одной цели — с разными): цена уточняет отметку без цены, а не добавляется к ней ({@see self::replaced()}). Пакет целиком или ничего. Транзакцией владеет Action:
 * отметки, пометка дней витрины к пересчёту и журнал изменений (`SelfBuyoutAudit`, только изменившиеся значения) —
 * в одной транзакции. Порядок блокировок: дни витрины (по ключу), затем строки отметок (по листингу и дате) — так же,
 * как у удаления.
 */
final readonly class SaveSelfBuyoutsAction
{
    public const MAX_BATCH = 5000;

    public function __construct(
        private MarketplaceFacade $marketplace,
        private SelfBuyoutStore $selfBuyouts,
        private EconomicsStore $economics,
        private SelfBuyoutAudit $audit,
        private Connection $connection,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param list<SelfBuyoutInput> $inputs
     */
    public function __invoke(string $companyId, array $inputs, ?string $userId = null): void
    {
        Assert::uuid($companyId);
        if ([] === $inputs) {
            throw new InvalidSelfBuyoutException('Нет отметок для записи.');
        }
        if (\count($inputs) > self::MAX_BATCH) {
            throw new InvalidSelfBuyoutException(sprintf('За раз — не больше %d отметок.', self::MAX_BATCH));
        }
        $today = $this->clock->now()->format('Y-m-d');
        $listingIds = [];
        foreach ($inputs as $input) {
            $listingIds[$input->listingId] = true;
        }
        $known = $this->marketplace->getListingsMetaByIds($companyId, array_keys($listingIds));
        if (\count(array_diff_key($listingIds, $known)) > 0) {
            throw new InvalidSelfBuyoutException('Товар не найден в компании.');
        }
        $skus = array_column($known, 'sku', 'id');
        $keys = $dates = $priced = [];
        foreach ($inputs as $input) {
            // правки разных отметок без цели различаются по id: их ключи станут известны после наследования цели
            $rowKey = $input->key().'|'.$input->id;
            if (isset($keys[$rowKey])) {
                throw self::duplicate($input, $skus);
            }
            $hasPrice = null !== $input->salePriceMinor;
            if (($priced[$input->dayKey()] ??= $hasPrice) !== $hasPrice) {
                throw new InvalidSelfBuyoutException(sprintf('Товар %s за %s указан и с ценой продажи, и без неё: укажите цену во всех строках.', $skus[$input->listingId], $input->date->format('d.m.Y')));
            }
            if ($input->date->format('Y-m-d') > $today) {
                throw new InvalidSelfBuyoutException(sprintf('Дата самовыкупа %s — в будущем.', $input->date->format('d.m.Y')));
            }
            $keys[$rowKey] = true;
            $dates[$input->date->format('Y-m-d')] = true;
        }
        // строки — в одном порядке у всех пакетов: встречные пакеты не ждут друг друга, а результат не зависит от порядка строк
        usort($inputs, static fn (SelfBuyoutInput $a, SelfBuyoutInput $b): int => strcmp($a->key(), $b->key()));
        $this->connection->transactional(function () use ($companyId, $inputs, $userId, $dates, $skus): void {
            $this->economics->invalidateDays($companyId, array_keys($dates));
            $existing = $this->selfBuyouts->lockExisting($companyId, $inputs);
            $before = $resolved = [];
            // сначала правки по id, затем строки с целью: иначе строка без цели или с новой ценой заняла бы их отметку
            $order = static fn (SelfBuyoutInput $input): int => null !== $input->id ? 0 : (null !== $input->purpose ? 1 : 2);
            $ordered = $inputs;
            usort($ordered, static fn (SelfBuyoutInput $a, SelfBuyoutInput $b): int => $order($a) <=> $order($b));
            foreach ($ordered as $input) {
                $marks = $existing[$input->dayKey()] ?? [];
                $input = $input->withPurpose($input->purpose ?? self::inheritedPurpose($input, $marks));
                if (\array_key_exists($input->key(), $before)) {
                    throw self::duplicate($input, $skus);
                }
                $old = self::replaced($input, $marks, $skus[$input->listingId]);
                $before[$input->key()] = $old;
                $resolved[] = $input;
                if (null === $old) {
                    continue;
                }
                if ($old->salePriceMinor !== $input->salePriceMinor || $old->purpose !== $input->purpose) {
                    $this->selfBuyouts->rekey($companyId, $old->id, $input->salePriceMinor, $input->purpose ?? SelfBuyoutPurpose::PROMOTION);
                }
                // следующая строка пакета не должна заменить эту же отметку
                $existing[$input->dayKey()] = array_values(array_filter($marks, static fn (SelfBuyoutState $mark): bool => $mark->id !== $old->id));
            }
            foreach ($resolved as $input) {
                // отметки, которые пакет не заменил: у товара за день либо все с ценой, либо все без неё
                foreach ($existing[$input->dayKey()] ?? [] as $mark) {
                    if ((null === $mark->salePriceMinor) !== (null === $input->salePriceMinor)) {
                        throw new InvalidSelfBuyoutException(sprintf(null === $input->salePriceMinor ? 'За %s у товара %s уже есть отметки с ценой продажи: укажите цену.' : 'За %s у товара %s есть отметка без цены продажи с другой целью: укажите цену и в ней.', $input->date->format('d.m.Y'), $skus[$input->listingId]));
                    }
                }
            }
            usort($resolved, static fn (SelfBuyoutInput $a, SelfBuyoutInput $b): int => strcmp($a->key(), $b->key()));
            $ids = $this->selfBuyouts->upsert($companyId, $resolved, $userId);
            $entries = [];
            foreach ($resolved as $input) {
                $change = SelfBuyoutAudit::change($before[$input->key()], $input);
                if (null !== $change) {
                    $entries[] = ['id' => $ids[$input->key()], ...$change];
                }
            }
            $this->audit->record($companyId, $entries, $userId);
        });
    }

    /**
     * Какую отметку товара за день заменяет строка; `null` — новая.
     *
     * @param list<SelfBuyoutState> $marks отметки товара за день, которые пакет ещё не заменил
     */
    private static function replaced(SelfBuyoutInput $input, array $marks, string $sku): ?SelfBuyoutState
    {
        $byId = $samePrice = $unpriced = null;
        foreach ($marks as $mark) {
            $byId = $mark->id === $input->id ? $mark : $byId;
            if ($mark->purpose === $input->purpose) {
                $samePrice = $mark->salePriceMinor === $input->salePriceMinor ? $mark : $samePrice;
                $unpriced = null === $mark->salePriceMinor ? $mark : $unpriced;
            }
        }
        if (null !== $input->id && null === $byId) {
            throw new SelfBuyoutNotFoundException();
        }
        if (null !== $byId && null !== $samePrice && $byId->id !== $samePrice->id) {
            throw new InvalidSelfBuyoutException(sprintf('За %s у товара %s уже есть отметка с такими ценой продажи и целью: измените её.', $input->date->format('d.m.Y'), $sku));
        }

        return $byId ?? $samePrice ?? $unpriced;
    }

    /**
     * Цель строки, в которой её не указали: у заменяемой отметки — прежняя, иначе «Продвижение». Прежний файл,
     * загруженный после смены цели, не заводит вторую отметку.
     *
     * @param list<SelfBuyoutState> $marks отметки товара за день, которые пакет ещё не заменил
     */
    private static function inheritedPurpose(SelfBuyoutInput $input, array $marks): SelfBuyoutPurpose
    {
        $byId = array_filter($marks, static fn (SelfBuyoutState $mark): bool => $mark->id === $input->id);
        $samePrice = array_filter($marks, static fn (SelfBuyoutState $mark): bool => $mark->salePriceMinor === $input->salePriceMinor);
        $unpriced = array_filter($marks, static fn (SelfBuyoutState $mark): bool => null === $mark->salePriceMinor);
        foreach ([$byId, $samePrice, $unpriced] as $candidates) {
            if ([] !== $candidates) {
                return 1 === \count($candidates) ? reset($candidates)->purpose : SelfBuyoutPurpose::PROMOTION;
            }
        }

        return SelfBuyoutPurpose::PROMOTION;
    }

    /** @param array<string, string> $skus */
    private static function duplicate(SelfBuyoutInput $input, array $skus): InvalidSelfBuyoutException
    {
        return new InvalidSelfBuyoutException(sprintf('Товар %s повторяется за %s: оставьте одну строку на товар, день, цену продажи и цель.', $skus[$input->listingId], $input->date->format('d.m.Y')));
    }
}
