<?php

declare(strict_types=1);

namespace App\Company\Controller;

use App\Company\Application\PartnerAccessAction;
use App\Company\Application\Query\PartnerCabinetQuery;
use App\Company\Entity\User;
use App\Company\Facade\PartnerAccessFacade;
use App\Company\Security\AccessLevel;
use App\Company\Security\PartnerSession;
use App\Company\Security\PublicAccess;
use OpenApi\Attributes as OA;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[PublicAccess]
#[IsGranted('ROLE_USER')]
#[OA\Tag(name: 'Partners')]
final class PartnerCabinetController extends AbstractController
{
    public function __construct(private readonly PartnerAccessFacade $access, private readonly PartnerCabinetQuery $query)
    {
    }

    private function actor(): User
    {
        $actor = $this->getUser();
        if (!$actor instanceof User || !$this->access->enabled) {
            throw $this->createAccessDeniedException();
        }

        return $actor;
    }

    #[Route('/partners', name: 'partner_cabinet', methods: ['GET'])]
    public function page(): Response
    {
        $this->actor();

        return $this->render('company/partners.html.twig');
    }

    // Old forms have no contract version. Never replay a stale write.
    #[Route('/partners/{operation}', name: 'partner_previous_form', requirements: ['operation' => 'invite|preview|accept|select|assign|dismiss|restrict|pause|resume|revoke'], methods: ['POST'])]
    public function previous(Request $request, string $operation): Response
    {
        $this->actor();
        $tokenId = 'partner_'.$operation;
        if ('accept' === $operation) {
            $tokenId .= hash('sha256', (string) $request->getSession()->get('partner_pending'));
        }
        if (!$this->isCsrfTokenValid($tokenId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $this->addFlash('warning', 'Форма обновлена. Данные не сохранены. Проверьте права и подтвердите действие заново.');

        return $this->redirectToRoute('partner_cabinet', ['view' => in_array($operation, ['invite', 'select', 'assign', 'dismiss'], true) ? 'overview' : 'owner'], 303);
    }

    #[Route('/api/partners', name: 'partner_data', methods: ['GET'])]
    #[OA\Get(summary: 'Обзор, клиенты, компании, команда, согласия и журнал')]
    #[OA\Response(response: 200, description: 'Доступные компании и права', content: new OA\JsonContent(ref: '#/components/schemas/PartnerOverview'))]
    public function data(Request $request, CsrfTokenManagerInterface $tokens): Response
    {
        $actor = $this->actor();
        $q = $request->query;
        $data = ($this->query)((string) $actor->getId(), PartnerSession::valid($actor, $request->getSession()), mb_substr(trim($q->getString('q')), 0, 100), max(1, min(100000, $q->getInt('page', 1))), $q->getString('filter'), $q->getString('employee'), $q->getString('client'));

        foreach (['assignments', 'companies', 'team'] as $key) {
            $data[$key] = (object) $data[$key];
        }

        return new \Symfony\Component\HttpFoundation\JsonResponse($data + ['csrf' => $tokens->getToken('partner_manage')->getValue()], headers: ['Cache-Control' => 'private, no-store']);
    }

    #[Route('/api/partners/{operation}', name: 'partner_manage', methods: ['POST'])]
    #[OA\Post(summary: 'Подтверждение входа, приглашения, назначения, согласие и выбор компании')]
    #[OA\Parameter(name: 'operation', in: 'path', required: true, schema: new OA\Schema(type: 'string', enum: ['code', 'verify', 'invite', 'cancel', 'preview', 'decline', 'accept', 'acceptInbox', 'declineInbox', 'propose', 'withdraw', 'approve', 'reject', 'assign', 'dismiss', 'select', 'pause', 'resume', 'revoke', 'update', 'terminate', 'request']))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/PartnerCommand'))]
    #[OA\Response(response: 200, description: 'Результат операции', content: new OA\JsonContent(ref: '#/components/schemas/PartnerResult'))]
    #[OA\Response(response: 409, description: 'Версия договора изменилась')]
    public function manage(Request $request, string $operation, PartnerAccessAction $action, PartnerSession $factor): Response
    {
        $user = $this->actor();
        $session = $request->getSession();
        $id = (string) $user->getId();
        if (!$this->isCsrfTokenValid('partner_manage', $request->headers->get('X-CSRF-Token'))) {
            throw $this->createAccessDeniedException();
        }
        $input = $request->getPayload();
        if ($operation !== $input->getString('operation')) {
            throw new UnprocessableEntityHttpException();
        }
        $owner = in_array($operation, ['accept', 'preview', 'decline', 'pause', 'resume', 'revoke', 'update'], true);
        $verifiedOwner = in_array($operation, ['acceptInbox', 'declineInbox', 'propose', 'withdraw'], true);
        if (!$owner && !in_array($operation, ['code', 'verify'], true)
            && (!PartnerSession::valid($user, $session) || (!$verifiedOwner && !$this->query->participant($id)))) {
            throw $this->createAccessDeniedException();
        }
        $result = ['ok' => true];
        switch ($operation) {
            case 'code':
                $factor->challenge($user, $session);
                break;
            case 'verify':
                $factor->verify($user, $session, $input->getString('code'));
                break;
            case 'invite':
                $email = trim($input->getString('email'));
                $suggestion = trim($input->getString('suggestion'));
                if (mb_strlen($suggestion) > 500 || strlen($email) > 255) {
                    throw new UnprocessableEntityHttpException();
                }
                $send = $input->getBoolean('send');
                if ($send) {
                    $factor->reserve('invite:'.$id);
                }
                $token = $action->invite($id, $input->getString('kind'), $email, '' === $suggestion ? null : $suggestion);
                $result = ['token' => $token, 'sent' => false];
                if ($send) {
                    $result['sent'] = $this->notify($factor, $email, 'Приглашение в Ваш Финдир', 'Войдите или зарегистрируйтесь с этим адресом. Приглашение доступно в разделе «Мой аутсорсер» семь дней.', 'owner');
                }
                break;
            case 'approve':
            case 'reject':
            case 'withdraw':
                $action->decide($id, $input->getString('id'), $operation);
                break;
            case 'declineInbox':
                $action->declineInbox($user, $input->getString('digest'));
                break;
            case 'cancel':
                $action->cancel($id, $input->getString('digest'));
                break;
            case 'decline':
                $action->decline($user, trim($input->getString('token')));
                break;
            case 'preview':
                $result = $this->query->preview(trim($input->getString('token')), (string) $user->getEmail()) ?: throw $this->createAccessDeniedException();
                break;
            case 'propose':
            case 'acceptInbox':
            case 'accept':
            case 'update':
                $permissions = [];
                foreach ($input->all('permissions') as $key => $level) {
                    if (!is_string($key) || !is_string($level)) {
                        throw new UnprocessableEntityHttpException();
                    }
                    if ('none' !== $level) {
                        $permissions[$key] = $level;
                    }
                }
                $date = $input->getString('until');
                $until = '' === $date ? null : \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
                if (false === $until || ($until && $date !== $until->format('Y-m-d'))) {
                    throw new UnprocessableEntityHttpException();
                }
                $until = $until?->modify('+1 day');
                if ('propose' === $operation) {
                    $email = User::normalizeEmail(trim($input->getString('email')));
                    if (strlen($email) > 180 || !filter_var($email, \FILTER_VALIDATE_EMAIL)) {
                        throw new UnprocessableEntityHttpException();
                    }
                    $factor->reserve('propose:'.$id);
                    $action->propose($id, $email, $permissions, $until);
                    $result['sent'] = $this->notify($factor, $email, 'Новая заявка клиента', 'Откройте «Мои клиенты», чтобы принять или отклонить заявку.', 'clients');
                } elseif ('acceptInbox' === $operation) {
                    $action->acceptInbox($user, $input->getString('digest'), $permissions, $until);
                } elseif ('accept' === $operation) {
                    $action->accept($user, trim($input->getString('token')), $permissions, $until);
                } else {
                    $action->change($id, $operation, $input->all(), $permissions, $until);
                }
                break;
            case 'assign':
                $action->batch($id, $input->all('changes'));
                break;
            case 'dismiss':
                if (!Uuid::isValid($input->getString('employee'))) {
                    throw new UnprocessableEntityHttpException();
                }
                $action->dismiss($id, $input->getString('employee'));
                break;
            case 'select':
                $scope = $input->getString('scope');
                $company = $input->getString('company');
                if (!Uuid::isValid($company) || !Uuid::isValid($scope) || AccessLevel::NONE === $this->access->level($id, $company, $scope)) {
                    throw $this->createAccessDeniedException();
                }
                $session->set('partner_selection', [$id, $company, $scope]);
                $session->set('partner_nonce', bin2hex(random_bytes(16)));
                $result = ['url' => $this->generateUrl('partner_cash', ['companyId' => $company, 'scopeId' => $scope])];
                break;
            default:
                if ('request' === $operation) {
                    $factor->reserve('request:'.$id);
                }
                $action->change($id, $operation, $input->all(), [], null);
        }

        return $this->json($result, headers: ['Cache-Control' => 'private, no-store']);
    }

    private function notify(PartnerSession $factor, string $email, string $title, string $message, string $view): bool
    {
        try {
            $factor->reserve('notice:'.hash('sha256', User::normalizeEmail($email)));
            $link = $this->generateUrl('partner_cabinet', ['view' => $view], \Symfony\Component\Routing\Generator\UrlGeneratorInterface::ABSOLUTE_URL);
            $factor->send($email, $title, $message, $link);

            return true;
        } catch (\Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException|\Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException) {
            return false;
        }
    }
}
