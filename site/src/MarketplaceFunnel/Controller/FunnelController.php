<?php

declare(strict_types=1);

namespace App\MarketplaceFunnel\Controller;

use App\Company\Security\ModuleAccess;
use App\MarketplaceFunnel\Api\Request\FunnelRequest;
use App\MarketplaceFunnel\Application\DTO\FunnelReport;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Экран R9 «Воронка» (`docs/tasks/marketplace-funnel`, этап 6): shell React-острова `marketplace-funnel`.
 * Отчёт и xlsx остров берёт с `/api/marketplace-funnel`, параметры адреса разбирает сам.
 */
#[IsGranted(ModuleAccess::MARKETPLACE_READ)]
final class FunnelController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/marketplace/funnel', name: 'marketplace_funnel', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $query = $request->query->all();
        // Прежняя ссылка на файл `?format=xlsx` — на API экспорта с теми же параметрами.
        if ('xlsx' === ($query['format'] ?? null)) {
            unset($query['format'], $query['page']);
            // прежняя страница незнакомые сортировку и направление заменяла на свои по умолчанию, API отвечает 422
            if (!\in_array($query['sort'] ?? null, FunnelRequest::SORTS, true)) {
                unset($query['sort']);
            }
            if (!\in_array($query['dir'] ?? null, ['asc', 'desc'], true)) {
                unset($query['dir']);
            }

            return $this->redirectToRoute('api_marketplace_funnel_export', $query);
        }
        $period = FunnelRequest::defaultPeriod($this->clock->now()->setTime(0, 0));

        return $this->render('marketplace_funnel/index.html.twig', ['props' => [
            'companyId' => $companyId,
            'defaultFrom' => $period['from'],
            'defaultTo' => $period['to'],
            'channelLabels' => FunnelReport::CHANNELS,
            'sourceLabels' => FunnelReport::SOURCES,
            'routes' => [
                'api' => $this->generateUrl('api_marketplace_funnel'),
                'export' => $this->generateUrl('api_marketplace_funnel_export'),
            ],
        ]]);
    }
}
