<?php

declare(strict_types=1);

namespace App\Billing\Controller\Admin;

use App\Billing\Application\SaveTariffFeaturesAction;
use App\Billing\Enum\TariffFeature;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * POST /admin/billing/tariffs — сохранить функции тарифов.
 */
#[Route('/admin/billing/tariffs', name: 'admin_billing_tariffs_save', methods: ['POST'])]
#[IsGranted('ROLE_ADMIN')]
final class SaveTariffFeaturesController extends AbstractController
{
    public function __construct(private readonly SaveTariffFeaturesAction $save)
    {
    }

    public function __invoke(Request $request): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('billing_tariff_features', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Неверный CSRF-токен.');
        }

        // Незнакомые тарифы и функции отбрасываются: их нет на странице.
        $features = [];
        foreach ($request->request->all('features') as $tariff => $values) {
            $features[(string) $tariff] = array_values(array_filter(array_map(
                static fn (mixed $value): ?TariffFeature => \is_string($value) ? TariffFeature::tryFrom($value) : null,
                \is_array($values) ? $values : [],
            )));
        }
        ($this->save)($features);
        $this->addFlash('success', 'Функции тарифов сохранены.');

        return $this->redirectToRoute('admin_billing_tariffs');
    }
}
