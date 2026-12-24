<?php

declare(strict_types=1);

namespace App\Admin\Controller\Api\Users;

use App\Admin\Application\AdminUsersView;
use App\Admin\Application\CreateAccountAction;
use App\Admin\Form\AdminAccountCreateType;
use App\Company\Entity\User;
use App\Company\Enum\BusinessProfile;
use App\Shared\Security\Spa\SpaCsrf;
use App\Shared\Security\Spa\SpaJsonInput;
use App\Shared\Security\Spa\SpaProblem;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class CreateUserAccountController extends AbstractController
{
    #[Route('/api/admin/v1/users', name: 'spa_admin_users_create', methods: ['POST'])]
    public function __invoke(Request $request, SpaCsrf $csrf, CreateAccountAction $create, AdminUsersView $view): JsonResponse
    {
        $csrf->validate($request, 'account_create');
        $actor = $this->getUser();
        \assert($actor instanceof User);
        $input = SpaJsonInput::read($request);
        $account = new User(Uuid::uuid7()->toString());
        $form = $this->createForm(AdminAccountCreateType::class, $account, ['csrf_protection' => false]);
        $fields = [];
        $values = [];
        foreach (['email' => 'email', 'password' => 'plainPassword', 'companyName' => 'companyName', 'businessProfile' => 'businessProfile'] as $field => $formField) {
            if (!\is_string($input[$field] ?? null)) {
                $fields[$field] = 'Укажите значение.';
                continue;
            }
            $values[$formField] = $input[$field];
        }
        if (isset($values['email']) && mb_strlen(User::normalizeEmail($values['email'])) > 180) {
            $fields['email'] = 'Email — не длиннее 180 символов.';
        }
        if (\array_key_exists('modules', $input)) {
            if (!\is_array($input['modules']) || !array_is_list($input['modules']) || !array_all($input['modules'], static fn (mixed $code): bool => is_string($code))) {
                $fields['modules'] = 'Укажите список модулей.';
            } else {
                $values['modules'] = $input['modules'];
            }
        }
        $form->submit($values);
        if (!$form->isValid() || [] !== $fields) {
            foreach ($form->getErrors(true) as $error) {
                $name = $error->getOrigin()?->getName() ?? '';
                if ('plainPassword' === $name) {
                    $name = 'password';
                }
                if (\in_array($name, ['email', 'password', 'companyName', 'businessProfile', 'modules'], true)) {
                    $fields[$name] ??= $error->getMessage();
                }
            }
            if (isset($fields['email']) && 'There is already an account with this email' === $fields['email']) {
                $fields['email'] = 'Этот email уже занят.';
            }

            return SpaProblem::response(422, 'validation_failed', 'Проверьте поля формы.', $fields);
        }

        $profile = $form->get('businessProfile')->getData();
        \assert($profile instanceof BusinessProfile);
        try {
            $company = $create($account, (string) $form->get('plainPassword')->getData(), (string) $form->get('companyName')->getData(), $profile, $form->get('modules')->getData(), (string) $actor->getId());
        } catch (UniqueConstraintViolationException $error) {
            if (!str_contains(strtolower($error->getMessage()), 'uniq_identifier_email')) {
                throw $error;
            }

            return SpaProblem::response(422, 'validation_failed', 'Проверьте поля формы.', ['email' => 'Этот email уже занят.']);
        }
        $owner = $company->getUser();
        \assert($owner instanceof User);

        return $this->json($view->card($owner, $actor), Response::HTTP_CREATED);
    }
}
