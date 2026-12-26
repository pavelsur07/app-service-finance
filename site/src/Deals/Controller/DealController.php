<?php

declare(strict_types=1);

namespace App\Deals\Controller;

use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Company\Security\ModuleAccess;
use App\Deals\DTO\CreateDealFormData;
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
use App\Deals\Form\CreateDealType;
use App\Deals\Infrastructure\Http\DealsApiCsrfListener;
use App\Deals\Repository\ChargeTypeRepository;
use App\Deals\Repository\DealRepository;
use App\Deals\Service\DealManager;
use App\Deals\Service\Request\CreateDealRequest;
use App\Shared\Service\ActiveCompanyService;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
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
            'statuses' => $this->options(DealStatus::cases()),
            'channels' => $this->options(DealChannel::cases()),
        ]]);
    }

    #[Route('/new', name: 'deal_new', methods: ['GET', 'POST'])]
    public function new(Request $request, DealManager $dealManager): Response
    {
        $company = $this->companyService->getActiveCompany();
        if ($request->isMethod('POST')) {
            $this->denyAccessUnlessGranted(ModuleAccess::DEALS_WRITE);
        }
        $formData = new CreateDealFormData();
        $form = $this->createForm(CreateDealType::class, $formData, ['company' => $company]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $user = $this->getUserOrFail();
            try {
                $deal = $dealManager->createDeal(new CreateDealRequest(
                    $this->filled($formData->type),
                    $this->filled($formData->channel),
                    $this->filled($formData->recognizedAt),
                    title: $formData->title,
                    counterpartyId: $formData->counterpartyId?->getId(),
                    id: $this->requestId($formData->requestId),
                ), $user, $company);
            } catch (\Throwable $exception) {
                return $this->handleDealException($exception, $request);
            }

            $this->addFlash('success', 'Сделка создана.');

            return $this->redirectToRoute('deal_show', ['id' => $deal->getId()]);
        }

        return $this->render('deals/new.html.twig', [
            'form' => $form->createView(),
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /** Shell React-острова `deal-card`: сделку и её изменения остров берёт из /api/deals/{id}. */
    #[Route('/{id}', name: 'deal_show', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['GET'])]
    public function show(
        Request $request,
        string $id,
        DealRepository $dealRepository,
        ChargeTypeRepository $chargeTypes,
        CsrfTokenManagerInterface $tokens,
    ): Response {
        $company = $this->companyService->getActiveCompany();
        try {
            $deal = $this->getDealOrFail($id, $company, $dealRepository);
        } catch (\Throwable $exception) {
            return $this->handleDealException($exception, $request);
        }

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
                static fn (ChargeType $type): array => ['id' => (string) $type->getId(), 'label' => $type->getName()],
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

    private function getUserOrFail(): User
    {
        $user = $this->getUser();

        if (!$user instanceof User) {
            throw new AccessDeniedHttpException();
        }

        return $user;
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

    /** Форма без ключа (открыта до его появления) или с испорченным принимается без защиты от повтора. */
    private function requestId(?string $value): ?string
    {
        return null !== $value && Uuid::isValid($value) ? strtolower($value) : null;
    }

    /**
     * Поле, заполненность которого уже проверила форма.
     *
     * @template T
     *
     * @param T|null $value
     *
     * @return T
     */
    private function filled(mixed $value): mixed
    {
        return $value ?? throw new \LogicException('Форма сделки прошла проверку с пустым обязательным полем.');
    }
}
