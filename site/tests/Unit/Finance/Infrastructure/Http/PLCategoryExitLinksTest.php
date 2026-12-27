<?php

declare(strict_types=1);

namespace App\Tests\Unit\Finance\Infrastructure\Http;

use App\Company\Enum\CompanyModule;
use App\Company\Facade\CompanyModules;
use App\Company\Security\ActiveCompanyModules;
use App\Finance\Api\Response\PLCategoryExitLink;
use App\Finance\Application\DTO\PLCategoryUsage;
use App\Finance\Infrastructure\Http\PLCategoryExitLinks;
use App\Shared\Service\ActiveCompanyService;
use App\Tests\Builders\Company\CompanyBuilder;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class PLCategoryExitLinksTest extends TestCase
{
    /**
     * @param list<string> $disabled
     * @param list<string> $expected
     */
    #[DataProvider('modules')]
    public function testLinksToModulesOnlyWhenTheyAreAvailable(array $disabled, bool $marketplaceGranted, array $expected): void
    {
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturnArgument(0);
        $active = $this->createStub(ActiveCompanyService::class);
        $active->method('getActiveCompany')->willReturn(CompanyBuilder::aCompany()->build());
        $db = $this->createStub(Connection::class);
        $db->method('fetchFirstColumn')->willReturn($disabled);
        $modules = new ActiveCompanyModules($active, new CompanyModules($db, new EventDispatcher()), new RequestStack([new Request()]));
        $access = $this->createStub(AuthorizationCheckerInterface::class);
        $access->method('isGranted')->willReturn($marketplaceGranted);

        $service = new PLCategoryExitLinks($urls, $modules, $access);
        $links = $service->build('category', $this->usage());
        $summary = $service->visibleSummary($this->usage());
        self::assertSame(in_array('loan_edit', $expected, true), str_contains($summary, 'кредит'));
        self::assertSame(in_array('marketplace_pl_mappings_index', $expected, true), str_contains($summary, 'маркетплейсов'));

        self::assertSame($expected, array_map(static fn (PLCategoryExitLink $link): string => $link->href, $links));
    }

    /** @return iterable<string, array{list<string>, bool, list<string>}> */
    public static function modules(): iterable
    {
        $loans = ['loan_edit', 'loan_edit', 'loan_edit', 'loan_index'];
        yield 'всё доступно' => [[], true, [...$loans, 'marketplace_pl_mappings_index']];
        yield 'кредиты отключены' => [[CompanyModule::LOANS->value], true, ['marketplace_pl_mappings_index']];
        yield 'маркетплейсы отключены' => [[CompanyModule::MARKETPLACE->value], true, $loans];
        yield 'нет права на маркетплейсы' => [[], false, $loans];
    }

    private function usage(): PLCategoryUsage
    {
        $loans = array_map(static fn (int $n): array => ['id' => (string) $n, 'name' => 'Кредит '.$n], range(1, 4));

        return new PLCategoryUsage(children: 1, documentOperations: 0, deletedDocumentOperations: 0, cashflowCategories: 0, loans: 4, saleMappings: 1, loanRefs: $loans);
    }
}
