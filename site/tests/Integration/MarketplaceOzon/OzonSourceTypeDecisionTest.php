<?php

declare(strict_types=1);

namespace App\Tests\Integration\MarketplaceOzon;

use App\MarketplaceOperations\Enum\OperationKind;
use App\MarketplaceOzon\Application\Action\ConfirmOzonSourceTypeAction;
use App\MarketplaceOzon\Application\Action\RequestOzonSourceTypeDraftsAction;
use App\MarketplaceOzon\Application\Service\OzonAccrualTypeDictionary;
use App\MarketplaceOzon\Application\Service\OzonSourceTypeDraftConsumer;
use App\MarketplaceOzon\Exception\OzonSourceTypeNotConfirmableException;
use App\MarketplaceOzon\Infrastructure\Query\OzonTranslationStore;
use App\ServiceGateway\Application\DTO\AiTaskResult;
use App\ServiceGateway\Enum\AiResultStatus;
use App\ServiceGateway\Facade\AiTaskFacadeInterface;
use App\MarketplaceRawFacts\Facade\MarketplaceRawFactsFacade;
use App\Tests\Support\Kernel\IntegrationTestCase;
use App\Tests\Support\ServiceGateway\FakeAiTasks;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Clock\MockClock;

final class OzonSourceTypeDecisionTest extends IntegrationTestCase
{
    private OzonTranslationStore $store;
    private FakeAiTasks $ai;
    private string $companyId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = new OzonTranslationStore($this->connection, new MockClock('2026-11-14 10:00:00'));
        $this->ai = new FakeAiTasks();
        $this->companyId = Uuid::uuid7()->toString();
        // код встретился в переводе дня: pending + карантин
        $this->store->resolveKinds(['ozon:service:12'], $this->companyId, '2026-11-10');
        $this->connection->executeStatement(
            "INSERT INTO moz_quarantine (company_id, connection_ref, operation_date, source_type, amount_minor, currency, row_count, source_refs, quarantined_at)
             VALUES (?, 'cabinet-1', '2026-11-10', 'ozon:service:12', -3000, 'RUB', 1, '[]', now())",
            [$this->companyId],
        );
    }

    public function testDraftIsRequestedOnceAndStoredFromResult(): void
    {
        self::assertSame(1, $this->request());
        self::assertSame(0, $this->request(), 'черновик уже запрошен');

        $sent = $this->ai->requests[0];
        self::assertSame([RequestOzonSourceTypeDraftsAction::TASK_TYPE, AiTaskFacadeInterface::PLATFORM_COMPANY_ID], [$sent['taskType'], $sent['companyId']]);
        self::assertStringStartsWith('ozon:service:12:', $sent['key']);
        self::assertSame(['ozon', 'ozon:service:12', 'Кросс-докинг', 'debit'], [$sent['payload']['channel'], $sent['payload']['source_type'], $sent['payload']['name'], $sent['payload']['sign']]);
        self::assertContains(['source_type' => 'ozon:service:32', 'name' => 'Логистика', 'kind' => 'logistics_to'], $sent['payload']['examples']);

        (new OzonSourceTypeDraftConsumer($this->store))->consume($this->aiResult($sent['taskId'], ['kind' => 'logistics_to', 'new_kind' => null, 'title' => 'Кросс-докинг', 'reason' => 'логистика до склада', 'confidence' => 0.7]));

        $draft = $this->pending()[0]['ai_draft'];
        self::assertSame(['needs_review', 'logistics_to', 'логистика до склада'], [$draft['status'] ?? null, $draft['kind'] ?? null, $draft['reason'] ?? null]);
    }

    public function testServiceFailureOrSwitchedOffServiceIsRetried(): void
    {
        $this->ai->fail = true;
        self::assertSame(0, $this->request());
        $draft = $this->pending()[0]['ai_draft'];
        self::assertSame('retry', $draft['status'] ?? null);

        $this->ai->fail = false;
        $this->ai->enabled = false;
        self::assertSame(0, $this->request());
        self::assertSame($draft, $this->pending()[0]['ai_draft']);

        $this->ai->enabled = true;
        self::assertSame(1, $this->request(), 'после включения сервиса черновик запрашивается');
        self::assertSame($draft['task_id'] ?? null, $this->ai->requests[0]['taskId']);
    }

    public function testDraftWaitsForOzonDescriptionAndReplacesStaleReply(): void
    {
        $this->store->confirm('ozon:service:12', OperationKind::LOGISTICS_TO, 'Подтверждённое название', Uuid::uuid7()->toString());
        $sourceType = 'ozon:service:301';
        $this->store->resolveKinds([$sourceType], $this->companyId, '2026-11-10');
        self::assertSame(0, $this->request());

        $this->importReference(1, 'Сбор за приёмку отправления');
        self::assertSame(1, $this->request());
        self::assertSame('Сбор за приёмку отправления', $this->ai->requests[0]['payload']['name']);
        self::assertSame(0, $this->request());

        $this->importReference(2, 'Сбор за обработку отправления');
        self::assertSame(1, $this->request());
        self::assertSame('Сбор за обработку отправления', $this->ai->requests[1]['payload']['name']);
        self::assertNotSame($this->ai->requests[0]['taskId'], $this->ai->requests[1]['taskId']);

        $consumer = new OzonSourceTypeDraftConsumer($this->store);
        $consumer->consume($this->aiResult($this->ai->requests[0]['taskId'], ['kind' => 'storage', 'title' => 'Устаревшее название']));
        self::assertSame('requested', $this->pending()[0]['ai_draft']['status'] ?? null);
        $consumer->consume($this->aiResult($this->ai->requests[1]['taskId'], ['kind' => 'mp_other_deductions', 'title' => 'Обработка']));
        self::assertSame('mp_other_deductions', $this->pending()[0]['ai_draft']['kind'] ?? null);
        self::assertSame('mp_other_deductions', $this->pending()[0]['suggested_kind']);
        self::assertSame('Сбор за обработку отправления', $this->pending()[0]['suggested_name']);
        self::assertSame(0, $this->request());

        $this->importReference(3, 'Сбор за приёмку отправления');
        self::assertSame(1, $this->request());
        self::assertNotSame($this->ai->requests[0]['taskId'], $this->ai->requests[2]['taskId']);
    }

    public function testChangeBeyondAiNameLimitStillCreatesNewDraft(): void
    {
        $this->store->confirm('ozon:service:12', OperationKind::LOGISTICS_TO, 'Кросс-докинг', Uuid::uuid7()->toString());
        $this->store->resolveKinds(['ozon:service:301'], $this->companyId, '2026-11-10');
        $prefix = str_repeat('а', 255);
        $this->importReference(1, $prefix.' — первое описание');
        self::assertSame(1, $this->request());
        self::assertSame($prefix, $this->ai->requests[0]['payload']['name']);
        $this->importReference(2, $prefix.' — исправление');
        self::assertSame(1, $this->request());
    }

    private function importReference(int $revision, string $description): void
    {
        $keys = ['company' => $this->companyId, 'revision' => $revision];
        $payload = json_encode(['id' => 301, 'name' => 'NewOzonService', 'description' => $description], \JSON_THROW_ON_ERROR);
        $this->connection->executeStatement(
            "INSERT INTO sf_fact (id, company_id, connection_ref, resource_type, period_key, source_key, payload_hash, payload, first_revision, last_seen_revision, created_at)
             VALUES (gen_random_uuid(), :company, 'cabinet-1', 'ozon.finance.accrual-types', 'ref', 'ozon:accrual-types:301', :hash, CAST(:payload AS jsonb), :revision, :revision, now())
             ON CONFLICT (company_id, connection_ref, resource_type, period_key, source_key, payload_hash) DO UPDATE SET last_seen_revision = EXCLUDED.last_seen_revision",
            $keys + ['payload' => $payload, 'hash' => hash('sha256', $payload)],
        );
        $this->connection->executeStatement(
            "INSERT INTO sf_period (id, company_id, connection_ref, resource_type, period_key, current_revision, fact_count, updated_at)
             VALUES (gen_random_uuid(), :company, 'cabinet-1', 'ozon.finance.accrual-types', 'ref', :revision, 1, now())
             ON CONFLICT (company_id, connection_ref, resource_type, period_key) DO UPDATE SET current_revision = EXCLUDED.current_revision, updated_at = EXCLUDED.updated_at",
            $keys,
        );
    }

    public function testConfirmDecidesOnceAndRejectsUnknownKind(): void
    {
        $confirm = new ConfirmOzonSourceTypeAction($this->store);
        $userId = Uuid::uuid7()->toString();

        try {
            $confirm('ozon:service:12', 'teleport', 'Кросс-докинг', $userId);
            self::fail('unknown kind must be rejected');
        } catch (OzonSourceTypeNotConfirmableException) {
        }

        $confirm('ozon:service:12', 'logistics_to', ' Кросс-докинг Ozon ', $userId);
        self::assertSame(['logistics_to', 'confirmed', 'Кросс-докинг Ozon', $userId], array_values((array) $this->connection->fetchAssociative(
            "SELECT kind, status, name, decided_by FROM moz_source_type WHERE source_type = 'ozon:service:12'",
        )));
        self::assertSame([], $this->pending());
        self::assertArrayHasKey(OzonTranslationStore::dayKey($this->companyId, 'cabinet-1', '2026-11-10'), $this->store->daysWithDecidedQuarantine());

        $this->expectException(OzonSourceTypeNotConfirmableException::class);
        $confirm('ozon:service:12', 'storage', 'x', $userId);
    }

    private function request(): int
    {
        return (new RequestOzonSourceTypeDraftsAction($this->store, $this->dictionary(), $this->ai, new MockClock('2026-11-14 10:00:00'), new NullLogger()))();
    }

    /** @return list<array{ai_draft: array<string, mixed>|null, suggested_kind: string|null, suggested_name: string}> */
    private function pending(): array
    {
        return $this->store->pendingForReview($this->dictionary()->names());
    }

    private function dictionary(): OzonAccrualTypeDictionary
    {
        return new OzonAccrualTypeDictionary(new MarketplaceRawFactsFacade($this->connection));
    }

    /**
     * @param array<string, mixed> $output
     */
    private function aiResult(string $taskId, array $output): AiTaskResult
    {
        return new AiTaskResult($taskId, RequestOzonSourceTypeDraftsAction::TASK_TYPE, $this->companyId, AiResultStatus::NEEDS_REVIEW, $output, [], 0.7, 'trace', ['deepseek/deepseek-flash'], 'v1', 10, 5, null, new \DateTimeImmutable('2026-11-14 10:01:00'));
    }
}
