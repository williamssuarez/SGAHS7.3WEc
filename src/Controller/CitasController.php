<?php

namespace App\Controller;

use App\Entity\Citas;
use App\Entity\Consulta;
use App\Entity\Consultorios;
use App\Entity\Especialidades;
use App\Entity\InternalProfile;
use App\Entity\User;
use App\Entity\StatusRecord;
use App\Enum\AuditTipos;
use App\Enum\CitasEstados;
use App\Enum\ConsultaEstados;
use App\Enum\ConsultaTipos;
use App\Form\CitasType;
use App\Repository\CitasRepository;
use App\Service\AuditService;
use App\Service\AppointmentReassignService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Composer\XdebugHandler\Status;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/citas')]
final class CitasController extends AbstractController
{
    #[Route('/expected', name: 'app_citas_index_expected', methods: ['GET'])]
    public function indexExpected(): Response
    {
        return $this->redirectToRoute('app_citas_index_list', ['state' => 'expected']);
    }

    #[Route('/check-in', name: 'app_citas_index_checkin', methods: ['GET'])]
    public function indexCheckIn(): Response
    {
        return $this->redirectToRoute('app_citas_index_list', ['state' => 'checked_in']);
    }

    #[Route('/complete', name: 'app_citas_index_complete', methods: ['GET'])]
    public function indexCompleted(): Response
    {
        return $this->redirectToRoute('app_citas_index_list', ['state' => 'completed']);
    }

    #[Route('/canceled', name: 'app_citas_index_canceled', methods: ['GET'])]
    public function indexCanceled(): Response
    {
        return $this->redirectToRoute('app_citas_index_list', ['state' => 'canceled']);
    }

    #[Route('/listado', name: 'app_citas_index_list', methods: ['GET', 'POST'])]
    public function index(Request $request, \Doctrine\ORM\EntityManagerInterface $entityManager, \Omines\DataTablesBundle\DataTableFactory $dataTableFactory): Response
    {
        // Default values: today and 'expected' state
        $today = new \DateTimeImmutable('today');

        $startDate = $this->parseQueryDate($request->query->get('startDate'), $today, false);
        $endDate = $this->parseQueryDate($request->query->get('endDate'), $today, true);
        if ($startDate > $endDate) {
            [$startDate, $endDate] = [
                (clone $endDate)->setTime(0, 0, 0),
                (clone $startDate)->setTime(23, 59, 59),
            ];
        }

        $allowedStates = array_merge(CitasEstados::values(), ['all']);
        $state = $request->query->get('state', CitasEstados::EXPECTED->value);
        if (!in_array($state, $allowedStates, true)) {
            $state = CitasEstados::EXPECTED->value;
        }

        $table = $dataTableFactory->createFromType(\App\DataTable\Type\CitasTableType::class, [
            'startDate' => $startDate,
            'endDate' => $endDate,
            'state' => $state,
        ], ['pageLength' => 10])->handleRequest($request);

        if ($table->isCallback()) {
            return $table->getResponse();
        }

        if ($request->query->get('export') === 'pdf') {
            return $this->generatePdfReport($request, $entityManager, $startDate, $endDate, $state);
        }

        $summaryCounts = $entityManager->getRepository(Citas::class)->getSummaryCountsByState($startDate, $endDate);

        return $this->render('citas/index.html.twig', [
            'datatable' => $table,
            'currentState' => $state,
            'startDate' => $startDate->format('Y-m-d'),
            'endDate' => $endDate->format('Y-m-d'),
            'summaryCounts' => $summaryCounts,
            'presetDates' => [
                'today' => $today->format('Y-m-d'),
                'tomorrow' => $today->modify('+1 day')->format('Y-m-d'),
                'next7End' => $today->modify('+6 days')->format('Y-m-d'),
            ],
            'consultorios' => $entityManager->getRepository(Consultorios::class)->getActivesforSelect()->getQuery()->getResult(),
        ]);
    }

    #[Route('/{id}/show', name: 'app_citas_show', methods: ['GET'])]
    public function show(Request $request, Citas $cita, EntityManagerInterface $entityManager): Response
    {
        $filterParams = $this->extractFilterParams($request);
        if ($cita->getStatus() != $entityManager->getRepository(StatusRecord::class)->getActive()) {
            $this->addFlash('danger', 'No se pudo encontrar la información.');
            return $this->redirectToRoute('app_citas_index_list', $filterParams);
        }

        return $this->render('citas/show.html.twig', [
            'cita' => $cita,
            'paciente' => $cita->getPaciente(),
            'returnFilterParams' => $filterParams,
            'consultorios' => $entityManager->getRepository(Consultorios::class)->getActivesforSelect()->getQuery()->getResult(),
        ]);
    }

    #[Route('/{id}/check-in', name: 'app_citas_checkin', methods: ['POST'])]
    public function checkIn(Request $request, Citas $cita, EntityManagerInterface $em, AuditService $auditService): Response
    {
        $allowedRedirects = ['app_citas_index_list', 'app_citas_show', 'app_consulta_pendientes_index', 'app_consulta_index'];

        // 1. Prevent double check-ins
        if ($cita->getConsulta() !== null) {
            $this->addFlash('warning', 'Este paciente ya fue ingresado a la sala de espera.');
            return $this->redirectAfterAction($request, $cita, $allowedRedirects);
        }

        // 2. Change the Appointment Status
        $cita->setEstadoCita(CitasEstados::CHECKED_IN);

        // 3. Create the Consultation
        $consulta = new Consulta();
        $consulta->setPaciente($cita->getPaciente());
        $consulta->setFechaInicio(new \DateTime('now', new \DateTimeZone('UTC')));
        $consulta->setTipoConsulta(ConsultaTipos::CT_GENERAL);
        $consulta->setEstadoConsulta(ConsultaEstados::PENDING);
        $consulta->setEspecialidad($cita->getEspecialidad());
        $consulta->setDoctor($cita->getDoctor());

        // 4. Link them together!
        $cita->setConsulta($consulta);

        // 5. Audit the event using your awesome service
        $auditService->persistAudit(
            AuditTipos::RECEPTION_CHECKIN,
            "Paciente anunciado en recepción. Cita vinculada a una nueva consulta pendiente.",
            $cita->getPaciente(),
            $consulta
        );

        $em->persist($consulta);
        $em->flush();

        $this->addFlash('success', 'Paciente ingresado a la sala de espera exitosamente.');
        return $this->redirectAfterAction($request, $cita, $allowedRedirects);
    }

    #[Route('/{id}/canceled', name: 'app_citas_canceled', methods: ['POST'])]
    public function cancel(Request $request, Citas $cita, EntityManagerInterface $em, AuditService $auditService): Response
    {
        $allowedRedirects = ['app_citas_index_list', 'app_citas_show'];

        // 1. Retrieve the reason sent by the Stimulus controller
        $motivo = $request->request->get('motivo_cancelacion');

        if (!$motivo) {
            $this->addFlash('error', 'El motivo de cancelación es obligatorio.');
            return $this->redirectAfterAction($request, $cita, $allowedRedirects);
        }

        // 2. Update the Cita entity
        $cita->setEstadoCita(CitasEstados::CANCELED);
        $cita->setObservaciones($motivo);

        $message = 'Cita cancelada por motivo: ' . $motivo;
        $auditService->persistAudit(
            AuditTipos::RECEPTION_CANCELED,
            $message,
            $cita->getPaciente(),
            $cita->getConsulta()
        );

        $em->flush();
        $this->addFlash('success', 'La cita ha sido cancelada exitosamente.');

        return $this->redirectAfterAction($request, $cita, $allowedRedirects);
    }

    #[Route('/api/doctores-disponibles/{id}', name: 'app_citas_api_doctores_disponibles', methods: ['GET'])]
    public function apiDoctoresDisponibles(
        Especialidades $especialidad,
        AppointmentReassignService $reassignService
    ): JsonResponse {
        $doctors = $reassignService->getEligibleDoctors($especialidad);
        return $this->json($doctors);
    }

    #[Route('/{id}/reassign', name: 'app_citas_reassign', methods: ['POST'])]
    public function reassign(
        Request $request,
        Citas $cita,
        AppointmentReassignService $reassignService,
        EntityManagerInterface $em
    ): Response {
        $doctorId = $request->request->get('doctor_id');
        $motivo = trim($request->request->get('motivo_reasignacion', ''));
        $allowedRedirects = ['app_citas_index_list', 'app_citas_show', 'app_consulta_pendientes_index', 'app_consulta_index'];

        if (!$doctorId || empty($motivo)) {
            $this->addFlash('error', 'Debe seleccionar un médico de destino y suministrar el motivo de reasignación.');
            return $this->redirectAfterAction($request, $cita, $allowedRedirects);
        }

        $newDoctor = $em->getRepository(InternalProfile::class)->find($doctorId);
        if (!$newDoctor) {
            $this->addFlash('error', 'El médico seleccionado no es válido.');
            return $this->redirectAfterAction($request, $cita, $allowedRedirects);
        }

        try {
            $user = $em->getRepository(User::class)->find($this->getUser());
            $reassignService->reassignCita($cita, $newDoctor, $motivo, $user);
            $this->addFlash('success', sprintf('Cita reasignada al Dr. %s %s.', $newDoctor->getNombre(), $newDoctor->getApellido()));
        } catch (\Exception $e) {
            $this->addFlash('error', 'Error al reasignar cita: ' . $e->getMessage());
        }

        return $this->redirectAfterAction($request, $cita, $allowedRedirects);
    }

    #[Route('/{id}/reschedule-manual', name: 'app_citas_reschedule_manual', methods: ['POST'])]
    public function rescheduleManual(
        Request $request,
        Citas $cita,
        AppointmentReassignService $reassignService,
        EntityManagerInterface $em
    ): Response {
        $newDateStr = $request->request->get('nueva_fecha');
        $newStartStr = $request->request->get('nueva_hora_inicio');
        $newEndStr = $request->request->get('nueva_hora_fin');
        $newDoctorId = $request->request->get('doctor_id');
        $newConsultorioId = $request->request->get('consultorio_id');
        $motivo = trim($request->request->get('motivo_reprogramacion', ''));
        $allowedRedirects = ['app_citas_index_list', 'app_citas_show'];

        if (!$newDateStr || !$newStartStr || empty($motivo)) {
            $this->addFlash('error', 'La fecha, hora de inicio y motivo son obligatorios para reprogramar.');
            return $this->redirectAfterAction($request, $cita, $allowedRedirects);
        }

        try {
            $newDate = new \DateTime($newDateStr);
            $newStart = new \DateTime($newStartStr);
            $newEnd = $newEndStr ? new \DateTime($newEndStr) : (clone $newStart)->modify('+30 minutes');

            $newDoctor = $newDoctorId ? $em->getRepository(InternalProfile::class)->find($newDoctorId) : null;
            $newConsultorio = $newConsultorioId ? $em->getRepository(Consultorios::class)->find($newConsultorioId) : null;

            $user = $em->getRepository(User::class)->find($this->getUser());
            $reassignService->rescheduleCitaManually(
                $cita,
                $newDate,
                $newStart,
                $newEnd,
                $newDoctor,
                $newConsultorio,
                $motivo,
                $user
            );

            $this->addFlash('success', 'Cita reprogramada exitosamente.');
        } catch (\Exception $e) {
            $this->addFlash('error', 'Error al reprogramar la cita: ' . $e->getMessage());
        }

        return $this->redirectAfterAction($request, $cita, $allowedRedirects);
    }

    #[Route('/{id}/reschedule-queue', name: 'app_citas_reschedule_queue', methods: ['POST'])]
    public function rescheduleQueue(
        Request $request,
        Citas $cita,
        AppointmentReassignService $reassignService,
        EntityManagerInterface $em
    ): Response {
        $motivo = trim($request->request->get('motivo_reprogramacion', ''));
        $allowedRedirects = ['app_citas_index_list', 'app_citas_show'];

        if (empty($motivo)) {
            $this->addFlash('error', 'El motivo de reprogramación es obligatorio.');
            return $this->redirectAfterAction($request, $cita, $allowedRedirects);
        }

        try {
            $user = $em->getRepository(User::class)->find($this->getUser());
            $reassignService->returnCitaToSchedulerQueue($cita, $motivo, $user);
            $this->addFlash('success', 'La solicitud ha sido devuelta a la cola de espera del scheduler con máxima prioridad.');
        } catch (\Exception $e) {
            $this->addFlash('error', 'Error al reenviar solicitud a la cola: ' . $e->getMessage());
        }

        return $this->redirectAfterAction($request, $cita, $allowedRedirects);
    }

    private function parseQueryDate(?string $rawDate, \DateTimeImmutable $fallback, bool $endOfDay): \DateTime
    {
        if (is_string($rawDate) && $rawDate !== '') {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($rawDate));
            $errors = \DateTimeImmutable::getLastErrors();
            if ($parsed instanceof \DateTimeImmutable && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return \DateTime::createFromImmutable($endOfDay ? $parsed->setTime(23, 59, 59) : $parsed->setTime(0, 0, 0));
            }
        }

        return \DateTime::createFromImmutable($endOfDay ? $fallback->setTime(23, 59, 59) : $fallback->setTime(0, 0, 0));
    }

    /**
     * @return array<string, string>
     */
    private function extractFilterParams(Request $request): array
    {
        $params = [];
        $allowedStates = array_merge(CitasEstados::values(), ['all']);
        $state = $request->request->get('filter_state') ?? $request->query->get('state');
        if (is_string($state) && in_array($state, $allowedStates, true)) {
            $params['state'] = $state;
        }

        foreach (['startDate' => 'filter_start_date', 'endDate' => 'filter_end_date'] as $queryKey => $postKey) {
            $raw = $request->request->get($postKey) ?? $request->query->get($queryKey);
            if (is_string($raw) && $raw !== '') {
                $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($raw));
                $errors = \DateTimeImmutable::getLastErrors();
                if ($parsed instanceof \DateTimeImmutable && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                    $params[$queryKey] = $parsed->format('Y-m-d');
                }
            }
        }

        return $params;
    }

    /**
     * @param array<int, string> $allowedRedirects
     */
    private function redirectAfterAction(Request $request, Citas $cita, array $allowedRedirects): Response
    {
        $redirectRoute = $request->request->get('redirect', 'app_citas_index_list');
        if (!in_array($redirectRoute, $allowedRedirects, true)) {
            $redirectRoute = 'app_citas_index_list';
        }

        $filterParams = $this->extractFilterParams($request);
        if ($redirectRoute === 'app_citas_show') {
            return $this->redirectToRoute('app_citas_show', array_merge($filterParams, ['id' => $cita->getId()]));
        }

        if ($redirectRoute === 'app_citas_index_list') {
            return $this->redirectToRoute('app_citas_index_list', $filterParams);
        }

        return $this->redirectToRoute($redirectRoute);
    }

    private function generatePdfReport(Request $request, \Doctrine\ORM\EntityManagerInterface $entityManager, \DateTime $startDate, \DateTime $endDate, string $state): Response
    {
        $citas = [];
        if ($state === 'all') {
            $citas = $entityManager->getRepository(\App\Entity\Citas::class)->getActivesforTableByDateOnly($startDate, $endDate);
        } else {
            $citas = $entityManager->getRepository(\App\Entity\Citas::class)->getActivesforTableByState($state, $startDate, $endDate);
        }

        if (count($citas) > 1000) {
            $this->addFlash('danger', sprintf('Demasiados registros para exportar (%d). El límite es 1000. Por favor, ajuste los filtros.', count($citas)));
            $params = $request->query->all();
            unset($params['export']);
            return $this->redirectToRoute('app_citas_index_list', $params);
        }

        if (count($citas) === 0) {
            $this->addFlash('warning', 'No hay registros para exportar con los filtros actuales.');
            $params = $request->query->all();
            unset($params['export']);
            return $this->redirectToRoute('app_citas_index_list', $params);
        }

        $html = $this->renderView('citas/pdf_report.html.twig', [
            'citas' => $citas,
            'startDate' => $startDate->format('d/m/Y'),
            'endDate' => $endDate->format('d/m/Y'),
            'state' => $state,
            'generatedBy' => $this->getUser(),
            'generationDate' => new \DateTime('now', new \DateTimeZone('America/Caracas')),
        ]);

        $dompdf = new \Dompdf\Dompdf();
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        return new Response(
            $dompdf->output(),
            200,
            [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="reporte_citas.pdf"'
            ]
        );
    }
}
