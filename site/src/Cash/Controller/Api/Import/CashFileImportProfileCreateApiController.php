<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Import;

use App\Cash\Api\Request\CashFileImportProfileRequest;
use App\Cash\Application\Import\File\CreateCashFileImportProfileAction;
use App\Cash\Entity\Import\CashFileImportProfile;
use App\Cash\Http\CashFileImportPage;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Новый профиль: со страницы профилей и с шага «Колонки». */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/import/profiles', name: 'api_cash_import_profile_create', methods: ['POST'])]
final class CashFileImportProfileCreateApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashFileImportPage $page,
        private readonly CreateCashFileImportProfileAction $create,
    ) {
    }

    #[OA\Post(summary: 'Создать профиль импорта', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashFileImportProfileRequest::class)))]
    #[OA\Response(response: 201, description: 'Создан', content: new OA\JsonContent(required: ['id'], properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
    ]))]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 422, description: 'validation_failed — name; cash_import_mapping_invalid')]
    public function __invoke(#[MapRequestPayload(validationFailedStatusCode: 422)] CashFileImportProfileRequest $input): JsonResponse
    {
        $profile = ($this->create)($this->companyService->getActiveCompany(), trim($input->name), $this->page->mapping($input->mapping), [], CashFileImportProfile::TYPE_CASH_TRANSACTION);

        return $this->json(['id' => $profile->getId()], JsonResponse::HTTP_CREATED);
    }
}
