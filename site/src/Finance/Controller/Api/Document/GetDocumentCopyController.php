<?php

declare(strict_types=1);

namespace App\Finance\Controller\Api\Document;

use App\Company\Security\ModuleAccess;
use App\Finance\Api\Response\DocumentCardResponse;
use App\Finance\Application\Service\DocumentCopyBuilder;
use App\Finance\Infrastructure\Http\DocumentCard;
use App\Finance\Repository\DocumentRepository;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/finance/documents/{id}/copy', name: 'api_finance_documents_copy', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
final class GetDocumentCopyController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly DocumentRepository $documents,
        private readonly DocumentCopyBuilder $copy,
        private readonly DocumentCard $card,
    ) {
    }

    #[OA\Get(summary: 'Заполнение копии документа ОПиУ', description: 'Ничего не создаёт: копия сохраняется обычным созданием с sourceId. Валютные суммы — в рублях по курсу оригинала.', tags: ['Finance'])]
    #[OA\Response(response: 200, description: 'Несохранённая копия; id, version и id операций — временные', content: new OA\JsonContent(ref: new Model(type: DocumentCardResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    #[OA\Response(response: 404, description: 'Документ не найден или удалён')]
    #[OA\Response(response: 422, description: 'domain_rule_violated — документ сделки, зарплаты или возврата, нет курса ЦБ')]
    public function __invoke(string $id): JsonResponse
    {
        $source = $this->documents->findByIdAndCompany($id, (string) $this->activeCompany->getActiveCompany()->getId());
        if (null === $source || $source->isDeleted()) {
            throw $this->createNotFoundException();
        }

        return $this->json($this->card->card($this->copy->build($source, Uuid::uuid7()->toString()))->toArray());
    }
}
