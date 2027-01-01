<?php

declare(strict_types=1);

namespace App\MoySklad\Facade;

use App\MoySklad\Application\DTO\StoreSync;
use App\MoySklad\Infrastructure\Query\StoreBalanceQuery;
use App\MoySklad\Message\ValueStoreStocksMessage;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class MoySkladFacade
{
    public function __construct(private StoreBalanceQuery $query, private MessageBusInterface $bus, private LockFactory $locks)
    {
    }

    /** @return list<StoreSync> */
    public function balanceSync(string $companyId, string $date): array
    {
        return $this->query->sync($companyId, $date);
    }

    /** @return list<array{name:string,date:string,result:string,attempts:int,created_at:string}> */
    public function balanceHistory(string $companyId): array
    {
        return $this->query->history($companyId);
    }

    public function retryBalance(string $companyId, string $snapshot): bool
    {
        // На время до очередного автоматического подбора блокируем повторный клик со всех инстансов.
        $lock = $this->locks->createLock('store-retry:'.$companyId.':'.$snapshot, 1800, false);
        if (!$lock->acquire()) {
            return false;
        }
        $sent = false;
        try {
            foreach ($this->balanceSync($companyId, (new \DateTimeImmutable('today', new \DateTimeZone('Europe/Moscow')))->format('Y-m-d')) as $source) {
                if ($source->retryable && $source->snapshot === $snapshot) {
                    $this->bus->dispatch(new ValueStoreStocksMessage($companyId, $source->connection, $snapshot));
                    $sent = true;
                    break;
                }
            }

            return $sent;
        } finally {
            if (!$sent) {
                $lock->release();
            }
        }
    }
}
