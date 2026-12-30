<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Import;

use App\Cash\Api\Request\CashBank1CImportCommitRequest;
use App\Cash\Api\Response\CashBank1CImportResultResponse;
use App\Cash\Application\ImportBank1CStatementAction;
use App\Cash\Exception\CashImportStateException;
use App\Cash\Http\Bank1CImportPage;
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

/** Запись операций выписки 1С. При отказе предпросмотр остаётся: импорт можно повторить. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/import/bank1c/commit', name: 'api_cash_import_bank1c_commit', methods: ['POST'])]
final class CashBank1CImportCommitApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly Bank1CImportPage $page,
        private readonly CashFileImportPage $filePage,
        private readonly ImportBank1CStatementAction $importStatement,
    ) {
    }

    #[OA\Post(summary: 'Импортировать выписку 1С', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashBank1CImportCommitRequest::class)))]
    #[OA\Response(response: 200, description: 'Итог импорта', content: new OA\JsonContent(ref: new Model(type: CashBank1CImportResultResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 409, description: 'cash_import_lost; cash_import_changed — в сессии другая выписка')]
    #[OA\Response(response: 422, description: 'domain_rule_violated — в счёт уже идёт импорт, закрытый период')]
    public function __invoke(Request $request, #[MapRequestPayload(validationFailedStatusCode: 422)] CashBank1CImportCommitRequest $input): JsonResponse
    {
        $session = $request->getSession();
        $state = $this->page->state($session, $this->companyService->getActiveCompany());
        if (!hash_equals($this->page->previewId($state), $input->previewId)) {
            throw CashImportStateException::changed();
        }
        $payload = $state->payload;
        $text = static fn (string $key): ?string => is_string($payload[$key] ?? null) ? $payload[$key] : null;
        $user = $this->filePage->actorId($this->getUser());
        $result = ($this->importStatement)($state->account->getCompany(), array_values(is_array($payload['preview'] ?? null) ? $payload['preview'] : []), $state->account, $input->overwriteDuplicates, $user, $text('file_name'), [
            'user' => $user,
            'file' => $text('file_name'),
            'statement_account' => $text('statement_account'),
            'date_start' => $text('statement_period_start'),
            'date_end' => $text('statement_period_end'),
        ]);
        $session->remove(Bank1CImportPage::SESSION_KEY);

        return $this->json((new CashBank1CImportResultResponse($result['importLog'], $state->account->getName(), $result['summary']))->toArray(), context: CashFileImportPage::JSON);
    }
}
