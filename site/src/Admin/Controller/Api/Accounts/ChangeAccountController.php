<?php

declare(strict_types=1);

namespace App\Admin\Controller\Api\Accounts;

use App\Admin\Infrastructure\Query\AccountRegistryQuery;
use App\Company\Entity\User;
use App\Company\Facade\AccountAdminFacade;
use App\Shared\Security\Spa\SpaCsrf;
use App\Shared\Security\Spa\SpaHttpException;
use App\Shared\Security\Spa\SpaJsonInput;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_SUPER_ADMIN')]
final class ChangeAccountController extends AbstractController
{
    #[Route('/api/admin/v1/accounts/{id}', name: 'spa_admin_account_change', methods: ['PUT'])]
    public function __invoke(string $id, Request $request, SpaCsrf $csrf, AccountAdminFacade $accounts, AccountRegistryQuery $registry): JsonResponse
    {
        $csrf->validate($request, 'account_manage');
        $actor = $this->getUser();
        \assert($actor instanceof User);
        $input = SpaJsonInput::read($request);
        if ('links' === $id) {
            $snapshot = $input['snapshot'] ?? null;
            $count = $input['count'] ?? null;
            if (true !== ($input['confirm'] ?? null) || !is_string($snapshot) || !is_int($count) || $count < 1) {
                throw new UnprocessableEntityHttpException();
            }
            if ($request->getSession()->remove('link_preview') !== $snapshot || null === ($changed = $accounts->link($count, $snapshot, (string) $actor->getId()))) {
                throw new SpaHttpException(409, 'preview_changed', 'Состав компаний изменился. Повторите проверку.');
            }

            return $this->json($accounts->links() + ['changed' => $changed, 'canEdit' => true]);
        }
        $name = $input['name'] ?? '';
        $reason = $input['reason'] ?? '';
        $mode = $input['mode'] ?? '';
        $version = $input['version'] ?? null;
        if (!Uuid::isValid($id) || !\is_int($version) || !\in_array($mode, ['enable', 'suspend', 'rename'], true)
            || !\is_string($name) || mb_strlen($name) > 120 || !\is_string($reason) || '' === trim($reason) || mb_strlen($reason) > 500) {
            throw new UnprocessableEntityHttpException();
        }
        if (!$accounts->change($id, $mode, (string) $actor->getId(), $version, '' === trim($name) ? null : trim($name), trim($reason))) {
            throw new SpaHttpException(409, 'account_changed', 'Аккаунт изменился. Откройте карточку заново.');
        }

        return $this->json(($registry->card($id) ?? throw $this->createNotFoundException()) + ['canEdit' => true]);
    }
}
