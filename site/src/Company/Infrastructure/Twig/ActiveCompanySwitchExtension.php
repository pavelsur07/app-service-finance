<?php

declare(strict_types=1);

namespace App\Company\Infrastructure\Twig;

use App\Company\Entity\User;
use App\Company\Facade\CompanyFacade;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Exception\SessionNotFoundException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Выбор компании в шапке legacy-страниц. Список — та же политика доступа, что у переключения
 * (`CompanyFacade::userHasAccess`) и SPA: свои компании и компании, где пользователь активный
 * участник. Выбранной отмечается компания, которую реально вернул `ActiveCompanyService`,
 * а не идентификатор из сессии.
 */
final class ActiveCompanySwitchExtension extends AbstractExtension
{
    private const OWN_GROUP = 'Мои компании';
    private const MEMBER_GROUP = 'Участник';

    public function __construct(
        private readonly Security $security,
        private readonly ActiveCompanyService $activeCompany,
        private readonly CompanyFacade $companies,
    ) {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('active_company_switch', $this->view(...))];
    }

    /**
     * groups: одна группа без подписи, когда все компании одного вида; иначе «Мои компании» и «Участник».
     * key группы (own|member) читает остров партнёра. replaced: недоступную компанию из сессии заменили
     * на activeName, а пользователю об этом ещё не сказали (метка снимается этим вызовом).
     *
     * @return array{activeId: ?string, activeName: ?string, count: int, groups: list<array{key: 'own'|'member', label: ?string, companies: list<array{id: string, name: string}>}>, replaced: bool}|null
     */
    public function view(): ?array
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return null;
        }

        try {
            $active = $this->activeCompany->getActiveCompany();
        } catch (NotFoundHttpException|SessionNotFoundException) {
            $active = null;
        }

        // Владение — из уже загружаемой коллекции пользователя (её читает и сайдбар), без отдельного запроса.
        $owned = [];
        foreach ($user->getCompanies() as $ownedCompany) {
            $owned[(string) $ownedCompany->getId()] = true;
        }
        $own = [];
        $member = [];
        foreach ($this->companies->listAccessibleCompaniesForUser((string) $user->getId()) as $company) {
            if (isset($owned[$company['id']])) {
                $own[] = $company;
            } else {
                $member[] = $company;
            }
        }

        $groups = [] === $own || [] === $member
            ? [['key' => [] === $own ? 'member' : 'own', 'label' => null, 'companies' => [...$own, ...$member]]]
            : [['key' => 'own', 'label' => self::OWN_GROUP, 'companies' => $own], ['key' => 'member', 'label' => self::MEMBER_GROUP, 'companies' => $member]];

        return [
            'activeId' => null === $active ? null : (string) $active->getId(),
            'activeName' => $active?->getName(),
            'count' => \count($own) + \count($member),
            'groups' => $groups,
            'replaced' => null !== $active && $this->activeCompany->consumeReplacedNotice((string) $active->getId()),
        ];
    }
}
