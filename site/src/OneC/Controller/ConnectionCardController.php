<?php

declare(strict_types=1);

namespace App\OneC\Controller;

use App\Company\Security\ModuleAccess;
use App\OneC\Exception\ConnectionNotFoundException;
use App\OneC\Infrastructure\Http\OneCApiCsrfListener;
use App\OneC\Infrastructure\Repository\OneCConnectionRepository;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Оболочка острова «Подключение 1С»; данные и действия — `/api/onec/connections/{id}`. */
#[IsGranted(ModuleAccess::FINANCE_READ)]
final class ConnectionCardController extends AbstractController
{
    #[Route('/onec/connections/{id}', name: 'onec_connection_card', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function __invoke(string $id, ActiveCompanyService $activeCompany, OneCConnectionRepository $connections, CsrfTokenManagerInterface $csrf): Response
    {
        try {
            $connection = $connections->getForCompany($id, (string) $activeCompany->getActiveCompany()->getId());
        } catch (ConnectionNotFoundException) {
            throw $this->createNotFoundException();
        }

        return $this->render('onec/card.html.twig', ['props' => [
            'connectionId' => $connection->id,
            'name' => $connection->name,
            'canWrite' => $this->isGranted(ModuleAccess::FINANCE_WRITE),
            'csrfToken' => $csrf->getToken(OneCApiCsrfListener::TOKEN_ID)->getValue(),
        ]], new Response(headers: ['Cache-Control' => 'private, no-store']));
    }
}
