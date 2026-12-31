<?php

declare(strict_types=1);

namespace App\Tests\Functional\Balance\Controller;

use App\Company\Entity\Company;
use App\Company\Security\AccessLevel;
use App\Tests\Builders\Balance\BalanceOperationBuilder;
use App\Tests\Builders\Balance\BalanceOperationLineBuilder;
use App\Tests\Support\Balance\BalanceApi;
use App\Tests\Support\Kernel\WebTestCaseBase;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;

final class BalanceAccountsApiTest extends WebTestCaseBase
{
    use BalanceApi;

    private const string URL = '/api/balance/accounts';

    public function testListReturnsTreeBalancesAndUsageFlags(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $this->book($company);
        [$posted, $drafted] = $this->pair($company);
        $article = $this->article($company, 'Касса');
        $clean = $this->account($company, $article, 'CASH', 'Касса', allowNegative: true);
        $referenced = $this->account($company, $article, 'CASH2', 'Вторая касса');
        $this->operation($company, $posted, 'posted');
        $this->operation($company, $drafted, 'draft', '2');
        $this->reference($company, $referenced);
        $this->state($company, $posted, '9007199254740993');
        $foreign = $this->newCompany();
        $this->pair($foreign);

        $list = $this->ok($client, 'GET', self::URL);

        self::assertSame(['RUB', 2], [$list['currency'], $list['digits']]);
        self::assertSame((new \DateTimeImmutable('now', new \DateTimeZone('Europe/Moscow')))->format('Y-m-d'), $list['today']);
        self::assertSame(['manage' => true, 'prepare' => true], $list['permissions']);
        self::assertCount(3, $list['articles']);
        self::assertSame(['id', 'parentId', 'name', 'path', 'type', 'kind', 'archived'], array_keys($list['articles'][0]));
        $accounts = array_column($list['accounts'], null, 'id');
        self::assertCount(4, $accounts);
        self::assertSame('9007199254740993', $accounts[$posted]['balance']);
        self::assertSame(['0', true, false], [$accounts[$clean]['balance'], $accounts[$clean]['allowNegative'], $accounts[$clean]['archived']]);
        $flags = static fn (string $id): array => [$accounts[$id]['hasPostings'], $accounts[$id]['deletable']];
        self::assertSame([[true, false], [false, false], [false, true], [false, false]], array_map($flags, [$posted, $drafted, $clean, $referenced]));
    }

    public function testDigitsFollowBookCurrency(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $this->book($company, 'JPY');

        $list = $this->ok($client, 'GET', self::URL);

        self::assertSame(['JPY', 0, []], [$list['currency'], $list['digits'], $list['accounts']]);
    }

    public function testCreateAndUpdate(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $article = $this->article($company, 'Деньги');
        $other = $this->article($company, 'Касса');

        $id = $this->ok($client, 'POST', self::URL, $this->form($article, ' Основной ', ' MAIN '))['id'];
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['Основной', 'MAIN', $article, false], $this->stored($id));

        $this->ok($client, 'PUT', self::URL.'/'.$id, $this->form($other, 'Касса', 'CASH', true));
        self::assertSame(['Касса', 'CASH', $other, true], $this->stored($id));
        self::assertSame(['create', 'update'], $this->em()->getConnection()->fetchFirstColumn('SELECT action FROM balance_audit_events WHERE object_id = ? ORDER BY created_at, id', [$id]));
    }

    public function testFormErrorsAreBoundToFields(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $article = $this->article($company, 'Деньги');
        $this->account($company, $article, 'MAIN', 'Основной');

        $error = $this->fails($client, 422, 'balance_validation_failed', 'POST', self::URL, $this->form('', ' ', ''));
        self::assertEquals(['articleId' => 'Выберите статью.', 'name' => 'Укажите название.', 'code' => 'Укажите код.'], $error['fields']);

        $error = $this->fails($client, 422, 'balance_validation_failed', 'POST', self::URL, $this->form($article, str_repeat('я', 256), str_repeat('A', 65)));
        self::assertSame(['name', 'code'], array_keys($error['fields']));

        $error = $this->fails($client, 422, 'balance_validation_failed', 'POST', self::URL, $this->form($article, 'Новый', ' MAIN'));
        self::assertSame(['code' => 'Код уже занят счётом «Основной».'], $error['fields']);
        self::assertSame(1, $this->total($company));
    }

    public function testOwnCodeIsNotBusyAndForeignCompanyCodeIsFree(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $foreign = $this->newCompany();
        $this->account($foreign, $this->article($foreign, 'Чужая'), 'MAIN', 'Чужой');
        $article = $this->article($company, 'Деньги');

        $id = $this->ok($client, 'POST', self::URL, $this->form($article, 'Основной', 'MAIN'))['id'];
        $this->ok($client, 'PUT', self::URL.'/'.$id, $this->form($article, 'Новое имя', 'MAIN'));
        self::assertSame('Новое имя', $this->stored($id)[0]);
    }

    public function testArticleMustBeActiveAndOwn(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $archived = $this->article($company, 'Архивная');
        $this->em()->getConnection()->executeStatement('UPDATE balance_articles SET is_archived = true WHERE id = ?', [$archived]);
        $this->em()->clear();
        $foreign = $this->newCompany();

        $this->fails($client, 422, 'balance_validation_failed', 'POST', self::URL, $this->form($archived, 'Счёт', 'A'));
        $this->fails($client, 404, 'balance_not_found', 'POST', self::URL, $this->form($this->article($foreign, 'Чужая'), 'Счёт', 'A'));
        self::assertSame(0, $this->total($company));
    }

    public function testPostedAccountKeepsArticleAndNegativeRule(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $article = $this->article($company, 'Деньги');
        $id = $this->account($company, $article, 'MAIN', 'Основной');
        $this->operation($company, $id, 'posted');

        foreach ([$this->form($this->article($company, 'Касса'), 'Основной', 'MAIN'), $this->form($article, 'Основной', 'MAIN', true)] as $body) {
            $error = $this->fails($client, 422, 'balance_validation_failed', 'PUT', self::URL.'/'.$id, $body);
            self::assertStringContainsString('Нельзя менять статью', $error['message']);
        }
        $this->ok($client, 'PUT', self::URL.'/'.$id, $this->form($article, 'Переименован', 'NEW'));
        self::assertSame(['Переименован', 'NEW', $article, false], $this->stored($id));
    }

    public function testArchiveAndRestore(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $article = $this->article($company, 'Деньги');
        $id = $this->account($company, $article, 'MAIN', 'Основной');
        $url = self::URL.'/'.$id;

        $this->ok($client, 'POST', $url.'/archive');
        self::assertResponseStatusCodeSame(204);
        self::assertTrue($this->ok($client, 'GET', self::URL)['accounts'][0]['archived']);
        $this->fails($client, 422, 'balance_validation_failed', 'PUT', $url, $this->form($article, 'Имя', 'MAIN'));

        $this->em()->getConnection()->executeStatement('UPDATE balance_articles SET is_archived = true WHERE id = ?', [$article]);
        $error = $this->fails($client, 422, 'balance_validation_failed', 'POST', $url.'/restore');
        self::assertSame('Сначала восстановите статью счета.', $error['message']);
        $this->em()->getConnection()->executeStatement('UPDATE balance_articles SET is_archived = false WHERE id = ?', [$article]);
        $this->em()->clear();

        $this->ok($client, 'POST', $url.'/restore');
        self::assertFalse($this->ok($client, 'GET', self::URL)['accounts'][0]['archived']);
    }

    public function testDeleteOnlyNeverReferencedAccount(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $article = $this->article($company, 'Деньги');
        $clean = $this->account($company, $article, 'A', 'Чистый');
        $drafted = $this->account($company, $article, 'B', 'В черновике');
        $referenced = $this->account($company, $article, 'C', 'Был в черновике');
        $this->operation($company, $drafted, 'draft');
        $this->reference($company, $referenced);

        $this->ok($client, 'DELETE', self::URL.'/'.$clean);
        self::assertResponseStatusCodeSame(204);
        foreach ([$drafted, $referenced] as $id) {
            $error = $this->fails($client, 422, 'balance_validation_failed', 'DELETE', self::URL.'/'.$id);
            self::assertSame('Счет используется в документах. Используйте архив.', $error['message']);
        }
        self::assertSame(2, $this->total($company));
    }

    public function testRebuildNeedsReason(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $this->book($company);
        [$asset] = $this->pair($company);
        $this->state($company, $asset, '500');

        $error = $this->fails($client, 422, 'balance_validation_failed', 'POST', self::URL.'/rebuild', ['reason' => ' ']);
        self::assertSame(['reason' => 'Укажите основание.'], $error['fields']);
        self::assertSame(['accounts' => 2], $this->ok($client, 'POST', self::URL.'/rebuild', ['reason' => 'Сверка']));
        self::assertSame('0', array_column($this->ok($client, 'GET', self::URL)['accounts'], 'balance', 'id')[$asset]);
    }

    public function testForeignAccountIsNotFound(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $article = $this->article($company, 'Своя');
        $foreign = $this->newCompany();
        $url = self::URL.'/'.$this->account($foreign, $this->article($foreign, 'Чужая'), 'MAIN', 'Чужой');

        $this->fails($client, 404, 'balance_not_found', 'PUT', $url, $this->form($article, 'Имя', 'X'));
        foreach (['/archive', '/restore'] as $action) {
            $this->fails($client, 404, 'balance_not_found', 'POST', $url.$action);
        }
        $this->fails($client, 404, 'balance_not_found', 'DELETE', $url);
        self::assertSame(1, $this->total($foreign));
    }

    #[DataProvider('mutations')]
    public function testMutationsNeedManageRightAndCsrf(string $method, string $path, bool $form): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $article = $this->article($company, 'Деньги');
        $id = $this->account($company, $article, 'MAIN', 'Основной');
        $url = self::URL.str_replace('{id}', $id, $path);
        $body = $form ? $this->form($article, 'Имя', 'NEW') : ['reason' => 'Сверка'];

        $client->jsonRequest($method, $url, $body);
        self::assertResponseStatusCodeSame(403);
        $client->jsonRequest($method, $url, $body, ['HTTP_X_CSRF_TOKEN' => 'wrong']);
        self::assertResponseStatusCodeSame(403);

        // Полные права подготовки и проведения не дают менять справочник.
        $this->loginGranted($client, $company, prepare: true, post: true);
        $this->fails($client, 403, 'access_denied', $method, $url, $body);
        self::assertSame(['manage' => false, 'prepare' => true], $this->ok($client, 'GET', self::URL)['permissions']);
        self::assertSame(['Основной', 'MAIN', $article, false], $this->stored($id));
        self::assertSame(1, $this->total($company));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function mutations(): iterable
    {
        yield 'создание' => ['POST', '', true];
        yield 'правка' => ['PUT', '/{id}', true];
        yield 'архив' => ['POST', '/{id}/archive', false];
        yield 'возврат' => ['POST', '/{id}/restore', false];
        yield 'удаление' => ['DELETE', '/{id}', false];
        yield 'восстановление остатков' => ['POST', '/rebuild', false];
    }

    public function testListNeedsFinanceRead(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $this->loginMember($client, $company, AccessLevel::READ);
        self::assertSame(['manage' => false, 'prepare' => false], $this->ok($client, 'GET', self::URL)['permissions']);

        $this->loginMember($client, $company, AccessLevel::NONE);
        $this->fails($client, 403, 'access_denied', 'GET', self::URL);
    }

    /** @return array<string, mixed> */
    private function form(string $article, string $name, string $code, bool $allowNegative = false): array
    {
        return ['articleId' => $article, 'name' => $name, 'code' => $code, 'allowNegative' => $allowNegative];
    }

    /** @return array{string, string, string, bool} */
    private function stored(string $id): array
    {
        /** @var array{string, string, string, bool} $row */
        $row = $this->em()->getConnection()->fetchNumeric('SELECT name, code, article_id, allow_negative FROM balance_accounts WHERE id = ?', [$id]);

        return $row;
    }

    private function total(Company $company): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM balance_accounts WHERE company_id = ?', [$company->getId()]);
    }

    private function operation(Company $company, string $account, string $status, string $number = '1'): void
    {
        $companyId = (string) $company->getId();
        $operation = BalanceOperationBuilder::aBalanceOperation()->withCompanyId($companyId)->withAuthorId((string) $company->getUser()?->getId())->withNumber($number)->build();
        $this->em()->persist($operation);
        $this->em()->flush();
        $this->em()->persist(BalanceOperationLineBuilder::aBalanceOperationLine()->withCompanyId($companyId)->withOperationId($operation->getId())->withAccountId($account)->build());
        $this->em()->flush();
        $this->em()->getConnection()->executeStatement('UPDATE balance_operations SET request_key = ? WHERE id = ?', ['key-'.$number, $operation->getId()]);
        if ('posted' === $status) {
            $this->em()->getConnection()->executeStatement("UPDATE balance_operations SET status = 'posted', posted_by = author_id, posted_at = created_at, posting_sequence = ? WHERE id = ?", [$number, $operation->getId()]);
        }
    }

    private function reference(Company $company, string $account): void
    {
        $this->em()->getConnection()->executeStatement(
            "INSERT INTO balance_audit_events (id,company_id,object_type,object_id,action,changes,created_at) VALUES (?,?,'account',?,'document_referenced','{}',CURRENT_TIMESTAMP)",
            [Uuid::uuid7()->toString(), $company->getId(), $account],
        );
    }

    private function state(Company $company, string $account, string $balance): void
    {
        $this->em()->getConnection()->executeStatement(
            'INSERT INTO balance_account_states (id,company_id,account_id,balance,journal_version,updated_at) VALUES (?,?,?,?,0,CURRENT_TIMESTAMP)',
            [Uuid::uuid7()->toString(), $company->getId(), $account, $balance],
        );
    }
}
