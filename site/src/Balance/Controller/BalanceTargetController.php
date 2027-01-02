<?php

declare(strict_types=1);

namespace App\Balance\Controller;

use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class BalanceTargetController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
        private readonly LedgerQuery $query,
    ) {
    }

    #[Route('/balance/accounts/{id}/target', name: 'balance_account_target', methods: ['GET'])]
    public function __invoke(Request $request, string $id): Response
    {
        $companyId = $this->activeCompany->getActiveCompany()->getId();
        if (null === $companyId) {
            throw $this->createAccessDeniedException();
        }
        $this->access->actor($companyId, 'prepare');
        $account = $this->query->account($companyId, $id);
        $id = (string) $account['id'];
        $book = $this->query->book($companyId);
        $documentId = $request->query->getString('document');
        $document = '' === $documentId ? null : $this->query->document($companyId, $documentId);
        $preparation = $document['target_preparation'] ?? null;
        if (null !== $document && ('draft' !== $document['status'] || !is_array($preparation) || $preparation['accountId'] !== $id)) {
            throw $this->createNotFoundException('Корректировка этого счета не найдена.');
        }
        $lines = [];
        foreach ($document['lines'] ?? [] as $line) {
            if ($line['account_id'] !== $id) {
                $lines[] = ['accountId' => $line['account_id'], 'direction' => $line['direction'], 'amount' => (string) $line['amount'], 'name' => $line['account_name'], 'side' => $line['type']];
            }
        }
        $currency = (string) ($book['currency'] ?? 'RUB');
        $today = \App\Balance\Application\CashPostingSettings::today();
        $permissions = $this->access->permissions($companyId);
        $paths = array_column($this->query->categories($companyId), 'articlePath', 'id');
        $props = [
            'id' => $id, 'name' => $account['name'], 'side' => $account['type'], 'allowNegative' => $account['allow_negative'],
            'today' => $today, 'start' => $book['start_date'] ?? $today, 'initialized' => $book['initialized'] ?? false, 'manage' => $permissions['manage'], 'canPost' => $permissions['post'],
            'date' => $preparation['date'] ?? $today, 'target' => $preparation['target'] ?? null, 'delta' => $preparation['delta'] ?? null,
            'reason' => $document['reason'] ?? '', 'lines' => $lines, 'documentId' => $document['id'] ?? null, 'documentVersion' => $document['version'] ?? null,
            'digits' => \Symfony\Component\Intl\Currencies::getFractionDigits($currency), 'symbol' => \Symfony\Component\Intl\Currencies::getSymbol($currency, 'ru'),
            'requestKey' => Uuid::uuid7()->toString(),
            'accounts' => array_map(static fn (array $a): array => ['id' => $a['id'], 'name' => $a['name'], 'article' => $a['article_name'], 'articlePath' => $paths[$a['article_id']] ?? [], 'code' => $a['code'], 'side' => $a['type'], 'archived' => $a['is_archived']], $this->query->accounts($companyId)),
        ];

        return $this->render('balance/target.html.twig', compact('book', 'permissions', 'props', 'account', 'document'));
    }
}
