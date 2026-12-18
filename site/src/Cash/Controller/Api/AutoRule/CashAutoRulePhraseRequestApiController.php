<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\AutoRule;

use App\Cash\Api\Request\CashAutoRulePhraseRequest;
use App\Cash\Application\AutoRule\RequestCashRulePhraseAction;
use App\Cash\Exception\CashAutoRuleNotFoundException;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Запросить у ИИ поиск устойчивой фразы (или исключения правила); повтор с теми же примерами — тот же поиск. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/auto-rules/candidates/phrases', name: 'api_cash_auto_rule_phrase_request', methods: ['POST'])]
final class CashAutoRulePhraseRequestApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly RequestCashRulePhraseAction $search,
        private readonly AuditContextProvider $audit,
    ) {
    }

    #[OA\Post(summary: 'Найти фразу для автоправила с ИИ', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashAutoRulePhraseRequest::class)))]
    #[OA\Response(response: 200, description: 'Статус поиска и уведомление', content: new OA\JsonContent(required: ['status', 'tone', 'message'], properties: [
        new OA\Property(property: 'status', description: 'Статус поиска: ready, insufficient, sending, pending, retryable…', type: 'string'),
        new OA\Property(property: 'tone', type: 'string', enum: ['success', 'warning']),
        new OA\Property(property: 'message', type: 'string'),
    ]))]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 404, description: 'target не «uuid/INFLOW|OUTFLOW/uuid»')]
    #[OA\Response(response: 422, description: 'Поиск недоступен или нет данных: {error: {code: domain_rule_violated, message}}')]
    public function __invoke(#[MapRequestPayload(validationFailedStatusCode: 422)] CashAutoRulePhraseRequest $request): JsonResponse
    {
        $parts = explode('/', $request->target);
        if (3 !== \count($parts) || !Uuid::isValid($parts[0]) || !\in_array($parts[1], ['INFLOW', 'OUTFLOW'], true) || !Uuid::isValid($parts[2])) {
            throw new CashAutoRuleNotFoundException();
        }
        $status = ($this->search)(
            (string) $this->companyService->getActiveCompany()->getId(), (string) $this->audit->getActorUserId(), $parts[0], $parts[1], $parts[2],
            'exclusion' === $request->purpose, $request->rule ?: null, $request->revision ?: null,
        );

        return $this->json(['status' => $status, ...RequestCashRulePhraseAction::notice($status)]);
    }
}
