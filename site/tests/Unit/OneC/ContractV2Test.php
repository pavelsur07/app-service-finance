<?php

declare(strict_types=1);

namespace App\Tests\Unit\OneC;

use App\OneC\Application\PackageEnvelope;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase;

final class ContractV2Test extends TestCase
{
    private const DIR = __DIR__.'/../../../src/OneC/Contract/v2';

    public function testFlatStatementsIgnoreLegacyVersionOnBothRoutes(): void
    {
        $package = json_decode((string) file_get_contents(self::DIR.'/../v1/examples/bank_statements.json'), flags: \JSON_THROW_ON_ERROR);
        $package->schema_version = '1.0';
        $json = json_encode($package, \JSON_THROW_ON_ERROR);
        foreach ([null, PackageEnvelope::KIND_STATEMENTS] as $route) {
            self::assertFalse(PackageEnvelope::parse($json, $route)->universal);
        }
    }

    public function testUniversalPackagePreservesEmptyAccountsAndCountsOnlyMovements(): void
    {
        $package = json_decode((string) file_get_contents(self::DIR.'/examples/bank_statements.json'), flags: \JSON_THROW_ON_ERROR);
        $other = json_decode(json_encode($package->organizations[0]->statements[0], \JSON_THROW_ON_ERROR), flags: \JSON_THROW_ON_ERROR);
        $other->account->id = '29b49210-1111-4000-8000-000000000005';
        $other->operations = [];
        $other->balances->incoming = '0.00';
        $other->balances->closing = $other->balances->opening;
        $package->organizations[0]->statements[] = $other;
        $envelope = PackageEnvelope::parse(json_encode($package, \JSON_THROW_ON_ERROR), PackageEnvelope::KIND_STATEMENTS);
        self::assertTrue($envelope->universal);
        self::assertSame(1, $envelope->documentCount);
        self::assertCount(2, $envelope->balances ?? []);
    }

    public function testPublishedStatementAndInvalidOperations(): void
    {
        $schema = json_decode((string) file_get_contents(self::DIR.'/schema.json'), flags: \JSON_THROW_ON_ERROR);
        $package = json_decode((string) file_get_contents(self::DIR.'/examples/bank_statements.json'), flags: \JSON_THROW_ON_ERROR);
        $validator = new Validator();
        self::assertTrue($validator->validate($package, $schema)->isValid());
        $statement = $package->organizations[0]->statements[0];
        $line = $statement->operations[0];
        foreach (['amount' => 25, 'direction' => 'inflow', 'operation_date' => '2026-02-31', 'status' => null] as $key => $value) {
            $invalid = (object) (array) $line;
            $invalid->$key = $value;
            $statement->operations = [$invalid];
            self::assertFalse($validator->validate($package, $schema)->isValid(), $key);
        }
        $statement->operations = [];
        self::assertTrue($validator->validate($package, $schema)->isValid());
    }
}
