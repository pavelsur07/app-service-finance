<?php

declare(strict_types=1);

namespace App\Finance\Controller\Api\Document;

use App\Company\Security\ModuleAccess;
use App\Finance\Api\Response\DocumentCardResponse;
use App\Finance\Infrastructure\Http\DocumentCard;
use App\Finance\Repository\DocumentRepository;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/finance/documents/{id}', name: 'api_finance_documents_get', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
final class GetDocumentController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly DocumentRepository $documents,
        private readonly DocumentCard $card,
    ) {
    }

    #[OA\Get(summary: 'Документ ОПиУ', tags: ['Finance'])]
    #[OA\Response(response: 200, description: 'Документ', content: new OA\JsonContent(ref: new Model(type: DocumentCardResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    #[OA\Response(response: 404, description: 'Документ не найден или удалён')]
    public function __invoke(string $id): JsonResponse
    {
        $document = $this->documents->findByIdAndCompany($id, (string) $this->activeCompany->getActiveCompany()->getId());
        if (null === $document || $document->isDeleted()) {
            throw $this->createNotFoundException();
        }

        return $this->json($this->card->card($document)->toArray());
    }
}
