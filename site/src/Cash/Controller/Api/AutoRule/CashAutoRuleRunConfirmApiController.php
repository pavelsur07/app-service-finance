<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\AutoRule;

use App\Cash\Api\Request\CashAutoRuleRunConfirmRequest;
use App\Cash\Application\AutoRule\EnqueueCashAutoRulesAction;
use App\Cash\Exception\CashAutoRuleRunDispatchException;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Подтверждение предпросмотра его автором; повтор досылает в очередь ожидающие операции того же запуска. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/auto-rule-runs/{id}/confirm', name: 'api_cash_auto_rule_run_confirm', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
final class CashAutoRuleRunConfirmApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly AuditContextProvider $audit,
        private readonly EnqueueCashAutoRulesAction $enqueue,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[OA\Post(summary: 'Подтвердить запуск автоправил', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashAutoRuleRunConfirmRequest::class)))]
    #[OA\Response(response: 204, description: 'Запуск подтверждён и отправлен в очередь')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 422, description: 'Предпросмотр недоступен, пуст или не подтверждена замена: {error: {code: domain_rule_violated, message}}')]
    #[OA\Response(response: 503, description: 'Очередь недоступна, состояние запуска не меняется: auto_rule_run_dispatch_failed')]
    public function __invoke(string $id, #[MapRequestPayload(validationFailedStatusCode: 422)] CashAutoRuleRunConfirmRequest $request): Response
    {
        $companyId = (string) $this->companyService->getActiveCompany()->getId();
        $actorId = $this->audit->getActorUserId() ?? throw $this->createAccessDeniedException();
        try {
            $this->enqueue->confirm($companyId, $actorId, $id, $request->confirmReplace);
        } catch (TransportException $exception) {
            $this->logger->warning('Cash auto rule run could not be sent', ['companyId' => $companyId, 'runId' => $id]);

            throw new CashAutoRuleRunDispatchException($exception);
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
