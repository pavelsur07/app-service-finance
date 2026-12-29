<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transaction;

use App\Cash\Api\Request\CashTransactionRefundLinkRequest;
use App\Cash\Application\Transaction\LinkCashRefundAction;
use App\Cash\Exception\CashTransactionNotFoundException;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Связывает операцию-возврат с исходной оплатой. Документы ОПиУ не меняются. Повтор — без изменений.
 */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/transactions/{id}/refunds', name: 'api_cash_transaction_refund_link', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
final class CashTransactionRefundLinkApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransactionRepository $transactions,
        private readonly LinkCashRefundAction $link,
    ) {
    }

    #[OA\Post(summary: 'Связать возврат с оплатой', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashTransactionRefundLinkRequest::class)))]
    #[OA\Response(response: 204, description: 'Сохранено')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 404, description: 'Нет такой операции у компании')]
    #[OA\Response(response: 422, description: 'domain_rule_violated — реквизиты изменились, оплата не подходит, период закрыт')]
    public function __invoke(string $id, #[MapRequestPayload(validationFailedStatusCode: 422)] CashTransactionRefundLinkRequest $request): Response
    {
        $companyId = (string) $this->companyService->getActiveCompany()->getId();
        $this->transactions->findOneByIdAndCompanyId($id, $companyId) ?? throw new CashTransactionNotFoundException();
        if (!($this->link)($companyId, $request->originalId, $id, true, $request->version)) {
            throw new \DomainException('Проверьте реквизиты операций, остаток и закрытие периода. Связь не изменена.');
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
