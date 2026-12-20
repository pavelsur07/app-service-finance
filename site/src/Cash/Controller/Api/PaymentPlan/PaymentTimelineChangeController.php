<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\PaymentPlan;

use App\Cash\Application\PaymentPlan\ChangeTimelineAction;
use App\Cash\Application\PaymentPlan\PreviewTimelineAction;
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
    #[OA\Post(summary: 'Создать, изменить, перенести, оплатить или отменить операцию', tags: ['Cash'])]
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
}
