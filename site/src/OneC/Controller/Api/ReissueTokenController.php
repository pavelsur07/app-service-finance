<?php

declare(strict_types=1);

namespace App\OneC\Controller\Api;

use App\Company\Entity\User;
use App\Company\Security\ModuleAccess;
use App\OneC\Api\Response\OneCTokenResponse;
use App\OneC\Application\ReissueTokenAction;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Перевыпуск токена: прежний сразу перестаёт действовать. X-CSRF-Token проверяет OneCApiCsrfListener, ошибки — OneCCabinetExceptionListener. */
#[OA\Tag(name: 'OneC')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/onec/connections/{id}/token', name: 'api_onec_token_reissue', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
final class ReissueTokenController extends AbstractController
{
    #[OA\Post(summary: 'Перевыпустить токен подключения 1С', tags: ['OneC'])]
    #[OA\Response(response: 200, description: 'Новый токен, показывается один раз', content: new OA\JsonContent(ref: new Model(type: OneCTokenResponse::class)))]
    #[OA\Response(response: 401, description: 'Нет входа')]
    #[OA\Response(response: 403, description: 'Нет права записи, 1С отключён или неверный X-CSRF-Token')]
    #[OA\Response(response: 404, description: 'Нет такого подключения у компании')]
    public function __invoke(string $id, #[CurrentUser] User $user, ActiveCompanyService $activeCompany, ReissueTokenAction $reissue): JsonResponse
    {
        $token = $reissue($id, (string) $activeCompany->getActiveCompany()->getId(), (string) $user->getId());
        $response = new OneCTokenResponse($token, $this->generateUrl('onec_handshake', referenceType: UrlGeneratorInterface::ABSOLUTE_URL));

        return $this->json($response->toArray(), headers: ['Cache-Control' => 'private, no-store']);
    }
}
