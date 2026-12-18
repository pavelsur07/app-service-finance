<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller;

use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Functional\Cash\Api\AutoRule\AutoRuleApiTestTrait;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Routing\RouterInterface;

/**
 * Страницы раздела «Автоправила ДДС» — оболочки React-острова `cash-auto-rules`: прежние адреса и права,
 * страница — `data-page`, данные остров берёт из /api/cash/auto-rules/*.
 */
final class CashAutoRulePageShellTest extends WebTestCaseBase
{
    use AutoRuleApiTestTrait;

    private const RULE = '66666666-6666-6666-6666-666666666611';
    private const BASE = '/cash-transaction-auto-rules';

    public function testEveryPageRendersIslandWithItsProps(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->fixtures(9401);
        $this->fixtures(9402, Uuid::uuid4()->toString()); // статьи другой компании в пропсы не попадают
        $this->em()->flush();
        $this->login($client, $user, $company);
        $candidate = str_repeat('a', 64);
        $transaction = Uuid::uuid7()->toString();
        $search = Uuid::uuid7()->toString();

        $pages = [
            ['/', 'list', 'Автоправила ДДС', ['categories' => [
                ['id' => '59401000-0000-4000-8000-000000000001', 'name' => 'Аренда', 'level' => 1, 'parentId' => null],
                ['id' => '59401000-0000-4000-8000-000000000002', 'name' => 'Офис', 'level' => 2, 'parentId' => '59401000-0000-4000-8000-000000000001'],
            ]]],
            ['/new', 'form', 'Новое автоправило', ['query' => []]],
            ['/new?candidate='.$candidate.'&fromTransaction=+'.$transaction.'+', 'form', 'Новое автоправило', ['query' => ['candidate' => $candidate, 'fromTransaction' => $transaction]]],
            ['/'.self::RULE.'/edit', 'form', 'Изменить автоправило', ['ruleId' => self::RULE, 'query' => []]],
            ['/'.self::RULE.'/edit?exclusion='.$search, 'form', 'Изменить автоправило', ['ruleId' => self::RULE, 'query' => ['exclusion' => $search]]],
            ['/'.self::RULE.'/check', 'check', 'Проверка правила — Правило аренды', ['ruleId' => self::RULE]],
            ['/'.self::RULE.'/quality/1/corrected', 'quality', 'Исправленные человеком операции — Правило аренды', ['ruleId' => self::RULE, 'revision' => 1, 'metric' => 'corrected']],
            ['/quality', 'company-quality', 'Качество автоправил ДДС', []],
            ['/quality/operations/no_match', 'coverage', 'Операции без подходящего правила статьи', ['metric' => 'no_match']],
            ['/candidates', 'candidates', 'Кандидаты автоправил ДДС', []],
            ['/merchant-aliases?transaction='.$transaction, 'aliases', 'Продавцы в выписках', []],
        ];
        foreach ($pages as [$path, $page, $title, $expected]) {
            [$island, $props] = $this->open($client, self::BASE.$path);
            self::assertSame($page, $island->attr('data-page'), $path);
            self::assertStringContainsString($title, $client->getCrawler()->filter('title')->text(), $path);
            self::assertNotSame('', $props['csrfToken'], $path);
            self::assertTrue($props['canWrite'], $path);
            unset($props['csrfToken'], $props['canWrite']);
            self::assertSame($expected, $props, $path);
        }
        // Пустой `query` — объект, а не массив: остров читает его как словарь.
        $client->request('GET', self::BASE.'/new');
        self::assertStringContainsString('"query":{}', (string) $client->getCrawler()->filter('[data-island]')->attr('data-props'));
    }

    public function testRuleOfAnotherCompanyOrUnknownRevisionIsNotFound(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->fixtures(9403);
        [, $foreign] = $this->fixtures(9404, Uuid::uuid4()->toString());
        $this->em()->flush();
        $foreignRule = $this->em()->getRepository(CashTransactionAutoRule::class)->findOneBy(['company' => $foreign]);
        self::assertInstanceOf(CashTransactionAutoRule::class, $foreignRule);
        $this->login($client, $user, $company);

        foreach (['/edit', '/check', '/quality/1/assigned'] as $suffix) {
            $client->request('GET', self::BASE.'/'.$foreignRule->getId().$suffix);
            self::assertResponseStatusCodeSame(404, $suffix);
        }
        $client->request('GET', self::BASE.'/'.Uuid::uuid4()->toString().'/check');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', self::BASE.'/'.self::RULE.'/quality/2/assigned');
        self::assertResponseStatusCodeSame(404, 'Версии 2 у правила ещё нет.');
    }

    public function testPagePermissionsAreAsBefore(): void
    {
        $client = static::createClient();
        $client->request('GET', self::BASE.'/candidates');
        self::assertResponseRedirects();

        [, $company] = $this->fixtures(9405);
        $this->em()->flush();

        // Без доступа к финансам закрыт весь раздел: модульный гейт Cash (ModuleAccessSubscriber) срабатывает до атрибутов страниц.
        $this->login($client, $this->member($company, 9406, ''), $company);
        foreach (['/', '/'.self::RULE.'/check', '/new', '/'.self::RULE.'/edit', '/'.self::RULE.'/quality/1/assigned', '/quality', '/quality/operations/eligible', '/candidates', '/merchant-aliases'] as $path) {
            $client->request('GET', self::BASE.$path);
            self::assertResponseStatusCodeSame(403, $path);
        }

        // Чтение финансов: открываются все страницы, включая параметры кандидата, операции и исключения; кнопки изменения скрыты.
        $this->login($client, $this->member($company, 9407, 'read'), $company);
        foreach (['/', '/'.self::RULE.'/check', '/new?candidate='.str_repeat('a', 64).'&fromTransaction='.Uuid::uuid7()->toString(), '/'.self::RULE.'/edit?exclusion='.Uuid::uuid7()->toString(),
            '/'.self::RULE.'/quality/1/assigned', '/quality', '/quality/operations/eligible', '/candidates', '/merchant-aliases'] as $path) {
            self::assertFalse($this->open($client, self::BASE.$path)[1]['canWrite'], $path);
        }
    }

    public function testHtmlFormRoutesReplacedByApiAreGone(): void
    {
        $client = static::createClient();
        $routes = static::getContainer()->get(RouterInterface::class)->getRouteCollection();
        foreach (['cash_transaction_auto_rule_disable', 'cash_transaction_auto_rule_delete', 'cash_transaction_auto_rule_enable',
            'cash_transaction_auto_rule_candidate_dismiss', 'cash_transaction_auto_rule_phrase_request'] as $name) {
            self::assertNull($routes->get($name), $name);
        }
        foreach (['cash_transaction_auto_rule_new', 'cash_transaction_auto_rule_edit', 'cash_merchant_aliases'] as $name) {
            self::assertSame(['GET'], $routes->get($name)?->getMethods(), $name);
        }

        [$user, $company] = $this->fixtures(9408);
        $this->em()->flush();
        $this->login($client, $user, $company);
        foreach (['/new', '/'.self::RULE.'/edit', '/merchant-aliases'] as $path) {
            $client->request('POST', self::BASE.$path);
            self::assertResponseStatusCodeSame(405, $path);
        }
    }

    /** @return array{0: \Symfony\Component\DomCrawler\Crawler, 1: array<string, mixed>} остров и его пропсы */
    private function open(KernelBrowser $client, string $url): array
    {
        $crawler = $client->request('GET', $url);
        self::assertResponseIsSuccessful($url);
        $island = $crawler->filter('[data-island="cash-auto-rules"]');
        self::assertCount(1, $island, $url);
        $props = json_decode((string) $island->attr('data-props'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($props);

        return [$island, $props];
    }

    /** @return array{0: User, 1: Company} владелец, компания с деревом «Аренда → Офис» и правилом версии 1 */
    private function fixtures(int $index, string $ruleId = self::RULE): array
    {
        $owner = UserBuilder::aUser()->withIndex($index)->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex($index)->withOwner($owner)->build();
        $this->em()->persist($owner);
        $this->em()->persist($company);
        $parent = $this->category($company, sprintf('5%04d000-0000-4000-8000-000000000001', $index), 'Аренда', null);
        $this->category($company, sprintf('5%04d000-0000-4000-8000-000000000002', $index), 'Офис', $parent);
        $this->em()->persist(new CashTransactionAutoRule($ruleId, $company, 'Правило аренды', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::OUTFLOW, $parent));

        return [$owner, $company];
    }

    private function category(Company $company, string $id, string $name, ?CashflowCategory $parent): CashflowCategory
    {
        $category = new CashflowCategory($id, $company);
        $category->setName($name);
        $category->setOperationType(PaymentPlanType::OUTFLOW);
        if (null !== $parent) {
            $category->setParent($parent);
        }
        $this->em()->persist($category);

        return $category;
    }
}
