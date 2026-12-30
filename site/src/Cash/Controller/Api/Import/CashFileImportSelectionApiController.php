<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Import;

use App\Cash\Api\Request\CashFileImportSelectionRequest;
use App\Cash\Application\Service\Import\File\CashFileDescriptionPlan;
use App\Cash\Exception\CashFileImportSelectionException;
use App\Cash\Http\CashFileImportPage;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Выбор обновлений описаний: отметки экрана, все доступные или ни одного. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/import/file/preview/selection', name: 'api_cash_import_file_selection', methods: ['POST'])]
final class CashFileImportSelectionApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashFileImportPage $page,
        private readonly CashFileDescriptionPlan $plans,
    ) {
    }

    #[OA\Post(summary: 'Выбрать обновления описаний', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashFileImportSelectionRequest::class)))]
    #[OA\Response(response: 200, description: 'Выбрано во всём файле', content: new OA\JsonContent(required: ['selected_count'], properties: [
        new OA\Property(property: 'selected_count', type: 'integer'),
    ]))]
    #[OA\Response(response: 403, description: 'Нет права записи, неверный X-CSRF-Token или строка, которую нельзя обновить')]
    #[OA\Response(response: 409, description: 'cash_import_lost, cash_import_mapping_required, cash_import_started, cash_import_changed — на какой шаг вернуться')]
    #[OA\Response(response: 422, description: 'validation_failed')]
    public function __invoke(Request $request, #[MapRequestPayload(validationFailedStatusCode: 422)] CashFileImportSelectionRequest $input): JsonResponse
    {
        $session = $request->getSession();
        ['plan' => $plan, 'payload' => $payload] = $this->page->plan($session, $this->companyService->getActiveCompany(), $this->getUser(), $input->planId);
        $current = is_array($payload['selected_descriptions'] ?? null) ? $payload['selected_descriptions'] : [];
        try {
            $selection = $this->plans->selectDescriptions($plan, $current, 'page' === $input->operation ? '' : $input->operation, $input->visible, $input->selected);
        } catch (CashFileImportSelectionException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        }
        $session->set(CashFileImportPage::SESSION_KEY, ['selected_descriptions' => $selection] + $payload);

        return $this->json(['selected_count' => count($selection)]);
    }
}
