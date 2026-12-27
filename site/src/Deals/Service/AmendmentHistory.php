<?php

declare(strict_types=1);

namespace App\Deals\Service;

use App\Deals\Exception\InvalidDealState;
use App\Deals\Exception\ValidationFailed;
use Doctrine\DBAL\Connection;

final readonly class AmendmentHistory
{
    public function __construct(private Connection $db)
    {
    }

    /**
     * Проверка и запись выполняются под одной блокировкой сделки в DealManager.
     *
     * @param array<string,mixed> $request
     */
    public function isReplay(string $companyId, string $dealId, array $request, int $version): bool
    {
        $prior = $this->db->fetchAssociative(<<<'SQL'
            SELECT request=CAST(? AS jsonb) AS matches FROM deal_amendments
            WHERE company_id=? AND deal_id=? AND id=?
            SQL, [json_encode($request, \JSON_THROW_ON_ERROR), $companyId, $dealId, $request['requestId']]);
        if ($prior) {
            if (!$prior['matches']) {
                throw new ValidationFailed('Этот ключ уже использован для другого содержания соглашения.');
            }

            return true;
        }
        if ($request['version'] !== $version) {
            throw new InvalidDealState('Условия договора изменились. Обновите карточку сделки.');
        }
        if ($this->db->fetchOne('SELECT 1 FROM deal_amendments WHERE company_id=? AND deal_id=? AND signed_at>?', [$companyId, $dealId, $request['signedAt']])) {
            throw new ValidationFailed('Дата подписания раньше предыдущего соглашения.');
        }

        return false;
    }

    /**
     * @param array<string,mixed> $request
     * @param array<string,mixed> $before
     * @param array<string,mixed> $after
     */
    public function append(string $companyId, string $dealId, string $actor, array $request, array $before, array $after): void
    {
        $this->db->insert('deal_amendments', [
            'id' => $request['requestId'], 'company_id' => $companyId, 'deal_id' => $dealId, 'actor_id' => $actor,
            'version' => $request['version'] + 1, 'number' => trim($request['number']), 'signed_at' => $request['signedAt'],
            'request' => json_encode($request, \JSON_THROW_ON_ERROR),
            'before_state' => json_encode($before, \JSON_THROW_ON_ERROR),
            'after_state' => json_encode($after, \JSON_THROW_ON_ERROR),
        ]);
    }

    /** @return list<array<string,mixed>> */
    public function forDeal(string $companyId, string $dealId): array
    {
        $entries = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT id,actor_id,version,number,signed_at,created_at,request->>'reason' AS reason,
                   before_state AS previous,after_state AS current
            FROM deal_amendments WHERE company_id=? AND deal_id=? ORDER BY version DESC
            SQL, [$companyId, $dealId]);
        foreach ($entries as &$entry) {
            foreach (['previous', 'current'] as $key) {
                $entry[$key] = json_decode($entry[$key], true, 512, \JSON_THROW_ON_ERROR);
            }
        }

        return $entries;
    }
}
