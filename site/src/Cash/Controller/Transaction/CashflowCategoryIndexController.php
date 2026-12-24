<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Infrastructure\Http\CashApiCsrfListener;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/cashflow-categories')]
final class CashflowCategoryIndexController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CsrfTokenManagerInterface $csrf,
    ) {
    }

    #[Route('/', name: 'cashflow_category_index', methods: ['GET'])]
    public function __invoke(): Response
    {
        return $this->render('cashflow_category/index.html.twig', ['props' => [
            'companyId' => (string) $this->companyService->getActiveCompany()->getId(),
            'canWrite' => $this->isGranted(ModuleAccess::FINANCE_WRITE),
            'csrfToken' => $this->csrf->getToken(CashApiCsrfListener::TOKEN_ID)->getValue(),
        ]]);
    }
}
