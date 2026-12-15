<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Application\AutoRule\ChangeCashMerchantAliasAction;
use App\Cash\Application\Service\AutoRule\CashAutoRulePreviewBuilder;
use App\Cash\Application\Service\AutoRule\CashMerchantAliases;
use App\Cash\Domain\Policy\CashAutoRuleText;
use App\Cash\Infrastructure\Repository\CashMerchantAliasRepository;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Company\Facade\CounterpartyFacade;
use App\Company\Form\Type\CounterpartyPickerType;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Pagerfanta\Adapter\ArrayAdapter;
use Pagerfanta\Pagerfanta;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

#[IsGranted(ModuleAccess::FINANCE_READ)]
final class CashMerchantAliasController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompanyService,
        private readonly CashMerchantAliasRepository $repository,
        private readonly CashMerchantAliases $aliases,
        private readonly CounterpartyFacade $counterparties,
        private readonly CashTransactionRepository $transactions,
        private readonly CashAutoRulePreviewBuilder $previewBuilder,
        private readonly ChangeCashMerchantAliasAction $changeAlias,
    ) {
    }

    #[Route('/cash-transaction-auto-rules/merchant-aliases', name: 'cash_merchant_aliases', methods: ['GET', 'POST'])]
    public function __invoke(Request $request): Response
    {
        $company = $this->activeCompanyService->getActiveCompany();
        $companyId = (string) $company->getId();
        if ($request->isMethod('POST')) {
            $this->denyAccessUnlessGranted(ModuleAccess::FINANCE_WRITE);
        }

        $merchant = '';
        $sourceId = $request->query->getString('transaction');
        if ('' !== $sourceId) {
            $source = Uuid::isValid($sourceId) ? ($this->transactions->findActiveByIdsAndCompanyId([$sourceId], $companyId)[0] ?? null) : null;
            if (null === $source) {
                throw $this->createNotFoundException('Операция не найдена.');
            }
            $merchant = $source->getCardPayment()['merchant'] ?? '';
        }

        $form = $this->createFormBuilder(['merchant' => $merchant, 'counterparty' => null], [
            'action' => $this->generateUrl('cash_merchant_aliases'),
            'csrf_token_id' => 'cash_merchant_alias_link',
        ])
            ->add('merchant', TextType::class, [
                'label' => 'Название продавца в выписке',
                'attr' => ['maxlength' => 160],
                'constraints' => [new NotBlank(), new Length(max: 160)],
            ])
            ->add('counterparty', CounterpartyPickerType::class, [
                'company_id' => $companyId,
                'browse' => true,
                'required' => true,
                'constraints' => [new NotBlank(message: 'Выберите контрагента.')],
                'search_url' => '/api/counterparties/search',
            ])
            ->getForm();

        $preview = null;
        $candidateCount = null;
        $unlinkIntent = $request->request->getString('unlinkIntent');
        if ($request->isMethod('POST') && '' !== $unlinkIntent) {
            if (!$this->isCsrfTokenValid('cash_merchant_alias_unlink', $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException('Недействительный токен формы.');
            }
            $merchant = $request->request->getString('merchant');
            $counterpartyId = $request->request->getString('counterparty');
            if ('unlink' === $unlinkIntent) {
                try {
                    ($this->changeAlias)($companyId, $merchant, $counterpartyId, false);
                    $this->addFlash('success', 'Привязка снята.');
                } catch (\DomainException $exception) {
                    $this->addFlash('warning', $exception->getMessage());
                }

                return $this->redirectToRoute('cash_merchant_aliases');
            }
            $candidates = $this->aliases->candidates($companyId, $merchant);
            unset($candidates[$counterpartyId]);
            $candidateCount = count($candidates);
        } else {
            $form->handleRequest($request);
            if ($form->isSubmitted() && $form->isValid()) {
                $merchant = (string) $form->get('merchant')->getData();
                $counterpartyId = (string) $form->get('counterparty')->getData();
                try {
                    if ('link' === $request->request->getString('intent')) {
                        ($this->changeAlias)($companyId, $merchant, $counterpartyId, true);
                        $this->addFlash('success', 'Название привязано.');

                        return $this->redirectToRoute('cash_merchant_aliases');
                    }

                    $selected = $this->counterparties->getLabelsByIds($companyId, [$counterpartyId], activeOnly: true);
                    if ('' === CashAutoRuleText::normalize($merchant) || [] === $selected) {
                        throw new \DomainException('Укажите название продавца и действующего контрагента.');
                    }
                    $candidates = $this->aliases->candidates($companyId, $merchant) + $selected;
                    $candidateCount = count($candidates);
                } catch (\DomainException $exception) {
                    $form->addError(new FormError($exception->getMessage()));
                }
            }
        }

        if (isset($candidates)) {
            $today = new \DateTimeImmutable('today');
            $sample = $this->transactions->iterateForAutoRulePreview($company, $today->modify('-6 months'), $today);
            $preview = $this->previewBuilder->forMerchantAlias($company, $sample, $merchant, $candidates);
        }

        $pager = new Pagerfanta(new ArrayAdapter($this->repository->listForCompany($companyId)));
        $pager->setNormalizeOutOfRangePages(true)
            ->setMaxPerPage(25)
            ->setCurrentPage(max(1, $request->query->getInt('page', 1)));
        $rows = iterator_to_array($pager, false);
        $labels = $this->counterparties->getLabelsByIds($companyId, array_column($rows, 'counterparty_id'));
        $activeCounts = [];
        foreach ($rows as $row) {
            $key = $row['normalized_name'];
            $activeCounts[$key] ??= count($this->aliases->candidates($companyId, $row['display_name']));
        }

        return $this->render('cash_transaction_auto_rule/merchant_aliases.html.twig', [
            'form' => $form->createView(),
            'pager' => $pager,
            'rows' => $rows,
            'labels' => $labels,
            'activeCounts' => $activeCounts,
            'preview' => $preview,
            'candidateCount' => $candidateCount,
        ]);
    }
}
