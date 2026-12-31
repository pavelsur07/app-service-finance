<?php

declare(strict_types=1);

namespace App\Finance\Controller;

use App\Finance\Application\Service\PLCategoryTreeExporter;
use App\Finance\Repository\PLCategoryRepository;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Выгрузка дерева статей ОПиУ в файл. */
#[IsGranted('ROLE_USER')]
final class PLCategoryExportController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly PLCategoryRepository $categories,
        private readonly PLCategoryTreeExporter $exporter,
    ) {
    }

    #[Route('/pl-categories/export/json', name: 'pl_category_export_json', methods: ['GET'])]
    public function __invoke(): JsonResponse
    {
        $company = $this->activeCompany->getActiveCompany();
        $nodes = $this->exporter->fromEntities($this->categories->findTreeByCompany($company));
        $exportedAt = new \DateTimeImmutable();

        $response = new JsonResponse($this->exporter->toFilePayload($nodes, (string) $company->getName(), $exportedAt));
        $response->setEncodingOptions(\JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            sprintf('pl-categories-%s-%s.json', $this->fileNameSlug((string) $company->getName()), $exportedAt->format('Y-m-d')),
            // ASCII-фолбэк обязателен: имя компании кириллическое, а старые
            // клиенты читают только параметр filename без UTF-8-варианта.
            sprintf('pl-categories-%s.json', $exportedAt->format('Y-m-d')),
        ));

        return $response;
    }

    /**
     * Имя компании для имени файла: кириллица допустима (уходит в UTF-8-вариант
     * Content-Disposition), но разделители пути и кавычки — нет.
     */
    private function fileNameSlug(string $companyName): string
    {
        $slug = preg_replace('/[^\p{L}\p{N}]+/u', '-', $companyName) ?? '';
        $slug = trim($slug, '-');

        return '' !== $slug ? mb_substr($slug, 0, 60) : 'company';
    }
}
