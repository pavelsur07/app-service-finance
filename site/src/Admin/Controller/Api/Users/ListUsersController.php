<?php

declare(strict_types=1);

namespace App\Admin\Controller\Api\Users;

use App\Admin\Application\AdminUsersView;
use App\Admin\Application\DTO\AdminUsersFilter;
use App\Company\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class ListUsersController extends AbstractController
{
    #[Route('/api/admin/v1/users', name: 'spa_admin_users_list', methods: ['GET'])]
    public function __invoke(Request $request, AdminUsersView $view): JsonResponse
    {
        $actor = $this->getUser();
        \assert($actor instanceof User);
        $query = $request->query->all();
        $tab = $query['tab'] ?? 'all';
        $search = $query['q'] ?? '';
        $new = $query['new'] ?? '';
        $page = filter_var($query['page'] ?? '1', \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $limit = filter_var($query['perPage'] ?? '20', \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        if (!\in_array($tab, AdminUsersFilter::TABS, true) || !\is_string($search) || !\in_array($new, ['', '1'], true) || false === $page || false === $limit) {
            throw new UnprocessableEntityHttpException();
        }
        $search = trim($search);
        if ('' !== $search && (mb_strlen($search) < 2 || mb_strlen($search) > 100 || str_contains($search, "\0") || !mb_check_encoding($search, 'UTF-8'))) {
            throw new UnprocessableEntityHttpException();
        }

        return $this->json($view->page(new AdminUsersFilter($tab, $search, '1' === $new, $page, $limit), $actor));
    }
}
