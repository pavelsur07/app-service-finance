<?php

declare(strict_types=1);

namespace App\Admin\Controller\Api\Accounts;

use App\Admin\Infrastructure\Query\AccountRegistryQuery;
use App\Company\Facade\AccountAdminFacade;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class AccountRegistryController extends AbstractController
{
    #[Route('/api/admin/v1/accounts/{id}', name: 'spa_admin_accounts', defaults: ['id' => null], methods: ['GET'])]
    public function __invoke(Request $request, AccountRegistryQuery $registry, AccountAdminFacade $accounts, ?string $id = null): JsonResponse
    {
        $canEdit = $this->isGranted('ROLE_SUPER_ADMIN');
        if ('links' === $id) {
            $report = $accounts->links();
            if ($canEdit) {
                $request->getSession()->set('link_preview', $report['snapshot']);
            }

            return $this->json($report + ['canEdit' => $canEdit]);
        }
        if (null !== $id) {
            $data = Uuid::isValid($id) ? $registry->card($id) : null;
            if (null === $data) {
                throw $this->createNotFoundException();
            }
        } else {
            $q = trim($request->query->getString('q'));
            $data = $registry->page(mb_substr($q, 0, 100), $request->query->getString('tab'), max(1, min(100000, $request->query->getInt('page', 1))));
        }

        return $this->json($data + ['canEdit' => $canEdit]);
    }
}
