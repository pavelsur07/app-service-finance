<?php

declare(strict_types=1);

namespace App\Finance\Controller;

use App\Company\Security\ModuleAccess;
use App\Finance\Infrastructure\Http\DocumentJournalApiSubscriber;
use App\Finance\Infrastructure\Http\DocumentListState;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/documents/', name: 'document_index', defaults: ['tab' => 'index'], methods: ['GET'])]
#[Route('/documents/operations', name: 'document_operation_index', defaults: ['tab' => 'operations'], methods: ['GET'], priority: 10)]
#[Route('/documents/deleted', name: 'document_deleted_index', defaults: ['tab' => 'deleted'], methods: ['GET'], priority: 10)]
final class DocumentJournalPageController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly DocumentListState $listState,
        private readonly CsrfTokenManagerInterface $tokens,
    ) {
    }

    public function __invoke(Request $request, string $tab): Response
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        if ('deleted' !== $tab) {
            // Ссылки со страницы документа и из меню работают и до первого ответа API.
            // API уточняет запомненный адрес после нормализации фильтров и страницы.
            $this->listState->remember($companyId, 'operations' === $tab ? 'document_operation_index' : 'document_index', $request->query);
        }

        return $this->render('document/journal.html.twig', ['props' => [
            'tab' => $tab,
            'canWrite' => $this->isGranted(ModuleAccess::FINANCE_WRITE),
            'csrfToken' => $this->tokens->getToken(DocumentJournalApiSubscriber::TOKEN_ID)->getValue(),
        ]]);
    }
}
