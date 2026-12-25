<?php

declare(strict_types=1);

namespace App\Tests\Unit\Deals;

use App\Company\Repository\CompanyMemberRepository;
use App\Company\Repository\CounterpartyRepository;
use App\Deals\Exception\InvalidDealState;
use App\Deals\Repository\ChargeTypeRepository;
use App\Deals\Repository\DealRepository;
use App\Deals\Service\DealManager;
use App\Deals\Service\DealNumberGenerator;
use App\Deals\Service\DealTotalsCalculator;
use App\Deals\Service\Request\AddDealItemRequest;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Deals\DealBuilder;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

final class DealManagerTest extends TestCase
{
    public function testConfirmedDealCannotBeEdited(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $numberGenerator = $this->createMock(DealNumberGenerator::class);
        $counterpartyRepository = $this->createMock(CounterpartyRepository::class);
        $chargeTypeRepository = $this->createMock(ChargeTypeRepository::class);
        $companyMemberRepository = $this->createMock(CompanyMemberRepository::class);

        $dealManager = new DealManager(
            $em,
            new DealTotalsCalculator(),
            $numberGenerator,
            $counterpartyRepository,
            $chargeTypeRepository,
            $companyMemberRepository,
            $this->createMock(DealRepository::class),
        );

        $user = UserBuilder::aUser()->build();
        $company = CompanyBuilder::aCompany()->withOwner($user)->build();
        $deal = DealBuilder::aDeal()->forCompany($company)->build();
        $deal->markConfirmed();

        $request = new AddDealItemRequest(
            name: 'Item',
            kind: \App\Deals\Enum\DealItemKind::GOOD,
            qty: '1.00',
            price: '10.00',
            unit: 'pcs',
        );

        $em->expects(self::once())->method('refresh')->with($deal, LockMode::PESSIMISTIC_WRITE);
        $this->expectException(InvalidDealState::class);
        $dealManager->addItem($request, $deal, $user, $company);
    }
}
