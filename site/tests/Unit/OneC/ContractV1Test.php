<?php

declare(strict_types=1);

namespace App\Tests\Unit\OneC;

use App\OneC\Application\HandshakeSnapshot;
use App\OneC\Application\PackageEnvelope;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Примеры контракта src/OneC/Contract/v1 проходят схему и разбор сервера.
 */
final class ContractV1Test extends TestCase
{
    private const DIR = __DIR__.'/../../../src/OneC/Contract/v1';
    private const ID = 'https://vashfindir.ru/contracts/onec/v1/schema.json';

    public function testResourceSchemasAreDistinct(): void
    {
        $invoice = $this->example('package_part');
        $statement = $this->example('bank_statements');
        unset($invoice->kind, $statement->kind);
        self::assertTrue($this->validate($invoice, 'customer_invoices'));
        self::assertTrue($this->validate($statement, 'bank_statements'));
        self::assertFalse($this->validate($invoice, 'bank_statements'));
        self::assertFalse($this->validate($statement, 'customer_invoices'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function examples(): iterable
    {
        foreach (['handshake_request', 'handshake_response', 'package_part', 'package_response', 'error'] as $name) {
            yield $name => [$name, $name];
        }
    }

    #[DataProvider('examples')]
    public function testExampleMatchesSchema(string $example, string $def): void
    {
        $result = $this->validate($this->example($example), $def);

        self::assertTrue($result, $example.' не проходит схему');
    }

    public function testBankAccountNumberMustKeepTwentyDigits(): void
    {
        $body = $this->example('handshake_request');
        $body->organizations[0]->bank_accounts = [(object) ['number' => 123]];
        self::assertFalse($this->validate($body, 'handshake_request'));
    }

    public function testStatementRequiresBalancesAndNoLegacyFlag(): void
    {
        $body = $this->example('bank_statements');
        self::assertTrue($this->validate($body, 'package_part'));
        unset($body->balances);
        self::assertFalse($this->validate($body, 'package_part'));
    }

    public function testServerAcceptsExamples(): void
    {
        $handshake = HandshakeSnapshot::parse((string) file_get_contents(self::DIR.'/examples/handshake_request.json'));
        $part = PackageEnvelope::parse((string) file_get_contents(self::DIR.'/examples/package_part.json'));

        self::assertSame('26c4bc0e-58e8-4411-84f8-e434b7387894', $handshake->baseId);
        self::assertSame(1, $part->documentCount);
    }

    public function testInvoiceWithoutAmountOrWithFloatAmountIsRejected(): void
    {
        $invoice = $this->example('package_part')->documents[0];
        unset($invoice->amount);
        self::assertFalse($this->validate($invoice, 'invoice'));

        $invoice->amount = 1000.5;
        self::assertFalse($this->validate($invoice, 'invoice'));
    }

    public function testPartWithoutSnapshotAtIsRejected(): void
    {
        $part = $this->example('package_part');
        unset($part->snapshot_at);

        self::assertFalse($this->validate($part, 'package_part'));
    }

    public function testPartNeedsNonEmptyUniqueOrganizationGuids(): void
    {
        $part = $this->example('package_part');
        self::assertSame(['23c15967-e31e-49bb-afa7-8441c7784b63'], $part->organization_guids);
        self::assertSame(['23c15967-e31e-49bb-afa7-8441c7784b63'], PackageEnvelope::parse((string) file_get_contents(self::DIR.'/examples/package_part.json'))->organizationGuids);
        foreach ([[], [$part->organization_guids[0], $part->organization_guids[0]], ['x']] as $invalid) {
            $part->organization_guids = $invalid;
            self::assertFalse($this->validate($part, 'package_part'), json_encode($invalid, \JSON_THROW_ON_ERROR));
        }
        unset($part->organization_guids);
        self::assertFalse($this->validate($part, 'package_part'));
    }

    public function testHandshakeResponseCarriesExportAllowed(): void
    {
        $response = $this->example('handshake_response');
        self::assertTrue($response->organizations[0]->export_allowed);
        unset($response->organizations[0]->export_allowed);

        self::assertFalse($this->validate($response, 'handshake_response'));
    }

    private function example(string $name): \stdClass
    {
        $data = json_decode((string) file_get_contents(self::DIR.'/examples/'.$name.'.json'), false, 64, \JSON_THROW_ON_ERROR);
        self::assertInstanceOf(\stdClass::class, $data);

        return $data;
    }

    private function validate(mixed $data, string $def): bool
    {
        $validator = new Validator();
        $validator->resolver()?->registerFile(self::ID, self::DIR.'/schema.json');

        return $validator->validate($data, self::ID.'#/$defs/'.$def)->isValid();
    }
}
