<?php

declare(strict_types=1);

namespace App\Cash\Controller\Accounts;

use App\Cash\Enum\Accounts\MoneyAccountType;
use App\Cash\Enum\FiatCurrency;
use App\Cash\Infrastructure\Http\CashApiCsrfListener;
use App\Cash\Repository\Accounts\MoneyAccountRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/accounts')]
final class MoneyAccountIndexController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompanyService,
        private readonly MoneyAccountRepository $repository,
        private readonly \App\Cash\Http\CashListPagination $pagination,
        private readonly CsrfTokenManagerInterface $csrf,
    ) {
    }

    #[Route('/', name: 'money_account_index', methods: ['GET'])]
    #[Route('/new', name: 'money_account_new', methods: ['GET'])]
    #[Route('/{id}/edit', name: 'money_account_edit', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function __invoke(Request $request, ?string $id = null): Response
    {
        $companyId = (string) $this->activeCompanyService->getActiveCompany()->getId();
        if (null !== $id && null === $this->repository->findOneByIdAndCompanyId($id, $companyId)) {
            throw $this->createNotFoundException();
        }
        if ($request->query->has('page') || $request->query->has('limit')) {
            ($this->pagination)($request, new \Pagerfanta\Doctrine\ORM\QueryAdapter($this->repository->listQuery($companyId)));
        }
        $types = [];
        foreach (MoneyAccountType::cases() as $type) {
            $types[$type->value] = $type->label();
        }

        return $this->render('cash/money_accounts.html.twig', ['props' => [
            'types' => $types, 'currencies' => FiatCurrency::values(),
            'create' => 'money_account_new' === $request->attributes->get('_route'), 'editId' => $id,
            'canWrite' => $this->isGranted(ModuleAccess::FINANCE_WRITE),
            'csrfToken' => $this->csrf->getToken(CashApiCsrfListener::TOKEN_ID)->getValue(),
        ]]);
    }
}
