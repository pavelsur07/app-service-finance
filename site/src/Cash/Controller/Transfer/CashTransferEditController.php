<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transfer;

use App\Cash\Application\DTO\CashTransferFormData;
use App\Cash\Application\DTO\UpdateCashTransferCommand;
use App\Cash\Enum\Accounts\MoneyAccountType;
use App\Cash\Facade\CashFacade;
use App\Cash\Form\Transfer\CashTransferType;
use App\Cash\Repository\Transfer\CashTransferRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/finance/cash-transfers')]
final class CashTransferEditController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransferRepository $repository,
        private readonly CashFacade $cashFacade,
        private readonly AuditContextProvider $auditContextProvider,
    ) {
    }

    #[Route('/{id}/edit', name: 'cash_transfer_edit', requirements: ['id' => Requirement::UUID], methods: ['GET', 'POST'])]
    public function __invoke(string $id, Request $request): Response
    {
        // Один экшен на GET и POST: read покрыт ModuleAccessSubscriber, write гейтим здесь.
        if ($request->isMethod('POST')) {
            $this->denyAccessUnlessGranted(ModuleAccess::FINANCE_WRITE);
        }
        $company = $this->companyService->getActiveCompany();
        $companyId = (string) $company->getId();
        $transfer = $this->repository->findOneDetailedByIdAndCompanyId($id, $companyId) ?? throw $this->createNotFoundException();
        if ($transfer->isDeleted()) {
            $this->addFlash('danger', 'Удалённый перевод редактировать нельзя.');

            return $this->redirectToRoute('cash_transfer_show', ['id' => $id]);
        }
        foreach ([$transfer->getSourceTransaction(), $transfer->getTargetTransaction()] as $leg) {
            $account = $leg->getMoneyAccount();
            // Архивного или крипто-счёта нет в выборе формы: без явной причины
            // пользователь увидел бы пустое поле и непонятную ошибку.
            $reason = match (true) {
                MoneyAccountType::CRYPTO_WALLET === $account->getType() => sprintf('Счёт «%s» — криптокошелёк: переводы ДДС его не поддерживают.', $account->getName()),
                !$account->isActive() => sprintf('Счёт «%s» неактивен: перевод можно изменить после его восстановления.', $account->getName()),
                default => null,
            };
            if (null !== $reason) {
                $this->addFlash('danger', $reason);

                return $this->redirectToRoute('cash_transfer_show', ['id' => $id]);
            }
        }

        $data = CashTransferFormData::fromTransfer($transfer);
        $form = $this->createForm(CashTransferType::class, $data, ['company' => $company, 'edit' => true]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $result = $this->cashFacade->updateTransfer(new UpdateCashTransferCommand(
                    $companyId,
                    $id,
                    (string) $data->sourceAccount?->getId(),
                    (string) $data->targetAccount?->getId(),
                    $data->normalizedSourceAmount(),
                    $data->normalizedTargetAmount(),
                    $data->requiredOccurredAt(),
                    (string) $data->expectedVersion,
                    $data->description,
                    $this->auditContextProvider->getActorUserId(),
                ));
                $this->addFlash('success', $result->changed ? 'Перевод изменён.' : 'Изменений нет.');

                return $this->redirectToRoute('cash_transfer_show', ['id' => $id]);
            } catch (\DomainException $exception) {
                $form->addError(new FormError($exception->getMessage()));
            }
        }

        return $this->render(
            'cash/transfer/edit.html.twig',
            ['form' => $form->createView(), 'transferId' => $id],
            new Response(status: $form->isSubmitted() && !$form->isValid() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK),
        );
    }
}
