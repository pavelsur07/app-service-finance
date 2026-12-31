<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Category;

use App\Cash\Api\Request\CashflowCategoryImportApplyRequest;
use App\Cash\Application\Category\ImportCashflowCategoryTreeAction;
use App\Cash\Exception\InvalidCashImportFileException;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Применение показанного в предпросмотре плана загрузки: повтор того же запроса ничего не дублирует. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/cashflow-categories/import/apply', name: 'api_cash_cashflow_categories_import_apply', methods: ['POST'])]
final class CashflowCategoryImportApplyApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly ImportCashflowCategoryTreeAction $import,
    ) {
    }

    #[OA\Post(summary: 'Применить загрузку дерева статей ДДС', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashflowCategoryImportApplyRequest::class)))]
    #[OA\Response(response: 200, description: 'Сколько статей записано; нули — дерево уже соответствует файлу', content: new OA\JsonContent(required: ['created', 'updated'], properties: [
        new OA\Property(property: 'created', type: 'integer'),
        new OA\Property(property: 'updated', type: 'integer'),
    ]))]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 422, description: 'domain_rule_violated — дерево изменилось после предпросмотра или файл не прошёл проверку; cash_import_file_invalid — данные файла повреждены')]
    public function __invoke(#[MapRequestPayload(validationFailedStatusCode: 422)] CashflowCategoryImportApplyRequest $request): JsonResponse
    {
        try {
            $payload = json_decode($request->payload, true, 32, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new InvalidCashImportFileException('Данные файла повреждены, загрузите его заново.');
        }
        $plan = ($this->import)($this->companyService->getActiveCompany(), $payload, $request->newIds, $request->fingerprint);

        return $this->json(['created' => \count($plan->created()), 'updated' => \count($plan->updated())]);
    }
}
