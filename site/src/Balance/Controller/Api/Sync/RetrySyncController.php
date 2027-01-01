<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Sync;

use App\Balance\Application\BalanceSync;
use App\Balance\Application\CashPostingSettings;
use App\Balance\Exception\BalanceLedgerException;
use App\Balance\Security\BalanceAccess;
use App\Company\Security\ModuleAccess;
use App\MoySklad\Facade\MoySkladFacade;
use App\Shared\Service\ActiveCompanyService;
use Doctrine\DBAL\Connection;
use OpenApi\Attributes as OA;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/api/balance/sync/retry', name: 'api_balance_sync_retry', methods: ['POST'])]
final readonly class RetrySyncController
{
    public function __construct(private ActiveCompanyService $activeCompany, private BalanceAccess $access, private BalanceSync $sync, private Security $security, private MoySkladFacade $stores, private Connection $db)
    {
    }

    #[OA\Post(summary: 'Повторить задание синхронизации', tags: ['Balance'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(properties: [new OA\Property(property: 'kind', type: 'string', enum: ['cash', 'store', 'all']), new OA\Property(property: 'id', type: 'string')]))]
    #[OA\Response(response: 200, description: 'Повторить задание синхронизации')]
    public function __invoke(Request $request): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $actor = $this->access->actor($companyId, 'manage');

        $body = $request->getPayload();
        $today = CashPostingSettings::today();
        if (!$this->security->isGranted(ModuleAccess::FINANCE_WRITE) || $request->query->getString('date', $today) !== $today || $body->getString('date', $today) !== $today) {
            throw new \Symfony\Component\Security\Core\Exception\AccessDeniedException();
        }
        $kind = $body->getString('kind');
        $id = $body->getString('id');
        if ('store' === $kind && (!$this->security->isGranted(ModuleAccess::MARKETPLACE_READ) || !$this->security->isGranted(ModuleAccess::MARKETPLACE_WRITE))) {
            throw new \Symfony\Component\Security\Core\Exception\AccessDeniedException();
        }
        if ('all' === $kind) {
            $count = $this->sync->retry($companyId, $actor, null);
        } elseif ('cash' === $kind && Uuid::isValid($id) && $this->db->fetchOne('SELECT 1 FROM balance_cash_sources WHERE company_id=? AND source_id=?', [$companyId, $id])) {
            $count = $this->sync->retry($companyId, $actor, $id);
        } elseif ('store' === $kind && Uuid::isValid($id)) {
            $stores = array_column($this->stores->balanceSync($companyId, $today), null, 'snapshot');
            $store = $stores[$id] ?? throw new BalanceLedgerException('Склад не найден.', 404);
            $count = $store->retryable ? (int) $this->stores->retryBalance($companyId, $id) : 0;
        } else {
            throw new BalanceLedgerException('Задание не найдено.', 404);
        }

        return new JsonResponse(compact('count'));
    }
}
