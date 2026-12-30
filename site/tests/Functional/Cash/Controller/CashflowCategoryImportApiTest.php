<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller;

use App\Cash\Entity\Transaction\CashflowCategory;
use App\Company\Entity\Company;
use App\Company\Entity\CompanyMember;
use App\Company\Entity\CompanyRole;
use App\Company\Entity\User;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Cash\CashImportApi;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** Загрузка изменённого дерева статей ДДС из JSON: предпросмотр и применение. */
final class CashflowCategoryImportApiTest extends WebTestCaseBase
{
    use CashImportApi;

    private const string URL = '/api/cash/cashflow-categories/import';
    private const COMPANY = '0193ffff-0000-7000-8000-0000000004a1';
    private const OPERATING = '0193ffff-0000-7000-8000-0000000004b1';
    private const RENT = '0193ffff-0000-7000-8000-0000000004b2';
    private const SALARY = '0193ffff-0000-7000-8000-0000000004b3';

    private KernelBrowser $client;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $this->owner = UserBuilder::aUser()->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withId(self::COMPANY)->withOwner($this->owner)->build();
        $this->em()->persist($this->owner);
        $this->em()->persist($company);
        $operating = (new CashflowCategory(self::OPERATING, $company))->setName('Операционная деятельность')->markAsSystem(CashflowCategory::CODE_OPERATING);
        $rent = (new CashflowCategory(self::RENT, $company))->setName('Аренда')->setParent($operating)->setSort(10);
        $salary = (new CashflowCategory(self::SALARY, $company))->setName('Зарплата')->setParent($operating)->setSort(20);
        foreach ([$operating, $rent, $salary] as $category) {
            $this->em()->persist($category);
        }
        $this->em()->flush();
        $this->em()->clear();
        $this->client->loginUser($this->owner);
        $this->setClientSessionValue($this->client, 'active_company_id', self::COMPANY);
    }

    public function testUnchangedExportHasNothingToApply(): void
    {
        $preview = $this->upload($this->export());

        self::assertSame([[], [], [], 3], [$preview['errors'], $preview['created'], $preview['updated'], $preview['unchanged']]);
    }

    public function testPreviewShowsChangesAndApplyWritesThemOnce(): void
    {
        $payload = $this->export();
        $payload[0]['children'][0]['name'] = 'Аренда помещений';
        $payload[0]['children'][1]['children'][] = ['name' => 'Премии'];

        $preview = $this->upload($payload);

        self::assertSame([['path' => 'Операционная деятельность / Зарплата / Премии', 'code' => null]], $preview['created']);
        self::assertSame(['Аренда', 'Аренда помещений'], [$preview['updated'][0]['changes'][0]['from'], $preview['updated'][0]['changes'][0]['to']]);
        self::assertSame('Аренда', $this->em()->getConnection()->fetchOne('SELECT name FROM cashflow_categories WHERE id = ?', [self::RENT]), 'Предпросмотр ничего не пишет');

        self::assertSame(['created' => 1, 'updated' => 1], $this->apply($preview));

        self::assertSame('Аренда помещений', $this->em()->getConnection()->fetchOne('SELECT name FROM cashflow_categories WHERE id = ?', [self::RENT]));
        self::assertSame(self::SALARY, $this->em()->getConnection()->fetchOne('SELECT parent_id FROM cashflow_categories WHERE name = ?', ['Премии']));
        self::assertSame(4, $this->categoryCount());

        // Повторная отправка (двойной клик, повтор после обрыва) дублей не создаёт.
        self::assertSame(['created' => 0, 'updated' => 0], $this->apply($preview));
        self::assertSame(4, $this->categoryCount());
    }

    public function testSwapsCodesAndReversesParentAndChild(): void
    {
        $this->em()->getConnection()->executeStatement("UPDATE cashflow_categories SET system_code = CASE id WHEN ? THEN 'A' ELSE 'B' END, parent_id = CASE id WHEN ? THEN ?::uuid ELSE parent_id END WHERE id IN (?, ?)", [self::RENT, self::SALARY, self::RENT, self::RENT, self::SALARY]);
        $payload = $this->export();
        $rent = $payload[0]['children'][0];
        $salary = $rent['children'][0];
        $rent['children'] = [];
        $rent['code'] = 'B';
        $salary['code'] = 'A';
        $salary['children'] = [$rent];
        $payload[0]['children'] = [$salary];

        $this->apply($this->upload($payload));

        self::assertSame(
            [['id' => self::RENT, 'system_code' => 'B', 'parent_id' => self::SALARY], ['id' => self::SALARY, 'system_code' => 'A', 'parent_id' => self::OPERATING]],
            $this->em()->getConnection()->fetchAllAssociative('SELECT id, system_code, parent_id FROM cashflow_categories WHERE id IN (?, ?) ORDER BY id', [self::RENT, self::SALARY]),
        );
    }

    public function testAppliesTwoChangedSiblingsWhateverRowOrderInDatabase(): void
    {
        // Строка первой по sort статьи обновлена последней: порядок чтения без ORDER BY расходится с порядком дерева.
        $this->em()->getConnection()->executeStatement('UPDATE cashflow_categories SET description = ? WHERE id = ?', ['x', self::RENT]);
        $payload = $this->export();
        $payload[0]['children'][0]['name'] = 'Аренда помещений';
        $payload[0]['children'][1]['name'] = 'Оплата труда';

        $this->apply($this->upload($payload));

        self::assertSame(['Аренда помещений', 'Оплата труда'], $this->em()->getConnection()->fetchFirstColumn('SELECT name FROM cashflow_categories WHERE id IN (?, ?) ORDER BY name', [self::RENT, self::SALARY]));
    }

    public function testForgedNewIdOfForeignCategoryIsRefusedWithoutServerError(): void
    {
        $owner = $this->em()->find(User::class, $this->owner->getId());
        \assert($owner instanceof User);
        $other = CompanyBuilder::aCompany()->withId('0193ffff-0000-7000-8000-0000000004a2')->withOwner($owner)->build();
        $foreign = (new CashflowCategory('0193ffff-0000-7000-8000-0000000004c1', $other))->setName('Чужая');
        $this->em()->persist($other);
        $this->em()->persist($foreign);
        $this->em()->flush();
        $payload = $this->export();
        $payload[0]['children'][] = ['name' => 'Премии'];
        $preview = $this->upload($payload);

        $this->fails($this->client, 422, 'domain_rule_violated', 'POST', self::URL.'/apply', ['newIds' => ['0193ffff-0000-7000-8000-0000000004c1']] + $this->plan($preview));
        self::assertSame(3, $this->categoryCount());
        self::assertSame('Чужая', $this->em()->getConnection()->fetchOne('SELECT name FROM cashflow_categories WHERE id = ?', ['0193ffff-0000-7000-8000-0000000004c1']));
    }

    public function testApplyIsRejectedWhenTreeChangedAfterPreview(): void
    {
        $payload = $this->export();
        $payload[0]['children'][0]['name'] = 'Аренда помещений';
        $preview = $this->upload($payload);

        $this->em()->getConnection()->executeStatement('UPDATE cashflow_categories SET name = ? WHERE id = ?', ['Аренда склада', self::RENT]);
        $error = $this->fails($this->client, 422, 'domain_rule_violated', 'POST', self::URL.'/apply', $this->plan($preview));

        self::assertStringContainsString('изменилось после предпросмотра', $error['message']);
        self::assertSame('Аренда склада', $this->em()->getConnection()->fetchOne('SELECT name FROM cashflow_categories WHERE id = ?', [self::RENT]));
    }

    public function testFileOfAnotherCompanyIsRejectedWithoutWriting(): void
    {
        $owner = $this->em()->find(User::class, $this->owner->getId());
        \assert($owner instanceof User);
        $other = CompanyBuilder::aCompany()->withId('0193ffff-0000-7000-8000-0000000004a3')->withOwner($owner)->build();
        $this->em()->persist($other);
        $this->em()->persist((new CashflowCategory('0193ffff-0000-7000-8000-00000000dead', $other))->setName('Чужая'));
        $this->em()->flush();
        $payload = $this->export();
        $payload[0]['children'][0]['id'] = '0193ffff-0000-7000-8000-00000000dead';
        $payload[0]['children'][1]['name'] = 'Оплата труда';

        $preview = $this->upload($payload);

        self::assertStringContainsString('используется вне этой компании', implode(' ', $preview['errors']));
        $this->fails($this->client, 422, 'domain_rule_violated', 'POST', self::URL.'/apply', ['fingerprint' => 'x'] + $this->plan($preview));
        self::assertSame('Зарплата', $this->em()->getConnection()->fetchOne('SELECT name FROM cashflow_categories WHERE id = ?', [self::SALARY]));
    }

    public function testInventedIdCreatesCategoryAndReuploadChangesNothing(): void
    {
        $payload = $this->export();
        $payload[0]['children'][1]['children'][] = ['id' => '0193ffff-0000-7000-8000-0000000004d1', 'name' => 'Премии'];

        $this->apply($this->upload($payload));

        self::assertSame(self::SALARY, $this->em()->getConnection()->fetchOne('SELECT parent_id FROM cashflow_categories WHERE id = ?', ['0193ffff-0000-7000-8000-0000000004d1']));
        self::assertSame(4, $this->categoryCount());

        $again = $this->upload($payload);
        self::assertSame([[], []], [$again['created'], $again['updated']]);
        self::assertSame(4, $this->categoryCount());
    }

    public function testBrokenJsonIsRejected(): void
    {
        foreach ([['{"name": ', 'не JSON'], ['[1e999]', 'не JSON'], [str_repeat(' ', 1_048_577), 'больше 1 МБ']] as [$content, $message]) {
            $error = $this->uploadRaw($content)['error'];
            self::assertResponseStatusCodeSame(422);
            self::assertStringContainsString($message, $error['message']);
        }
        $this->fails($this->client, 422, 'cash_import_file_invalid', 'POST', self::URL.'/preview');
        $this->fails($this->client, 422, 'cash_import_file_invalid', 'POST', self::URL.'/apply', ['payload' => '{', 'newIds' => [], 'fingerprint' => 'x']);
    }

    public function testReadOnlyMemberCannotImport(): void
    {
        $reader = UserBuilder::aUser()->withIndex(541)->withRoles(['ROLE_COMPANY_USER'])->build();
        $company = $this->em()->find(Company::class, self::COMPANY);
        \assert($company instanceof Company);
        $role = new CompanyRole(Uuid::uuid7()->toString(), 'Чтение', ['finance' => 'read'], $company);
        $member = CompanyMemberBuilder::aMember()->withId(Uuid::uuid7()->toString())->withCompany($company)->withUser($reader)->withRole(CompanyMember::ROLE_OPERATOR)->withAccessRole($role)->build();
        foreach ([$reader, $role, $member] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $this->client->loginUser($reader);
        $this->setClientSessionValue($this->client, 'active_company_id', self::COMPANY);

        $this->fails($this->client, 403, 'access_denied', 'POST', self::URL.'/preview');
        $this->fails($this->client, 403, 'access_denied', 'POST', self::URL.'/apply', ['payload' => '[]', 'newIds' => [], 'fingerprint' => 'x']);
    }

    /** @return list<array<string, mixed>> */
    private function export(): array
    {
        $this->client->request('GET', '/cashflow-categories/export/json');
        self::assertResponseIsSuccessful();

        /** @var list<array<string, mixed>> $payload */
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true, 32, \JSON_THROW_ON_ERROR);

        return $payload;
    }

    /**
     * @param list<array<string, mixed>> $payload
     *
     * @return array<string, mixed>
     */
    private function upload(array $payload): array
    {
        $preview = $this->uploadRaw(json_encode($payload, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
        self::assertResponseIsSuccessful();

        return $preview;
    }

    /** @return array<string, mixed> */
    private function uploadRaw(string $content): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'cf-import');
        file_put_contents($path, $content);
        $this->client->request('POST', self::URL.'/preview', [], ['import_file' => new UploadedFile($path, 'tree.json', 'application/json', test: true)], ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($this->client, 'cash_api')]);

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $preview
     *
     * @return array<string, mixed>
     */
    private function plan(array $preview): array
    {
        return array_intersect_key($preview, ['payload' => 1, 'newIds' => 1, 'fingerprint' => 1]);
    }

    /**
     * @param array<string, mixed> $preview
     *
     * @return array<string, mixed>
     */
    private function apply(array $preview): array
    {
        return $this->ok($this->client, 'POST', self::URL.'/apply', $this->plan($preview));
    }

    private function categoryCount(): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM cashflow_categories WHERE company_id = ?', [self::COMPANY]);
    }
}
