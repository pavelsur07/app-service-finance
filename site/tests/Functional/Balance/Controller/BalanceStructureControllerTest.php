<?php

declare(strict_types=1);

namespace App\Tests\Functional\Balance\Controller;

use App\Balance\Entity\BalanceCategory;
use App\Balance\Enum\BalanceCategoryType;
use App\Company\Entity\Company;
use App\Company\Entity\CompanyRole;
use App\Company\Entity\User;
use App\Tests\Builders\Balance\BalanceCategoryBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class BalanceStructureControllerTest extends WebTestCaseBase
{
    public function testIndexSeedsStructureForCompanyWithoutIt(): void
    {
        $client = static::createClient();
        $company = $this->loginOwner($client);

        $client->request('GET', '/balance/structure/');

        self::assertResponseIsSuccessful();
        $raw = $client->getCrawler()->filter('[data-island="balance-structure"]')->attr('data-props');
        self::assertNotNull($raw);
        $props = json_decode($raw, true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame($company->getId(), $props['companyId']);
        self::assertSame('/balance/structure/new', $props['newUrl']);
        self::assertSelectorTextSame('[data-balance-root] h1.page-title', 'Статьи баланса');
        self::assertSelectorTextSame('.vf-page-head .btn-list a[href="/balance/structure/new"]', 'Создать статью');
        // Остров лежит в карточке под вкладками: они видны и до его загрузки.
        self::assertSelectorExists('.vf-card > .card-header + [data-island="balance-structure"]');
        self::assertSelectorTextSame('[data-island="balance-structure"] [role="status"]', 'Загрузка…');
        self::assertSelectorNotExists('[data-island="balance-structure"] .card');
        self::assertCount(34, $props['items']);
        self::assertContains('Оборотные активы', array_column($props['items'], 'name'));
        $root = $props['items'][0];
        self::assertNull($root['parentId']);
        self::assertSame($root['id'], $props['items'][1]['parentId']);
        self::assertSame('/balance/articles/'.$root['id'].'/card', $root['cardUrl']);
        self::assertFalse($root['archived']);
        $client->request('POST', $props['moveUrl'], [
            '_token' => $root['actions']['moveToken'],
            'category_id' => $root['id'],
            'direction' => 'down',
        ]);
        self::assertResponseRedirects('/balance/structure/');
        self::assertSame(34, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM balance_articles WHERE company_id = ?', [$company->getId()]));
    }

    public function testMemberCannotManageStructure(): void
    {
        $client = static::createClient();
        $company = $this->loginOwner($client);
        $user = UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->withEmail('reader@example.test')->build();
        $role = new CompanyRole(Uuid::uuid7()->toString(), 'Финансы', ['finance' => 'read'], $company);
        $member = CompanyMemberBuilder::aMember()->withCompany($company)->withUser($user)->withAccessRole($role)->build();
        foreach ([$user, $role, $member] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        $crawler = $client->request('GET', '/balance/structure/');
        self::assertResponseIsSuccessful();
        $raw = $crawler->filter('[data-island="balance-structure"]')->attr('data-props');
        self::assertNotNull($raw);
        $props = json_decode($raw, true, flags: \JSON_THROW_ON_ERROR);
        self::assertNull($props['newUrl']);
        self::assertSelectorNotExists('[data-balance-root] a[href="/balance/structure/new"]');
        self::assertSelectorTextSame('[data-balance-nav] [aria-current="page"]', 'Статьи баланса');
        self::assertNull($props['moveUrl']);
        self::assertNotEmpty($props['items']);
        foreach ($props['items'] as $item) {
            self::assertNull($item['actions']);
        }
    }

    public function testCreatePersistsSubmittedCategory(): void
    {
        $client = static::createClient();
        $company = $this->loginOwner($client);
        $companyId = $company->getId();
        self::assertNotNull($companyId);
        $parent = BalanceCategoryBuilder::aBalanceCategory()->withCompanyId($companyId)->withType(BalanceCategoryType::PASSIVE)->build();
        $this->em()->persist($parent);
        $this->em()->flush();

        $client->request('GET', '/balance/structure/new');
        self::assertResponseIsSuccessful();
        $this->saveArticle($client, null, ['name' => 'Расчётный счёт', 'type' => 'passive', 'parentId' => $parent->getId(), 'code' => 'BANK', 'isVisible' => true]);
        self::assertResponseIsSuccessful();
        $category = $this->em()->getRepository(BalanceCategory::class)->findOneBy([
            'companyId' => $company->getId(), 'code' => 'BANK',
        ]);
        self::assertInstanceOf(BalanceCategory::class, $category);
        self::assertSame('Расчётный счёт', $category->getName());
        self::assertSame(BalanceCategoryType::PASSIVE, $category->getType());
        self::assertSame($parent->getId(), $category->getParent()?->getId());
        self::assertTrue($category->isVisible());
    }

    public function testEditPersistsChangesAndClearsOptionalFields(): void
    {
        $client = static::createClient();
        $company = $this->loginOwner($client);
        $companyId = $company->getId();
        self::assertNotNull($companyId);
        $parent = BalanceCategoryBuilder::aBalanceCategory()->withCompanyId($companyId)->build();
        $category = BalanceCategoryBuilder::aBalanceCategory()->withIndex(2)
            ->withCompanyId($companyId)->withParent($parent)->withCode('OLD')->build();
        $this->em()->persist($parent);
        $this->em()->persist($category);
        $this->em()->flush();

        $client->request('GET', '/balance/structure/'.$category->getId().'/edit');
        self::assertResponseIsSuccessful();
        self::assertSame('OLD', $this->structureProps($client)['editor']['code']);
        $this->saveArticle($client, $category->getId(), ['name' => 'Обязательства', 'type' => 'passive', 'parentId' => null, 'code' => '', 'isVisible' => false]);
        self::assertResponseIsSuccessful();
        $updated = $this->em()->getRepository(BalanceCategory::class)->findOneBy([
            'companyId' => $company->getId(), 'id' => $category->getId(),
        ]);
        self::assertInstanceOf(BalanceCategory::class, $updated);
        self::assertSame('Обязательства', $updated->getName());
        self::assertSame(BalanceCategoryType::PASSIVE, $updated->getType());
        self::assertNull($updated->getParent());
        self::assertNull($updated->getCode());
        self::assertFalse($updated->isVisible());
    }

    #[DataProvider('invalidRequiredFields')]
    public function testCreateRejectsMissingRequiredFields(string $name, ?string $type): void
    {
        $client = static::createClient();
        $company = $this->loginOwner($client);
        $client->request('GET', '/balance/structure/new');
        $this->saveArticle($client, null, ['name' => $name, 'type' => $type ?? 'asset']);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('fields', (string) $client->getResponse()->getContent());
        self::assertSame(0, $this->em()->getRepository(BalanceCategory::class)->count([
            'companyId' => $company->getId(),
        ]));
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function invalidRequiredFields(): iterable
    {
        yield 'blank name' => ['', null];
        yield 'missing type' => ['Активы', ''];
    }

    #[DataProvider('formModes')]
    public function testDuplicateCodeRendersErrorWithoutSaving(bool $edit): void
    {
        $client = static::createClient();
        $company = $this->loginOwner($client);
        $companyId = $company->getId();
        self::assertNotNull($companyId);
        $existing = BalanceCategoryBuilder::aBalanceCategory()->withCompanyId($companyId)->withCode('TAKEN')->build();
        $target = BalanceCategoryBuilder::aBalanceCategory()->withIndex(2)->withCompanyId($companyId)
            ->withName('Исходное название')->withCode('ORIGINAL')->build();
        $this->em()->persist($existing);
        $this->em()->persist($target);
        $this->em()->flush();

        $url = $edit ? '/balance/structure/'.$target->getId().'/edit' : '/balance/structure/new';
        $client->request('GET', $url);
        $this->saveArticle($client, $edit ? $target->getId() : null, ['name' => 'Новое название', 'code' => 'TAKEN']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(2, $this->em()->getRepository(BalanceCategory::class)->count(['companyId' => $companyId]));
        $unchanged = $this->em()->getRepository(BalanceCategory::class)->findOneBy([
            'companyId' => $companyId, 'id' => $target->getId(),
        ]);
        self::assertInstanceOf(BalanceCategory::class, $unchanged);
        self::assertSame('Исходное название', $unchanged->getName());
        self::assertSame('ORIGINAL', $unchanged->getCode());
    }

    /** @return iterable<string, array{bool}> */
    public static function formModes(): iterable
    {
        yield 'create' => [false];
        yield 'edit' => [true];
    }

    #[DataProvider('formModes')]
    public function testExcessiveDepthRendersErrorWithoutSaving(bool $edit): void
    {
        $client = static::createClient();
        $company = $this->loginOwner($client);
        $companyId = $company->getId();
        self::assertNotNull($companyId);
        $parent = null;
        for ($level = 1; $level <= 4; ++$level) {
            $parent = BalanceCategoryBuilder::aBalanceCategory()->withIndex($level)
                ->withCompanyId($companyId)->withParent($parent)->build();
            $this->em()->persist($parent);
        }
        $target = BalanceCategoryBuilder::aBalanceCategory()->withIndex(6)->withCompanyId($companyId)
            ->withName('Исходное название')->build();
        $this->em()->persist($target);
        $this->em()->flush();

        $client->request('GET', $edit ? '/balance/structure/'.$target->getId().'/edit' : '/balance/structure/new');
        $this->saveArticle($client, $edit ? $target->getId() : null, ['name' => 'Новое название', 'parentId' => $parent->getId()]);
        self::assertResponseStatusCodeSame(422);
        $this->em()->clear();
        self::assertSame(5, $this->em()->getRepository(BalanceCategory::class)->count(['companyId' => $companyId]));
        $unchanged = $this->em()->getRepository(BalanceCategory::class)->findOneBy([
            'companyId' => $companyId, 'id' => $target->getId(),
        ]);
        self::assertInstanceOf(BalanceCategory::class, $unchanged);
        self::assertSame('Исходное название', $unchanged->getName());
        self::assertNull($unchanged->getParent());
    }

    /** @return array<string,mixed> */
    private function structureProps(KernelBrowser $client): array
    {
        return json_decode((string) $client->getCrawler()->filter('[data-island="balance-structure"]')->attr('data-props'), true, flags: \JSON_THROW_ON_ERROR);
    }

    /** @param array<string,mixed> $values */
    private function saveArticle(KernelBrowser $client, ?string $id, array $values): void
    {
        $props = $this->structureProps($client);
        $client->jsonRequest('POST', '/api/balance/articles'.($id ? '/'.$id : ''), $values + ['kind' => 'article', 'type' => 'asset', 'isVisible' => true], ['HTTP_X_CSRF_TOKEN' => $props['csrfToken']]);
    }

    private function loginOwner(KernelBrowser $client): Company
    {
        $user = UserBuilder::aUser()->build();
        $company = CompanyBuilder::aCompany()->withOwner($user)->build();
        $this->em()->persist($user);
        $this->em()->persist($company);
        $this->em()->flush();
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        return $company;
    }

    public function testIndexProvidesArchiveAndRestoreActions(): void
    {
        $client = static::createClient();
        $container = static::getContainer();
        $em = $container->get('doctrine.orm.entity_manager');
        $hasher = $container->get(UserPasswordHasherInterface::class);

        $user = new User(Uuid::uuid4()->toString());
        $user->setEmail('balance-test@example.com');
        $user->setPassword($hasher->hashPassword($user, 'password'));
        $company = new Company(Uuid::uuid4()->toString(), $user);
        $company->setName('BalanceCo');

        $category = new BalanceCategory(Uuid::uuid4()->toString(), $company->getId());
        $category->setName('Активы');
        $category->setType(BalanceCategoryType::ASSET);

        $em->persist($user);
        $em->persist($company);
        $em->persist($category);
        $em->flush();

        $client->loginUser($user);
        $client->request('GET', '/balance/structure/');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-balance-root] table');
        $raw = $client->getCrawler()->filter('[data-island="balance-structure"]')->attr('data-props');
        self::assertNotNull($raw);
        $leaf = json_decode($raw, true, flags: \JSON_THROW_ON_ERROR)['items'][0];
        self::assertSame($category->getId(), $leaf['id']);
        foreach (['1', '0'] as $archive) {
            $client->request('POST', $leaf['actions']['archiveUrl'], [
                '_token' => $leaf['actions']['archiveToken'],
                'archive' => $archive,
            ]);
            self::assertResponseRedirects('/balance/structure/');
            self::assertSame('1' === $archive, $this->em()->getConnection()->fetchOne(
                'SELECT is_archived FROM balance_articles WHERE company_id = ? AND id = ?',
                [$company->getId(), $leaf['id']],
            ));
        }
    }
}
