<?php

declare(strict_types=1);

namespace App\OneC\Api\Response;

use App\Cash\Application\DTO\StatementLinkCandidate;
use App\OneC\Application\DTO\PackagePart;
use App\OneC\Application\DTO\PackageSummary;
use App\OneC\Entity\OneCBankAccount;
use App\OneC\Entity\OneCConnection;
use App\OneC\Entity\OneCOrganization;
use OpenApi\Attributes as OA;

/** Карточка подключения: состояние, справочники из рукопожатия и журнал последних пакетов. */
#[OA\Schema(
    schema: 'OneCConnectionCardResponse',
    required: ['connection', 'organizations', 'bank_accounts', 'money_accounts', 'packages'],
    properties: [
        new OA\Property(property: 'connection', required: ['status', 'status_label', 'stale', 'config_name', 'config_version', 'platform_version', 'processor_version', 'last_handshake_at', 'last_success_at'], properties: [
            new OA\Property(property: 'status', type: 'string', enum: ['pending', 'connected', 'error', 'disabled']),
            new OA\Property(property: 'status_label', type: 'string'),
            new OA\Property(property: 'stale', description: 'Подключено, но загрузок не было больше суток', type: 'boolean'),
            new OA\Property(property: 'config_name', type: 'string', nullable: true),
            new OA\Property(property: 'config_version', type: 'string', nullable: true),
            new OA\Property(property: 'platform_version', type: 'string', nullable: true),
            new OA\Property(property: 'processor_version', type: 'string', nullable: true),
            new OA\Property(property: 'last_handshake_at', type: 'string', format: 'date-time', nullable: true),
            new OA\Property(property: 'last_success_at', type: 'string', format: 'date-time', nullable: true),
        ], type: 'object'),
        new OA\Property(property: 'organizations', type: 'array', items: new OA\Items(
            required: ['id', 'name', 'inn', 'kpp', 'present', 'linked', 'export_allowed'],
            properties: [
                new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'name', type: 'string'),
                new OA\Property(property: 'inn', type: 'string', nullable: true),
                new OA\Property(property: 'kpp', type: 'string', nullable: true),
                new OA\Property(property: 'present', description: 'false — в 1С больше нет', type: 'boolean'),
                new OA\Property(property: 'linked', type: 'boolean'),
                new OA\Property(property: 'export_allowed', description: 'Разрешён приём документов организации', type: 'boolean'),
            ],
            type: 'object',
        )),
        new OA\Property(property: 'bank_accounts', type: 'array', items: new OA\Items(
            required: ['id', 'number', 'bank_name', 'currency', 'present', 'money_account_id', 'import_from'],
            properties: [
                new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'number', type: 'string'),
                new OA\Property(property: 'bank_name', type: 'string'),
                new OA\Property(property: 'currency', type: 'string'),
                new OA\Property(property: 'present', type: 'boolean'),
                new OA\Property(property: 'money_account_id', description: 'null — не привязан, выписка не загружается', type: 'string', format: 'uuid', nullable: true),
                new OA\Property(property: 'import_from', description: 'Операции раньше этой даты не создаются; null — без ограничения', type: 'string', format: 'date', nullable: true),
            ],
            type: 'object',
        )),
        new OA\Property(property: 'money_accounts', description: 'Активные денежные счета компании. Привязка доступна только при совпадении валют.', type: 'array', items: new OA\Items(
            required: ['id', 'name', 'currency', 'number', 'last_operation_date'],
            properties: [
                new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'name', type: 'string'),
                new OA\Property(property: 'currency', type: 'string'),
                new OA\Property(property: 'number', description: 'Только цифры номера', type: 'string', nullable: true),
                new OA\Property(property: 'last_operation_date', description: 'Последняя операция не из 1С, без будущих дат; null — таких нет', type: 'string', format: 'date', nullable: true),
            ],
            type: 'object',
        )),
        new OA\Property(property: 'packages', type: 'array', items: new OA\Items(
            required: ['package_id', 'kind', 'period_from', 'period_to', 'parts_total', 'parts_received', 'state', 'error', 'result', 'warnings', 'parts'],
            properties: [
                new OA\Property(property: 'package_id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'kind', type: 'string', enum: ['invoices', 'bank_statements']),
                new OA\Property(property: 'period_from', type: 'string', format: 'date'),
                new OA\Property(property: 'period_to', type: 'string', format: 'date'),
                new OA\Property(property: 'parts_total', type: 'integer'),
                new OA\Property(property: 'parts_received', type: 'integer'),
                new OA\Property(property: 'state', description: 'receiving — ждём остальные части, pending — результата ещё нет', type: 'string', enum: ['receiving', 'pending', 'processed', 'failed']),
                new OA\Property(property: 'error', type: 'string', nullable: true),
                new OA\Property(property: 'result', description: 'applied и cancelled — счета, created…unlinked — выписки', required: ['applied', 'cancelled', 'created', 'duplicates', 'skipped', 'unlinked', 'errors', 'closed_period', 'before_start'], properties: [
                    new OA\Property(property: 'applied', type: 'integer'),
                    new OA\Property(property: 'cancelled', type: 'integer'),
                    new OA\Property(property: 'created', type: 'integer'),
                    new OA\Property(property: 'duplicates', type: 'integer'),
                    new OA\Property(property: 'skipped', type: 'integer'),
                    new OA\Property(property: 'unlinked', type: 'integer'),
                    new OA\Property(property: 'errors', type: 'integer'),
                    new OA\Property(property: 'closed_period', description: 'Входит в errors: операции закрытого периода не созданы', type: 'integer'),
                    new OA\Property(property: 'before_start', description: 'Входит в skipped: операции раньше даты начала загрузки', type: 'integer'),
                ], type: 'object', nullable: true),
                new OA\Property(property: 'warnings', type: 'array', items: new OA\Items(type: 'string')),
                new OA\Property(property: 'parts', description: 'Первые части пакета для скачивания сырья', type: 'array', items: new OA\Items(
                    required: ['id', 'part', 'document_count', 'received_at'],
                    properties: [
                        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                        new OA\Property(property: 'part', type: 'integer'),
                        new OA\Property(property: 'document_count', type: 'integer'),
                        new OA\Property(property: 'received_at', type: 'string', format: 'date-time'),
                    ],
                    type: 'object',
                )),
            ],
            type: 'object',
        )),
    ],
)]
final readonly class OneCConnectionCardResponse
{
    private const COUNTERS = ['applied', 'cancelled', 'created', 'duplicates', 'skipped', 'unlinked', 'errors', 'closed_period', 'before_start'];

    /**
     * @param list<OneCOrganization> $organizations
     * @param list<OneCBankAccount> $banks
     * @param list<StatementLinkCandidate> $moneyAccounts
     * @param array<string, string> $lastOperationDates по id денежного счёта
     * @param list<PackageSummary> $packages
     */
    public function __construct(
        private OneCConnection $connection,
        private array $organizations,
        private array $banks,
        private array $moneyAccounts,
        private array $lastOperationDates,
        private array $packages,
        private \DateTimeImmutable $now,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $versions = $this->connection->versions;

        return [
            'connection' => [
                'status' => $this->connection->status,
                'status_label' => $this->connection->statusLabel(),
                'stale' => $this->connection->isStale($this->now),
                'config_name' => $versions['config_name'] ?? null,
                'config_version' => $versions['config_version'] ?? null,
                'platform_version' => $versions['platform_version'] ?? null,
                'processor_version' => $versions['processor_version'] ?? null,
                'last_handshake_at' => $this->connection->lastHandshakeAt?->format(\DATE_ATOM),
                'last_success_at' => $this->connection->lastSuccessAt?->format(\DATE_ATOM),
            ],
            'organizations' => array_map(static fn (OneCOrganization $item): array => [
                'id' => $item->guid,
                'name' => $item->name,
                'inn' => $item->inn,
                'kpp' => $item->kpp,
                'present' => $item->present,
                'linked' => $item->enabled,
                'export_allowed' => $item->exportAllowed,
            ], $this->organizations),
            'bank_accounts' => array_map(static fn (OneCBankAccount $item): array => [
                'id' => $item->guid,
                'number' => $item->number,
                'bank_name' => $item->bankName,
                'currency' => $item->currency,
                'present' => $item->present,
                'money_account_id' => $item->moneyAccountId,
                'import_from' => $item->importFrom?->format('Y-m-d'),
            ], $this->banks),
            'money_accounts' => array_map(fn (StatementLinkCandidate $item): array => [
                'id' => $item->moneyAccountId,
                'name' => $item->name,
                'currency' => $item->currency,
                'number' => $item->accountNumberDigits,
                'last_operation_date' => $this->lastOperationDates[$item->moneyAccountId] ?? null,
            ], $this->moneyAccounts),
            'packages' => array_map(static fn (PackageSummary $item): array => [
                'package_id' => $item->packageId,
                'kind' => $item->kind,
                'period_from' => $item->periodFrom,
                'period_to' => $item->periodTo,
                'parts_total' => $item->partsTotal,
                'parts_received' => $item->partsReceived,
                'state' => $item->state(),
                'error' => $item->error(),
                'result' => 'processed' === $item->state()
                    ? array_combine(self::COUNTERS, array_map(static fn (string $key): int => (int) ($item->result[$key] ?? 0), self::COUNTERS))
                    : null,
                'warnings' => $item->warnings,
                'parts' => array_map(static fn (PackagePart $part): array => [
                    'id' => $part->id,
                    'part' => $part->part,
                    'document_count' => $part->documentCount,
                    'received_at' => $part->receivedAt->format(\DATE_ATOM),
                ], $item->parts),
            ], $this->packages),
        ];
    }
}
