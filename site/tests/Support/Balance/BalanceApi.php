<?php

declare(strict_types=1);

namespace App\Tests\Support\Balance;

use App\Balance\Enum\BalanceCategoryType;
use App\Company\Entity\Company;
use App\Company\Security\AccessLevel;
use App\Tests\Builders\Balance\BalanceAccountBuilder;
use App\Tests\Builders\Balance\BalanceCategoryBuilder;
use App\Tests\Support\Finance\FinanceApi;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/** Запросы к `/api/balance/*` с токеном `balance_api`, книга и счета; подключать к WebTestCaseBase. */
trait BalanceApi
{
    use FinanceApi;

    protected function apiTokenId(): string
    {
        return 'balance_api';
    }

    private function book(Company $company, string $currency = 'RUB', string $start = '2026-08-01'): void
    {
        $this->em()->getConnection()->executeStatement(
            'INSERT INTO balance_books (id,company_id,currency,start_date,initialized,version,next_document_number,next_posting_sequence,created_at,updated_at) VALUES (?,?,?,?,false,0,1,1,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)',
            [Uuid::uuid7()->toString(), $company->getId(), $currency, $start],
        );
    }

    private function article(Company $company, string $name, BalanceCategoryType $type = BalanceCategoryType::ASSET): string
    {
        $article = BalanceCategoryBuilder::aBalanceCategory()->withIndex(random_int(1000, 999999))->withCompanyId((string) $company->getId())->withName($name)->withType($type)->build();
        $article->setKind('article');
        $this->em()->persist($article);
        $this->em()->flush();

        return (string) $article->getId();
    }

    private function account(Company $company, string $articleId, string $code, string $name, bool $allowNegative = false): string
    {
        $account = BalanceAccountBuilder::aBalanceAccount()->withCompanyId((string) $company->getId())->withArticleId($articleId)->withCode($code)->withName($name)->withAllowNegative($allowNegative)->build();
        $this->em()->persist($account);
        $this->em()->flush();

        return $account->getId();
    }

    /** @return array{string, string} счёт актива и счёт пассива */
    private function pair(Company $company): array
    {
        return [
            $this->account($company, $this->article($company, 'Деньги'), 'MAIN', 'Основной счет'),
            $this->account($company, $this->article($company, 'Капитал', BalanceCategoryType::PASSIVE), 'EQUITY', 'Внесенный капитал'),
        ];
    }

    /** Сотрудник с записью в финансы и отдельными правами учёта. */
    private function loginGranted(KernelBrowser $client, Company $company, bool $prepare, bool $post): void
    {
        $this->loginMember($client, $company, AccessLevel::WRITE);
        $connection = $this->em()->getConnection();
        $member = $connection->fetchOne('SELECT user_id FROM company_members WHERE company_id = ? ORDER BY created_at DESC LIMIT 1', [$company->getId()]);
        $connection->executeStatement(
            'INSERT INTO balance_access_grants (id,company_id,user_id,can_prepare,can_post,can_manage_periods,can_reopen_periods) VALUES (?,?,?,?,?,false,false)',
            [Uuid::uuid7()->toString(), $company->getId(), $member, $prepare ? 1 : 0, $post ? 1 : 0],
        );
    }

    /** @param list<array{string, string, string}> $lines счёт, направление, сумма */
    private function postBalance(KernelBrowser $client, string $kind, string $date, array $lines, string $reason = 'Проверка'): string
    {
        $saved = $this->ok($client, 'POST', '/api/balance/documents', $this->balanceDocument($kind, $date, $lines, true, $reason));
        self::assertSame('posted', $saved['status'], (string) json_encode($saved, \JSON_UNESCAPED_UNICODE));

        return (string) $saved['id'];
    }

    /**
     * @param list<array{string, string, string}> $lines
     *
     * @return array<string, mixed>
     */
    private function balanceDocument(string $kind, string $date, array $lines, bool $post, string $reason = 'Проверка'): array
    {
        return [
            'requestKey' => Uuid::uuid7()->toString(), 'kind' => $kind, 'date' => $date, 'reason' => $reason, 'version' => null, 'post' => $post, 'confirmZero' => false,
            'lines' => array_map(static fn (array $line): array => ['accountId' => $line[0], 'direction' => $line[1], 'amount' => $line[2]], $lines),
        ];
    }

    /** Переносит статью под группу; группа создаётся в корне. */
    private function groupOf(Company $company, string $name, string ...$articleIds): string
    {
        $group = $this->article($company, $name);
        $db = $this->em()->getConnection();
        $db->executeStatement("UPDATE balance_articles SET kind='group' WHERE id=?", [$group]);
        foreach ($articleIds as $id) {
            $db->executeStatement('UPDATE balance_articles SET parent_id=?,level=level+1 WHERE id=?', [$group, $id]);
        }

        return $group;
    }

    private function articleOf(string $accountId): string
    {
        return (string) $this->em()->getConnection()->fetchOne('SELECT article_id FROM balance_accounts WHERE id=?', [$accountId]);
    }
}
