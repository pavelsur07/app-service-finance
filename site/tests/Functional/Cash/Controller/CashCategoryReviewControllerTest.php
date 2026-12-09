<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller;

use App\Cash\Entity\Review\CashCategoryReview;
use App\Cash\Entity\Review\CashCategoryReviewSetting;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Cash\Enum\Transaction\CashDirection;
use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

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
        self::assertSame('Проверка', trim($crawler->filter('.nav-link.active')->text()));

        $client->submit($crawler->filter('#tx-'.$mismatchId.' .vf-review-confirm')->form());
        self::assertResponseRedirects();
        $crawler = $client->request('GET', '/finance/cash-transactions/review');
        $client->submit($crawler->filter('#tx-'.$uncategorizedId.' .vf-review-correct')->form(['categoryId' => $rent]));
        self::assertResponseRedirects();

        $this->em()->clear();
        self::assertSame($rent, $this->em()->find(CashTransaction::class, $uncategorizedId)?->getCashflowCategory()?->getId());
        $crawler = $client->request('GET', '/finance/cash-transactions/review');
        self::assertStringContainsString('2 из 2', $crawler->filter('.vf-review-progress')->text());
        self::assertCount(1, $crawler->filter('#tx-'.$uncategorizedId.' a[href*="fromTransaction='.$uncategorizedId.'"]'));
        // Решённая строка: метка и меню вместо кнопок, дерево статей одно на страницу.
        self::assertCount(0, $crawler->filter('#tx-'.$uncategorizedId.' .vf-review-confirm'));
        self::assertCount(1, $crawler->filter('#tx-'.$uncategorizedId.'.vf-review-row--decided'));
        self::assertCount(1, $crawler->filter('script#review-category-tree'));
        self::assertCount(2, $crawler->filter('.vf-review-correct [data-tree-source="#review-category-tree"]'));
        // Регрессия ревью: «Верно» по исправленной строке очереди давало 500.
        $correct = $crawler->filter('#tx-'.$uncategorizedId.' .vf-review-correct')->form();
        $values = $correct->getValues();
        $client->request('POST', $correct->getUri(), [
            '_token' => $values['_token'],
            'periodTo' => $values['periodTo'],
            'seenVersion' => $values['seenVersion'],
        ]);
        self::assertResponseRedirects();
        $crawler = $client->request('GET', '/finance/cash-transactions/review');
        self::assertSame('Исправлено', trim($crawler->filter('#tx-'.$uncategorizedId.' .vf-review-verdict .badge')->text()));
        self::assertNull($crawler->filter('.vf-review-close')->attr('disabled'));

        $client->submit($crawler->filter('.vf-review-close')->form());
        self::assertResponseRedirects('/finance/cash-transactions/review');

        $this->em()->clear();
        $reviews = $this->em()->getRepository(CashCategoryReview::class)->findBy(['companyId' => (string) $company->getId()]);
        self::assertCount(1, $reviews);
        self::assertSame(2, $reviews[0]->getCheckedCount());
        self::assertSame(1, $reviews[0]->getCorrectedCount());
        $crawler = $client->request('GET', '/finance/cash-transactions/review');
        self::assertCount(1, $crawler->filter('.vf-review-empty'));
        self::assertCount(1, $crawler->filter('.vf-review-history tbody tr'));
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

        $client->request('POST', '/finance/cash-transactions/review/'.$foreignUncategorized.'/verdict', [
            '_token' => $this->csrfToken($client, 'cash_category_review'),
            'categoryId' => $rent,
            'seenVersion' => '',
            'periodTo' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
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
        self::assertCount(1, $crawler->filter('.vf-review-banner a[href="/finance/cash-transactions/review"]'));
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
            ->withOccurredAt(new \DateTimeImmutable('-2 days'))->build();
        $uncategorized = CashTransactionBuilder::aCashTransaction()->withId(sprintf('66666666-6666-4666-8666-%012d', $index + 50))->forCompany($company)
            ->withMoneyAccount($account)->withDirection(CashDirection::OUTFLOW)->withAmount('900.00')
            ->withOccurredAt(new \DateTimeImmutable('-1 day'))->build();
        foreach ([$user, $company, $account, $rent, $revenue, $mismatch, $uncategorized] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        // Экран показывает период с отставанием на час: операции созданы два часа назад.
        $this->em()->getConnection()->executeStatement("UPDATE cash_transaction SET created_at = created_at - interval '2 hours' WHERE company_id = ?", [(string) $company->getId()]);
        $this->em()->getConnection()->executeStatement("UPDATE audit_log SET created_at = created_at - interval '2 hours' WHERE company_id = ?", [(string) $company->getId()]);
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
