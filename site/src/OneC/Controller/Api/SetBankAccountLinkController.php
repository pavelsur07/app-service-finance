<?php

declare(strict_types=1);

namespace App\OneC\Controller\Api;

use App\Company\Entity\User;
use App\Company\Security\ModuleAccess;
use App\OneC\Api\Request\OneCBankLinkRequest;
use App\OneC\Application\SetBankAccountLinkAction;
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
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;

/** Привязка банковского счёта 1С к денежному. X-CSRF-Token проверяет OneCApiCsrfListener, ошибки — OneCCabinetExceptionListener. */
#[OA\Tag(name: 'OneC')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/onec/connections/{id}/bank-accounts/{guid}/link', name: 'api_onec_bank_account_link', requirements: ['id' => Requirement::UUID, 'guid' => InvoiceCardController::GUID], methods: ['PUT'])]
final class SetBankAccountLinkController extends AbstractController
{
    #[OA\Put(summary: 'Привязать банковский счёт 1С к денежному счёту или снять привязку', tags: ['OneC'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: OneCBankLinkRequest::class)))]
    #[OA\Response(response: 204, description: 'Сохранено')]
    #[OA\Response(response: 401, description: 'Нет входа')]
    #[OA\Response(response: 403, description: 'Нет права записи, 1С отключён или неверный X-CSRF-Token')]
    #[OA\Response(response: 404, description: 'Нет такого подключения или банковского счёта у компании')]
    #[OA\Response(response: 422, description: 'Счёт нельзя привязать (link_rejected) или неверные данные (validation_failed): {error: {code, message, fields?}}')]
    public function __invoke(
        string $id,
        string $guid,
        // Пропущенное поле — ошибка, а не снятие привязки.
        #[MapRequestPayload(serializationContext: [AbstractNormalizer::REQUIRE_ALL_PROPERTIES => true])] OneCBankLinkRequest $request,
        #[CurrentUser] User $user,
        ActiveCompanyService $activeCompany,
        SetBankAccountLinkAction $setLink,
    ): JsonResponse {
        try {
            $setLink($id, (string) $activeCompany->getActiveCompany()->getId(), $guid, $request->moneyAccountId, (string) $user->getId(),
                null === $request->importFrom ? null : new \DateTimeImmutable($request->importFrom));
        } catch (\DomainException $e) {
            return $this->json(['error' => ['code' => 'link_rejected', 'message' => $e->getMessage()]], 422);
        }

        return new JsonResponse(status: 204);
    }
}
