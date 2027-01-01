<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Period;

use App\Balance\Application\BalancePeriodAction;
use App\Balance\Exception\BalanceFieldsException;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/api/balance/periods/{month}/close', name: 'api_balance_periods_close', defaults: ['close' => true], methods: ['POST'])]
#[Route('/api/balance/periods/{month}/reopen', name: 'api_balance_periods_reopen', defaults: ['close' => false], methods: ['POST'])]
final readonly class ChangePeriodController
{
    public function __construct(private ActiveCompanyService $activeCompany, private BalanceAccess $access, private BalancePeriodAction $action)
    {
    }

    #[OA\Post(summary: 'Закрыть или повторно открыть месяц', tags: ['Balance'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(content: new OA\JsonContent(properties: [new OA\Property(property: 'comment', type: 'string'), new OA\Property(property: 'reason', type: 'string')]))]
    #[OA\Response(response: 200, description: 'Число черновиков')]
    #[OA\Response(response: 422, description: 'Не выполнены условия изменения периода')]
    public function __invoke(Request $request, string $month, bool $close): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $actor = $this->access->actor($companyId, $close ? 'manage_periods' : 'reopen_periods');
        $field = $close ? 'comment' : 'reason';
        $reason = $request->getPayload()->all()[$field] ?? '';
        if (!is_string($reason) || (!$close && '' === trim($reason))) {
            throw new BalanceFieldsException([$field => $close ? 'Введите текст комментария.' : 'Укажите основание.']);
        }

        return new JsonResponse(($this->action)($companyId, $actor, $month, $close, $reason));
    }
}
