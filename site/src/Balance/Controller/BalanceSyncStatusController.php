<?php

declare(strict_types=1);

namespace App\Balance\Controller;

use App\Balance\Facade\BalanceFacade;
use App\Balance\Security\BalanceAccess;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
final class BalanceSyncStatusController extends AbstractController
{
    public function __construct(private readonly ActiveCompanyService $active, private readonly BalanceAccess $access, private readonly BalanceFacade $balance)
    {
    }

    #[Route('/balance/sync/status', name: 'balance_sync_status', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $companyId = $this->active->getActiveCompany()->getId() ?? throw $this->createAccessDeniedException();
        $actor = $this->access->actor($companyId);
        $raw = $request->query->getString('ids');
        $ids = '' === $raw ? [] : array_values(array_unique(explode(',', $raw)));
        if (count($ids) > 200 || array_filter($ids, static fn (string $id): bool => !Uuid::isValid($id))) {
            return $this->json(['error' => 'Передайте не более 200 идентификаторов операций.'], 400);
        }
        $items = [];
        foreach ($this->balance->cashStatuses($companyId, $ids, $actor) as $id => $item) {
            $url = match ($item->action) {
                'document' => $this->generateUrl('balance_document', ['id' => $item->document]),
                'periods' => $this->generateUrl('balance_periods'),
                'statement' => $this->generateUrl('balance_statement'),
                default => $this->generateUrl('balance_cash', in_array($item->status, ['off', 'excluded'], true) ? [] : ['source' => $id]),
            };
            $items[$id] = ['status' => $item->status, 'label' => $item->label, 'detail' => $item->detail, 'url' => $url];
        }

        return $this->json(['items' => $items], headers: ['Cache-Control' => 'private, no-store']);
    }
}
