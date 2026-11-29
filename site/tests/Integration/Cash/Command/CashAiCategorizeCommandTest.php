<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Command;

use App\Cash\Application\AiCategorization\AutoApplyCashCategorySuggestionsAction;
use App\Cash\Application\AiCategorization\RequestCashAiCategorizationAction;
use App\Cash\Command\CashAiCategorizeCommand;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Transaction\CashCategorySuggestion;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Enum\Accounts\MoneyAccountType;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Company\Entity\Company;
use App\ServiceGateway\Application\DTO\AiCompanyBudget;
use App\ServiceGateway\Application\DTO\AiCompanyOverview;
use App\ServiceGateway\Facade\AiTaskFacadeInterface;
use App\Tests\Builders\Cash\CashAiCategorizationSettingBuilder;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * Cron-режим `app:cash:ai-categorize --all-enabled` (docs/tasks/ai/stages/prod-rollout.md).
 */
final class CashAiCategorizeCommandTest extends IntegrationTestCase
{
    private int $index = 9500;
    /** @var object{runs: list<array{companyId: string, requested: int, skippedReason: ?string, error: ?string}>} */
    private object $facade;

    public function testRequiresExactlyOneScope(): void
    {
        $tester = $this->tester([]);

        self::assertSame(Command::INVALID, $tester->execute([]));
        self::assertSame(Command::INVALID, $tester->execute(['--company-id' => Uuid::uuid4()->toString(), '--all-enabled' => true]));
        self::assertSame(Command::INVALID, $tester->execute(['--company-id' => 'not-a-uuid']));
    }

    public function testAllEnabledRunsEveryConnectedCompanyIncludingOnesWithoutRecentOperations(): void
    {
        $enabled = $this->company('-3 days');
        $disabled = $this->company('-3 days');
        $stale = $this->company('-200 days');

        $tester = $this->tester([(string) $enabled->getId(), (string) $stale->getId()]);

        self::assertSame(Command::SUCCESS, $tester->execute(['--all-enabled' => true]));
        $display = $tester->getDisplay();
        self::assertStringContainsString('ai-categorize: '.$enabled->getId().': ', $display);
        self::assertStringNotContainsString((string) $disabled->getId(), $display);
        // Подключённая компания без свежих операций тоже получает запуск: гейт «тишины» видит, что cron жив.
        self::assertStringContainsString('ai-categorize: '.$stale->getId().': ', $display);
        self::assertStringContainsString('ai-categorize: 2 enabled companies, 0 failed', $display);
        $runs = array_column($this->facade->runs, 'companyId');
        sort($runs);
        $expected = [(string) $enabled->getId(), (string) $stale->getId()];
        sort($expected);
        self::assertSame($expected, $runs);
        self::assertSame([null, null], array_column($this->facade->runs, 'error'));
    }

    public function testFailureOfOneCompanyDoesNotStopTheOthers(): void
    {
        $broken = $this->company('-3 days');
        $healthy = $this->company('-3 days');

        $tester = $this->tester([(string) $broken->getId(), (string) $healthy->getId()], failingKey: (string) $broken->getId());

        self::assertSame(Command::FAILURE, $tester->execute(['--all-enabled' => true]));
        $display = $tester->getDisplay();
        self::assertStringContainsString('ai-categorize: '.$broken->getId().' failed', $display);
        self::assertStringContainsString('ai-categorize: '.$healthy->getId().': ', $display);
        self::assertStringContainsString('ai-categorize: 2 enabled companies, 1 failed', $display);
        $errors = array_column($this->facade->runs, 'error', 'companyId');
        self::assertNotNull($errors[(string) $broken->getId()]);
        self::assertNull($errors[(string) $healthy->getId()]);
    }

    public function testClosedEntityManagerAfterAFailureDoesNotBreakTheNextCompany(): void
    {
        $broken = $this->company('-3 days');
        [$healthy, $suggestion] = $this->companyWithOpenGate();

        // Сбой внутри транзакции первой компании закрывает EntityManager.
        $tester = $this->tester([(string) $broken->getId(), (string) $healthy->getId()], failingKey: (string) $broken->getId(), closeEntityManager: true);

        self::assertSame(Command::FAILURE, $tester->execute(['--all-enabled' => true]));
        self::assertStringContainsString('ai-categorize: '.$healthy->getId().': auto-applied 1, stale 0', $tester->getDisplay());
        self::assertSame('auto_applied', $this->connection->fetchOne('SELECT status FROM cash_category_suggestion WHERE id = ?', [$suggestion]));
    }

    /** @param list<string> $allowlist */
    private function tester(array $allowlist, ?string $failingKey = null, bool $closeEntityManager = false): CommandTester
    {
        $container = self::getContainer();
        $facade = new class($allowlist) implements AiTaskFacadeInterface {
            /** @var list<array{companyId: string, requested: int, skippedReason: ?string, error: ?string}> */
            public array $runs = [];

            /** @param list<string> $allowlist */
            public function __construct(private array $allowlist)
            {
            }

            public function requestTask(string $companyId, string $taskType, array $payload, string $idempotencyKey, ?string $requestedByUserId = null): ?string
            {
                return null;
            }

            public function taskIdFor(string $companyId, string $taskType, string $idempotencyKey): string
            {
                return Uuid::uuid4()->toString();
            }

            public function isEnabledForCompany(string $companyId): bool
            {
                return \in_array($companyId, $this->allowlist, true);
            }

            public function enabledCompanyIds(array $companyIds): array
            {
                return array_values(array_filter($companyIds, $this->isEnabledForCompany(...)));
            }

            public function connectedCompanyIds(): array
            {
                return $this->allowlist;
            }

            public function isServiceEnabled(): bool
            {
                return true;
            }

            public function grantedCompanyIds(array $companyIds): array
            {
                return $this->enabledCompanyIds($companyIds);
            }

            public function companyOverview(string $companyId, int $runs = 50): AiCompanyOverview
            {
                throw new \LogicException('not used');
            }

            public function exhaustedCompanyIds(array $companyIds): array
            {
                return [];
            }

            public function adminAccessForCompanies(array $companyIds): array
            {
                return [];
            }

            public function budgetFor(string $companyId): AiCompanyBudget
            {
                return new AiCompanyBudget(500.0, 0.0, 5000.0, 0.0, 90);
            }

            public function recordRun(string $companyId, string $taskType, int $requested = 0, int $tasks = 0, int $redispatched = 0, int $expired = 0, ?string $skippedReason = null, ?string $error = null): void
            {
                $this->runs[] = ['companyId' => $companyId, 'requested' => $requested, 'skippedReason' => $skippedReason, 'error' => $error];
            }
        };
        $registry = $container->get(ManagerRegistry::class);
        $store = new class(new InMemoryStore(), $failingKey, $closeEntityManager ? $registry : null) implements PersistingStoreInterface {
            public function __construct(private InMemoryStore $inner, private ?string $failingKey, private ?ManagerRegistry $closeOnFailure)
            {
            }

            public function save(Key $key): void
            {
                if (null !== $this->failingKey && str_contains((string) $key, $this->failingKey)) {
                    $manager = $this->closeOnFailure?->getManager();
                    if ($manager instanceof EntityManagerInterface) {
                        $manager->close();
                    }
                    throw new \RuntimeException('store unavailable');
                }
                $this->inner->save($key);
            }

            public function delete(Key $key): void
            {
                $this->inner->delete($key);
            }

            public function exists(Key $key): bool
            {
                return $this->inner->exists($key);
            }

            public function putOffExpiration(Key $key, float $ttl): void
            {
                $this->inner->putOffExpiration($key, $ttl);
            }
        };

        $this->facade = $facade;
        $command = new CashAiCategorizeCommand(
            $container->get(AutoApplyCashCategorySuggestionsAction::class),
            $container->get(RequestCashAiCategorizationAction::class),
            $facade,
            new LockFactory($store),
            $registry,
            new NullLogger(),
        );

        return new CommandTester($command);
    }

    /**
     * Компания с флагом автоприменения, открытыми воротами (100 принятых уверенных подсказок)
     * и одной подсказкой к применению.
     *
     * @return array{Company, string}
     */
    private function companyWithOpenGate(): array
    {
        $company = $this->company('-3 days');
        $category = new CashflowCategory(Uuid::uuid4()->toString(), $company);
        $category->setName('Аренда');
        $category->setOperationType(PaymentPlanType::OUTFLOW);
        $this->em->persist($category);
        $this->em->persist(CashAiCategorizationSettingBuilder::aSetting()->forCompanyId((string) $company->getId())->withAutoApply()->build());
        $account = $this->em->getRepository(MoneyAccount::class)->findOneBy(['company' => $company]);
        self::assertNotNull($account);
        $decided = CashTransactionBuilder::aCashTransaction()->withId(Uuid::uuid4()->toString())->forCompany($company)->withMoneyAccount($account)->withCashflowCategory($category)->build();
        $pending = CashTransactionBuilder::aCashTransaction()->withId(Uuid::uuid4()->toString())->forCompany($company)->withMoneyAccount($account)->build();
        $pending->setOccurredAt(new \DateTimeImmutable('-2 days'));
        $this->em->persist($decided);
        $this->em->persist($pending);
        $suggestion = new CashCategorySuggestion((string) $company->getId(), (string) $pending->getId(), Uuid::uuid4()->toString(), new \DateTimeImmutable());
        $suggestion->suggest((string) $category->getId(), 0.97, 'accepted', 'stub/categorize', 'categorize_transactions/v1', new \DateTimeImmutable());
        $this->em->persist($suggestion);
        $this->em->flush();
        for ($i = 0; $i < 100; ++$i) {
            $this->connection->insert('cash_category_suggestion', [
                'id' => Uuid::uuid7()->toString(),
                'company_id' => (string) $company->getId(),
                'transaction_id' => (string) $decided->getId(),
                'task_id' => Uuid::uuid4()->toString(),
                'status' => 'accepted',
                'category_id' => (string) $category->getId(),
                'confidence' => '0.9500',
                'verdict' => 'accepted',
                'requested_at' => '2026-10-01 12:00:00',
            ]);
        }

        return [$company, $suggestion->getId()];
    }

    private function company(string $operationAt): Company
    {
        ++$this->index;
        $user = UserBuilder::aUser()->withIndex($this->index)->build();
        $company = CompanyBuilder::aCompany()->withIndex($this->index)->withOwner($user)->build();
        $account = new MoneyAccount(Uuid::uuid4()->toString(), $company, MoneyAccountType::BANK, 'Main', 'RUB');
        $account->setOpeningBalance('0');
        $account->setOpeningBalanceDate(new \DateTimeImmutable('2025-01-01'));
        $tx = CashTransactionBuilder::aCashTransaction()->withId(Uuid::uuid4()->toString())->forCompany($company)->withMoneyAccount($account)->build();
        $tx->setOccurredAt(new \DateTimeImmutable($operationAt));
        foreach ([$user, $company, $account, $tx] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        return $company;
    }
}
