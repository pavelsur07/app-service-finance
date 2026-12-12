<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller;

use App\Cash\Entity\Transaction\CashCategorySuggestion;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionSplit;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashTransactionSplitSource;
use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * ИИ-подсказка статьи в списке операций ДДС: показ, «Принять», «Отклонить», чужая подсказка.
 */
final class CashCategorySuggestionControllerTest extends WebTestCaseBase
{
    public function testAutoAppliedCategoryIsMarkedInTheList(): void
    {
        [$client, $suggestionId, $txId, $categoryId] = $this->prepare(8306);
        $em = $this->em();
        $suggestion = $em->find(CashCategorySuggestion::class, $suggestionId);
        $tx = $em->find(CashTransaction::class, $txId);
        $category = $em->find(CashflowCategory::class, $categoryId);
        self::assertNotNull($suggestion);
        self::assertNotNull($tx);
        $tx->setCashflowCategory($category);
        $tx->replaceSplits([new CashTransactionSplit($tx, $category ?? throw new \LogicException(), '85000.00', CashTransactionSplitSource::AUTO)]);
        $suggestion->autoApply(new \DateTimeImmutable());
        $em->flush();
        $em->clear();

        // Решения «Принять/Отклонить» — tests/Functional/Cash/Api/CashTransactionActionsApiTest.
        $client->request('GET', '/api/cash/transactions');

        self::assertResponseIsSuccessful();
        $rows = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR)['items'];
        $row = array_values(array_filter($rows, static fn (array $r): bool => $r['id'] === $txId))[0] ?? null;
        self::assertIsArray($row);
        self::assertSame(91, $row['ai_auto_applied_confidence']);
        self::assertNull($row['ai_suggestion']);
    }

    /**
     * @return array{0: KernelBrowser, 1: string, 2: string, 3: string}
     */
    private function prepare(int $index): array
    {
        $client = static::createClient();
        $user = UserBuilder::aUser()->withIndex($index)->build();
        $company = CompanyBuilder::aCompany()->withIndex($index)->withOwner($user)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()
            ->withId(sprintf('33333333-3333-3333-3333-%012d', $index))
            ->forCompany($company)
            ->build();
        $category = $this->category($company, $index);
        $tx = new CashTransaction(
            sprintf('66666666-6666-6666-8666-%012d', $index),
            $company,
            $account,
            CashDirection::OUTFLOW,
            '85000.00',
            'RUB',
            new \DateTimeImmutable('-3 days'),
        );
        $tx->setDescription('Оплата аренды офиса');
        $suggestion = new CashCategorySuggestion(
            (string) $company->getId(),
            (string) $tx->getId(),
            sprintf('77777777-7777-4777-8777-%012d', $index),
            new \DateTimeImmutable('-1 hour'),
        );
        $suggestion->suggest((string) $category->getId(), 0.91, 'accepted', 'stub/categorize', 'categorize_transactions/v1', new \DateTimeImmutable());

        foreach ([$user, $company, $account, $category, $tx, $suggestion] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $this->em()->clear();

        $this->login($client, $user, (string) $company->getId());

        return [$client, $suggestion->getId(), (string) $tx->getId(), (string) $category->getId()];
    }

    private function category(Company $company, int $index): CashflowCategory
    {
        $category = new CashflowCategory(sprintf('55555555-5555-4555-8555-%012d', $index), $company);
        $category->setName('Аренда');
        $category->setOperationType(PaymentPlanType::OUTFLOW);

        return $category;
    }

    private function login(KernelBrowser $client, User $user, string $companyId): void
    {
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $companyId);
    }
}
