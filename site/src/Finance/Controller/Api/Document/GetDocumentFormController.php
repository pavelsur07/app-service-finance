<?php

declare(strict_types=1);

namespace App\Finance\Controller\Api\Document;

use App\Company\Security\ModuleAccess;
use App\Finance\Api\Response\DocumentFormOptionsResponse;
use App\Finance\Infrastructure\Http\DocumentCard;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/finance/documents/form', name: 'api_finance_documents_form', methods: ['GET'])]
final class GetDocumentFormController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly DocumentCard $card,
    ) {
    }

    #[OA\Get(summary: 'Варианты выбора формы документа ОПиУ', tags: ['Finance'])]
    #[OA\Response(response: 200, description: 'Варианты', content: new OA\JsonContent(ref: new Model(type: DocumentFormOptionsResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    public function __invoke(): JsonResponse
    {
        return $this->json($this->card->options($this->activeCompany->getActiveCompany())->toArray());
    }
}
