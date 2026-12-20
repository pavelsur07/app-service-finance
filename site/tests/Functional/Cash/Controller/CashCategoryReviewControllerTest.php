<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller;

use App\Billing\Enum\TariffCode;
use App\Billing\Enum\TariffFeature;
use App\Billing\Repository\TariffRepository;
use App\Cash\Application\DTO\CashCategoryReviewMonth;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Review\CashCategoryReview;
use App\Cash\Entity\Review\CashCategoryReviewSetting;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Message\RequestCashCategoryAiCheckMessage;
use App\Company\Entity\Company;
use App\Company\Entity\CompanyMember;
use App\Company\Entity\CompanyRole;
use App\Company\Entity\User;
use App\ServiceGateway\Application\DTO\AiCompanyBudget;
use App\ServiceGateway\Facade\AiTaskFacadeInterface;
use App\Tests\Builders\Billing\CompanySubscriptionBuilder;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\CounterpartyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Экран «Проверка статей ДДС»: показ, «Верно», «Исправить», закрытие, порог, баннер, чужая операция.
 */
final class CashCategoryReviewControllerTest extends WebTestCaseBase
{
    public function testConfirmCorrectAndClose(): void
    {
        [$client, $company, $rent, , $mismatchId, $uncategorizedId] = $this->prepare(8401);

        $crawler = $client->request('GET', '/finance/cash-transactions/review');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.vf-category-review'));
        self::assertCount(2, $crawler->filter('.vf-review-row'));
        self::assertCount(1, $crawler->filter('.vf-review-howto'));
        self::assertStringContainsString('Требуют проверки — 2', $crawler->filter('.vf-review-group[data-kind="queue"]')->text());
        self::assertSame('direction_mismatch', $crawler->filter('#tx-'.$mismatchId.' .vf-review-reason')->attr('data-reason'));
        self::assertNotNull($crawler->filter('.vf-review-close')->attr('disabled'));
        self::assertSame('Проверка', trim($crawler->filter('.vf-category-review .nav-link.active')->text()));
        // В меню отдельного пункта нет: раздел открывается вкладкой, подсвечены «Операции ДДС».
        self::assertCount(0, $crawler->filter('#sidebar-menu a[href="/finance/cash-transactions/review"]'));
        self::assertSame('Операции ДДС', trim($crawler->filter('#navbar-money.show .dropdown-item.active')->text()));

        $client->submit($crawler->filter('#tx-'.$mismatchId.' .vf-review-confirm')->form());
        self::assertResponseRedirects();
        $crawler = $client->request('GET', '/finance/cash-transactions/review');
        // По умолчанию — только нерешённые.
        self::assertCount(0, $crawler->filter('#tx-'.$mismatchId));
        $client->submit($crawler->filter('#tx-'.$uncategorizedId.' .vf-review-correct')->form(['categoryId' => $rent]));
        self::assertResponseRedirects();

        $this->em()->clear();
        self::assertSame($rent, $this->em()->find(CashTransaction::class, $uncategorizedId)?->getCashflowCategory()?->getId());
        $crawler = $client->request('GET', '/finance/cash-transactions/review');
        self::assertCount(0, $crawler->filter('.vf-review-row'));
        self::assertStringContainsString('Всё решено', $crawler->filter('.vf-review-empty')->text());
        self::assertNull($crawler->filter('.vf-review-close')->attr('disabled'));
        $crawler = $client->request('GET', '/finance/cash-transactions/review?show=all');
        self::assertSame('Все', trim($crawler->filter('.vf-review-show .active')->text()));
        self::assertStringContainsString('2 из 2', $crawler->filter('.vf-review-progress')->text());
        self::assertCount(1, $crawler->filter('#tx-'.$uncategorizedId.' a[href*="fromTransaction='.$uncategorizedId.'"]'));
        // Решённая строка: метка и меню вместо кнопок, дерево статей одно на страницу.
        self::assertCount(0, $crawler->filter('#tx-'.$uncategorizedId.' .vf-review-confirm'));
        self::assertCount(1, $crawler->filter('#tx-'.$uncategorizedId.'.vf-review-row--decided'));
        self::assertCount(1, $crawler->filter('script#review-category-tree'));
        // Регрессия ревью: «Верно» по исправленной строке очереди давало 500.
        $values = $crawler->filter('#tx-'.$uncategorizedId.' .vf-review-undo')->form()->getPhpValues();
        $values['seen'][$uncategorizedId] = preg_replace('/\|[^|]*$/', '', $values['seen'][$uncategorizedId]);
        $client->request('POST', '/finance/cash-transactions/review/verdict?month='.$this->month().'&show=all', ['_token' => $values['_token'], 'seen' => $values['seen']]);
        self::assertResponseRedirects();
        $crawler = $client->followRedirect();
        self::assertSame('Исправлено', trim($crawler->filter('#tx-'.$uncategorizedId.' .vf-review-verdict .badge')->text()));
        self::assertNull($crawler->filter('.vf-review-close')->attr('disabled'));

        $client->submit($crawler->filter('.vf-review-close')->form());
        self::assertResponseRedirects('/finance/cash-transactions/review?month='.$this->month());

        $this->em()->clear();
        $reviews = $this->em()->getRepository(CashCategoryReview::class)->findBy(['companyId' => (string) $company->getId()]);
        self::assertCount(1, $reviews);
        self::assertSame(2, $reviews[0]->getCheckedCount());
        self::assertSame(1, $reviews[0]->getCorrectedCount());
        $crawler = $client->request('GET', '/finance/cash-transactions/review');
        self::assertCount(1, $crawler->filter('.vf-review-empty'));
        self::assertStringContainsString('проверен', $crawler->filter('.vf-review-empty')->text());
        self::assertStringContainsString('на 900', $crawler->filter('.vf-review-history tbody tr')->text());
    }

    public function testMaterialityThresholdIsSavedAndValidated(): void
    {
        [$client, $company] = $this->prepare(8402);
        $token = $this->csrfToken($client, 'cash_category_review');

        $client->request('POST', '/finance/cash-transactions/review/materiality', ['_token' => $token, 'threshold' => '-5']);
        self::assertResponseRedirects();
        $this->em()->clear();
        self::assertNull($this->em()->find(CashCategoryReviewSetting::class, (string) $company->getId()));

        $client->request('POST', '/finance/cash-transactions/review/materiality', ['_token' => $token, 'threshold' => '150 000,50']);
        $this->em()->clear();
        self::assertSame('150000.50', $this->em()->find(CashCategoryReviewSetting::class, (string) $company->getId())?->getMaterialityThreshold());
        $crawler = $client->request('GET', '/finance/cash-transactions/review');
        self::assertStringContainsString('задан вручную', $crawler->filter('.vf-review-threshold')->text());
    }

    public function testForeignOperationAndBadTokenChangeNothing(): void
    {
        [$client, , $rent, , , $foreignUncategorized] = $this->prepare(8403);
        $client->restart();
        $user = UserBuilder::aUser()->withIndex(8404)->build();
        $company = CompanyBuilder::aCompany()->withIndex(8404)->withOwner($user)->build();
        $this->em()->persist($user);
        $this->em()->persist($company);
        $this->em()->flush();
        $this->login($client, $user, (string) $company->getId());

        $client->request('POST', '/finance/cash-transactions/review/verdict?month='.$this->month(), [
            '_token' => $this->csrfToken($client, 'cash_category_review'),
            'categoryId' => $rent,
            'seen' => [$foreignUncategorized => ''],
        ]);
        self::assertResponseStatusCodeSame(404);

        $client->request('POST', '/finance/cash-transactions/review/close', ['_token' => 'wrong']);
        self::assertResponseRedirects();

        $this->em()->clear();
        self::assertNull($this->em()->find(CashTransaction::class, $foreignUncategorized)?->getCashflowCategory());
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT count(*) FROM cash_category_review_item'));
    }

    public function testOperationsListRemindsAboutReview(): void
    {
        [$client] = $this->prepare(8405);

        $crawler = $client->request('GET', '/finance/cash-transactions/');

        self::assertResponseIsSuccessful();
        // Напоминание — с 6-го числа; баннер рисует остров по пропсу.
        $props = json_decode((string) $crawler->filter('[data-island="cash-transactions"]')->attr('data-props'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame((int) date('j') >= 6, null !== $props['reviewOverdueLabel']);
    }

    public function testGroupIsCorrectedByOneVerdictAndScreenKeepsMonthAndPage(): void
    {
        [$client, $company, $rent, $revenue] = $this->prepare(8406);
        $month = CashCategoryReviewMonth::choices(new \DateTimeImmutable())[1]->key();
        $ids = $this->groupOperations($company, $revenue, $month, 52);

        $crawler = $client->request('GET', '/finance/cash-transactions/review?month='.$month);
        self::assertResponseIsSuccessful();
        self::assertCount(50, $crawler->filter('.vf-review-row'));
        self::assertStringContainsString('0 из 52', $crawler->filter('.vf-review-progress')->text());
        self::assertSame($month, $crawler->filter('select[name=month] option[selected]')->attr('value'));
        $crawler = $client->request('GET', '/finance/cash-transactions/review?month='.$month.'&page=2');
        self::assertCount(2, $crawler->filter('.vf-review-row'));
        self::assertCount(1, $crawler->filter('.vf-review-groups__row'));

        // За раз — не больше 50 операций группы.
        $client->submit($crawler->filter('.vf-review-groups__row .vf-review-correct')->form(['categoryId' => $rent]));
        self::assertResponseRedirects('/finance/cash-transactions/review?month='.$month.'&page=2');
        $crawler = $client->followRedirect();
        self::assertStringContainsString('Статья исправлена у 50 операций', $crawler->text());
        self::assertStringContainsString('50 из 52', $crawler->filter('.vf-review-progress')->text());

        $client->submit($crawler->filter('.vf-review-groups__row .vf-review-confirm')->form());
        self::assertResponseRedirects();
        $crawler = $client->followRedirect();
        self::assertStringContainsString('52 из 52', $crawler->filter('.vf-review-progress')->text());
        self::assertCount(0, $crawler->filter('.vf-review-groups__row'));
        self::assertCount(52, $ids);
    }

    public function testVerdictOnTooManyOperationsIsRefused(): void
    {
        [$client] = $this->prepare(8407);
        $seen = [];
        for ($i = 0; $i < 51; ++$i) {
            $seen[sprintf('77777777-7777-4777-8777-%012d', $i)] = '';
        }

        $client->request('POST', '/finance/cash-transactions/review/verdict?month='.$this->month(), ['_token' => $this->csrfToken($client, 'cash_category_review'), 'seen' => $seen]);

        self::assertResponseRedirects();
        self::assertStringContainsString('Форма устарела', $client->followRedirect()->text());
    }

    public function testAiCheckButtonDependsOnTariffFeature(): void
    {
        [$client, $company] = $this->prepare(8408);
        $client->disableReboot();
        $ai = $this->createStub(AiTaskFacadeInterface::class);
        $ai->method('isEnabledForCompany')->willReturn(true);
        $ai->method('budgetFor')->willReturn(new AiCompanyBudget(500.0, 0.0, 5000.0, 0.0, 90));
        static::getContainer()->set(AiTaskFacadeInterface::class, $ai);
        $tariff = static::getContainer()->get(TariffRepository::class)->findOneByCode(TariffCode::FRIEND);
        self::assertNotNull($tariff);
        $this->em()->persist(CompanySubscriptionBuilder::aSubscription()->forCompany((string) $company->getId())->onTariff($tariff)->perpetualFrom('2026-01-01')->build());
        $this->em()->flush();
        $bus = static::getContainer()->get('messenger.transport.async_pipeline');
        self::assertInstanceOf(InMemoryTransport::class, $bus);

        $crawler = $client->request('GET', '/finance/cash-transactions/review');
        self::assertNotNull($crawler->filter('.vf-review-ai button')->attr('disabled'));
        self::assertStringContainsString('не входит в ваш тариф', $crawler->filter('.vf-review-ai')->text());
        // Кнопку не показали — сервер проверяет сам.
        $values = ['_token' => $crawler->filter('.vf-review-ai input[name=_token]')->attr('value'), 'month' => $this->month()];
        $client->request('POST', '/finance/cash-transactions/review/ai-check', $values);
        self::assertResponseRedirects();
        self::assertSame([], $this->aiCheckMessages($bus));

        static::getContainer()->get(TariffRepository::class)->findOneByCode(TariffCode::FRIEND)?->changeFeatures([TariffFeature::CASH_CATEGORY_AI_CHECK]);
        $this->em()->flush();
        $crawler = $client->request('GET', '/finance/cash-transactions/review');
        self::assertNull($crawler->filter('.vf-review-ai button')->attr('disabled'));
        $client->request('POST', '/finance/cash-transactions/review/ai-check', [...$values, '_token' => 'wrong']);
        self::assertSame([], $this->aiCheckMessages($bus));
        $client->submit($crawler->filter('.vf-review-ai')->form());
        self::assertResponseRedirects('/finance/cash-transactions/review?month='.$this->month());
        $messages = $this->aiCheckMessages($bus);
        self::assertCount(1, $messages);
        self::assertSame([(string) $company->getId(), $this->month()], [$messages[0]->companyId, $messages[0]->month]);
    }

    public function testReadOnlyMemberOnlyLooks(): void
    {
        [$client, $company, $rent, , $mismatch] = $this->prepare(8409);
        $this->aiSuggestion($company, $mismatch, $rent);
        $client->restart();
        $reader = UserBuilder::aUser()->withIndex(8410)->withRoles(['ROLE_COMPANY_USER'])->build();
        $owner = $this->em()->find(Company::class, $company->getId());
        self::assertNotNull($owner);
        $role = new CompanyRole(Uuid::uuid7()->toString(), 'Чтение', ['finance' => 'read'], $owner);
        $member = CompanyMemberBuilder::aMember()->withId(Uuid::uuid7()->toString())->withCompany($owner)->withUser($reader)
            ->withRole(CompanyMember::ROLE_OPERATOR)->withAccessRole($role)->build();
        foreach ([$reader, $role, $member] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $this->login($client, $reader, (string) $company->getId());

        $crawler = $client->request('GET', '/finance/cash-transactions/review');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#tx-'.$mismatch));
        self::assertCount(0, $crawler->filter('.vf-review-ai, .vf-review-close, .vf-review-groups, [data-review-decision]'));
        self::assertSame('ИИ 92%: Аренда', trim($crawler->filter('#tx-'.$mismatch.' .vf-review-hint')->text()));
        foreach (['ai-check', 'verdict', 'undo', 'close'] as $command) {
            $client->request('POST', '/finance/cash-transactions/review/'.$command);
            self::assertResponseStatusCodeSame(403);
        }
    }

    public function testSuggestionIsAppliedAndUndone(): void
    {
        [$client, $company, $rent, $revenue, $mismatchId] = $this->prepare(8411);
        $this->aiSuggestion($company, $mismatchId, $rent);

        $crawler = $client->request('GET', '/finance/cash-transactions/review');
        $button = $crawler->filter('#tx-'.$mismatchId.' .vf-review-suggest button[name="categoryId"][value="'.$rent.'"]');
        self::assertStringContainsString('Аренда', $button->text());
        self::assertStringContainsString('ИИ 92%', $button->text());
        $client->submit($button->form());
        self::assertResponseRedirects();
        $this->em()->clear();
        self::assertSame($rent, $this->em()->find(CashTransaction::class, $mismatchId)?->getCashflowCategory()?->getId());

        $crawler = $client->request('GET', '/finance/cash-transactions/review?show=all');
        $client->submit($crawler->filter('#tx-'.$mismatchId.' .vf-review-undo')->form());
        self::assertResponseRedirects();
        $crawler = $client->followRedirect();
        self::assertStringContainsString('Решение отменено', $crawler->text());
        self::assertSame('Все', trim($crawler->filter('.vf-review-show .active')->text()));
        self::assertCount(0, $crawler->filter('#tx-'.$mismatchId.'.vf-review-row--decided'));
        $this->em()->clear();
        self::assertSame($revenue, $this->em()->find(CashTransaction::class, $mismatchId)?->getCashflowCategory()?->getId());
    }

    public function testPartialVerdictReturnsOnlyTheDecidedRow(): void
    {
        [$client, , , , $mismatchId, $uncategorizedId] = $this->prepare(8412);
        $crawler = $client->request('GET', '/finance/cash-transactions/review');
        $form = $crawler->filter('#tx-'.$mismatchId.' .vf-review-confirm')->form();

        $client->request('POST', $form->getUri(), [...$form->getPhpValues(), 'partial' => '1']);
        self::assertResponseRedirects();
        $crawler = $client->followRedirect();

        self::assertCount(1, $crawler->filter('.vf-review-row'));
        self::assertCount(1, $crawler->filter('#tx-'.$mismatchId.'.vf-review-row--decided'));
        self::assertCount(0, $crawler->filter('#tx-'.$uncategorizedId));
        self::assertStringContainsString('1 из 2', $crawler->filter('.vf-review-progress')->text());
    }

    public function testUndoChecksTokenOwnerAndForm(): void
    {
        [$client, , , , $mismatchId] = $this->prepare(8413);
        $crawler = $client->request('GET', '/finance/cash-transactions/review');
        $client->submit($crawler->filter('#tx-'.$mismatchId.' .vf-review-confirm')->form());
        $crawler = $client->request('GET', '/finance/cash-transactions/review?show=all');
        $form = $crawler->filter('#tx-'.$mismatchId.' .vf-review-undo')->form();
        $values = $form->getPhpValues();

        $client->request('POST', $form->getUri(), [...$values, '_token' => 'wrong']);
        self::assertResponseRedirects();
        $client->request('POST', $form->getUri(), [...$values, 'seen' => 'нет']);
        self::assertResponseRedirects();
        self::assertStringContainsString('Форма устарела', $client->followRedirect()->text());
        self::assertSame(1, (int) $this->em()->getConnection()->fetchOne('SELECT count(*) FROM cash_category_review_item'));

        $client->restart();
        $user = UserBuilder::aUser()->withIndex(8414)->build();
        $company = CompanyBuilder::aCompany()->withIndex(8414)->withOwner($user)->build();
        $this->em()->persist($user);
        $this->em()->persist($company);
        $this->em()->flush();
        $this->login($client, $user, (string) $company->getId());
        $client->request('POST', $form->getUri(), [...$values, '_token' => $this->csrfToken($client, 'cash_category_review')]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(1, (int) $this->em()->getConnection()->fetchOne('SELECT count(*) FROM cash_category_review_item'));
    }

    private function aiSuggestion(Company $company, string $transactionId, string $categoryId): void
    {
        $this->em()->getConnection()->insert('cash_category_suggestion', [
            'id' => Uuid::uuid7()->toString(),
            'company_id' => (string) $company->getId(),
            'transaction_id' => $transactionId,
            'task_id' => Uuid::uuid4()->toString(),
            'status' => 'suggested',
            'category_id' => $categoryId,
            'confidence' => '0.9200',
            'verdict' => 'accepted',
            'requested_at' => (new \DateTimeImmutable('-1 day'))->format('Y-m-d H:i:s'),
        ]);
    }

    /** @return list<RequestCashCategoryAiCheckMessage> */
    private function aiCheckMessages(InMemoryTransport $transport): array
    {
        $messages = [];
        foreach ($transport->getSent() as $envelope) {
            if ($envelope->getMessage() instanceof RequestCashCategoryAiCheckMessage) {
                $messages[] = $envelope->getMessage();
            }
        }

        return $messages;
    }

    /** @return list<string> */
    private function groupOperations(Company $company, string $categoryId, string $month, int $count): array
    {
        $company = $this->em()->find(Company::class, $company->getId());
        self::assertNotNull($company);
        $account = $this->em()->getRepository(MoneyAccount::class)->findOneBy(['company' => $company]);
        $category = $this->em()->find(CashflowCategory::class, $categoryId);
        self::assertNotNull($account);
        $counterparty = CounterpartyBuilder::aCounterparty()->withId('88888888-8888-4888-8888-000000008406')->withCompany($company)->withName('Арендодатель')->withInn(null)->build();
        $this->em()->persist($counterparty);
        $ids = [];
        for ($i = 0; $i < $count; ++$i) {
            $ids[] = $id = sprintf('77777777-7777-4777-8777-%012d', $i);
            $tx = CashTransactionBuilder::aCashTransaction()->withId($id)->forCompany($company)->withMoneyAccount($account)
                ->withDirection(CashDirection::OUTFLOW)->withAmount('100.00')->withCashflowCategory($category)
                ->withOccurredAt(new \DateTimeImmutable($month.'-10'))->build();
            $tx->setCounterparty($counterparty);
            $this->em()->persist($tx);
        }
        $this->em()->flush();
        $this->em()->clear();

        return $ids;
    }

    private function month(): string
    {
        return CashCategoryReviewMonth::choices(new \DateTimeImmutable())[0]->key();
    }

    /**
     * Компания с двумя операциями периода: приток в расходной статье и без статьи.
     *
     * @return array{0: KernelBrowser, 1: Company, 2: string, 3: string, 4: string, 5: string}
     */
    private function prepare(int $index): array
    {
        $client = static::createClient();
        $user = UserBuilder::aUser()->withIndex($index)->build();
        $company = CompanyBuilder::aCompany()->withIndex($index)->withOwner($user)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->withId(sprintf('33333333-3333-3333-3333-%012d', $index))->forCompany($company)->build();
        $rent = $this->category($company, sprintf('55555555-5555-4555-8555-%012d', $index), 'Аренда', PaymentPlanType::OUTFLOW);
        $revenue = $this->category($company, sprintf('55555555-5555-4555-8555-%012d', $index + 50), 'Выручка', PaymentPlanType::INFLOW);
        $mismatch = CashTransactionBuilder::aCashTransaction()->withId(sprintf('66666666-6666-4666-8666-%012d', $index))->forCompany($company)
            ->withMoneyAccount($account)->withDirection(CashDirection::OUTFLOW)->withAmount('1200.00')->withCashflowCategory($revenue)
            ->withOccurredAt(new \DateTimeImmutable($this->month().'-10'))->build();
        $uncategorized = CashTransactionBuilder::aCashTransaction()->withId(sprintf('66666666-6666-4666-8666-%012d', $index + 50))->forCompany($company)
            ->withMoneyAccount($account)->withDirection(CashDirection::OUTFLOW)->withAmount('900.00')
            ->withOccurredAt(new \DateTimeImmutable($this->month().'-11'))->build();
        foreach ([$user, $company, $account, $rent, $revenue, $mismatch, $uncategorized] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $this->em()->clear();
        $this->login($client, $user, (string) $company->getId());

        return [$client, $company, (string) $rent->getId(), (string) $revenue->getId(), (string) $mismatch->getId(), (string) $uncategorized->getId()];
    }

    private function category(Company $company, string $id, string $name, PaymentPlanType $type): CashflowCategory
    {
        $category = new CashflowCategory($id, $company);
        $category->setName($name);
        $category->setOperationType($type);

        return $category;
    }

    private function login(KernelBrowser $client, User $user, string $companyId): void
    {
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $companyId);
    }
}
