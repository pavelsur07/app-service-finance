<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Article;

use App\Balance\Application\BalanceStructureService;
use App\Balance\Exception\BalanceFieldsException;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use Doctrine\DBAL\Connection;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/api/balance/articles', name: 'api_balance_articles_create', methods: ['POST'])]
#[Route('/api/balance/articles/{id}', name: 'api_balance_articles_edit', methods: ['POST'])]
final readonly class SaveArticleController
{
    public function __construct(private ActiveCompanyService $activeCompany, private BalanceAccess $access, private LedgerQuery $query, private BalanceStructureService $structure, private Connection $db)
    {
    }

    #[OA\Post(summary: 'Сохранить статью', tags: ['Balance'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(properties: [new OA\Property(property: 'name', type: 'string'), new OA\Property(property: 'code', type: 'string'), new OA\Property(property: 'type', type: 'string'), new OA\Property(property: 'kind', type: 'string'), new OA\Property(property: 'parentId', type: 'string'), new OA\Property(property: 'isVisible', type: 'boolean')]))]
    #[OA\Response(response: 200, description: 'Сохранить статью')]
    public function __invoke(Request $request, ?string $id = null): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $actor = $this->access->actor($companyId, 'manage');

        $body = $request->getPayload();
        if (null !== $id) {
            $id = (string) $this->query->category($companyId, $id)['id'];
        }
        $name = $body->getString('name');
        $parent = $body->getString('parentId') ?: null;
        $type = null === $parent ? $body->getString('type') : $this->query->category($companyId, $parent)['type'];
        $side = \App\Balance\Enum\BalanceCategoryType::tryFrom($type);
        if ('' === trim($name) || !$side) {
            throw new BalanceFieldsException(!$side ? ['type' => 'Выберите сторону.'] : ['name' => 'Введите название статьи.']);
        }
        $code = trim($body->getString('code'));
        if ('' !== $code) {
            $taken = $this->db->fetchAssociative('SELECT id,name FROM balance_articles WHERE company_id=? AND code=?', [$companyId, $code]);
            if ($taken && $taken['id'] !== $id) {
                throw new BalanceFieldsException(['code' => 'Код занят статьёй «'.$taken['name'].'».']);
            }
        }
        $saved = $this->structure->saveCategory($companyId, $actor, $name, $side, $parent, $code, $body->getString('kind', 'article'), $id, $body->getBoolean('isVisible', true));

        return new JsonResponse(['id' => $saved]);
    }
}
