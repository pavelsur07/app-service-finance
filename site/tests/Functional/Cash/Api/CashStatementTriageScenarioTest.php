<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Api;

use App\Cash\Facade\CashFacade;
use App\Cash\Message\ApplyAutoRulesForTransaction;
use App\Cash\MessageHandler\ApplyAutoRulesForTransactionHandler;
use App\Tests\Functional\Cash\Api\AutoRule\AutoRuleApiTestTrait;
use App\Tests\Support\Cash\ControlStatement;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/** Сквозной пример docs/tasks/cash-dds-automation/plan.md, раздел 3: выписка → пакет → отмена → правило → повторный импорт. */
final class CashStatementTriageScenarioTest extends WebTestCaseBase
{
    use AutoRuleApiTestTrait;

    private const string BATCHES = '/api/cash/assignment-batches';
    private const string FORM = '/api/cash/auto-rules/form';

    private KernelBrowser $client;
    private ControlStatement $statement;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $this->statement = ControlStatement::seed($this->em(), static::getContainer()->get(CashFacade::class), 9801);
        self::assertSame([9, 1, 0], $this->statement->import());
        $this->statement->classify();
        $this->login($this->client, $this->statement->owner, $this->statement->company);
    }

    public function testStatementIsFullyAssignedAndBalanceStays(): void
    {
        self::assertSame([3, 6], $this->counts());
        self::assertSame('338000.00', $this->balance());

        $first = $this->assign('ads', ['03', '04']);
        self::assertSame([5, 4], $this->counts());
        $this->send($this->client, 'POST', self::BATCHES.'/'.$first.'/undo');
        self::assertResponseIsSuccessful();
        self::assertSame([3, 6], $this->counts());

        $batch = $this->assign('ads', ['03', '04']);
        $before = $this->operations();
        $this->saveRule($batch, 'automatic');
        self::assertSame($before, $this->operations(), 'Проверка и сохранение правила не меняют прошлые операции.');

        foreach (['cloud' => '05', 'interest' => '07', 'bank' => '08', 'rent' => '09'] as $category => $line) {
            $this->assign($category, [$line]);
        }
        self::assertSame([9, 0], $this->counts());
        self::assertSame('338000.00', $this->balance());

        $firstImport = $this->statement->importId;
        self::assertSame([0, 10, 0], $this->statement->import(), 'Повторная загрузка не создаёт движений.');
        self::assertSame('338000.00', $this->balance());
        self::assertSame([9, 0], $this->counts($firstImport), 'История первой загрузки доступна.');
    }

    public function testRuleDraftTakesOnlyCommonTraitsAndStaysOff(): void
    {
        $batch = $this->assign('ads', ['03', '04']);

        $form = $this->getJson($this->client, self::FORM.'?fromBatch='.$batch);

        $values = $form['values'];
        self::assertSame(['Яндекс → Реклама', 'disabled', 'OUTFLOW', $this->category('ads')], [$values['name'], $values['mode'], $values['operation_type'], $values['cashflow_category_id']]);
        self::assertSame([['COUNTERPARTY', 'EQUAL', null], ['DESCRIPTION', 'ALL_WORDS', 'реклама']], array_map(
            static fn (array $condition): array => [$condition['field'], $condition['operator'], $condition['value']],
            $values['conditions'],
        ));
        self::assertNull($form['source_transaction']);
        self::assertSame([$batch, 2, 'Реклама'], [$form['source_batch']['id'], $form['source_batch']['count'], $form['source_batch']['category_name']]);
        self::assertSame([['Яндекс · облачный сервис', null, false]], array_map(
            static fn (array $example): array => [$example['description'], $example['category_name'], $example['matches']],
            $form['source_batch']['examples'],
        ), 'Операция того же контрагента, которую правило не возьмёт.');
        self::assertSame(0, $this->rules());
    }

    /** Очередь делит группы по номеру договора — правило из группы не должно брать другой договор. */
    public function testDraftKeepsTheCommonContractNumber(): void
    {
        $rows = [];
        foreach ([['c1', '125', '1'], ['c2', '125', '2'], ['other', '1250', '3']] as [$line, $contract, $invoice]) {
            $rows[] = [$line, false, '100.00', 'Поставка по договору № '.$contract.', счёт '.$invoice, '7736207543', 'Яндекс'];
        }
        $this->statement->import($rows);
        $batch = $this->assign('cloud', ['c1', 'c2']);

        $form = $this->getJson($this->client, self::FORM.'?fromBatch='.$batch);

        self::assertSame('поставка договору 125', $form['values']['conditions'][1]['value']);
        self::assertSame([], array_filter($form['source_batch']['examples'], static fn (array $example): bool => $example['matches']));
    }

    public function testEnabledRuleWorksOnNewOperationsOnly(): void
    {
        $batch = $this->assign('ads', ['03', '04']);
        $this->saveRule($batch, 'automatic');
        $this->statement->import([
            ['new-ads', false, '7000.00', 'Яндекс · реклама, счёт 103', '7736207543', 'Яндекс'],
            ['new-cloud', false, '900.00', 'Яндекс · облачный сервис', '7736207543', 'Яндекс'],
        ]);
        foreach (['new-ads', 'new-cloud'] as $line) {
            static::getContainer()->get(ApplyAutoRulesForTransactionHandler::class)(new ApplyAutoRulesForTransaction(
                $this->statement->id($line), (string) $this->statement->company->getId(), new \DateTimeImmutable(),
            ));
        }

        self::assertSame($this->category('ads'), $this->assigned('new-ads'));
        self::assertNotSame($this->category('ads'), $this->assigned('new-cloud'));
        self::assertNull($this->assigned('05'));
    }

    public function testOneBatchGivesOneRuleThatSurvivesUndo(): void
    {
        $batch = $this->assign('ads', ['03', '04']);
        self::assertNull($this->last()['rule_id']);
        $this->saveRule($batch, 'disabled');
        self::assertSame($batch, $this->last()['rule_id']);
        self::assertSame('Правило по этому назначению уже создано.', $this->error($this->client, self::FORM.'?fromBatch='.$batch, 404)['message']);

        $this->send($this->client, 'POST', self::BATCHES.'/'.$batch.'/undo');
        self::assertResponseIsSuccessful();
        self::assertSame([true, $batch], [$this->last()['undone'], $this->last()['rule_id']]);
        self::assertSame(1, $this->rules());
    }

    public function testDeletedRuleCanBeCreatedAgain(): void
    {
        $batch = $this->assign('ads', ['03', '04']);
        $this->saveRule($batch, 'disabled');
        $this->send($this->client, 'DELETE', '/api/cash/auto-rules/'.$batch);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->rules());

        // Содержимое то же, подпись совпадает с прежней: «уже сохранено» здесь было бы неправдой.
        $this->saveRule($batch, 'disabled');
        self::assertSame(1, $this->rules());
    }

    public function testUndoBetweenCheckAndSaveStopsTheRule(): void
    {
        $batch = $this->assign('ads', ['03', '04']);
        $values = $this->getJson($this->client, self::FORM.'?fromBatch='.$batch)['values'];
        $checked = $this->send($this->client, 'POST', '/api/cash/auto-rules/preview', ['draft_id' => $batch, 'values' => $values]);
        self::assertResponseIsSuccessful();
        $this->send($this->client, 'POST', self::BATCHES.'/'.$batch.'/undo');
        self::assertResponseIsSuccessful();

        $this->send($this->client, 'POST', '/api/cash/auto-rules/save', ['draft_id' => $batch, 'confirmation' => $checked['confirmation'], 'values' => $values]);
        self::assertResponseStatusCodeSame(422);
        $this->send($this->client, 'POST', '/api/cash/auto-rules/preview', ['draft_id' => $batch, 'values' => $values]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, $this->rules());
    }

    public function testCheckTakesOnlyOwnBatchIdAndReportsExistingRule(): void
    {
        $batch = $this->assign('ads', ['03', '04']);
        $values = $this->getJson($this->client, self::FORM.'?fromBatch='.$batch)['values'];
        $this->login($this->client, $this->member($this->statement->company, 9891, 'write'), $this->statement->company);
        $checked = $this->send($this->client, 'POST', '/api/cash/auto-rules/preview', ['draft_id' => $batch, 'values' => $values]);
        self::assertResponseIsSuccessful();
        self::assertNotSame($batch, $checked['draft_id'], 'Чужой ID пакета правилу не достаётся.');

        $this->login($this->client, $this->statement->owner, $this->statement->company);
        $this->saveRule($batch, 'disabled');
        $error = $this->send($this->client, 'POST', '/api/cash/auto-rules/preview', ['draft_id' => $batch, 'values' => ['name' => 'Другое'] + $values]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('Правило по этому назначению уже создано.', $error['error']['message']);
    }

    public function testExamplesShowMatchesFirst(): void
    {
        $rows = [['old-ads', false, '100.00', 'Яндекс · реклама, старая', '7736207543', 'Яндекс']];
        foreach (range(1, 6) as $n) {
            $rows[] = ['other-'.$n, false, '10.00', 'Яндекс · подписка', '7736207543', 'Яндекс'];
        }
        $batch = $this->assign('ads', ['03', '04']);
        $this->statement->import($rows);
        $this->em()->getConnection()->executeStatement('UPDATE cash_transaction SET occurred_at = CURRENT_DATE - 30 WHERE id = ?', [$this->statement->id('old-ads')]);

        $examples = $this->getJson($this->client, self::FORM.'?fromBatch='.$batch)['source_batch']['examples'];

        self::assertCount(5, $examples);
        self::assertSame([$this->statement->id('old-ads'), true], [$examples[0]['id'], $examples[0]['matches']]);
    }

    public function testDraftNeedsOwnAppliedBatch(): void
    {
        $message = 'Назначение не найдено или отменено.';
        $plan = $this->send($this->client, 'POST', self::BATCHES, ['category_id' => $this->category('ads'), 'ids' => [$this->statement->id('03')]]);
        foreach ([$plan['id'], Uuid::uuid7()->toString(), 'bad'] as $id) {
            self::assertSame($message, $this->error($this->client, self::FORM.'?fromBatch='.$id, 404)['message']);
        }
        $batch = $this->assign('ads', ['04']);
        $this->login($this->client, $this->member($this->statement->company, 9890, 'write'), $this->statement->company);
        self::assertSame($message, $this->error($this->client, self::FORM.'?fromBatch='.$batch, 404)['message'], 'Пакет другого пользователя.');
    }

    /** @param list<string> $lines */
    private function assign(string $category, array $lines): string
    {
        $ids = array_map($this->statement->id(...), $lines);
        $plan = $this->send($this->client, 'POST', self::BATCHES, ['category_id' => $this->category($category), 'ids' => $ids]);
        self::assertResponseIsSuccessful();
        $this->send($this->client, 'POST', self::BATCHES.'/'.$plan['id'].'/confirm', ['key' => Uuid::uuid7()->toString(), 'ids' => $ids]);
        self::assertResponseIsSuccessful();

        return $plan['id'];
    }

    private function saveRule(string $batch, string $mode): void
    {
        $values = ['mode' => $mode] + $this->getJson($this->client, self::FORM.'?fromBatch='.$batch)['values'];
        $checked = $this->send($this->client, 'POST', '/api/cash/auto-rules/preview', ['draft_id' => $batch, 'values' => $values]);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame($batch, $checked['draft_id']);
        self::assertSame(2, $checked['preview']['diagnostics']['matched'] ?? null);
        $this->send($this->client, 'POST', '/api/cash/auto-rules/save', ['draft_id' => $batch, 'confirmation' => $checked['confirmation'], 'values' => $values]);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
    }

    /** @return array{int, int} со статьёй, без статьи */
    private function counts(?string $import = null): array
    {
        $summary = $this->getJson($this->client, '/api/cash/assignment-queue?importId='.($import ?? $this->statement->importId))['summary'];

        return [array_column($summary['statuses'], 'count', 'status')['assigned'], $summary['open_count']];
    }

    /** @return array<string, mixed> */
    private function last(): array
    {
        return $this->getJson($this->client, self::BATCHES.'/last')['batch'];
    }

    private function balance(): string
    {
        $account = (string) $this->statement->account->getId();

        return bcadd(static::getContainer()->get(CashFacade::class)->getClosingBalancesUpToDate((string) $this->statement->company->getId(), new \DateTimeImmutable('today'), [$account])[$account], '0', 2);
    }

    private function category(string $code): string
    {
        return (string) $this->statement->categories[$code]->getId();
    }

    private function assigned(string $line): ?string
    {
        $id = $this->em()->getConnection()->fetchOne('SELECT cashflow_category_id FROM cash_transaction WHERE id = ?', [$this->statement->id($line)]);

        return \is_string($id) ? $id : null;
    }

    private function rules(): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM cash_transaction_auto_rule WHERE company_id = ?', [$this->statement->company->getId()]);
    }

    private function operations(): string
    {
        return (string) $this->em()->getConnection()->fetchOne(
            "SELECT md5(string_agg(concat_ws('|', id, amount, direction, description, cashflow_category_id, updated_at), ',' ORDER BY id)) FROM cash_transaction WHERE company_id = ?",
            [$this->statement->company->getId()],
        );
    }
}
