<?php

declare(strict_types=1);

namespace App\OneC\Application;

use Ramsey\Uuid\Uuid;

final readonly class HandshakeSnapshot
{
    /**
     * @param array<string, string> $versions
     * @param list<array{guid: string, name: string, inn: ?string, kpp: ?string, bank_accounts?: list<array<string,string>>}> $organizations
     */
    private function __construct(public string $baseId, public array $versions, public array $organizations)
    {
    }

    public static function parse(string $json): self
    {
        self::limitStructure($json);
        $data = json_decode($json, false, 64, \JSON_THROW_ON_ERROR);
        if (!$data instanceof \stdClass || !\is_array($data->organizations ?? null)) {
            throw new \InvalidArgumentException('Передайте полный список организаций.');
        }
        $baseId = self::uuid($data->base_id ?? null);
        $versions = [];
        if (property_exists($data, 'statement_schema_version')) {
            if ('2.0' !== $data->statement_schema_version) {
                throw new \InvalidArgumentException('Неизвестная версия выписок.');
            }
            $versions['statement_schema_version'] = '2.0';
        }
        foreach (['config_name', 'config_version', 'platform_version', 'processor_version'] as $key) {
            $versions[$key] = self::text($data->{$key} ?? null);
            if ('config_name' !== $key && !preg_match('/^\d+(?:\.\d+)*$/D', $versions[$key])) {
                throw new \InvalidArgumentException('Версия должна состоять из чисел, разделённых точками.');
            }
        }
        if (isset($data->config_synonym)) {
            $versions['config_synonym'] = self::text($data->config_synonym);
        }
        $organizations = [];
        $seen = [];
        foreach ($data->organizations as $row) {
            if (!$row instanceof \stdClass) {
                throw new \InvalidArgumentException('Некорректная запись организации.');
            }
            $guid = self::uuid($row->guid ?? null);
            if (isset($organizations[$guid])) {
                throw new \InvalidArgumentException('GUID организации повторяется.');
            }
            $inn = self::taxId($row->inn ?? null, '/^(?:\d{10}|\d{12})$/D');
            $organization = [
                'guid' => $guid,
                'name' => self::text($row->name ?? null),
                'inn' => null !== $inn && 10 === \strlen($inn) ? $inn : null,
                'kpp' => self::taxId($row->kpp ?? null, '/^\d{4}[0-9A-Z]{2}\d{3}$/D'),
            ];
            if (!property_exists($row, 'bank_accounts')) {
                $organizations[$guid] = $organization;
                continue;
            }
            if (!\is_array($row->bank_accounts)) {
                throw new \InvalidArgumentException('Ожидается список банковских счетов.');
            }
            $accounts = [];
            foreach ($row->bank_accounts as $account) {
                if (!$account instanceof \stdClass) {
                    throw new \InvalidArgumentException('Некорректная запись банковского счёта.');
                }
                $id = self::uuid($account->guid ?? null);
                $number = self::text($account->number ?? null);
                $bik = self::text($account->bik ?? null);
                $currency = self::text($account->currency ?? null);
                if (isset($seen[$id]) || !preg_match('/^[0-9]{20}$/D', $number) || !preg_match('/^[0-9]{9}$/D', $bik) || !preg_match('/^[A-Z]{3}$/D', $currency)) {
                    throw new \InvalidArgumentException('Повтор GUID или некорректные реквизиты банковского счёта.');
                }
                $seen[$id] = true;
                $accounts[] = [
                    'guid' => $id, 'number' => $number, 'bik' => $bik,
                    'bank_name' => self::text($account->bank_name ?? null), 'currency' => $currency,
                ];
            }
            $organizations[$guid] = $organization + ['bank_accounts' => $accounts];
        }

        return new self($baseId, $versions, array_values($organizations));
    }

    private static function limitStructure(string $json): void
    {
        if (JsonComplexity::exceeds($json, 65536)) {
            throw new \DomainException('Слишком много элементов JSON в рукопожатии.', 413);
        }
    }

    private static function uuid(mixed $value): string
    {
        if (!\is_string($value) || !Uuid::isValid($value)) {
            throw new \InvalidArgumentException('Некорректный UUID базы, организации или счёта.');
        }

        return Uuid::fromString($value)->toString();
    }

    private static function text(mixed $value): string
    {
        if (!\is_string($value) || '' === trim($value) || mb_strlen($value) > 255 || str_contains($value, "\0")) {
            throw new \InvalidArgumentException('Некорректное название или версия.');
        }

        return trim($value);
    }

    private static function taxId(mixed $value, string $pattern): ?string
    {
        if (null === $value || '' === $value) {
            return null;
        }
        if (!\is_string($value) || !preg_match($pattern, $value)) {
            throw new \InvalidArgumentException('Некорректный формат ИНН или КПП.');
        }

        return $value;
    }
}
