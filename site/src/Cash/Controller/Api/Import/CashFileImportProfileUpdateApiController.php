<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Import;

use App\Cash\Api\Request\CashFileImportProfileRequest;
use App\Cash\Application\Import\File\UpdateCashFileImportProfileAction;
use App\Cash\Exception\CashImportNotFoundException;
use App\Cash\Http\CashFileImportPage;
use App\Cash\Repository\Import\CashFileImportProfileRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Правка профиля; сохранённые опции не меняются. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/import/profiles/{id}', name: 'api_cash_import_profile_update', requirements: ['id' => Requirement::UUID], methods: ['PUT'])]
final class CashFileImportProfileUpdateApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashFileImportProfileRepository $profiles,
        private readonly CashFileImportPage $page,
        private readonly UpdateCashFileImportProfileAction $update,
    ) {
    }

    #[OA\Put(summary: 'Изменить профиль импорта', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashFileImportProfileRequest::class)))]
    #[OA\Response(response: 204, description: 'Сохранён')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 404, description: 'cash_import_not_found')]
    #[OA\Response(response: 422, description: 'validation_failed — name; cash_import_mapping_invalid')]
    public function __invoke(string $id, #[MapRequestPayload(validationFailedStatusCode: 422)] CashFileImportProfileRequest $input): JsonResponse
    {
        $profile = $this->profiles->findOneByIdAndCompanyId($id, (string) $this->companyService->getActiveCompany()->getId()) ?? throw new CashImportNotFoundException('Профиль импорта не найден.');
        ($this->update)($profile, trim($input->name), $this->page->mapping($input->mapping), $profile->getOptions(), $profile->getType());

        return new JsonResponse(null, JsonResponse::HTTP_NO_CONTENT);
    }
}
