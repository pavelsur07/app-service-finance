<?php

declare(strict_types=1);

namespace App\Finance\Controller\Api\Document;

use App\Company\Security\ModuleAccess;
use App\Finance\Application\SoftDeleteDocumentAction;
use App\Finance\Repository\DocumentRepository;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/finance/documents/{id}', name: 'api_finance_documents_delete', requirements: ['id' => Requirement::UUID], methods: ['DELETE'])]
final class DeleteDocumentController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly DocumentRepository $documents,
        private readonly SoftDeleteDocumentAction $delete,
        private readonly AuditContextProvider $audit,
    ) {
    }

    #[OA\Delete(summary: 'Удалить документ ОПиУ', tags: ['Finance'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 204, description: 'Документ удалён')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный CSRF')]
    #[OA\Response(response: 404, description: 'Документ не найден')]
    #[OA\Response(response: 422, description: 'Нарушение бизнес-правила')]
    public function __invoke(string $id): Response
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        if (null === $this->documents->findByIdAndCompany($id, $companyId)) {
            throw $this->createNotFoundException();
        }
        // Повтор мутации также повторяет сброс кэша после commit.
        ($this->delete)($companyId, $id, $this->audit->getActorUserId(), 'manual-ui');

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
