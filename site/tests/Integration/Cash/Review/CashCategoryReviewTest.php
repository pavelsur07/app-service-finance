<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Review;

use App\Cash\Application\DTO\CashCategoryReviewRow;
use App\Cash\Application\Review\CloseCashCategoryReviewAction;
use App\Cash\Application\Review\RecordCashCategoryReviewVerdictAction;
use App\Cash\Application\Review\SaveCashCategoryReviewMaterialityAction;
use App\Cash\Application\Service\Transaction\CashTransactionSplitSynchronizer;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Review\CashCategoryReview;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\Accounts\MoneyAccountType;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Cash\Enum\Review\CashCategoryMaterialitySource;
use App\Cash\Enum\Review\CashCategoryReviewItemKind;
use App\Cash\Enum\Review\CashCategoryReviewReason as Reason;
use App\Cash\Enum\Review\CashCategoryReviewVerdict;
use App\Cash\Enum\Review\CashCategorySource as Source;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashTransactionSplitSource;
use App\Cash\Exception\CashCategoryReviewStateException;
use App\Cash\Exception\CashCategoryReviewTransactionNotFoundException;
use App\Cash\Infrastructure\Query\CashCategoryReviewQuery;
use App\Company\Entity\Company;
use App\Company\Entity\Counterparty;
use App\Company\Entity\User;
use App\Tests\Builders\Cash\CashCategoryReviewBuilder;
use App\Tests\Builders\Cash\CashCategoryReviewItemBuilder;
use App\Tests\Builders\Cash\CashCategoryReviewSettingBuilder;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CounterpartyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Ramsey\Uuid\Uuid;

/**
 * Проверка статей ДДС: очередь, источник статьи, выборка, порог, вердикты, закрытие
 * (docs/tasks/cash-category-review/plan.md).
 */
final class CashCategoryReviewTest extends IntegrationTestCase
{
    private User $user;
    private Company $company;
    private MoneyAccount $account;
    private CashflowCategory $rent;
    private CashflowCategory $revenue;
    private CashflowCategory $other;
    private CashflowCategory $phone;
    private CashCategoryReviewQuery $query;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = UserBuilder::aUser()->withEmail('review@example.com')->build();
        $this->company = CompanyBuilder::aCompany()->withOwner($this->user)->withName('Review')->build();
        $this->account = new MoneyAccount(Uuid::uuid4()->toString(), $this->company, MoneyAccountType::BANK, 'Main', 'RUB');
        $this->account->setOpeningBalance('0');
        $this->account->setOpeningBalanceDate(new \DateTimeImmutable('2025-01-01'));
        $this->rent = $this->category('Аренда', PaymentPlanType::OUTFLOW);
        $this->revenue = $this->category('Выручка', PaymentPlanType::INFLOW);
        $this->other = $this->category('Прочие расходы', PaymentPlanType::OUTFLOW);
        $this->phone = $this->category('Связь', PaymentPlanType::OUTFLOW);
        foreach ([$this->user, $this->company, $this->account, $this->rent, $this->revenue, $this->other, $this->phone] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->query = new CashCategoryReviewQuery($this->connection);
        $this->em->persist(CashCategoryReviewSettingBuilder::aSetting()->forCompanyId($this->companyId())->withThreshold('100000')->build());
        $this->em->flush();
    }

    public function testQueueReasons(): void
    {
        $uncategorized = $this->tx(null);
        $mismatch = $this->tx($this->revenue);
        $catchAll = $this->tx($this->other);
        $regular = $this->counterparty('Арендодатель');
        foreach (range(1, 3) as $i) {
            $this->old($this->tx($this->rent, counterparty: $regular));
        }
        $atypical = $this->tx($this->phone, counterparty: $regular);
        $renamed = $this->counterparty('ООО "НОВЫЙ" ИНН 7701000000');
        $renamed->setManualDisplayName('Новый');
        $newcomer = $this->tx($this->rent, counterparty: $renamed);
        $large = $this->tx($this->rent, amount: '100000.00');
        $aiDisagrees = $this->tx($this->rent);
        $this->suggestion($aiDisagrees, $this->revenue, 'suggested');
        // Отклонённая человеком подсказка уже решена — не причина.
        $dismissed = $this->tx($this->rent);
        $this->suggestion($dismissed, $this->revenue, 'dismissed');
        $aiAgrees = $this->tx($this->rent);
        $this->suggestion($aiAgrees, $this->rent, 'accepted');

        $rows = $this->rowsById();

        self::assertSame([Reason::UNCATEGORIZED], $rows[$uncategorized]->reasons);
        self::assertSame(Source::NONE, $rows[$uncategorized]->source);
        self::assertSame([Reason::DIRECTION_MISMATCH], $rows[$mismatch]->reasons);
        self::assertSame([Reason::CATCH_ALL], $rows[$catchAll]->reasons);
        self::assertSame([Reason::COUNTERPARTY_ATYPICAL], $rows[$atypical]->reasons);
        self::assertSame('Аренда', $rows[$atypical]->usualCategoryName);
        self::assertSame([Reason::NEW_COUNTERPARTY], $rows[$newcomer]->reasons);
        // Как в «Операциях ДДС»: исправленное название, если оно есть.
        self::assertSame('Новый', $rows[$newcomer]->counterpartyName);
        self::assertSame('Арендодатель', $rows[$atypical]->counterpartyName);
        self::assertSame([Reason::MATERIAL], $rows[$large]->reasons);
        self::assertSame([Reason::AI_DISAGREEMENT], $rows[$aiDisagrees]->reasons);
        self::assertSame('Выручка', $rows[$aiDisagrees]->aiCategoryName);
        self::assertSame([], $rows[$dismissed]->reasons);
        self::assertSame(CashCategoryReviewItemKind::QUEUE, $rows[$mismatch]->kind);
        // Согласие ИИ — не причина; операция только в выборке.
        self::assertSame([], $rows[$aiAgrees]->reasons);
        self::assertSame(Source::AI_ACCEPTED, $rows[$aiAgrees]->source);
    }

    public function testExcludesTransfersDeletedAndOldOperations(): void
    {
        $this->old($this->tx(null));
        $transfer = CashTransactionBuilder::aCashTransaction()->withId(Uuid::uuid4()->toString())->forCompany($this->company)
            ->withMoneyAccount($this->account)->asTransfer()->build();
        $this->em->persist($transfer);
        $deleted = $this->tx(null);
        $this->connection->executeStatement('UPDATE cash_transaction SET deleted_at = now() WHERE id = ?', [$deleted]);
        $this->em->flush();

        self::assertSame([], $this->rowsById());
    }

    public function testSourceOfCategory(): void
    {
        $manual = $this->tx($this->rent);
        $this->audit($manual, ['cashflowCategory' => [null, null]], (string) $this->user->getId());
        $rule = $this->tx($this->rent);
        $this->splitSource($rule, 'auto');
        $this->audit($rule, ['autoRules' => ['cashflowCategory' => ['id' => Uuid::uuid4()->toString(), 'revision' => 1]], 'changes' => ['cashflowCategory' => ['before' => null, 'after' => (string) $this->rent->getId()]]]);
        $aiAuto = $this->tx($this->rent);
        $this->splitSource($aiAuto, 'auto');
        $this->audit($aiAuto, ['aiSuggestion' => ['cashflowCategory' => ['id' => Uuid::uuid4()->toString()]], 'changes' => ['cashflowCategory' => ['before' => null, 'after' => (string) $this->rent->getId()]]]);
        $import = $this->tx($this->rent);
        $this->splitSource($import, 'import');

        $rows = $this->rowsById();

        self::assertSame(Source::MANUAL, $rows[$manual]->source);
        self::assertSame((string) $this->user->getId(), $rows[$manual]->categoryActorUserId);
        self::assertTrue($rows[$manual]->isSelfCheckFor((string) $this->user->getId()));
        self::assertSame(Source::RULE, $rows[$rule]->source);
        self::assertNull($rows[$rule]->categoryActorUserId);
        self::assertSame(Source::AI_AUTO, $rows[$aiAuto]->source);
        self::assertSame(Source::IMPORT, $rows[$import]->source);
        foreach ([$manual, $rule, $aiAuto, $import] as $id) {
            self::assertSame(CashCategoryReviewItemKind::SAMPLE, $rows[$id]->kind);
        }
    }

    public function testSampleTakesFivePerSourceAndIsStable(): void
    {
        foreach (range(1, 8) as $i) {
            $this->tx($this->rent);
        }

        $first = array_keys($this->rowsById());
        $second = array_keys($this->rowsById());

        self::assertCount(CashCategoryReviewQuery::SAMPLE_PER_SOURCE, $first);
        self::assertSame($first, $second);
    }

    public function testMaterialityFromTurnoverManualAndTop(): void
    {
        $this->saveThreshold(null);
        $now = new \DateTimeImmutable('2026-12-09 10:00:00');
        // Оборот 3 полных месяцев (сен–ноя) 3 456 789 ₽ → 1% среднего месячного = 11 522,63 → 12 000.
        $this->tx($this->rent, amount: '1000000.00', occurredAt: new \DateTimeImmutable('2026-09-01'));
        $this->tx($this->revenue, amount: '2000000.00', direction: CashDirection::INFLOW, occurredAt: new \DateTimeImmutable('2026-10-15'));
        $this->tx($this->rent, amount: '456789.00', occurredAt: new \DateTimeImmutable('2026-11-30'));
        // Декабрь и переводы в оборот не входят.
        $this->tx($this->rent, amount: '9000000.00', occurredAt: new \DateTimeImmutable('2026-12-01'));

        $auto = $this->query->materiality($this->companyId(), $now);
        self::assertSame('12000.00', $auto->threshold);
        self::assertSame(CashCategoryMaterialitySource::AUTO, $auto->source);

        $this->saveThreshold('50000');
        $manual = $this->query->materiality($this->companyId(), $now);
        self::assertSame('50000.00', $manual->threshold);
        self::assertSame(CashCategoryMaterialitySource::MANUAL, $manual->source);
        self::assertSame('12000.00', $manual->autoThreshold);

        // Истории меньше 3 полных месяцев — порога нет, существенны 10 крупнейших.
        $this->saveThreshold(null);
        $short = $this->query->materiality($this->companyId(), new \DateTimeImmutable('2026-11-15'));
        self::assertSame(CashCategoryMaterialitySource::TOP, $short->source);
        self::assertNull($short->threshold);
    }

    public function testTopTenAreMaterialWithoutThreshold(): void
    {
        $this->saveThreshold(null);
        foreach (range(1, 12) as $i) {
            $this->tx($this->rent, amount: sprintf('%d.00', 1000 * $i));
        }

        $material = array_filter($this->rowsById(), static fn (CashCategoryReviewRow $row): bool => in_array(Reason::MATERIAL, $row->reasons, true));

        self::assertCount(10, $material);
    }

    public function testConfirmIsIdempotentAndCloseStartsNextPeriod(): void
    {
        $tx = $this->tx($this->revenue);

        self::assertSame(CashCategoryReviewVerdict::CONFIRMED, $this->verdict($tx));
        self::assertSame(CashCategoryReviewVerdict::CONFIRMED, $this->verdict($tx));
        self::assertSame(1, $this->rowCount('cash_category_review_item'));
        self::assertSame(CashCategoryReviewVerdict::CONFIRMED, $this->rowsById()[$tx]->verdict);

        $reviewId = Uuid::uuid7()->toString();
        $from = $this->query->periodFrom($this->companyId(), new \DateTimeImmutable());
        $review = $this->close($reviewId, $from);
        $again = $this->close($reviewId, $from);

        self::assertSame($review->getId(), $again->getId());
        self::assertSame(1, $this->rowCount('cash_category_review'));
        self::assertSame(1, $review->getCheckedCount());
        self::assertSame(0, $review->getCorrectedCount());
        self::assertSame($reviewId, $this->connection->fetchOne('SELECT review_id FROM cash_category_review_item'));
        self::assertEquals($review->getPeriodTo(), $this->query->periodFrom($this->companyId(), new \DateTimeImmutable()));
        self::assertArrayNotHasKey($tx, $this->rowsById());

        // Форма из другой вкладки со старым началом периода закрыть ничего не может.
        $this->expectException(CashCategoryReviewStateException::class);
        $this->close(Uuid::uuid7()->toString(), $from);
    }

    public function testCloseRequiresVerdictForEveryRow(): void
    {
        $decided = $this->tx($this->revenue);
        $undecided = $this->tx(null);
        // Операции текущей секунды закрытие оставляет следующему периоду — эти созданы раньше.
        $this->connection->executeStatement("UPDATE cash_transaction SET created_at = now() - interval '1 minute' WHERE id IN (?, ?)", [$decided, $undecided]);
        $this->verdict($decided);

        try {
            $this->close(Uuid::uuid7()->toString(), $this->query->periodFrom($this->companyId(), new \DateTimeImmutable()));
            self::fail('Закрылась проверка с неразобранной операцией.');
        } catch (CashCategoryReviewStateException $e) {
            self::assertStringContainsString('Не решено операций: 1', $e->getMessage());
        }
        self::assertSame(0, $this->rowCount('cash_category_review'));
    }

    public function testCorrectChangesCategoryAndVerdictGoesStaleOnLaterChange(): void
    {
        $tx = $this->tx($this->revenue);

        self::assertSame(CashCategoryReviewVerdict::CORRECTED, $this->verdict($tx, (string) $this->rent->getId()));

        $this->em->clear();
        self::assertSame($this->rent->getId(), $this->em->find(CashTransaction::class, $tx)?->getCashflowCategory()?->getId());
        $item = $this->connection->fetchAssociative('SELECT verdict, category_before_id, category_after_id, self_check FROM cash_category_review_item');
        self::assertSame(['verdict' => 'corrected', 'category_before_id' => $this->revenue->getId(), 'category_after_id' => $this->rent->getId(), 'self_check' => false], $item);
        $row = $this->rowsById()[$tx];
        self::assertSame(CashCategoryReviewVerdict::CORRECTED, $row->verdict);
        self::assertSame(CashCategoryReviewItemKind::QUEUE, $row->kind);

        $this->categorize($tx, $this->phone);
        self::assertNull($this->rowsById()[$tx]->verdict);
    }

    public function testRedecidingCorrectedQueueRowKeepsFirstSnapshot(): void
    {
        // Регрессия ревью: после исправления причин нет, повторное «Верно» падало на инварианте (500).
        $tx = $this->tx(null);
        self::assertSame(CashCategoryReviewVerdict::CORRECTED, $this->verdict($tx, (string) $this->rent->getId()));
        $row = $this->rowsById()[$tx];
        self::assertSame([Reason::UNCATEGORIZED], $row->reasons);
        self::assertSame(CashCategoryReviewItemKind::QUEUE, $row->kind);

        self::assertSame(CashCategoryReviewVerdict::CORRECTED, $this->verdict($tx));
        self::assertSame(CashCategoryReviewVerdict::CORRECTED, $this->verdict($tx, (string) $this->phone->getId()));

        $item = $this->connection->fetchAssociative('SELECT kind, reasons, source, category_before_id, category_after_id FROM cash_category_review_item');
        self::assertSame(['kind' => 'queue', 'reasons' => '["uncategorized"]', 'source' => 'none', 'category_before_id' => null, 'category_after_id' => $this->phone->getId()], $item);
        self::assertSame(1, $this->rowCount('cash_category_review_item'));
    }

    public function testCorrectingBackToOriginalIsConfirmation(): void
    {
        $tx = $this->tx($this->rent);
        self::assertSame(CashCategoryReviewVerdict::CORRECTED, $this->verdict($tx, (string) $this->phone->getId()));
        self::assertSame(CashCategoryReviewVerdict::CONFIRMED, $this->verdict($tx, (string) $this->rent->getId()));
    }

    public function testUncategorizedCannotBeConfirmedNorCorrectedToGroupOrSystemCategory(): void
    {
        $tx = $this->tx(null);
        $group = $this->category('Офис', PaymentPlanType::OUTFLOW);
        $child = $this->category('Канцелярия', PaymentPlanType::OUTFLOW);
        $child->setParent($group);
        $system = $this->category('Не распределено', PaymentPlanType::OUTFLOW);
        $system->markAsSystem(CashflowCategory::CODE_UNALLOCATED);
        foreach ([$group, $child, $system] as $category) {
            $this->em->persist($category);
        }
        $this->em->flush();

        foreach ([null, (string) $group->getId(), (string) $system->getId()] as $categoryId) {
            try {
                $this->verdict($tx, $categoryId);
                self::fail('Операция без статьи прошла проверку.');
            } catch (CashCategoryReviewStateException) {
                // Отказ внутри wrapInTransaction закрывает EntityManager — как новый запрос.
                self::getContainer()->get('doctrine')->resetManager();
            }
        }

        // Отказ закрывает EntityManager (внутри wrapInTransaction) — дальше проверяем через соединение.
        self::assertSame(0, $this->rowCount('cash_category_review_item'));
        self::assertNull($this->connection->fetchOne('SELECT cashflow_category_id FROM cash_transaction WHERE id = ?', [$tx]));
    }

    public function testUncategorizedIsCorrectedToLeafCategory(): void
    {
        $tx = $this->tx(null);

        self::assertSame(CashCategoryReviewVerdict::CORRECTED, $this->verdict($tx, (string) $this->phone->getId()));
        self::assertSame($this->phone->getId(), $this->connection->fetchOne('SELECT cashflow_category_id FROM cash_transaction WHERE id = ?', [$tx]));
    }

    public function testCorrectedSampleRowStaysInItsSourceBucket(): void
    {
        foreach (range(1, 8) as $i) {
            $this->splitSource($this->tx($this->rent), 'import');
        }
        $sample = array_keys($this->rowsById());
        self::assertCount(5, $sample);

        $this->verdict($sample[0], (string) $this->phone->getId());

        $after = $this->rowsById();
        self::assertSame($sample, array_keys($after));
        self::assertSame(CashCategoryReviewItemKind::SAMPLE, $after[$sample[0]]->kind);
        self::assertSame('import', $this->connection->fetchOne('SELECT source FROM cash_category_review_item'));
    }

    public function testManualReturnToAcceptedCategoryIsManual(): void
    {
        $tx = $this->tx($this->rent);
        $this->suggestion($tx, $this->rent, 'accepted');
        $this->connection->executeStatement("UPDATE cash_category_suggestion SET decided_at = now() - interval '1 day' WHERE transaction_id = ?", [$tx]);
        self::assertSame(Source::AI_ACCEPTED, $this->rowsById()[$tx]->source);

        $this->audit($tx, ['cashflowCategory' => [(string) $this->phone->getId(), (string) $this->rent->getId()]], (string) $this->user->getId());

        self::assertSame(Source::MANUAL, $this->rowsById()[$tx]->source);
    }

    public function testCloseIgnoresFormPeriodEndCloserThanCommitLag(): void
    {
        $old = $this->tx($this->revenue);
        $this->verdict($old);
        $fresh = $this->tx($this->revenue);
        // Операция «только что»: её импорт ещё мог бы не закоммититься — в следующую проверку.
        $fiveMinutesAgo = (new \DateTimeImmutable('-5 minutes'))->format('Y-m-d H:i:s');
        $this->connection->executeStatement('UPDATE cash_transaction SET created_at = ? WHERE id = ?', [$fiveMinutesAgo, $fresh]);
        $this->connection->executeStatement('UPDATE audit_log SET created_at = ? WHERE entity_id = ?', [$fiveMinutesAgo, $fresh]);

        $review = $this->close(Uuid::uuid7()->toString(), $this->query->periodFrom($this->companyId(), new \DateTimeImmutable()));

        self::assertLessThanOrEqual($this->query->periodTo(new \DateTimeImmutable()), $review->getPeriodTo());
        self::assertSame(1, $review->getCheckedCount());
        self::assertArrayHasKey($fresh, $this->rowsById());
    }

    public function testCorrectionKeepsVat(): void
    {
        $tx = $this->tx($this->rent);
        $this->connection->executeStatement("UPDATE cash_transaction SET vat_rate_percent = 20, vat_amount = '250.00' WHERE id = ?", [$tx]);

        $this->verdict($tx, (string) $this->phone->getId());

        self::assertSame(['vat_rate_percent' => 20, 'vat_amount' => '250.00'], $this->connection->fetchAssociative('SELECT vat_rate_percent, vat_amount FROM cash_transaction WHERE id = ?', [$tx]));
    }

    public function testReviewedUnchangedDoesNotTakeSamplePlaces(): void
    {
        $reviewed = [];
        foreach (range(1, 5) as $i) {
            $reviewed[] = $id = $this->tx($this->rent);
            $this->splitSource($id, 'import');
        }
        // Статью правили после отсечки экрана, но до вердикта: запись истории попадает в окно следующего периода.
        foreach ($reviewed as $id) {
            $this->audit($id, ['cashflowCategory' => [(string) $this->phone->getId(), (string) $this->rent->getId()]]);
            $this->verdict($id);
        }
        $this->close(Uuid::uuid7()->toString(), $this->query->periodFrom($this->companyId(), new \DateTimeImmutable()));
        $new = $this->tx($this->rent);
        $this->splitSource($new, 'import');
        $this->connection->executeStatement('UPDATE cash_transaction SET created_at = ? WHERE id = ?', [(new \DateTimeImmutable('-30 minutes'))->format('Y-m-d H:i:s'), $new]);

        self::assertSame([$new], array_keys($this->rowsById()));
    }

    public function testVerdictRefusesWhenCategoryChangedSinceScreenWasShown(): void
    {
        $tx = $this->tx($this->rent);

        try {
            $this->verdict($tx, seen: $this->phone->getId().'|');
            self::fail('Вердикт по статье, которую проверяющий не видел.');
        } catch (CashCategoryReviewStateException $e) {
            self::assertStringContainsString('изменилась', $e->getMessage());
        }
        self::assertSame(0, $this->rowCount('cash_category_review_item'));
    }

    public function testCorrectionKeepsFieldsCommittedBeforeTheVerdict(): void
    {
        // Регрессия Codex: DTO собирался до блокировки операции и затирал чужую правку.
        $tx = $this->tx($this->rent);
        $this->em->find(CashTransaction::class, $tx); // устаревшая копия в identity map
        $this->connection->executeStatement("UPDATE cash_transaction SET description = 'чужая правка' WHERE id = ?", [$tx]);

        $this->verdict($tx, (string) $this->phone->getId());

        self::assertSame(['description' => 'чужая правка', 'cashflow_category_id' => $this->phone->getId()], $this->connection->fetchAssociative('SELECT description, cashflow_category_id FROM cash_transaction WHERE id = ?', [$tx]));
    }

    public function testDecidedSampleRowsKeepTheirPlaces(): void
    {
        foreach (range(1, 5) as $i) {
            $this->splitSource($this->tx($this->rent), 'import');
        }
        foreach (array_keys($this->rowsById()) as $id) {
            $this->verdict($id);
        }
        foreach (range(1, 6) as $i) {
            $this->splitSource($this->tx($this->rent), 'import');
        }

        self::assertCount(5, $this->rowsById());
        self::assertCount(5, array_filter($this->rowsById(), static fn ($row): bool => null !== $row->verdict));
    }

    public function testVerdictGoesStaleWhenCategoryHistoryIsWrittenAfterIt(): void
    {
        // Мультиразбивка: cashflow_category_id не меняется, смену статей видно только по истории.
        $tx = $this->tx($this->rent);
        $this->verdict($tx);
        $this->connection->executeStatement("UPDATE cash_category_review_item SET decided_at = now() - interval '1 minute'");
        $this->audit($tx, ['splits' => ['old' => [], 'new' => []]]);

        self::assertNull($this->rowsById()[$tx]->verdict);
    }

    public function testCloseAttachesOnlyItemsOfItsRowsAndDropsOrphans(): void
    {
        $kept = $this->tx($this->revenue);
        $deleted = $this->tx($this->revenue);
        $this->verdict($kept);
        $this->verdict($deleted);
        $this->connection->executeStatement('UPDATE cash_transaction SET deleted_at = now() WHERE id = ?', [$deleted]);

        $review = $this->close(Uuid::uuid7()->toString(), $this->query->periodFrom($this->companyId(), new \DateTimeImmutable()));

        self::assertSame(1, $review->getCheckedCount());
        self::assertSame([$kept], $this->connection->fetchFirstColumn('SELECT transaction_id FROM cash_category_review_item'));
    }

    public function testLockedPeriodAndForeignOperationsAreNotReviewed(): void
    {
        $locked = $this->tx($this->revenue, occurredAt: new \DateTimeImmutable('-40 days'));
        $this->connection->executeStatement('UPDATE companies SET finance_lock_before = ? WHERE id = ?', [(new \DateTimeImmutable('-10 days'))->format('Y-m-d'), $this->companyId()]);
        $foreignCompany = CompanyBuilder::aCompany()->withId(Uuid::uuid4()->toString())->withOwner($this->user)->withName('Чужая')->build();
        $this->em->persist($foreignCompany);
        $this->em->flush();
        $foreign = CashTransactionBuilder::aCashTransaction()->withId(Uuid::uuid4()->toString())->forCompany($foreignCompany)
            ->withMoneyAccount($this->account)->build();
        $this->em->persist($foreign);
        $this->em->flush();

        self::assertArrayNotHasKey($locked, $this->rowsById());
        try {
            $this->verdict($locked, (string) $this->rent->getId());
            self::fail('Вердикт по операции закрытого периода.');
        } catch (CashCategoryReviewStateException $e) {
            self::assertStringContainsString('не в текущей проверке', $e->getMessage());
        }
        try {
            $this->verdict((string) $foreign->getId(), (string) $this->rent->getId());
            self::fail('Вердикт по операции чужой компании.');
        } catch (CashCategoryReviewTransactionNotFoundException) {
        }
        $this->em->clear();
        self::assertSame($this->revenue->getId(), $this->em->find(CashTransaction::class, $locked)?->getCashflowCategory()?->getId());
        self::assertSame(0, $this->rowCount('cash_category_review_item'));
    }

    public function testCategoryChangedAfterClosedReviewReturnsToQueue(): void
    {
        $tx = $this->tx($this->rent);
        $this->verdict($tx);
        $review = $this->close(Uuid::uuid7()->toString(), $this->query->periodFrom($this->companyId(), new \DateTimeImmutable()));
        // Смена статьи после закрытия: запись истории позже закрытия.
        $this->connection->executeStatement('UPDATE cash_category_review_item SET decided_at = ?', [$review->getPeriodTo()->modify('-1 hour')->format('Y-m-d H:i:s')]);
        $this->connection->executeStatement('UPDATE cash_category_review SET period_to = ?, closed_at = ?', array_fill(0, 2, $review->getPeriodTo()->modify('-1 hour')->format('Y-m-d H:i:s')));

        $this->categorize($tx, $this->phone);

        self::assertContains(Reason::CHANGED_AFTER_REVIEW, $this->rowsById()[$tx]->reasons);
    }

    public function testAccuracyBySourceCountsClosedSampleOnly(): void
    {
        $review = CashCategoryReviewBuilder::aReview()->forCompanyId($this->companyId())
            ->forPeriod(new \DateTimeImmutable('-8 days'), new \DateTimeImmutable('-1 day'))->withCounts(4, 1)->build();
        $this->em->persist($review);
        $this->em->flush();
        $items = [
            CashCategoryReviewItemBuilder::anItem()->fromSource(Source::RULE),
            CashCategoryReviewItemBuilder::anItem()->fromSource(Source::RULE)->corrected(Uuid::uuid4()->toString()),
            CashCategoryReviewItemBuilder::anItem()->fromSource(Source::MANUAL),
            // Очередь в точность не входит: она выбрана по подозрению.
            CashCategoryReviewItemBuilder::anItem()->fromSource(Source::MANUAL)->inQueue([Reason::MATERIAL])->corrected(Uuid::uuid4()->toString()),
        ];
        foreach ($items as $builder) {
            $this->em->persist($builder->forCompanyId($this->companyId())->forTransactionId($this->tx($this->rent))->inReview($review->getId())->build());
        }
        $this->em->flush();

        $accuracy = [];
        foreach ($this->query->accuracy($this->companyId(), new \DateTimeImmutable()) as $line) {
            $accuracy[$line->source->value] = [$line->checked, $line->confirmed, $line->percent()];
        }

        self::assertSame(['manual' => [1, 1, 100], 'rule' => [2, 1, 50]], $accuracy);
    }

    public function testOverdueDays(): void
    {
        self::assertNull($this->query->overdueDays($this->companyId(), new \DateTimeImmutable()));

        $this->tx($this->rent);
        self::assertSame(8, $this->query->overdueDays($this->companyId(), new \DateTimeImmutable()));

        $review = CashCategoryReviewBuilder::aReview()->forCompanyId($this->companyId())
            ->forPeriod(new \DateTimeImmutable('-20 days'), new \DateTimeImmutable('-10 days'))->build();
        $this->em->persist($review);
        $this->em->flush();
        self::assertSame(10, $this->query->overdueDays($this->companyId(), new \DateTimeImmutable()));
        self::assertNull($this->query->overdueDays($this->companyId(), new \DateTimeImmutable('-5 days')));
    }

    /** @return array<string, CashCategoryReviewRow> */
    private function rowsById(): array
    {
        $now = new \DateTimeImmutable('+1 second');
        $rows = $this->query->rows(
            $this->companyId(),
            $this->query->periodFrom($this->companyId(), $now),
            $this->query->latestPeriodTo($now),
            $this->query->materiality($this->companyId(), $now),
        );
        $byId = [];
        foreach ($rows as $row) {
            $byId[$row->transactionId] = $row;
        }

        return $byId;
    }

    private function verdict(string $txId, ?string $categoryId = null, ?string $seen = null): CashCategoryReviewVerdict
    {
        // Версия статьи, как её видел экран; строки вне проверки — версия из базы не нужна, отказ раньше.
        $seen ??= ($this->rowsById()[$txId] ?? null)?->categoryVersion() ?? '';

        return self::getContainer()->get(RecordCashCategoryReviewVerdictAction::class)($this->companyId(), $txId, (string) $this->user->getId(), $categoryId, new \DateTimeImmutable('+1 second'), $seen);
    }

    private function close(string $reviewId, \DateTimeImmutable $from): CashCategoryReview
    {
        return self::getContainer()->get(CloseCashCategoryReviewAction::class)($this->companyId(), $reviewId, $from, $this->query->latestPeriodTo(new \DateTimeImmutable()), (string) $this->user->getId());
    }

    private function saveThreshold(?string $threshold): void
    {
        self::getContainer()->get(SaveCashCategoryReviewMaterialityAction::class)($this->companyId(), $threshold, (string) $this->user->getId());
    }

    private function tx(
        ?CashflowCategory $category,
        string $amount = '1500.00',
        ?Counterparty $counterparty = null,
        CashDirection $direction = CashDirection::OUTFLOW,
        ?\DateTimeImmutable $occurredAt = null,
    ): string {
        $tx = CashTransactionBuilder::aCashTransaction()
            ->withId(Uuid::uuid4()->toString())
            ->forCompany($this->company)
            ->withMoneyAccount($this->account)
            ->withDirection($direction)
            ->withAmount($amount)
            ->withCashflowCategory($category)
            ->withOccurredAt($occurredAt ?? new \DateTimeImmutable('-2 days'))
            ->build();
        $tx->setCounterparty($counterparty);
        $this->em->persist($tx);
        $this->em->flush();
        // Конец периода отстаёт от «сейчас» на час — операция и её история создания раньше.
        $this->connection->executeStatement("UPDATE cash_transaction SET created_at = created_at - interval '2 hours' WHERE id = ?", [(string) $tx->getId()]);
        $this->connection->executeStatement("UPDATE audit_log SET created_at = created_at - interval '2 hours' WHERE entity_id = ?", [(string) $tx->getId()]);

        return (string) $tx->getId();
    }

    /** Операция и её история создания — до текущего периода. */
    private function old(string $txId): void
    {
        $this->connection->executeStatement("UPDATE cash_transaction SET created_at = now() - interval '30 days', occurred_at = (now() - interval '30 days')::date WHERE id = ?", [$txId]);
        $this->connection->executeStatement("UPDATE audit_log SET created_at = now() - interval '30 days' WHERE entity_id = ?", [$txId]);
    }

    private function counterparty(string $name): Counterparty
    {
        $counterparty = CounterpartyBuilder::aCounterparty()->withId(Uuid::uuid4()->toString())->withCompany($this->company)->withName($name)->withInn(null)->build();
        $this->em->persist($counterparty);
        $this->em->flush();

        return $counterparty;
    }

    private function suggestion(string $txId, CashflowCategory $category, string $status): void
    {
        $this->connection->insert('cash_category_suggestion', [
            'id' => Uuid::uuid7()->toString(),
            'company_id' => $this->companyId(),
            'transaction_id' => $txId,
            'task_id' => Uuid::uuid4()->toString(),
            'status' => $status,
            'category_id' => (string) $category->getId(),
            'confidence' => '0.9100',
            'verdict' => 'accepted',
            'requested_at' => (new \DateTimeImmutable('-1 day'))->format('Y-m-d H:i:s'),
            'decided_by_user_id' => 'accepted' === $status || 'dismissed' === $status ? (string) $this->user->getId() : null,
        ]);
    }

    /** @param array<string, mixed> $diff */
    private function audit(string $txId, array $diff, ?string $actor = null): void
    {
        $this->connection->insert('audit_log', [
            'id' => Uuid::uuid4()->toString(),
            'company_id' => $this->companyId(),
            'entity_class' => CashTransaction::class,
            'entity_id' => $txId,
            'action' => 'UPDATE',
            'diff' => json_encode($diff, \JSON_THROW_ON_ERROR),
            'actor_user_id' => $actor,
            'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s.u'),
        ]);
    }

    private function splitSource(string $txId, string $source): void
    {
        $this->connection->executeStatement('UPDATE cash_transaction_split SET source = ? WHERE cash_transaction_id = ?', [$source, $txId]);
    }

    private function categorize(string $txId, CashflowCategory $category): void
    {
        $tx = $this->em->find(CashTransaction::class, $txId);
        self::assertNotNull($tx);
        $tx->setCashflowCategory($this->em->find(CashflowCategory::class, $category->getId()));
        self::getContainer()->get(CashTransactionSplitSynchronizer::class)->sync($tx, CashTransactionSplitSource::MANUAL);
        $this->em->flush();
    }

    private function rowCount(string $table): int
    {
        return (int) $this->connection->fetchOne(sprintf('SELECT count(*) FROM %s WHERE company_id = ?', $table), [$this->companyId()]);
    }

    private function category(string $name, PaymentPlanType $type): CashflowCategory
    {
        $category = new CashflowCategory(Uuid::uuid4()->toString(), $this->company);
        $category->setName($name);
        $category->setOperationType($type);

        return $category;
    }

    private function companyId(): string
    {
        return (string) $this->company->getId();
    }
}
