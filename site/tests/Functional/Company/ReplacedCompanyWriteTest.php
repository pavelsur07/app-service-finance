<?php

declare(strict_types=1);

namespace App\Tests\Functional\Company;

use App\Company\Entity\Company;
use App\Company\Entity\CompanyMember;
use App\Company\Entity\CompanyRole;
use App\Company\Entity\Counterparty;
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
 * Доступ к активной компании отозвали, пока у пользователя открыта её страница. Отправленное
 * с неё изменение не должно выполниться в компании, которую сервис выбрал взамен.
 */
final class ReplacedCompanyWriteTest extends WebTestCaseBase
{
    private const FORM_URL = '/counterparties/new';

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
        $role = new CompanyRole('0190f2a4-0000-7000-8000-000000000341', 'Финансы', [Module::FINANCE->value => AccessLevel::WRITE->value], $this->foreign);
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
        self::assertSame(0, $this->counterparties());

        // Следующая страница объясняет обе вещи: действие не выполнено и какая компания выбрана.
        $this->client->followRedirect();
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.toast-body', 'Действие не выполнено');
        self::assertStringContainsString('«Запасная»', $crawler->filter('[data-test="company-replaced-notice"]')->text());

        // Пользователь видел, где он теперь: запись снова доступна и идёт в показанную компанию.
        $this->client->submit($this->openForm());
        self::assertResponseRedirects('/counterparties/');
        self::assertSame(1, $this->counterparties());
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
        self::assertStringContainsString('Обновите страницу', $error['message']);
        self::assertSame(0, $this->counterparties());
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
        self::assertSame(0, $this->counterparties());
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
    }

    private function openForm(): Form
    {
        $crawler = $this->client->request('GET', self::FORM_URL);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="counterparty"]')->form();
        $form['counterparty[name]'] = 'ООО Отправлено после отзыва';

        return $form;
    }

    private function revoke(): void
    {
        $this->em()->getConnection()->executeStatement('UPDATE company_members SET status = ? WHERE id = ?', [CompanyMember::STATUS_DISABLED, $this->membership->getId()]);
        $this->em()->clear();
    }

    private function counterparties(): int
    {
        $this->em()->clear();

        return $this->em()->getRepository(Counterparty::class)->count(['company' => $this->own->getId()]);
    }
}
