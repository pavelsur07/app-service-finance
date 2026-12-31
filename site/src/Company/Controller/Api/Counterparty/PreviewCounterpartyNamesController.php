<?php

declare(strict_types=1);

namespace App\Company\Controller\Api\Counterparty;

use App\Company\Api\Response\CounterpartyNormalizePreview;
use App\Company\Application\RefreshCounterpartyDisplayNamesAction;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/counterparties/display-names/normalize', name: 'api_counterparties_normalize_preview', methods: ['GET'])]
final class PreviewCounterpartyNamesController extends AbstractController
{
    /** Сколько строк «было → станет» отдать; счётчики — по всем. */
    private const int SAMPLES = 2000;

    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly RefreshCounterpartyDisplayNamesAction $refresh,
    ) {
    }

    #[OA\Get(summary: 'Нормализация названий: предпросмотр', tags: ['Company'])]
    #[OA\Response(response: 200, description: 'Что изменится; ничего не записано', content: new OA\JsonContent(ref: new Model(type: CounterpartyNormalizePreview::class)))]
    public function __invoke(): JsonResponse
    {
        return $this->json(CounterpartyNormalizePreview::of(($this->refresh)(true, self::SAMPLES, (string) $this->activeCompany->getActiveCompany()->getId()), self::SAMPLES));
    }
}
