<?php

declare(strict_types=1);

namespace App\Admin\Controller\Api\Users;

use App\Admin\Application\AdminUsersView;
use App\Admin\Infrastructure\Query\UserAdminQuery;
use App\Company\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class GetUserController extends AbstractController
{
    #[Route('/api/admin/v1/users/{id}', name: 'spa_admin_users_get', methods: ['GET'])]
    public function __invoke(string $id, UserAdminQuery $users, AdminUsersView $view): JsonResponse
    {
        $actor = $this->getUser();
        \assert($actor instanceof User);

        return $this->json($view->card($users->findForAdministration($id) ?? throw $this->createNotFoundException(), $actor));
    }
}
