<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Application\DTO\CashTransactionSplitInput;
use App\Cash\Application\DTO\CashTransactionSplitsInput;
use App\Cash\Application\Service\Category\CashflowCategoryTreeBuilder;
use App\Cash\Application\Transaction\SaveCashTransactionSplitsAction;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionSplit;
use App\Cash\Form\Transaction\CashTransactionSplitsType;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Cash\Repository\Transfer\CashTransferRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class CashTransactionSplitsController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransactionRepository $transactionRepository,
        private readonly CashTransferRepository $transferRepository,
        private readonly CashflowCategoryRepository $categoryRepository,
        private readonly SaveCashTransactionSplitsAction $saveSplits,
        private readonly CashflowCategoryTreeBuilder $treeBuilder,
    ) {
    }

    #[Route('/finance/cash-transactions/{id}/splits', name: 'cash_transaction_splits', methods: ['GET', 'POST'])]
    public function __invoke(string $id, Request $request): Response
    {
        $company = $this->companyService->getActiveCompany();
        // Один экшен на GET и POST: read покрыт ModuleAccessSubscriber, write гейтим здесь.
        if ($request->isMethod('POST')) {
            $this->denyAccessUnlessGranted(ModuleAccess::FINANCE_WRITE);
        }
        $transaction = $this->transactionRepository->findOneByIdAndCompanyId($id, (string) $company->getId());
        if (!$transaction instanceof CashTransaction) {
            throw $this->createNotFoundException();
        }
        $transfer = $this->transferRepository->findOneByTransactionAndCompanyId($transaction, $company->getId());
        if (null !== $transfer) {
            $this->addFlash('danger', 'Разбивку операции перевода нельзя изменить отдельно.');

            return $this->redirectToRoute('cash_transfer_show', ['id' => $transfer->getId()]);
        }
        $categories = $this->categoryRepository->findTreeByCompany($company);
        $form = $this->createForm(CashTransactionSplitsType::class, $this->buildInput($transaction), ['categories' => $categories]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                ($this->saveSplits)($transaction, $form->getData());
                $this->addFlash('success', 'Разбивка сохранена.');

                return $this->redirectToRoute('cash_transaction_show', ['id' => $id]);
            } catch (\DomainException $e) {
                // Инварианты набора живут в агрегате, поэтому его отказ показываем как
                // ошибку формы, а не как 500: пользователю нужно поправить строки.
                $form->addError(new \Symfony\Component\Form\FormError($e->getMessage()));
            }
        }

        // Дерево для виджета «Статья ДДС» — одно на все строки (partials/_dds_tree_picker, tree_source).
        return $this->render('transaction/splits.html.twig', ['transaction' => $transaction, 'form' => $form->createView(), 'categoryTree' => $this->treeBuilder->build($categories)]);
    }

    private function buildInput(CashTransaction $transaction): CashTransactionSplitsInput
    {
        $input = new CashTransactionSplitsInput();
        foreach ($transaction->getSplits() as $split) {
            /* @var CashTransactionSplit $split */
            $row = new CashTransactionSplitInput();
            $row->cashflowCategoryId = (string) $split->getCashflowCategory()->getId();
            $row->amount = $split->getAmount();
            $input->rows[] = $row;
        }
        if ([] === $input->rows) {
            // У транзакции без категории строк нет: показываем одну пустую,
            // иначе форма открывается без единого поля.
            $input->rows[] = new CashTransactionSplitInput();
        }

        return $input;
    }
}
