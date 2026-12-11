<?php

declare(strict_types=1);

namespace App\Billing\Controller\Admin;

use App\Billing\Enum\TariffFeature;
use App\Billing\Repository\TariffRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Настройки тарифов: функции, входящие в каждый тариф.
 *
 * GET /admin/billing/tariffs
 */
#[Route('/admin/billing/tariffs', name: 'admin_billing_tariffs', methods: ['GET'])]
#[IsGranted('ROLE_ADMIN')]
final class TariffFeaturesController extends AbstractController
{
    public function __construct(private readonly TariffRepository $tariffs)
    {
    }

    public function __invoke(): Response
    {
        return $this->render('billing/admin/tariffs.html.twig', [
            'tariffs' => $this->tariffs->findActiveOrdered(),
            'features' => TariffFeature::cases(),
        ]);
    }
}
