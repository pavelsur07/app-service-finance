<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Api\Response;

use App\MarketplaceEconomics\Application\DTO\SelfBuyoutListing;
use App\Shared\Domain\ValueObject\Money;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'SelfBuyoutHistoryResponse',
    required: ['id', 'at', 'action', 'actor', 'listing_id', 'listing', 'date', 'quantity', 'agent_fee', 'goods_returned', 'sale_price', 'purpose'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'at', description: 'Когда изменено', type: 'string', format: 'date-time'),
        new OA\Property(property: 'action', type: 'string', enum: ['create', 'update', 'delete']),
        new OA\Property(property: 'actor', description: 'Кто изменил: e-mail участника; не участник компании или система — null', type: 'string', nullable: true),
        new OA\Property(property: 'listing_id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'listing', description: 'Товар; удалён из каталога — null', nullable: true, oneOf: [new OA\Schema(ref: new Model(type: SelfBuyoutListingResponse::class))]),
        new OA\Property(property: 'date', description: 'Дата самовыкупа', type: 'string', format: 'date'),
        new OA\Property(property: 'quantity', description: 'Штук: было и стало; не менялось — null', type: 'object', nullable: true, required: ['before', 'after'], properties: [
            new OA\Property(property: 'before', type: 'integer', nullable: true),
            new OA\Property(property: 'after', type: 'integer', nullable: true),
        ]),
        new OA\Property(property: 'agent_fee', description: 'Вознаграждение агента, ₽: было и стало; не менялось — null', type: 'object', nullable: true, required: ['before', 'after'], properties: [
            new OA\Property(property: 'before', type: 'string', nullable: true),
            new OA\Property(property: 'after', type: 'string', nullable: true),
        ]),
        new OA\Property(property: 'goods_returned', description: 'Товар вернулся: было и стало; не менялось — null', type: 'object', nullable: true, required: ['before', 'after'], properties: [
            new OA\Property(property: 'before', type: 'boolean', nullable: true),
            new OA\Property(property: 'after', type: 'boolean', nullable: true),
        ]),
        new OA\Property(property: 'sale_price', description: 'Цена продажи, ₽: было и стало; не менялась или не указана — null', type: 'object', nullable: true, required: ['before', 'after'], properties: [
            new OA\Property(property: 'before', type: 'string', nullable: true),
            new OA\Property(property: 'after', type: 'string', nullable: true),
        ]),
        new OA\Property(property: 'purpose', description: 'Цель: было и стало; не менялась или запись до появления цели — null', type: 'object', nullable: true, required: ['before', 'after'], properties: [
            new OA\Property(property: 'before', type: 'string', enum: ['promotion', 'goods_return'], nullable: true),
            new OA\Property(property: 'after', type: 'string', enum: ['promotion', 'goods_return'], nullable: true),
        ]),
    ],
)]
final readonly class SelfBuyoutHistoryResponse
{
    /**
     * @param array{id: string, entity_id: string, action: string, diff: ?string, actor_user_id: ?string, created_at: string} $row      строка {@see \App\MarketplaceEconomics\Infrastructure\Query\SelfBuyoutAudit::historyQuery()}
     * @param array<string, SelfBuyoutListing>                                                                                $listings
     * @param array<string, string>                                                                                           $actors   id пользователя => подпись
     */
    public function __construct(private array $row, private array $listings, private array $actors)
    {
    }

    /** Товар записи: у удаления — прежний, иначе — новый. */
    public static function listingId(?string $diff): ?string
    {
        $pair = self::diff($diff)['listing_id'] ?? [null, null];

        return \is_string($pair[1] ?? null) ? $pair[1] : (\is_string($pair[0] ?? null) ? $pair[0] : null);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $diff = self::diff($this->row['diff']);
        $listingId = (string) self::listingId($this->row['diff']);
        $date = $diff['buyout_date'] ?? [null, null];
        $rub = static fn (mixed $minor): ?string => \is_int($minor) ? Money::fromMinor($minor, 'RUB')->toDecimalString() : null;

        return [
            'id' => $this->row['id'],
            'at' => (new \DateTimeImmutable($this->row['created_at']))->format(\DATE_ATOM),
            'action' => strtolower($this->row['action']),
            'actor' => null === $this->row['actor_user_id'] ? null : ($this->actors[$this->row['actor_user_id']] ?? null),
            'listing_id' => $listingId,
            'listing' => isset($this->listings[$listingId]) ? (new SelfBuyoutListingResponse($this->listings[$listingId]))->toArray() : null,
            'date' => (string) ($date[1] ?? $date[0]),
            'quantity' => self::pair($diff['quantity'] ?? null, static fn (mixed $v): ?int => \is_int($v) ? $v : null),
            'agent_fee' => self::pair($diff['agent_fee_minor'] ?? null, $rub),
            'goods_returned' => self::pair($diff['goods_returned'] ?? null, static fn (mixed $v): ?bool => \is_bool($v) ? $v : null),
            'sale_price' => self::pair($diff['sale_price_minor'] ?? null, $rub),
            'purpose' => self::pair($diff['purpose'] ?? null, static fn (mixed $v): ?string => \is_string($v) ? $v : null),
        ];
    }

    /** @return array<string, array<int, mixed>> */
    private static function diff(?string $json): array
    {
        $diff = null === $json ? [] : json_decode($json, true, 16, \JSON_THROW_ON_ERROR);

        return \is_array($diff) ? array_filter($diff, \is_array(...)) : [];
    }

    /**
     * @param array<int, mixed>|null $pair
     *
     * @return array{before: mixed, after: mixed}|null
     */
    private static function pair(?array $pair, \Closure $cast): ?array
    {
        return null === $pair ? null : ['before' => $cast($pair[0] ?? null), 'after' => $cast($pair[1] ?? null)];
    }
}
