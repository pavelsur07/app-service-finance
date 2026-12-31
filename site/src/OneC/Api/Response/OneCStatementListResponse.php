<?php

declare(strict_types=1);

namespace App\OneC\Api\Response;

use App\OneC\Application\DTO\PackageSummary;
use App\OneC\Entity\OneCBankAccount;
use OpenApi\Attributes as OA;

/** Последние выгрузки выписок: результат загрузки и сверка остатков 1С с ДДС на дату импорта. */
#[OA\Schema(
    schema: 'OneCStatementListResponse',
    required: ['items'],
    properties: [
        new OA\Property(property: 'items', type: 'array', items: new OA\Items(
            required: ['package_id', 'period_from', 'period_to', 'state', 'error', 'result', 'accounts'],
            properties: [
                new OA\Property(property: 'package_id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'period_from', type: 'string', format: 'date'),
                new OA\Property(property: 'period_to', type: 'string', format: 'date'),
                new OA\Property(property: 'state', description: 'receiving — ждём остальные части, pending — результата ещё нет', type: 'string', enum: ['receiving', 'pending', 'processed', 'failed']),
                new OA\Property(property: 'error', type: 'string', nullable: true),
                new OA\Property(property: 'result', required: ['created', 'duplicates', 'skipped', 'unlinked', 'errors'], properties: [
                    new OA\Property(property: 'created', type: 'integer'),
                    new OA\Property(property: 'duplicates', type: 'integer'),
                    new OA\Property(property: 'skipped', type: 'integer'),
                    new OA\Property(property: 'unlinked', type: 'integer'),
                    new OA\Property(property: 'errors', type: 'integer'),
                ], type: 'object', nullable: true),
                new OA\Property(property: 'accounts', type: 'array', items: new OA\Items(
                    required: ['id', 'number', 'currency', 'onec_opening', 'onec_closing', 'dds_opening', 'dds_closing', 'delta_opening', 'delta_closing', 'reconciled', 'money_account_id'],
                    properties: [
                        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                        new OA\Property(property: 'number', type: 'string', nullable: true),
                        new OA\Property(property: 'currency', type: 'string', nullable: true),
                        new OA\Property(property: 'onec_incoming', type: 'string', nullable: true),
                        new OA\Property(property: 'onec_outgoing', type: 'string', nullable: true),
                        new OA\Property(property: 'dds_incoming', type: 'string', nullable: true),
                        new OA\Property(property: 'dds_outgoing', type: 'string', nullable: true),
                        new OA\Property(property: 'onec_opening', type: 'string'),
                        new OA\Property(property: 'onec_closing', type: 'string'),
                        new OA\Property(property: 'dds_opening', type: 'string', nullable: true),
                        new OA\Property(property: 'dds_closing', type: 'string', nullable: true),
                        new OA\Property(property: 'delta_opening', description: 'Остаток 1С минус остаток ДДС', type: 'string', nullable: true),
                        new OA\Property(property: 'delta_closing', type: 'string', nullable: true),
                        new OA\Property(property: 'reconciled', description: 'false — счёт ещё не сверялся', type: 'boolean'),
                        new OA\Property(property: 'money_account_id', description: 'null — счёт без привязки', type: 'string', format: 'uuid', nullable: true),
                    ],
                    type: 'object',
                )),
            ],
            type: 'object',
        )),
    ],
)]
final readonly class OneCStatementListResponse
{
    /**
     * @param list<PackageSummary>  $packages
     * @param list<OneCBankAccount> $banks
     */
    public function __construct(private array $packages, private array $banks)
    {
    }

    /** @return array{items: list<array<string, mixed>>} */
    public function toArray(): array
    {
        $banks = [];
        foreach ($this->banks as $bank) {
            $banks[$bank->guid] = $bank;
        }

        return ['items' => array_map(static function (PackageSummary $package) use ($banks): array {
            $result = $package->result;
            $state = $package->state();
            $accounts = [];
            foreach ($package->balances as $guid => $balance) {
                $local = $result['reconciliation'][$guid] ?? null;
                $accounts[] = (isset($balance['incoming']) ? [
                    'onec_incoming' => $balance['incoming'], 'onec_outgoing' => $balance['outgoing'],
                    'dds_incoming' => $local['incoming'] ?? null, 'dds_outgoing' => $local['outgoing'] ?? null,
                ] : []) + [
                    'id' => $guid,
                    'number' => ($banks[$guid] ?? null)?->number,
                    'currency' => ($banks[$guid] ?? null)?->currency,
                    'onec_opening' => $balance['opening'],
                    'onec_closing' => $balance['closing'],
                    'dds_opening' => $local['opening'] ?? null,
                    'dds_closing' => $local['closing'] ?? null,
                    'delta_opening' => $local['opening_delta'] ?? null,
                    'delta_closing' => $local['closing_delta'] ?? null,
                    'reconciled' => null !== $local,
                    'money_account_id' => $local['money_account_id'] ?? null,
                ];
            }

            return [
                'package_id' => $package->packageId,
                'period_from' => $package->periodFrom,
                'period_to' => $package->periodTo,
                'state' => $state,
                'error' => $package->error(),
                'result' => 'processed' === $state ? [
                    'created' => $result['created'] ?? 0,
                    'duplicates' => $result['duplicates'] ?? 0,
                    'skipped' => $result['skipped'] ?? 0,
                    'unlinked' => $result['unlinked'] ?? 0,
                    'errors' => $result['errors'] ?? 0,
                ] : null,
                'accounts' => $accounts,
            ];
        }, $this->packages)];
    }
}
