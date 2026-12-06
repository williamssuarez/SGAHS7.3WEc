<?php

namespace App\Controller;

use App\Entity\Hospitalizaciones;
use App\Entity\Emergencia;
use App\Entity\EvolucionHospitalaria;
use App\Entity\IndicacionMedica;
use App\Entity\KardexEnfermeria;
use App\Entity\SignosVitalesHospitalarios;
use App\Entity\User;
use App\Entity\VisitaHospitalaria;
use App\Enum\AuditTipos;
use App\Enum\CamaEstados;
use App\Enum\EmergenciasEstados;
use App\Enum\HospitalizacionCondicionAlta;
use App\Enum\HospitalizacionEstados;
use App\Enum\IndicacionMedicaEstado;
use App\Form\AltaHospitalariaType;
use App\Form\AsignarCamaHospitalizacionType;
use App\Form\AsignarCamaType;
use App\Form\AsignarMedicoType;
use App\Form\EvolucionHospitalariaType;
use App\Form\IndicacionMedicaType;
use App\Form\SignosVitalesType;
use App\Repository\HospitalizacionesRepository;
use App\Repository\StatusRecordRepository;
use App\Repository\UserRepository;
use App\Service\AuditService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/hospitalizacion')]
final class HospitalizacionController extends AbstractController
{
    #[Route('/', name: 'app_hospitalizacion_index', methods: ['GET', 'POST'])]
    public function index(
        Request $request,
        \Omines\DataTablesBundle\DataTableFactory $dataTableFactory,
        HospitalizacionesRepository $hospitalizacionRepository
    ): Response {
        $allowedStates = array_merge(['all'], HospitalizacionEstados::values());
        $rawState = $request->query->get('state', 'all');
        $state = is_string($rawState) && in_array($rawState, $allowedStates, true) ? $rawState : 'all';

        [$startDate, $endDate, $isAllRange, $presetDates] = $this->resolveHistoryDateRange($request);

        $table = $dataTableFactory->createFromType(\App\DataTable\Type\HospitalizacionTableType::class, [
            'startDate' => $startDate,
            'endDate' => $endDate,
            'state' => $state,
        ], ['pageLength' => 10])->handleRequest($request);

        if ($table->isCallback()) {
            return $table->getResponse();
        }

        return $this->render('hospitalizaciones/index.html.twig', [
            'datatable' => $table,
            'currentState' => $state,
            'startDate' => $startDate ? $startDate->format('Y-m-d') : '',
            'endDate' => $endDate ? $endDate->format('Y-m-d') : '',
            'isAllRange' => $isAllRange,
            'presetDates' => $presetDates,
            'counts' => $hospitalizacionRepository->getHistoryCountsByPeriod($startDate, $endDate),
        ]);
    }

    #[Route('/en-curso', name: 'app_hospitalizacion_en_curso', methods: ['GET'])]
    public function enCurso(Request $request, HospitalizacionesRepository $hospitalizacionRepository, UserRepository $userRepository): Response
    {
        $requestedTab = (string) $request->query->get('tab', 'auto');

        return $this->renderEnCurso($hospitalizacionRepository, $userRepository, $requestedTab);
    }

    #[Route('/admisiones', name: 'app_hospitalizacion_admisiones', methods: ['GET'])]
    public function admisiones(HospitalizacionesRepository $hospitalizacionRepository, UserRepository $userRepository): Response
    {
        // Require the nurse/admin roles for pending bed assignments
        $this->denyAccessUnlessGranted('ROLE_NURSE');

        return $this->renderEnCurso($hospitalizacionRepository, $userRepository, 'pendientes');
    }

    #[Route('/censo', name: 'app_hospitalizacion_censo', methods: ['GET'])]
    public function censo(HospitalizacionesRepository $hospitalizacionRepository, UserRepository $userRepository): Response
    {
        return $this->renderEnCurso($hospitalizacionRepository, $userRepository, 'censo');
    }

    private function renderEnCurso(
        HospitalizacionesRepository $hospitalizacionRepository,
        UserRepository $userRepository,
        string $requestedTab = 'auto'
    ): Response {
        $canManagePendientes = $this->isGranted('ROLE_NURSE');
        $pendientes = $canManagePendientes
            ? $hospitalizacionRepository->getActivesforTableByState(HospitalizacionEstados::PENDING_BED)
            : [];

        $activeAdmissions = $hospitalizacionRepository->findActiveCensus();

        $areasSummary = [];
        $sinMedicoCount = 0;
        $largaEstanciaCount = 0;
        $now = new \DateTimeImmutable('now');

        foreach ($activeAdmissions as $hospitalizacion) {
            $areaName = $hospitalizacion->getCamaActual()->getHabitacion()->getArea()->getNombre();
            $areasSummary[$areaName] = ($areasSummary[$areaName] ?? 0) + 1;

            if ($hospitalizacion->getMedicoTratante() === null) {
                $sinMedicoCount++;
            }

            if ($hospitalizacion->getFechaIngreso() !== null && $now->diff($hospitalizacion->getFechaIngreso())->days > 14) {
                $largaEstanciaCount++;
            }
        }

        if ($requestedTab === 'pendientes' && $canManagePendientes) {
            $activeTab = 'pendientes';
        } elseif ($requestedTab === 'censo' || !$canManagePendientes) {
            $activeTab = 'censo';
        } else {
            $activeTab = count($pendientes) > 0 ? 'pendientes' : 'censo';
        }

        $medicos = $userRepository->getActivesDoctorsforTable();
        $asignarMedicoForm = $this->createForm(AsignarMedicoType::class, null, [
            'medicos' => $medicos,
        ]);

        return $this->render('hospitalizaciones/en_curso.html.twig', [
            'pendientes' => $pendientes,
            'activeAdmissions' => $activeAdmissions,
            'areasSummary' => $areasSummary,
            'canManagePendientes' => $canManagePendientes,
            'activeTab' => $activeTab,
            'metrics' => [
                'pendientes' => count($pendientes),
                'admitted' => count($activeAdmissions),
                'areas' => count($areasSummary),
                'sinMedico' => $sinMedicoCount,
                'largaEstancia' => $largaEstanciaCount,
            ],
            'asignarMedicoForm' => $asignarMedicoForm->createView(),
        ]);
    }

    private function resolveHistoryDateRange(Request $request): array
    {
        $today = new \DateTime('now');
        $presetDates = [
            'today' => $today->format('Y-m-d'),
            'last7Start' => (clone $today)->modify('-6 days')->format('Y-m-d'),
            'last30Start' => (clone $today)->modify('-29 days')->format('Y-m-d'),
            'monthStart' => (clone $today)->modify('first day of this month')->format('Y-m-d'),
        ];

        if ($request->query->get('range') === 'all') {
            return [null, null, true, $presetDates];
        }

        $rawStart = $request->query->get('startDate');
        $rawEnd = $request->query->get('endDate');

        $startDate = null;
        if (is_string($rawStart) && $rawStart !== '') {
            $parsedStart = \DateTime::createFromFormat('Y-m-d', $rawStart);
            if ($parsedStart instanceof \DateTime) {
                $startDate = $parsedStart->setTime(0, 0, 0);
            }
        }
        $startDate ??= (clone $today)->modify('-29 days')->setTime(0, 0, 0);

        $endDate = null;
        if (is_string($rawEnd) && $rawEnd !== '') {
            $parsedEnd = \DateTime::createFromFormat('Y-m-d', $rawEnd);
            if ($parsedEnd instanceof \DateTime) {
                $endDate = $parsedEnd->setTime(23, 59, 59);
            }
        }
        $endDate ??= (clone $today)->setTime(23, 59, 59);

        if ($startDate > $endDate) {
            [$startDate, $endDate] = [
                (clone $endDate)->setTime(0, 0, 0),
                (clone $startDate)->setTime(23, 59, 59),
            ];
        }

        return [$startDate, $endDate, false, $presetDates];
    }

    #[Route('/{id}/asignar-medico-ajax', name: 'app_hospitalizacion_asignar_medico_ajax', methods: ['POST'])]
    public function asignarMedicoAjax(Request $request, Hospitalizaciones $hospitalizacion, UserRepository $userRepo, EntityManagerInterface $em): Response
    {
        $this->denyAccessUnlessGranted('ROLE_NURSE');

        $submittedToken = $request->request->get('_token');
        if (!$this->isCsrfTokenValid('asignar_medico', $submittedToken)) {
            return $this->json(['success' => false, 'message' => 'Token de seguridad inválido: ' . print_r($submittedToken, true)], 403);
        }

        $medicoId = $request->request->get('medico_id');

        if (!$medicoId) {
            return $this->json(['success' => false, 'message' => 'ID de médico no recibido'], 400);
        }

        $medico = $userRepo->find($medicoId);

        if ($medico) {
            $hospitalizacion->setMedicoTratante($medico);
            $em->flush();

            return $this->json(['success' => true]);
        }

        return $this->json(['success' => false, 'message' => 'Médico no encontrado'], 404);
    }

    #[Route('/{id}/expediente', name: 'app_hospitalizacion_expediente', methods: ['GET'])]
    public function expediente(
        Request $request,
        Hospitalizaciones $hospitalizacion,
        UserRepository $userRepository,
        StatusRecordRepository $statusRecordRepository
    ): Response {
        if ($hospitalizacion->getStatus()?->getId() !== $statusRecordRepository->getActive()->getId()) {
            throw $this->createNotFoundException('Expediente de hospitalización no encontrado.');
        }

        // Security check: Make sure they are actually admitted (or discharged, if viewing history)
        if ($hospitalizacion->getEstado() === HospitalizacionEstados::PENDING_BED) {
            $this->addFlash('warning', 'Este paciente aún no tiene cama asignada.');
            return $this->redirectToRoute('app_hospitalizacion_admisiones');
        }

        $rawTab = (string) $request->query->get('tab', 'evoluciones');
        $activeTab = in_array($rawTab, ['evoluciones', 'kardex', 'vitals'], true) ? $rawTab : 'evoluciones';

        $evolucion = new EvolucionHospitalaria();
        $evolucionForm = $this->createForm(EvolucionHospitalariaType::class, $evolucion);

        $indicacion = new IndicacionMedica();
        $indicacionForm = $this->createForm(IndicacionMedicaType::class, $indicacion);

        $vitalsHistory = $hospitalizacion->getSignosVitalesHospitalarios()->toArray();

        // Sort by date ASC for the chart
        usort($vitalsHistory, fn($a, $b) => $a->getCreated() <=> $b->getCreated());

        $chartLabels = [];
        $chartTemp = [];
        $chartFC = [];

        foreach ($vitalsHistory as $vital) {
            $chartLabels[] = $vital->getCreated()->format('d/m H:i');
            $chartTemp[] = $vital->getTemperatura();
            $chartFC[] = $vital->getFrecuenciaCardiaca();
        }

        $vitalsChartData = [
            'labels' => $chartLabels,
            'temp' => $chartTemp,
            'fc' => $chartFC,
        ];
        $latestVital = !empty($vitalsHistory) ? $vitalsHistory[array_key_last($vitalsHistory)] : null;

        $vitales = new SignosVitalesHospitalarios();
        $vitalsForm = $this->createForm(SignosVitalesType::class, $vitales);

        $altaForm = $this->createForm(AltaHospitalariaType::class, $hospitalizacion, [
            'action' => $this->generateUrl('app_hospitalizacion_dar_alta', ['id' => $hospitalizacion->getId()])
        ]);

        // Fetch your doctors using your custom method
        $medicos = $userRepository->getActivesDoctorsforTable();

        // Create the form, passing the doctors array
        $form = $this->createForm(AsignarMedicoType::class, null, [
            'medicos' => $medicos
        ]);

        return $this->render('hospitalizaciones/expediente.html.twig', [
            'entity' => $hospitalizacion,
            'activeTab' => $activeTab,
            'latestVital' => $latestVital,
            'evolucionForm' => $evolucionForm->createView(),
            'indicacionForm' => $indicacionForm->createView(),
            'vitalsChartData' => $vitalsChartData,
            'vitalsForm' => $vitalsForm->createView(),
            'altaForm' => $altaForm->createView(),
            'asignarMedicoForm' => $form->createView(),
        ]);
    }

    #[Route('/{id}/dar-alta', name: 'app_hospitalizacion_dar_alta', methods: ['POST'])]
    public function darAlta(Request $request, Hospitalizaciones $hospitalizacion, EntityManagerInterface $em, AuditService $auditService): Response
    {
        $this->denyAccessUnlessGranted('ROLE_DOCTOR');

        if (!$hospitalizacion->getMedicoTratante()) {
            $this->addFlash('danger', 'Debe asignar un médico tratante antes de dar de alta al paciente.');
            return $this->redirectToRoute('app_hospitalizacion_expediente', ['id' => $hospitalizacion->getId()]);
        }

        // Prevent discharging someone twice
        if ($hospitalizacion->getEstado() === HospitalizacionEstados::DISCHARGED) {
            $this->addFlash('warning', 'Este paciente ya fue dado de alta.');
            return $this->redirectToRoute('app_hospitalizacion_censo');
        }

        $form = $this->createForm(AltaHospitalariaType::class, $hospitalizacion);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // 1. Update Hospitalization metadata
            $hospitalizacion->setEstado(HospitalizacionEstados::DISCHARGED);
            $hospitalizacion->setFechaEgreso(new \DateTime());

            if ($hospitalizacion->getCondicionAlta() === HospitalizacionCondicionAlta::DECEASED) {
                if (!$hospitalizacion->getFechaMuerte()) {
                    $hospitalizacion->setFechaMuerte(new \DateTime());
                }
                $paciente = $hospitalizacion->getPaciente();
                $paciente->setFallecido(true);
                $paciente->setFechaFallecimiento($hospitalizacion->getFechaMuerte());
                $em->persist($paciente);
            }

            $indicaciones = $form->get('indicacionesAlta')->getData();
            if ($indicaciones) {
                $hospitalizacion->setDiagnosticoEgreso(
                    $hospitalizacion->getDiagnosticoEgreso() . "\n\nINDICACIONES AL ALTA:\n" . $indicaciones
                );
            }

            // 2. FREE THE BED
            $cama = $hospitalizacion->getCamaActual();
            if ($cama) {
                $cama->setEstado(CamaEstados::CLEANING);
                $em->persist($cama);
            }

            $mensaje = 'El paciente se ha dado de alta correctamente.';
            $auditService->persistAudit(
                AuditTipos::HOSPITALIZATION_DISCHARGE,
                $mensaje,
                $hospitalizacion->getPaciente(),
                null,
                null,
                null,
                $hospitalizacion,
            );

            $em->flush();

            $this->addFlash('success', 'El paciente ha sido dado de alta. La cama ha sido liberada.');
            return $this->redirectToRoute('app_hospitalizacion_censo');
        }

        $this->addFlash('danger', 'Ocurrió un error procesando el alta.');
        return $this->redirectToRoute('app_hospitalizacion_expediente', ['id' => $hospitalizacion->getId()]);
    }

    #[Route('/{id}/nueva-evolucion', name: 'app_hospitalizacion_nueva_evolucion', methods: ['POST'])]
    public function nuevaEvolucion(Request $request, Hospitalizaciones $hospitalizacion, EntityManagerInterface $em): Response
    {
        $this->denyAccessUnlessGranted('ROLE_DOCTOR');

        if ($guard = $this->denyIfDischargedOrUnauthorized($hospitalizacion, true, 'evoluciones')) {
            return $guard;
        }

        $evolucion = new EvolucionHospitalaria();
        $form = $this->createForm(EvolucionHospitalariaType::class, $evolucion);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $evolucion->setHospitalizacion($hospitalizacion);

            $em->persist($evolucion);
            $em->flush();

            $this->addFlash('success', 'Evolución clínica guardada y firmada exitosamente.');
        } else {
            $this->addFlash('danger', 'Hubo un error al guardar la evolución.');
        }

        return $this->redirectToRoute('app_hospitalizacion_expediente', [
            'id' => $hospitalizacion->getId(),
            'tab' => 'evoluciones',
        ]);
    }

    #[Route('/{id}/nueva-indicacion', name: 'app_hospitalizacion_nueva_indicacion', methods: ['POST'])]
    public function nuevaIndicacion(Request $request, Hospitalizaciones $hospitalizacion, EntityManagerInterface $em): Response
    {
        $this->denyAccessUnlessGranted('ROLE_DOCTOR');

        if ($guard = $this->denyIfDischargedOrUnauthorized($hospitalizacion, true, 'kardex')) {
            return $guard;
        }

        $indicacion = new IndicacionMedica();
        $form = $this->createForm(IndicacionMedicaType::class, $indicacion);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $indicacion->setHospitalizacion($hospitalizacion);
            $indicacion->setEstado(IndicacionMedicaEstado::ACTIVE);

            $em->persist($indicacion);
            $em->flush();

            $this->addFlash('success', 'Indicación médica agregada al Kardex.');
        } else {
            $this->addFlash('danger', 'Error al procesar la indicación.');
        }

        return $this->redirectToRoute('app_hospitalizacion_expediente', [
            'id' => $hospitalizacion->getId(),
            'tab' => 'kardex',
        ]);
    }

    #[Route('/indicacion/{id}/suspender', name: 'app_hospitalizacion_suspender_indicacion', methods: ['POST'])]
    public function suspenderIndicacion(Request $request, IndicacionMedica $indicacion, EntityManagerInterface $em): Response
    {
        $this->denyAccessUnlessGranted('ROLE_DOCTOR');

        $hospitalizacion = $indicacion->getHospitalizacion();

        if ($guard = $this->denyIfDischargedOrUnauthorized($hospitalizacion, false, 'kardex')) {
            return $guard;
        }

        if ($this->isCsrfTokenValid('suspend' . $indicacion->getId(), $request->request->get('_token'))) {
            if ($indicacion->getEstado() === IndicacionMedicaEstado::SUSPENDED) {
                $this->addFlash('warning', 'Esta indicación ya se encontraba suspendida.');
            } else {
                $indicacion->setEstado(IndicacionMedicaEstado::SUSPENDED);
                $em->flush();
                $this->addFlash('success', 'La indicación fue suspendida. Ya no aparecerá en el Kardex activo de enfermería.');
            }
        } else {
            $this->addFlash('danger', 'Token de seguridad inválido.');
        }

        return $this->redirectToRoute('app_hospitalizacion_expediente', [
            'id' => $hospitalizacion->getId(),
            'tab' => 'kardex',
        ]);
    }

    #[Route('/indicacion/{id}/administrar', name: 'app_hospitalizacion_administrar_indicacion', methods: ['POST'])]
    public function administrarIndicacion(Request $request, IndicacionMedica $indicacion, EntityManagerInterface $em): Response
    {
        $this->denyAccessUnlessGranted('ROLE_NURSE');

        $hospitalizacion = $indicacion->getHospitalizacion();

        if ($guard = $this->denyIfDischargedOrUnauthorized($hospitalizacion, false, 'kardex')) {
            return $guard;
        }

        if ($this->isCsrfTokenValid('administer' . $indicacion->getId(), $request->request->get('_token'))) {
            if ($indicacion->getEstado() !== IndicacionMedicaEstado::ACTIVE) {
                $this->addFlash('warning', 'No se puede administrar una indicación suspendida.');
            } else {
                $kardex = new KardexEnfermeria();
                $kardex->setIndicacionMedica($indicacion);
                $kardex->setEstado('Administrado');

                $obs = trim((string) $request->request->get('observacion', ''));
                if ($obs !== '') {
                    $kardex->setObservacion($obs);
                }

                $em->persist($kardex);
                $em->flush();

                $this->addFlash('success', 'Administración registrada exitosamente.');
            }
        } else {
            $this->addFlash('danger', 'Token de seguridad inválido.');
        }

        return $this->redirectToRoute('app_hospitalizacion_expediente', [
            'id' => $hospitalizacion->getId(),
            'tab' => 'kardex',
        ]);
    }

    #[Route('/{id}/registrar-signos', name: 'app_hospitalizacion_registrar_signos', methods: ['POST'])]
    public function registrarSignos(Request $request, Hospitalizaciones $hospitalizacion, EntityManagerInterface $em): Response
    {
        if (!$this->isGranted('ROLE_NURSE') && !$this->isGranted('ROLE_DOCTOR')) {
            throw $this->createAccessDeniedException('No tiene permisos para registrar signos vitales.');
        }

        if ($guard = $this->denyIfDischargedOrUnauthorized($hospitalizacion, false, 'vitals')) {
            return $guard;
        }

        $signos = new SignosVitalesHospitalarios();
        $form = $this->createForm(SignosVitalesType::class, $signos);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $signos->setHospitalizacion($hospitalizacion);

            $em->persist($signos);
            $em->flush();

            $this->addFlash('success', 'Signos vitales registrados exitosamente.');
        } else {
            $this->addFlash('danger', 'Error al registrar los signos vitales. Verifique los datos.');
        }

        return $this->redirectToRoute('app_hospitalizacion_expediente', [
            'id' => $hospitalizacion->getId(),
            'tab' => 'vitals',
        ]);
    }

    private function denyIfDischargedOrUnauthorized(Hospitalizaciones $hospitalizacion, bool $requireTreatingDoctor, string $tab): ?Response
    {
        if ($hospitalizacion->getEstado() === HospitalizacionEstados::DISCHARGED) {
            $this->addFlash('warning', 'No se pueden modificar registros en un expediente dado de alta.');
            return $this->redirectToRoute('app_hospitalizacion_expediente', [
                'id' => $hospitalizacion->getId(),
                'tab' => $tab,
            ]);
        }

        if ($requireTreatingDoctor) {
            $user = $this->getUser();
            $medico = $hospitalizacion->getMedicoTratante();
            if (!$medico || !$user instanceof User || $medico->getId() !== $user->getId()) {
                $this->addFlash('danger', 'Solo el médico tratante asignado puede realizar esta acción.');
                return $this->redirectToRoute('app_hospitalizacion_expediente', [
                    'id' => $hospitalizacion->getId(),
                    'tab' => $tab,
                ]);
            }
        }

        return null;
    }

    #[Route('/{id}/asignar-cama', name: 'app_hospitalizacion_assign_bed', methods: ['GET', 'POST'])]
    public function assignBed(Request $request, Hospitalizaciones $hospitalizaciones, EntityManagerInterface $em): Response
    {
        $this->denyAccessUnlessGranted('ROLE_NURSE');

        if ($hospitalizaciones->getEstado() !== HospitalizacionEstados::PENDING_BED) {
            if ($request->isXmlHttpRequest()) {
                return $this->json(['success' => false, 'error' => 'Estado inválido para asignar cama.'], Response::HTTP_BAD_REQUEST);
            }
            $this->addFlash('danger', 'Estado inválido para asignar cama.');
            return $this->redirectToRoute('app_hospitalizacion_admisiones');
        }

        $form = $this->createForm(AsignarCamaHospitalizacionType::class, $hospitalizaciones, [
            'action' => $this->generateUrl('app_hospitalizacion_assign_bed', ['id' => $hospitalizaciones->getId()]),
        ]);

        $form->handleRequest($request);

        if ($form->isSubmitted()) {
            if (!$form->isValid()) {
                return $this->json(['success' => false, 'error' => $this->extractFormError($form)], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $cama = $hospitalizaciones->getCamaActual();

            if (!$cama || $cama->getEstado() !== CamaEstados::AVAILABLE) {
                return $this->json(['success' => false, 'error' => 'Esta cama acaba de ser ocupada.'], Response::HTTP_CONFLICT);
            }

            $hospitalizaciones->setEstado(HospitalizacionEstados::ADMITTED);
            $cama->setEstado(CamaEstados::OCUPIED);

            $em->persist($hospitalizaciones);
            $em->persist($cama);
            $em->flush();

            return $this->json(['success' => true, 'message' => 'Cama asignada exitosamente.']);
        }

        return $this->render('hospitalizaciones/_assign_bed_form.html.twig', [
            'form' => $form->createView(),
        ]);
    }

    #[Route('/{id}/visitas-config', name: 'app_hospitalizacion_visitas_config', methods: ['POST'])]
    public function visitasConfig(Request $request, Hospitalizaciones $hospitalizacion, EntityManagerInterface $em): Response
    {
        $this->denyAccessUnlessGranted('ROLE_DOCTOR');

        if ($guard = $this->denyIfDischargedOrUnauthorized($hospitalizacion, false, 'evoluciones')) {
            return $guard;
        }

        if (!$this->isCsrfTokenValid('visitas_config' . $hospitalizacion->getId(), $request->request->get('_token'))) {
            $this->addFlash('danger', 'Token de seguridad inválido.');
            return $this->redirectToRoute('app_hospitalizacion_expediente', ['id' => $hospitalizacion->getId()]);
        }

        $permitidas = $request->request->getBoolean('visitas_permitidas', false);
        $nota = trim((string) $request->request->get('nota_restriccion', ''));

        $hospitalizacion->setVisitasPermitidas($permitidas);
        $hospitalizacion->setNotaRestriccionVisitas(
            $permitidas ? null : ($nota !== '' ? mb_substr($nota, 0, 255) : 'Restricción médica general.')
        );

        $em->flush();

        $this->addFlash(
            'success',
            $permitidas
                ? 'Visitas familiares habilitadas para este paciente.'
                : 'Visitas familiares restringidas por indicación médica.'
        );

        return $this->redirectToRoute('app_hospitalizacion_expediente', ['id' => $hospitalizacion->getId()]);
    }

    private function extractFormError(FormInterface $form): string
    {
        foreach ($form->getErrors(true) as $error) {
            return $error->getMessage();
        }

        return 'Datos de formulario inválidos o token CSRF expirado.';
    }
}



