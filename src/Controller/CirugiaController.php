<?php

namespace App\Controller;

use App\Entity\Cirugia;
use App\Entity\Citas;
use App\Entity\ConsumoQuirurgico;
use App\Entity\Hospitalizaciones;
use App\Entity\InventarioLote;
use App\Entity\MovimientoInventario;
use App\Entity\ProtocoloOperatorio;
use App\Entity\Quirofano;
use App\Entity\StatusRecord;
use App\Enum\AuditTipos;
use App\Enum\CirugiaEstados;
use App\Enum\HospitalizacionEstados;
use App\Enum\CitasEstados;
use App\Enum\TipoMovimientoInventario;
use App\Form\CirugiaType;
use App\Form\ConsumoQuirurgicoType;
use App\Form\ProtocoloOperatorioType;
use App\Repository\CirugiaRepository;
use App\Repository\StatusRecordRepository;
use App\Service\AuditService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Routing\Attribute\Route;
use Dompdf\Dompdf;
use Dompdf\Options;
use App\Entity\MainConfiguration;

#[Route('/cirugia')]
final class CirugiaController extends AbstractController
{
    #[Route('/', name: 'app_cirugia', methods: ['GET', 'POST'])]
    public function index(
        Request $request,
        \Omines\DataTablesBundle\DataTableFactory $dataTableFactory,
        CirugiaRepository $cirugiaRepo
    ): Response {
        [$startDate, $endDate, $isAllRange, $presetDates] = $this->resolveHistoryDateRange($request);

        $rawEstado = $request->query->get('estado', $request->query->get('estado_filtro', 'all'));
        $estadoFilter = null;
        $estadoActual = 'all';
        if (is_string($rawEstado) && $rawEstado !== '' && !in_array($rawEstado, ['all', 'TODAS'], true)) {
            $estadoFilter = CirugiaEstados::tryFrom($rawEstado);
            if ($estadoFilter !== null) {
                $estadoActual = $estadoFilter->value;
            }
        }

        $table = $dataTableFactory->createFromType(\App\DataTable\Type\CirugiaTableType::class, [
            'startDate' => $startDate,
            'endDate' => $endDate,
            'estado' => $estadoFilter,
        ], ['pageLength' => 10])->handleRequest($request);

        if ($table->isCallback()) {
            return $table->getResponse();
        }

        return $this->render('cirugia/index.html.twig', [
            'datatable' => $table,
            'startDate' => $startDate ? $startDate->format('Y-m-d') : '',
            'endDate' => $endDate ? $endDate->format('Y-m-d') : '',
            'isAllRange' => $isAllRange,
            'presetDates' => $presetDates,
            'estadoFiltro' => $estadoActual,
            'counts' => $cirugiaRepo->getHistoryCountsByPeriod($startDate, $endDate),
            'estadosDisponibles' => CirugiaEstados::cases(),
        ]);
    }

    /**
     * Resuelve el rango de fechas del historial quirúrgico en hora hospital (America/Caracas),
     * con default de Últimos 30 días o ?range=all para historial completo.
     */
    private function resolveHistoryDateRange(Request $request): array
    {
        $hospitalTz = new \DateTimeZone('America/Caracas');
        $today = new \DateTime('now', $hospitalTz);
        $presetDates = [
            'today' => $today->format('Y-m-d'),
            'last7Start' => (clone $today)->modify('-6 days')->format('Y-m-d'),
            'last30Start' => (clone $today)->modify('-29 days')->format('Y-m-d'),
            'monthStart' => (clone $today)->modify('first day of this month')->format('Y-m-d'),
        ];

        if ($request->query->get('range') === 'all') {
            return [null, null, true, $presetDates];
        }

        $rawStart = $request->query->get('startDate', $request->query->get('start_date'));
        $rawEnd = $request->query->get('endDate', $request->query->get('end_date'));

        $startDate = null;
        if (is_string($rawStart) && $rawStart !== '') {
            $parsedStart = \DateTime::createFromFormat('!Y-m-d', $rawStart, $hospitalTz);
            if ($parsedStart instanceof \DateTime && $parsedStart->format('Y-m-d') === $rawStart) {
                $startDate = $parsedStart;
            }
        }
        $startDate ??= \DateTime::createFromFormat('!Y-m-d', $presetDates['last30Start'], $hospitalTz);

        $endDate = null;
        if (is_string($rawEnd) && $rawEnd !== '') {
            $parsedEnd = \DateTime::createFromFormat('!Y-m-d', $rawEnd, $hospitalTz);
            if ($parsedEnd instanceof \DateTime && $parsedEnd->format('Y-m-d') === $rawEnd) {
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

    #[Route('/programar/{hospitalizacion_id?}', name: 'app_cirugia_programar', methods: ['GET', 'POST'])]
    public function programar(Request $request, EntityManagerInterface $em, ?int $hospitalizacion_id, HubInterface $hub): Response
    {
        //$this->denyAccessUnlessGranted('ROLE_ADMIN_QUIROFANO'); // Or whoever manages the OR schedule

        $cirugia = new Cirugia();

        // SPEED HACK: Auto-fill if coming from a hospital bed!
        if ($hospitalizacion_id) {
            $hospitalizacion = $em->getRepository(Hospitalizaciones::class)->find($hospitalizacion_id);
            if ($hospitalizacion) {
                $cirugia->setHospitalizacionOrigen($hospitalizacion);
                $cirugia->setPaciente($hospitalizacion->getPaciente());
                // You could even pre-fill the diagnostico if you wanted!
            }
        }

        $form = $this->createForm(CirugiaType::class, $cirugia);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {

            // 1. Lock in the starting state
            $cirugia->setEstado(CirugiaEstados::PROGRAMADA);

            $em->persist($cirugia);
            $em->flush();

            $this->publishBoardEvent($hub, $cirugia, 'scheduled');

            $this->addFlash('success', 'Cirugía programada exitosamente en la agenda.');

            // Redirect to the daily agenda/dashboard
            return $this->redirectToRoute('app_cirugia_agenda');
        }

        return $this->render('cirugia/programar.html.twig', [
            'form' => $form->createView(),
        ]);
    }

    #[Route('/agenda', name: 'app_cirugia_agenda', methods: ['GET'])]
    public function agendaAdmin(Request $request, CirugiaRepository $cirugiaRepo, EntityManagerInterface $em): Response
    {
        $hospitalTz = new \DateTimeZone('America/Caracas');
        $today = new \DateTime('today', $hospitalTz);
        $fechaStr = trim((string) $request->query->get('fecha', ''));
        $parsedDate = $fechaStr !== '' ? \DateTime::createFromFormat('!Y-m-d', $fechaStr, $hospitalTz) : false;
        $selectedDate = ($parsedDate && $parsedDate->format('Y-m-d') === $fechaStr)
            ? $parsedDate
            : clone $today;

        $surgeries = $cirugiaRepo->findDailySchedule($selectedDate);
        $rooms = $em->getRepository(Quirofano::class)->getActivesforTable();

        $roomGrid = [];
        $roomMeta = [];
        foreach ($rooms as $room) {
            $roomGrid[$room->getNombre()] = [];
            $roomMeta[$room->getNombre()] = [
                'id' => $room->getId(),
                'estado' => $room->getEstado(),
            ];
        }

        $unassigned = [];
        $kpis = [
            'total' => count($surgeries),
            'activas' => 0,
            'programadas' => 0,
            'finalizadas' => 0,
            'sinSala' => 0,
        ];

        $activeValues = ['en_sala', 'pre_op', 'trans_op', 'post_op'];
        foreach ($surgeries as $cirugia) {
            $stateVal = $cirugia->getEstado()->value;
            if (in_array($stateVal, $activeValues, true)) {
                $kpis['activas']++;
            } elseif ($stateVal === 'programada') {
                $kpis['programadas']++;
            } elseif (in_array($stateVal, ['finalizada', 'cancelada'], true)) {
                $kpis['finalizadas']++;
            }

            if ($cirugia->getQuirofano()) {
                $roomName = $cirugia->getQuirofano()->getNombre();
                if (!isset($roomGrid[$roomName])) {
                    $roomGrid[$roomName] = [];
                    $roomMeta[$roomName] = [
                        'id' => $cirugia->getQuirofano()->getId(),
                        'estado' => $cirugia->getQuirofano()->getEstado(),
                    ];
                }
                $roomGrid[$roomName][] = $cirugia;
            } else {
                $kpis['sinSala']++;
                $unassigned[] = $cirugia;
            }
        }

        $grid = ($unassigned !== [] ? ['Pendientes por Asignar Sala' => $unassigned] : []) + $roomGrid;
        $tomorrow = (clone $today)->modify('+1 day');

        $viewData = [
            'grid' => $grid,
            'roomMeta' => $roomMeta,
            'kpis' => $kpis,
            'today' => $today,
            'selectedDate' => $selectedDate,
            'prevDate' => (clone $selectedDate)->modify('-1 day'),
            'nextDate' => (clone $selectedDate)->modify('+1 day'),
            'tomorrowDate' => $tomorrow,
            'isToday' => $selectedDate->format('Y-m-d') === $today->format('Y-m-d'),
            'isTomorrow' => $selectedDate->format('Y-m-d') === $tomorrow->format('Y-m-d'),
        ];

        if ($request->query->getBoolean('partial')) {
            return $this->render('cirugia/_agenda_board.html.twig', $viewData);
        }

        return $this->render('cirugia/agenda_admin.html.twig', $viewData);
    }

    #[Route('/pizarra', name: 'app_cirugia_pizarra', methods: ['GET'])]
    public function pizarraPublica(Request $request, CirugiaRepository $cirugiaRepo): Response
    {
        // Vista kiosks/sala de espera (privacidad: Inicial + Apellido)
        $today = new \DateTime('today', new \DateTimeZone('America/Caracas'));
        $surgeries = $cirugiaRepo->findDailySchedule($today);

        $activeSurgeries = [];
        $queueSurgeries = [];
        $kpis = [
            'enQuirofano' => 0,
            'recuperacion' => 0,
            'programadas' => 0,
            'finalizadas' => 0,
        ];

        foreach ($surgeries as $cirugia) {
            $stateVal = $cirugia->getEstado()->value;
            if (in_array($stateVal, ['en_sala', 'pre_op', 'trans_op', 'post_op'], true)) {
                $activeSurgeries[] = $cirugia;
                if ($stateVal === 'post_op') {
                    $kpis['recuperacion']++;
                } else {
                    $kpis['enQuirofano']++;
                }
            } else {
                $queueSurgeries[] = $cirugia;
                if ($stateVal === 'programada') {
                    $kpis['programadas']++;
                } elseif ($stateVal === 'finalizada') {
                    $kpis['finalizadas']++;
                }
            }
        }

        $viewData = [
            'surgeries' => $surgeries,
            'activeSurgeries' => $activeSurgeries,
            'queueSurgeries' => $queueSurgeries,
            'kpis' => $kpis,
            'today' => $today,
        ];

        if ($request->query->getBoolean('partial')) {
            return $this->render('cirugia/_pizarra_board.html.twig', $viewData);
        }

        return $this->render('cirugia/pizarra_publica.html.twig', $viewData);
    }

    #[Route('/{id}/avanzar-estado', name: 'app_cirugia_avanzar_estado', methods: ['POST'])]
    public function avanzarEstado(Request $request, Cirugia $cirugia, EntityManagerInterface $em, AuditService $auditService, HubInterface $hub): Response
    {
        //$this->denyAccessUnlessGranted('ROLE_ADMIN_QUIROFANO');

        $data = json_decode($request->getContent(), true);
        $nextState = $data['estado'] ?? null;
        $now = new \DateTime();

        if ($nextState) {
            if (!$cirugia->getQuirofano()) {
                return $this->json([
                    'success' => false,
                    'message' => 'Debe editar el registro y asignar un Quirófano antes de avanzar la cirugía.'
                ], 400);
            }
            if (!$cirugia->getCirujanoPrincipal()) {
                return $this->json([
                    'success' => false,
                    'message' => 'Debe editar el registro y asignar al Cirujano Principal antes de iniciar el flujo.'
                ], 400);
            }
            if (!$cirugia->getAnestesiologo()) {
                return $this->json([
                    'success' => false,
                    'message' => 'Debe editar el registro y asignar al Anestesiólogo antes de iniciar el flujo.'
                ], 400);
            }

            $currentState = $cirugia->getEstado()->value;
            $validNextStates = [
                'programada' => 'en_sala',
                'en_sala' => 'pre_op',
                'pre_op' => 'trans_op',
                'trans_op' => 'post_op',
                'post_op' => 'finalizada'
            ];

            if (!isset($validNextStates[$currentState]) || $validNextStates[$currentState] !== $nextState) {
                return $this->json([
                    'success' => false,
                    'message' => 'Transición de estado inválida. La cirugía no puede avanzar a ese estado en este momento.'
                ], 400);
            }

            switch ($nextState){
                case 'en_sala':
                    // Check if room is already occupied by another surgery
                    $activeSurgery = $em->getRepository(Cirugia::class)->findActiveSurgeryInQuirofano($cirugia->getQuirofano(), $cirugia->getId());

                    if ($activeSurgery !== null) {
                        $paciente = $activeSurgery->getPaciente();
                        $pacienteNombre = $paciente ? ($paciente->getNombre() . ' ' . $paciente->getApellido()) : 'Desconocido';
                        return $this->json([
                            'success' => false,
                            'message' => sprintf(
                                'No se puede ingresar al paciente. El %s ya se encuentra ocupado por otra cirugía en curso (%s - %s).',
                                $cirugia->getQuirofano()->getNombre(),
                                $pacienteNombre,
                                $activeSurgery->getProcedimientoPropuesto()
                            )
                        ], 400);
                    }

                    $cirugia->setEstado(CirugiaEstados::EN_SALA);
                    $cirugia->setHoraIngresoSala($now);

                    $message = 'Paciente ingresado a Sala de Operaciones';
                    $auditService->persistAudit(
                        AuditTipos::SURGERY_EN_SALA,
                        $message,
                        $cirugia->getPaciente(),
                        null,
                        $cirugia
                    );
                    break;

                case 'pre_op':
                    $cirugia->setEstado(CirugiaEstados::PRE_OP);
                    $cirugia->setHoraInicioAnestesia($now);

                    $message = 'Cirugia Avanzada a preoperatorio';
                    $auditService->persistAudit(
                        AuditTipos::SURGERY_PRE_OP,
                        $message,
                        $cirugia->getPaciente(),
                        null,
                        $cirugia
                    );
                    break;
                case 'trans_op':
                    $cirugia->setEstado(CirugiaEstados::TRANS_OP);
                    $cirugia->setHoraIncision($now);

                    $message = 'Cirugia Avanzada a transoperatorio';
                    $auditService->persistAudit(
                        AuditTipos::SURGERY_TRANS_OP,
                        $message,
                        $cirugia->getPaciente(),
                        null,
                        $cirugia
                    );
                    break;
                case 'post_op':
                    $cirugia->setEstado(CirugiaEstados::POST_OP);
                    $cirugia->setHoraCierre($now);

                    $message = 'Cirugia Avanzada a postoperatorio';
                    $auditService->persistAudit(
                        AuditTipos::SURGERY_POST_OP,
                        $message,
                        $cirugia->getPaciente(),
                        null,
                        $cirugia
                    );
                    break;
                case 'finalizada':
                    if (!$cirugia->getProtocoloOperatorio()) {
                        return $this->json([
                            'success' => false,
                            'message' => 'Debe redactar y guardar el Protocolo Operatorio antes de finalizar la cirugía.'
                        ], 400);
                    }

                    $cirugia->setEstado(CirugiaEstados::FINALIZADA);
                    $cirugia->setHoraSalidaSala($now);

                    $message = 'Cirugia Avanzada a finalizada';
                    $auditService->persistAudit(
                        AuditTipos::SURGERY_FINISHED,
                        $message,
                        $cirugia->getPaciente(),
                        null,
                        $cirugia
                    );

                    if ($data['admitir_hospitalizacion'] ?? false) {
                        $hospitalizacion = new Hospitalizaciones();
                        $hospitalizacion->setPaciente($cirugia->getPaciente());
                        $hospitalizacion->setFechaIngreso($now);
                        $hospitalizacion->setDiagnosticoIngreso('Postoperatorio: ' . $cirugia->getProcedimientoPropuesto());
                        $hospitalizacion->setEstado(HospitalizacionEstados::PENDING_BED);

                        $cirugia->setHospitalizacionOrigen($hospitalizacion);
                        $em->persist($hospitalizacion);

                        $auditService->persistAudit(
                            AuditTipos::HOSPITALIZATION_CREATED,
                            'Paciente admitido a hospitalización desde quirófano',
                            $cirugia->getPaciente()
                        );
                    }
                    break;
            }

            $em->flush();

            $badgeConfig = $cirugia->getCirugiaEstadosBadgeConfig();
            $livePayload = [
                'type' => 'state',
                'cirugiaId' => $cirugia->getId(),
                'estado' => $cirugia->getEstado()->value,
                'estadoLabel' => $badgeConfig['label'],
                'badgeClass' => $badgeConfig['class'],
                'redirectUrl' => $nextState === 'finalizada'
                    ? $this->generateUrl('app_cirugia_show', ['id' => $cirugia->getId()])
                    : null,
                'headerControlsHtml' => $this->renderView('cirugia/_ver_header_controls.html.twig', ['cirugia' => $cirugia]),
                'stepperHtml' => $this->renderView('cirugia/_ver_stepper.html.twig', ['cirugia' => $cirugia]),
                'resumenHtml' => $this->renderView('cirugia/_ver_resumen_times.html.twig', ['cirugia' => $cirugia]),
            ];
            $this->publishCirugiaLive($hub, $cirugia, $livePayload);
            $this->publishBoardEvent($hub, $cirugia, 'state_changed');

            $responseData = array_merge(['success' => true], $livePayload);
            if ($nextState === 'finalizada') {
                $responseData['redirect_url'] = $livePayload['redirectUrl'];
            }

            return $this->json($responseData);
        }

        return $this->json(['success' => false], 400);
    }

    // 1. SHOW DETAILS
    #[Route('/{id}', name: 'app_cirugia_show', methods: ['GET'])]
    public function show(Cirugia $cirugia): Response
    {
        return $this->render('cirugia/show.html.twig', [
            'cirugia' => $cirugia,
        ]);
    }

    #[Route('/{id}/ver', name: 'app_cirugia_ver', methods: ['GET'])]
    public function ver(Request $request, Cirugia $cirugia): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN_QUIROFANO');

        if ($cirugia->getEstado() === CirugiaEstados::FINALIZADA || $cirugia->getEstado() === CirugiaEstados::CANCELADA) {
            if ($request->query->get('partial') === 'protocolo') {
                return $this->render('cirugia/_ver_protocolo_pane.html.twig', [
                    'cirugia' => $cirugia,
                    'protocoloForm' => $this->createForm(ProtocoloOperatorioType::class, new ProtocoloOperatorio())->createView(),
                ]);
            }
            $this->addFlash('info', 'Esta cirugía ya no está activa. Redirigiendo al expediente quirúrgico.');
            return $this->redirectToRoute('app_cirugia_show', ['id' => $cirugia->getId()]);
        }

        $consumo = new ConsumoQuirurgico();
        $consumoForm = $this->createForm(ConsumoQuirurgicoType::class, $consumo);

        $protocolo = new ProtocoloOperatorio();
        $protocoloForm = $this->createForm(ProtocoloOperatorioType::class, $protocolo);

        if ($request->query->get('partial') === 'protocolo') {
            return $this->render('cirugia/_ver_protocolo_pane.html.twig', [
                'cirugia' => $cirugia,
                'protocoloForm' => $protocoloForm->createView(),
            ]);
        }

        return $this->render('cirugia/ver.html.twig', [
            'cirugia' => $cirugia,
            'consumoForm' => $consumoForm->createView(),
            'protocoloForm' => $protocoloForm->createView(),
        ]);
    }

    #[Route('/{id}/registrar-consumo', name: 'app_cirugia_registrar_consumo', methods: ['POST'])]
    public function registrarConsumo(Request $request, Cirugia $cirugia, EntityManagerInterface $em, HubInterface $hub): Response
    {
        if (in_array($cirugia->getEstado(), [CirugiaEstados::FINALIZADA, CirugiaEstados::CANCELADA], true)) {
            $closedMsg = 'No se pueden agregar insumos a una cirugía finalizada o cancelada.';
            if ($request->isXmlHttpRequest()) {
                return $this->json(['success' => false, 'message' => $closedMsg], 400);
            }
            $this->addFlash('danger', $closedMsg);
            return $this->redirectToRoute('app_cirugia_show', ['id' => $cirugia->getId()]);
        }

        $consumo = new ConsumoQuirurgico();
        $form = $this->createForm(ConsumoQuirurgicoType::class, $consumo);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $consumo->setCirugia($cirugia);

            if ($consumo->isAportadoPorPaciente()) {
                if (trim((string) $consumo->getDescripcionArticuloExterno()) === '') {
                    $msg = 'Debe indicar la descripción del insumo externo aportado por el paciente.';
                    if ($request->isXmlHttpRequest()) {
                        return $this->json(['success' => false, 'message' => $msg], 422);
                    }
                    $this->addFlash('danger', $msg);
                    return $this->redirect($this->generateUrl('app_cirugia_ver', ['id' => $cirugia->getId()]) . '#consumos');
                }
            } else {
                $cantidadRequerida = $consumo->getCantidad();
                $articulo = $consumo->getArticuloInventario();
                if (!$articulo) {
                    $msg = 'Debe seleccionar un artículo del inventario hospitalario.';
                    if ($request->isXmlHttpRequest()) {
                        return $this->json(['success' => false, 'message' => $msg], 422);
                    }
                    $this->addFlash('danger', $msg);
                    return $this->redirect($this->generateUrl('app_cirugia_ver', ['id' => $cirugia->getId()]) . '#consumos');
                }

                // Fetch batches for this item that have stock, ordered by expiration date (FIFO)
                $lotesDisponibles = $em->getRepository(InventarioLote::class)->createQueryBuilder('l')
                    ->where('l.articulo = :articulo')
                    ->andWhere('l.cantidadActual > 0')
                    ->setParameter('articulo', $articulo)
                    ->orderBy('l.fechaCaducidad', 'ASC') // Closest to expiring first!
                    ->getQuery()
                    ->getResult();

                // Check if we even have enough total stock before modifying anything
                $stockTotal = array_reduce($lotesDisponibles, fn($sum, $lote) => $sum + $lote->getCantidadActual(), 0);

                if ($stockTotal < $cantidadRequerida) {
                    $stockMsg = 'No hay stock suficiente en inventario para ' . $articulo->getNombre() . '. Stock actual: ' . $stockTotal;
                    if ($request->isXmlHttpRequest()) {
                        return $this->json(['success' => false, 'message' => $stockMsg], 400);
                    }
                    $this->addFlash('danger', $stockMsg);
                    return $this->redirect($this->generateUrl('app_cirugia_ver', ['id' => $cirugia->getId()]) . '#consumos');
                }

                // Loop through batches and deduct stock
                foreach ($lotesDisponibles as $lote) {
                    if ($cantidadRequerida <= 0) {
                        break;
                    }

                    $stockEnLote = $lote->getCantidadActual();
                    $cantidadADescontar = min($stockEnLote, $cantidadRequerida);

                    $lote->setCantidadActual($stockEnLote - $cantidadADescontar);

                    $movimiento = new MovimientoInventario();
                    $movimiento->setInventarioLote($lote);
                    $movimiento->setTipoMovimiento(TipoMovimientoInventario::SALIDA);
                    $movimiento->setCantidad(-$cantidadADescontar);
                    $movimiento->setReferenciaOrigen('Kardex Quirúrgico - Cirugía ID: ' . $cirugia->getId());

                    $em->persist($movimiento);

                    $cantidadRequerida -= $cantidadADescontar;
                }
            }

            $cirugia->addConsumoQuirurgico($consumo);
            $em->persist($consumo);
            $em->flush();

            $kardexHtml = $this->renderView('cirugia/_ver_kardex_table.html.twig', ['cirugia' => $cirugia]);
            $count = $cirugia->getConsumoQuirurgicos()->count();

            $this->publishCirugiaLive($hub, $cirugia, [
                'type' => 'kardex',
                'cirugiaId' => $cirugia->getId(),
                'count' => $count,
                'html' => $kardexHtml,
            ]);

            if ($request->isXmlHttpRequest()) {
                return $this->json([
                    'success' => true,
                    'message' => 'Insumo registrado correctamente en el Kardex.',
                    'count' => $count,
                    'html' => $kardexHtml,
                ]);
            }

            $this->addFlash('success', 'Insumo registrado correctamente en el Kardex.');
        } else {
            if ($request->isXmlHttpRequest()) {
                return $this->json([
                    'success' => false,
                    'message' => 'Error en el formulario. Verifique los datos ingresados.',
                ], 422);
            }
            $this->addFlash('error', 'Error en el formulario. Verifique los datos ingresados.');
        }

        // Redirect back to the surgery view, focusing on the Consumos tab
        return $this->redirect($this->generateUrl('app_cirugia_ver', ['id' => $cirugia->getId()]) . '#consumos');
    }

    private function publishCirugiaLive(HubInterface $hub, Cirugia $cirugia, array $payload): void
    {
        try {
            $hub->publish(new Update(
                'cirugia/' . $cirugia->getId(),
                json_encode($payload, JSON_THROW_ON_ERROR)
            ));
        } catch (\Throwable) {
            // Evitar interrumpir transacciones clínicas si el hub Mercure no está accesible temporalmente
        }
    }

    private function publishBoardEvent(HubInterface $hub, Cirugia $cirugia, string $action): void
    {
        try {
            $hub->publish(new Update(
                'cirugia/board',
                json_encode([
                    'type' => 'board_changed',
                    'action' => $action,
                    'cirugiaId' => $cirugia->getId(),
                    'estado' => $cirugia->getEstado()?->value,
                    'fecha' => $cirugia->getFechaHoraProgramada()?->format('Y-m-d'),
                ], JSON_THROW_ON_ERROR)
            ));
        } catch (\Throwable) {
            // Evitar interrumpir transacciones clínicas si el hub Mercure no está accesible temporalmente
        }
    }

    #[Route('/{id}/redactar-protocolo', name: 'app_cirugia_redactar_protocolo', methods: ['POST'])]
    public function redactarProtocolo(Request $request, Cirugia $cirugia, EntityManagerInterface $em, HubInterface $hub): Response
    {
        $this->denyAccessUnlessGranted('ROLE_DOCTOR');

        // Security Check: Only allow writing if the surgery actually started or finished
        if (in_array($cirugia->getEstado()->value, ['programada', 'cancelada'])) {
            $this->addFlash('error', 'No puede redactar un protocolo para una cirugía que no se ha realizado.');
            return $this->redirect($this->generateUrl('app_cirugia_ver', ['id' => $cirugia->getId()]) . '#protocolo');
        }

        $protocolo = $cirugia->getProtocoloOperatorio() ?? new ProtocoloOperatorio();

        $form = $this->createForm(ProtocoloOperatorioType::class, $protocolo);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {

            // If it's a new protocol, set the immutable data
            if (!$protocolo->getId()) {
                $protocolo->setCirugia($cirugia);
                $cirugia->setProtocoloOperatorio($protocolo);
            }

            $em->persist($protocolo);
            $em->flush();

            $badgeConfig = $cirugia->getCirugiaEstadosBadgeConfig();
            $this->publishCirugiaLive($hub, $cirugia, [
                'type' => 'state',
                'protocoloSigned' => true,
                'cirugiaId' => $cirugia->getId(),
                'estado' => $cirugia->getEstado()->value,
                'estadoLabel' => $badgeConfig['label'],
                'badgeClass' => $badgeConfig['class'],
                'redirectUrl' => null,
                'headerControlsHtml' => $this->renderView('cirugia/_ver_header_controls.html.twig', ['cirugia' => $cirugia]),
                'stepperHtml' => $this->renderView('cirugia/_ver_stepper.html.twig', ['cirugia' => $cirugia]),
                'resumenHtml' => $this->renderView('cirugia/_ver_resumen_times.html.twig', ['cirugia' => $cirugia]),
            ]);
            $this->publishBoardEvent($hub, $cirugia, 'protocolo_signed');

            $this->addFlash('success', 'El Protocolo Operatorío ha sido firmado y guardado exitosamente.');
        }

        return $this->redirect($this->generateUrl('app_cirugia_ver', ['id' => $cirugia->getId()]) . '#protocolo');
    }

    // 2. EDIT SCHEDULE
    #[Route('/{id}/editar', name: 'app_cirugia_editar', methods: ['GET', 'POST'])]
    public function editar(Request $request, Cirugia $cirugia, EntityManagerInterface $em, HubInterface $hub): Response
    {
        //$this->denyAccessUnlessGranted('ROLE_ADMIN_QUIROFANO');

        // Only allow editing if it hasn't started yet!
        if (!in_array($cirugia->getEstado()->value, ['programada', 'en_sala', 'pre_op'])) {
            $this->addFlash('warning', 'No se puede editar la logística de una cirugía en curso o finalizada.');
            return $this->redirectToRoute('app_cirugia_agenda');
        }

        $form = $this->createForm(CirugiaType::class, $cirugia);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $em->flush();
            $this->publishBoardEvent($hub, $cirugia, 'edited');
            $this->addFlash('success', 'Datos de la cirugía actualizados.');
            return $this->redirectToRoute('app_cirugia_agenda');
        }

        return $this->render('cirugia/programar.html.twig', [
            'form' => $form->createView(),
            'is_edit' => true // Pass this to change the title of your Twig template!
        ]);
    }

    // 3. CANCEL SURGERY (Soft Delete / State Change)
    #[Route('/{id}/cancelar', name: 'app_cirugia_cancelar', methods: ['POST'])]
    public function cancelar(Request $request, Cirugia $cirugia, EntityManagerInterface $em, AuditService $auditService, HubInterface $hub): Response
    {
        // 1. Retrieve the reason sent by the Stimulus controller
        $motivo = $request->request->get('motivo_cancelacion');

        if (!$motivo) {
            $this->addFlash('error', 'El motivo de cancelación es obligatorio.');
            return $this->redirectToRoute('app_cirugia_agenda');
        }

        // 2. Update the entity
        $cirugia->setEstado(CirugiaEstados::CANCELADA);
        $cirugia->setMotivoCancelacion($motivo);

        $message = 'Cirugia cancelada por motivo: ' . $motivo;
        $auditService->persistAudit(
            AuditTipos::SURGERY_CANCELED,
            $message,
            $cirugia->getPaciente(),
            null,
            $cirugia
        );

        // Free the room!
        $cirugia->setQuirofano(null);

        $em->flush();
        $this->publishBoardEvent($hub, $cirugia, 'canceled');
        $this->addFlash('success', 'La cirugia ha sido cancelada exitosamente.');

        // Redirect back to the pending list
        return $this->redirectToRoute('app_cirugia_agenda');
    }

    #[Route('/{id}/pdf', name: 'app_cirugia_pdf', methods: ['GET'])]
    public function generatePdf(Cirugia $cirugia, EntityManagerInterface $entityManager): Response
    {
        $pdfOptions = new Options();
        $pdfOptions->set('defaultFont', 'Helvetica');
        $pdfOptions->set('isRemoteEnabled', true);

        $dompdf = new Dompdf($pdfOptions);

        $html = $this->renderView('cirugia/pdf/expediente_pdf.html.twig', [
            'entity' => $cirugia,
            'mainConfig' => $entityManager->getRepository(MainConfiguration::class)->find(1),
        ]);

        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return new Response(
            $dompdf->output(),
            Response::HTTP_OK,
            [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="expediente_cirugia_' . $cirugia->getId() . '.pdf"'
            ]
        );
    }
}

