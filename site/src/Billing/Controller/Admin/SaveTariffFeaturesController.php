<?php

declare(strict_types=1);

namespace App\Billing\Controller\Admin;

use App\Billing\Application\SaveTariffFeaturesAction;
use App\Billing\Enum\TariffCode;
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

        $features = [];
        foreach ($request->request->all('features') as $tariff => $values) {
            $known = array_map(static fn (mixed $value): ?TariffFeature => \is_string($value) ? TariffFeature::tryFrom($value) : null, \is_array($values) ? $values : [null]);
            if (null === TariffCode::tryFrom((string) $tariff) || \in_array(null, $known, true)) {
                // Отсутствие тарифа в запросе значит «функций нет»: чужой запрос выключил бы их у всех.
                $this->addFlash('danger', 'Форма устарела. Обновите страницу.');

                return $this->redirectToRoute('admin_billing_tariffs');
            }
            $features[(string) $tariff] = array_values(array_filter($known));
        }
        ($this->save)($features);
        $this->addFlash('success', 'Функции тарифов сохранены.');

        return $this->redirectToRoute('admin_billing_tariffs');
    }
}
