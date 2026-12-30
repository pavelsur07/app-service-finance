<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transfer;

use App\Cash\Exception\CashTransferNotFoundException;
use App\Cash\Facade\CashFacade;
use App\Cash\Repository\Transfer\CashTransferRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Восстановление перевода вместе с обеими операциями. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/transfers/{id}/restore', name: 'api_cash_transfer_restore', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
final class CashTransferRestoreApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransferRepository $transfers,
        private readonly CashFacade $cash,
        private readonly AuditContextProvider $audit,
    ) {
    }

    #[OA\Post(summary: 'Восстановить перевод', tags: ['Cash'])]
    #[OA\Response(response: 204, description: 'Готово')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 404, description: 'Нет такого перевода у компании')]
    #[OA\Response(response: 422, description: 'domain_rule_violated — не удалён, закрытый период')]
    public function __invoke(string $id): Response
    {
        $companyId = (string) $this->companyService->getActiveCompany()->getId();
        if (null === $this->transfers->findOneByIdAndCompanyId($id, $companyId)) {
            throw new CashTransferNotFoundException();
        }
        $this->cash->restoreTransfer($companyId, $id, $this->audit->getActorUserId());

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
