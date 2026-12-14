<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Review;

use App\Cash\Application\DTO\CashCategoryReviewGroup;
use App\Cash\Application\DTO\CashCategoryReviewMonth;
use App\Cash\Application\DTO\CashCategoryReviewRow;
use App\Cash\Application\Review\CloseCashCategoryReviewAction;
use App\Cash\Application\Review\RecordCashCategoryReviewVerdictAction;
use App\Cash\Application\Review\SaveCashCategoryReviewMaterialityAction;
use App\Cash\Application\Review\UndoCashCategoryReviewVerdictAction;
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
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function testUndoOfCorrectionRestoresCategoryAndKeepsFirstSnapshot(): void
    {
        $tx = $this->tx($this->revenue);
        $this->verdict($tx, (string) $this->rent->getId());

        $this->undo($tx);

        self::assertSame($this->revenue->getId(), $this->connection->fetchOne('SELECT cashflow_category_id FROM cash_transaction WHERE id = ?', [$tx]));
        $row = $this->rowsById()[$tx];
        self::assertNull($row->verdict);
        self::assertSame(CashCategoryReviewItemKind::QUEUE, $row->kind);
        self::assertContains(Reason::DIRECTION_MISMATCH, $row->reasons);
        // Снова решить можно, снимок первого решения прежний.
        self::assertSame(CashCategoryReviewVerdict::CONFIRMED, $this->verdict($tx));
        self::assertSame(1, $this->rowCount('cash_category_review_item'));
    }

    public function testUndoOfCorrectionOfUncategorizedRemovesCategory(): void
    {
        $tx = $this->tx(null);
        $this->verdict($tx, (string) $this->rent->getId());

        $this->undo($tx);

        self::assertNull($this->connection->fetchOne('SELECT cashflow_category_id FROM cash_transaction WHERE id = ?', [$tx]));
        $row = $this->rowsById()[$tx];
        self::assertNull($row->verdict);
        self::assertSame(Source::NONE, $row->source);
    }

    public function testReturningToSameCategoryDoesNotReactivateOldConfirmation(): void
    {
        $tx = $this->tx($this->revenue);
        $this->verdict($tx);
        $id = (string) $this->revenue->getId();
        self::assertTrue($this->query->hasCurrentVerdict($this->companyId(), $tx, $id));
        self::assertFalse($this->query->hasCurrentVerdict(Uuid::uuid7()->toString(), $tx, $id));
        $this->categorize($tx, $this->phone);
        $this->categorize($tx, $this->revenue);
        self::assertFalse($this->query->hasCurrentVerdict($this->companyId(), $tx, $id));
    }

    public function testUndoOfConfirmationKeepsCategory(): void
    {
        $tx = $this->tx($this->revenue);
        $this->verdict($tx);
        self::assertSame(CashCategoryReviewVerdict::CONFIRMED, $this->rowsById()[$tx]->verdict);

        $this->undo($tx);

        self::assertFalse($this->query->hasCurrentVerdict($this->companyId(), $tx, (string) $this->revenue->getId()));
        self::assertNull($this->rowsById()[$tx]->verdict);
        self::assertSame($this->revenue->getId(), $this->connection->fetchOne('SELECT cashflow_category_id FROM cash_transaction WHERE id = ?', [$tx]));
    }

    public function testUndoKeepsVat(): void
    {
        $tx = $this->tx($this->revenue);
        $this->connection->executeStatement('UPDATE cash_transaction SET vat_rate_percent = 10, vat_amount = 123.45 WHERE id = ?', [$tx]);
        $this->em->clear();
        $this->verdict($tx, (string) $this->rent->getId());

        $this->undo($tx);

        self::assertSame('123.45', $this->connection->fetchOne('SELECT vat_amount FROM cash_transaction WHERE id = ?', [$tx]));
    }

    public function testUndoReturnsToDisabledCategory(): void
    {
        $tx = $this->tx($this->revenue);
        $this->verdict($tx, (string) $this->rent->getId());
        $this->connection->executeStatement("UPDATE cashflow_categories SET status = 'disabled' WHERE id = ?", [(string) $this->revenue->getId()]);
        $this->em->clear();

        $this->undo($tx);

        self::assertSame($this->revenue->getId(), $this->connection->fetchOne('SELECT cashflow_category_id FROM cash_transaction WHERE id = ?', [$tx]));
    }

    public function testUndoWithoutVerdictIsRefused(): void
    {
        $this->assertUndoRefused($this->tx($this->revenue));
    }

    public function testUndoIsRefusedWhenOperationChangedAfterVerdict(): void
    {
        $changed = $this->tx($this->revenue);
        $this->verdict($changed, (string) $this->rent->getId());
        $seen = $this->rowsById()[$changed]->decisionVersion();
        $this->categorize($changed, $this->phone);
        $this->assertUndoRefused($changed, $seen);
        self::assertSame($this->phone->getId(), $this->connection->fetchOne('SELECT cashflow_category_id FROM cash_transaction WHERE id = ?', [$changed]));
    }

    public function testUndoReturnsToCategoryBeforeLastDecision(): void
    {
        // Регрессия ревью: исправили, потом сменили статью в журнале, «Верно», «Отменить» — возвращалась самая первая.
        $confirmed = $this->tx($this->revenue);
        $corrected = $this->tx($this->revenue);
        $this->verdict($confirmed, (string) $this->rent->getId());
        $this->categorize($confirmed, $this->phone);
        self::assertSame(CashCategoryReviewVerdict::CONFIRMED, $this->verdict($confirmed));
        $this->undo($confirmed);
        self::assertSame($this->phone->getId(), $this->connection->fetchOne('SELECT cashflow_category_id FROM cash_transaction WHERE id = ?', [$confirmed]));
        self::assertNull($this->rowsById()[$confirmed]->verdict);

        $this->verdict($corrected, (string) $this->rent->getId());
        $this->categorize($corrected, $this->phone);
        self::assertSame(CashCategoryReviewVerdict::CORRECTED, $this->verdict($corrected, (string) $this->revenue->getId()));
        $this->undo($corrected);
        self::assertSame($this->phone->getId(), $this->connection->fetchOne('SELECT cashflow_category_id FROM cash_transaction WHERE id = ?', [$corrected]));
    }

    public function testUndoDoesNotMakeTheReviewerAuthorOfCategory(): void
    {
        $tx = $this->tx($this->revenue);
        $this->splitSource($tx, 'import');
        $this->verdict($tx, (string) $this->rent->getId());
        $this->undo($tx);

        $row = $this->rowsById()[$tx];
        self::assertSame(Source::IMPORT, $row->source);
        self::assertNull($row->categoryActorUserId);
        self::assertSame(CashCategoryReviewVerdict::CONFIRMED, $this->verdict($tx));
        self::assertSame(['source' => 'import', 'self_check' => false], $this->connection->fetchAssociative('SELECT source, self_check FROM cash_category_review_item'));
    }

    public function testUndoIsRefusedWhenOperationWasDecidedAgain(): void
    {
        // Регрессия ревью: старая форма отмены снимала новое решение с той же статьёй.
        $tx = $this->tx($this->revenue);
        $this->verdict($tx);
        $seen = $this->rowsById()[$tx]->decisionVersion();
        $this->undo($tx);
        $this->verdict($tx);

        $this->assertUndoRefused($tx, $seen);

        self::assertSame(1, $this->rowCount('cash_category_review_item'));
    }

    public function testUndoIsRefusedInClosedMonth(): void
    {
        $tx = $this->tx($this->revenue);
        $this->verdict($tx, (string) $this->rent->getId());
        $seen = $this->rowsById()[$tx]->decisionVersion();
        $this->close(Uuid::uuid7()->toString());

        $this->assertUndoRefused($tx, $seen);

        self::assertSame($this->rent->getId(), $this->connection->fetchOne('SELECT cashflow_category_id FROM cash_transaction WHERE id = ?', [$tx]));
    }

    public function testUndoOfForeignOperationIsNotFound(): void
    {
        $tx = $this->tx($this->revenue);
        $this->verdict($tx, (string) $this->rent->getId());
        $seen = $this->rowsById()[$tx]->decisionVersion();
        $user = UserBuilder::aUser()->withIndex(77)->build();
        $foreign = CompanyBuilder::aCompany()->withIndex(77)->withOwner($user)->build();
        $this->em->persist($user);
        $this->em->persist($foreign);
        $this->em->flush();

        $this->expectException(CashCategoryReviewTransactionNotFoundException::class);
        self::getContainer()->get(UndoCashCategoryReviewVerdictAction::class)((string) $foreign->getId(), $tx, $seen, $this->month());
    }

    public function testSuggestionsAreSelectableCategoriesDifferentFromCurrent(): void
    {
        $counterparty = $this->counterparty('Арендодатель');
        foreach (range(1, 3) as $i) {
            $this->old($this->tx($this->rent, counterparty: $counterparty));
        }
        $both = $this->tx($this->phone, counterparty: $counterparty);
        $this->suggestion($both, $this->rent, 'suggested');
        $agreed = $this->tx($this->rent);
        $this->suggestion($agreed, $this->rent, 'suggested');
        $selectable = [(string) $this->rent->getId() => true, (string) $this->phone->getId() => true];
        $rows = $this->rowsById();

        $suggestions = $rows[$both]->suggestions($selectable);
        self::assertCount(1, $suggestions);
        self::assertSame([(string) $this->rent->getId(), 'Аренда', 'ИИ 91% · обычно'], [$suggestions[0]->categoryId, $suggestions[0]->categoryName, $suggestions[0]->label()]);
        self::assertSame([], $rows[$agreed]->suggestions($selectable));
        self::assertTrue($rows[$agreed]->aiAgrees());
        // Статья стала группой или ушла в архив — кнопки нет.
        self::assertSame([], $rows[$both]->suggestions([(string) $this->phone->getId() => true]));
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

    public function testCorrectionKeepsVat(): void
    {
        $tx = $this->tx($this->rent);
        $this->connection->executeStatement("UPDATE cash_transaction SET vat_rate_percent = 20, vat_amount = '250.00' WHERE id = ?", [$tx]);

        $this->verdict($tx, (string) $this->phone->getId());

        self::assertSame(['vat_rate_percent' => 20, 'vat_amount' => '250.00'], $this->connection->fetchAssociative('SELECT vat_rate_percent, vat_amount FROM cash_transaction WHERE id = ?', [$tx]));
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

    public function testLockedPeriodAndForeignOperationsAreNotReviewed(): void
    {
        $locked = $this->tx($this->revenue, occurredAt: $this->month()->start);
        $this->connection->executeStatement('UPDATE companies SET finance_lock_before = ? WHERE id = ?', [$this->month()->start->modify('+10 days')->format('Y-m-d'), $this->companyId()]);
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

    public function testConfirmIsIdempotentAndCloseClosesTheMonth(): void
    {
        $tx = $this->tx($this->revenue);

        self::assertSame(CashCategoryReviewVerdict::CONFIRMED, $this->verdict($tx));
        self::assertSame(CashCategoryReviewVerdict::CONFIRMED, $this->verdict($tx));
        self::assertSame(1, $this->rowCount('cash_category_review_item'));
        self::assertSame(CashCategoryReviewVerdict::CONFIRMED, $this->rowsById()[$tx]->verdict);
        self::assertFalse($this->query->isClosed($this->companyId(), $this->month()));

        $reviewId = Uuid::uuid7()->toString();
        $review = $this->close($reviewId);
        $again = $this->close($reviewId);

        self::assertSame($review->getId(), $again->getId());
        self::assertSame(1, $this->rowCount('cash_category_review'));
        self::assertSame(1, $review->getCheckedCount());
        self::assertSame(0, $review->getCorrectedCount());
        self::assertEquals($this->month()->start, $review->getPeriodFrom());
        self::assertEquals($this->month()->end(), $review->getPeriodTo());
        self::assertSame($reviewId, $this->connection->fetchOne('SELECT review_id FROM cash_category_review_item'));
        self::assertTrue($this->query->isClosed($this->companyId(), $this->month()));
        self::assertFalse($this->query->isClosed($this->companyId(), $this->month(2)));

        // Форма из другой вкладки закрытый месяц второй раз не закроет.
        $this->expectException(CashCategoryReviewStateException::class);
        $this->close(Uuid::uuid7()->toString());
    }

    public function testClosedMonthAcceptsNoVerdicts(): void
    {
        $this->close(Uuid::uuid7()->toString());
        $tx = $this->tx($this->revenue);

        $this->expectException(CashCategoryReviewStateException::class);
        $this->verdict($tx, seen: $this->rowsById()[$tx]->categoryVersion());
    }

    public function testCloseRequiresVerdictForEveryRow(): void
    {
        $decided = $this->tx($this->revenue);
        $this->tx(null);
        $this->verdict($decided);

        try {
            $this->close(Uuid::uuid7()->toString());
            self::fail('Закрылась проверка с неразобранной операцией.');
        } catch (CashCategoryReviewStateException $e) {
            self::assertStringContainsString('Не решено операций: 1', $e->getMessage());
        }
        self::assertSame(0, $this->rowCount('cash_category_review'));
    }

    public function testOnlyOperationsOfTheMonthAreChecked(): void
    {
        $start = $this->month()->start;
        $first = $this->tx($this->revenue, occurredAt: $start);
        $last = $this->tx($this->revenue, occurredAt: $start->modify('last day of this month'));
        $this->tx($this->revenue, occurredAt: $start->modify('-1 day'));
        $this->tx($this->revenue, occurredAt: $start->modify('+1 month'));

        self::assertEqualsCanonicalizing([$first, $last], array_keys($this->rowsById()));
    }

    public function testClosingOneMonthLeavesVerdictsOfAnother(): void
    {
        $tx = $this->tx($this->revenue);
        $earlier = $this->tx($this->revenue, occurredAt: $this->month(2)->start);
        $this->verdict($tx);
        $this->verdict($earlier, month: $this->month(2));

        $review = $this->close(Uuid::uuid7()->toString());

        self::assertSame(1, $review->getCheckedCount());
        self::assertSame([$earlier], $this->connection->fetchFirstColumn('SELECT transaction_id FROM cash_category_review_item WHERE review_id IS NULL'));
        self::assertSame(CashCategoryReviewVerdict::CONFIRMED, $this->rowsById($this->month(2))[$earlier]->verdict);
    }

    public function testCloseAttachesOnlyItemsOfItsRows(): void
    {
        $kept = $this->tx($this->revenue);
        $deleted = $this->tx($this->revenue);
        $this->verdict($kept);
        $this->verdict($deleted);
        $this->connection->executeStatement('UPDATE cash_transaction SET deleted_at = now() WHERE id = ?', [$deleted]);

        $review = $this->close(Uuid::uuid7()->toString());

        self::assertSame(1, $review->getCheckedCount());
        self::assertSame([$kept], $this->connection->fetchFirstColumn('SELECT transaction_id FROM cash_category_review_item WHERE review_id = ?', [$review->getId()]));
    }

    public function testLateOperationOfClosedMonthGoesToTheNextReview(): void
    {
        $reviewed = [];
        foreach (range(1, 5) as $i) {
            $reviewed[] = $id = $this->tx($this->rent);
            $this->splitSource($id, 'import');
            $this->verdict($id);
        }
        $this->close(Uuid::uuid7()->toString());
        $late = $this->tx($this->rent);
        $this->splitSource($late, 'import');
        $this->connection->executeStatement('UPDATE cash_transaction SET created_at = ? WHERE id = ?', [(new \DateTimeImmutable())->format('Y-m-d H:i:s'), $late]);

        // Проверенные и не изменённые не возвращаются и мест в выборке не занимают.
        self::assertSame([$late], array_keys($this->rowsById($this->month(2))));
    }

    /** @return iterable<string, array{string}> */
    public static function arrivals(): iterable
    {
        yield 'перенесена датой' => ['occurredAt'];
        yield 'восстановлена' => ['RESTORE'];
    }

    /** Операция появилась в закрытом месяце без смены статьи и без создания. */
    #[DataProvider('arrivals')]
    public function testOperationMovedOrRestoredIntoClosedMonthIsLate(string $change): void
    {
        $this->close(Uuid::uuid7()->toString());
        $moved = $this->tx($this->revenue);
        self::assertSame([], $this->rowsById($this->month(2)));

        $this->audit($moved, 'RESTORE' === $change ? ['deletedAt' => ['2026-01-01', null]] : ['occurredAt' => ['2026-01-01', '2026-02-01']]);
        $this->connection->executeStatement('UPDATE audit_log SET action = ? WHERE entity_id = ? AND action = ?', ['RESTORE' === $change ? 'RESTORE' : 'UPDATE', $moved, 'UPDATE']);

        self::assertSame([$moved], array_keys($this->rowsById($this->month(2))));
    }

    public function testCategoryChangedAfterClosedReviewReturnsToQueue(): void
    {
        $tx = $this->tx($this->rent);
        $this->verdict($tx);
        $this->close(Uuid::uuid7()->toString());

        $this->categorize($tx, $this->phone);

        self::assertContains(Reason::CHANGED_AFTER_REVIEW, $this->rowsById($this->month(2))[$tx]->reasons);
    }

    public function testGroupVerdictConfirmsOrCorrectsAllOperations(): void
    {
        $landlord = $this->counterparty('Арендодатель');
        $ids = [];
        foreach (range(1, 3) as $i) {
            $ids[] = $this->tx($this->revenue, counterparty: $landlord);
        }
        $this->tx($this->revenue);

        $groups = CashCategoryReviewGroup::fromRows(array_values($this->rowsById()));
        self::assertCount(1, $groups);
        self::assertEqualsCanonicalizing($ids, array_map(static fn (CashCategoryReviewRow $row): string => $row->transactionId, $groups[0]->rows));
        self::assertSame('4500.00', $groups[0]->amount);
        self::assertSame([Reason::DIRECTION_MISMATCH, Reason::NEW_COUNTERPARTY], $groups[0]->reasons());

        self::assertSame([CashCategoryReviewVerdict::CORRECTED], array_values(array_unique($this->verdicts($groups[0]->seen(), (string) $this->rent->getId()), \SORT_REGULAR)));
        $rows = $this->rowsById();
        foreach ($ids as $id) {
            self::assertSame($this->rent->getId(), $rows[$id]->categoryId);
            self::assertSame(CashCategoryReviewVerdict::CORRECTED, $rows[$id]->verdict);
        }
        self::assertSame([], CashCategoryReviewGroup::fromRows(array_values($rows)));
    }

    public function testGroupVerdictIsRefusedAsAWholeWhenOneOperationChanged(): void
    {
        $landlord = $this->counterparty('Арендодатель');
        $first = $this->tx($this->revenue, counterparty: $landlord);
        $second = $this->tx($this->revenue, counterparty: $landlord);
        $seen = CashCategoryReviewGroup::fromRows(array_values($this->rowsById()))[0]->seen();
        $this->categorize($second, $this->phone);

        try {
            $this->verdicts($seen, (string) $this->rent->getId());
            self::fail('Групповой вердикт по изменившейся операции.');
        } catch (CashCategoryReviewStateException $e) {
            self::assertStringContainsString('изменилась', $e->getMessage());
        }
        self::assertSame(0, $this->rowCount('cash_category_review_item'));
        self::assertSame($this->revenue->getId(), $this->connection->fetchOne('SELECT cashflow_category_id FROM cash_transaction WHERE id = ?', [$first]));
    }

    /** Контрагента или сумму сменили, пока экран открыт: вердикт по группе прежнего контрагента — отказ целиком. */
    #[DataProvider('seenDetails')]
    public function testVerdictIsRefusedWhenShownDetailsChanged(string $column): void
    {
        $landlord = $this->counterparty('Арендодатель');
        $ids = [$this->tx($this->revenue, counterparty: $landlord), $this->tx($this->revenue, counterparty: $landlord)];
        $seen = CashCategoryReviewGroup::fromRows(array_values($this->rowsById()))[0]->seen();
        $value = 'amount' === $column ? '777.00' : $this->counterparty('Другой')->getId();
        $this->connection->executeStatement("UPDATE cash_transaction SET {$column} = ? WHERE id = ?", [$value, $ids[1]]);
        $this->em->clear();

        try {
            $this->verdicts($seen, (string) $this->rent->getId());
            self::fail('Операция изменилась с показа экрана.');
        } catch (CashCategoryReviewStateException) {
        }
        self::assertSame(0, $this->rowCount('cash_category_review_item'));
    }

    /** @return iterable<string, array{string}> */
    public static function seenDetails(): iterable
    {
        yield 'контрагент' => ['counterparty_id'];
        yield 'сумма' => ['amount'];
    }

    public function testGroupWithForeignOperationChangesNothing(): void
    {
        $own = $this->tx($this->revenue);
        $seen = [$own => $this->rowsById()[$own]->categoryVersion()];

        try {
            $this->verdicts([...$seen, Uuid::uuid4()->toString() => ''], (string) $this->rent->getId());
            self::fail('Группа с операцией не своей компании.');
        } catch (CashCategoryReviewTransactionNotFoundException) {
        }
        self::assertSame(0, $this->rowCount('cash_category_review_item'));
        self::assertSame($this->revenue->getId(), $this->connection->fetchOne('SELECT cashflow_category_id FROM cash_transaction WHERE id = ?', [$own]));
    }

    public function testMonthTotalsCompareWithAverageOfThreeMonths(): void
    {
        $this->tx($this->rent, amount: '900.00');
        $this->tx($this->rent, amount: '300.00', occurredAt: $this->month(2)->start);
        $this->tx($this->rent, amount: '600.00', occurredAt: $this->month(4)->start);
        $this->tx($this->rent, amount: '7777.00', occurredAt: $this->month(5)->start);
        $this->tx(null, amount: '50.00');

        $totals = [];
        foreach ($this->query->monthTotals($this->companyId(), $this->month()) as $total) {
            $totals[] = [$total->categoryName, $total->amount, $total->average];
        }

        // Среднее — по месяцам, где операции были: у молодой компании их меньше трёх.
        self::assertSame([['Аренда', '900.00', '450.00'], ['Без статьи', '50.00', '0.00']], $totals);
    }

    public function testCorrectedAmountOfClosedReview(): void
    {
        $this->verdict($this->tx($this->revenue, amount: '1000.00'), (string) $this->rent->getId());
        $this->verdict($this->tx($this->revenue, amount: '250.50'), (string) $this->rent->getId());
        $this->verdict($this->tx($this->revenue, amount: '70.00'));
        $review = $this->close(Uuid::uuid7()->toString());

        self::assertSame([$review->getId() => '1250.50'], $this->query->correctedAmounts($this->companyId()));
        self::assertSame([], $this->query->correctedAmounts(Uuid::uuid4()->toString()));
    }

    public function testReminderStartsOnTheSixthWhenLastMonthIsNotClosed(): void
    {
        $sixth = (new \DateTimeImmutable('first day of this month'))->setTime(9, 0)->modify('+5 days');
        self::assertNull($this->query->overdueMonth($this->companyId(), $sixth), 'Проверять нечего.');

        $this->tx($this->rent);
        self::assertNull($this->query->overdueMonth($this->companyId(), $sixth->modify('-1 day')));
        self::assertEquals($this->month(), $this->query->overdueMonth($this->companyId(), $sixth));

        $this->verdict(array_key_first($this->rowsById()) ?? '');
        $this->close(Uuid::uuid7()->toString());
        self::assertNull($this->query->overdueMonth($this->companyId(), $sixth));
    }

    /** @return array<string, CashCategoryReviewRow> */
    private function rowsById(?CashCategoryReviewMonth $month = null): array
    {
        $byId = [];
        foreach ($this->query->rows($this->companyId(), $month ?? $this->month(), $this->query->materiality($this->companyId(), new \DateTimeImmutable())) as $row) {
            $byId[$row->transactionId] = $row;
        }

        return $byId;
    }

    private function verdict(string $txId, ?string $categoryId = null, ?string $seen = null, ?CashCategoryReviewMonth $month = null): CashCategoryReviewVerdict
    {
        // Версия статьи, как её видел экран; строки вне проверки — версия из базы не нужна, отказ раньше.
        $seen ??= ($this->rowsById($month)[$txId] ?? null)?->categoryVersion() ?? '';

        return $this->verdicts([$txId => $seen], $categoryId, $month)[0];
    }

    /**
     * @param array<string, string> $seen
     *
     * @return list<CashCategoryReviewVerdict>
     */
    private function verdicts(array $seen, ?string $categoryId, ?CashCategoryReviewMonth $month = null): array
    {
        return self::getContainer()->get(RecordCashCategoryReviewVerdictAction::class)($this->companyId(), $seen, (string) $this->user->getId(), $categoryId, $month ?? $this->month());
    }

    private function undo(string $txId, ?string $seen = null): void
    {
        $this->em->clear();
        $seen ??= ($this->rowsById()[$txId] ?? null)?->decisionVersion() ?? '';
        self::getContainer()->get(UndoCashCategoryReviewVerdictAction::class)($this->companyId(), $txId, $seen, $this->month());
    }

    private function assertUndoRefused(string $txId, ?string $seen = null): void
    {
        try {
            $this->undo($txId, $seen);
            self::fail('Отмена прошла.');
        } catch (CashCategoryReviewStateException) {
            // Отказ внутри wrapInTransaction закрывает EntityManager.
            $manager = self::getContainer()->get('doctrine')->resetManager();
            self::assertInstanceOf(EntityManagerInterface::class, $manager);
            $this->em = $manager;
        }
    }

    private function close(string $reviewId): CashCategoryReview
    {
        return self::getContainer()->get(CloseCashCategoryReviewAction::class)($this->companyId(), $reviewId, $this->month(), (string) $this->user->getId());
    }

    /** Месяц N назад; 1 — прошлый, его и проверяют. */
    private function month(int $ago = 1): CashCategoryReviewMonth
    {
        return CashCategoryReviewMonth::choices(new \DateTimeImmutable())[$ago - 1];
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
            ->withOccurredAt($occurredAt ?? $this->month()->start->modify('+14 days'))
            ->build();
        $tx->setCounterparty($counterparty);
        $this->em->persist($tx);
        $this->em->flush();
        // Операция и её история создания — раньше отставания на commit (час) у закрытия проверки.
        $this->connection->executeStatement("UPDATE cash_transaction SET created_at = created_at - interval '2 hours' WHERE id = ?", [(string) $tx->getId()]);
        $this->connection->executeStatement("UPDATE audit_log SET created_at = created_at - interval '2 hours' WHERE entity_id = ?", [(string) $tx->getId()]);

        return (string) $tx->getId();
    }

    /** Операция — до проверяемого месяца. */
    private function old(string $txId): void
    {
        $this->connection->executeStatement('UPDATE cash_transaction SET occurred_at = ? WHERE id = ?', [$this->month()->start->modify('-20 days')->format('Y-m-d'), $txId]);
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
