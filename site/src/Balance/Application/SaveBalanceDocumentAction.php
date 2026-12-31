<?php

declare(strict_types=1);

namespace App\Balance\Application;

use App\Balance\Api\Request\BalanceDocumentSaveRequest;
use App\Balance\Api\Response\BalanceDocumentSaved;
use App\Balance\Infrastructure\Query\LedgerQuery;
use Doctrine\DBAL\Connection;

/**
 * Сохраняет черновик, а при `post` — сохраняет и проводит. Правами и повтором владеет `BalanceLedgerService`.
 * Версия читается в той же транзакции, под его блокировкой книги: иначе форма получила бы версию чужой правки.
 */
final readonly class SaveBalanceDocumentAction
{
    public function __construct(private BalanceLedgerService $ledger, private LedgerQuery $query, private Connection $connection)
    {
    }

    /** @param string|null $id null — новый документ */
    public function __invoke(string $companyId, string $actorId, BalanceDocumentSaveRequest $request, ?string $id = null): BalanceDocumentSaved
    {
        // У нового документа версии нет: присланная не должна менять ключ повтора.
        $version = null === $id ? null : ($request->version ?? 0);

        return $this->connection->transactional(function () use ($companyId, $actorId, $request, $id, $version): BalanceDocumentSaved {
            $error = null;
            if ($request->post) {
                ['id' => $id, 'error' => $error] = $this->ledger->saveAndPost($companyId, $actorId, $request->requestKey, $request->kind, $request->date, $request->reason, $request->ledgerLines(), $id, $version, $request->confirmZero);
            } else {
                $id = $this->ledger->saveDraft($companyId, $actorId, $request->requestKey, $request->kind, $request->date, $request->reason, $request->ledgerLines(), $id, $version);
            }
            $document = $this->query->document($companyId, $id);

            return new BalanceDocumentSaved($id, (string) $document['number'], (int) $document['version'], (string) $document['status'], $error);
        });
    }
}
