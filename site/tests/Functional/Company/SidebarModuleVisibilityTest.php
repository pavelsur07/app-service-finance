<?php

declare(strict_types=1);

namespace App\Tests\Functional\Company;

use App\Company\Entity\Company;
use App\Company\Entity\CompanyMember;
use App\Company\Entity\CompanyRole;
use App\Company\Entity\User;
use App\Company\Facade\CompanyModules;
use App\Company\Security\AccessLevel;
use App\Company\Security\Module;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;

/**
 * Меню скрывает разделы недоступных модулей.
 *
 * До Stage 5 участник с ограниченным шаблоном видел полный сайдбар и получал 403 по клику:
 * гейты работали, а навигация врала. Здесь проверяется, что пункт исчезает, а не просто
 * перестаёт открываться.
 *
 * Проверки ограничены контейнером `#sidebar-menu`: слово «Маркетплейсы» встречается и в
 * заголовке страницы, поэтому поиск по всему HTML давал бы ложный green.
 *
 * Здесь же — граница меню и шапки: блока «Компания» в меню нет, компания выбирается в шапке.
 */
final class SidebarModuleVisibilityTest extends WebTestCaseBase
{
    private const FINANCE_URL = '/finance/cash-transactions/';
    private const MARKETPLACE_URL = '/marketplace';

    public function testFinanceOnlyMemberDoesNotSeeMarketplaceSections(): void
    {
        $client = static::createClient();

        [$company, $memberUser] = $this->seedMember('finance', [Module::FINANCE->value => AccessLevel::READ->value], 1);

        $client->loginUser($memberUser);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        $crawler = $client->request('GET', self::FINANCE_URL);
        self::assertResponseIsSuccessful();

        $sidebar = $this->sidebarText($crawler);

        $mail = $crawler->filter('#sidebar-menu .vf-sidebar-user__mail');
        self::assertSame($memberUser->getEmail(), $mail->text());
        self::assertSame($memberUser->getEmail(), $mail->attr('title'));
        $form = $crawler->filter('#sidebar-menu .vf-sidebar-user form[action="/logout"][method="post"]');
        self::assertCount(1, $form);
        self::assertNotEmpty($form->filter('input[name="_csrf_token"]')->attr('value'));
        self::assertSame('Выйти', $form->selectButton('Выйти')->text());

        self::assertStringContainsString('Деньги', $sidebar);
        self::assertStringNotContainsString('Кредиты', $sidebar);
        self::assertStringContainsString('Отчёты', $sidebar);
        self::assertStringContainsString('href="/balance/"', $sidebar, 'Раздел «Баланс» должен быть в меню.');
        self::assertStringContainsString('Структура баланса', $sidebar);
        // Финансовые raw-отчёты доступны этому участнику, значит должны быть и в меню.
        self::assertStringContainsString('Отладка', $sidebar);
        self::assertStringNotContainsString('Маркетплейсы', $sidebar);
        self::assertStringNotContainsString('Загрузка данных', $sidebar);
        self::assertStringNotContainsString('Маркетплейс интеграций', $sidebar);
        self::assertStringNotContainsString('Каталог / Товары', $sidebar);
        self::assertStringNotContainsString('Компания и доступы', $sidebar);
        // Документы 1С — всем с доступом к финансам, подключения — только владельцу.
        self::assertCount(1, $crawler->filter('#navbar-onec a[href="/onec/documents"]'));
        self::assertCount(0, $crawler->filter('#sidebar-menu a[href="/onec/connections"]'));
    }

    public function testMarketplaceOnlyMemberDoesNotSeeFinanceSections(): void
    {
        $client = static::createClient();

        [$company, $memberUser] = $this->seedMember(
            'marketplace',
            [Module::MARKETPLACE->value => AccessLevel::READ->value],
            2,
        );

        $client->loginUser($memberUser);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        $crawler = $client->request('GET', self::MARKETPLACE_URL);
        self::assertResponseIsSuccessful();

        $sidebar = $this->sidebarText($crawler);

        self::assertStringContainsString('Маркетплейсы', $sidebar);
        self::assertStringContainsString('Загрузка данных', $sidebar);
        self::assertStringNotContainsString('Доходы и расходы', $sidebar);
        self::assertStringNotContainsString('Категории ДДС', $sidebar);
        self::assertStringNotContainsString('href="/balance/"', $sidebar);
        self::assertStringNotContainsString('Структура баланса', $sidebar);
        self::assertStringNotContainsString('Журнал импорта', $sidebar);
        self::assertStringNotContainsString('1С:Предприятие', $sidebar);
        self::assertStringNotContainsString('Отладка', $sidebar);
        self::assertStringNotContainsString('Компания и доступы', $sidebar);
    }

    public function testCatalogItemIsVisibleOnlyWithCatalogAccess(): void
    {
        $client = static::createClient();

        [$company, $memberUser] = $this->seedMember(
            'finance-catalog',
            [
                Module::FINANCE->value => AccessLevel::READ->value,
                Module::CATALOG->value => AccessLevel::READ->value,
            ],
            3,
        );

        $client->loginUser($memberUser);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        $crawler = $client->request('GET', self::FINANCE_URL);
        self::assertResponseIsSuccessful();

        $sidebar = $this->sidebarText($crawler);

        // Общий блок «Справочники» показывает и финансовые пункты, и пункт каталога.
        self::assertStringContainsString('Категории ДДС', $sidebar);
        self::assertStringContainsString('Каталог / Товары', $sidebar);

        // Ссылка на каталог реально присутствует, а не только текст.
        self::assertGreaterThan(
            0,
            $crawler->filter('#sidebar-menu a[href="/catalog/products"]')->count(),
            'В сайдбаре нет ссылки на каталог товаров.',
        );
    }

    public function testOwnerSeesAllSectionsExceptDealsAndLoans(): void
    {
        $client = static::createClient();

        [$company, $owner] = $this->seedOwner(40, 'Sidebar Owner Company');

        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        $crawler = $client->request('GET', self::FINANCE_URL);
        self::assertResponseIsSuccessful();

        $sidebar = $this->sidebarText($crawler);

        self::assertStringNotContainsString('Сделки', $sidebar);
        self::assertStringNotContainsString('Кредиты', $sidebar);

        $sections = ['Деньги', 'Доходы и расходы', 'Отчёты', 'Отладка', 'Маркетплейсы',
            'Загрузка данных', 'Каталог / Товары', 'Компания и доступы'];
        foreach ($sections as $section) {
            self::assertStringContainsString($section, $sidebar, sprintf('Владелец не видит раздел «%s»', $section));
        }

        // Пункты владельца зависят от active_company в сайдбаре.
        self::assertCount(1, $crawler->filter('#sidebar-menu a[href="/settings/api"]'), 'Владелец не видит пункт «API».');
        self::assertCount(1, $crawler->filter('#sidebar-menu a[href="/onec/connections"]'), 'Владелец не видит пункт «Подключения 1С».');
    }

    /** Группа 1С — документы и подключения базы; загрузка файла выписки остаётся в «Импорте». */
    public function testOneCGroupHoldsDocumentsAndConnections(): void
    {
        $client = static::createClient();

        [$company, $owner] = $this->seedOwner(42, 'OneC Menu Company');

        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        foreach (['/onec/documents', '/onec/connections'] as $url) {
            $crawler = $client->request('GET', $url);
            self::assertResponseIsSuccessful();

            self::assertSame(
                ['/onec/documents' => 'Документы', '/onec/connections' => 'Подключения 1С'],
                array_column($crawler->filter('#navbar-onec a.dropdown-item')->each(static fn ($item) => [$item->attr('href'), $item->text()]), 1, 0),
            );
            self::assertCount(1, $crawler->filter('#navbar-onec.show'), 'Группа не раскрыта на своей странице.');
            self::assertSame([$url], $crawler->filter('#navbar-onec a.dropdown-item.active')->each(static fn ($item) => $item->attr('href')));
            self::assertCount(1, $crawler->filter('#sidebar-menu a[href="/cash/import/bank1c"]'), 'Импорт выписок пропал из меню.');
        }

        $crawler = $client->request('GET', '/onec/documents');
        self::assertCount(1, $crawler->filter('.empty a[href="/onec/connections/new"]'), 'Владельцу не предложено подключить 1С.');

        // Без модуля 1С группы нет, а загрузка файла выписки остаётся: это часть Cash.
        static::getContainer()->get(CompanyModules::class)->replace((string) $company->getId(), ['onec'], (string) $owner->getId());
        $crawler = $client->request('GET', '/cash/import/bank1c');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('1С:Предприятие', $crawler->filter('#sidebar-menu')->text());
        self::assertCount(1, $crawler->filter('#sidebar-menu a[href="/cash/import/bank1c"]'));
        $client->request('GET', '/onec/documents');
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * Блок «Компания» убран из меню: компания видна и меняется только в шапке,
     * поэтому шапка не прячется на узком экране.
     */
    public function testCompanyIsSwitchedInHeaderNotInSidebar(): void
    {
        $client = static::createClient();

        [$company, $owner] = $this->seedOwner(41, 'Header Company');

        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        $crawler = $client->request('GET', self::FINANCE_URL);
        self::assertResponseIsSuccessful();

        self::assertCount(0, $crawler->filter('#sidebar-menu .vf-sidebar-footer'));
        self::assertStringNotContainsString('Переключить ->', $crawler->filter('#sidebar-menu')->text());
        self::assertCount(1, $crawler->filter('#sidebar-menu .vf-sidebar-user form[action="/logout"][method="post"]'));

        $header = $crawler->filter('.page-wrapper > header.navbar');
        self::assertCount(1, $header);
        self::assertStringNotContainsString('d-none', (string) $header->attr('class'), 'Шапка с выбором компании скрыта на узком экране.');

        // Список и переключение — HeaderCompanySwitchTest; здесь у владельца одна компания.
        self::assertSame('Header Company', trim($header->filter('.vf-company-switch')->text()));
    }

    /**
     * Компания добавлена и в обратную коллекцию владельца: сайдбар и шапка читают
     * `app.user.companies`, а в тесте пользователь берётся из identity map без перечитывания.
     *
     * @return array{0: Company, 1: User}
     */
    private function seedOwner(int $index, string $companyName): array
    {
        $owner = UserBuilder::aUser()
            ->withIndex($index)
            ->withEmail(sprintf('sidebar-owner-%d@example.test', $index))
            ->withRoles(['ROLE_COMPANY_OWNER'])
            ->build();
        $company = CompanyBuilder::aCompany()->withIndex($index)->withOwner($owner)->withName($companyName)->build();
        $owner->addCompany($company);

        $em = $this->em();
        $em->persist($owner);
        $em->persist($company);
        $em->flush();

        return [$company, $owner];
    }

    private function sidebarText(\Symfony\Component\DomCrawler\Crawler $crawler): string
    {
        $sidebar = $crawler->filter('#sidebar-menu');
        self::assertGreaterThan(0, $sidebar->count(), 'Контейнер сайдбара #sidebar-menu не найден.');

        return $sidebar->html();
    }

    /**
     * @param array<string, string> $permissions
     *
     * @return array{0: Company, 1: User}
     */
    private function seedMember(string $slug, array $permissions, int $index): array
    {
        $owner = UserBuilder::aUser()
            ->withIndex(50 + $index)
            ->withEmail(sprintf('sidebar-owner-%s@example.test', $slug))
            ->withRoles(['ROLE_COMPANY_OWNER'])
            ->build();
        $company = CompanyBuilder::aCompany()
            ->withIndex(50 + $index)
            ->withOwner($owner)
            ->withName('Sidebar Company '.$slug)
            ->build();

        $role = new CompanyRole(Uuid::uuid4()->toString(), 'Шаблон '.$slug, $permissions, $company);

        $memberUser = UserBuilder::aUser()
            ->withIndex(60 + $index)
            ->withEmail(sprintf('sidebar-member-%s@example.test', $slug))
            ->withRoles(['ROLE_COMPANY_USER'])
            ->build();
        $member = CompanyMemberBuilder::aMember()
            ->withId(Uuid::uuid4()->toString())
            ->withCompany($company)
            ->withUser($memberUser)
            ->withRole(CompanyMember::ROLE_OPERATOR)
            ->withStatus(CompanyMember::STATUS_ACTIVE)
            ->withAccessRole($role)
            ->build();

        $em = $this->em();
        $em->persist($owner);
        $em->persist($company);
        $em->persist($role);
        $em->persist($memberUser);
        $em->persist($member);
        $em->flush();

        return [$company, $memberUser];
    }
}
