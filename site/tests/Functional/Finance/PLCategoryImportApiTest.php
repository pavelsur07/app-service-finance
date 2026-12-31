<?php

declare(strict_types=1);

namespace App\Tests\Functional\Finance;

use App\Company\Entity\Company;
use App\Company\Enum\BusinessProfile;
use App\Company\Security\AccessLevel;
use App\Finance\Application\Action\EnsureDefaultPLTreeAction;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\PLCategoryType;
use App\Tests\Builders\Finance\PLCategoryBuilder;
use App\Tests\Builders\Finance\PLTemplateApplicationBuilder;
use App\Tests\Support\Finance\FinanceApi;
use App\Tests\Support\Kernel\WebTestCaseBase;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** Импорт дерева статей ОПиУ через JSON API: компания, файл, базовый шаблон, маркетплейс и сопоставление. */
final class PLCategoryImportApiTest extends WebTestCaseBase
{
    use FinanceApi;

    private const string URL = '/api/finance/pl-categories/import';

    public function testOptionsListOnlyOtherAccessibleCompanies(): void
    {
        $client = static::createClient();
        $target = $this->login($client);
        $source = $this->ownCompany($target);
        $this->newCompany();

        $options = $this->ok($client, 'GET', self::URL);
        self::assertSame([(string) $source->getId()], array_column($options['sources'], 'id'));
        self::assertSame([false, 'Маркетплейсы и e-com', null], [$options['universal'], $options['profileLabel'], $options['origin']]);
    }

    public function testCompanyImportAddsByDefaultUpdatesOnRequestAndIsIdempotent(): void
    {
        $client = static::createClient();
        $target = $this->login($client);
        $source = $this->ownCompany($target);
        $root = $this->category($source, 'Расходы', 'EXP');
        $this->category($source, 'Реклама', 'ADS')->setParent($root);
        $root->setType(PLCategoryType::SUBTOTAL);
        $existing = $this->category($target, 'Старое имя', 'EXP')->setType(PLCategoryType::SUBTOTAL);
        $this->em()->flush();
        $preview = fn (): array => $this->ok($client, 'GET', self::URL.'/preview?source=company&sourceCompanyId='.$source->getId());
        $apply = ['source' => 'company', 'sourceCompanyId' => (string) $source->getId()];

        $plan = $preview();
        self::assertSame([['path' => 'Старое имя / Реклама', 'code' => 'ADS']], $plan['keep']['created']);
        self::assertSame([], $plan['keep']['updated']);
        self::assertSame(['name'], array_column($plan['update']['updated'][0]['changes'], 'field'));
        self::assertSame([null, null, null], [$plan['payload'], $plan['keepError'], $plan['updateError']]);

        self::assertStringContainsString('откройте предпросмотр заново', $this->fails($client, 422, 'domain_rule_violated', 'POST', self::URL.'/apply', $apply)['message']);
        self::assertSame(1, $this->categoryCount($target));

        self::assertSame(['created' => 1, 'updated' => 0, 'unresolvedFormulaCodes' => []], $this->ok($client, 'POST', self::URL.'/apply', $apply + ['fingerprint' => $plan['keep']['fingerprint']]));
        self::assertSame('Старое имя', $this->saved($existing)->getName());

        self::assertSame(1, $this->ok($client, 'POST', self::URL.'/apply', $apply + ['updateExisting' => true, 'fingerprint' => $preview()['update']['fingerprint']])['updated']);
        self::assertSame('Расходы', $this->saved($existing)->getName());

        $again = $preview();
        self::assertSame([[], [], 2], [$again['keep']['created'], $again['update']['updated'], $again['keep']['unchanged']]);
        self::assertSame(2, $this->categoryCount($target));
    }

    public function testForeignAndOwnCompaniesAreRefusedAsSource(): void
    {
        $client = static::createClient();
        $target = $this->login($client);
        $foreign = $this->newCompany();
        $this->category($foreign, 'Чужая', 'ALIEN');
        $this->em()->flush();

        foreach ([(string) $foreign->getId(), 'garbage', ''] as $id) {
            $this->fails($client, 403, 'access_denied', 'GET', self::URL.'/preview?source=company&sourceCompanyId='.$id);
            $this->fails($client, 403, 'access_denied', 'POST', self::URL.'/apply', ['source' => 'company', 'sourceCompanyId' => $id, 'fingerprint' => 'x']);
        }
        $this->fails($client, 422, 'domain_rule_violated', 'POST', self::URL.'/apply', ['source' => 'company', 'sourceCompanyId' => (string) $target->getId(), 'fingerprint' => 'x']);
        $this->fails($client, 422, 'domain_rule_violated', 'GET', self::URL.'/preview?source=other');
        self::assertSame(0, $this->categoryCount($target));
    }

    public function testFileRoundTripAppliesExactlyWhatWasShown(): void
    {
        $client = static::createClient();
        $target = $this->login($client);
        $existing = $this->category($target, 'Старое имя', 'EXP')->setType(PLCategoryType::SUBTOTAL);
        $this->em()->flush();
        $json = $this->file([$this->node('Расходы', ['code' => 'EXP', 'type' => 'SUBTOTAL', 'children' => [$this->node('Реклама')]])]);

        $preview = $this->upload($client, $json);
        self::assertSame(['pl-categories.json', $json], [$preview['fileName'], $preview['payload']]);
        $body = ['source' => 'file', 'payload' => $preview['payload'], 'updateExisting' => true, 'fingerprint' => $preview['update']['fingerprint']];

        // Пока предпросмотр открыт, статью правят в соседней вкладке.
        $this->em()->getConnection()->executeStatement('UPDATE pl_categories SET name = ? WHERE id = ?', ['Правка коллеги', $existing->getId()]);
        self::assertStringContainsString('откройте предпросмотр заново', $this->fails($client, 422, 'domain_rule_violated', 'POST', self::URL.'/apply', $body)['message']);
        self::assertSame([1, 'Правка коллеги'], [$this->categoryCount($target), $this->saved($existing)->getName()]);

        $body['fingerprint'] = $this->upload($client, $json)['update']['fingerprint'];
        self::assertSame(['created' => 1, 'updated' => 1, 'unresolvedFormulaCodes' => []], $this->ok($client, 'POST', self::URL.'/apply', $body));
        self::assertSame('Расходы', $this->saved($existing)->getName());
    }

    public function testFileOffersOnlyUpdateWhenAddingAloneIsImpossible(): void
    {
        $client = static::createClient();
        $target = $this->login($client);
        $existing = $this->category($target, 'Расходы', 'EXP');
        $this->em()->flush();

        $preview = $this->upload($client, $this->file([$this->node('Расходы', ['code' => 'EXP', 'type' => 'SUBTOTAL', 'children' => [$this->node('Реклама', ['type' => 'KPI', 'formula' => 'NOPE * 2'])]])]));
        self::assertNull($preview['keep']);
        self::assertStringContainsString('считается не суммой вложенных статей', $preview['keepError']);
        self::assertContains(['type', true], array_map(static fn (array $change): array => [$change['field'], $change['affectsReport']], $preview['update']['updated'][0]['changes']));

        $result = $this->ok($client, 'POST', self::URL.'/apply', ['source' => 'file', 'payload' => $preview['payload'], 'updateExisting' => true, 'fingerprint' => $preview['update']['fingerprint']]);
        self::assertSame(['created' => 1, 'updated' => 1, 'unresolvedFormulaCodes' => ['NOPE']], $result);
        self::assertSame(PLCategoryType::SUBTOTAL, $this->saved($existing)->getType());
    }

    public function testUpdateWarnsAboutFormulaOfLineAbsentFromFile(): void
    {
        $client = static::createClient();
        $target = $this->login($client);
        $this->category($target, 'Расходы', 'OLD');
        $this->category($target, 'Маржа', 'MARGIN')->setFormula('OLD * 2');
        $this->em()->flush();

        // Статья файла совпадает по имени и не имеет кода: обновление освободит код OLD, на который ссылается «Маржа».
        $preview = $this->upload($client, $this->file([$this->node('Расходы')]));
        self::assertSame([[], ['OLD']], [$preview['keep']['unresolvedFormulaCodes'], $preview['update']['unresolvedFormulaCodes']]);
        $result = $this->ok($client, 'POST', self::URL.'/apply', ['source' => 'file', 'payload' => $preview['payload'], 'updateExisting' => true, 'fingerprint' => $preview['update']['fingerprint']]);
        self::assertSame(['OLD'], $result['unresolvedFormulaCodes']);
    }

    public function testCompanyIsNotAppliedWithoutPreview(): void
    {
        $client = static::createClient();
        $target = $this->login($client);
        $source = $this->ownCompany($target);
        $this->category($source, 'Расходы', 'EXP');
        $this->em()->flush();

        $error = $this->fails($client, 422, 'domain_rule_violated', 'POST', self::URL.'/apply', ['source' => 'company', 'sourceCompanyId' => (string) $source->getId()]);
        self::assertStringContainsString('откройте предпросмотр заново', $error['message']);
        self::assertSame(0, $this->categoryCount($target));
    }

    public function testBadFilesAreRefused(): void
    {
        $client = static::createClient();
        $target = $this->login($client);

        foreach (['не json', '{"version":1}', "\xff\xfe", str_repeat(' ', 1_048_577)] as $content) {
            self::assertSame('domain_rule_violated', $this->upload($client, $content)['error']['code'] ?? null);
            self::assertResponseStatusCodeSame(422);
        }
        $client->request('POST', self::URL.'/preview', [], [], ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'finance_documents_api')]);
        self::assertResponseStatusCodeSame(422);
        $this->fails($client, 422, 'domain_rule_violated', 'POST', self::URL.'/apply', ['source' => 'file', 'fingerprint' => 'x']);
        $this->fails($client, 422, 'domain_rule_violated', 'POST', self::URL.'/apply', ['source' => 'file', 'payload' => 'не json', 'fingerprint' => 'x']);
        $this->fails($client, 422, 'validation_failed', 'POST', self::URL.'/apply', ['source' => 'other']);
        self::assertSame(0, $this->categoryCount($target));
    }

    public function testTemplateAddsOnlyMissingLinesAndRecordsOrigin(): void
    {
        $client = static::createClient();
        $target = $this->login($client);
        $own = $this->category($target, 'Склад и удержания (своё)', 'OPEX_WH_TOTAL')->setType(PLCategoryType::SUBTOTAL);
        $this->em()->flush();

        $preview = $this->ok($client, 'GET', self::URL.'/preview?source=template');
        self::assertSame([71, [], null], [\count($preview['keep']['created']), $preview['keep']['updated'], $preview['update']]);
        self::assertSame(71, $this->ok($client, 'POST', self::URL.'/apply', ['source' => 'template'])['created']);
        self::assertSame(0, $this->ok($client, 'POST', self::URL.'/apply', ['source' => 'template'])['created']);
        self::assertSame(72, $this->categoryCount($target));
        self::assertSame('Склад и удержания (своё)', $this->saved($own)->getName());

        $origin = $this->ok($client, 'GET', self::URL)['origin'];
        self::assertSame(['Маркетплейсы и e-com', false, date('Y-m-d')], [$origin['profileLabel'], $origin['marketplace'], $origin['appliedAt']]);
    }

    /** @return iterable<string, array{PLCategoryType, ?string}> */
    public static function nonSummingParents(): iterable
    {
        yield 'строка ввода' => [PLCategoryType::LEAF_INPUT, null];
        yield 'KPI' => [PLCategoryType::KPI, '0'];
        yield 'подытог с формулой' => [PLCategoryType::SUBTOTAL, 'CM2 * 0'];
    }

    #[DataProvider('nonSummingParents')]
    public function testTemplateRefusesToHangLinesUnderNonSummingLine(PLCategoryType $type, ?string $formula): void
    {
        $client = static::createClient();
        $target = $this->login($client);
        $this->category($target, 'Склад', 'OPEX_WH_TOTAL')->setType($type)->setFormula($formula);
        $this->em()->flush();

        foreach ([['GET', self::URL.'/preview?source=template', null], ['POST', self::URL.'/apply', ['source' => 'template']]] as [$method, $url, $body]) {
            self::assertStringContainsString('считается не суммой вложенных статей', $this->fails($client, 422, 'domain_rule_violated', $method, $url, $body)['message']);
        }
        self::assertSame(1, $this->categoryCount($target));
    }

    public function testTemplateListsSimilarLinesThatWillNotBeCreated(): void
    {
        $client = static::createClient();
        $target = $this->login($client);
        self::assertSame(72, static::getContainer()->get(EnsureDefaultPLTreeAction::class)((string) $target->getId()));
        $connection = $this->em()->getConnection();
        $connection->delete('pl_categories', ['company_id' => $target->getId(), 'code' => 'BELOW_EBITDA_PROFIT_TAX']);
        $connection->update('pl_categories', ['code' => null, 'name' => 'Налог на прибыль / УСН'], ['company_id' => $target->getId(), 'code' => 'BELOW_EBITDA_USN']);
        $this->em()->clear();

        $plan = $this->ok($client, 'GET', self::URL.'/preview?source=template')['keep'];
        self::assertSame(['Налог на прибыль / УСН'], array_column($plan['similar'], 'existingName'));
        self::assertContains('BELOW_EBITDA_PROFIT_TAX', [...array_column($plan['similar'], 'code'), ...array_column($plan['skippedWithSimilar'], 'code')], (string) json_encode([$plan['similar'], $plan['skippedWithSimilar'], $plan['created']], \JSON_UNESCAPED_UNICODE));
    }

    public function testTemplateOfAnotherProfileIsRefused(): void
    {
        $client = static::createClient();
        $target = $this->login($client);
        $target->setBusinessProfile(BusinessProfile::UNIVERSAL);
        $this->em()->persist(PLTemplateApplicationBuilder::anApplication()->forCompany((string) $target->getId())->build());
        $this->category($target, 'Выручка', 'REV_TOTAL')->setType(PLCategoryType::KPI);
        $this->em()->flush();

        self::assertStringContainsString('шаблон «Базовый» к нему не применяется', $this->fails($client, 422, 'domain_rule_violated', 'POST', self::URL.'/apply', ['source' => 'template'])['message']);
        self::assertSame(1, $this->categoryCount($target));
    }

    public function testMarketplaceLinesExtendOnlyUniversalTree(): void
    {
        $client = static::createClient();
        $target = $this->login($client);
        $target->setBusinessProfile(BusinessProfile::UNIVERSAL);
        $this->em()->flush();
        static::getContainer()->get(EnsureDefaultPLTreeAction::class)((string) $target->getId());

        $plan = $this->ok($client, 'GET', self::URL.'/marketplace');
        self::assertFalse($plan['empty']);
        self::assertContains('COGS_MP_COMMISSION', array_column($plan['plan']['created'], 'code'));
        self::assertContains('REV_SALES_TOTAL + REV_NOT_SPP_TOTAL', array_column($plan['formulaChanges'], 'to'));
        self::assertSame(43, $this->categoryCount($target));

        self::assertSame($plan['plan']['created'], $this->ok($client, 'POST', self::URL.'/marketplace')['plan']['created']);
        self::assertSame(68, $this->categoryCount($target));
        self::assertTrue($this->ok($client, 'GET', self::URL.'/marketplace')['empty']);
        self::assertTrue($this->ok($client, 'GET', self::URL)['origin']['marketplace']);

        $marketplace = $this->login($client);
        static::getContainer()->get(EnsureDefaultPLTreeAction::class)((string) $marketplace->getId());
        self::assertStringContainsString('уже есть', $this->fails($client, 422, 'domain_rule_violated', 'POST', self::URL.'/marketplace')['message']);
    }

    public function testMappingSuggestsAndBindsOwnLines(): void
    {
        $client = static::createClient();
        $target = $this->login($client);
        $this->category($target, 'Выручка', null)->setType(PLCategoryType::SUBTOTAL);
        $net = $this->category($target, 'Чистая прибыль', null)->setType(PLCategoryType::KPI);
        $foreign = $this->category($this->newCompany(), 'Чистая прибыль', null)->setType(PLCategoryType::KPI);
        $this->em()->flush();
        $url = self::URL.'/template-mapping';

        $mapping = $this->ok($client, 'GET', $url);
        self::assertSame([$mapping['templateCount'], 0], [\count($mapping['rows']), $mapping['matchedCount']]);
        self::assertSame($net->getId(), array_column($mapping['rows'], 'suggestedId', 'code')['NET_PROFIT']);

        self::assertStringContainsString('не найдена у компании', $this->fails($client, 422, 'domain_rule_violated', 'POST', $url, ['map' => ['NET_PROFIT' => $foreign->getId()]])['message']);
        $this->fails($client, 422, 'domain_rule_violated', 'POST', $url, ['map' => ['NET_PROFIT' => 'garbage']]);
        self::assertSame(['map' => 'Не выбрано ни одной статьи.'], $this->fails($client, 422, 'validation_failed', 'POST', $url, ['map' => []])['fields']);
        $this->fails($client, 422, 'validation_failed', 'POST', $url, ['map' => ['NET_PROFIT' => ['x']]]);
        self::assertNull($this->saved($foreign)->getCode());

        self::assertSame(['bound' => 1], $this->ok($client, 'POST', $url, ['map' => ['NET_PROFIT' => $net->getId()]]));
        self::assertSame('NET_PROFIT', $this->saved($net)->getCode());
        self::assertSame(1, $this->ok($client, 'GET', $url)['matchedCount']);
    }

    public function testWritesNeedCsrfAndWriteAccess(): void
    {
        $client = static::createClient();
        $target = $this->login($client);
        foreach (['/apply', '/marketplace', '/template-mapping', '/preview'] as $path) {
            $client->jsonRequest('POST', self::URL.$path, ['source' => 'template', 'map' => ['A' => 'b']]);
            self::assertResponseStatusCodeSame(403, $path);
        }

        $this->loginMember($client, $target, AccessLevel::READ);
        $this->ok($client, 'GET', self::URL);
        $this->ok($client, 'GET', self::URL.'/preview?source=template');
        $this->ok($client, 'GET', self::URL.'/template-mapping');
        foreach (['/apply', '/marketplace', '/template-mapping', '/preview'] as $path) {
            $this->fails($client, 403, 'access_denied', 'POST', self::URL.$path, ['source' => 'template', 'map' => ['A' => 'b']]);
        }
        self::assertSame(0, $this->categoryCount($target));

        $this->loginMember($client, $target, AccessLevel::NONE);
        foreach (['', '/preview?source=template', '/marketplace', '/template-mapping'] as $path) {
            $this->fails($client, 403, 'access_denied', 'GET', self::URL.$path);
        }
    }

    /** @return array<string, mixed> */
    private function upload(KernelBrowser $client, string $content): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'pl-cat-');
        file_put_contents($path, $content);
        try {
            $client->request('POST', self::URL.'/preview', [], ['import_file' => new UploadedFile($path, 'pl-categories.json', 'application/json', null, true)], ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'finance_documents_api')]);
        } finally {
            unlink($path);
        }

        return json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    /** @param list<array<string, mixed>> $categories */
    private function file(array $categories): string
    {
        return json_encode(['version' => 1, 'exportedAt' => '2026-08-05T10:00:00+03:00', 'company' => 'Другой аккаунт', 'categories' => $categories], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param array<string, mixed> $change
     *
     * @return array<string, mixed>
     */
    private function node(string $name, array $change = []): array
    {
        return $change + ['name' => $name, 'code' => null, 'type' => 'LEAF_INPUT', 'format' => 'MONEY', 'flow' => 'NONE', 'expenseType' => 'other', 'weightInParent' => '1.0000', 'isVisible' => true, 'formula' => null, 'calcOrder' => null, 'sortOrder' => 0];
    }

    private function category(Company $company, string $name, ?string $code): PLCategory
    {
        $category = PLCategoryBuilder::aPLCategory()->withId(Uuid::uuid7()->toString())->forCompany($company)->withName($name)->withCode($code)->build();
        $this->em()->persist($category);

        return $category;
    }

    private function ownCompany(Company $company): Company
    {
        $owner = $company->getUser();
        self::assertNotNull($owner);
        $own = \App\Tests\Builders\Company\CompanyBuilder::aCompany()->withIndex(random_int(10000, 99999))->withOwner($owner)->build();
        $this->em()->persist($own);
        $this->em()->flush();

        return $own;
    }

    private function saved(PLCategory $category): PLCategory
    {
        $this->em()->clear();
        $saved = $this->em()->getRepository(PLCategory::class)->find($category->getId());
        self::assertInstanceOf(PLCategory::class, $saved);

        return $saved;
    }

    private function categoryCount(Company $company): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT count(*) FROM pl_categories WHERE company_id = ?', [$company->getId()]);
    }
}
