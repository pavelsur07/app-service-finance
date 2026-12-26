<?php

declare(strict_types=1);

namespace App\OneC\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\Finance\Facade\CustomerInvoiceFacade;
use App\OneC\Api\Response\OneCInvoiceCardResponse;
use App\OneC\Infrastructure\Repository\OneCConnectionRepository;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Счёт 1С с позициями. Ошибки — OneCCabinetExceptionListener. */
#[OA\Tag(name: 'OneC')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/onec/connections/{id}/invoices/{organization}/{invoice}', name: 'api_onec_invoice_card', requirements: ['id' => Requirement::UUID, 'organization' => self::GUID, 'invoice' => self::GUID], methods: ['GET'])]
final class InvoiceCardController extends AbstractController
{
    // GUID 1С не обязан соответствовать версиям RFC 9562, которые требует Requirement::UUID.
    private const GUID = '[0-9a-fA-F]{8}(?:-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}';

    #[OA\Get(summary: 'Счёт покупателю из 1С с позициями', tags: ['OneC'])]
    #[OA\Response(response: 200, description: 'Счёт', content: new OA\JsonContent(ref: new Model(type: OneCInvoiceCardResponse::class)))]
    #[OA\Response(response: 401, description: 'Нет входа')]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы» или 1С отключён')]
    #[OA\Response(response: 404, description: 'Нет такого подключения или счёта у компании')]
    public function __invoke(string $id, string $organization, string $invoice, ActiveCompanyService $activeCompany, OneCConnectionRepository $connections, CustomerInvoiceFacade $invoices): JsonResponse
    {
        $company = (string) $activeCompany->getActiveCompany()->getId();
        $connection = $connections->getForCompany($id, $company);
        $detail = $invoices->detail($company, 'onec', $connection->id, $organization, $invoice) ?? throw $this->createNotFoundException();

        return $this->json((new OneCInvoiceCardResponse($detail))->toArray(), headers: ['Cache-Control' => 'private, no-store']);
    }
}
