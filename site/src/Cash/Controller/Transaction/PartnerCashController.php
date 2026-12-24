<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Api\Request\CashTransactionListRequest;
use App\Cash\Application\AddPartnerTransactionAction;
use App\Cash\Application\DTO\CashTransactionDTO;
use App\Cash\Application\Service\Category\CashflowCategoryTreeBuilder;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Form\Transaction\CashTransactionType;
use App\Cash\Infrastructure\Query\CashTransactionListQuery;
use App\Company\Entity\User;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class PartnerCashController extends AbstractController
{
    #[Route('/partners/cash/{companyId}/{scopeId}', name: 'partner_cash', methods: ['GET', 'POST'])]
    public function page(ActiveCompanyService $active, Request $request, string $scopeId): Response
    {
        $company = $active->getActiveCompany();
        if ($request->isMethod('POST')) {
            $this->denyAccessUnlessGranted(ModuleAccess::FINANCE_WRITE);
            $token = $request->request->all('cash_transaction')['_token'] ?? null;
            if (!is_string($token) || !$this->isCsrfTokenValid('partner_cash_'.$scopeId.'_'.$request->getSession()->get('partner_nonce'), $token)) {
                throw $this->createAccessDeniedException();
            }
            $this->addFlash('warning', 'Форма обновлена. Операция не сохранена. Проверьте данные и повторите ввод.');

            return $this->redirectToRoute('partner_cash', ['companyId' => $company->getId(), 'scopeId' => $scopeId], 303);
        }

        return $this->render('transaction/partner.html.twig');
    }

    #[Route('/api/partners/cash/{companyId}/{scopeId}', name: 'partner_cash_api', methods: ['GET', 'POST'])]
    #[OA\Get(summary: 'ДДС выбранной компании партнёра', responses: [new OA\Response(response: 200, description: 'Операции', content: new OA\JsonContent(ref: '#/components/schemas/PartnerCash'))])]
    #[OA\Post(summary: 'Ввод ДДС', requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/PartnerCashInput')), responses: [
        new OA\Response(response: 200, description: 'Сохранено', content: new OA\JsonContent(properties: [new OA\Property(property: 'saved', type: 'boolean')])),
        new OA\Response(response: 409, description: 'Операция с этим ключом уже записана с другими данными', content: new OA\JsonContent(properties: [new OA\Property(property: 'error', type: 'object', properties: [new OA\Property(property: 'code', type: 'string'), new OA\Property(property: 'message', type: 'string')])])),
        new OA\Response(response: 422, description: 'Ошибка заполнения или периода', content: new OA\JsonContent(properties: [new OA\Property(property: 'error', type: 'object', properties: [new OA\Property(property: 'code', type: 'string'), new OA\Property(property: 'message', type: 'string')])]))])]
    public function __invoke(Request $request, string $scopeId, ActiveCompanyService $active, CashTransactionListQuery $list, AddPartnerTransactionAction $add, \App\Company\Facade\PartnerAccessFacade $partners): Response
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
            if ($request->isMethod('POST')) {
                $token = $request->headers->get('X-CSRF-Token');
                if (!$this->isCsrfTokenValid('partner_cash_'.$scopeId.'_'.$request->getSession()->get('partner_nonce'), $token)) {
                    throw $this->createAccessDeniedException();
                }
                $input = $request->getPayload();
                if (!Uuid::isValid($input->getString('idempotencyKey')) || !in_array($input->getString('direction'), ['0', '1'], true) || '' === $input->getString('occurredAt') || $input->has('currency')) {
                    return $this->json(['error' => ['code' => 'validation_failed', 'message' => 'Проверьте реквизиты операции.']], 422);
                }
                $form->submit(['_token' => $token] + $input->all());
                if (!$form->isValid()) {
                    return $this->json(['error' => ['code' => 'validation_failed', 'message' => 'Проверьте реквизиты операции.']], 422);
                }
                $category = $form->get('cashflowCategory')->getData();
                if ($category instanceof CashflowCategory && !in_array(CashflowCategoryTreeBuilder::flow($category), ['both', CashDirection::INFLOW === $dto->direction ? 'in' : 'out'], true)) {
                    return $this->json(['error' => ['code' => 'category_direction', 'message' => 'Статья не подходит для направления операции.']], 422);
                }
                try {
                    $add($dto, (string) $user->getId(), $scopeId);

                    return $this->json(['saved' => true]);
                } catch (\DomainException $error) {
                    return $this->json(['error' => ['code' => 'operation_rejected', 'message' => $error->getMessage()]], 422);
                }
            }
        }
        $fields = null;
        if ($form) {
            $view = $form->createView();
            $fields = ['csrf' => $view->children['_token']->vars['value'], 'key' => $view->children['idempotencyKey']->vars['value'], 'date' => $view->children['occurredAt']->vars['value']];
            foreach (['direction', 'moneyAccount', 'cashflowCategory', 'projectDirection', 'responsibilityCenterId', 'counterpartyId'] as $name) {
                $fields[$name] = [];
                foreach ($view->children[$name]->vars['choices'] as $choice) {
                    $flow = match (true) {
                        $choice->data instanceof CashflowCategory => CashflowCategoryTreeBuilder::flow($choice->data),
                        $choice->data instanceof CashDirection => CashDirection::INFLOW === $choice->data ? 'in' : 'out',
                        default => 'both',
                    };
                    $fields[$name][] = ['flow' => $flow, 'value' => $choice->value, 'label' => $choice->label, 'disabled' => isset($choice->attr['disabled']), 'currency' => $choice->attr['data-currency'] ?? null];
                }
            }
        }
        $page = $list->page($company, new CashTransactionListRequest(page: max(1, min(100000, $request->query->getInt('page', 1)))))->toArray();
        $items = [];
        foreach ($page['items'] as $row) {
            $items[] = ['date' => $row['occurred_at'], 'account' => $row['account']['name'], 'description' => $row['description'], 'amount' => $row['amount'], 'direction' => $row['direction'], 'currency' => $row['currency']];
        }

        return $this->json(['company' => $company->getName(), 'client' => $partners->clientName((string) $company->getId()), 'form' => $fields, 'items' => $items, 'page' => $page['page'], 'more' => $page['page'] * $page['limit'] < $page['total']], headers: ['Cache-Control' => 'private, no-store']);
    }
}
