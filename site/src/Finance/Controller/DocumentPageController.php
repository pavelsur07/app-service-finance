<?php

declare(strict_types=1);

namespace App\Finance\Controller;

use App\Company\Security\ModuleAccess;
use App\Finance\Enum\PLDocumentSource;
use App\Finance\Infrastructure\Http\DocumentJournalApiSubscriber;
use App\Finance\Repository\DocumentRepository;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Страницы одного документа ОПиУ — оболочка острова finance-document, данные и запись — /api/finance/documents. */
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/documents/new', name: 'document_new', defaults: ['page' => 'new'], methods: ['GET'])]
#[Route('/documents/{id}/copy', name: 'document_copy', requirements: ['id' => Requirement::UUID], defaults: ['page' => 'copy'], methods: ['GET'])]
#[Route('/documents/{id}/edit', name: 'document_edit', requirements: ['id' => Requirement::UUID], defaults: ['page' => 'edit'], methods: ['GET'])]
#[Route('/documents/{id}', name: 'document_show', requirements: ['id' => Requirement::UUID], defaults: ['page' => 'show'], methods: ['GET'])]
final class DocumentPageController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly DocumentRepository $documents,
        private readonly CsrfTokenManagerInterface $tokens,
    ) {
    }

    public function __invoke(string $page, ?string $id = null): Response
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $number = null;
        if (null !== $id) {
            $document = $this->documents->findByIdAndCompany($id, $companyId);
            if (null === $document || $document->isDeleted()) {
                throw $this->createNotFoundException();
            }
            if ('show' !== $page) {
                match ($document->getSource()) {
                    PLDocumentSource::DEALS => throw $this->createAccessDeniedException('Изменить реализацию можно только через сделку.'),
                    PLDocumentSource::PAYROLL => throw $this->createAccessDeniedException('Начисления изменяются через ведомость зарплаты.'),
                    default => null,
                };
            }
            $number = $document->getNumber();
        }

        return $this->render('document/page.html.twig', [
            'page' => $page,
            'title' => match ($page) {
                'new' => 'Новый документ ОПиУ',
                'copy' => 'Копия документа ОПиУ',
                default => 'Документ ОПиУ'.(null === $number || '' === $number ? '' : ' № '.$number),
            },
            'props' => [
                'id' => $id,
                'canWrite' => $this->isGranted(ModuleAccess::FINANCE_WRITE),
                'csrfToken' => $this->tokens->getToken(DocumentJournalApiSubscriber::TOKEN_ID)->getValue(),
            ],
        ]);
    }
}
