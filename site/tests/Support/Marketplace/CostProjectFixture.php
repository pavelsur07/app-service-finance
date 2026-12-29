<?php

declare(strict_types=1);

namespace App\Tests\Support\Marketplace;

use App\Company\Entity\Company;
use App\Company\Entity\ProjectDirection;
use App\Marketplace\Entity\MarketplaceConnection;
use App\Marketplace\Enum\MarketplaceType;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

final class CostProjectFixture
{
    public static function persist(EntityManagerInterface $em, Company $company, MarketplaceType $marketplace): MarketplaceConnection
    {
        $project = new ProjectDirection(Uuid::uuid7()->toString(), $company, 'Затраты');
        $connection = new MarketplaceConnection(Uuid::uuid7()->toString(), $company, $marketplace);
        $connection->setApiKey('test-key');
        $connection->setProjectDirectionId($project->getId());
        $em->persist($project);
        $em->persist($connection);

        return $connection;
    }
}
