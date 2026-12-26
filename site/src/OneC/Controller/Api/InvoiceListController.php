<?php

declare(strict_types=1);

namespace App\OneC\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\Finance\Facade\CustomerInvoiceFacade;
use App\OneC\Api\Request\InvoiceListRequest;
use App\OneC\Api\Response\OneCInvoiceListResponse;
use App\OneC\Infrastructure\Repository\OneCConnectionRepository;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Реестр счетов подключения для острова «Документы 1С». Ошибки — OneCCabinetExceptionListener. */
#[OA\Tag(name: 'OneC')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/onec/connections/{id}/invoices', name: 'api_onec_invoice_list', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
final class InvoiceListController extends AbstractController
{
    #[OA\Get(summary: 'Счета покупателям из подключения 1С', tags: ['OneC'])]
    #[OA\Response(response: 200, description: 'Страница счетов и итоги', content: new OA\JsonContent(ref: new Model(type: OneCInvoiceListResponse::class)))]
    #[OA\Response(response: 401, description: 'Нет входа')]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы» или 1С отключён')]
    #[OA\Response(response: 404, description: 'Нет такого подключения у компании')]
    #[OA\Response(response: 422, description: 'Неверные фильтры: {error: {code: validation_failed, message, fields}}')]
    public function __invoke(
        string $id,
        ActiveCompanyService $activeCompany,
        OneCConnectionRepository $connections,
        CustomerInvoiceFacade $invoices,
        ClockInterface $clock,
        #[MapQueryString(validationFailedStatusCode: 422)] InvoiceListRequest $request = new InvoiceListRequest(),
    ): JsonResponse {
        $company = (string) $activeCompany->getActiveCompany()->getId();
        $connection = $connections->getForCompany($id, $company);
        $registry = $invoices->page($company, 'onec', $connection->id, $clock->now()->format('Y-m-d'), $request->status, '1' === $request->cancelled, $request->page);

        return $this->json((new OneCInvoiceListResponse($registry, $request->page))->toArray(), headers: ['Cache-Control' => 'private, no-store']);
    }
}
