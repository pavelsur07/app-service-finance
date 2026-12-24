<?php

declare(strict_types=1);

namespace App\Admin\Application;

use App\Admin\Application\DTO\AdminUsersFilter;
use App\Admin\Application\DTO\UserCabinetView;
use App\Admin\Infrastructure\Query\AdminUsersListQuery;
use App\Admin\Infrastructure\Query\UserAdminQuery;
use App\Billing\Enum\AccessStatus;
use App\Billing\Facade\BillingFacadeInterface;
use App\Billing\Facade\DTO\BillingAccessDTO;
use App\Company\Entity\User;
use App\ServiceGateway\Enum\AiAccessState;
use App\ServiceGateway\Facade\AiTaskFacadeInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * @phpstan-type Tariff array{status: string, name: string|null, paid_until: string|null, label: string}
 * @phpstan-type Cabinet array{id: string, name: string, inn: string|null, owner: bool, tariff: Tariff, ai: array{state: string, monthly_limit_rub?: float}, links: array{modules: string, billing: string, ai: string}}
 */
final readonly class AdminUsersView
{
    public function __construct(
        private AdminUsersListQuery $list,
        private UserAdminQuery $cabinetQuery,
        private BillingFacadeInterface $billing,
        private AiTaskFacadeInterface $ai,
        private ClockInterface $clock,
        private UrlGeneratorInterface $urls,
        #[Autowire('%env(SPA_LEGACY_APP_ORIGIN)%')]
        private string $legacyOrigin,
    ) {
    }

    /** @return array<string, mixed> */
    public function page(AdminUsersFilter $filter, User $actor): array
    {
        $now = $this->clock->now();
        $recentSince = $now->modify('-7 days');
        $recentSince = $recentSince->setTimestamp($recentSince->getTimestamp());
        $page = $this->list->page($filter, $recentSince);
        $byUser = $this->cabinetQuery->cabinetsByUserIds(array_column($page->users, 'id'));
        $ids = [];
        foreach ($byUser as $cabinets) {
            foreach ($cabinets as $cabinet) {
                $ids[$cabinet->id] = true;
            }
        }

        $companyIds = array_keys($ids);
        $tariffs = $this->billing->accessForCompanies($companyIds, $now);
        $aiByCompany = $this->ai->adminAccessForCompanies($companyIds);
        $serviceEnabled = $this->ai->isServiceEnabled();

        $rows = [];
        foreach ($page->users as $user) {
            $cabinets = $byUser[$user->id] ?? [];
            $first = $cabinets[0] ?? null;
            $access = [];
            $connected = 0;
            $hasExhausted = false;
            foreach ($cabinets as $cabinet) {
                $access[] = $tariffs[$cabinet->id];
                $status = $aiByCompany[$cabinet->id]['state'] ?? AiAccessState::OFF;
                $connected += (int) (AiAccessState::OFF !== $status);
                $hasExhausted = $hasExhausted || AiAccessState::EXHAUSTED === $status;
            }
            $rows[] = [
                'id' => $user->id,
                'email' => $user->email,
                'created_at' => $user->createdAt->format(\DATE_ATOM),
                'is_new' => $user->createdAt >= $recentSince,
                'is_me' => $user->id === $actor->getId(),
                'roles' => $user->roles,
                'role_label' => self::roleLabel($user->roles),
                'cabinets_total' => \count($cabinets),
                'first_cabinet' => null === $first ? null : ['id' => $first->id, 'name' => $first->name, 'inn' => $first->inn],
                'tariff_summary' => self::tariffSummary($access),
                'ai_summary' => [
                    'state' => AiAccessState::resolve($connected > 0, $serviceEnabled, $hasExhausted)->value,
                    'on' => $connected,
                    'total' => \count($cabinets),
                ],
            ];
        }
        $total = $page->counts[$filter->tab] ?? $page->counts['all'];

        return [
            'data' => $rows,
            'meta' => ['total' => $total, 'page' => $filter->page, 'per_page' => $filter->perPage, 'pages' => (int) ceil($total / $filter->perPage)],
            'counts' => $page->counts,
            'summary' => ['total' => $page->total, 'new_7d' => $page->new],
            'ai_service_enabled' => $serviceEnabled,
        ];
    }

    /** @return array{id: string, email: string, created_at: string, is_me: bool, roles: list<string>, role_label: string, can_change_role: bool, cabinets: list<Cabinet>} */
    public function card(User $user, User $actor): array
    {
        $id = (string) $user->getId();
        $roles = array_values($user->getRoles());
        $cabinets = $this->cabinetQuery->cabinetsByUserIds([$id])[$id] ?? [];
        $ids = array_column($cabinets, 'id');
        $tariffs = $this->billing->accessForCompanies($ids, $this->clock->now());
        $aiByCompany = $this->ai->adminAccessForCompanies($ids);

        $views = [];
        foreach ($cabinets as $cabinet) {
            $ai = $aiByCompany[$cabinet->id] ?? ['state' => AiAccessState::OFF];
            $views[] = $this->cabinet($cabinet, $tariffs[$cabinet->id], $ai['state'], $ai['monthly_limit_rub'] ?? null);
        }

        return [
            'id' => $id,
            'email' => $user->getUserIdentifier(),
            'created_at' => $user->getCreatedAt()->format(\DATE_ATOM),
            'is_me' => $id === $actor->getId(),
            'roles' => $roles,
            'role_label' => self::roleLabel($roles),
            'can_change_role' => null === ChangeUserRoleAction::denialReason($actor, $user),
            'cabinets' => $views,
        ];
    }

    /** @return Cabinet */
    private function cabinet(UserCabinetView $cabinet, BillingAccessDTO $tariff, AiAccessState $state, ?float $limit): array
    {
        $params = ['companyId' => $cabinet->id];

        return [
            'id' => $cabinet->id,
            'name' => $cabinet->name,
            'inn' => $cabinet->inn,
            'owner' => $cabinet->owner,
            'tariff' => [
                'status' => $tariff->status->value,
                'name' => $tariff->tariffName,
                'paid_until' => $tariff->paidUntil?->format('Y-m-d'),
                'label' => self::tariffLabel($tariff),
            ],
            'ai' => ['state' => $state->value] + (null !== $limit ? ['monthly_limit_rub' => $limit] : []),
            'links' => [
                'modules' => rtrim($this->legacyOrigin, '/').$this->urls->generate('admin_company_modules', $params),
                'billing' => rtrim($this->legacyOrigin, '/').$this->urls->generate('admin_billing_company', $params),
                'ai' => rtrim($this->legacyOrigin, '/').$this->urls->generate('admin_ai_company', $params),
            ],
        ];
    }

    /** @param list<string> $roles */
    private static function roleLabel(array $roles): string
    {
        foreach (['ROLE_SUPER_ADMIN' => 'Супер-администратор', 'ROLE_ADMIN' => 'Администратор', 'ROLE_COMPANY_OWNER' => 'Владелец', 'ROLE_COMPANY_USER' => 'Сотрудник'] as $role => $label) {
            if (\in_array($role, $roles, true)) {
                return $label;
            }
        }

        $other = array_diff($roles, ['ROLE_USER']);

        return [] === $other ? 'Без роли' : implode(', ', $other);
    }

    /**
     * @param list<BillingAccessDTO> $access
     *
     * @return array{status: string, label: string}
     */
    private static function tariffSummary(array $access): array
    {
        $total = \count($access);
        if ($total <= 1) {
            return ['status' => ($access[0]->status ?? AccessStatus::NONE)->value, 'label' => self::tariffLabel($access[0] ?? null)];
        }
        $counts = array_count_values(array_map(static fn (BillingAccessDTO $tariff): string => $tariff->status->value, $access));
        foreach ([AccessStatus::READ_ONLY->value => 'Только чтение', AccessStatus::GRACE->value => 'Льготный период', AccessStatus::NONE->value => 'Нет тарифа'] as $status => $label) {
            if (isset($counts[$status])) {
                return ['status' => $status, 'label' => sprintf('%s · %d из %d', $label, $counts[$status], $total)];
            }
        }

        return ['status' => AccessStatus::ACTIVE->value, 'label' => sprintf('Все %d активны', $total)];
    }

    private static function tariffLabel(?BillingAccessDTO $tariff): string
    {
        $until = AccessStatus::GRACE === $tariff?->status ? $tariff->graceUntil : $tariff?->paidUntil;
        $date = $until?->format('d.m.Y');
        $suffix = null === $date ? '' : ' · до '.$date;

        return match ($tariff?->status) {
            AccessStatus::ACTIVE => ($tariff->tariffName ?? 'Активен').$suffix,
            AccessStatus::GRACE => 'Льготный период'.$suffix,
            AccessStatus::READ_ONLY => 'Только чтение',
            default => 'Нет тарифа',
        };
    }
}
