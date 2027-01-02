<?php

declare(strict_types=1);

namespace App\Balance\Infrastructure\Query;

use App\Company\Facade\CompanyFacade;
use Symfony\Component\Intl\Currencies;

/** Данные экрана «Документ баланса»: книга, счета с остатками и сам документ. */
final readonly class DocumentPageQuery
{
    public function __construct(private LedgerQuery $ledger, private CompanyFacade $companies)
    {
    }

    /**
     * @param array<string, mixed> $book
     * @param array<string, bool> $permissions
     * @param array<string, mixed>|null $document
     *
     * @return array<string, mixed>
     */
    public function props(string $companyId, array $book, array $permissions, ?array $document): array
    {
        $currency = (string) $book['currency'];
        $paths = array_column($this->ledger->categories($companyId), 'articlePath', 'id');

        return [
            'today' => (new \DateTimeImmutable('today', new \DateTimeZone('Europe/Moscow')))->format('Y-m-d'),
            'book' => ['currency' => $currency, 'digits' => Currencies::getFractionDigits($currency), 'startDate' => (string) $book['start_date'], 'initialized' => (bool) $book['initialized']],
            'closedMonths' => $this->closedMonths($companyId),
            'permissions' => ['manage' => $permissions['manage'], 'prepare' => $permissions['prepare'], 'post' => $permissions['post']],
            'accounts' => array_map(static fn (array $account): array => [
                'id' => (string) $account['id'],
                'name' => (string) $account['name'],
                'code' => (string) $account['code'],
                'article' => (string) $account['article_name'],
                'articlePath' => $paths[$account['article_id']] ?? [],
                'side' => (string) $account['type'],
                'balance' => (string) $account['balance'],
                'allowNegative' => (bool) $account['allow_negative'],
                'archived' => (bool) $account['is_archived'],
            ], $this->ledger->accounts($companyId)),
            'document' => null === $document ? null : $this->document($companyId, $document, $permissions),
        ];
    }

    /** @return list<string> закрытые месяцы, `ГГГГ-ММ` */
    private function closedMonths(string $companyId): array
    {
        $closed = array_filter($this->ledger->periods($companyId), static fn (array $period): bool => (bool) $period['is_closed']);

        return array_values(array_map(static fn (array $period): string => substr((string) $period['month'], 0, 7), $closed));
    }

    /**
     * @param array<string, mixed> $document
     * @param array<string, bool> $permissions
     *
     * @return array<string, mixed>
     */
    private function document(string $companyId, array $document, array $permissions): array
    {
        $key = (string) $document['request_key'];
        $fromCash = str_starts_with($key, 'cash:');
        $fromAccrual = str_starts_with($key, 'accrual:');
        $target = $document['target_preparation'];
        /** @var list<array<string, mixed>> $lines */
        $lines = $document['lines'];

        return [
            'id' => (string) $document['id'],
            'number' => (string) $document['number'],
            'version' => (int) $document['version'],
            'status' => (string) $document['status'],
            'kind' => (string) $document['kind'],
            'date' => (string) $document['operation_date'],
            'reason' => (string) $document['reason'],
            // Ключ нужен только форме черновика; у документа ДДС в нём операция, которую видит лишь владелец.
            'requestKey' => 'draft' === $document['status'] && $permissions['prepare'] && !$fromCash && !$fromAccrual ? $key : null,
            'lines' => array_map(static fn (array $line): array => ['accountId' => (string) $line['account_id'], 'direction' => (string) $line['direction'], 'amount' => (string) $line['amount']], $lines),
            // Время в базе уже московское — без перевода пояса.
            'postedAt' => null === $document['posted_at'] ? null : (new \DateTimeImmutable((string) $document['posted_at']))->format('d.m.Y, H:i'),
            'postedBy' => null === $document['posted_by'] ? null : $this->memberName($companyId, (string) $document['posted_by']),
            'original' => $this->link($companyId, $document['original_operation_id']),
            'reversal' => $this->link($companyId, $document['reversal_id']),
            'fromCash' => $fromCash,
            'cashSource' => $fromCash && $permissions['manage'] ? explode(':', $key)[1] : null,
            'fromAccrual' => $fromAccrual,
            'accrualSource' => $fromAccrual && $permissions['manage'] ? explode(':', $key)[1] : null,
            'target' => \is_array($target) ? ['accountId' => (string) $target['accountId'], 'balance' => (string) $target['target']] : null,
        ];
    }

    /** @return array{id: string, number: string}|null */
    private function link(string $companyId, mixed $id): ?array
    {
        return \is_string($id) ? ['id' => $id, 'number' => (string) $this->ledger->document($companyId, $id)['number']] : null;
    }

    private function memberName(string $companyId, string $userId): string
    {
        foreach ($this->companies->listMembers($companyId) as $member) {
            if ($member['id'] === $userId) {
                return $member['label'];
            }
        }

        return 'Бывший участник';
    }
}
