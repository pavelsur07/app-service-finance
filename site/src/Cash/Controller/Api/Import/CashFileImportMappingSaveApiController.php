<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Import;

use App\Cash\Api\Request\CashFileImportMappingRequest;
use App\Cash\Exception\CashImportStateException;
use App\Cash\Http\CashFileImportPage;
use App\Cash\Service\Import\File\CashFileMappingValidator;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Колонки для предпросмотра. Прежний план и выбор обновлений сбрасываются. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/import/file/mapping', name: 'api_cash_import_file_mapping_save', methods: ['PUT'])]
final class CashFileImportMappingSaveApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashFileImportPage $page,
        private readonly CashFileMappingValidator $validator,
    ) {
    }

    #[OA\Put(summary: 'Сохранить колонки файла импорта', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashFileImportMappingRequest::class)))]
    #[OA\Response(response: 204, description: 'Можно открывать предпросмотр')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 409, description: 'cash_import_lost; cash_import_changed — в сессии другой файл')]
    #[OA\Response(response: 422, description: 'cash_import_mapping_invalid — нет даты или суммы, неизвестное поле')]
    public function __invoke(Request $request, #[MapRequestPayload(validationFailedStatusCode: 422)] CashFileImportMappingRequest $input): JsonResponse
    {
        $session = $request->getSession();
        $state = $this->page->state($session, $this->companyService->getActiveCompany());
        if (!hash_equals($this->page->importKey($state), $input->importKey)) {
            throw CashImportStateException::changed();
        }
        $mapping = $this->page->mapping($input->mapping);
        $this->validator->validateForImport($mapping);
        $this->page->saveMapping($session, $state, $mapping);

        return new JsonResponse(null, JsonResponse::HTTP_NO_CONTENT);
    }
}
