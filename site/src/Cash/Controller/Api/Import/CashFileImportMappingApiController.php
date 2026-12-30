<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Import;

use App\Cash\Api\Response\CashFileImportMappingResponse;
use App\Cash\Application\Service\Import\File\HeaderAutoMapper;
use App\Cash\Entity\Import\CashFileImportProfile;
use App\Cash\Exception\InvalidCashFileMappingException;
use App\Cash\Http\CashFileImportPage;
use App\Cash\Infrastructure\Import\File\FileTabularReader;
use App\Cash\Repository\Import\CashFileImportProfileRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use App\Shared\Service\Storage\TemporaryLocalFile;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Колонки загруженного файла, первые строки и профили компании. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/import/file/mapping', name: 'api_cash_import_file_mapping', methods: ['GET'])]
final class CashFileImportMappingApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashFileImportPage $page,
        private readonly TemporaryLocalFile $files,
        private readonly FileTabularReader $reader,
        private readonly HeaderAutoMapper $autoMapper,
        private readonly CashFileImportProfileRepository $profiles,
    ) {
    }

    #[OA\Get(summary: 'Колонки файла импорта', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Колонки, первые строки и профили', content: new OA\JsonContent(ref: new Model(type: CashFileImportMappingResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    #[OA\Response(response: 409, description: 'cash_import_lost — загрузить файл заново')]
    public function __invoke(Request $request): JsonResponse
    {
        $company = $this->companyService->getActiveCompany();
        $state = $this->page->state($request->getSession(), $company);
        [$headers, $rows] = $this->files->with($this->page->storageKey($state->payload), fn (string $path): array => [$this->reader->readHeader($path), $this->reader->readSampleRows($path)]);
        $stored = $state->payload['mapping'] ?? null;
        try {
            $mapping = $this->page->mapping(is_array($stored) && [] !== $stored ? $stored : $this->autoMapper->suggest($headers));
        } catch (InvalidCashFileMappingException) {
            $mapping = $this->page->mapping([]);
        }
        $fileName = $state->payload['file_name'] ?? null;

        return $this->json((new CashFileImportMappingResponse(
            $this->page,
            $this->page->importKey($state),
            is_string($fileName) ? $fileName : '',
            $state->account->getName(),
            $headers,
            $rows,
            $mapping,
            array_values($this->profiles->findByCompanyAndType($company, CashFileImportProfile::TYPE_CASH_TRANSACTION)),
        ))->toArray(), context: CashFileImportPage::JSON);
    }
}
