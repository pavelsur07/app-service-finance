<?php

declare(strict_types=1);

namespace App\Deals\Controller;

use App\Company\Security\ModuleAccess;
use App\Deals\Infrastructure\Http\DealsApiCsrfListener;
use App\Deals\Repository\ChargeTypeRepository;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/deals/charge-types')]
final class ChargeTypeController extends AbstractController
{
    public function __construct(private readonly ActiveCompanyService $companyService)
    {
    }

    /** Shell React-острова `charge-types` (assets/react/modules/deals): список остров берёт из /api/deals/charge-types. */
    #[Route('', name: 'deal_charge_type_index', methods: ['GET'])]
    public function index(CsrfTokenManagerInterface $tokens, \App\Deals\Service\DealPlanning $planning): Response
    {
        $company = $this->companyService->getActiveCompany();

        return $this->render('deals/charge_types/index.html.twig', ['props' => [
            'costSettings' => $this->isGranted(ModuleAccess::FINANCE_READ) || $this->isGranted(ModuleAccess::FINANCE_WRITE) ? $planning->categoryChoices((string) $company->getId(), includeTypeNames: true) : null,
            'canFinanceWrite' => $this->isGranted(ModuleAccess::FINANCE_WRITE),
            'canWrite' => $this->isGranted(ModuleAccess::DEALS_WRITE),
            'csrfToken' => $tokens->getToken(DealsApiCsrfListener::TOKEN_ID)->getValue(),
        ]]);
    }

    #[Route('/new', name: 'deal_charge_type_new', methods: ['GET'])]
    #[Route('/{id}/edit', name: 'deal_charge_type_edit', requirements: ['id' => \Symfony\Component\Routing\Requirement\Requirement::UUID], methods: ['GET'])]
    #[IsGranted(ModuleAccess::DEALS_WRITE)]
    public function form(ChargeTypeRepository $types, CsrfTokenManagerInterface $tokens, \App\Deals\Service\DealPlanning $planning, ?string $id = null): Response
    {
        $company = $this->companyService->getActiveCompany();
        $type = null;
        if (null !== $id) {
            $type = $types->findOneByIdForCompany($id, $company) ?? throw $this->createNotFoundException();
        }
        $write = $this->isGranted(ModuleAccess::FINANCE_WRITE);

        return $this->render('deals/charge_types/form.html.twig', ['props' => [
            'item' => $type ? \App\Deals\Api\Response\ChargeTypeRowResponse::fromChargeType($type)->toArray() : null,
            'costSettings' => $write || $this->isGranted(ModuleAccess::FINANCE_READ) ? $planning->categoryChoices((string) $company->getId()) : null,
            'canFinanceWrite' => $write,
            'csrfToken' => $tokens->getToken(DealsApiCsrfListener::TOKEN_ID)->getValue(),
        ]]);
    }
}
