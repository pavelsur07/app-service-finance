<?php

declare(strict_types=1);

namespace App\ServiceGateway\Controller\Api\Admin;

use App\Company\Entity\User;
use App\Company\Facade\CompanyFacade;
use App\ServiceGateway\Application\Action\SetAiCompanyAccessAction;
use App\ServiceGateway\Enum\AiAccessState;
use App\ServiceGateway\Facade\AiTaskFacadeInterface;
use App\Shared\Security\Spa\SpaCsrf;
use App\Shared\Security\Spa\SpaJsonInput;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class SetCompanyAiAccessController extends AbstractController
{
    #[Route('/api/admin/v1/companies/{companyId}/ai-access', name: 'spa_admin_company_ai_access', methods: ['PUT'])]
    public function __invoke(string $companyId, Request $request, SpaCsrf $csrf, CompanyFacade $companies, SetAiCompanyAccessAction $setAccess, AiTaskFacadeInterface $ai): JsonResponse
    {
        $csrf->validate($request, 'ai_access');
        $actor = $this->getUser();
        \assert($actor instanceof User);
        if (!Uuid::isValid($companyId) || null === $companies->findById($companyId)) {
            throw $this->createNotFoundException();
        }
        $input = SpaJsonInput::read($request);
        $enabled = $input['enabled'] ?? null;
        if (!\is_bool($enabled)) {
            throw new UnprocessableEntityHttpException();
        }
        $companyId = strtolower($companyId);
        $setAccess($companyId, $enabled, (string) $actor->getId());

        $state = $ai->adminAccessForCompanies([$companyId])[$companyId]['state'] ?? AiAccessState::OFF;

        return $this->json(['company_id' => $companyId, 'ai' => ['state' => $state->value]]);
    }
}
