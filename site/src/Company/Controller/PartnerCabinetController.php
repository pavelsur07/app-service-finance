<?php

declare(strict_types=1);

namespace App\Company\Controller;

use App\Company\Application\PartnerAccessAction;
use App\Company\Application\Query\PartnerCabinetQuery;
use App\Company\Entity\User;
use App\Company\Facade\PartnerAccessFacade;
use App\Company\Security\AccessLevel;
use App\Company\Security\PublicAccess;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[PublicAccess]
#[IsGranted('ROLE_USER')]
final class PartnerCabinetController extends AbstractController
{
    #[Route('/partners', name: 'partner_cabinet', methods: ['GET'])]
    #[Route('/partners/{operation}', name: 'partner_manage', methods: ['POST'])]
    public function __invoke(Request $request, PartnerAccessFacade $access, PartnerAccessAction $action, PartnerCabinetQuery $query, string $operation = ''): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User || !$access->enabled) {
            throw $this->createAccessDeniedException();
        }
        $id = (string) $user->getId();
        $session = $request->getSession();
        if ('' === $operation) {
            $data = $query($id, mb_substr($request->query->getString('q'), 0, 100), max(1, min(100000, $request->query->getInt('page', 1))));

            $preview = $query->preview((string) $session->get('partner_pending'), (string) $user->getEmail());
            $response = $this->render('company/partners.html.twig', $data + ['invite' => $session->remove('partner_invite'), 'preview' => $preview, 'consent' => 'partner_accept'.hash('sha256', (string) $session->get('partner_pending'))]);
            $response->headers->set('Cache-Control', 'private, no-store');

            return $response;
        }
        $input = $request->request;
        if (!$this->isCsrfTokenValid('partner_'.$operation.('accept' === $operation ? hash('sha256', (string) $session->get('partner_pending')) : ''), $input->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $scope = $input->getString('scope');
        $employee = $input->getString('employee');
        $company = $input->getString('company');
        foreach ([$scope, $employee, $company] as $value) {
            if ('' !== $value && !Uuid::isValid($value)) {
                throw $this->createAccessDeniedException();
            }
        }
        switch ($operation) {
            case 'invite':
                $session->set('partner_invite', $action->invite($id, $input->getString('kind'), $input->getString('email')));
                break;
            case 'preview':
                $token = trim($input->getString('token'));
                if (!$query->preview($token, (string) $user->getEmail())) {
                    throw $this->createAccessDeniedException();
                }
                $session->set('partner_pending', $token);
                break;
            case 'accept':
                $permissions = [];
                foreach ($input->all('permissions') as $key => $value) {
                    if ('none' !== $value && \is_string($value) && \is_string($key)) {
                        $permissions[$key] = $value;
                    }
                }
                $date = $input->getString('until');
                $until = '' === $date ? null : \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
                if (false === $until || (null !== $until && $date !== $until->format('Y-m-d'))) {
                    throw $this->createAccessDeniedException();
                }
                $action->accept($user, (string) $session->remove('partner_pending'), $permissions, $until?->modify('+1 day'));
                break;
            case 'assign':
                if ('' === $employee || '' === $scope) {
                    throw $this->createAccessDeniedException();
                }
                $action->assign($id, $scope, $employee, $input->getString('permission'));
                break;
            case 'restrict':
                if ('' === $scope) {
                    throw $this->createAccessDeniedException();
                }
                $action->restrict($id, $scope, $input->getString('permission'));
                break;
            case 'dismiss':
                if ('' === $employee) {
                    throw $this->createAccessDeniedException();
                }
                $action->dismiss($id, $employee);
                break;
            case 'select':
                if ('' === $company || '' === $scope || AccessLevel::NONE === $access->level($id, $company, $scope)) {
                    throw $this->createAccessDeniedException();
                }
                $session->set('partner_selection', [$id, $company, $scope]);
                $session->set('partner_nonce', bin2hex(random_bytes(16)));

                return $this->redirectToRoute('partner_cash', ['companyId' => $company, 'scopeId' => $scope]);
            default:
                $consent = $input->getString('consent');
                if (!Uuid::isValid($consent)) {
                    throw $this->createAccessDeniedException();
                }
                $action->revoke($id, $operation, $consent);
        }

        return $this->redirectToRoute('partner_cabinet');
    }
}
