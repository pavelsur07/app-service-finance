<?php

declare(strict_types=1);

namespace App\Finance\Infrastructure\Http;

use App\Company\Entity\Company;
use App\Company\Facade\CompanyFacade;
use App\Finance\Api\Request\DocumentFormRequest;
use App\Finance\Entity\Document;
use App\Finance\Exception\DocumentConflictException;
use App\Finance\Form\DocumentType;
use App\Finance\Repository\PLCategoryRepository;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

/** DocumentType для JSON API: запрос защищает DocumentJournalApiSubscriber, а не токен формы. */
final readonly class DocumentForm
{
    /** Поле формы → поле запроса. */
    private const array NAMES = ['counterparty' => 'counterpartyId', 'projectDirection' => 'projectDirectionId', 'category' => 'categoryId'];

    public function __construct(
        private FormFactoryInterface $forms,
        private PLCategoryRepository $categories,
        private CompanyFacade $companies,
    ) {
    }

    /**
     * Форма создаётся до изменения документа: его архивные контрагент и ЦФО остаются допустимыми.
     *
     * @return FormInterface<Document>
     */
    public function create(Document $document, Company $company): FormInterface
    {
        return $this->forms->create(DocumentType::class, $document, [
            'categories' => $this->categories->findTreeByCompany($company),
            'project_directions' => $this->companies->listProjectDirectionEntities((string) $company->getId(), true),
            'company' => $company,
            'csrf_protection' => false,
        ]);
    }

    /**
     * Применяет запрос к документу формы; ответ 422 — ошибки полей, null — данные верны.
     *
     * @param FormInterface<Document> $form
     */
    public function submit(FormInterface $form, Document $document, DocumentFormRequest $request): ?JsonResponse
    {
        // Коллекция формы связывает строки по ключу: сохранённая операция идёт под своим, новая — под следующим.
        $keys = [];
        foreach ($document->getOperations() as $key => $operation) {
            $keys[(string) $operation->getId()] = $key;
        }
        $next = [] === $keys ? 0 : max($keys) + 1;
        $rows = [];
        $numbers = [];
        foreach ($request->operations as $number => $row) {
            $key = null === $row->id ? $next++ : ($keys[strtolower($row->id)] ?? null);
            if (null === $key || isset($rows[$key])) {
                throw DocumentConflictException::changed();
            }
            $numbers[$key] = $number;
            $rows[$key] = [
                'category' => $row->categoryId,
                'amount' => $row->amount,
                'projectDirection' => $row->projectDirectionId,
                'responsibilityCenterId' => $row->responsibilityCenterId,
                'comment' => $row->comment,
            ];
        }
        $form->submit([
            'date' => $request->date,
            'number' => $request->number,
            'type' => $request->type,
            'counterparty' => $request->counterpartyId,
            'projectDirection' => $request->projectDirectionId,
            'responsibilityCenterId' => $request->responsibilityCenterId,
            'description' => $request->description,
            'operations' => $rows,
        ]);

        return $form->isValid() ? null : self::errors($form, $numbers);
    }

    /**
     * @param FormInterface<Document> $form
     * @param array<int, int> $numbers ключ коллекции → номер строки запроса
     */
    private static function errors(FormInterface $form, array $numbers): JsonResponse
    {
        $fields = [];
        foreach ($form->getErrors(true) as $error) {
            $path = [];
            for ($node = $error->getOrigin(); null !== $node?->getParent(); $node = $node->getParent()) {
                array_unshift($path, $node->getName());
            }
            if ('operations' === ($path[0] ?? null) && isset($path[1])) {
                $path[0] = \sprintf('operations[%d]', $numbers[(int) $path[1]] ?? (int) $path[1]);
                unset($path[1]);
            }
            $fields[implode('.', array_map(static fn (string $name): string => self::NAMES[$name] ?? $name, $path))] ??= $error->getMessage();
        }
        $message = $fields[''] ?? 'Проверьте поля документа.';
        unset($fields['']);

        return new JsonResponse(['error' => ['code' => 'validation_failed', 'message' => $message, 'fields' => (object) $fields]], 422);
    }
}
