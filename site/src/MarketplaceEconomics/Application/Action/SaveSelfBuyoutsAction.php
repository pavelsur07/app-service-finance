<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Application\Action;

use App\Marketplace\Facade\MarketplaceFacade;
use App\MarketplaceEconomics\Application\DTO\SelfBuyoutInput;
use App\MarketplaceEconomics\Exception\InvalidSelfBuyoutException;
use App\MarketplaceEconomics\Infrastructure\Query\EconomicsStore;
use App\MarketplaceEconomics\Infrastructure\Query\SelfBuyoutAudit;
use App\MarketplaceEconomics\Infrastructure\Query\SelfBuyoutStore;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\ClockInterface;
use Webmozart\Assert\Assert;

/**
 * Записать отметки самовыкупа пакетом (форма — одна, импорт файла — много): значение заменяет прежнее для
 * листинга и дня, повтор пакета ничего не меняет. Пакет целиком или ничего. Транзакцией владеет Action:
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
        $keys = $listingIds = $dates = [];
        foreach ($inputs as $input) {
            if (isset($keys[$input->key()])) {
                throw new InvalidSelfBuyoutException(sprintf('Товар повторяется за %s: оставьте одну строку на товар и день.', $input->date->format('d.m.Y')));
            }
            if ($input->date->format('Y-m-d') > $today) {
                throw new InvalidSelfBuyoutException(sprintf('Дата самовыкупа %s — в будущем.', $input->date->format('d.m.Y')));
            }
            $keys[$input->key()] = true;
            $listingIds[$input->listingId] = true;
            $dates[$input->date->format('Y-m-d')] = true;
        }
        $known = $this->marketplace->getListingsMetaByIds($companyId, array_keys($listingIds));
        if (\count(array_diff_key($listingIds, $known)) > 0) {
            throw new InvalidSelfBuyoutException('Товар не найден в компании.');
        }

        // строки отметок — в одном порядке у всех пакетов: встречные пакеты не ждут друг друга
        usort($inputs, static fn (SelfBuyoutInput $a, SelfBuyoutInput $b): int => strcmp($a->key(), $b->key()));
        $this->connection->transactional(function () use ($companyId, $inputs, $userId, $dates): void {
            $this->economics->invalidateDays($companyId, array_keys($dates));
            $before = $this->selfBuyouts->lockExisting($companyId, $inputs);
            $ids = $this->selfBuyouts->upsert($companyId, $inputs, $userId);
            $entries = [];
            foreach ($inputs as $input) {
                $change = SelfBuyoutAudit::change($before[$input->key()] ?? null, $input);
                if (null !== $change) {
                    $entries[] = ['id' => $ids[$input->key()], ...$change];
                }
            }
            $this->audit->record($companyId, $entries, $userId);
        });
    }
}
