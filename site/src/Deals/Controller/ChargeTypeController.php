<?php

declare(strict_types=1);

namespace App\Deals\Controller;

use App\Company\Entity\User;
use App\Company\Security\ModuleAccess;
use App\Deals\DTO\ChargeTypeFormData;
use App\Deals\Exception\AccessDenied as DealAccessDenied;
use App\Deals\Exception\ValidationFailed;
use App\Deals\Form\ChargeTypeType;
use App\Deals\Infrastructure\Http\DealsApiCsrfListener;
use App\Deals\Repository\ChargeTypeRepository;
use App\Deals\Service\ChargeTypeManager;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/deals/charge-types')]
final class ChargeTypeController extends AbstractController
{
    public function __construct(private readonly ActiveCompanyService $companyService)
    {
    }

    /** Shell React-острова `charge-types` (assets/react/modules/deals): список остров берёт из /api/deals/charge-types. */
    #[Route('', name: 'deal_charge_type_index', methods: ['GET'])]
    public function index(CsrfTokenManagerInterface $tokens, \App\Deals\Service\DealPlanning $planning): Response
    {
        $company = $this->companyService->getActiveCompany();

        return $this->render('deals/charge_types/index.html.twig', ['props' => [
            'costSettings' => $this->isGranted(ModuleAccess::DEALS_WRITE) && $this->isGranted(ModuleAccess::FINANCE_WRITE) ? $planning->categoryChoices((string) $company->getId()) : null,
            'canWrite' => $this->isGranted(ModuleAccess::DEALS_WRITE),
            'csrfToken' => $tokens->getToken(DealsApiCsrfListener::TOKEN_ID)->getValue(),
        ]]);
    }

    #[Route('/new', name: 'deal_charge_type_new', methods: ['GET', 'POST'])]
    public function new(Request $request, ChargeTypeManager $chargeTypeManager): Response
    {
        $company = $this->companyService->getActiveCompany();
        if ($request->isMethod('POST')) {
            $this->denyAccessUnlessGranted(ModuleAccess::DEALS_WRITE);
        }
        $formData = new ChargeTypeFormData();
        $formData->kind = 'service';
        $form = $this->createForm(ChargeTypeType::class, $formData);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $user = $this->getUserOrFail();

            try {
                $chargeTypeManager->create($formData, $user, $company);
            } catch (DealAccessDenied $exception) {
                return $this->renderErrorResponse($exception->getMessage(), Response::HTTP_NOT_FOUND);
            } catch (ValidationFailed $exception) {
                $this->addFlash('danger', $exception->getMessage());

                return $this->render('deals/charge_types/new.html.twig', [
                    'form' => $form->createView(),
                ], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
            }

            $this->addFlash('success', 'Тип расходов создан.');

            return $this->redirectToRoute('deal_charge_type_index');
        }

        return $this->render('deals/charge_types/new.html.twig', [
            'form' => $form->createView(),
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/{id}/edit', name: 'deal_charge_type_edit', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['GET', 'POST'])]
    public function edit(
        Request $request,
        string $id,
        ChargeTypeRepository $chargeTypeRepository,
        ChargeTypeManager $chargeTypeManager,
    ): Response {
        $company = $this->companyService->getActiveCompany();
        if ($request->isMethod('POST')) {
            $this->denyAccessUnlessGranted(ModuleAccess::DEALS_WRITE);
        }
        $chargeType = $chargeTypeRepository->findOneByIdForCompany($id, $company);
        if (!$chargeType) {
            return $this->renderErrorResponse('Тип расходов не найден.', Response::HTTP_NOT_FOUND);
        }

        $formData = ChargeTypeFormData::fromEntity($chargeType);
        $form = $this->createForm(ChargeTypeType::class, $formData);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $user = $this->getUserOrFail();

            try {
                $chargeTypeManager->update($chargeType->getId(), $formData, $user, $company);
            } catch (DealAccessDenied $exception) {
                return $this->renderErrorResponse($exception->getMessage(), Response::HTTP_NOT_FOUND);
            } catch (ValidationFailed $exception) {
                $this->addFlash('danger', $exception->getMessage());

                return $this->render('deals/charge_types/edit.html.twig', [
                    'form' => $form->createView(),
                    'chargeType' => $chargeType,
                ], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
            }

            $this->addFlash('success', 'Тип расходов обновлён.');

            return $this->redirectToRoute('deal_charge_type_index');
        }

        return $this->render('deals/charge_types/edit.html.twig', [
            'form' => $form->createView(),
            'chargeType' => $chargeType,
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    private function getUserOrFail(): User
    {
        $user = $this->getUser();

        if (!$user instanceof User) {
            throw new AccessDeniedHttpException();
        }

        return $user;
    }

    private function renderErrorResponse(string $message, int $status): Response
    {
        $this->addFlash('danger', $message);

        return $this->render('deals/error.html.twig', [
            'message' => $message,
            'status' => $status,
        ], new Response(status: $status));
    }
}
