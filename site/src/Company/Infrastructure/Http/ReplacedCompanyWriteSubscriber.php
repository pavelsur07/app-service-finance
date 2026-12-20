<?php

declare(strict_types=1);

namespace App\Company\Infrastructure\Http;

use App\Company\Entity\User;
use App\Shared\Infrastructure\Http\ClientFormat;
use App\Shared\Service\ActiveCompanyService;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Exception\SessionNotFoundException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Недоступную компанию из сессии `ActiveCompanyService` молча заменяет другой. Пока пользователь не видел
 * уведомления о замене, его открытые страницы относятся к прежней компании, поэтому изменяющий запрос
 * с них не выполняется: иначе данные попали бы в чужую для этой формы компанию.
 * Форме — redirect на главную, где показывается уведомление; скрипту и `/api/` — 409 `active_company_replaced`.
 * Только firewall `main`: у SPA и внешних API свои сессии и выбор компании.
 */
final class ReplacedCompanyWriteSubscriber implements EventSubscriberInterface
{
    public const ERROR_CODE = 'active_company_replaced';
    public const MESSAGE = 'Действие не выполнено: доступ к прежней компании закрыт, выбрана другая.';

    /**
     * Активную компанию из сессии эти маршруты не используют: компанию называет сам запрос (выбор,
     * приглашение, назначение партнёра, `{id}` своей компании) или её ещё нет (создание).
     */
    private const EXPLICIT_COMPANY_ROUTES = [
        'company_set_active',
        'company_invite_accept',
        'company_new',
        'company_edit',
        'company_tax_profile_save',
        'company_tax_profile_delete',
        'company_consolidation_save',
        'company_delete',
        'company_restore',
        'partner_manage',
        'partner_cash',
        'partner_cash_api',
    ];

    public function __construct(
        private readonly Security $security,
        private readonly ActiveCompanyService $activeCompany,
        private readonly UrlGeneratorInterface $urls,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // После firewall (8): пользователь и сессия известны, вход и выход уже обработаны.
        return [KernelEvents::REQUEST => ['onKernelRequest', -8]];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $route = $request->attributes->get('_route');
        if (!$event->isMainRequest()
            || $request->isMethodSafe()
            || \in_array($route, self::EXPLICIT_COMPANY_ROUTES, true)
            || 'main' !== $this->security->getFirewallConfig($request)?->getName()
            || !$this->security->getUser() instanceof User) {
            return;
        }

        try {
            $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        } catch (NotFoundHttpException|SessionNotFoundException) {
            return;
        }
        if (!$this->activeCompany->isReplacedNoticePending($companyId)) {
            return;
        }

        $this->logger->info('Активная компания заменена — изменяющий запрос отклонён', ['companyId' => $companyId, 'route' => $route, 'method' => $request->getMethod()]);

        if (ClientFormat::wantsJson($request) || !ClientFormat::isPageNavigation($request)) {
            $message = self::MESSAGE.' Обновите страницу.';
            // `message` верхнего уровня — для legacy-скриптов, читающих data.message.
            $event->setResponse(new JsonResponse(['error' => ['code' => self::ERROR_CODE, 'message' => $message], 'message' => $message], Response::HTTP_CONFLICT));

            return;
        }

        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('error', self::MESSAGE);
        }
        $event->setResponse(new RedirectResponse($this->urls->generate('app_home_index'), Response::HTTP_SEE_OTHER));
    }
}
