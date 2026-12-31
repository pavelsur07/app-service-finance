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
    required: ['connection', 'organizations', 'bank_accounts', 'money_accounts', 'packages', 'discrepancies', 'can_cancel', 'exchange'],
    properties: [
        new OA\Property(property: 'exchange', type: 'array', items: new OA\Items(
            required: ['organization_guid', 'kind', 'enabled', 'overdue', 'package_id', 'period_from', 'period_to', 'success', 'success_at'],
            properties: [
                new OA\Property(property: 'organization_guid', type: 'string'),
                new OA\Property(property: 'kind', type: 'string'),
                new OA\Property(property: 'enabled', type: 'boolean'),
                new OA\Property(property: 'overdue', type: 'boolean'),
                new OA\Property(property: 'package_id', type: 'string', nullable: true),
                new OA\Property(property: 'period_from', type: 'string', nullable: true),
                new OA\Property(property: 'period_to', type: 'string', nullable: true),
                new OA\Property(property: 'success', type: 'boolean', nullable: true),
                new OA\Property(property: 'success_at', type: 'string', nullable: true),
            ], type: 'object')),
        new OA\Property(property: 'can_cancel', type: 'boolean'),
        new OA\Property(property: 'discrepancies', type: 'array', items: new OA\Items(
            required: ['state', 'reversible', 'guid', 'organization_guid', 'package_id', 'issue', 'source_date', 'amount', 'currency', 'direction', 'active', 'bank', 'base_amount', 'base_date', 'current_version', 'current_amount', 'current_date', 'current_currency', 'current_direction', 'current_account'],
            properties: [
                new OA\Property(property: 'guid', type: 'string'),
                new OA\Property(property: 'organization_guid', type: 'string'),
                new OA\Property(property: 'package_id', type: 'string'),
                new OA\Property(property: 'state', type: 'string'),
                new OA\Property(property: 'reversible', type: 'boolean'),
                new OA\Property(property: 'issue', type: 'string'),
                new OA\Property(property: 'source_date', type: 'string'),
                new OA\Property(property: 'amount', type: 'string'),
                new OA\Property(property: 'currency', type: 'string'),
                new OA\Property(property: 'active', type: 'boolean'),
                new OA\Property(property: 'direction', type: 'string'),
                new OA\Property(property: 'bank', type: 'string'),
                new OA\Property(property: 'base_amount', type: 'string', nullable: true),
                new OA\Property(property: 'base_date', type: 'string', nullable: true),
                new OA\Property(property: 'current_version', type: 'string'),
                new OA\Property(property: 'current_amount', type: 'string', nullable: true),
                new OA\Property(property: 'current_date', type: 'string', nullable: true),
                new OA\Property(property: 'current_currency', type: 'string', nullable: true),
                new OA\Property(property: 'current_direction', type: 'string', nullable: true),
                new OA\Property(property: 'current_account', type: 'string', nullable: true),
            ], type: 'object')),
        new OA\Property(property: 'connection', required: ['status', 'status_label', 'stale', 'config_name', 'config_version', 'platform_version', 'processor_version', 'last_handshake_at', 'last_success_at', 'last_applied_at', 'reconcile_enabled'], properties: [
            new OA\Property(property: 'status', type: 'string', enum: ['pending', 'connected', 'error', 'disabled']),
            new OA\Property(property: 'status_label', type: 'string'),
            new OA\Property(property: 'stale', description: 'Подключено, но загрузок не было больше суток', type: 'boolean'),
            new OA\Property(property: 'config_name', type: 'string', nullable: true),
            new OA\Property(property: 'config_version', type: 'string', nullable: true),
            new OA\Property(property: 'platform_version', type: 'string', nullable: true),
            new OA\Property(property: 'processor_version', type: 'string', nullable: true),
            new OA\Property(property: 'last_handshake_at', type: 'string', format: 'date-time', nullable: true),
            new OA\Property(property: 'last_applied_at', type: 'string', format: 'date-time', nullable: true),
            new OA\Property(property: 'reconcile_enabled', type: 'boolean'),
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
            required: ['id', 'number', 'bank_name', 'currency', 'present', 'money_account_id'],
            properties: [
                new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'number', type: 'string'),
                new OA\Property(property: 'bank_name', type: 'string'),
                new OA\Property(property: 'currency', type: 'string'),
                new OA\Property(property: 'present', type: 'boolean'),
                new OA\Property(property: 'money_account_id', description: 'null — не привязан, выписка не загружается', type: 'string', format: 'uuid', nullable: true),
            ],
            type: 'object',
        )),
        new OA\Property(property: 'money_accounts', description: 'Активные денежные счета в валютах банковских счетов', type: 'array', items: new OA\Items(
            required: ['id', 'name', 'currency', 'number'],
            properties: [
                new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'name', type: 'string'),
                new OA\Property(property: 'currency', type: 'string'),
                new OA\Property(property: 'number', description: 'Только цифры номера', type: 'string', nullable: true),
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
                new OA\Property(property: 'result', description: 'applied и cancelled — счета, created…unlinked — выписки', required: ['applied', 'cancelled', 'created', 'duplicates', 'skipped', 'unlinked', 'errors'], properties: [
                    new OA\Property(property: 'applied', type: 'integer'),
                    new OA\Property(property: 'cancelled', type: 'integer'),
                    new OA\Property(property: 'created', type: 'integer'),
                    new OA\Property(property: 'duplicates', type: 'integer'),
                    new OA\Property(property: 'skipped', type: 'integer'),
                    new OA\Property(property: 'unlinked', type: 'integer'),
                    new OA\Property(property: 'updated', type: 'integer'),
                    new OA\Property(property: 'deactivated', type: 'integer'),
                    new OA\Property(property: 'restored', type: 'integer'),
                    new OA\Property(property: 'stale', type: 'integer'),
                    new OA\Property(property: 'conflicts', type: 'integer'),
                    new OA\Property(property: 'missing', type: 'integer'),
                    new OA\Property(property: 'matched', type: 'integer'),
                    new OA\Property(property: 'errors', type: 'integer'),
                ], type: 'object', nullable: true),
                new OA\Property(property: 'last_issue', type: 'string', nullable: true),
                new OA\Property(property: 'scopes', type: 'array', items: new OA\Items(
                    required: ['organization', 'success', 'applied', 'created', 'updated', 'errors', 'unlinked', 'missing', 'stale'],
                    properties: [
                        new OA\Property(property: 'organization', type: 'string'),
                        new OA\Property(property: 'success', type: 'boolean'),
                        new OA\Property(property: 'applied', type: 'integer'),
                        new OA\Property(property: 'created', type: 'integer'),
                        new OA\Property(property: 'updated', type: 'integer'),
                        new OA\Property(property: 'errors', type: 'integer'),
                        new OA\Property(property: 'unlinked', type: 'integer'),
                        new OA\Property(property: 'missing', type: 'integer'),
                        new OA\Property(property: 'stale', type: 'integer'),
                    ], type: 'object')),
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
    private const COUNTERS = ['applied', 'cancelled', 'created', 'duplicates', 'skipped', 'unlinked', 'errors', 'updated', 'deactivated', 'restored', 'stale', 'conflicts', 'missing', 'matched'];

    /**
     * @param list<OneCOrganization> $organizations
     * @param list<OneCBankAccount> $banks
     * @param list<StatementLinkCandidate> $moneyAccounts
     * @param list<array<string,mixed>> $discrepancies
     * @param list<array<string,mixed>> $exchange
     * @param list<PackageSummary> $packages
     */
    public function __construct(
        private OneCConnection $connection,
        private array $organizations,
        private array $banks,
        private array $moneyAccounts,
        private array $packages,
        private \DateTimeImmutable $now,
        private array $discrepancies,
        private bool $canCancel,
        private array $exchange,
    ) {
    }

    /** @return list<array<string,mixed>> */
    private static function scopes(PackageSummary $item): array
    {
        $rows = [];
        foreach ($item->result['scopes'] ?? [] as $org => $counts) {
            $row = ['organization' => $org, 'success' => $counts['success'] ?? false];
            foreach (['applied', 'created', 'updated', 'errors', 'unlinked', 'missing', 'stale'] as $key) {
                $row[$key] = $counts[$key] ?? 0;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $versions = $this->connection->versions;
        // A concurrent receipt can hold the connection row during projection.
        $applied = $this->connection->lastAppliedAt;
        foreach ($this->exchange as $scope) {
            if (null !== $scope['success_at']) {
                $success = new \DateTimeImmutable($scope['success_at']);
                if (null === $applied || $success > $applied) {
                    $applied = $success;
                }
            }
        }

        return [
            'discrepancies' => $this->discrepancies,
            'exchange' => $this->exchange,
            'can_cancel' => $this->canCancel,
            'connection' => [
                'status' => $this->connection->status,
                'status_label' => $this->connection->statusLabel(),
                'stale' => $this->connection->isStale($this->now),
                'config_name' => $versions['config_name'] ?? null,
                'config_version' => $versions['config_version'] ?? null,
                'platform_version' => $versions['platform_version'] ?? null,
                'processor_version' => $versions['processor_version'] ?? null,
                'last_handshake_at' => $this->connection->lastHandshakeAt?->format(\DATE_ATOM),
                'reconcile_enabled' => $this->connection->reconcileEnabled,
                'last_applied_at' => $applied?->format(\DATE_ATOM),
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
            ], $this->banks),
            'money_accounts' => array_map(static fn (StatementLinkCandidate $item): array => [
                'id' => $item->moneyAccountId,
                'name' => $item->name,
                'currency' => $item->currency,
                'number' => $item->accountNumberDigits,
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
                'last_issue' => $item->result['code'] ?? $item->result['issues'][0]['code'] ?? null,
                'scopes' => self::scopes($item),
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
