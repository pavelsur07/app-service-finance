<?php

declare(strict_types=1);

namespace App\Company\Controller\Counterparty;

use App\Company\Security\ModuleAccess;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Оболочка острова `counterparties`. */
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
final class CounterpartyNormalizeController extends AbstractController
{
    #[Route('/counterparties/display-names/normalize', name: 'counterparty_normalize_preview', methods: ['GET'])]
    public function __invoke(): Response
    {
        return $this->render('counterparty/page.html.twig', ['page' => 'normalize', 'title' => 'Нормализация названий контрагентов']);
    }
}
