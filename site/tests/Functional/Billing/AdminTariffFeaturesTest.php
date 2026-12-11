<?php

declare(strict_types=1);

namespace App\Tests\Functional\Billing;

use App\Company\Entity\User;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;

/**
 * Настройки тарифов в админке: какие функции входят в тариф.
 */
final class AdminTariffFeaturesTest extends WebTestCaseBase
{
    private const URL = '/admin/billing/tariffs';

    private KernelBrowser $client;
    private User $admin;
    private User $owner;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->admin = UserBuilder::aUser()->withIndex(1)->withEmail('admin+tariffs@example.test')->withRoles(['ROLE_ADMIN'])->build();
        $this->owner = UserBuilder::aUser()->withIndex(2)->build();
        $this->em()->persist($this->admin);
        $this->em()->persist($this->owner);
        $this->em()->flush();
        $this->em()->clear();
    }

    public function testFunctionIsTurnedOnAndOffForTariff(): void
    {
        $this->client->loginUser($this->admin, 'admin');
        $crawler = $this->client->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('ИИ-перепроверка статей ДДС', $crawler->filter('[data-tariff-feature="cash_category_ai_check"]')->text());
        self::assertCount(6, $crawler->filter('[data-tariff-feature="cash_category_ai_check"] input[type=checkbox]'));
        self::assertCount(0, $crawler->filter('input[type=checkbox][checked]'), 'По умолчанию функция выключена во всех тарифах.');
        self::assertCount(1, $crawler->filter('.app-sidebar a.is-active[href="'.self::URL.'"]'));

        $this->toggle(true);
        self::assertSame(['pro'], $this->tariffsWithFeature());
        self::assertStringContainsString('Функции тарифов сохранены', (string) $this->client->followRedirect()->text());
        $crawler = $this->client->request('GET', self::URL);
        self::assertSame('features[pro][]', $crawler->filter('input[type=checkbox][checked]')->attr('name'));

        $this->toggle(false);
        self::assertSame([], $this->tariffsWithFeature());
    }

    /** @return iterable<string, array{mixed}> */
    public static function unknownValues(): iterable
    {
        yield 'тариф' => [['nope' => ['cash_category_ai_check']]];
        yield 'функция' => [['pro' => ['nope']]];
        yield 'не список' => [['base' => 'cash_category_ai_check']];
    }

    #[DataProvider('unknownValues')]
    public function testUnknownTariffAndFunctionChangeNothing(mixed $features): void
    {
        $this->client->loginUser($this->admin, 'admin');
        $this->toggle(true);
        $token = (string) $this->client->request('GET', self::URL)->filter('input[name=_token]')->attr('value');

        $this->client->request('POST', self::URL, ['_token' => $token, 'features' => $features]);

        self::assertResponseRedirects(self::URL);
        self::assertSame(['pro'], $this->tariffsWithFeature());
    }

    public function testBadTokenIsRejected(): void
    {
        $this->client->loginUser($this->admin, 'admin');
        $this->client->request('POST', self::URL, ['_token' => 'wrong', 'features' => ['pro' => ['cash_category_ai_check']]]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->tariffsWithFeature());
    }

    public function testNonAdminHasNoAccess(): void
    {
        $this->client->loginUser($this->owner, 'admin');
        $this->client->request('GET', self::URL);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', self::URL);
        self::assertResponseStatusCodeSame(403);
    }

    private function toggle(bool $on): void
    {
        $form = $this->client->request('GET', self::URL)->selectButton('Сохранить')->form();
        // Чекбоксы с именем на [] DomCrawler нумерует.
        $checkbox = $form['features[pro][0]'];
        self::assertInstanceOf(ChoiceFormField::class, $checkbox);
        $on ? $checkbox->tick() : $checkbox->untick();
        $this->client->submit($form);
        self::assertResponseRedirects(self::URL);
    }

    /** @return list<string> */
    private function tariffsWithFeature(): array
    {
        /** @var list<string> $codes */
        $codes = $this->em()->getConnection()->fetchFirstColumn("SELECT code FROM billing_tariffs WHERE jsonb_exists(features::jsonb, 'cash_category_ai_check') ORDER BY code");

        return $codes;
    }
}
