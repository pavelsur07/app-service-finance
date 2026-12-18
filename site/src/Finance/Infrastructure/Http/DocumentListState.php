<?php

declare(strict_types=1);

namespace App\Finance\Infrastructure\Http;

use Predis\Client;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Последний вид списка раздела «Документы ОПиУ»: вкладка, фильтры, страница.
 *
 * Источник правды — адрес списка: фильтры приходят из строки запроса, ссылкой можно
 * поделиться, F5 и «Назад» работают. Сессия только помнит последний открытый адрес,
 * чтобы входы в раздел (меню, хлебные крошки, «Отмена», переход после сохранения)
 * вели не на сброшенный журнал, а туда, где пользователь его оставил. Сам список
 * сессию не читает: «Сбросить всё» по-прежнему даёт пустой журнал.
 *
 * Состояние хранится в Redis отдельно от содержимого PHP-сессии: параллельные API
 * запросы могут завершаться в произвольном порядке. Атомарно учитываем время начала
 * запроса, чтобы поздний ответ старого фильтра не перезаписал последний адрес.
 * Ключ привязан к сессии, пользователю и компании. Старое состояние в сессии
 * читается при первом входе после обновления приложения.
 */
final readonly class DocumentListState
{
    /** Вкладки, которые помнятся; у «Удалённых» фильтров нет. */
    public const ROUTES = ['document_index', 'document_operation_index'];

    /** Параметры списка, см. DocumentListDTO::fromQuery(); прочее из адреса не сохраняется. */
    private const KEYS = [
        'page', 'limit', 'dateFrom', 'dateTo', 'type', 'status', 'number', 'counterpartyId', 'q',
        'projectDirection', 'responsibilityCenter', 'direction', 'category', 'includeChildren', 'amountFrom', 'amountTo',
    ];

    /** Длиннее значения поля поиска не бывают; ограничение держит сессию маленькой. */
    private const MAX_VALUE_LENGTH = 255;

    /** Срок хранения как у RedisSessionHandler (14 дней). */
    private const TTL_SECONDS = 1209600;

    private const REMEMBER_SCRIPT = <<<'LUA'
        local savedOrder = redis.call('HGET', KEYS[1], 'order')
        if savedOrder and tonumber(savedOrder) >= tonumber(ARGV[1]) then
            return 0
        end
        redis.call('HSET', KEYS[1], 'order', ARGV[1], 'payload', ARGV[2])
        redis.call('EXPIRE', KEYS[1], ARGV[3])
        return 1
        LUA;

    public function __construct(
        private RequestStack $requestStack,
        private Security $security,
        #[Autowire(service: 'session.redis')]
        private Client $redis,
    ) {
    }

    /**
     * @param InputBag<string> $query
     */
    public function remember(string $companyId, string $route, InputBag $query): void
    {
        $params = [];
        foreach (self::KEYS as $key) {
            $value = $query->all()[$key] ?? null;
            if (\is_string($value) && '' !== trim($value) && mb_check_encoding($value, 'UTF-8') && mb_strlen($value) <= self::MAX_VALUE_LENGTH) {
                $params[$key] = $value;
            }
        }

        $start = $this->requestStack->getMainRequest()?->server->get('REQUEST_TIME_FLOAT');
        $order = \is_numeric($start) ? (float) $start : microtime(true);
        $this->redis->eval(
            self::REMEMBER_SCRIPT,
            1,
            $this->redisKey($companyId),
            sprintf('%.6F', $order),
            json_encode(['route' => $route, 'query' => $params], \JSON_THROW_ON_ERROR),
            (string) self::TTL_SECONDS,
        );
    }

    /**
     * @return array{route: string, query: array<string, string>}
     */
    public function recall(string $companyId): array
    {
        $payload = $this->redis->hget($this->redisKey($companyId), 'payload');
        $saved = \is_string($payload)
            ? json_decode($payload, true)
            : $this->requestStack->getSession()->get($this->sessionKey($companyId));
        $route = \is_array($saved) ? ($saved['route'] ?? null) : null;
        $savedQuery = \is_array($saved) ? ($saved['query'] ?? null) : null;
        if (!\is_string($route) || !\in_array($route, self::ROUTES, true) || !\is_array($savedQuery)) {
            return ['route' => self::ROUTES[0], 'query' => []];
        }

        $query = [];
        foreach (self::KEYS as $key) {
            if (\is_string($savedQuery[$key] ?? null)) {
                $query[$key] = $savedQuery[$key];
            }
        }

        return ['route' => $route, 'query' => $query];
    }

    private function redisKey(string $companyId): string
    {
        return 'finance.document_list:'.hash('sha256', implode("\0", [
            $this->requestStack->getSession()->getId(),
            $this->security->getUser()?->getUserIdentifier() ?? '',
            $companyId,
        ]));
    }

    private function sessionKey(string $companyId): string
    {
        return 'finance.document_list.'.$this->security->getUser()?->getUserIdentifier().'.'.$companyId;
    }
}
