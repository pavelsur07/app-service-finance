<?php

declare(strict_types=1);

namespace App\OneC\Application;

use App\Finance\Facade\CustomerInvoiceFacade;
use App\OneC\Message\ImportPackage;
use Opis\JsonSchema\Validator;

final readonly class ImportInvoicesAction
{
    public function __construct(private CustomerInvoiceFacade $invoices)
    {
    }

    /**
     * @param array<string,mixed> $header
     * @param iterable<list<mixed>> $parts
     *
     * @return array<string,mixed>
     */
    public function __invoke(ImportPackage $message, array $header, iterable $parts): array
    {
        return $this->invoices->applySnapshot(
            $message->companyId, 'onec', $message->connectionId,
            json_decode($header['organization_guids'], true, flags: \JSON_THROW_ON_ERROR),
            $header['period_from'], $header['period_to'], $header['snapshot_at'],
            $this->validated($parts), !$header['include_open_outside_period'],
        );
    }

    /**
     * @param iterable<list<mixed>> $parts
     *
     * @return \Generator<int,list<\stdClass|null>>
     */
    private function validated(iterable $parts): \Generator
    {
        $schema = 'https://vashfindir.ru/contracts/onec/v1/schema.json';
        $validator = new Validator();
        $validator->resolver()?->registerFile($schema, __DIR__.'/../Contract/v1/schema.json');
        foreach ($parts as $documents) {
            $rows = [];
            foreach ($documents as $doc) {
                if (!$doc instanceof \stdClass || !$validator->validate($doc, $schema.'#/$defs/invoice')->isValid()
                    || !$this->date($doc->date) || (isset($doc->due_date) && !$this->date($doc->due_date))
                    || str_contains(json_encode($doc, \JSON_THROW_ON_ERROR), '\u0000')) {
                    $rows[] = null;
                    continue;
                }
                $doc->guid = strtolower($doc->guid);
                $doc->organization_guid = strtolower($doc->organization_guid);
                $rows[] = $doc;
            }
            yield $rows;
        }
    }

    private function date(string $date): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return '0000' !== substr($date, 0, 4) && false !== $parsed && $parsed->format('Y-m-d') === $date;
    }
}
