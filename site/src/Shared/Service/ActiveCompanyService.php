<?php

declare(strict_types=1);

namespace App\Shared\Service;

use App\Company\Entity\Company;
use App\Company\Entity\CompanyMember;
use App\Company\Entity\User;
use App\Company\Facade\PartnerAccessFacadeInterface;
use App\Company\Infrastructure\Repository\CompanyRepository;
use App\Company\Repository\CompanyMemberRepository;
use App\Company\Security\AccessLevel;
use App\Shared\Infrastructure\Http\ClientFormat;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Exception\SessionNotFoundException;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Contracts\Service\ResetInterface;

class ActiveCompanyService implements ResetInterface
{
    /** Одноразовая метка «компания из сессии недоступна, выбрана эта» — id выбранной взамен компании. */
    private const REPLACED_KEY = 'active_company_replaced_by';

    private ?Company $activeCompany = null;
    private mixed $activeCompanyKey = null;
    private ?string $activeUserKey = null;
    private bool $membershipResolved = false;
    private ?CompanyMember $activeMembership = null;
    private mixed $membershipKey = null;
    private ?string $membershipUserKey = null;

    public function __construct(
        private RequestStack $requestStack,
        private CompanyRepository $companyRepository,
        private CompanyMemberRepository $companyMemberRepository,
        private Security $security,
        private PartnerAccessFacadeInterface $partners,
    ) {
    }

    public function partnerLevel(): ?AccessLevel
    {
        $request = $this->requestStack->getCurrentRequest();
        if (!\in_array($request?->attributes->get('_route'), ['partner_cash', 'partner_cash_api'], true)) {
            return null;
        }
        $user = $this->security->getUser();
        $company = $request->attributes->getString('companyId');
        $scope = $request->attributes->getString('scopeId');
        if (!$user instanceof User || !\App\Company\Security\PartnerSession::valid($user, $request->getSession()) || [$user->getId(), $company, $scope] !== $request->getSession()->get('partner_selection')) {
            throw new AccessDeniedException();
        }
        $level = $this->partners->level((string) $user->getId(), $company, $scope);
        if (AccessLevel::NONE === $level) {
            $request->getSession()->remove('partner_selection');
            $request->getSession()->remove('partner_nonce');
            throw new AccessDeniedException();
        }

        return $level;
    }

    public function getActiveCompany(): Company
    {
        $session = $this->requestStack->getSession();
        $id = $session->get('active_company_id');
        $user = $this->security->getUser();

        if (null === $user) {
            throw new NotFoundHttpException();
        }

        if (null !== $this->partnerLevel()) {
            $target = $this->requestStack->getCurrentRequest()?->attributes->getString('companyId');

            $company = $this->companyRepository->find($target);

            return $company instanceof Company && !$company->isDeletionRequested() ? $company : throw new AccessDeniedException();
        }

        // Мемоизация на запрос с ключом (пользователь, active_company_id из сессии):
        // смена любого из них посреди запроса (логин, legacy-переключение компании)
        // инвалидирует кэш. Кэш-хит не обходится без проверки пользователя.
        $userKey = (string) $user->getId();
        if (null !== $this->activeCompany
            && $this->activeCompanyKey === $id
            && $this->activeUserKey === $userKey
        ) {
            return $this->activeCompany;
        }

        if ($id) {
            $company = $this->companyRepository->find($id);
            // Помеченная к удалению компания активной не бывает: выбираем другую.
            if ($company instanceof Company && $company->isDeletionRequested()) {
                $company = null;
            }
            if ($company && $company->getUser() === $user) {
                return $this->memoizeCompany($company, $userKey);
            }
            if ($company) {
                $membership = $this->companyMemberRepository->findActiveOneByCompanyAndUser($company, $user);
                if (null !== $membership) {
                    // Найденное членство сразу кэшируем, чтобы getActiveMembership() не дублировал запрос.
                    return $this->memoizeCompany($company, $userKey, $membership);
                }
            }
        }

        $company = $this->companyRepository->findOneBy(['user' => $user, 'deletionRequestedAt' => null])
            ?? $this->companyMemberRepository->findFirstActiveCompanyForUser($user);
        if (!$company) {
            throw new NotFoundHttpException();
        }

        // Компания из сессии стала недоступна (членство отозвано, компания удаляется). Метка в сессии,
        // а не на запрос: замену может сделать POST с редиректом или XHR, а сказать о ней — следующая страница.
        $companyId = $company->getId();
        if ($id) {
            $session->set(self::REPLACED_KEY, $companyId);
        }
        $session->set('active_company_id', $companyId);

        return $this->memoizeCompany($company, $userKey);
    }

    /**
     * Активное членство текущего пользователя в активной компании или null.
     * Никогда не бросает: нет пользователя/сессии/компании — null.
     */
    public function getActiveMembership(): ?CompanyMember
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return null;
        }

        try {
            $company = $this->getActiveCompany();
        } catch (NotFoundHttpException|SessionNotFoundException) {
            return null;
        }

        $userKey = (string) $user->getId();
        if ($this->membershipResolved
            && $this->membershipKey === $this->activeCompanyKey
            && $this->membershipUserKey === $userKey
        ) {
            return $this->activeMembership;
        }

        $this->membershipResolved = true;
        $this->membershipKey = $this->activeCompanyKey;
        $this->membershipUserKey = $userKey;

        return $this->activeMembership = $this->companyMemberRepository->findActiveOneByCompanyAndUser($company, $user);
    }

    /**
     * Снимает метку замены: true, если недоступную компанию из сессии заменили на $activeCompanyId
     * и об этом ещё не сказали. Метка про другую компанию (пользователь уже переключился сам) снимается молча.
     * Страница, которую скачал скрипт, метку не снимает: уведомление на ней никто не увидит.
     */
    public function consumeReplacedNotice(string $activeCompanyId): bool
    {
        $request = $this->requestStack->getMainRequest();
        if (null !== $request && !ClientFormat::isPageNavigation($request)) {
            return false;
        }

        try {
            return $activeCompanyId === $this->requestStack->getSession()->remove(self::REPLACED_KEY);
        } catch (SessionNotFoundException) {
            return false;
        }
    }

    /**
     * Недоступную компанию из сессии заменили на $activeCompanyId, а пользователь об этом ещё не знает. Метку не снимает.
     */
    public function isReplacedNoticePending(string $activeCompanyId): bool
    {
        try {
            return $activeCompanyId === $this->requestStack->getSession()->get(self::REPLACED_KEY);
        } catch (SessionNotFoundException) {
            return false;
        }
    }

    public function reset(): void
    {
        $this->activeCompany = null;
        $this->activeCompanyKey = null;
        $this->activeUserKey = null;
        $this->membershipResolved = false;
        $this->activeMembership = null;
        $this->membershipKey = null;
        $this->membershipUserKey = null;
    }

    private function memoizeCompany(Company $company, string $userKey, ?CompanyMember $membership = null): Company
    {
        $this->activeCompany = $company;
        $this->activeCompanyKey = $this->requestStack->getSession()->get('active_company_id');
        $this->activeUserKey = $userKey;
        // Если членство найдено вместе с компанией — кэшируем и его; иначе сбрасываем.
        $this->membershipResolved = null !== $membership;
        $this->activeMembership = $membership;
        $this->membershipKey = $this->activeCompanyKey;
        $this->membershipUserKey = $userKey;

        return $company;
    }
}
