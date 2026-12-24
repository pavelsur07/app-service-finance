<?php

declare(strict_types=1);

namespace App\Admin\Controller;

use App\Admin\Form\CompanyModulesType;
use App\Company\Entity\User;
use App\Company\Enum\CompanyModule;
use App\Company\Facade\CompanyFacade;
use App\Company\Facade\CompanyModules;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin/companies/{companyId}/modules', name: 'admin_company_modules', methods: ['GET', 'POST'])]
#[IsGranted('ROLE_ADMIN')]
final class CompanyModulesController extends AbstractController
{
    public function __invoke(string $companyId, Request $request, CompanyFacade $companies, CompanyModules $modules): Response
    {
        $company = Uuid::isValid($companyId) ? $companies->findById($companyId) : null;
        if (null === $company || $company->isDeletionRequested()) {
            throw $this->createNotFoundException();
        }
        $all = array_values(CompanyModule::choices());
        $disabled = $modules->disabled($companyId);
        $form = $this->createFormBuilder(null, ['csrf_token_id' => 'company_modules_'.$companyId.'_'.implode('_', $disabled)])
            ->add('modules', CompanyModulesType::class, ['data' => array_values(array_diff($all, $disabled))])
            ->getForm();
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $actor = $this->getUser();
            \assert($actor instanceof User);
            $modules->replace($companyId, array_values(array_diff($all, $form->get('modules')->getData())), (string) $actor->getId());
            $this->addFlash('success', 'Модули кабинета сохранены.');

            return $this->redirectToRoute('admin_company_modules', ['companyId' => $companyId]);
        }

        return $this->render('admin/users/modules.html.twig', ['form' => $form, 'company' => $company]);
    }
}
