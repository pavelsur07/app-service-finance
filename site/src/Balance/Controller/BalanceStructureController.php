<?php

declare(strict_types=1);

namespace App\Balance\Controller;

use App\Balance\Application\EnsureBalanceStructureAction;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

#[IsGranted('ROLE_USER')]
final class BalanceStructureController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly BalanceAccess $access,
        private readonly LedgerQuery $query,
        private readonly EnsureBalanceStructureAction $ensureStructure,
    ) {
    }

    #[Route('/balance/structure/', name: 'balance_structure_index', methods: ['GET'])]
    public function __invoke(): Response
    {
        $companyId = $this->activeCompany->getActiveCompany()->getId();
        if (null === $companyId) {
            throw $this->createAccessDeniedException();
        }
        $permissions = $this->access->permissions($companyId);
        ($this->ensureStructure)($companyId);

        $items = $this->query->categories($companyId);
        $articles = [];
        foreach ($items as $item) {
            $id = (string) $item['id'];
            $articles[] = [
                'id' => $id,
                'parentId' => $item['parent_id'],
                'name' => $item['name'],
                'code' => $item['code'],
                'type' => $item['type'],
                'kind' => $item['kind'],
                'archived' => (bool) $item['is_archived'],
                'cardUrl' => $this->generateUrl('balance_article_card', ['id' => $id]),
                'actions' => $permissions['manage'] ? [
                    'editUrl' => $this->generateUrl('balance_structure_edit', ['id' => $id]),
                    'moveToken' => $this->csrf->getToken('category_move_'.$id)->getValue(),
                    'archiveUrl' => $this->generateUrl('balance_structure_archive', ['id' => $id]),
                    'archiveToken' => $this->csrf->getToken('category_archive_'.$id)->getValue(),
                ] : null,
            ];
        }

        return $this->render('balance_structure/index.html.twig', [
            'items' => $items,
            'permissions' => $permissions,
            'book' => $this->query->book($companyId),
            'props' => [
                'companyId' => $companyId,
                'items' => $articles,
                'newUrl' => $permissions['manage'] ? $this->generateUrl('balance_structure_new') : null,
                'moveUrl' => $permissions['manage'] ? $this->generateUrl('balance_structure_move') : null,
            ],
        ]);
    }
}
