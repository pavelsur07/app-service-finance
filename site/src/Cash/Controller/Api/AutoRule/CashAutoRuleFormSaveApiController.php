<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\AutoRule;

use App\Cash\Api\Request\CashAutoRuleFormRequest;
use App\Cash\Http\CashAutoRulePage;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * «Подтвердить…» формы правила: та же форма, затем `SaveCashTransactionAutoRuleAction` по подписи проверки.
 * Повтор той же подписи — успех без записи.
 */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/auto-rules/save', name: 'api_cash_auto_rule_form_save', methods: ['POST'])]
final class CashAutoRuleFormSaveApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashAutoRulePage $page,
        private readonly AuditContextProvider $audit,
    ) {
    }

    #[OA\Post(summary: 'Сохранить проверенное автоправило', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashAutoRuleFormRequest::class)))]
    #[OA\Response(response: 200, description: 'Сохранено (или уже было сохранено этой подписью)', content: new OA\JsonContent(required: ['ok'], properties: [
        new OA\Property(property: 'ok', type: 'boolean'),
    ]))]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 404, description: 'Нет правила rule_id у компании')]
    #[OA\Response(response: 422, description: 'validation_failed — ошибки формы {message, fields}; confirmation_failed — подпись устарела: «Форма изменилась…» или «Набор или версия правил изменились…». Повторите проверку.')]
    public function __invoke(#[MapRequestPayload(validationFailedStatusCode: 422)] CashAutoRuleFormRequest $request): JsonResponse
    {
        ['form' => $form, 'result' => $result] = $this->page->submit(
            $this->companyService->getActiveCompany(), $request->ruleId, $request->draftId, $request->formData(),
            $this->audit->getActorUserId(), (string) $request->confirmation,
        );
        if ($result['saved']) {
            return $this->json(['ok' => true]);
        }
        if (null !== $result['confirmationError']) {
            return $this->json(['error' => ['code' => 'confirmation_failed', 'message' => $result['confirmationError']]], 422);
        }

        return CashAutoRulePage::formErrorResponse($form);
    }
}
