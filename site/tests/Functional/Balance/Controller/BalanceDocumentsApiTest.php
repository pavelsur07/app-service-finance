<?php

declare(strict_types=1);

namespace App\Tests\Functional\Balance\Controller;

use App\Company\Entity\Company;
use App\Tests\Support\Balance\BalanceApi;
use App\Tests\Support\Kernel\WebTestCaseBase;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class BalanceDocumentsApiTest extends WebTestCaseBase
{
    use BalanceApi;

    private const string URL = '/api/balance/documents';

    public function testDraftIsCreatedChangedAndPostedWithEdits(): void
    {
        [$client, $company, $asset, $passive] = $this->started();

        $draft = $this->ok($client, 'POST', self::URL, $this->body('operation', '2026-08-02', [], ['reason' => '']));
        self::assertResponseStatusCodeSame(201);
        self::assertSame([1, 'draft', null], [$draft['version'], $draft['status'], $draft['error']]);

        $body = $this->body('operation', '2026-08-02', [[$asset, 'increase', '10.50'], [$passive, 'increase', '10.50']], ['version' => 1]);
        $saved = $this->ok($client, 'PUT', $this->url($draft), $body);
        self::assertSame([$draft['id'], $draft['number'], 2, 'draft'], [$saved['id'], $saved['number'], $saved['version'], $saved['status']]);
        self::assertSame('10000', $this->balance($company, $asset));

        // Проводятся значения формы, а не прежний черновик.
        $body['lines'][0]['amount'] = $body['lines'][1]['amount'] = "1\u{00A0}020,30";
        $posted = $this->ok($client, 'PUT', $this->url($draft), ['version' => 2, 'post' => true] + $body);
        self::assertSame([4, 'posted', null], [$posted['version'], $posted['status'], $posted['error']]);
        self::assertSame('112030', $this->balance($company, $asset));
    }

    public function testRefusalKeepsDraftAndReturnsReason(): void
    {
        [$client, $company, $asset, $passive] = $this->started();
        $lines = [[$asset, 'increase', '10'], [$passive, 'increase', '7']];

        $refused = $this->ok($client, 'POST', self::URL, $this->body('operation', '2026-08-02', $lines, ['post' => true]));
        self::assertSame([1, 'draft'], [$refused['version'], $refused['status']]);
        self::assertStringContainsString('Разница 3,00 RUB', $refused['error']);
        self::assertSame(2, $this->documents($company));
        self::assertSame('10000', $this->balance($company, $asset));

        // Минус по счёту решает сервер: проводка откатывается, черновик остаётся.
        $minus = $this->ok($client, 'PUT', $this->url($refused), $this->body('operation', '2026-08-02', [[$asset, 'decrease', '200'], [$passive, 'decrease', '200']], ['post' => true, 'version' => 1]));
        self::assertSame([2, 'draft'], [$minus['version'], $minus['status']]);
        self::assertStringContainsString('отрицательный остаток', $minus['error']);
        self::assertSame('10000', $this->balance($company, $asset));

        // То же правило у проведения сохранённого черновика.
        $error = $this->fails($client, 422, 'balance_validation_failed', 'POST', $this->url($refused).'/post', ['version' => 2, 'confirmZero' => false]);
        self::assertStringContainsString('отрицательный остаток', $error['message']);
    }

    public function testRepeatedRequestsDoNotDuplicate(): void
    {
        [$client, $company, $asset, $passive] = $this->started();
        $lines = [[$asset, 'increase', '10'], [$passive, 'increase', '10']];

        $body = $this->body('operation', '2026-08-02', $lines);
        self::assertSame($this->ok($client, 'POST', self::URL, $body), $this->ok($client, 'POST', self::URL, $body));
        $this->fails($client, 409, 'balance_conflict', 'POST', self::URL, ['reason' => 'Другое'] + $body);
        self::assertSame(2, $this->documents($company));

        $body = $this->body('operation', '2026-08-03', $lines, ['post' => true]);
        self::assertSame($this->ok($client, 'POST', self::URL, $body), $this->ok($client, 'POST', self::URL, $body));
        self::assertSame(3, $this->documents($company));
        self::assertSame('11000', $this->balance($company, $asset));
        // Тот же запрос без проведения только находит документ — так форма узнаёт исход потерянного ответа.
        $found = $this->ok($client, 'POST', self::URL, ['post' => false] + $body);
        self::assertSame('posted', $found['status']);
        self::assertSame('11000', $this->balance($company, $asset));

        $refusal = $this->body('operation', '2026-08-04', [[$asset, 'increase', '5']], ['post' => true]);
        $first = $this->ok($client, 'POST', self::URL, $refusal);
        self::assertNotNull($first['error']);
        self::assertSame($first, $this->ok($client, 'POST', self::URL, $refusal));
        self::assertSame(4, $this->documents($company));
    }

    public function testStaleVersionAndPostedDocumentAreProtected(): void
    {
        [$client, $company, $asset, $passive] = $this->started();
        $lines = [[$asset, 'increase', '10'], [$passive, 'increase', '10']];
        $draft = $this->ok($client, 'POST', self::URL, $this->body('operation', '2026-08-02', $lines));
        $this->ok($client, 'PUT', $this->url($draft), $this->body('operation', '2026-08-02', $lines, ['version' => 1]));

        foreach ([['version' => 1], ['version' => null], ['version' => 1, 'post' => true]] as $over) {
            $this->fails($client, 409, 'balance_conflict', 'PUT', $this->url($draft), $this->body('operation', '2026-08-02', $lines, $over));
        }
        $this->fails($client, 409, 'balance_conflict', 'POST', $this->url($draft).'/post', ['version' => 1, 'confirmZero' => false]);
        $this->fails($client, 409, 'balance_conflict', 'DELETE', $this->url($draft).'?version=1');
        $this->fails($client, 400, 'bad_request', 'DELETE', $this->url($draft));

        $this->ok($client, 'POST', $this->url($draft).'/post', ['version' => 2, 'confirmZero' => false]);
        self::assertResponseStatusCodeSame(204);
        $this->fails($client, 403, 'access_denied', 'PUT', $this->url($draft), $this->body('operation', '2026-08-02', $lines, ['version' => 3, 'post' => true]));
        $this->fails($client, 409, 'balance_conflict', 'DELETE', $this->url($draft).'?version=3');
        self::assertSame('11000', $this->balance($company, $asset));
    }

    public function testZeroOpeningNeedsConfirmation(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $this->book($company);
        $this->pair($company);

        $body = $this->body('opening', '2026-08-01', [], ['post' => true]);
        $refused = $this->ok($client, 'POST', self::URL, $body);
        self::assertStringContainsString('нулевыми остатками', $refused['error']);
        $posted = $this->ok($client, 'PUT', $this->url($refused), ['confirmZero' => true, 'version' => 1] + $body);
        self::assertSame(['posted', null], [$posted['status'], $posted['error']]);
        $this->fails($client, 409, 'balance_conflict', 'POST', self::URL, $this->body('opening', '2026-08-01', []));
    }

    public function testDeleteDraft(): void
    {
        [$client, $company] = $this->started();
        $body = $this->body('operation', '2026-08-02', []);
        $draft = $this->ok($client, 'POST', self::URL, $body);
        $this->ok($client, 'DELETE', $this->url($draft).'?version=1');
        self::assertResponseStatusCodeSame(204);
        self::assertSame(1, $this->documents($company));
        // Запоздавший повтор создания не воскрешает удалённый черновик.
        $this->fails($client, 409, 'balance_conflict', 'POST', self::URL, $body);
    }

    public function testReversalIsIdempotent(): void
    {
        [$client, $company, $asset, $passive] = $this->started();
        $posted = $this->ok($client, 'POST', self::URL, $this->body('operation', '2026-08-02', [[$asset, 'increase', '10'], [$passive, 'increase', '10']], ['post' => true]));
        $url = $this->url($posted).'/reverse';
        $body = ['date' => '2026-08-03', 'reason' => 'Ошибка', 'requestKey' => Uuid::uuid7()->toString()];

        self::assertSame(['date' => 'Укажите дату.', 'reason' => 'Укажите основание.'], $this->fails($client, 422, 'balance_validation_failed', 'POST', $url, ['date' => '', 'reason' => ' '] + $body)['fields']);
        $early = $this->fails($client, 422, 'balance_validation_failed', 'POST', $url, ['date' => '2026-08-01'] + $body);
        self::assertStringContainsString('не может предшествовать', $early['message']);

        $reversal = $this->ok($client, 'POST', $url, $body);
        self::assertResponseStatusCodeSame(201);
        self::assertSame($reversal, $this->ok($client, 'POST', $url, $body));
        self::assertSame('10000', $this->balance($company, $asset));
        $this->fails($client, 409, 'balance_conflict', 'POST', $url, ['requestKey' => Uuid::uuid7()->toString()] + $body);
    }

    public function testOpeningAndCashDocumentsAreNotReversed(): void
    {
        [$client, $company, $asset, $passive] = $this->started();
        $body = ['date' => '2026-08-03', 'reason' => 'Ошибка', 'requestKey' => Uuid::uuid7()->toString()];
        $connection = $this->em()->getConnection();
        $opening = $connection->fetchOne("SELECT id FROM balance_operations WHERE company_id=? AND kind='opening'", [$company->getId()]);
        $this->fails($client, 422, 'balance_validation_failed', 'POST', self::URL.'/'.$opening.'/reverse', $body);

        $cash = $this->ok($client, 'POST', self::URL, $this->body('operation', '2026-08-02', [[$asset, 'increase', '10'], [$passive, 'increase', '10']], ['post' => true]));
        $source = Uuid::uuid7()->toString();
        $connection->update('balance_operations', ['request_key' => 'cash:'.$source.':post'], ['id' => $cash['id']]);
        self::assertStringContainsString('ДДС', $this->fails($client, 422, 'balance_validation_failed', 'POST', $this->url($cash).'/reverse', $body)['message']);
        $this->fails($client, 422, 'balance_validation_failed', 'POST', self::URL, ['requestKey' => 'cash:x'] + $this->body('operation', '2026-08-02', []));

        // Операцию ДДС за документом видит только владелец.
        $page = '/balance/documents/'.$cash['id'];
        $client->request('GET', $page);
        self::assertStringContainsString($source, (string) $client->getResponse()->getContent());
        $this->loginGranted($client, $company, prepare: true, post: true);
        $client->request('GET', $page);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString($source, (string) $client->getResponse()->getContent());
    }

    public function testFieldErrors(): void
    {
        [$client, $company, $asset] = $this->started();
        $error = $this->fails($client, 422, 'balance_validation_failed', 'POST', self::URL, $this->body('reversal', '2026-02-30', [['', 'up', '']]));
        self::assertSame(['kind' => 'Выберите вид документа.', 'date' => 'Укажите дату.', 'lines[0].accountId' => 'Выберите счёт.', 'lines[0].direction' => 'Укажите направление.', 'lines[0].amount' => 'Укажите сумму.'], $error['fields']);
        foreach ([[[$asset, 'increase', '1.234']], [[$asset, 'increase', '0']], [[$asset, 'increase', '1'], [$asset, 'decrease', '1']]] as $lines) {
            $this->fails($client, 422, 'balance_validation_failed', 'POST', self::URL, $this->body('operation', '2026-08-02', $lines));
        }
        $body = $this->body('operation', '2026-08-02', []);
        unset($body['post']);
        $this->api($client, 'POST', self::URL, $body);
        self::assertGreaterThanOrEqual(400, $client->getResponse()->getStatusCode());
        self::assertSame(1, $this->documents($company));
    }

    public function testForeignDocumentAndAccountAreNotFound(): void
    {
        [$client, $company, $asset] = $this->started();
        $draft = $this->ok($client, 'POST', self::URL, $this->body('operation', '2026-08-02', []));
        $this->book($this->login($client));
        $body = $this->body('operation', '2026-08-02', [], ['version' => 1]);
        foreach ([['PUT', '', $body], ['PUT', '', ['post' => true] + $body], ['DELETE', '?version=1', null], ['POST', '/post', ['version' => 1, 'confirmZero' => false]], ['POST', '/reverse', ['date' => '2026-08-03', 'reason' => 'Ошибка', 'requestKey' => 'k']]] as [$method, $path, $payload]) {
            $this->fails($client, 404, 'balance_not_found', $method, $this->url($draft).$path, $payload);
        }
        $this->fails($client, 404, 'balance_not_found', 'POST', self::URL, $this->body('operation', '2026-08-02', [[$asset, 'increase', '1']]));
        self::assertSame(2, $this->documents($company));
    }

    /** @param list<string> $allowed */
    #[DataProvider('grants')]
    public function testPrepareAndPostAreSeparateRights(bool $prepare, bool $post, array $allowed): void
    {
        [$client, $company, $asset, $passive] = $this->started();
        $lines = [[$asset, 'increase', '10'], [$passive, 'increase', '10']];
        $draft = $this->ok($client, 'POST', self::URL, $this->body('operation', '2026-08-02', $lines));
        $posted = $this->ok($client, 'POST', self::URL, $this->body('operation', '2026-08-02', $lines, ['post' => true]));
        $this->loginGranted($client, $company, $prepare, $post);

        $actions = [
            'create' => ['POST', self::URL, $this->body('operation', '2026-08-02', $lines)],
            'createPost' => ['POST', self::URL, $this->body('operation', '2026-08-02', $lines, ['post' => true])],
            'update' => ['PUT', $this->url($draft), $this->body('operation', '2026-08-02', $lines, ['version' => 1])],
            'post' => ['POST', $this->url($draft).'/post', ['version' => $prepare ? 2 : 1, 'confirmZero' => false]],
            'reverse' => ['POST', $this->url($posted).'/reverse', ['date' => '2026-08-03', 'reason' => 'Ошибка', 'requestKey' => Uuid::uuid7()->toString()]],
        ];
        foreach ($actions as $name => [$method, $url, $body]) {
            if (in_array($name, $allowed, true)) {
                $this->ok($client, $method, $url, $body);
            } else {
                $this->fails($client, 403, 'access_denied', $method, $url, $body);
            }
        }
        if (!$prepare) {
            $this->fails($client, 403, 'access_denied', 'DELETE', $this->url($draft).'?version=1');
        }
    }

    /** @return iterable<string, array{bool, bool, list<string>}> */
    public static function grants(): iterable
    {
        yield 'только чтение' => [false, false, []];
        yield 'подготовка' => [true, false, ['create', 'update']];
        yield 'проведение' => [false, true, ['post', 'reverse']];
        yield 'оба права' => [true, true, ['create', 'createPost', 'update', 'post', 'reverse']];
    }

    public function testMutationsNeedCsrf(): void
    {
        [$client, $company] = $this->started();
        $draft = $this->ok($client, 'POST', self::URL, $this->body('operation', '2026-08-02', []));
        foreach ([['POST', self::URL], ['PUT', $this->url($draft)], ['DELETE', $this->url($draft).'?version=1'], ['POST', $this->url($draft).'/post'], ['POST', $this->url($draft).'/reverse']] as [$method, $url]) {
            $client->jsonRequest($method, $url, $this->body('operation', '2026-08-02', [], ['version' => 1]));
            self::assertResponseStatusCodeSame(403);
        }
        self::assertSame(2, $this->documents($company));
    }

    /** @return array{KernelBrowser, Company, string, string} книга с проведёнными начальными остатками 100/100 */
    private function started(): array
    {
        $client = static::createClient();
        $company = $this->login($client);
        $this->book($company);
        [$asset, $passive] = $this->pair($company);
        $this->ok($client, 'POST', self::URL, $this->body('opening', '2026-08-01', [[$asset, 'increase', '100'], [$passive, 'increase', '100']], ['post' => true]));

        return [$client, $company, $asset, $passive];
    }

    /**
     * @param list<array{string, string, string}> $lines
     * @param array<string, mixed>                $over
     *
     * @return array<string, mixed>
     */
    private function body(string $kind, string $date, array $lines, array $over = []): array
    {
        return $over + [
            'requestKey' => Uuid::uuid7()->toString(), 'kind' => $kind, 'date' => $date, 'reason' => 'Проверка', 'version' => null, 'post' => false, 'confirmZero' => false,
            'lines' => array_map(static fn (array $line): array => ['accountId' => $line[0], 'direction' => $line[1], 'amount' => $line[2]], $lines),
        ];
    }

    /** @param array<string, mixed> $document */
    private function url(array $document): string
    {
        return self::URL.'/'.$document['id'];
    }

    private function balance(Company $company, string $account): string
    {
        return (string) $this->em()->getConnection()->fetchOne('SELECT balance FROM balance_account_states WHERE company_id=? AND account_id=?', [$company->getId(), $account]);
    }

    private function documents(Company $company): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM balance_operations WHERE company_id=?', [$company->getId()]);
    }
}
