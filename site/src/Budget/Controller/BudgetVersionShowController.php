<?php

declare(strict_types=1);

namespace App\Budget\Controller;

use App\Budget\Application\Service\BudgetPairResolver;
use App\Budget\Application\View\BudgetVersionPageData;
use App\Budget\Exception\BudgetVersionNotFoundException;
use App\Budget\Repository\BudgetVersionRepository;
use App\Company\Entity\User;
use App\Company\Facade\CompanyFacade;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Страница варианта бюджета (React-остров).
 * GET /finance/budget/versions/{id}.
 */
#[Route('/finance/budget/versions/{id}', name: 'budget_version_show', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
#[IsGranted('ROLE_USER')]
final class BudgetVersionShowController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompanyService,
        private readonly BudgetVersionRepository $versions,
        private readonly CompanyFacade $companies,
        private readonly BudgetPairResolver $pairs,
    ) {
    }

    public function __invoke(string $id): Response
    {
        $companyId = (string) $this->activeCompanyService->getActiveCompany()->getId();
        $version = $this->versions->findOneByIdAndCompanyId($id, $companyId) ?? throw new BudgetVersionNotFoundException();
        $user = $this->getUser();
        $isOwner = $user instanceof User && $this->companies->isOwner($companyId, (string) $user->getId());

        $canWrite = $this->isGranted(ModuleAccess::FINANCE_WRITE);
        $csrf = $this->container->get('security.csrf.token_manager');

        return $this->render('budget/island.html.twig', [
            'title' => sprintf('%s — бюджет %d', $version->getName(), $version->getYear()),
            'props' => [
                'page' => 'version',
                'version' => new BudgetVersionPageData($version),
                'statusToken' => $canWrite ? $csrf->getToken('budget_version_status'.$version->getId())->getValue() : null,
                'renameUrl' => $this->generateUrl('budget_version_rename', ['id' => $version->getId()]),
                'versionId' => $version->getId(),
                'year' => $version->getYear(),
                'editable' => $version->isEditable(),
                'canWrite' => $canWrite,
                'isOwner' => $isOwner,
                'pairs' => $this->pairs->options($companyId),
                'gridUrl' => $this->generateUrl('budget_version_grid', ['id' => $version->getId()]),
                'cellsUrl' => $this->generateUrl('budget_version_cells', ['id' => $version->getId()]),
                'fillUrl' => $this->generateUrl('budget_version_fill', ['id' => $version->getId()]),
                'importUrl' => $this->generateUrl('budget_version_import', ['id' => $version->getId()]),
                'rulesUrl' => $this->generateUrl('budget_version_rule_set', ['id' => $version->getId()]),
                'rulesDeleteUrl' => $this->generateUrl('budget_version_rule_delete', ['id' => $version->getId()]),
                'exportUrl' => $this->generateUrl('budget_version_export', ['id' => $version->getId()]),
                'plCategoriesUrl' => $this->generateUrl('pl_category_index'),
                'csrfToken' => $csrf->getToken('budget_cells')->getValue(),
            ],
        ]);
    }
}
