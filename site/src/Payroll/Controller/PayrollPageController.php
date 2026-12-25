<?php

declare(strict_types=1);

namespace App\Payroll\Controller;

use App\Company\Facade\CompanyFacade;
use App\Company\Security\ModuleAccess;
use App\Finance\Facade\FinanceFacade;
use App\Payroll\Application\PayrollAction;
use App\Payroll\Application\PayrollQuery;
use App\Shared\Service\ActiveCompanyService;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[IsGranted(ModuleAccess::ADMIN_WRITE)]
#[Route('/payroll', name: 'payroll_index', methods: ['GET'])]
final class PayrollPageController extends AbstractController
{
    public function __invoke(Request $request, ActiveCompanyService $active, PayrollQuery $query, CompanyFacade $companies, FinanceFacade $finance, CsrfTokenManagerInterface $tokens): Response
    {
        $companyId = (string) $active->getActiveCompany()->getId();
        $month = $request->query->getString('month', date('Y-m'));
        if (!preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $month)) {
            throw $this->createNotFoundException();
        }
        $revision = $request->query->has('revision') ? $request->query->getInt('revision') : null;
        $sheet = $query->sheet($companyId, $month, $revision);
        if (null !== $revision && !$sheet['version']) {
            throw $this->createNotFoundException();
        }
        $employees = 'employees' === $request->query->get('tab');
        $previous = null === $revision && !$employees && null === $sheet['document'] ? $finance->salaryCashDocuments($companyId) : [];
        $response = $this->render('@Payroll/index.html.twig', ['props' => [
            'month' => $month, 'staffTab' => $employees, 'sheet' => $sheet, 'historical' => null !== $revision,
            'history' => $query->history($companyId, $month), 'employees' => array_values($query->employees($companyId)),
            'choices' => $query->choices($companyId), 'defaultProject' => $companies->findDefaultProjectDirection($companyId)?->getId(),
            'newId' => Uuid::uuid7()->toString(), 'csrf' => $tokens->getToken('payroll_'.$companyId)->getValue(),
            'previous' => $previous, 'reviewKey' => PayrollAction::reviewKey($previous),
            'cashUrl' => $this->generateUrl('cashflow_category_index'),
        ]]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
