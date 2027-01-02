<?php

declare(strict_types=1);

namespace App\Company\Controller\ProjectDirection;

use App\Company\Api\Request\CreateProjectRequest;
use App\Company\Application\ProjectDirection\SaveProjectDirectionAction;
use App\Company\Entity\ProjectDirection;
use App\Company\Facade\CompanyFacade;
use App\Company\Repository\ProjectDirectionRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/projects', name: 'api_projects_create', methods: ['POST'])]
final readonly class CreateProjectController
{
    public function __construct(
        private CompanyFacade $companies,
        private ActiveCompanyService $activeCompany,
        private ProjectDirectionRepository $projects,
        private SaveProjectDirectionAction $save,
    ) {
    }

    #[OA\Post(summary: 'Создать проект', tags: ['Company'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CreateProjectRequest::class)))]
    #[OA\Response(response: 201, description: 'Создан или повторён', content: new OA\JsonContent(required: ['id', 'name', 'parentSelectable'], properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'name', type: 'string'),
        new OA\Property(property: 'parentSelectable', type: 'boolean', nullable: true),
    ]))]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный CSRF')]
    #[OA\Response(response: 409, description: 'Ключ повтора занят')]
    #[OA\Response(response: 422, description: 'Проверьте название и родителя')]
    public function __invoke(#[MapRequestPayload] CreateProjectRequest $request): JsonResponse
    {
        $company = $this->activeCompany->getActiveCompany();
        $draft = new ProjectDirection(strtolower($request->id), $company, trim($request->name));
        if (null !== $request->parentId) {
            $parent = $this->projects->findOneByIdAndCompanyId($request->parentId, (string) $company->getId());
            if (null === $parent) {
                throw new \DomainException('Выберите существующего родителя.');
            }
            $draft->setParent($parent);
        }
        $error = ($this->save)($draft, true);
        if (null !== $error) {
            throw new \DomainException($error['message']);
        }

        return new JsonResponse([
            'id' => $draft->getId(),
            'name' => $draft->getName(),
            'parentSelectable' => null === $request->parentId ? null
                : ($this->companies->allocationProjectFlags((string) $company->getId())[strtolower($request->parentId)] ?? false),
        ], 201);
    }
}
