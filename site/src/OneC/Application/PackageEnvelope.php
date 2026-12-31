<?php

declare(strict_types=1);

namespace App\OneC\Application;

use App\OneC\Exception\OneCApiException;
use Ramsey\Uuid\Uuid;

/**
 * Оболочка части пакета. Документы v1 на этапе приёма не разбираются:
 * проверяется только, что это список не длиннее MAX_DOCUMENTS.
 */
final readonly class PackageEnvelope
{
    public const KIND_INVOICES = 'invoices';
    public const KIND_STATEMENTS = 'bank_statements';
    private const MAX_DOCUMENTS = 500;
    private const MAX_PARTS = 10000;
    private const MAX_ORGANIZATIONS = 1000;
    /** Скобки и запятые вне строк: 500 документов по ~100 полей с запасом. */
    private const MAX_JSON_ELEMENTS = 200000;

    /**
     * @param list<array<string,string>>|null $balances
     * @param list<mixed>                     $warnings
     * @param list<string>                    $organizationGuids отсортированы, в нижнем регистре
     */
    private function __construct(
        public string $packageId,
        public string $baseId,
        public string $kind,
        public string $processorVersion,
        public string $periodFrom,
        public string $periodTo,
        public bool $includeOpenOutsidePeriod,
        public int $part,
        public int $partsTotal,
        public \DateTimeImmutable $snapshotAt,
        public array $warnings,
        public int $documentCount,
        public array $organizationGuids,
        public ?array $balances,
        public bool $universal,
        public bool $reconcile,
        public ?bool $snapshotComplete,
    ) {
    }

    public static function parse(string $json, ?string $kind = null): self
    {
        if (JsonComplexity::exceeds($json, self::MAX_JSON_ELEMENTS)) {
            throw new OneCApiException(413, 'payload_too_large', 'Слишком много элементов JSON в части.');
        }
        try {
            $data = json_decode($json, false, 64, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw self::invalid('Некорректный JSON.');
        }
        if (!$data instanceof \stdClass) {
            throw self::invalid('Ожидается JSON-объект.');
        }
        if (property_exists($data, 'sync_mode') && (!\in_array($data->sync_mode, ['append_only', 'reconcile_v1'], true) || self::KIND_STATEMENTS !== ($kind ?? $data->kind ?? null))) {
            throw new OneCApiException(422, 'unsupported_sync_mode', 'Режим обмена не поддерживается.');
        }
        $reconcile = 'reconcile_v1' === ($data->sync_mode ?? null);
        if ($reconcile && !\is_bool($data->snapshot_complete ?? null)) {
            throw self::invalid('Для исправлений нужен признак snapshot_complete.');
        }
        if (!$reconcile && property_exists($data, 'snapshot_complete') && true !== $data->snapshot_complete) {
            throw self::invalid('Ожидается полный снимок.');
        }
        $universal = self::KIND_STATEMENTS === $kind && '2.0' === ($data->schema_version ?? null);
        if (!$universal && '2.0' === ($data->schema_version ?? null)) {
            throw self::invalid('Формат 2.0 доступен только на маршруте выписок.');
        }
        if ($universal) {
            if (property_exists($data, 'documents') || property_exists($data, 'balances') || property_exists($data, 'include_open_outside_period')) {
                throw self::invalid('Не смешивайте поля выписок v1 и 2.0.');
            }
            $balances = StatementV2::balances($data);
            $data->organization_guids = array_column($data->organizations, 'id');
            $data->base_id = $data->source->base_id;
            $data->processor_version = $data->source->processor_version;
            $data->period_from = $data->period->from;
            $data->period_to = $data->period->to;
            $data->documents = StatementV2::documents($data);
        }
        if (null !== $kind) {
            if (property_exists($data, 'kind') && $data->kind !== $kind) {
                throw self::invalid('Поле kind не соответствует адресу загрузки.');
            }
            if (self::KIND_INVOICES === $kind && property_exists($data, 'balances')) {
                throw self::invalid('Остатки передаются только с банковской выпиской.');
            }
            $data->kind = $kind;
        }
        if (!\in_array($data->kind ?? null, [self::KIND_INVOICES, self::KIND_STATEMENTS], true)) {
            throw self::invalid('Ожидается invoices или bank_statements.');
        }
        $processorVersion = $data->processor_version ?? null;
        if (!\is_string($processorVersion) || \strlen($processorVersion) > 255 || !preg_match('/^\d+(?:\.\d+)*$/D', $processorVersion)) {
            throw self::invalid('Версия обработки должна состоять из чисел, разделённых точками.');
        }
        $from = self::date($data->period_from ?? null);
        $to = self::date($data->period_to ?? null);
        if ($from > $to) {
            throw self::invalid('Начало периода позже конца.');
        }
        $part = $data->part ?? null;
        $total = $data->parts_total ?? null;
        if (!\is_int($part) || !\is_int($total) || $part < 1 || $part > $total || $total > self::MAX_PARTS) {
            throw self::invalid('Номер части — целое от 1 до parts_total, частей не больше 10 000.');
        }
        $snapshotAt = self::snapshotAt($data->snapshot_at ?? null);
        if (property_exists($data, 'include_open_outside_period') && !\is_bool($data->include_open_outside_period)) {
            throw self::invalid('include_open_outside_period — true или false.');
        }
        $warnings = $data->warnings ?? [];
        $documents = $data->documents ?? null;
        if (!\is_array($warnings) || !array_is_list($warnings) || !\is_array($documents) || !array_is_list($documents)) {
            throw self::invalid('warnings и documents — массивы.');
        }
        if (\count($documents) > self::MAX_DOCUMENTS) {
            throw self::invalid('В части не больше 500 документов.');
        }
        $organizationGuids = self::organizationGuids($data->organization_guids ?? null);

        return new self(
            self::uuid($data->package_id ?? null),
            self::uuid($data->base_id ?? null),
            $data->kind,
            $processorVersion,
            $from,
            $to,
            $data->include_open_outside_period ?? false,
            $part,
            $total,
            $snapshotAt,
            self::warnings($warnings),
            \count($documents),
            $organizationGuids,
            $balances ?? (self::KIND_STATEMENTS === $data->kind ? self::balances($data->balances ?? null) : null),
            $universal,
            $reconcile,
            $data->snapshot_complete ?? null,
        );
    }

    /**
     * @param list<mixed> $warnings
     *
     * @return list<mixed>
     */
    private static function warnings(array $warnings): array
    {
        $json = json_encode($warnings, \JSON_THROW_ON_ERROR);
        // PostgreSQL JSONB не хранит U+0000.
        if (str_contains($json, '\u0000')) {
            throw self::invalid('Предупреждения содержат нулевой символ.');
        }

        return json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
    }

    /** @return list<string> */
    private static function organizationGuids(mixed $value): array
    {
        if (!\is_array($value) || [] === $value || !array_is_list($value) || \count($value) > self::MAX_ORGANIZATIONS) {
            throw self::invalid('organization_guids — непустой массив GUID организаций, не больше 1000.');
        }
        $guids = [];
        foreach ($value as $guid) {
            if (!\is_string($guid) || !Uuid::isValid($guid)) {
                throw self::invalid('organization_guids: некорректный GUID организации.');
            }
            $guids[] = Uuid::fromString($guid)->toString();
        }
        if (\count(array_unique($guids)) !== \count($guids)) {
            throw self::invalid('organization_guids: GUID организаций не должны повторяться.');
        }
        sort($guids);

        return $guids;
    }

    /** @return list<array<string,string>> */
    private static function balances(mixed $value): array
    {
        if (!\is_array($value)) {
            throw self::invalid('Передайте остатки по счетам.');
        }
        $rows = [];
        foreach ($value as $row) {
            $id = self::uuid($row->bank_account_guid ?? null);
            if (isset($rows[$id])) {
                throw self::invalid('Остатки счёта переданы дважды.');
            }
            foreach (['opening', 'closing'] as $key) {
                if (!\is_string($row->$key ?? null) || !preg_match('/^-?[0-9]{1,16}(?:\.[0-9]{1,2}0*)?$/D', $row->$key)) {
                    throw self::invalid('Передайте остатки десятичными строками.');
                }
            }
            $rows[$id] = ['bank_account_guid' => $id, 'opening' => $row->opening, 'closing' => $row->closing];
        }
        ksort($rows);

        return array_values($rows);
    }

    private static function uuid(mixed $value): string
    {
        if (!\is_string($value) || !Uuid::isValid($value)) {
            throw self::invalid('Некорректный UUID пакета или базы.');
        }

        return Uuid::fromString($value)->toString();
    }

    private static function date(mixed $value): string
    {
        $date = \is_string($value) && 1 === preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if (false === $date || $date->format('Y-m-d') !== $value) {
            throw self::invalid('Дата периода — в формате ГГГГ-ММ-ДД.');
        }

        return $value;
    }

    /** RFC 3339 со смещением, до секунды; хранится в UTC. */
    private static function snapshotAt(mixed $value): \DateTimeImmutable
    {
        $date = \is_string($value) && 1 === preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/D', $value)
            ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $value) : false;
        if (false === $date || $date->format('Y-m-d\TH:i:s') !== substr($value, 0, 19)) {
            throw self::invalid('snapshot_at — время начала чтения в формате ГГГГ-ММ-ДДTчч:мм:сс+чч:мм.');
        }

        return $date->setTimezone(new \DateTimeZone('UTC'));
    }

    private static function invalid(string $message): OneCApiException
    {
        return new OneCApiException(422, 'invalid_package', $message);
    }
}
