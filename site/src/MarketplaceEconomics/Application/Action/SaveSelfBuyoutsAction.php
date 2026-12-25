<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Application\Action;

use App\Marketplace\Facade\MarketplaceFacade;
use App\MarketplaceEconomics\Application\DTO\SelfBuyoutInput;
use App\MarketplaceEconomics\Application\DTO\SelfBuyoutState;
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
 * листинга, дня и цены продажи, повтор пакета ничего не меняет. За день у товара либо одна отметка без цены, либо
 * отметки с разными ценами: цена уточняет отметку без цены, а не добавляется к ней ({@see self::replaced()}). Пакет целиком или ничего. Транзакцией владеет Action:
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
            if (isset($keys[$input->key()])) {
                throw new InvalidSelfBuyoutException(sprintf('Товар %s повторяется за %s: оставьте одну строку на товар, день и цену продажи.', $skus[$input->listingId], $input->date->format('d.m.Y')));
            }
            $hasPrice = null !== $input->salePriceMinor;
            if (($priced[$input->dayKey()] ??= $hasPrice) !== $hasPrice) {
                throw new InvalidSelfBuyoutException(sprintf('Товар %s за %s указан и с ценой продажи, и без неё: укажите цену во всех строках.', $skus[$input->listingId], $input->date->format('d.m.Y')));
            }
            if ($input->date->format('Y-m-d') > $today) {
                throw new InvalidSelfBuyoutException(sprintf('Дата самовыкупа %s — в будущем.', $input->date->format('d.m.Y')));
            }
            $keys[$input->key()] = true;
            $dates[$input->date->format('Y-m-d')] = true;
        }
        // строки отметок — в одном порядке у всех пакетов: встречные пакеты не ждут друг друга
        usort($inputs, static fn (SelfBuyoutInput $a, SelfBuyoutInput $b): int => strcmp($a->key(), $b->key()));
        $this->connection->transactional(function () use ($companyId, $inputs, $userId, $dates, $skus): void {
            $this->economics->invalidateDays($companyId, array_keys($dates));
            $existing = $this->selfBuyouts->lockExisting($companyId, $inputs);
            $before = [];
            // сначала правки по id: иначе новая строка с ценой заняла бы их отметку без цены
            $edits = array_filter($inputs, static fn (SelfBuyoutInput $input): bool => null !== $input->id);
            foreach ([...$edits, ...array_filter($inputs, static fn (SelfBuyoutInput $input): bool => null === $input->id)] as $input) {
                $marks = $existing[$input->dayKey()] ?? [];
                $old = self::replaced($input, $marks, $skus[$input->listingId]);
                $before[$input->key()] = $old;
                if (null === $old) {
                    continue;
                }
                if ($old->salePriceMinor !== $input->salePriceMinor) {
                    $this->selfBuyouts->reprice($companyId, $old->id, $input->salePriceMinor);
                }
                // следующая строка пакета не должна заменить эту же отметку
                $existing[$input->dayKey()] = array_values(array_filter($marks, static fn (SelfBuyoutState $mark): bool => $mark->id !== $old->id));
            }
            $ids = $this->selfBuyouts->upsert($companyId, $inputs, $userId);
            $entries = [];
            foreach ($inputs as $input) {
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
            $samePrice = $mark->salePriceMinor === $input->salePriceMinor ? $mark : $samePrice;
            $unpriced = null === $mark->salePriceMinor ? $mark : $unpriced;
        }
        if (null !== $input->id && null === $byId) {
            throw new SelfBuyoutNotFoundException();
        }
        if (null !== $byId && null !== $samePrice && $byId->id !== $samePrice->id) {
            throw new InvalidSelfBuyoutException(sprintf('За %s у товара %s уже есть отметка с такой ценой продажи: измените её.', $input->date->format('d.m.Y'), $sku));
        }
        $old = $byId ?? $samePrice ?? $unpriced;
        if (null === $input->salePriceMinor && \count($marks) > (null === $old ? 0 : 1)) {
            throw new InvalidSelfBuyoutException(sprintf('За %s у товара %s уже есть отметки с ценой продажи: укажите цену.', $input->date->format('d.m.Y'), $sku));
        }

        return $old;
    }
}
