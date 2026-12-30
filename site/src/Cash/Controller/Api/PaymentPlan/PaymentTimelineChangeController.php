<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\PaymentPlan;

use App\Cash\Application\PaymentPlan\ChangeTimelineAction;
use App\Cash\Application\PaymentPlan\PreviewTimelineAction;
use App\Cash\Application\PaymentPlan\ReconcilePaymentPlansAction;
use App\Cash\Application\PaymentPlan\ReconciliationPeriod;
use App\Cash\Infrastructure\Query\PaymentPlanReconciliationQuery;
use App\Company\Entity\User;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/payment-calendar', name: 'api_cash_payment_calendar_')]
final class PaymentTimelineChangeController extends AbstractController
{
    public function __construct(private readonly ActiveCompanyService $active)
    {
    }

    #[Route('/preview', name: 'preview', methods: ['POST'])]
    #[OA\Post(summary: 'Минимум и разрыв до и после изменения без записи', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(type: 'object', additionalProperties: true))]
    #[OA\Response(response: 200, description: 'Минимумы, разрывы и лучшая дата. Для move с drag=true, original, ids и versions возвращаются day, balances и excluded.', content: new OA\JsonContent(type: 'object', additionalProperties: true))]
    public function preview(Request $request, PreviewTimelineAction $preview): JsonResponse
    {
        return $this->json($preview($this->active->getActiveCompany(), $request->toArray(), new \DateTimeImmutable('today')));
    }

    #[Route('/change', name: 'change', methods: ['POST'])]
    #[OA\Post(summary: 'Создать, изменить, перенести, согласовать, оплатить или отменить операцию', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(type: 'object', additionalProperties: true))]
    #[OA\Response(response: 200, description: 'Ключ отмены', content: new OA\JsonContent(type: 'object', additionalProperties: true))]
    public function change(Request $request, ChangeTimelineAction $change, #[CurrentUser] User $user): JsonResponse
    {
        $company = $this->active->getActiveCompany();
        if ('json' !== $request->getContentTypeFormat()) {
            throw new \Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException();
        }

        return $this->json($change($company, (string) $user->getId(), $request->toArray(), new \DateTimeImmutable('today')));
    }

    #[Route('/fill', name: 'fill', methods: ['POST'])]
    #[OA\Post(summary: 'Подбор, прогноз и заполнение месяца', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(type: 'object', additionalProperties: true))]
    #[OA\Response(response: 200, description: 'Предложения, прогноз или ключ отмены', content: new OA\JsonContent(type: 'object', additionalProperties: true))]
    public function fill(Request $request, \App\Cash\Application\PaymentPlan\MonthFillAction $fill, #[CurrentUser] User $user): JsonResponse
    {
        $company = $this->active->getActiveCompany();
        if ('json' !== $request->getContentTypeFormat()) {
            throw new \Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException();
        }

        return $this->json($fill($company, (string) $user->getId(), $request->toArray(), new \DateTimeImmutable('today')));
    }

    #[Route('/reconcile', name: 'reconcile', methods: ['POST'])]
    #[OA\Post(summary: 'Сверка плана с ДДС за период, без decisions только просмотр', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(required: ['from', 'to'], properties: [
        new OA\Property(property: 'from', type: 'string', format: 'date'),
        new OA\Property(property: 'to', type: 'string', format: 'date'),
        new OA\Property(property: 'decisions', type: 'object', additionalProperties: new OA\AdditionalProperties(type: 'string', enum: ['auto', 'confirm', 'reject'])),
    ]))]
    #[OA\Response(response: 200, description: 'Пары для сверки или число применённых решений', content: new OA\JsonContent(type: 'object', additionalProperties: true))]
    #[OA\Response(response: 409, description: 'Предложения изменились')]
    #[OA\Response(response: 422, description: 'Некорректный период или решение')]
    public function reconcile(Request $request, PaymentPlanReconciliationQuery $query, ReconcilePaymentPlansAction $action, #[CurrentUser] User $user): JsonResponse
    {
        $companyId = (string) $this->active->getActiveCompany()->getId();
        if ('json' !== $request->getContentTypeFormat()) {
            throw new \Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException();
        }
        $input = $request->toArray();
        if (!is_string($input['from'] ?? null) || !is_string($input['to'] ?? null)) {
            throw new \DomainException('Укажите период сверки.');
        }
        $period = new ReconciliationPeriod($input['from'], $input['to']);
        if (!array_key_exists('decisions', $input)) {
            return $this->json(['rows' => $query->preview($companyId, $period->from, $period->to)]);
        }
        $decisions = $input['decisions'];
        if (!is_array($decisions) || !$decisions || count($decisions) > 100) {
            throw new \DomainException('Выберите от 1 до 100 решений за раз.');
        }
        foreach ($decisions as $key => $value) {
            if (!is_string($key) || !preg_match('/^[a-f0-9]{64}$/D', $key) || !in_array($value, ['auto', 'confirm', 'reject'], true)) {
                throw new \DomainException('Некорректное решение.');
            }
        }
        $count = $action->decide($companyId, $period->from, $period->to, $decisions, (string) $user->getId());
        if (0 === $count) {
            return $this->json(['error' => ['code' => 'stale_reconciliation', 'message' => 'Данные изменились. Повторите сверку.']], 409);
        }

        return $this->json(['applied' => $count]);
    }
}
