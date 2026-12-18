<?php

declare(strict_types=1);

namespace App\Tests\Unit\Marketplace\Entity;

use App\Marketplace\Entity\MarketplaceConnection;
use App\Marketplace\Enum\MarketplaceType;
use App\Tests\Builders\Company\CompanyBuilder;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

final class MarketplaceConnectionNameTest extends TestCase
{
    public function testNameIsTrimmed(): void
    {
        $connection = $this->connection();

        $connection->rename('  Мой магазин  ');

        self::assertSame('Мой магазин', $connection->getName());
    }

    public function testBlankNameClearsIt(): void
    {
        $connection = $this->connection();
        $connection->rename('Мой магазин');

        $connection->rename('   ');

        self::assertNull($connection->getName());
    }

    public function testNameOfMaxLengthInCyrillicIsAccepted(): void
    {
        $connection = $this->connection();
        $name = str_repeat('я', MarketplaceConnection::NAME_MAX_LENGTH);

        $connection->rename($name);

        self::assertSame($name, $connection->getName());
    }

    public function testTooLongNameIsRejected(): void
    {
        $connection = $this->connection();

        $this->expectException(\InvalidArgumentException::class);
        $connection->rename(str_repeat('я', MarketplaceConnection::NAME_MAX_LENGTH + 1));
    }

    private function connection(): MarketplaceConnection
    {
        return new MarketplaceConnection(Uuid::uuid4()->toString(), CompanyBuilder::aCompany()->build(), MarketplaceType::OZON);
    }
}
