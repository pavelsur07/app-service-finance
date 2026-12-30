<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transfer;

use App\Cash\Api\Request\CashTransferFormRequest;
use App\Cash\Application\DTO\CashTransferFormData;
use App\Cash\Application\DTO\UpdateCashTransferCommand;
use App\Cash\Exception\CashTransferNotFoundException;
use App\Cash\Facade\CashFacade;
use App\Cash\Http\CashAutoRulePage;
use App\Cash\Http\CashTransferPage;
use App\Cash\Repository\Transfer\CashTransferRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Правка перевода: обе операции меняются вместе. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/transfers/{id}', name: 'api_cash_transfer_update', requirements: ['id' => Requirement::UUID], methods: ['PUT'])]
final class CashTransferUpdateApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransferRepository $transfers,
        private readonly CashTransferPage $page,
        private readonly CashFacade $cash,
        private readonly AuditContextProvider $audit,
    ) {
    }

    #[OA\Put(summary: 'Изменить перевод', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashTransferFormRequest::class)))]
    #[OA\Response(response: 204, description: 'Сохранён; повтор той же правки ничего не меняет')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 404, description: 'Нет такого перевода у компании')]
    #[OA\Response(response: 409, description: 'cash_transfer_changed — перевод изменили после открытия формы')]
    #[OA\Response(response: 422, description: 'validation_failed — ошибки полей в fields; domain_rule_violated — удалённый перевод, счета, суммы, валюты, закрытый период')]
    public function __invoke(string $id, #[MapRequestPayload(serializationContext: CashTransferFormRequest::REQUIRE_ALL, validationFailedStatusCode: 422)] CashTransferFormRequest $request): Response
    {
        $company = $this->companyService->getActiveCompany();
        $companyId = (string) $company->getId();
        $transfer = $this->transfers->findOneDetailedByIdAndCompanyId($id, $companyId) ?? throw new CashTransferNotFoundException();
        $blocked = CashTransferPage::editBlockedReason($transfer);
        if (null !== $blocked) {
            throw new \DomainException($blocked);
        }
        $data = CashTransferFormData::fromTransfer($transfer);
        $form = $this->page->form($company, $data);
        $form->submit($request->formData());
        if (!$form->isValid()) {
            return CashAutoRulePage::formErrorResponse($form);
        }
        $this->cash->updateTransfer(new UpdateCashTransferCommand(
            $companyId,
            $id,
            (string) $data->sourceAccount?->getId(),
            (string) $data->targetAccount?->getId(),
            $data->normalizedSourceAmount(),
            $data->normalizedTargetAmount(),
            $data->requiredOccurredAt(),
            (string) $request->version,
            $data->description,
            $this->audit->getActorUserId(),
        ));

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
