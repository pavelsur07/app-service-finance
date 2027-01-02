<?php

declare(strict_types=1);

namespace App\Cash\Controller\Import;

use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Repository\Accounts\MoneyAccountRepository;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Загрузка файла операций — оболочка острова cash-import-pages, данные — /api/cash/import. */
#[IsGranted('ROLE_USER')]
#[Route('/cash/import/file')]
final class CashFileImportUploadController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly MoneyAccountRepository $accounts,
    ) {
    }

    #[Route('', name: 'cash_file_import_upload', methods: ['GET'])]
    public function __invoke(): Response
    {
        $accounts = array_map(
            static fn (MoneyAccount $account): array => ['id' => (string) $account->getId(), 'name' => $account->getName()],
            $this->accounts->findBy(['company' => $this->companyService->getActiveCompany(), 'isActive' => true]),
        );

        return $this->render('cash/import/page.html.twig', ['page' => 'file', 'title' => 'Импорт операций из файла', 'props' => ['accounts' => $accounts]]);
    }
}
