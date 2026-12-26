<?php

declare(strict_types=1);

namespace App\OneC\Controller;

use App\Company\Security\ModuleAccess;
use App\OneC\Exception\ConnectionNotFoundException;
use App\OneC\Infrastructure\Repository\OneCConnectionRepository;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Вход в документы 1С из меню и смена подключения: ведёт на экран данных выбранной базы. */
#[IsGranted(ModuleAccess::FINANCE_READ)]
final class DocumentsController extends AbstractController
{
    #[Route('/onec/documents', name: 'onec_documents', methods: ['GET'])]
    public function __invoke(Request $request, ActiveCompanyService $activeCompany, OneCConnectionRepository $connections): Response
    {
        $company = (string) $activeCompany->getActiveCompany()->getId();
        $query = $request->query;
        try {
            $connection = $query->has('connection')
                ? $connections->getForCompany($query->getString('connection'), $company)
                : $connections->findFreshestForCompany($company);
        } catch (ConnectionNotFoundException) {
            throw $this->createNotFoundException();
        }
        if (null === $connection) {
            return $this->render('onec/documents_empty.html.twig');
        }

        return $this->redirectToRoute('onec_data', ['id' => $connection->id] + ('statements' === $query->getString('tab') ? ['tab' => 'statements'] : []));
    }
}
