<?php

declare(strict_types=1);

namespace App\Tests\Functional\Company;

use App\Company\Entity\Company;
use App\Company\Entity\CompanyMember;
use App\Company\Entity\CompanyRole;
use App\Company\Entity\User;
use App\Company\Security\AccessLevel;
use App\Company\Security\Module;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Form;

/**
 * Изменение, отправленное со страницы одной компании, не должно выполниться в другой: доступ к первой
 * закрыли и сервис выбрал замену, либо пользователь переключился в соседней вкладке.
 * Компанию страницы (`data-page-company`) к запросу добавляет assets/page_company.js: полем формы или заголовком.
 */
final class StalePageWriteTest extends WebTestCaseBase
{
    private const FORM_URL = '/catalog/products/new';

    private KernelBrowser $client;
    private User $user;
    private Company $own;
    private Company $foreign;
    private CompanyMember $membership;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();

        $this->user = UserBuilder::aUser()->withIndex(341)->withEmail('replaced-write@example.test')->withRoles(['ROLE_COMPANY_OWNER'])->build();
        $stranger = UserBuilder::aUser()->withIndex(342)->withEmail('replaced-write-owner@example.test')->withRoles(['ROLE_COMPANY_OWNER'])->build();
        $this->own = CompanyBuilder::aCompany()->withIndex(341)->withOwner($this->user)->withName('Запасная')->build();
        $this->user->addCompany($this->own);
        $this->foreign = CompanyBuilder::aCompany()->withIndex(342)->withOwner($stranger)->withName('Отозванная')->build();
        $role = new CompanyRole('0190f2a4-0000-7000-8000-000000000341', 'Каталог', [Module::CATALOG->value => AccessLevel::WRITE->value], $this->foreign);
        $this->membership = CompanyMemberBuilder::aMember()
            ->withId('0190f2a4-0000-7000-9000-000000000341')
            ->withCompany($this->foreign)
            ->withUser($this->user)
            ->withRole(CompanyMember::ROLE_OPERATOR)
            ->withAccessRole($role)
            ->build();
        foreach ([$this->user, $stranger, $this->own, $this->foreign, $role, $this->membership] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();

        $this->client->loginUser($this->user);
        $this->setClientSessionValue($this->client, 'active_company_id', $this->foreign->getId());
    }

    public function testFormOpenedBeforeRevocationIsNotSavedToFallbackCompany(): void
    {
        $form = $this->openForm();
        $this->revoke();

        $this->client->submit($form);

        self::assertResponseRedirects('/', 303);
        self::assertSame(0, $this->products());

        // Следующая страница объясняет обе вещи: действие не выполнено и какая компания выбрана.
        $this->client->followRedirect();
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.toast-body', 'Действие не выполнено');
        self::assertStringContainsString('«Запасная»', $crawler->filter('[data-test="company-replaced-notice"]')->text());

        // Пользователь видел, где он теперь: запись снова доступна и идёт в показанную компанию.
        $this->client->submit($this->openForm());
        self::assertMatchesRegularExpression('~^/catalog/products/[0-9a-f-]{36}$~', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertSame(1, $this->products());
    }

    public function testRequestWithoutPageDoesNotUnlockStaleForm(): void
    {
        $form = $this->openForm();
        $this->revoke();

        // Компанию заменил запрос, который ничего не показал пользователю (редирект, фоновый XHR).
        $this->client->request('GET', '/');
        self::assertSame($this->own->getId(), $this->client->getRequest()->getSession()->get('active_company_id'));

        $this->client->submit($form);
        self::assertResponseRedirects('/', 303);

        $this->client->xmlHttpRequest('POST', self::FORM_URL);
        self::assertResponseStatusCodeSame(409);
        $error = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame('active_company_replaced', $error['error']['code']);
        self::assertStringContainsString('Откройте нужный раздел заново', $error['message']);
        self::assertSame(0, $this->products());
    }

    public function testScriptDoesNotConsumeNotice(): void
    {
        $this->openForm();
        $this->revoke();
        $script = ['HTTP_SEC_FETCH_DEST' => 'empty'];

        // fetch без XHR-заголовков: 303 он прошёл бы молча и прочитал уведомление вместо пользователя.
        $this->client->request('POST', self::FORM_URL, server: $script);
        self::assertResponseStatusCodeSame(409);
        // Страница, скачанная скриптом (фильтр, пагинация), уведомление тоже не снимает.
        $crawler = $this->client->request('GET', self::FORM_URL, server: $script);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-test="company-replaced-notice"]'));
        // HEAD рендерит ту же страницу, но тело ответа не уходит.
        $this->client->request('HEAD', self::FORM_URL);
        $this->client->request('POST', self::FORM_URL, server: $script);
        self::assertResponseStatusCodeSame(409);

        $crawler = $this->client->request('GET', self::FORM_URL, server: ['HTTP_SEC_FETCH_DEST' => 'document']);
        self::assertCount(1, $crawler->filter('[data-test="company-replaced-notice"]'));
    }

    public function testFormOfCompanyBeingDeletedIsNotSavedToFallbackCompany(): void
    {
        $form = $this->openForm();
        $this->em()->getConnection()->executeStatement('UPDATE companies SET deletion_requested_at = NOW() WHERE id = ?', [$this->foreign->getId()]);
        $this->em()->clear();

        $this->client->submit($form);

        self::assertResponseRedirects('/', 303);
        self::assertSame(0, $this->products());
    }

    public function testPageNamesItsCompany(): void
    {
        $crawler = $this->client->request('GET', self::FORM_URL);
        self::assertSame($this->foreign->getId(), $crawler->filter('.page')->attr('data-page-company'));
    }

    public function testFormOfAnotherCompanyIsNotSavedAfterSwitchInAnotherTab(): void
    {
        $values = $this->openForm()->getPhpValues();
        $this->setClientSessionValue($this->client, 'active_company_id', $this->own->getId());
        // Соседняя вкладка уже показала страницу новой компании.
        $this->client->request('GET', self::FORM_URL);

        $this->client->request('POST', self::FORM_URL, $values + ['_page_company' => $this->foreign->getId()]);
        self::assertResponseRedirects('/', 303);
        self::assertSame(0, $this->products());
        $this->client->followRedirect();
        $this->client->followRedirect();
        self::assertSelectorTextContains('.toast-body', 'страница открыта для другой компании');
        self::assertSelectorTextContains('.toast-body', '«Запасная»');

        $this->client->request('POST', self::FORM_URL, $values, server: ['HTTP_X_PAGE_COMPANY' => $this->foreign->getId(), 'HTTP_SEC_FETCH_DEST' => 'empty']);
        self::assertResponseStatusCodeSame(409);
        $error = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame('company_changed', $error['error']['code']);
        self::assertSame(0, $this->products());

        // Вернулся на компанию страницы — та же форма сохраняется в неё.
        $this->setClientSessionValue($this->client, 'active_company_id', $this->foreign->getId());
        $this->client->request('POST', self::FORM_URL, $values + ['_page_company' => $this->foreign->getId()]);
        self::assertMatchesRegularExpression('~^/catalog/products/[0-9a-f-]{36}$~', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertSame(0, $this->products());
        self::assertSame(1, $this->products($this->foreign));
        $this->client->request('POST', self::FORM_URL, server: ['HTTP_X_PAGE_COMPANY' => $this->foreign->getId(), 'HTTP_SEC_FETCH_DEST' => 'empty']);
        self::assertResponseIsSuccessful();
    }

    public function testFormReopenedWithBackAfterNoticeIsNotSaved(): void
    {
        $values = $this->openForm()->getPhpValues();
        $this->revoke();
        $crawler = $this->client->request('GET', self::FORM_URL);
        self::assertCount(1, $crawler->filter('[data-test="company-replaced-notice"]'));

        $this->client->request('POST', self::FORM_URL, $values + ['_page_company' => $this->foreign->getId()]);

        self::assertResponseRedirects('/', 303);
        self::assertSame(0, $this->products());
    }

    public function testPageFieldDoesNotReachController(): void
    {
        $this->client->request('POST', self::FORM_URL, ['_page_company' => $this->foreign->getId()]);

        self::assertResponseIsSuccessful();
        self::assertFalse($this->client->getRequest()->request->has('_page_company'));
    }

    public function testRoutesWithExplicitCompanyAreNotBlocked(): void
    {
        $this->revoke();

        // Компанию здесь называет сам запрос, а не сессия; отказ — обычный отказ маршрута, не замена компании.
        $this->client->xmlHttpRequest('POST', '/invite/unknown-token/accept');
        self::assertResponseStatusCodeSame(404);
        $this->client->xmlHttpRequest('POST', '/api/partners/select');
        self::assertResponseStatusCodeSame(403);
        $ownEditUrl = '/company/'.$this->own->getId().'/edit';
        $this->client->request('POST', $ownEditUrl, ['company' => ['name' => '']]);
        self::assertFalse($this->client->getResponse()->isRedirect('/'), 'форма своей компании сохраняется в неё же');
        $this->setClientSessionValue($this->client, 'active_company_id', $this->foreign->getId());
        $this->client->request('POST', '/company/active', [
            '_token' => $this->csrfToken($this->client, 'company_set_active'),
            'company_id' => $this->own->getId(),
        ], server: ['HTTP_REFERER' => 'http://localhost'.self::FORM_URL]);
        self::assertResponseRedirects('http://localhost'.self::FORM_URL);

        // Личные настройки от компании не зависят: страница любой компании их меняет.
        $this->client->request('POST', '/settings/ui-mode', ['mode' => 'legacy', '_page_company' => $this->foreign->getId()]);
        self::assertResponseStatusCodeSame(403, 'отказ маршрута (CSRF), а не компании');
        // Отзыв доступа MCP — по владельцу подключения, а не по активной компании.
        $this->client->request('POST', '/integrations/mcp/0190f2a4-0000-7000-8000-000000000999/revoke', ['_page_company' => $this->foreign->getId()]);
        self::assertFalse($this->client->getResponse()->isRedirect('/'), 'отказ маршрута, а не компании');
    }

    private function openForm(): Form
    {
        $crawler = $this->client->request('GET', self::FORM_URL);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="product"]')->form();
        $form['product[name]'] = 'Отправлено после отзыва';
        $form['product[sku]'] = 'STALE-1';
        $form['product[purchasePrice]'] = '10';

        return $form;
    }

    private function revoke(): void
    {
        $this->em()->getConnection()->executeStatement('UPDATE company_members SET status = ? WHERE id = ?', [CompanyMember::STATUS_DISABLED, $this->membership->getId()]);
        $this->em()->clear();
    }

    private function products(?Company $company = null): int
    {
        $this->em()->clear();

        return (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM products WHERE company_id = ?', [($company ?? $this->own)->getId()]);
    }
}
