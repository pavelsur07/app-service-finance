<?php

declare(strict_types=1);

namespace App\OneC\Controller\Api;

use App\Company\Entity\User;
use App\Company\Security\ModuleAccess;
use App\OneC\Api\Request\OneCExportRequest;
use App\OneC\Application\SetOrganizationExportAction;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Галочка «Загружать» организации. X-CSRF-Token проверяет OneCApiCsrfListener, ошибки — OneCCabinetExceptionListener. */
#[OA\Tag(name: 'OneC')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/onec/connections/{id}/organizations/{guid}/export', name: 'api_onec_organization_export', requirements: ['id' => Requirement::UUID, 'guid' => InvoiceCardController::GUID], methods: ['PUT'])]
final class SetOrganizationExportController extends AbstractController
{
    #[OA\Put(summary: 'Разрешить или запретить загрузку организации из 1С', tags: ['OneC'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: OneCExportRequest::class)))]
    #[OA\Response(response: 204, description: 'Сохранено')]
    #[OA\Response(response: 401, description: 'Нет входа')]
    #[OA\Response(response: 403, description: 'Нет права записи, 1С отключён или неверный X-CSRF-Token')]
    #[OA\Response(response: 404, description: 'Нет такого подключения или организации у компании')]
    #[OA\Response(response: 422, description: 'Неверные данные: {error: {code: validation_failed, message, fields?}}')]
    public function __invoke(string $id, string $guid, #[MapRequestPayload] OneCExportRequest $request, #[CurrentUser] User $user, ActiveCompanyService $activeCompany, SetOrganizationExportAction $setExport): JsonResponse
    {
        $setExport($id, (string) $activeCompany->getActiveCompany()->getId(), $guid, $request->allowed, (string) $user->getId());

        return new JsonResponse(status: 204);
    }
}
