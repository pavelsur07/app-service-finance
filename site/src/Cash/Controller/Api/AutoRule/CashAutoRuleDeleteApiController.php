<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\AutoRule;

use App\Cash\Application\AutoRule\DeleteCashTransactionAutoRuleAction;
use App\Cash\Exception\CashAutoRuleNotFoundException;
use App\Cash\Repository\Transaction\CashTransactionAutoRuleRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Удалить правило с условиями; удаление пишется в аудит. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/auto-rules/{id}', name: 'api_cash_auto_rule_delete', requirements: ['id' => Requirement::UUID], methods: ['DELETE'])]
final class CashAutoRuleDeleteApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransactionAutoRuleRepository $rules,
        private readonly DeleteCashTransactionAutoRuleAction $delete,
        private readonly AuditContextProvider $audit,
    ) {
    }

    #[OA\Delete(summary: 'Удалить автоправило', tags: ['Cash'])]
    #[OA\Response(response: 204, description: 'Удалено')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 404, description: 'Нет такого правила у компании (в том числе уже удалено)')]
    public function __invoke(string $id): Response
    {
        $rule = $this->rules->findOneByIdAndCompanyId($id, (string) $this->companyService->getActiveCompany()->getId())
            ?? throw new CashAutoRuleNotFoundException();
        ($this->delete)($rule, $this->audit->getActorUserId());

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
