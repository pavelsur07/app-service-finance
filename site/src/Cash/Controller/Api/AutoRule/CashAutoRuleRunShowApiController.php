<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\AutoRule;

use App\Cash\Api\Request\CashPageRequest;
use App\Cash\Api\Response\AutoRule\CashAutoRuleRunResponse;
use App\Cash\Infrastructure\Query\CashAutoRuleRunStore;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Предпросмотр виден только автору, подтверждённый запуск — всей компании; иначе 404. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/auto-rule-runs/{id}', name: 'api_cash_auto_rule_run_show', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
final class CashAutoRuleRunShowApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly AuditContextProvider $audit,
        private readonly CashAutoRuleRunStore $runs,
    ) {
    }

    #[OA\Get(summary: 'Предпросмотр или итог запуска автоправил', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Запуск и страница операций по 50 строк; номер за концом списка — последняя страница', content: new OA\JsonContent(ref: new Model(type: CashAutoRuleRunResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    #[OA\Response(response: 404, description: 'Нет запуска у компании или чужой неподтверждённый предпросмотр')]
    public function __invoke(string $id, #[MapQueryString(validationFailedStatusCode: 422)] CashPageRequest $request = new CashPageRequest()): JsonResponse
    {
        $companyId = (string) $this->companyService->getActiveCompany()->getId();
        $run = $this->runs->find($companyId, $id);
        $isAuthor = null !== $run && $run['actor_id'] === $this->audit->getActorUserId();
        if (null === $run || (null === $run['confirmed_at'] && !$isAuthor)) {
            throw $this->createNotFoundException();
        }
        $items = $this->runs->page($companyId, $id, $request->page);

        return $this->json((new CashAutoRuleRunResponse(
            id: $id,
            filter: $run['filters'],
            confirmedAt: $run['confirmed_at'],
            canConfirm: $isAuthor && $this->isGranted(ModuleAccess::FINANCE_WRITE),
            dispatchFailed: $run['dispatch_failed'],
            counts: $this->runs->counts($companyId, $id),
            totals: $this->runs->totals($companyId, $id),
            reasons: $this->runs->reasons($companyId, $id),
            totalsByReason: $this->runs->totalsByReason($companyId, $id),
            items: array_values(iterator_to_array($items->getCurrentPageResults())),
            total: $items->getNbResults(),
            page: $items->getCurrentPage(),
            limit: $items->getMaxPerPage(),
        ))->toArray());
    }
}
