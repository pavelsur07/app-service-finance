<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\PaymentPlan;

use App\Cash\Application\PaymentPlan\MaterializeRecurringPaymentPlansAction;
use App\Cash\Infrastructure\Query\PaymentTimelineQuery;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/api/cash/payment-calendar', name: 'api_cash_payment_calendar', methods: ['GET'])]
final class PaymentTimelineController extends AbstractController
{
    #[OA\Get(summary: 'Платёжный календарь по валютам и в рублёвом эквиваленте', tags: ['Cash'])]
    #[OA\Parameter(name: 'from', in: 'query', required: true, schema: new OA\Schema(type: 'string', format: 'date'))]
    #[OA\Parameter(name: 'to', in: 'query', required: true, schema: new OA\Schema(type: 'string', format: 'date'))]
    #[OA\Parameter(name: 'currency', in: 'query', description: 'ALL — оценка в RUB, либо код валюты', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'accounts[]', in: 'query', schema: new OA\Schema(type: 'array', items: new OA\Items(type: 'string', format: 'uuid')))]
    #[OA\Response(response: 200, description: 'Планы, остатки, курсы, исключённые валюты и разрывы по валютам и счетам на 60 дней; outside — отменённые планы и переводы периода вне прогноза', content: new OA\JsonContent(type: 'object', additionalProperties: true))]
    #[OA\Response(response: 404, description: 'Счёт недоступен')]
    #[OA\Response(response: 422, description: 'Неверный период или недоступная валюта')]
    public function __invoke(Request $request, ActiveCompanyService $active, MaterializeRecurringPaymentPlansAction $materialize, PaymentTimelineQuery $query): JsonResponse
    {
        $company = $active->getActiveCompany();
        $today = new \DateTimeImmutable('today');
        $from = \DateTimeImmutable::createFromFormat('!Y-m-d', $request->query->getString('from'));
        $to = \DateTimeImmutable::createFromFormat('!Y-m-d', $request->query->getString('to'));
        if (!$from || !$to || $from->format('Y-m-d') !== $request->query->get('from') || $to->format('Y-m-d') !== $request->query->get('to')
            || $from > $to || $from->diff($to)->days > 55 || $from->diff($today)->days > 3660) {
            throw new \DomainException('Укажите период до 56 дней в пределах 10 лет.');
        }
        $accounts = $request->query->all('accounts');
        foreach ($accounts as $account) {
            if (!is_string($account)) {
                throw $this->createNotFoundException();
            }
        }
        $materialize($company, min($from, $today), max($today->modify('+60 days'), $to));

        $accounts = array_values(array_unique($accounts));
        $view = $request->query->getString('currency', 'ALL');
        $data = $query($company, $from, $to, $today, $accounts, $view);

        return $this->json($data + ['outside' => $query->outside((string) $company->getId(), $from, $to, $accounts, $view)]);
    }
}
