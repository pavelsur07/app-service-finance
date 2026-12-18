<?php

declare(strict_types=1);

namespace App\Marketplace\Enum;

use App\Marketplace\Entity\MarketplaceConnection;

/**
 * Состояние подключения для кабинета: один статус вместо трёх флагов
 * (`authStatus`, `isActive`, `lastSyncError`). Порядок проверок — по
 * действию, которое нужно от пользователя: отвергнутый ключ надо обновить
 * даже у выключенного подключения.
 */
enum MarketplaceConnectionState: string
{
    case KEY_REJECTED = 'key_rejected';
    case FAILED = 'failed';
    case DISABLED = 'disabled';
    case LOADING = 'loading';
    case ACTIVE = 'active';

    public static function of(MarketplaceConnection $connection): self
    {
        if ($connection->getAuthStatus()->isFailed()) {
            return self::KEY_REJECTED;
        }

        if (!$connection->isActive()) {
            return null === $connection->getLastSyncError() || '' === $connection->getLastSyncError()
                ? self::DISABLED
                : self::FAILED;
        }

        // Performance не ведёт lastSyncAt: «первичной загрузки» у него нет.
        if (MarketplaceConnectionType::SELLER === $connection->getConnectionType() && null === $connection->getLastSyncAt()) {
            return self::LOADING;
        }

        return self::ACTIVE;
    }

    public function label(): string
    {
        return match ($this) {
            self::KEY_REJECTED => 'Ключ не принимается',
            self::FAILED => 'Ошибка подключения',
            self::DISABLED => 'Выключено',
            self::LOADING => 'Первичная загрузка',
            self::ACTIVE => 'Работает',
        };
    }

    /** Вариант Tabler: `bg-{tone}-lt`, `text-{tone}`. */
    public function tone(): string
    {
        return match ($this) {
            self::KEY_REJECTED, self::FAILED => 'danger',
            self::DISABLED => 'secondary',
            self::LOADING => 'warning',
            self::ACTIVE => 'success',
        };
    }

    /** Ручной запуск по мёртвому или выключенному подключению заведомо упадёт. */
    public function allowsManualSync(): bool
    {
        return self::ACTIVE === $this || self::LOADING === $this;
    }
}
