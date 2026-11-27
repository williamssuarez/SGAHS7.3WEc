<?php

namespace App\Controller;

use App\DataTable\Type\ConsultaTableType;
use App\Entity\Alergias;
use App\Entity\Audit;
use App\Entity\Citas;
use App\Entity\Consulta;
use App\Entity\Especialidades;
use App\Entity\InternalProfile;
use App\Entity\PacienteCondiciones;
use App\Entity\PacienteDiscapacidades;
use App\Entity\PacienteEnfermedades;
use App\Entity\PacienteInmunizaciones;
use App\Entity\Prescripciones;
use App\Entity\StatusRecord;
use App\Entity\User;
use App\Entity\Vitales;
use App\Enum\AuditTipos;
use App\Enum\CitasEstados;
use App\Enum\ConsultaEstados;
use App\Enum\PrescripcionesEstados;
use App\Exception\BusinessRuleException;
use App\Form\ConsultaActiveType;
use App\Form\ConsultaCancelType;
use App\Form\ConsultaPendingType;
use App\Repository\CitasRepository;
use App\Repository\ConsultaRepository;
use App\Service\AuditService;
use App\Service\AppointmentReassignService;
use Omines\DataTablesBundle\DataTableFactory;
use Symfony\Component\HttpFoundation\JsonResponse;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\SyslogUdp\UdpSocket;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/consulta')]
#[IsGranted('ROLE_DOCTOR')]
final class ConsultaController extends AbstractController
{
    #[Route('/pending', name: 'app_consulta_pendientes_index', methods: ['GET'])]
    public function indexPendientes(): Response
    {
        return $this->redirectToRoute('app_consulta_index', ['state' => 'jornada'], Response::HTTP_SEE_OTHER);
    }

    #[Route('/active', name: 'app_consulta_activas_index', methods: ['GET'])]
    public function indexActivas(): Response
    {
        return $this->redirectToRoute('app_consulta_index', ['state' => 'active'], Response::HTTP_SEE_OTHER);
    }

    #[Route(name: 'app_consulta_index', methods: ['GET', 'POST'])]
    public function index(
        Request $request,
        ConsultaRepository $consultaRepository,
        CitasRepository $citasRepository,
        EntityManagerInterface $entityManager,
        DataTableFactory $dataTableFactory
    ): Response {
        $allowedStates = ['jornada', 'active', 'pending', 'finished', 'canceled', 'all'];
        $rawState = $request->query->get('state', 'jornada');
        $state = is_string($rawState) && in_array($rawState, $allowedStates, true) ? $rawState : 'jornada';
        $isHistoricalView = in_array($state, ['finished', 'canceled', 'all'], true);

        [$startDate, $endDate, $isAllRange, $presetDates] = $this->resolveHistoryDateRange($request);

        $user = $entityManager->getRepository(User::class)->find($this->getUser());
        $doctorProfile = $user?->getInternalProfile();

        $table = $dataTableFactory->createFromType(ConsultaTableType::class, [
            'doctorProfile' => $doctorProfile,
            'state' => $isHistoricalView ? $state : 'finished',
            'startDate' => $startDate,
            'endDate' => $endDate,
        ], ['pageLength' => 10])->handleRequest($request);

        if ($table->isCallback()) {
            return $table->getResponse();
        }

        if ($request->isMethod('POST')) {
            throw new MethodNotAllowedHttpException(['GET'], 'Método POST no permitido fuera de callbacks DataTables.');
        }

        $tz = new \DateTimeZone('America/Caracas');
        $todayStart = new \DateTime('today 00:00:00', $tz);
        $todayEnd = new \DateTime('today 23:59:59', $tz);

        $counts = $doctorProfile
            ? $consultaRepository->getSummaryCountsForDoctor($doctorProfile, $todayStart, $todayEnd)
            : ['active' => 0, 'pending' => 0, 'finished' => 0, 'canceled' => 0, 'total' => 0, 'finishedToday' => 0];

        $citasProgramadas = $doctorProfile
            ? $citasRepository->findPendingExpectedAppointmentsForDoctor($doctorProfile, $todayStart)
            : [];

        $activeConsultas = ($doctorProfile && in_array($state, ['jornada', 'active'], true))
            ? $consultaRepository->findQueueByStateForDoctor($doctorProfile, ConsultaEstados::ACTIVE, 'DESC')
            : [];

        $pendingConsultas = ($doctorProfile && in_array($state, ['jornada', 'pending'], true))
            ? $consultaRepository->findQueueByStateForDoctor($doctorProfile, ConsultaEstados::PENDING, 'ASC')
            : [];

        return $this->render('consulta/index.html.twig', [
            'currentState' => $state,
            'isHistoricalView' => $isHistoricalView,
            'doctorProfile' => $doctorProfile,
            'counts' => $counts,
            'activeConsultas' => $activeConsultas,
            'pendingConsultas' => $pendingConsultas,
            'citasProgramadas' => $citasProgramadas,
            'datatable' => $table,
            'startDate' => $startDate?->format('Y-m-d') ?? '',
            'endDate' => $endDate?->format('Y-m-d') ?? '',
            'isAllRange' => $isAllRange,
            'presetDates' => $presetDates,
        ]);
    }

    #[Route('/new-pending', name: 'app_consulta_new_pending', methods: ['GET', 'POST'])]
    public function newPending(Request $request, EntityManagerInterface $entityManager, AuditService $auditService): Response
    {
        $consultum = new Consulta();
        $consultum->setFechaInicio(new \DateTime('now', new \DateTimeZone('UTC')));
        $form = $this->createForm(ConsultaPendingType::class, $consultum);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {

            $checkConsulta = $entityManager->getRepository(Consulta::class)->findOneBy([
                'status' => $entityManager->getRepository(StatusRecord::class)->getActive(),
                'estadoConsulta' => ConsultaEstados::PENDING,
                'paciente' => $consultum->getPaciente(),
            ]);
            if ($checkConsulta) {
                $this->addFlash('error', 'Este paciente ya se encuentra en la sala de espera.');
                return $this->redirectToRoute('app_consulta_index', [], Response::HTTP_SEE_OTHER);
            }

            $user = $entityManager->getRepository(User::class)->find($this->getUser());
            $consultum->setDoctor($user->getInternalProfile());
            $consultum->setEstadoConsulta(ConsultaEstados::PENDING);
            $entityManager->persist($consultum);

            $auditService->persistAudit(
                AuditTipos::CONSULT_PENDING,
                "Consulta programada exitosamente.",
                $consultum->getPaciente(),
                $consultum
            );

            $entityManager->flush();

            $this->addFlash('success', 'Consulta Programada.');
            return $this->redirectToRoute('app_consulta_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('consulta/new.html.twig', [
            'consultum' => $consultum,
            'form' => $form,
            'consultaLabel' => 'Nueva Consulta Pendiente'
        ]);
    }

    #[Route('/new-active', name: 'app_consulta_new_active', methods: ['GET', 'POST'])]
    public function newActive(Request $request, EntityManagerInterface $entityManager, AuditService $auditService): Response
    {
        $consultum = new Consulta();
        $consultum->setFechaInicio(new \DateTime('now', new \DateTimeZone('UTC')));
        $form = $this->createForm(ConsultaActiveType::class, $consultum);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {

            $user = $entityManager->getRepository(User::class)->find($this->getUser());

            $checkConsulta = $entityManager->getRepository(Consulta::class)->findOneBy([
                'status' => $entityManager->getRepository(StatusRecord::class)->getActive(),
                'estadoConsulta' => ConsultaEstados::ACTIVE,
                'paciente' => $consultum->getPaciente(),
            ]);
            if ($checkConsulta) {
                $this->addFlash('error', 'Este paciente ya tiene una consulta en progreso.');
                return $this->redirectToRoute('app_consulta_index', ['state' => 'active'], Response::HTTP_SEE_OTHER);
            }

            $checkDoctorConsulta = $entityManager->getRepository(Consulta::class)->findOneBy([
                'status' => $entityManager->getRepository(StatusRecord::class)->getActive(),
                'estadoConsulta' => ConsultaEstados::ACTIVE,
                'doctor' => $user->getInternalProfile(),
            ]);
            if ($checkDoctorConsulta) {
                $this->addFlash('error', 'No puedes iniciar una nueva consulta porque ya tienes otra en progreso. Por favor, finalízala primero.');
                return $this->redirectToRoute('app_consulta_index', ['state' => 'active'], Response::HTTP_SEE_OTHER);
            }

            $consultum->setDoctor($user->getInternalProfile());
            $consultum->setEstadoConsulta(ConsultaEstados::ACTIVE);
            $entityManager->persist($consultum);

            $auditService->persistAudit(
                AuditTipos::CONSULT_ACTIVE,
                "Consulta iniciada exitosamente.",
                $consultum->getPaciente(),
                $consultum
            );
            $entityManager->flush();
            $this->addFlash('success', 'Consulta Creada e Iniciada.');
            return $this->redirectToRoute('app_consulta_show', ['id' => $consultum->getId()], Response::HTTP_SEE_OTHER);
        }

        return $this->render('consulta/new.html.twig', [
            'consultum' => $consultum,
            'form' => $form,
            'consultaLabel' => 'Nueva Consulta Activa'
        ]);
    }

    #[Route('/api/doctores-disponibles/{id}', name: 'app_consulta_api_doctores_disponibles', methods: ['GET'])]
    public function apiDoctoresDisponibles(
        Especialidades $especialidad,
        AppointmentReassignService $reassignService
    ): JsonResponse {
        $doctors = $reassignService->getEligibleDoctors($especialidad);
        return $this->json($doctors);
    }

    #[Route('/doctor/batch-reassign', name: 'app_consulta_batch_reassign', methods: ['POST'])]
    public function batchReassign(
        Request $request,
        AppointmentReassignService $reassignService,
        EntityManagerInterface $em
    ): Response {
        $targetDoctorId = $request->request->get('target_doctor_id');
        $motivo = trim($request->request->get('motivo_batch', ''));

        if (!$targetDoctorId || empty($motivo)) {
            $this->addFlash('error', 'Debe seleccionar el médico sustituto y especificar el motivo de contingencia.');
            return $this->redirectToRoute('app_consulta_index');
        }

        $user = $em->getRepository(User::class)->find($this->getUser());
        $originDoctor = $user?->getInternalProfile();

        $customOriginId = $request->request->get('origin_doctor_id');
        if ($customOriginId && $this->isGranted('ROLE_ADMIN')) {
            $originDoctor = $em->getRepository(InternalProfile::class)->find($customOriginId);
        }

        if (!$originDoctor) {
            $this->addFlash('error', 'No se encontró el perfil del médico origen.');
            return $this->redirectToRoute('app_consulta_index');
        }

        $targetDoctor = $em->getRepository(InternalProfile::class)->find($targetDoctorId);
        if (!$targetDoctor) {
            $this->addFlash('error', 'El médico de destino seleccionado no es válido.');
            return $this->redirectToRoute('app_consulta_index');
        }

        try {
            $result = $reassignService->batchReassignDoctorToday($originDoctor, $targetDoctor, $motivo, $user);
            $this->addFlash('success', sprintf(
                'Contingencia aplicada: %d pacientes transferidos al Dr. %s %s (%d en sala de espera, %d citas de hoy).',
                $result['total'],
                $targetDoctor->getNombre(),
                $targetDoctor->getApellido(),
                $result['consultas'],
                $result['citas']
            ));
        } catch (\Exception $e) {
            $this->addFlash('error', 'Error al ejecutar contingencia masiva: ' . $e->getMessage());
        }

        return $this->redirectToRoute('app_consulta_index');
    }

    #[Route('/{id}/reassign', name: 'app_consulta_reassign', methods: ['POST'])]
    public function reassign(
        Request $request,
        Consulta $consulta,
        AppointmentReassignService $reassignService,
        EntityManagerInterface $em
    ): Response {
        $this->assertConsultaAccess($consulta, $em);

        $doctorId = $request->request->get('doctor_id');
        $motivo = trim($request->request->get('motivo_reasignacion', ''));

        if (!$doctorId || empty($motivo)) {
            $this->addFlash('error', 'Debe seleccionar un médico de destino y proporcionar un motivo obligatorio.');
            return $this->redirectToRoute('app_consulta_index');
        }

        $newDoctor = $em->getRepository(InternalProfile::class)->find($doctorId);
        if (!$newDoctor) {
            $this->addFlash('error', 'El médico seleccionado no es válido.');
            return $this->redirectToRoute('app_consulta_index');
        }

        try {
            $user = $em->getRepository(User::class)->find($this->getUser());
            $reassignService->reassignConsulta($consulta, $newDoctor, $motivo, $user);
            $this->addFlash('success', sprintf('Paciente derivado exitosamente al Dr. %s %s.', $newDoctor->getNombre(), $newDoctor->getApellido()));
        } catch (\Exception $e) {
            $this->addFlash('error', 'Error al derivar paciente: ' . $e->getMessage());
        }

        return $this->redirectToRoute('app_consulta_index');
    }

    #[Route('/{id}', name: 'app_consulta_show', methods: ['GET'])]
    public function show(Consulta $consultum, EntityManagerInterface $entityManager): Response
    {
        $this->assertConsultaAccess($consultum, $entityManager);

        $paciente = $consultum->getPaciente();

        //vitales
        $vitales = $entityManager->getRepository(Vitales::class)->getActivesforTable($paciente->getId());
        $currentVitals = $entityManager->getRepository(Vitales::class)->getCurrentActiveVitalsforTable($paciente->getId());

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

        //historial de la consulta
        $consultHistory = $entityManager->getRepository(Audit::class)->findBy([
            'paciente' => $paciente->getId(),
            'consulta' => $consultum->getId(),
            'status' => $entityManager->getRepository(StatusRecord::class)->getActive()
        ], ['id' => 'DESC']);

        //historial completo
        $allHistory = $entityManager->getRepository(Audit::class)->findBy([
            'paciente' => $paciente->getId(),
            'status' => $entityManager->getRepository(StatusRecord::class)->getActive()
        ], ['id' => 'DESC']);

        return $this->render('consulta/show.html.twig', [
            'consultum' => $consultum,
            'paciente' => $consultum->getPaciente(),
            'vitales' => $vitales,
            'currentVitals' => $currentVitals,
            'prescripcionesActivas' => $prescripcionesActivas,
            'prescripcionesInactivas' => $prescripcionesInactivas,
            'alergias' => $alergias,
            'condiciones' => $condiciones,
            'enfermedades' => $enfermedades,
            'discapacidades' => $discapacidades,
            'inmunizaciones' => $inmunizaciones,
            'consultHistory' => $consultHistory,
            'allHistory' => $allHistory,
        ]);
    }

    #[Route('/{id}/edit', name: 'app_consulta_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, Consulta $consultum, EntityManagerInterface $entityManager): Response
    {
        $this->assertConsultaAccess($consultum, $entityManager);

        if ($consultum->getEstadoConsulta() !== ConsultaEstados::PENDING) {
            $this->addFlash('warning', 'Solo es posible editar consultas en espera (pendientes).');
            return $this->redirectToRoute('app_consulta_show', ['id' => $consultum->getId()], Response::HTTP_SEE_OTHER);
        }

        if ($consultum->getFechaInicio() !== null && $consultum->getFechaInicio()->getTimezone()->getName() !== 'UTC') {
            $normalizedFecha = clone $consultum->getFechaInicio();
            $normalizedFecha->setTimezone(new \DateTimeZone('UTC'));
            $consultum->setFechaInicio($normalizedFecha);
        }

        $form = $this->createForm(ConsultaPendingType::class, $consultum);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->flush();

            $this->addFlash('success', 'Consulta actualizada exitosamente.');
            return $this->redirectToRoute('app_consulta_show', ['id' => $consultum->getId()], Response::HTTP_SEE_OTHER);
        }

        return $this->render('consulta/edit.html.twig', [
            'consultum' => $consultum,
            'form' => $form,
        ]);
    }

    #[Route('/{id}/iniciar', name: 'app_consulta_iniciar', methods: ['POST'])]
    public function iniciar(Consulta $consulta, EntityManagerInterface $em, AuditService $auditService): Response
    {
        $doctorProfile = $this->assertConsultaAccess($consulta, $em);

        if ($consulta->getEstadoConsulta() !== ConsultaEstados::PENDING) {
            $this->addFlash('warning', 'Solo es posible iniciar consultas que se encuentran en espera (pendientes).');
            return $this->redirectToRoute('app_consulta_show', ['id' => $consulta->getId()], Response::HTTP_SEE_OTHER);
        }

        $checkConsulta = $em->getRepository(Consulta::class)->findOneBy([
            'status' => $em->getRepository(StatusRecord::class)->getActive(),
            'estadoConsulta' => ConsultaEstados::ACTIVE,
            'paciente' => $consulta->getPaciente(),
        ]);
        if ($checkConsulta) {
            $this->addFlash('error', 'Este paciente ya tiene una consulta en progreso.');
            return $this->redirectToRoute('app_consulta_index', ['state' => 'active'], Response::HTTP_SEE_OTHER);
        }

        if ($doctorProfile !== null) {
            $checkDoctorConsulta = $em->getRepository(Consulta::class)->findOneBy([
                'status' => $em->getRepository(StatusRecord::class)->getActive(),
                'estadoConsulta' => ConsultaEstados::ACTIVE,
                'doctor' => $doctorProfile,
            ]);
            if ($checkDoctorConsulta) {
                $this->addFlash('error', 'No puedes iniciar una nueva consulta porque ya tienes otra en progreso. Por favor, finalízala primero.');
                return $this->redirectToRoute('app_consulta_index', [], Response::HTTP_SEE_OTHER);
            }
        }

        if ($consulta->getDoctor() === null && $doctorProfile !== null) {
            $consulta->setDoctor($doctorProfile);
        }

        $consulta->setEstadoConsulta(ConsultaEstados::ACTIVE);
        $consulta->setFechaInicio(new \DateTime('now', new \DateTimeZone('UTC')));
        $em->persist($consulta);

        $auditService->persistAudit(
            AuditTipos::CONSULT_ACTIVE,
            "Consulta iniciada exitosamente.",
            $consulta->getPaciente(),
            $consulta
        );

        $em->flush();

        $this->addFlash('success', 'La consulta ha sido iniciada.');
        return $this->redirectToRoute('app_consulta_show', ['id' => $consulta->getId()]);
    }

    #[Route('/{id}/finalizar', name: 'app_consulta_finalizar', methods: ['POST'])]
    public function finalizar(Consulta $consulta, EntityManagerInterface $em, AuditService $auditService): Response
    {
        $this->assertConsultaAccess($consulta, $em);

        if ($consulta->getEstadoConsulta() !== ConsultaEstados::ACTIVE) {
            $this->addFlash('warning', 'Solo es posible finalizar consultas que se encuentran en progreso.');
            return $this->redirectToRoute('app_consulta_show', ['id' => $consulta->getId()], Response::HTTP_SEE_OTHER);
        }

        $consulta->setEstadoConsulta(ConsultaEstados::FINISHED);
        $consulta->setFechaFin(new \DateTime('now', new \DateTimeZone('UTC')));
        $em->persist($consulta);

        $cita = $em->getRepository(Citas::class)->findOneBy([
            'consulta' => $consulta->getId(),
            'status' => $em->getRepository(StatusRecord::class)->getActive()
        ]);

        if ($cita) {
            $cita->setEstadoCita(CitasEstados::COMPLETED);
            $em->persist($cita);
        }

        // 2. Audit the event
        $auditService->persistAudit(
            AuditTipos::CONSULT_FINISHED,
            "Consulta finalizada exitosamente.",
            $consulta->getPaciente(),
            $consulta
        );

        $em->flush();

        $this->addFlash('success', 'La consulta ha sido cerrada y guardada en el historial.');
        return $this->redirectToRoute('app_paciente_show', ['id' => $consulta->getPaciente()->getId()]);
    }

    #[Route('/{id}/cancel', name: 'app_consulta_cancel', methods: ['GET', 'POST'])]
    public function cancel(Request $request, Consulta $consultum, EntityManagerInterface $entityManager, AuditService $auditService): Response
    {
        $this->assertConsultaAccess($consultum, $entityManager);

        if ($consultum->getEstadoConsulta() !== ConsultaEstados::PENDING) {
            $this->addFlash('warning', 'No es posible cancelar una consulta en progreso, finalizada o cancelada.');
            return $this->redirectToRoute('app_consulta_show', ['id' => $consultum->getId()], Response::HTTP_SEE_OTHER);
        }

        $form = $this->createForm(ConsultaCancelType::class, $consultum);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $consultum->setEstadoConsulta(ConsultaEstados::CANCELED);
            $entityManager->persist($consultum);

            $razon = $consultum->getObservacion();
            $auditService->persistAudit(
                AuditTipos::CONSULT_CANCELED,
                "Consulta Cancelada: $razon.",
                $consultum->getPaciente(),
                $consultum
            );

            $entityManager->flush();

            $this->addFlash('success', 'Consulta Cancelada.');
            return $this->redirectToRoute('app_consulta_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('consulta/cancel.html.twig', [
            'entity' => $consultum,
            'form' => $form,
        ]);
    }

    #[Route('/{id}', name: 'app_consulta_delete', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function delete(Request $request, Consulta $consultum, EntityManagerInterface $entityManager): Response
    {
        if ($this->isCsrfTokenValid('delete'.$consultum->getId(), $request->getPayload()->getString('_token'))) {
            $statusRepo = $entityManager->getRepository(StatusRecord::class);
            $activeStatus = $statusRepo->getActive();

            if (
                $consultum->getStatus()?->getId() !== $activeStatus?->getId()
                || !in_array($consultum->getEstadoConsulta(), [ConsultaEstados::PENDING, ConsultaEstados::CANCELED], true)
                || $consultum->getCita() !== null
                || !$consultum->getVitales()->isEmpty()
            ) {
                $this->addFlash('error', 'No es posible eliminar una consulta en curso, finalizada o con citas/vitales asociados.');
                return $this->redirectToRoute('app_consulta_index', [], Response::HTTP_SEE_OTHER);
            }

            $consultum->setStatus($statusRepo->getRemove());
            $entityManager->flush();
            $this->addFlash('success', 'Consulta eliminada del listado operativo.');
        }

        return $this->redirectToRoute('app_consulta_index', [], Response::HTTP_SEE_OTHER);
    }

    /**
     * Valida que la consulta esté activa en StatusRecord y pertenezca al alcance del médico autenticado (o ROLE_ADMIN).
     */
    private function assertConsultaAccess(Consulta $consulta, EntityManagerInterface $em): ?InternalProfile
    {
        $activeStatus = $em->getRepository(StatusRecord::class)->getActive();
        if ($consulta->getStatus()?->getId() !== $activeStatus?->getId()) {
            throw $this->createNotFoundException('La consulta solicitada no se encuentra disponible.');
        }

        $user = $em->getRepository(User::class)->find($this->getUser());
        $doctorProfile = $user?->getInternalProfile();

        if ($this->isGranted('ROLE_ADMIN')) {
            return $doctorProfile;
        }

        if (!$doctorProfile) {
            throw $this->createAccessDeniedException('Su cuenta no posee un perfil médico activo.');
        }

        $assignedDoctor = $consulta->getDoctor();
        if ($assignedDoctor !== null) {
            if ($assignedDoctor->getId() !== $doctorProfile->getId()) {
                throw $this->createAccessDeniedException('No tiene permisos para acceder a esta consulta.');
            }

            return $doctorProfile;
        }

        $especialidad = $consulta->getEspecialidad();
        if ($especialidad === null || !$doctorProfile->getEspecialidades()->contains($especialidad)) {
            throw $this->createAccessDeniedException('No tiene permisos para acceder a esta consulta.');
        }

        return $doctorProfile;
    }

    /**
     * Resuelve el rango de fechas del histórico SSP (Últimos 30 días por defecto o todo si range=all).
     *
     * @return array{0: ?\DateTime, 1: ?\DateTime, 2: bool, 3: array<string, string>}
     */
    private function resolveHistoryDateRange(Request $request): array
    {
        $tz = new \DateTimeZone('America/Caracas');
        $today = new \DateTime('today', $tz);
        $presetDates = [
            'today' => $today->format('Y-m-d'),
            'last7Start' => (clone $today)->modify('-6 days')->format('Y-m-d'),
            'last30Start' => (clone $today)->modify('-29 days')->format('Y-m-d'),
            'monthStart' => $today->format('Y-m-01'),
        ];

        if ($request->query->get('range') === 'all') {
            return [null, null, true, $presetDates];
        }

        $defaultStart = (clone $today)->modify('-29 days');
        $startDate = $this->parseStrictYmd($request->query->get('startDate'), $defaultStart, false, $tz);
        $endDate = $this->parseStrictYmd($request->query->get('endDate'), $today, true, $tz);

        if ($startDate > $endDate) {
            [$startDate, $endDate] = [
                (clone $endDate)->setTime(0, 0, 0),
                (clone $startDate)->setTime(23, 59, 59),
            ];
        }

        return [$startDate, $endDate, false, $presetDates];
    }

    private function parseStrictYmd(mixed $raw, \DateTime $fallback, bool $endOfDay, \DateTimeZone $tz): \DateTime
    {
        if (!is_string($raw) || trim($raw) === '') {
            $dt = clone $fallback;
        } else {
            $trimmed = trim($raw);
            $parsed = \DateTime::createFromFormat('!Y-m-d', $trimmed, $tz);
            $errors = \DateTime::getLastErrors();
            $hasErrors = is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0);
            $dt = ($parsed && !$hasErrors && $parsed->format('Y-m-d') === $trimmed) ? $parsed : clone $fallback;
        }

        return $endOfDay ? $dt->setTime(23, 59, 59) : $dt->setTime(0, 0, 0);
    }
}
