<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Api;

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
use App\Cash\Enum\Transaction\CashflowCategoryStatus;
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
 * JSON API «Проверки статей ДДС» и её страница: показ, «Верно», «Исправить», отмена, закрытие, порог, ИИ, баннер, чужая операция.
 */
final class CashCategoryReviewApiTest extends WebTestCaseBase
{
    private const string URL = '/api/cash/category-review';
    private const string PAGE = '/finance/cash-transactions/review';

    private string $token = '';

    public function testConfirmCorrectAndClose(): void
    {
        [$client, $company, $rent, , $mismatchId, $uncategorizedId] = $this->prepare(8401);

        $review = $this->send($client, 'GET');
        self::assertSame([$this->month(), false, 2, 1, 50], [$review['month'], $review['closed'], $review['total'], $review['page'], $review['limit']]);
        self::assertCount(12, $review['months']);
        self::assertSame(['queue' => ['total' => 2, 'pending' => 2], 'sample' => ['total' => 0, 'pending' => 0]], $review['counts']);
        $rows = array_column($review['items'], null, 'id');
        self::assertSame(['Выручка', 'OUTFLOW', '1200.00', $this->month().'-10', null], [$rows[$mismatchId]['category'], $rows[$mismatchId]['direction'], $rows[$mismatchId]['amount'], $rows[$mismatchId]['occurred_at'], $rows[$mismatchId]['verdict']]);
        self::assertContains(['code' => 'direction_mismatch', 'label' => 'Статья другого направления'], $rows[$mismatchId]['reasons']);
        self::assertNull($rows[$uncategorizedId]['category']);
        self::assertStringContainsString('Не решено операций: 2', $this->close($client, 422)['error']['message']);

        $decided = $this->decide($client, [$rows[$mismatchId]]);
        // В ответе — только решённая операция и свежие счётчики.
        self::assertSame([[$mismatchId, 'confirmed']], array_map(static fn (array $row): array => [$row['id'], $row['verdict']], $decided['items']));
        self::assertSame(['total' => 2, 'pending' => 1], $decided['counts']['queue']);
        // По умолчанию — только нерешённые.
        self::assertSame([$uncategorizedId], array_column($this->send($client, 'GET')['items'], 'id'));

        self::assertStringContainsString('выберите статью', $this->decide($client, [$rows[$uncategorizedId]], null, 422)['error']['message']);
        $decided = $this->decide($client, [$rows[$uncategorizedId]], strtoupper($rent));
        self::assertSame(['corrected', 'Аренда'], [$decided['items'][0]['verdict'], $decided['items'][0]['category']]);
        $this->em()->clear();
        self::assertSame($rent, $this->em()->find(CashTransaction::class, $uncategorizedId)?->getCashflowCategory()?->getId());
        self::assertSame([], $this->send($client, 'GET')['items']);
        self::assertCount(2, $this->send($client, 'GET', '?show=all')['items']);
        self::assertSame([$mismatchId], array_column($this->send($client, 'GET', '?operation='.$mismatchId)['items'], 'id'));

        // Регрессия ревью: «Верно» по исправленной строке очереди давало 500.
        self::assertSame('corrected', $this->decide($client, $decided['items'])['items'][0]['verdict']);

        $key = Uuid::uuid7()->toString();
        self::assertSame(['checked' => 2, 'corrected' => 1], $this->close($client, 200, $key));
        // Повтор после обрыва связи — тот же ответ; новое закрытие того же месяца — отказ.
        self::assertSame(['checked' => 2, 'corrected' => 1], $this->close($client, 200, $key));
        $this->close($client, 422);

        $this->em()->clear();
        self::assertCount(1, $this->em()->getRepository(CashCategoryReview::class)->findBy(['companyId' => (string) $company->getId()]));
        $review = $this->send($client, 'GET');
        self::assertSame([true, []], [$review['closed'], $review['items']]);
        self::assertSame([$this->month().'-01', 2, 1, '900.00'], [$review['history'][0]['period_from'], $review['history'][0]['checked'], $review['history'][0]['corrected'], $review['history'][0]['corrected_amount']]);
        self::assertStringContainsString('закрыт', mb_strtolower($this->decide($client, [$rows[$mismatchId]], null, 422)['error']['message']));
    }

    public function testMaterialityThresholdIsSavedAndValidated(): void
    {
        [$client, $company] = $this->prepare(8402);

        foreach (['-5', '0', '0.00', '', '1.234', 'сто'] as $threshold) {
            self::assertSame('Порог — сумма в рублях больше нуля.', $this->send($client, 'PUT', '/materiality', ['threshold' => $threshold], 422)['error']['fields']['threshold'], $threshold);
        }
        $this->send($client, 'PUT', '/materiality', [], 422);
        $this->em()->clear();
        self::assertNull($this->em()->find(CashCategoryReviewSetting::class, (string) $company->getId()));

        $this->send($client, 'PUT', '/materiality', ['threshold' => '150000.50'], 204);
        self::assertSame(['150000.50', 'manual'], array_values(array_intersect_key($this->send($client, 'GET')['materiality'], ['threshold' => 1, 'source' => 1])));
        $this->send($client, 'PUT', '/materiality', ['threshold' => null], 204);
        self::assertNotSame('manual', $this->send($client, 'GET')['materiality']['source']);
    }

    public function testForeignOperationAndBadTokenChangeNothing(): void
    {
        [$client, , $rent, , $foreignMismatch, $foreignUncategorized] = $this->prepare(8403);
        $rows = array_column($this->send($client, 'GET')['items'], null, 'id');
        $this->decide($client, [$rows[$foreignMismatch]]);
        $decided = $this->send($client, 'GET', '?operation='.$foreignMismatch)['items'][0];
        $this->loginStranger($client, 8404);

        self::assertSame('cash_category_review_operation_not_found', $this->decide($client, [$rows[$foreignUncategorized]], $rent, 404)['error']['code']);
        $this->send($client, 'POST', '/undo', ['month' => $this->month(), 'id' => $foreignMismatch, 'version' => $decided['undo_version']], 404);
        self::assertSame([], $this->send($client, 'GET', '?operation='.$foreignUncategorized)['items']);

        $this->token = 'wrong';
        foreach ($this->writes($decided) as [$method, $path, $payload]) {
            $this->send($client, $method, $path, $payload, 403);
        }
        $this->em()->clear();
        self::assertNull($this->em()->find(CashTransaction::class, $foreignUncategorized)?->getCashflowCategory());
        self::assertSame(1, (int) $this->em()->getConnection()->fetchOne('SELECT count(*) FROM cash_category_review_item'));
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

    public function testGroupIsCorrectedByOneVerdict(): void
    {
        [$client, $company, $rent, $revenue] = $this->prepare(8406);
        $month = CashCategoryReviewMonth::choices(new \DateTimeImmutable())[1]->key();
        $ids = $this->groupOperations($company, $revenue, $month, 52);

        $review = $this->send($client, 'GET', '?month='.$month);
        self::assertSame([$month, 52], [$review['month'], $review['total']]);
        self::assertCount(50, $review['items']);
        self::assertCount(2, $this->send($client, 'GET', '?month='.$month.'&page=2')['items']);
        self::assertCount(1, $review['groups']);
        $group = $review['groups'][0];
        self::assertSame(['Арендодатель', 'Выручка', '5200.00', 52], [$group['counterparty'], $group['category'], $group['amount'], $group['count']]);
        // За раз — не больше 50 операций группы.
        self::assertCount(50, $group['operations']);

        $decided = $this->decide($client, $group['operations'], $rent, 200, $month);
        self::assertCount(50, $decided['items']);
        self::assertSame(['corrected'], array_values(array_unique(array_column($decided['items'], 'verdict'))));
        self::assertSame(2, $decided['counts']['queue']['pending'] + $decided['counts']['sample']['pending']);
        self::assertSame(2, $decided['groups'][0]['count']);
        // Страница 2 исчезла — показана последняя существующая.
        self::assertSame([1, 2], [$this->send($client, 'GET', '?month='.$month.'&page=2')['page'], $this->send($client, 'GET', '?month='.$month.'&page=2')['total']]);

        $decided = $this->decide($client, $decided['groups'][0]['operations'], null, 200, $month);
        self::assertSame([[], 0], [$decided['groups'], $decided['counts']['queue']['pending'] + $decided['counts']['sample']['pending']]);
        self::assertCount(52, $ids);
    }

    public function testBadRequestsAreRefused(): void
    {
        [$client, , , , $mismatchId, $uncategorizedId] = $this->prepare(8407);
        $row = ['id' => $mismatchId, 'version' => 'x'];
        $many = [];
        for ($i = 0; $i < 51; ++$i) {
            $many[] = ['id' => sprintf('77777777-7777-4777-8777-%012d', $i), 'version' => ''];
        }

        foreach ([$many, [], [['id' => 'нет', 'version' => '']], [['id' => $mismatchId]], [['id' => $mismatchId, 'version' => 1]], ['нет']] as $operations) {
            $this->send($client, 'POST', '/verdicts', ['month' => $this->month(), 'operations' => $operations, 'category_id' => null], 422);
        }
        // Группа — всё или ничего: операция без версии не выпадает молча.
        $rows = $this->send($client, 'GET', '?operation='.$mismatchId)['items'];
        foreach ([['id' => $uncategorizedId, 'version' => null], null] as $broken) {
            $this->send($client, 'POST', '/verdicts', ['month' => $this->month(), 'operations' => [['id' => $mismatchId, 'version' => $rows[0]['version']], $broken], 'category_id' => null], 422);
        }
        // UUID без дефисов и пустая строка — отказ, а не 500.
        $bare = str_replace('-', '', $mismatchId);
        foreach (['', $bare] as $bad) {
            $this->decide($client, [['id' => $bad, 'version' => 'x']], null, 422);
            $this->decide($client, [$row], $bad, 422);
            $this->send($client, 'POST', '/undo', ['month' => $this->month(), 'id' => $bad, 'version' => 'x'], 422);
            $this->close($client, 422, $bad);
        }
        foreach (['', $bare] as $bad) {
            $this->send($client, 'GET', '?operation='.$bad, status: 422);
        }
        // Пропущенная статья — не «Верно».
        $this->send($client, 'POST', '/verdicts', ['month' => $this->month(), 'operations' => [$row]], 422);
        self::assertSame('Выберите статью из списка.', $this->decide($client, [$row], 'нет', 422)['error']['fields']['categoryId']);
        self::assertStringContainsString('Операция изменилась', $this->decide($client, [$row], null, 422)['error']['message']);
        self::assertStringContainsString('Форма устарела', $this->decide($client, [$row], null, 422, '2001-01')['error']['message']);
        // Для показа недоступный месяц — последний завершённый.
        self::assertSame($this->month(), $this->send($client, 'GET', '?month=2001-01')['month']);
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT count(*) FROM cash_category_review_item'));
    }

    public function testAiCheckDependsOnTariffFeature(): void
    {
        [$client, $company] = $this->prepare(8408);
        // Подмена сервиса — на свежем ядре: вход уже открывал страницу.
        $client->getKernel()->shutdown();
        $client->getKernel()->boot();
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
        $body = ['month' => $this->month()];

        self::assertStringContainsString('не входит в ваш тариф', $this->send($client, 'GET')['ai_check']['refusal']);
        // Кнопка выключена — сервер проверяет сам.
        self::assertStringContainsString('не входит в ваш тариф', $this->send($client, 'POST', '/ai-check', $body, 422)['error']['message']);
        self::assertSame([], $this->aiCheckMessages($bus));

        static::getContainer()->get(TariffRepository::class)->findOneByCode(TariffCode::FRIEND)?->changeFeatures([TariffFeature::CASH_CATEGORY_AI_CHECK]);
        $this->em()->flush();
        self::assertNull($this->send($client, 'GET')['ai_check']['refusal']);
        $this->send($client, 'POST', '/ai-check', ['month' => '2001-01'], 422);
        self::assertSame([], $this->aiCheckMessages($bus));
        $this->send($client, 'POST', '/ai-check', $body, 204);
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

        self::assertFalse($this->shell($client)['canWrite']);
        $row = $this->send($client, 'GET', '?operation='.$mismatch)['items'][0];
        self::assertSame([['category_id' => $rent, 'name' => 'Аренда', 'label' => 'ИИ 92%', 'from_ai' => true]], $row['suggestions']);
        foreach ($this->writes($row) as [$method, $path, $payload]) {
            $this->send($client, $method, $path, $payload, 403);
        }
    }

    public function testSuggestionIsAppliedAndUndone(): void
    {
        [$client, $company, $rent, $revenue, $mismatchId] = $this->prepare(8411);
        $this->aiSuggestion($company, $mismatchId, $rent);

        $row = $this->send($client, 'GET', '?operation='.$mismatchId)['items'][0];
        self::assertSame(['Аренда', false], [$row['ai_category'], $row['ai_agrees']]);
        $row = $this->decide($client, [$row], $row['suggestions'][0]['category_id'])['items'][0];
        self::assertSame(['corrected', 'Аренда', true], [$row['verdict'], $row['category'], $row['ai_agrees']]);

        $undo = ['month' => $this->month(), 'id' => $mismatchId, 'version' => $row['undo_version']];
        $this->send($client, 'POST', '/undo', ['version' => 'x'] + $undo, 422);
        $undone = $this->send($client, 'POST', '/undo', $undo);
        self::assertSame([null, 'Выручка'], [$undone['items'][0]['verdict'], $undone['items'][0]['category']]);
        self::assertSame(['total' => 2, 'pending' => 2], $undone['counts']['queue']);
        $this->em()->clear();
        self::assertSame($revenue, $this->em()->find(CashTransaction::class, $mismatchId)?->getCashflowCategory()?->getId());
        $this->send($client, 'POST', '/undo', $undo, 422);
    }

    public function testPageIsIslandShell(): void
    {
        [$client, $company, $rent] = $this->prepare(8412);
        $entity = $this->em()->find(Company::class, $company->getId());
        self::assertNotNull($entity);
        // Группа, у которой вложенная статья в архиве: выбрать её нельзя — в дереве её нет.
        $parent = $this->category($entity, '55555555-5555-4555-8555-000000008490', 'Пустая группа', PaymentPlanType::OUTFLOW);
        $child = $this->category($entity, '55555555-5555-4555-8555-000000008491', 'Архивная', PaymentPlanType::OUTFLOW);
        $child->setParent($parent);
        $child->setStatus(CashflowCategoryStatus::DISABLED);
        $this->em()->persist($parent);
        $this->em()->persist($child);
        $this->em()->flush();

        $props = $this->shell($client);
        $crawler = $client->getCrawler();
        self::assertSame('review', $crawler->filter('[data-island="cash-operations-pages"]')->attr('data-page'));
        self::assertTrue($props['canWrite']);
        self::assertContains($rent, array_column($props['categories'], 'id'));
        self::assertSame([], array_intersect(['Пустая группа', 'Архивная'], array_column($props['categories'], 'name')));
        // В меню отдельного пункта нет: раздел открывается вкладкой, подсвечены «Операции ДДС».
        self::assertCount(0, $crawler->filter('#sidebar-menu a[href="'.self::PAGE.'"]'));
        self::assertSame('Операции ДДС', trim($crawler->filter('#navbar-money.show .dropdown-item.active')->text()));
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return list<array{string, string, array<string, mixed>}>
     */
    private function writes(array $row): array
    {
        return [
            ['POST', '/verdicts', ['month' => $this->month(), 'operations' => [['id' => $row['id'], 'version' => $row['version']]], 'category_id' => null]],
            ['POST', '/undo', ['month' => $this->month(), 'id' => $row['id'], 'version' => $row['undo_version']]],
            ['POST', '/close', ['month' => $this->month(), 'review_id' => Uuid::uuid7()->toString()]],
            ['PUT', '/materiality', ['threshold' => '5']],
            ['POST', '/ai-check', ['month' => $this->month()]],
        ];
    }

    /**
     * @param list<array<string, mixed>> $operations строки или операции группы
     *
     * @return array<string, mixed>
     */
    private function decide(KernelBrowser $client, array $operations, ?string $categoryId = null, int $status = 200, ?string $month = null): array
    {
        return $this->send($client, 'POST', '/verdicts', [
            'month' => $month ?? $this->month(),
            'operations' => array_map(static fn (array $row): array => ['id' => $row['id'], 'version' => $row['version']], $operations),
            'category_id' => $categoryId,
        ], $status);
    }

    /** @return array<string, mixed> */
    private function close(KernelBrowser $client, int $status, ?string $key = null): array
    {
        return $this->send($client, 'POST', '/close', ['month' => $this->month(), 'review_id' => $key ?? Uuid::uuid7()->toString()], $status);
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function send(KernelBrowser $client, string $method, string $path = '', ?array $body = null, int $status = 200): array
    {
        $client->request($method, self::URL.$path, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->token], content: null === $body ? null : json_encode((object) $body, \JSON_THROW_ON_ERROR));
        $content = (string) $client->getResponse()->getContent();
        self::assertResponseStatusCodeSame($status, $method.' '.$path.': '.mb_substr($content, 0, 800));

        return '' === $content ? [] : json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function shell(KernelBrowser $client): array
    {
        $crawler = $client->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();

        return json_decode((string) $crawler->filter('[data-island="cash-operations-pages"]')->attr('data-props'), true, 512, \JSON_THROW_ON_ERROR);
    }

    private function loginStranger(KernelBrowser $client, int $index): void
    {
        $client->restart();
        $user = UserBuilder::aUser()->withIndex($index)->build();
        $company = CompanyBuilder::aCompany()->withIndex($index)->withOwner($user)->build();
        $this->em()->persist($user);
        $this->em()->persist($company);
        $this->em()->flush();
        $this->login($client, $user, (string) $company->getId());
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

    /**
     * @phpstan-impure
     *
     * @return list<RequestCashCategoryAiCheckMessage>
     */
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
        $this->token = $this->shell($client)['csrfToken'];
    }
}
