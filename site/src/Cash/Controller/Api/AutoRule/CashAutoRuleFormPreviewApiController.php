<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\AutoRule;

use App\Cash\Api\Request\CashAutoRuleFormRequest;
use App\Cash\Api\Response\AutoRule\CashAutoRulePreviewView;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleMode;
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
 * «Проверить» формы правила: данные проверяет та же `CashTransactionAutoRuleType`, затем пара проект/ЦФО и
 * статья; успех — предпросмотр за шесть месяцев и подпись для сохранения. Ничего не меняет.
 */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/auto-rules/preview', name: 'api_cash_auto_rule_form_preview', methods: ['POST'])]
final class CashAutoRuleFormPreviewApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashAutoRulePage $page,
        private readonly AuditContextProvider $audit,
    ) {
    }

    #[OA\Post(summary: 'Проверить форму автоправила', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashAutoRuleFormRequest::class)))]
    #[OA\Response(response: 200, description: 'Предпросмотр и подпись', content: new OA\JsonContent(required: ['draft_id', 'confirmation', 'opposite_direction', 'confirm_label', 'preview'], properties: [
        new OA\Property(property: 'draft_id', description: 'Передать в save вместе с confirmation (для правки — id правила)', type: 'string', format: 'uuid'),
        new OA\Property(property: 'confirmation', type: 'string'),
        new OA\Property(property: 'opposite_direction', description: 'Направление правила противоположно направлению статьи', type: 'boolean'),
        new OA\Property(property: 'confirm_label', type: 'string', enum: ['Подтвердить и включить', 'Подтвердить и сохранить']),
        new OA\Property(property: 'preview', ref: new Model(type: CashAutoRulePreviewView::class)),
    ]))]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 404, description: 'Нет правила rule_id у компании; exclusion — «Предложение для этой редакции уже недоступно.»')]
    #[OA\Response(response: 422, description: 'Ошибки формы: {error: {code: validation_failed, message, fields: {путь поля: текст}}}')]
    public function __invoke(#[MapRequestPayload(validationFailedStatusCode: 422)] CashAutoRuleFormRequest $request): JsonResponse
    {
        $company = $this->companyService->getActiveCompany();
        $actorId = $this->audit->getActorUserId();
        $draftId = null === $request->ruleId ? $this->page->draftId((string) $company->getId(), $actorId, $request->draftId) : null;
        ['form' => $form, 'draft' => $draft, 'result' => $result] = $this->page->submit(
            $company, $request->ruleId, $draftId, $request->formData(), $actorId, null, $request->exclusion,
        );
        if (null === $result['preview'] || null === $result['confirmation']) {
            return CashAutoRulePage::formErrorResponse($form);
        }

        return $this->json([
            'draft_id' => (string) $draft->getId(),
            'confirmation' => $result['confirmation'],
            'opposite_direction' => $result['oppositeDirection'] ?? false,
            'confirm_label' => CashTransactionAutoRuleMode::AUTOMATIC === $draft->getMode() ? 'Подтвердить и включить' : 'Подтвердить и сохранить',
            'preview' => CashAutoRulePreviewView::fromResult($result['preview'])->toArray(),
        ]);
    }
}
