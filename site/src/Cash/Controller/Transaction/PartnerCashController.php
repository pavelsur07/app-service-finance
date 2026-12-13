<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Api\Request\CashTransactionListRequest;
use App\Cash\Application\AddPartnerTransactionAction;
use App\Cash\Application\DTO\CashTransactionDTO;
use App\Cash\Form\Transaction\CashTransactionType;
use App\Cash\Infrastructure\Query\CashTransactionListQuery;
use App\Company\Entity\User;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class PartnerCashController extends AbstractController
{
    #[Route('/partners/cash/{companyId}/{scopeId}', name: 'partner_cash', methods: ['GET', 'POST'])]
    public function __invoke(Request $request, string $scopeId, ActiveCompanyService $active, CashTransactionListQuery $list, AddPartnerTransactionAction $add): Response
    {
        $company = $active->getActiveCompany();
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }
        if ($request->isMethod('POST')) {
            $this->denyAccessUnlessGranted(ModuleAccess::FINANCE_WRITE);
        }
        $form = null;
        if ($this->isGranted(ModuleAccess::FINANCE_WRITE)) {
            $dto = new CashTransactionDTO();
            $dto->occurredAt = new \DateTimeImmutable('today');
            $dto->idempotencyKey = Uuid::uuid7()->toString();
            $form = $this->createForm(CashTransactionType::class, $dto, [
                'company' => $company,
                'local_choices' => true,
                'idempotency_key' => true,
                'csrf_token_id' => 'partner_cash_'.$scopeId.'_'.$request->getSession()->get('partner_nonce'),
            ]);
            $form->handleRequest($request);
            if ($form->isSubmitted() && null === $form->get('idempotencyKey')->getData()) {
                $form->addError(new FormError('Обновите форму перед сохранением.'));
            }
            if ($form->isSubmitted() && $form->isValid()) {
                try {
                    $add($dto, (string) $user->getId(), $scopeId);

                    return $this->redirectToRoute('partner_cash', ['companyId' => $company->getId(), 'scopeId' => $scopeId]);
                } catch (\DomainException $error) {
                    $form->addError(new FormError($error->getMessage()));
                }
            }
        }

        return $this->render('transaction/partner.html.twig', [
            'company' => $company,
            'form' => $form?->createView(),
            'result' => $list->page($company, new CashTransactionListRequest(page: max(1, min(100000, $request->query->getInt('page', 1)))))->toArray(),
        ], new Response(status: $request->isMethod('POST') ? 422 : 200));
    }
}
