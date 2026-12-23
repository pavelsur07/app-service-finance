<?php

declare(strict_types=1);

namespace App\Tests\Unit\OneC;

use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase;

final class ContractV2Test extends TestCase
{
    private const DIR = __DIR__.'/../../../src/OneC/Contract/v2';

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
