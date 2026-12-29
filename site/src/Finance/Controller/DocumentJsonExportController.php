<?php

declare(strict_types=1);

namespace App\Finance\Controller;

use App\Company\Security\ModuleAccess;
use App\Finance\Application\DTO\DocumentRubRates;
use App\Finance\Application\Service\DocumentPlContribution;
use App\Finance\Application\Service\DocumentRubValuation;
use App\Finance\Repository\DocumentRepository;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** «Выгрузить JSON» документа ОПиУ. */
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/documents/{id}/json', name: 'document_export_json', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
final class DocumentJsonExportController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly DocumentRepository $documents,
        private readonly DocumentRubValuation $rubValuation,
    ) {
    }

    public function __invoke(string $id): JsonResponse
    {
        $company = $this->activeCompany->getActiveCompany();
        $document = $this->documents->findByIdAndCompany($id, (string) $company->getId());
        if (null === $document || $document->isDeleted()) {
            throw $this->createNotFoundException();
        }

        $rates = $this->rubValuation->forDocuments([$document]);
        $payload = [
            'id' => $document->getId(),
            'date' => $document->getDate()->format('Y-m-d'),
            'currency' => DocumentRubRates::currencyOf($document),
            'rate' => $rates->rateFor($document),
            'number' => $document->getNumber(),
            'description' => $document->getDescription(),
            'type' => $document->getType()->value,
            'status' => $document->getStatus()->value,
            'source' => $document->getSource()?->value,
            'stream' => $document->getStream()?->value,
            'counterparty' => [
                'id' => $document->getCounterparty()?->getId(),
                'name' => $document->getCounterparty()?->getName(),
            ],
            'projectDirection' => [
                'id' => $document->getProjectDirection()?->getId(),
                'name' => $document->getProjectDirection()?->getName(),
            ],
            'operations' => [],
        ];

        foreach ($document->getOperations() as $operation) {
            $payload['operations'][] = [
                'id' => $operation->getId(),
                'amount' => $operation->getAmount(),
                'amountRub' => $rates->toRub($document, $operation->getAmount()),
                'refund' => DocumentPlContribution::isRefund($operation),
                'comment' => $operation->getComment(),
                'category' => [
                    'id' => $operation->getCategory()?->getId(),
                    'name' => $operation->getCategory()?->getName(),
                ],
                'counterparty' => [
                    'id' => $operation->getCounterparty()?->getId(),
                    'name' => $operation->getCounterparty()?->getName(),
                ],
                'projectDirection' => [
                    'id' => $operation->getProjectDirection()?->getId(),
                    'name' => $operation->getProjectDirection()?->getName(),
                ],
            ];
        }

        $response = $this->json($payload, Response::HTTP_OK, [], [
            'json_encode_options' => \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE,
        ]);
        $response->headers->set('Content-Disposition', sprintf('attachment; filename="document-%s.json"', $document->getId()));

        return $response;
    }
}
