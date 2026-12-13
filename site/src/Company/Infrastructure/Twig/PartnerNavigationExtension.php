<?php

declare(strict_types=1);

namespace App\Company\Infrastructure\Twig;

use App\Company\Application\Query\PartnerCabinetQuery;
use App\Company\Entity\User;
use App\Company\Facade\PartnerAccessFacade;
use App\Company\Security\PartnerSession;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class PartnerNavigationExtension extends AbstractExtension
{
    public function __construct(
        private readonly Security $security,
        private readonly RequestStack $requests,
        private readonly PartnerAccessFacade $access,
        private readonly PartnerCabinetQuery $cabinet,
    ) {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('partner_navigation', $this->navigation(...))];
    }

    /** @return array{clients:list<array{scope:string,company:string,name:string,client:string}>}|null */
    public function navigation(): ?array
    {
        $user = $this->security->getUser();
        if (!$this->access->enabled || !$user instanceof User || !$this->cabinet->participant((string) $user->getId())) {
            return null;
        }

        return ['clients' => PartnerSession::valid($user, $this->requests->getSession()) ? $this->access->choices((string) $user->getId()) : []];
    }
}
