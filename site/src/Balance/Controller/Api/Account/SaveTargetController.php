<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Account;

use App\Balance\Api\Request\TargetRequest;
use App\Balance\Application\BalanceLedgerService;
use App\Balance\Domain\Policy\LedgerAmount;
use App\Balance\Exception\BalanceLedgerException;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/api/balance/accounts/{id}/target', name: 'api_balance_account_target_save', methods: ['POST'])]
final readonly class SaveTargetController
{
    public function __construct(private ActiveCompanyService $activeCompany, private BalanceAccess $access, private LedgerQuery $query, private BalanceLedgerService $ledger)
    {
    }

    #[OA\Post(summary: 'Установить остаток, суммы в минорных единицах', tags: ['Balance'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: TargetRequest::class)))]
    #[OA\Response(response: 200, description: 'Идентификатор корректировки')]
    #[OA\Response(response: 409, description: 'Версия изменилась или ключ занят')]
    #[OA\Response(response: 422, description: 'Ошибка расчёта или проведения')]
    public function __invoke(string $id, #[MapRequestPayload] TargetRequest $request): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $actor = $this->access->actor($companyId, 'prepare');
        if ($request->post) {
            $this->access->actor($companyId, 'post');
        }
        $id = (string) $this->query->account($companyId, $id)['id'];
        $book = $this->query->book($companyId);
        if (!$book || !$book['initialized']) {
            throw new BalanceLedgerException('Сначала проведите начальные остатки.');
        }
        if ((null === $request->documentId) !== (null === $request->documentVersion)) {
            throw new BalanceLedgerException('Укажите документ и его версию.');
        }
        $currency = (string) $book['currency'];
        $lines = [];
        foreach ($request->lines as $line) {
            $lines[] = ['accountId' => $line->accountId, 'direction' => $line->direction, 'amount' => LedgerAmount::decimal($line->amount, $currency)];
        }
        $save = $request->post ? $this->ledger->postTargetCorrection(...) : $this->ledger->prepareTargetCorrection(...);
        $saved = $save($companyId, $actor, $request->requestKey, $id, $request->date, LedgerAmount::decimal($request->target, $currency), $request->reason, $request->journalVersion, $lines, $request->documentId, $request->documentVersion);

        return new JsonResponse(['id' => $saved]);
    }
}
