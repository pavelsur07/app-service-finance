<?php

declare(strict_types=1);

namespace App\Balance\Controller;

use App\Balance\Infrastructure\Http\BalanceApiSubscriber;
use App\Balance\Infrastructure\Query\DocumentPageQuery;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class BalanceDocumentController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
        private readonly LedgerQuery $query,
        private readonly DocumentPageQuery $page,
        private readonly CsrfTokenManagerInterface $csrf,
    ) {
    }

    #[Route('/balance/documents/new', name: 'balance_document_new', methods: ['GET'], priority: 10)]
    #[Route('/balance/documents/{id}', name: 'balance_document', methods: ['GET'])]
    public function __invoke(?string $id = null): Response
    {
        $companyId = $this->activeCompany->getActiveCompany()->getId();
        if (null === $companyId) {
            throw $this->createAccessDeniedException();
        }
        // Новый документ — с правом подготовки; сохранённый открывается всем, кто видит учёт.
        $this->access->actor($companyId, null === $id ? 'prepare' : 'read');
        $document = null === $id ? null : $this->query->document($companyId, $id);
        $book = $this->query->book($companyId);
        if (null === $book || null === $book['currency']) {
            return $this->redirectToRoute('balance_setup');
        }
        $permissions = $this->access->permissions($companyId);

        return $this->render('balance/document.html.twig', [
            'permissions' => $permissions,
            'book' => $book,
            'document' => $document,
            'props' => ['csrfToken' => $this->csrf->getToken(BalanceApiSubscriber::TOKEN_ID)->getValue()] + $this->page->props($companyId, $book, $permissions, $document),
        ]);
    }
}
