<?php

namespace App\Controller;

use App\Entity\Alergias;
use App\Entity\Audit;
use App\Entity\Consulta;
use App\Entity\HistoriaPaciente;
use App\Entity\Paciente;
use App\Entity\PacienteCondiciones;
use App\Entity\PacienteDiscapacidades;
use App\Entity\PacienteEnfermedades;
use App\Entity\PacienteInmunizaciones;
use App\Entity\Prescripciones;
use App\Entity\StatusRecord;
use App\Entity\Vitales;
use App\Enum\AuditTipos;
use App\Enum\PrescripcionesEstados;
use App\Exception\BusinessRuleException;
use App\Form\PacienteType;
use App\Repository\HistoriaPacienteRepository;
use App\Repository\PacienteRepository;
use App\Repository\StatusRecordRepository;
use App\Service\AuditService;
use App\Service\FileUploader;
use App\Service\PatientProcessor;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\String\Slugger\SluggerInterface;
use App\DataTable\Type\PacienteTableType;
use Doctrine\ORM\QueryBuilder;
use Omines\DataTablesBundle\DataTableFactory;
use Omines\DataTablesBundle\Adapter\Doctrine\ORMAdapter;
use Omines\DataTablesBundle\Column\TextColumn;
use Omines\DataTablesBundle\Column\TwigColumn;

#[Route('/paciente')]
final class PacienteController extends AbstractController
{
    #[Route('/autocomplete-paciente', name: 'app_paciente_autocomplete', methods: ['GET'])]
    public function search(Request $request, PacienteRepository $repository): JsonResponse
    {
        $query = (string) $request->query->get('q', '');
        if (trim($query) === '') {
            return new JsonResponse(['results' => []]);
        }

        $pacientes = $repository->findByNombreLike($query);

        $results = [];
        foreach ($pacientes as $p) {
            $formattedCedula = is_numeric($p->getCedula())
                ? number_format((float) $p->getCedula(), 0, ',', '.')
                : $p->getCedula();

            $results[] = [
                'id' => $p->getId(),
                'text' => sprintf('%s %s (%s-%s)', $p->getNombre(), $p->getApellido(), $p->getTipoDocumento(), $formattedCedula)
            ];
        }

        return new JsonResponse(['results' => $results]);
    }

    #[Route(name: 'app_paciente_index', methods: ['GET', 'POST'])]
    public function index(Request $request, DataTableFactory $dataTableFactory): Response
    {
        $table = $dataTableFactory->createFromType(PacienteTableType::class, [], ['pageLength' => 5])
            ->handleRequest($request);

        if ($table->isCallback()) {
            return $table->getResponse();
        }

        return $this->render('paciente/index.html.twig', [
            'datatable' => $table,
        ]);
    }

    #[Route('/new', name: 'app_paciente_new', methods: ['GET', 'POST'])]
    public function new(Request $request, PatientProcessor $patientProcessor, AuditService $auditService): Response
    {
        $paciente = new Paciente();
        $form = $this->createForm(PacienteType::class, $paciente);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                // dejar que el servicio procese el form
                $paciente->setFallecido(0);
                $patientProcessor->processFormSubmission($paciente, $form->get('foto')->getData());

                $name = $paciente->getNombre();
                $auditService->persistAndFlushAudit(
                    AuditTipos::PATIENT_NEW,
                    "Nueva registro de paciente: $name",
                    $paciente,
                    null
                );

                $this->addFlash('success', 'Registro Agregado.');
                return $this->redirectToRoute('app_paciente_show', ['id' => $paciente->getId()], Response::HTTP_SEE_OTHER);

            } catch (BusinessRuleException $e) {
                //Obtener el mensaje especifico y mostrar el error
                $form->addError(new FormError($e->getMessage()));
            }
        }

        return $this->render('paciente/new.html.twig', [
            'paciente' => $paciente,
            'form' => $form,
        ]);
    }

    #[Route('/{id}', name: 'app_paciente_show', methods: ['GET'])]
    public function show(Paciente $paciente, HistoriaPacienteRepository $historiaPacienteRepository, StatusRecordRepository $statusRecordRepository, EntityManagerInterface $entityManager): Response
    {
        if ($paciente->getStatus() == $statusRecordRepository->getRemove()){
            $this->addFlash('danger', 'Registro no encontrado.');
            return $this->redirectToRoute('app_paciente_index', [], Response::HTTP_SEE_OTHER);
        }

        //vitales
        $vitales = $entityManager->getRepository(Vitales::class)->getActivesforTable($paciente->getId());

        //prescripciones
        $prescripcionesActivas = $entityManager->getRepository(Prescripciones::class)->getActivesforTableByState($paciente->getId(), PrescripcionesEstados::ACTIVE);
        $prescripcionesInactivas = $entityManager->getRepository(Prescripciones::class)->getActivesforTableByNotState($paciente->getId(), PrescripcionesEstados::ACTIVE);

        //alergias
        $alergias = $entityManager->getRepository(Alergias::class)->getActivesforTable($paciente->getId());

        //condiciones
        $condiciones = $entityManager->getRepository(PacienteCondiciones::class)->getActivesforTable($paciente->getId());

        //enfermedades
        $enfermedades = $entityManager->getRepository(PacienteEnfermedades::class)->getActivesforTable($paciente->getId());

        //discapacidades
        $discapacidades = $entityManager->getRepository(PacienteDiscapacidades::class)->getActivesforTable($paciente->getId());

        //inmunizaciones
        $inmunizaciones = $entityManager->getRepository(PacienteInmunizaciones::class)->getActivesforTable($paciente->getId());

        //historial completo
        $allHistory = $entityManager->getRepository(Audit::class)->findBy([
            'paciente' => $paciente->getId(),
            'status' => $entityManager->getRepository(StatusRecord::class)->getActive()
        ], ['id' => 'DESC']);

        return $this->render('paciente/show.html.twig', [
            'paciente' => $paciente,
            'vitales' => $vitales,
            'prescripcionesActivas' => $prescripcionesActivas,
            'prescripcionesInactivas' => $prescripcionesInactivas,
            'alergias' => $alergias,
            'condiciones' => $condiciones,
            'enfermedades' => $enfermedades,
            'discapacidades' => $discapacidades,
            'inmunizaciones' => $inmunizaciones,
            'allHistory' => $allHistory,
        ]);
    }

    #[Route('/{id}/edit', name: 'app_paciente_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, Paciente $paciente, AuditService $auditService, PatientProcessor $patientProcessor, StatusRecordRepository $statusRecordRepository): Response
    {
        if ($paciente->getStatus() == $statusRecordRepository->getRemove()){
            $this->addFlash('danger', 'Registro no encontrado.');
            return $this->redirectToRoute('app_paciente_index', [], Response::HTTP_SEE_OTHER);
        }

        if ($paciente->isFallecido()) {
            $this->addFlash('danger', 'No se puede editar un paciente que ha fallecido.');
            return $this->redirectToRoute('app_paciente_show', ['id' => $paciente->getId()]);
        }

        $form = $this->createForm(PacienteType::class, $paciente);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // GUARD: If this is an AJAX request from our Stimulus controller, DO NOT SAVE.
            // Skip this block and let it fall through to the render() method at the bottom.
            if ($request->headers->get('X-Requested-With') !== 'XMLHttpRequest') {

                try {
                    // dejar que el servicio procese el form

                    $patientProcessor->processFormSubmission($paciente, $form->get('foto')->getData());

                    $auditService->persistEditionAndFlushAudit(
                        $paciente,
                        AuditTipos::PATIENT_EDIT,
                        $paciente,
                        null
                    );

                    $this->addFlash('success', 'Registro Editado.');
                    return $this->redirectToRoute('app_paciente_show', ['id' => $paciente->getId()], Response::HTTP_SEE_OTHER);

                } catch (BusinessRuleException $e) {
                    //Obtener el mensaje especifico y mostrar el error
                    $form->addError(new FormError($e->getMessage()));
                }

            }
        }

        return $this->render('paciente/edit.html.twig', [
            'paciente' => $paciente,
            'form' => $form,
        ]);
    }

    #[Route('/{id}/anular-fallecimiento', name: 'app_paciente_anular_fallecimiento', methods: ['POST'])]
    public function anularFallecimiento(Request $request, Paciente $paciente, EntityManagerInterface $entityManager, \App\Service\AuditService $auditService): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        if ($this->isCsrfTokenValid('revoke_death'.$paciente->getId(), $request->getPayload()->getString('_token'))) {
            $motivo = $request->getPayload()->getString('motivo_revocacion', 'Sin motivo especificado.');

            $paciente->setFallecido(false);
            $paciente->setFechaFallecimiento(null);

            $auditService->persistAudit(
                tipo: \App\Enum\AuditTipos::DEATH_STATUS_REVOKED,
                mensaje: 'Se revoco el estado de defuncion por error de carga. Motivo: ' . $motivo,
                paciente: $paciente
            );

            $entityManager->flush();
            $this->addFlash('success', 'El estado de fallecimiento ha sido revocado exitosamente.');
        }

        return $this->redirectToRoute('app_paciente_show', ['id' => $paciente->getId()], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}', name: 'app_paciente_delete', methods: ['POST'])]
    public function delete(Request $request, Paciente $paciente, EntityManagerInterface $entityManager): Response
    {
        if ($this->isCsrfTokenValid('delete'.$paciente->getId(), $request->getPayload()->getString('_token'))) {
            $entityManager->remove($paciente);
            $entityManager->flush();
        }

        return $this->redirectToRoute('app_paciente_index', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}/generate-link-code', name: 'app_paciente_generate_link_code', methods: ['POST'])]
    public function generateLinkCode(Request $request, Paciente $paciente, EntityManagerInterface $entityManager, \App\Service\AuditService $auditService): Response
    {
        $consultaId = $request->request->getInt('_consulta_id');
        $targetConsulta = null;
        if ($consultaId > 0) {
            $candidate = $entityManager->getRepository(Consulta::class)->find($consultaId);
            if ($candidate && $candidate->getPaciente()?->getId() === $paciente->getId()) {
                $targetConsulta = $candidate;
            }
        }

        $redirectToOrigin = fn(array $extraParams = []): Response => $targetConsulta
            ? $this->redirectToRoute('app_consulta_show', ['id' => $targetConsulta->getId(), ...$extraParams], Response::HTTP_SEE_OTHER)
            : $this->redirectToRoute('app_paciente_show', ['id' => $paciente->getId(), ...$extraParams], Response::HTTP_SEE_OTHER);

        if ($paciente->getExternalProfile() !== null) {
            $this->addFlash('error', 'El paciente ya se encuentra vinculado a una cuenta web.');
            return $redirectToOrigin();
        }

        if ($paciente->isFallecido()) {
            $this->addFlash('error', 'No es posible generar códigos de acceso web para un paciente fallecido.');
            return $redirectToOrigin();
        }

        $submittedToken = $request->request->get('_token');
        if ($this->isCsrfTokenValid('generate_code' . $paciente->getId(), $submittedToken)) {
            $codigo = strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
            $paciente->setCodigoVinculacion($codigo);
            $paciente->setCodigoVinculacionExpiresAt(new \DateTime('+48 hours'));

            $auditService->persistAudit(
                tipo: \App\Enum\AuditTipos::PATIENT_LINK_CODE_GENERATED,
                mensaje: 'Se generó un código de vinculación web (validez 48h).',
                paciente: $paciente,
                consulta: $targetConsulta,
            );

            $entityManager->flush();
            $this->addFlash('success', 'Codigo de vinculacion generado: ' . $codigo);

            return $redirectToOrigin(['web_access' => 1]);
        }

        $this->addFlash('error', 'Token invalido.');
        return $redirectToOrigin();
    }
}

