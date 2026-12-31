<?php

declare(strict_types=1);

namespace App\Company\Controller\Counterparty;

use App\Company\Repository\CounterpartyRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Оболочка острова `counterparties`. */
#[IsGranted(ModuleAccess::FINANCE_READ)]
final class CounterpartyEditController extends AbstractController
{
    #[Route('/counterparties/{id}/edit', name: 'counterparty_edit', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function __invoke(string $id, CounterpartyRepository $counterparties, ActiveCompanyService $activeCompany): Response
    {
        if (null === $counterparties->findOneByIdAndCompany($id, (string) $activeCompany->getActiveCompany()->getId())) {
            throw $this->createNotFoundException();
        }

        return $this->render('counterparty/page.html.twig', ['page' => 'edit', 'title' => 'Редактировать контрагента', 'id' => $id]);
    }
}
