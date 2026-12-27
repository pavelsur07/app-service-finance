<?php

declare(strict_types=1);

namespace App\Finance\Controller;

use App\Company\Entity\User;
use App\Company\Security\ModuleAccess;
use App\Finance\Application\Service\PLAdvice;
use App\Finance\Application\Service\PLAudit;
use App\Finance\Application\Service\PLAuditDetails;
use App\Finance\Application\Service\PLDuplicateSuggestions;
use App\Finance\Application\Service\PLImpact;
use App\Finance\Infrastructure\Http\PLCategoryExitLinks;
use App\Finance\Infrastructure\Query\PLActivityQuery;
use App\Finance\Infrastructure\Query\PLCategoryUsageQuery;
use App\Finance\Repository\PLCategoryRepository;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/pl-categories/assistant/{mode}', name: 'pl_category_assistant', requirements: ['mode' => 'audit|explain|formula|duplicates|status|impact|advice|advice-status|usage'], methods: ['POST'])]
final class PLAssistantController extends AbstractController
{
    public function __invoke(Request $request, string $mode, #[CurrentUser] User $user, ActiveCompanyService $active, PLCategoryRepository $categories, PLAudit $audit, PLAuditDetails $details, PLDuplicateSuggestions $suggestions, PLCategoryUsageQuery $usage, PLCategoryExitLinks $links, PLImpact $impact, PLActivityQuery $activity, PLAdvice $advice): JsonResponse
    {
        $company = $active->getActiveCompany();
        $data = $request->getPayload();
        if (in_array($mode, ['formula', 'impact', 'advice', 'advice-status'], true)) {
            $this->denyAccessUnlessGranted(ModuleAccess::FINANCE_WRITE);
        }
        $tree = array_values($categories->findTreeByCompany($company));
        $selected = null;
        $id = $data->getString('id');
        foreach ($tree as $row) {
            if ($row->getId() === $id) {
                $selected = $row;
                break;
            }
        }
        if (null === $selected && ('' !== $id || 'explain' === $mode)) {
            throw $this->createNotFoundException();
        }

        $response = match ($mode) {
            'usage' => $activity((string) $company->getId(), $tree, $data->getString('from'), $data->getString('to')),
            'advice','advice-status' => $advice->suggest((string) $company->getId(), (string) $user->getId(), $tree, $selected, $data->getString('goal'), $data->getString('title'), $data->getString('instruction'), 'advice' === $mode),
            'impact' => $impact->compare($company, $tree, $selected, $data->all('fields'), $data->getString('from'), $data->getString('to')),
            'audit' => $audit->inspect($tree),
            'formula' => $details->formula($company, $tree, $selected, $data->getString('formula'), $data->getString('code'), $data->has('parent') ? $data->getString('parent') : null, $data->getString('type', 'KPI')),
            'explain' => $details->explain($company, $tree, $selected ?? throw $this->createNotFoundException()),
            default => $suggestions->fetch((string) $company->getId(), (string) $user->getId(), $tree, $audit->inspect($tree, false)['paths'], 'duplicates' === $mode),
        };
        if ('explain' === $mode) {
            $used = $usage((string) $company->getId(), $id)[$id] ?? null;
            $response['operations'] = $used->documentOperations ?? 0;
            $response['links'] = null === $used ? [] : $links->build($id, $used);
        }
        foreach (['paths', 'inputs', 'effect'] as $map) {
            if (isset($response[$map])) {
                $response[$map] = (object) $response[$map];
            }
        }

        return new JsonResponse($response);
    }
}
