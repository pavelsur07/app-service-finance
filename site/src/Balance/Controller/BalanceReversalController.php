<?php

declare(strict_types=1);

namespace App\Balance\Controller;

use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Прежний адрес страницы сторно: открывает документ с окном «Оформить сторно?». */
#[IsGranted('ROLE_USER')]
final class BalanceReversalController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
        private readonly LedgerQuery $query,
    ) {
    }

    #[Route('/balance/documents/{id}/reverse', name: 'balance_document_reverse', methods: ['GET'])]
    public function __invoke(string $id): Response
    {
        $companyId = $this->activeCompany->getActiveCompany()->getId();
        if (null === $companyId) {
            throw $this->createAccessDeniedException();
        }
        $this->access->actor($companyId, 'post');
        $document = $this->query->document($companyId, $id);

        return $this->redirectToRoute('balance_document', ['id' => $document['id'], 'reverse' => 1]);
    }
}
