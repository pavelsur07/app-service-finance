<?php

declare(strict_types=1);

namespace App\Deals\Controller;

use App\Company\Entity\Company;
use App\Company\Security\ModuleAccess;
use App\Deals\Entity\ChargeType;
use App\Deals\Entity\Deal;
use App\Deals\Enum\DealAdjustmentType;
use App\Deals\Enum\DealChannel;
use App\Deals\Enum\DealItemKind;
use App\Deals\Enum\DealStatus;
use App\Deals\Enum\DealType;
use App\Deals\Exception\AccessDenied as DealAccessDenied;
use App\Deals\Exception\DealNotFound;
use App\Deals\Exception\InvalidDealState;
use App\Deals\Exception\ValidationFailed;
use App\Deals\Infrastructure\Http\DealsApiCsrfListener;
use App\Deals\Repository\ChargeTypeRepository;
use App\Deals\Repository\DealRepository;
use App\Shared\Service\ActiveCompanyService;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/deals')]
final class DealController extends AbstractController
{
    public function __construct(private readonly ActiveCompanyService $companyService)
    {
    }

    /** Shell React-острова `deals-list` (assets/react/modules/deals): список остров берёт из /api/deals. */
    #[Route('', name: 'deal_index', methods: ['GET'])]
    public function index(): Response
    {
        $this->companyService->getActiveCompany();

        return $this->render('deals/index.html.twig', ['props' => [
            'canWrite' => $this->isGranted(ModuleAccess::DEALS_WRITE),
            'canFinanceRead' => $this->isGranted(ModuleAccess::FINANCE_READ),
            'canFinanceWrite' => $this->isGranted(ModuleAccess::FINANCE_WRITE),
            'types' => $this->options(DealType::cases()),
            'statuses' => $this->options(DealStatus::cases()),
            'channels' => $this->options(DealChannel::cases()),
        ]]);
    }

    #[Route('/new', name: 'deal_new', methods: ['GET'])]
    #[Route('/{id}/edit', name: 'deal_edit', requirements: ['id' => \Symfony\Component\Routing\Requirement\Requirement::UUID], methods: ['GET'])]
    #[IsGranted(ModuleAccess::DEALS_WRITE)]
    public function form(DealRepository $deals, ChargeTypeRepository $types, \App\Deals\Service\DealPlanning $planning, CsrfTokenManagerInterface $tokens, ?string $id = null): Response
    {
        $company = $this->companyService->getActiveCompany();
        $companyId = (string) $company->getId();
        $deal = null;
        if (null !== $id) {
            $deal = $deals->findOneByIdForCompany(Uuid::fromString($id), $company) ?? throw $this->createNotFoundException();
            if ($deal->isConfirmed()) {
                return $this->redirectToRoute('deal_show', ['id' => $id, 'section' => 'contract']);
            }
        }
        $write = $this->isGranted(ModuleAccess::FINANCE_WRITE);
        $read = $write || $this->isGranted(ModuleAccess::FINANCE_READ);
        $options = [];
        if ($deal) {
            foreach ($types->findActiveByCompany($company) as $type) {
                $options[$type->getId()] = $type;
            }
            foreach ($deal->getCharges() as $charge) {
                $type = $charge->getChargeType();
                if (null !== $type && $type->getCompany() === $company) {
                    $options[$type->getId()] = $type;
                }
            }
        }

        return $this->render('deals/form.html.twig', ['props' => [
            'card' => $deal ? \App\Deals\Api\Response\DealCardResponse::fromDeal($deal)->toArray() : null,
            'today' => (new \DateTimeImmutable())->format('Y-m-d'),
            'terms' => null !== $id ? $planning->terms($companyId, $id) : null,
            'types' => $this->options(DealType::cases()),
            'statuses' => $this->options(DealStatus::cases()),
            'channels' => $this->options(DealChannel::cases()),
            'chargeTypes' => array_map(static fn (ChargeType $type): array => \App\Deals\Api\Response\ChargeTypeRowResponse::fromChargeType($type)->toArray(), array_values($options)),
            'costSettings' => $read && $deal ? $planning->categoryChoices($companyId) : null,
            'canFinanceWrite' => $write,
            'csrfToken' => $tokens->getToken(DealsApiCsrfListener::TOKEN_ID)->getValue(),
        ] + $planning->formChoices($companyId)]);
    }

    /** Shell React-острова `deal-card`: сделку и её изменения остров берёт из /api/deals/{id}. */
    #[Route('/{id}', name: 'deal_show', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['GET'])]
    public function show(
        Request $request,
        string $id,
        DealRepository $dealRepository,
        \App\Finance\Facade\PLCategoryFacade $categories,
        ChargeTypeRepository $chargeTypes,
        CsrfTokenManagerInterface $tokens,
    ): Response {
        $company = $this->companyService->getActiveCompany();
        try {
            $deal = $this->getDealOrFail($id, $company, $dealRepository);
        } catch (\Throwable $exception) {
            return $this->handleDealException($exception, $request);
        }

        $expenses = $this->isGranted(ModuleAccess::FINANCE_READ)
            ? array_column(array_filter($categories->inputTree((string) $company->getId(), \App\Finance\Enum\PLFlow::EXPENSE), static fn (array $row): bool => $row['selectable']), 'name', 'id')
            : [];

        return $this->render('deals/show.html.twig', ['number' => $deal->getNumber(), 'props' => [
            'dealId' => $deal->getId(),
            'canWrite' => $this->isGranted(ModuleAccess::DEALS_WRITE),
            'canFinanceRead' => $this->isGranted(ModuleAccess::FINANCE_READ),
            'canFinanceWrite' => $this->isGranted(ModuleAccess::FINANCE_WRITE),
            'csrfToken' => $tokens->getToken(DealsApiCsrfListener::TOKEN_ID)->getValue(),
            'statuses' => $this->options(DealStatus::cases()),
            'types' => $this->options(DealType::cases()),
            'channels' => $this->options(DealChannel::cases()),
            'itemKinds' => $this->options(DealItemKind::cases()),
            'adjustmentTypes' => $this->options(DealAdjustmentType::cases()),
            'chargeTypes' => array_map(
                static fn (ChargeType $type): array => array_filter(['id' => (string) $type->getId(), 'label' => $type->getName(), 'hint' => $expenses[$type->expenseCategoryId() ?? ''] ?? null], static fn (mixed $value): bool => null !== $value),
                $chargeTypes->findActiveByCompany($company),
            ),
        ]]);
    }

    private function getDealOrFail(string $id, Company $company, DealRepository $dealRepository): Deal
    {
        try {
            $uuid = Uuid::fromString($id);
        } catch (\InvalidArgumentException $exception) {
            throw new ValidationFailed('Неверный идентификатор сделки.', previous: $exception);
        }

        $deal = $dealRepository->findOneByIdForCompany($uuid, $company);

        if (!$deal) {
            throw new DealNotFound('Сделка не найдена.');
        }

        return $deal;
    }

    private function handleDealException(\Throwable $exception, Request $request): Response
    {
        if ($exception instanceof DealAccessDenied) {
            return $this->buildDealErrorResponse($exception->getMessage(), Response::HTTP_FORBIDDEN, $request);
        }

        if ($exception instanceof DealNotFound) {
            return $this->buildDealErrorResponse($exception->getMessage(), Response::HTTP_NOT_FOUND, $request);
        }

        if ($exception instanceof InvalidDealState) {
            return $this->buildDealErrorResponse($exception->getMessage(), Response::HTTP_CONFLICT, $request);
        }

        if ($exception instanceof ValidationFailed) {
            return $this->buildDealErrorResponse($exception->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY, $request, $exception->errors);
        }

        throw $exception;
    }

    /**
     * @param array<string, mixed> $errors
     */
    private function buildDealErrorResponse(
        string $message,
        int $status,
        Request $request,
        array $errors = [],
    ): Response {
        if ($this->isApiRequest($request)) {
            $payload = ['message' => $message];
            if ([] !== $errors) {
                $payload['errors'] = $errors;
            }

            return new JsonResponse($payload, $status);
        }

        $this->addFlash('danger', $message);

        return $this->render('deals/error.html.twig', [
            'message' => $message,
            'status' => $status,
        ], new Response(status: $status));
    }

    private function isApiRequest(Request $request): bool
    {
        if ($request->isXmlHttpRequest()) {
            return true;
        }

        $format = $request->getRequestFormat();
        if ('json' === $format) {
            return true;
        }

        $acceptHeader = (string) $request->headers->get('Accept');

        return str_contains($acceptHeader, 'application/json');
    }

    /**
     * @param array<DealStatus|DealType|DealChannel|DealItemKind|DealAdjustmentType> $cases
     *
     * @return list<array{id: string, label: string}>
     */
    private function options(array $cases): array
    {
        return array_map(static fn (DealStatus|DealType|DealChannel|DealItemKind|DealAdjustmentType $case): array => ['id' => $case->value, 'label' => $case->label()], array_values($cases));
    }
}
