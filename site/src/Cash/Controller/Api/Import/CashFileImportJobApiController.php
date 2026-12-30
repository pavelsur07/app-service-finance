<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Import;

use App\Cash\Api\Response\CashFileImportJobResponse;
use App\Cash\Api\Response\CashFileImportPreviewResponse;
use App\Cash\Application\Service\Import\File\CashFileDescriptionPlan;
use App\Cash\Entity\Import\CashFileImportJob;
use App\Cash\Exception\CashImportNotFoundException;
use App\Cash\Http\CashFileImportPage;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use App\Shared\Service\Storage\ObjectStorageException;
use Doctrine\ORM\EntityManagerInterface;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Ход и результат импорта файла. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/import/file/jobs/{id}', name: 'api_cash_import_file_job', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
final class CashFileImportJobApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly EntityManagerInterface $entityManager,
        private readonly CashFileDescriptionPlan $plans,
    ) {
    }

    #[OA\Get(summary: 'Результат импорта файла', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Состояние задания', content: new OA\JsonContent(ref: new Model(type: CashFileImportJobResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    #[OA\Response(response: 404, description: 'cash_import_not_found')]
    public function __invoke(string $id): JsonResponse
    {
        $company = $this->companyService->getActiveCompany();
        $job = $this->entityManager->getRepository(CashFileImportJob::class)->findOneBy(['id' => $id, 'company' => $company]) ?? throw new CashImportNotFoundException('Импорт не найден.');
        $planId = $job->getOptions()['description_plan'] ?? null;
        $summary = null;
        // Пока задание идёт, экран опрашивает его раз в несколько секунд: план всего файла не читаем.
        if (is_string($planId) && in_array($job->getStatus(), [CashFileImportJob::STATUS_DONE, CashFileImportJob::STATUS_FAILED], true)) {
            try {
                $summary = CashFileImportPreviewResponse::summary($this->plans->load((string) $company->getId(), $planId));
            } catch (ObjectStorageException|\DomainException) {
                // Итог задания важнее подробного плана: экран покажет сохранённые числа.
            }
        }

        return $this->json((new CashFileImportJobResponse($job, $summary))->toArray(), context: CashFileImportPage::JSON);
    }
}
