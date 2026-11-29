<?php

declare(strict_types=1);

namespace App\Admin\Controller\Api\Users;

use App\Admin\Application\AdminUsersView;
use App\Admin\Application\ChangeUserRoleAction;
use App\Admin\Infrastructure\Query\UserAdminQuery;
use App\Company\Entity\User;
use App\Shared\Security\Spa\SpaCsrf;
use App\Shared\Security\Spa\SpaJsonInput;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_SUPER_ADMIN')]
final class UpdateUserRoleController extends AbstractController
{
    #[Route('/api/admin/v1/users/{id}/role', name: 'spa_admin_users_role', methods: ['PUT'])]
    public function __invoke(string $id, Request $request, SpaCsrf $csrf, UserAdminQuery $users, ChangeUserRoleAction $change, AdminUsersView $view): JsonResponse
    {
        $csrf->validate($request, 'user_role');
        $actor = $this->getUser();
        \assert($actor instanceof User);
        $target = $users->findForAdministration($id) ?? throw $this->createNotFoundException();
        $change->assertAllowed($actor, $target);
        $data = SpaJsonInput::read($request);
        $role = $data['role'] ?? null;
        if (!\array_key_exists('role', $data) || (null !== $role && (!\is_string($role) || !isset(ChangeUserRoleAction::LABELS[$role])))) {
            throw new UnprocessableEntityHttpException();
        }
        $change($actor, $target, $role);

        return $this->json($view->card($target, $actor));
    }
}
