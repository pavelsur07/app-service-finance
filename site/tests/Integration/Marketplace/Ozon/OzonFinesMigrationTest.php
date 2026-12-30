<?php

declare(strict_types=1);

namespace App\Tests\Integration\Marketplace\Ozon;

use App\Marketplace\Entity\MarketplaceCostCategory;
use App\Marketplace\Entity\MarketplaceCostPLMapping;
use App\Marketplace\Enum\MarketplaceType;
use App\MarketplaceOperations\Enum\OperationKind;
use App\MarketplacePlProjection\Application\Action\SyncTemplateAction;
use App\MarketplacePlProjection\Domain\RuleResolver;
use App\MarketplacePlProjection\Infrastructure\Query\RuleStore;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Finance\PLCategoryBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use App\Tests\Support\Marketplace\CostProjectFixture;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261230120000;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;

final class OzonFinesMigrationTest extends IntegrationTestCase
{
    public function testTransfersPostedFinesDespiteUnlinkedCostsAndKeepsHistoricalTotals(): void
    {
        $owner = UserBuilder::aUser()->build();
        $company = CompanyBuilder::aCompany()->withOwner($owner)->build();
        $this->em->persist($owner);
        $this->em->persist($company);
        $seller = CostProjectFixture::persist($this->em, $company, MarketplaceType::OZON);
        $companyId = (string) $company->getId();
        $old = PLCategoryBuilder::aPLCategory()->forCompany($company)->withCode('OPEX_WH_MP_DEDUCTIONS')->withName('Удержания')->build();
        $new = PLCategoryBuilder::aPLCategory()->forCompany($company)->withCode('OPEX_WH_PENALTIES')->withName('Штрафы')->build();
        $cost = new MarketplaceCostCategory(Uuid::uuid7()->toString(), $company, MarketplaceType::OZON);
        $cost->setCode('ozon_defect_rate_fine');
        $cost->setName('Индекс ошибок');
        foreach ([$old, $new, $cost, new MarketplaceCostPLMapping(Uuid::uuid7()->toString(), $companyId, $cost, $old->getId())] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $db = $this->connection;
        foreach (['2026-10-31', '2026-11-30', '2026-12-31'] as $date) {
            $doc = Uuid::uuid7()->toString();
            $db->executeStatement("INSERT INTO documents (id,company_id,date,type,status,source,stream,project_direction_id)
                VALUES (?,?,?,'marketplace_pl','ACTIVE','marketplace_ozon','costs',?)", [$doc, $companyId, $date, $seller->getProjectDirectionId()]);
            foreach (['charge' => 100, 'storno' => -20] as $op => $amount) {
                $db->executeStatement("INSERT INTO marketplace_costs (id,company_id,category_id,marketplace,amount,cost_date,operation_type,document_id,created_at,updated_at,external_id)
                    VALUES (gen_random_uuid(),?,?,'ozon',?,?,?,?,now(),now(),gen_random_uuid())", [$companyId, $cost->getId(), abs($amount), $date, $op, $doc]);
                $comment = 'Индекс ошибок'.('storno' === $op ? ' [сторно]' : '');
                $db->executeStatement('INSERT INTO document_operations (id,document_id,category_id,amount,comment) VALUES (gen_random_uuid(),?,?,?,?)',
                    [$doc, $old->getId(), -$amount, '2026-12-31' === $date ? '[Оперативное закрытие 30.12.2026 04:45] '.$comment : $comment]);
            }
            $db->executeStatement("INSERT INTO document_operations (id,document_id,category_id,amount,comment) VALUES (gen_random_uuid(),?,?,-100,'Другая услуга')", [$doc, $old->getId()]);
            foreach ([$old->getId() => 180, $new->getId() => 5] as $category => $amount) {
                if (5 === $amount && '2026-12-31' === $date) {
                    continue;
                }
                $db->executeStatement('INSERT INTO pl_daily_totals (id,company_id,pl_category_id,date,project_direction_id,amount_income,amount_expense,created_at,updated_at)
                    VALUES (gen_random_uuid(),?,?,?,?,0,?,now(),now())', [$companyId, $category, $date, $seller->getProjectDirectionId(), $amount]);
            }
        }
        $db->executeStatement("INSERT INTO pl_monthly_snapshots (id,company_id,pl_category_id,period,amount_income,amount_expense,updated_at)
            VALUES (gen_random_uuid(),?,?,'2026-11',0,160,now())", [$companyId, $old->getId()]);

        require_once dirname(__DIR__, 4).'/migrations/Version20261230120000.php';
        $migration = new Version20261230120000($db, new NullLogger());
        $migration->up(new Schema());
        $this->runMigration($migration);
        self::assertSame($old->getId(), $db->fetchOne('SELECT pl_category_id FROM marketplace_cost_pl_mappings WHERE company_id = ?', [$companyId]));
        // При повторной загрузке дня связь с проводкой может исчезнуть частично или полностью.
        $db->executeStatement("UPDATE marketplace_costs SET amount = 70 WHERE company_id = ? AND cost_date = '2026-11-30' AND operation_type = 'charge'", [$companyId]);
        $db->executeStatement("INSERT INTO marketplace_costs (id,company_id,category_id,marketplace,amount,cost_date,operation_type,created_at,updated_at,external_id)
            VALUES (gen_random_uuid(),?,?,'ozon',30,'2026-11-30','charge',now(),now(),gen_random_uuid())", [$companyId, $cost->getId()]);
        $db->executeStatement("UPDATE marketplace_costs SET document_id = NULL WHERE company_id = ? AND cost_date = '2026-12-31'", [$companyId]);
        // Две одинаковые проводки не позволяют определить, какую из них создало закрытие.
        $db->beginTransaction();
        try {
            $db->executeStatement("INSERT INTO document_operations (id,document_id,category_id,amount,comment)
                SELECT gen_random_uuid(), document_id, category_id, amount, comment FROM document_operations
                WHERE category_id = ? AND amount = -100 AND comment LIKE '[Оперативное%'", [$old->getId()]);
            $this->runMigration($migration, $seller->getId());
            self::fail('Неоднозначная проводка должна остановить перенос.');
        } catch (\Doctrine\DBAL\Exception\DriverException $error) {
            self::assertSame('P0003', $error->getSQLState());
        } finally {
            $db->rollBack();
        }
        $db->executeStatement("INSERT INTO mpp_rule (id, company_id, channel, source_type, valid_from, pl_category_id, origin, updated_at)
            VALUES (gen_random_uuid(), ?, 'ozon', 'ozon:service:92', '2026-10-01', ?, 'custom', now())", [$companyId, $old->getId()]);
        for ($pass = 1; $pass <= 2; ++$pass) {
            $this->runMigration($migration, $seller->getId());
            (self::getContainer()->get(SyncTemplateAction::class))($companyId, true);
            self::assertSame($new->getId(), $db->fetchOne('SELECT pl_category_id FROM marketplace_cost_pl_mappings WHERE company_id = ?', [$companyId]));
            self::assertSame(['180.00', '100.00', '100.00'], $db->fetchFirstColumn('SELECT amount_expense FROM pl_daily_totals WHERE company_id=? AND pl_category_id=? ORDER BY date', [$companyId, $old->getId()]));
            self::assertSame(['5.00', '85.00', '80.00'], $db->fetchFirstColumn('SELECT amount_expense FROM pl_daily_totals WHERE company_id=? AND pl_category_id=? ORDER BY date', [$companyId, $new->getId()]));
            self::assertSame(['80.00', '80.00'], $db->fetchFirstColumn('SELECT amount_expense FROM pl_monthly_snapshots WHERE company_id=?', [$companyId]));
            self::assertSame(4, (int) $db->fetchOne('SELECT count(*) FROM document_operations WHERE category_id=?', [$new->getId()]));
            $rules = self::getContainer()->get(RuleStore::class)->rules($companyId);
            self::assertSame($old->getId(), RuleResolver::resolve($rules, OperationKind::FINE, 'ozon', 'ozon:service:93', '2026-10-31')?->plCategoryId);
            self::assertSame($new->getId(), RuleResolver::resolve($rules, OperationKind::FINE, 'ozon', 'ozon:service:93', '2026-11-01')?->plCategoryId);
            self::assertSame($old->getId(), RuleResolver::resolve($rules, OperationKind::FINE, 'ozon', 'ozon:service:92', '2026-11-01')?->plCategoryId);
            self::assertSame(['2026-11-01', '2027-01-01'], $db->fetchFirstColumn("SELECT valid_from FROM mpp_rule WHERE company_id=? AND kind='fine' AND channel='ozon' ORDER BY valid_from", [$companyId]));
        }
    }

    private function runMigration(Version20261230120000 $migration, ?string $seller = null): void
    {
        foreach ($migration->getSql() as $query) {
            $sql = $query->getStatement();
            if (null !== $seller) {
                $sql = str_replace('615d99e0e36568f5bb0ce5cdf2fd2176', md5($seller), $sql);
            }
            $this->connection->executeStatement($sql);
        }
    }
}
