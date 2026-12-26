<?php

declare(strict_types=1);

namespace App\OneC\Controller;

use App\Company\Security\ModuleAccess;
use App\OneC\Entity\OneCConnection;
use App\OneC\Exception\ConnectionNotFoundException;
use App\OneC\Infrastructure\Repository\OneCConnectionRepository;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Оболочка острова «Документы 1С»; счета и выписки остров берёт из `/api/onec/connections/{id}/…`. */
#[IsGranted(ModuleAccess::FINANCE_READ)]
final class ConnectionDataController extends AbstractController
{
    #[Route('/onec/connections/{id}/data', name: 'onec_data', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function __invoke(string $id, ActiveCompanyService $activeCompany, OneCConnectionRepository $connections): Response
    {
        $company = (string) $activeCompany->getActiveCompany()->getId();
        try {
            $connection = $connections->getForCompany($id, $company);
        } catch (ConnectionNotFoundException) {
            throw $this->createNotFoundException();
        }
        $periods = $connections->lastPeriods($connection);

        return $this->render('onec/data.html.twig', ['name' => $connection->name, 'props' => [
            'connectionId' => $connection->id,
            'connections' => array_map(static fn (OneCConnection $item): array => ['id' => $item->id, 'name' => $item->name, 'disabled' => 'disabled' === $item->status], $connections->listForCompany($company)),
            'lastSuccessAt' => $connection->lastSuccessAt?->format('d.m.Y H:i'),
            'lastPeriods' => ['invoices' => $periods['invoices'] ?? null, 'statements' => $periods['bank_statements'] ?? null],
        ]], new Response(headers: ['Cache-Control' => 'private, no-store']));
    }
}
