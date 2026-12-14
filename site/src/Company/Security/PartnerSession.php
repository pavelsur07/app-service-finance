<?php

declare(strict_types=1);

namespace App\Company\Security;

use App\Company\Entity\User;
use App\Notification\DTO\EmailMessage;
use App\Notification\Service\NotificationRouter;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class PartnerSession
{
    public function __construct(private \Doctrine\DBAL\Connection $db, private NotificationRouter $sender, private RateLimiterFactory $partnerEmailLimiter)
    {
    }

    private static function identity(User $user, SessionInterface $session): string
    {
        return hash('sha256', implode('|', [$session->getId(), $user->getId(), $user->getEmail(), $user->getPassword()]));
    }

    public static function valid(User $user, SessionInterface $session): bool
    {
        return $session->get('partner_verified') === self::identity($user, $session) && $session->get('partner_expiry', 0) > time();
    }

    public function challenge(User $user, SessionInterface $session): void
    {
        $id = (string) $user->getId();
        $this->reserve('code:'.$id);
        $code = (string) random_int(100000, 999999);
        $ok = $this->db->executeStatement(<<<'SQL'
            INSERT INTO partner_challenge (user_id,binding,digest,expires_at,attempts,failures,window_start)
            VALUES (?,?,?,clock_timestamp()+interval '5 minutes',5,0,clock_timestamp())
            ON CONFLICT (user_id) DO UPDATE SET binding=excluded.binding,digest=excluded.digest,
                expires_at=excluded.expires_at,attempts=5,
                failures=CASE WHEN partner_challenge.window_start<=now()-interval '1 hour' THEN 0 ELSE partner_challenge.failures END,
                window_start=CASE WHEN partner_challenge.window_start<=now()-interval '1 hour' THEN now() ELSE partner_challenge.window_start END
            WHERE partner_challenge.failures<10 OR partner_challenge.window_start<=now()-interval '1 hour'
            SQL, [$id, self::identity($user, $session), password_hash($code, \PASSWORD_DEFAULT)]);
        if (!$ok) {
            throw new TooManyRequestsHttpException(3600);
        }
        $this->send((string) $user->getEmail(), 'Подтверждение входа в Ваш Финдир', 'Код входа '.$code.'. Действует 5 минут. Никому его не сообщайте.');
    }

    public function verify(User $user, SessionInterface $session, string $code): void
    {
        $binding = self::identity($user, $session);
        $id = (string) $user->getId();
        $valid = $this->db->transactional(function () use ($id, $binding, $code): bool {
            $digest = $this->db->fetchOne('SELECT digest FROM partner_challenge WHERE user_id=? AND binding=? AND attempts>0 AND failures<10 AND expires_at>clock_timestamp() FOR UPDATE', [$id, $binding]);
            if (!$digest) {
                return false;
            }
            if (!preg_match('/^[0-9]{6}$/D', $code) || !password_verify($code, $digest)) {
                $this->db->executeStatement('UPDATE partner_challenge SET attempts=attempts-1,failures=failures+1 WHERE user_id=?', [$id]);

                return false;
            }
            $this->db->delete('partner_challenge', ['user_id' => $id]);

            return true;
        });
        if (!$valid) {
            throw new AccessDeniedException();
        }
        $session->remove('partner_selection');
        $session->set('partner_verified', $binding);
        $session->set('partner_expiry', time() + 28800);
    }

    public function reserve(string $key): void
    {
        if (!$this->partnerEmailLimiter->create($key)->consume()->isAccepted()) {
            throw new TooManyRequestsHttpException(600);
        }
    }

    public function send(string $address, string $subject, string $message, ?string $link = null): void
    {
        try {
            if (!$this->sender->send('email', new EmailMessage($address, $subject, 'notifications/email/partner.html.twig', vars: ['message' => $message, 'link' => $link]))) {
                throw new ServiceUnavailableHttpException();
            }
        } catch (\Symfony\Component\Mailer\Exception\TransportExceptionInterface) {
            throw new ServiceUnavailableHttpException();
        }
    }
}
