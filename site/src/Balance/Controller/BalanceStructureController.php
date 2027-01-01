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
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class BalanceStructureController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly BalanceAccess $access,
        private readonly LedgerQuery $query,
        private readonly \App\Balance\Application\BalanceStructureService $structure,
        private readonly EnsureBalanceStructureAction $ensureStructure,
    ) {
    }

    #[Route('/balance/structure/', name: 'balance_structure_index', methods: ['GET'])]
    #[Route('/balance/structure/new', name: 'balance_structure_new', methods: ['GET'])]
    #[Route('/balance/structure/{id}/edit', name: 'balance_structure_edit', methods: ['GET'])]
    public function __invoke(\Symfony\Component\HttpFoundation\Request $request, ?string $id = null): Response
    {
        $companyId = $this->activeCompany->getActiveCompany()->getId();
        if (null === $companyId) {
            throw $this->createAccessDeniedException();
        }
        $permissions = $this->access->permissions($companyId);
        $editor = null;
        if ('balance_structure_index' === $request->attributes->get('_route')) {
            ($this->ensureStructure)($companyId);
        } else {
            $this->access->actor($companyId, 'manage');
            $editor = ['id' => null, 'type' => 'asset', 'kind' => 'article', 'is_visible' => true];
            if (null !== $id) {
                $editor = $this->query->category($companyId, $id) + $this->structure->articleUsage($companyId, $id);
            }
        }

        $articles = [];
        foreach ($this->query->categories($companyId) as $item) {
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
            'permissions' => $permissions,
            'book' => $this->query->book($companyId),
            'props' => [
                'editor' => $editor,
                'csrfToken' => $this->csrf->getToken('balance_api')->getValue(),
                'companyId' => $companyId,
                'items' => $articles,
                'newUrl' => $permissions['manage'] ? $this->generateUrl('balance_structure_new') : null,
                'moveUrl' => $permissions['manage'] ? $this->generateUrl('balance_structure_move') : null,
            ],
        ]);
    }
}
