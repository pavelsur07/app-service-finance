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
 * Изменяющий запрос выполняется в активной компании из сессии, а страница, с которой он отправлен, могла
 * быть открыта в другой: пользователь переключился в соседней вкладке или доступ закрыли и
 * `ActiveCompanyService` выбрал замену. Тогда запрос отклоняется, иначе данные попали бы не в ту компанию.
 * Компанию страницы присылает `assets/page_company.js`. Запрос без неё (JS не загрузился) отклоняется,
 * только пока пользователь не видел уведомления о замене.
 * Форме — redirect на главную с сообщением; скрипту и `/api/` — 409.
 * Только firewall `main`: у SPA и внешних API свои сессии и выбор компании.
 */
final class StalePageWriteSubscriber implements EventSubscriberInterface
{
    public const PAGE_COMPANY_FIELD = '_page_company';
    public const PAGE_COMPANY_HEADER = 'X-Page-Company';

    /**
     * Активную компанию из сессии эти маршруты не используют: компанию называет сам запрос (выбор,
     * приглашение, назначение партнёра, подключение MCP, `{id}` своей компании), её ещё нет (создание)
     * или она ни при чём (личные настройки).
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
        'mcp_user_consent',
        'mcp_user_connection_revoke',
        'app_profile_password',
        'app_ui_mode_switch',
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
        if (!$event->isMainRequest() || $request->isMethodSafe()) {
            return;
        }
        // Служебное поле контроллеру не передаём: часть из них разбирает тело формы целиком.
        $pageCompanyId = $request->headers->get(self::PAGE_COMPANY_HEADER) ?? $request->request->all()[self::PAGE_COMPANY_FIELD] ?? null;
        $request->request->remove(self::PAGE_COMPANY_FIELD);

        $route = $request->attributes->get('_route');
        if (\in_array($route, self::EXPLICIT_COMPANY_ROUTES, true)
            || 'main' !== $this->security->getFirewallConfig($request)?->getName()
            || !$this->security->getUser() instanceof User) {
            return;
        }

        try {
            $active = $this->activeCompany->getActiveCompany();
        } catch (NotFoundHttpException|SessionNotFoundException) {
            return;
        }
        $companyId = (string) $active->getId();
        $replaced = $this->activeCompany->isReplacedNoticePending($companyId);
        if (null === $pageCompanyId ? !$replaced : $pageCompanyId === $companyId) {
            return;
        }

        [$code, $message] = $replaced
            ? ['active_company_replaced', 'Действие не выполнено: доступ к прежней компании закрыт, выбрана другая.']
            : ['company_changed', sprintf('Действие не выполнено: страница открыта для другой компании. Сейчас выбрана «%s».', $active->getName())];
        $this->logger->info('Страница другой компании — изменяющий запрос отклонён', ['companyId' => $companyId, 'code' => $code, 'route' => $route, 'method' => $request->getMethod()]);

        if (ClientFormat::wantsJson($request) || !ClientFormat::isPageNavigation($request)) {
            $message .= ' Откройте нужный раздел заново.';
            // `message` верхнего уровня — для legacy-скриптов, читающих data.message.
            $event->setResponse(new JsonResponse(['error' => ['code' => $code, 'message' => $message], 'message' => $message], Response::HTTP_CONFLICT));

            return;
        }

        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('error', $message);
        }
        $event->setResponse(new RedirectResponse($this->urls->generate('app_home_index'), Response::HTTP_SEE_OTHER));
    }
}
