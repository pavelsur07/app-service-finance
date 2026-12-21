<?php

declare(strict_types=1);

namespace App\OneC\Controller;

use App\Company\Security\ModuleAccess;
use App\Finance\Facade\CustomerInvoiceFacade;
use App\OneC\Exception\ConnectionNotFoundException;
use App\OneC\Infrastructure\Repository\OneCConnectionRepository;
use App\Shared\Service\ActiveCompanyService;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(ModuleAccess::FINANCE_READ)]
final class ConnectionDataController extends AbstractController
{
    private const STATUSES = ['not_paid' => 'Не оплачен', 'partially_paid' => 'Оплачен частично', 'paid' => 'Оплачен'];

    #[Route('/onec/connections/{id}/data', name: 'onec_data', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function __invoke(string $id, Request $request, ActiveCompanyService $activeCompany, OneCConnectionRepository $connections, CustomerInvoiceFacade $invoices, ClockInterface $clock): Response
    {
        $company = (string) $activeCompany->getActiveCompany()->getId();
        try {
            $connection = $connections->getForCompany($id, $company);
        } catch (ConnectionNotFoundException) {
            throw $this->createNotFoundException();
        }
        $query = $request->query;
        $statements = 'statements' === $query->getString('tab');
        $status = $query->getString('status');
        $status = isset(self::STATUSES[$status]) ? $status : '';
        $page = max(1, min(1000000, $query->getInt('page', 1)));
        $cancelled = $query->getBoolean('cancelled');
        $detail = $registry = null;
        $banks = [];
        if ($statements) {
            foreach ($connections->bankAccounts($connection) as $bank) {
                $banks[$bank->guid] = $bank;
            }
        } elseif ($query->has('invoice')) {
            $org = $query->getString('organization');
            $invoice = $query->getString('invoice');
            if (!Uuid::isValid($org) || !Uuid::isValid($invoice)) {
                throw $this->createNotFoundException();
            }
            $detail = $invoices->detail($company, 'onec', $id, $org, $invoice) ?? throw $this->createNotFoundException();
        } else {
            $registry = $invoices->page($company, 'onec', $id, $clock->now()->format('Y-m-d'), $status, $cancelled, $page);
        }
        $packages = array_filter($connections->packages($connection), static fn ($p) => $p->kind === ($statements ? 'bank_statements' : 'invoices'));

        return $this->render('onec/data.html.twig', [
            'connection' => $connection, 'statements' => $statements, 'banks' => $banks,
            'packages' => array_values($packages), 'detail' => $detail, 'registry' => $registry,
            'statuses' => self::STATUSES, 'filters' => compact('id', 'status', 'page', 'cancelled'),
        ], new Response(headers: ['Cache-Control' => 'private, no-store']));
    }
}
