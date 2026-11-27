<?php

namespace App\Controller;

use App\Entity\CitasConfiguraciones;
use App\Entity\Especialidades;
use App\Entity\StatusRecord;
use App\Entity\TurnoDoctor;
use App\Form\CitasConfiguracionesType;
use App\Repository\CitasConfiguracionesRepository;
use App\Repository\TurnoDoctorRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[Route('/citas/configuraciones')]
final class CitasConfiguracionesController extends AbstractController
{
    #[Route('/api/validate-capacity', name: 'app_citas_configuraciones_validate_capacity', methods: ['POST'])]
    public function validateCapacity(
        Request $request,
        TurnoDoctorRepository $turnoRepo,
        CitasConfiguracionesRepository $configRepo,
        EntityManagerInterface $em
    ): JsonResponse {
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return new JsonResponse(['valid' => false, 'hasSpecialty' => false, 'status' => 'error', 'message' => 'Carga JSON inválida.']);
        }

        $especialidadId = isset($data['especialidad']) && $data['especialidad'] !== '' ? (int) $data['especialidad'] : 0;
        $duracionCita = isset($data['duracionCita']) && $data['duracionCita'] !== '' ? (int) $data['duracionCita'] : 0;
        $maxPacientesDia = isset($data['maxPacientesDia']) && $data['maxPacientesDia'] !== '' ? (int) $data['maxPacientesDia'] : 0;
        $tieneTiempoReceso = filter_var($data['tieneTiempoReceso'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $tiempoReceso = $tieneTiempoReceso ? max(0, (int) ($data['tiempoReceso'] ?? 0)) : 0;
        $excludeId = isset($data['excludeId']) && $data['excludeId'] !== '' ? (int) $data['excludeId'] : 0;

        if ($especialidadId <= 0) {
            return new JsonResponse([
                'valid' => true,
                'hasSpecialty' => false,
                'status' => 'empty',
                'message' => 'Selecciona una especialidad para consultar los turnos médicos disponibles.',
            ]);
        }

        $statusActivo = $em->getRepository(StatusRecord::class)->getActive();
        $especialidad = $em->getRepository(Especialidades::class)->findOneBy([
            'id' => $especialidadId,
            'status' => $statusActivo,
        ]);

        if (!$especialidad) {
            return new JsonResponse([
                'valid' => false,
                'hasSpecialty' => false,
                'status' => 'error',
                'message' => 'La especialidad seleccionada no está activa o no existe.',
            ]);
        }

        $turnos = $this->fetchActiveTurnos($turnoRepo, $statusActivo, $especialidad);
        $consultorioMap = $turnos !== [] ? $this->getConsultorioNamesMap($em) : [];

        $activeConfigConflict = null;
        $existingActive = $configRepo->findOneBy([
            'especialidad' => $especialidad,
            'isActive' => true,
            'status' => $statusActivo,
        ]);
        if ($existingActive && $existingActive->getId() !== $excludeId) {
            $activeConfigConflict = [
                'id' => $existingActive->getId(),
                'maxPacientesDia' => $existingActive->getMaxPacientesDia(),
                'duracionCita' => $existingActive->getDuracionCita(),
                'editUrl' => $this->generateUrl('app_citas_configuraciones_edit', ['id' => $existingActive->getId()]),
            ];
        }

        $coverage = $this->buildCoverageSummary($turnos, $duracionCita > 0 ? $duracionCita : 0, $tiempoReceso, $consultorioMap);
        $hasTurnos = $coverage['turnosCount'] > 0;
        $turnosNewUrl = $this->generateUrl('app_turno_doctor_new');

        if (!$hasTurnos) {
            return new JsonResponse([
                'valid' => true,
                'hasSpecialty' => true,
                'hasTurnos' => false,
                'specialtyName' => $especialidad->getNombre(),
                'maxCapacity' => 0,
                'weeklyCapacity' => 0,
                'coverage' => $coverage,
                'activeConflictConfig' => $activeConfigConflict,
                'turnosNewUrl' => $turnosNewUrl,
                'status' => 'no_shifts',
                'message' => 'No hay médicos con turnos activos en esta especialidad. Puedes guardar la regla como borrador, pero necesitarás programar al menos un turno para agendar citas.',
            ]);
        }

        if ($duracionCita <= 0 || $maxPacientesDia <= 0) {
            return new JsonResponse([
                'valid' => true,
                'hasSpecialty' => true,
                'hasTurnos' => true,
                'specialtyName' => $especialidad->getNombre(),
                'maxCapacity' => $coverage['maxCapacity'],
                'weeklyCapacity' => $coverage['weeklyCapacity'],
                'coverage' => $coverage,
                'activeConflictConfig' => $activeConfigConflict,
                'turnosNewUrl' => $turnosNewUrl,
                'status' => 'info',
                'message' => sprintf(
                    'Cobertura detectada: %d %s y %d %s activos en %d %s. Indica cupo diario y duración (> 0) para simular los cupos por día.',
                    $coverage['doctorsCount'],
                    $coverage['doctorsCount'] === 1 ? 'médico' : 'médicos',
                    $coverage['turnosCount'],
                    $coverage['turnosCount'] === 1 ? 'turno' : 'turnos',
                    $coverage['coveredDaysCount'],
                    $coverage['coveredDaysCount'] === 1 ? 'día' : 'días'
                ),
            ]);
        }

        if ($maxPacientesDia > $coverage['maxCapacity']) {
            return new JsonResponse([
                'valid' => true,
                'hasSpecialty' => true,
                'hasTurnos' => true,
                'specialtyName' => $especialidad->getNombre(),
                'maxCapacity' => $coverage['maxCapacity'],
                'weeklyCapacity' => $coverage['weeklyCapacity'],
                'coverage' => $coverage,
                'activeConflictConfig' => $activeConfigConflict,
                'turnosNewUrl' => $turnosNewUrl,
                'status' => 'exceeds',
                'message' => sprintf(
                    'Con %d min por cita%s, los turnos activos alcanzan un máximo de %d cupos en su día pico (%d semanales). El límite de %d pacientes diarios no saturará el motor, pero solo podrá llenar hasta los cupos físicos reales disponibles.',
                    $duracionCita,
                    $tiempoReceso > 0 ? " + {$tiempoReceso} min de receso" : '',
                    $coverage['maxCapacity'],
                    $coverage['weeklyCapacity'],
                    $maxPacientesDia
                ),
            ]);
        }

        return new JsonResponse([
            'valid' => true,
            'hasSpecialty' => true,
            'hasTurnos' => true,
            'specialtyName' => $especialidad->getNombre(),
            'maxCapacity' => $coverage['maxCapacity'],
            'weeklyCapacity' => $coverage['weeklyCapacity'],
            'coverage' => $coverage,
            'activeConflictConfig' => $activeConfigConflict,
            'turnosNewUrl' => $turnosNewUrl,
            'status' => 'balanced',
            'message' => sprintf(
                'Capacidad equilibrada: tu límite de %d pacientes/día cabe cómodamente dentro del pico real de %d cupos diarios (%d cupos teóricos por semana).',
                $maxPacientesDia,
                $coverage['maxCapacity'],
                $coverage['weeklyCapacity']
            ),
        ]);
    }

    #[Route(name: 'app_citas_configuraciones_index', methods: ['GET'])]
    public function index(
        CitasConfiguracionesRepository $citasConfiguracionesRepository,
        TurnoDoctorRepository $turnoRepo,
        EntityManagerInterface $em
    ): Response {
        $statusRepo = $em->getRepository(StatusRecord::class);
        $statusRemove = $statusRepo->getRemove();
        $statusActivo = $statusRepo->getActive();

        $entities = $citasConfiguracionesRepository->createQueryBuilder('c')
            ->leftJoin('c.especialidad', 'e')->addSelect('e')
            ->where('c.status != :rem OR c.status IS NULL')
            ->setParameter('rem', $statusRemove)
            ->orderBy('c.isActive', 'DESC')
            ->addOrderBy('c.id', 'DESC')
            ->getQuery()
            ->getResult();

        // Precargar turnos activos y consultorios sin join de relación inversa en Consultorios
        $activeTurnos = $this->fetchActiveTurnos($turnoRepo, $statusActivo);
        $consultorioMap = $activeTurnos !== [] ? $this->getConsultorioNamesMap($em) : [];

        $turnosBySpecialty = [];
        foreach ($activeTurnos as $turno) {
            $espId = $turno->getEspecialidad()?->getId();
            if ($espId !== null) {
                $turnosBySpecialty[$espId][] = $turno;
            }
        }

        $rowMeta = [];
        $activeCount = 0;
        $inactiveCount = 0;
        $readyCount = 0;

        foreach ($entities as $config) {
            $esp = $config->getEspecialidad();
            $espId = $esp?->getId();
            $espTurnos = ($espId !== null && isset($turnosBySpecialty[$espId])) ? $turnosBySpecialty[$espId] : [];
            $receso = $config->isTieneTiempoReceso() ? (int) ($config->getTiempoReceso() ?? 0) : 0;
            $coverage = $this->buildCoverageSummary($espTurnos, (int) ($config->getDuracionCita() ?? 0), $receso, $consultorioMap);

            $rowMeta[$config->getId()] = [
                'coverage' => $coverage,
                'color' => TurnoDoctorController::resolveSpecialtyColor((string) ($esp?->getNombre() ?? '')),
            ];

            if ($config->isActive()) {
                $activeCount++;
                if ($coverage['turnosCount'] > 0) {
                    $readyCount++;
                }
            } else {
                $inactiveCount++;
            }
        }

        return $this->render('citas_configuraciones/index.html.twig', [
            'entities' => $entities,
            'rowMeta' => $rowMeta,
            'kpis' => [
                'totalCount' => count($entities),
                'activeCount' => $activeCount,
                'inactiveCount' => $inactiveCount,
                'readyCount' => $readyCount,
            ],
        ]);
    }

    #[Route('/new', name: 'app_citas_configuraciones_new', methods: ['GET', 'POST'])]
    public function new(Request $request, EntityManagerInterface $entityManager): Response
    {
        $citasConfiguracione = new CitasConfiguraciones();

        if ($request->isMethod('GET')) {
            $espId = $request->query->getInt('especialidad', 0);
            if ($espId > 0) {
                $activeStatus = $entityManager->getRepository(StatusRecord::class)->getActive();
                $esp = $entityManager->getRepository(Especialidades::class)->findOneBy([
                    'id' => $espId,
                    'status' => $activeStatus,
                ]);
                if ($esp) {
                    $citasConfiguracione->setEspecialidad($esp);
                }
            }
        }

        $form = $this->createForm(CitasConfiguracionesType::class, $citasConfiguracione);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $citasConfiguracione->setStatus($entityManager->getRepository(StatusRecord::class)->getActive());
            // Por seguridad del motor, toda nueva regla inicia como borrador inactivo hasta activación explícita
            $entityManager->persist($citasConfiguracione);
            $entityManager->flush();

            $this->addFlash('success', 'Configuración creada como borrador inactivo. Actívala cuando quieras habilitar el agendamiento automático.');
            return $this->redirectToRoute('app_citas_configuraciones_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('citas_configuraciones/new.html.twig', [
            'entity' => $citasConfiguracione,
            'form' => $form,
        ]);
    }

    #[Route('/{id}/toggle-active', name: 'app_citas_configuraciones_toggle_active', methods: ['POST'])]
    public function toggleActive(
        Request $request,
        CitasConfiguraciones $citasConfiguracione,
        EntityManagerInterface $entityManager,
        TurnoDoctorRepository $turnoRepo,
        ValidatorInterface $validator
    ): Response {
        $redirectTarget = $request->request->getString('_redirect', 'index');

        if ($this->isCsrfTokenValid('toggle' . $citasConfiguracione->getId(), $request->getPayload()->getString('_token'))) {
            if ($citasConfiguracione->isActive()) {
                $citasConfiguracione->setIsActive(false);
                $entityManager->flush();
                $this->addFlash('success', 'Configuración desactivada exitosamente.');
            } else {
                $citasConfiguracione->setIsActive(true);
                $errors = $validator->validate($citasConfiguracione);

                if (count($errors) > 0) {
                    $citasConfiguracione->setIsActive(false);
                    $this->addFlash('danger', 'No se pudo activar: ' . $errors[0]->getMessage());
                } else {
                    $entityManager->flush();
                    $statusActivo = $entityManager->getRepository(StatusRecord::class)->getActive();
                    $turnosCount = $turnoRepo->count([
                        'especialidad' => $citasConfiguracione->getEspecialidad(),
                        'isActive' => true,
                        'status' => $statusActivo,
                    ]);

                    if ($turnosCount === 0) {
                        $this->addFlash('warning', 'Configuración activada, pero esta especialidad aún no tiene turnos médicos activos. Programa al menos un turno para poder agendar citas.');
                    } else {
                        $this->addFlash('success', 'Configuración activada exitosamente.');
                    }
                }
            }
        } else {
            $this->addFlash('danger', 'Token CSRF inválido.');
        }

        if ($redirectTarget === 'show') {
            return $this->redirectToRoute('app_citas_configuraciones_show', ['id' => $citasConfiguracione->getId()], Response::HTTP_SEE_OTHER);
        }

        return $this->redirectToRoute('app_citas_configuraciones_index', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}', name: 'app_citas_configuraciones_show', methods: ['GET'])]
    public function show(
        CitasConfiguraciones $citasConfiguracione,
        TurnoDoctorRepository $turnoRepo,
        EntityManagerInterface $em
    ): Response {
        $statusRepo = $em->getRepository(StatusRecord::class);
        $statusRemove = $statusRepo->getRemove();
        if ($citasConfiguracione->getStatus()?->getId() === $statusRemove->getId()) {
            $this->addFlash('danger', 'Configuración no encontrada.');
            return $this->redirectToRoute('app_citas_configuraciones_index', [], Response::HTTP_SEE_OTHER);
        }

        $statusActivo = $statusRepo->getActive();
        $esp = $citasConfiguracione->getEspecialidad();
        $turnos = $esp ? $this->fetchActiveTurnos($turnoRepo, $statusActivo, $esp) : [];
        $consultorioMap = $turnos !== [] ? $this->getConsultorioNamesMap($em) : [];

        $receso = $citasConfiguracione->isTieneTiempoReceso() ? (int) ($citasConfiguracione->getTiempoReceso() ?? 0) : 0;
        $coverage = $this->buildCoverageSummary($turnos, (int) ($citasConfiguracione->getDuracionCita() ?? 0), $receso, $consultorioMap);

        return $this->render('citas_configuraciones/show.html.twig', [
            'entity' => $citasConfiguracione,
            'citas_configuracione' => $citasConfiguracione,
            'coverage' => $coverage,
            'specialty_color' => TurnoDoctorController::resolveSpecialtyColor((string) ($esp?->getNombre() ?? '')),
        ]);
    }

    #[Route('/{id}/edit', name: 'app_citas_configuraciones_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, CitasConfiguraciones $citasConfiguracione, EntityManagerInterface $entityManager): Response
    {
        $statusRemove = $entityManager->getRepository(StatusRecord::class)->getRemove();
        if ($citasConfiguracione->getStatus()?->getId() === $statusRemove->getId()) {
            $this->addFlash('danger', 'Configuración no encontrada.');
            return $this->redirectToRoute('app_citas_configuraciones_index', [], Response::HTTP_SEE_OTHER);
        }

        $form = $this->createForm(CitasConfiguracionesType::class, $citasConfiguracione);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->flush();

            $this->addFlash('success', 'Configuración actualizada exitosamente.');
            return $this->redirectToRoute('app_citas_configuraciones_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('citas_configuraciones/edit.html.twig', [
            'entity' => $citasConfiguracione,
            'form' => $form,
        ]);
    }

    #[Route('/{id}', name: 'app_citas_configuraciones_delete', methods: ['POST'])]
    public function delete(Request $request, CitasConfiguraciones $citasConfiguracione, EntityManagerInterface $entityManager): Response
    {
        $redirectTarget = $request->request->getString('_redirect', 'index');

        if ($this->isCsrfTokenValid('delete' . $citasConfiguracione->getId(), $request->getPayload()->getString('_token'))) {
            if ($citasConfiguracione->isActive()) {
                $this->addFlash('warning', 'Desactiva esta configuración antes de eliminarla.');
                if ($redirectTarget === 'show') {
                    return $this->redirectToRoute('app_citas_configuraciones_show', ['id' => $citasConfiguracione->getId()], Response::HTTP_SEE_OTHER);
                }
                return $this->redirectToRoute('app_citas_configuraciones_index', [], Response::HTTP_SEE_OTHER);
            }

            $citasConfiguracione->setStatus($entityManager->getRepository(StatusRecord::class)->getRemove());
            $citasConfiguracione->setIsActive(false);
            $entityManager->persist($citasConfiguracione);
            $entityManager->flush();
            $this->addFlash('success', 'Configuración enviada a la papelera.');
        } else {
            $this->addFlash('danger', 'Token CSRF inválido.');
        }

        return $this->redirectToRoute('app_citas_configuraciones_index', [], Response::HTTP_SEE_OTHER);
    }

    /**
     * Consulta turnos activos sin eager-join en `consultorio` para evitar crash
     * de Doctrine ObjectHydrator ante mapeo inverso faltante en Consultorios.
     *
     * @return TurnoDoctor[]
     */
    private function fetchActiveTurnos(
        TurnoDoctorRepository $turnoRepo,
        StatusRecord $statusActivo,
        ?Especialidades $especialidad = null
    ): array {
        $qb = $turnoRepo->createQueryBuilder('t')
            ->leftJoin('t.doctor', 'd')->addSelect('d')
            ->leftJoin('t.especialidad', 'e')->addSelect('e')
            ->where('t.isActive = :active')
            ->andWhere('t.status = :sts')
            ->setParameter('active', true)
            ->setParameter('sts', $statusActivo)
            ->orderBy('t.dayOfWeek', 'ASC')
            ->addOrderBy('t.startTime', 'ASC');

        if ($especialidad !== null) {
            $qb->andWhere('t.especialidad = :esp')
               ->setParameter('esp', $especialidad);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Precarga nombres de consultorios vía DQL escalar sin disparar proxy lazy N+1.
     *
     * @return array<int, string>
     */
    private function getConsultorioNamesMap(EntityManagerInterface $em): array
    {
        $rows = $em->createQuery('SELECT c.id, c.nombre FROM App\Entity\Consultorios c')
            ->getArrayResult();

        $map = [];
        foreach ($rows as $row) {
            if (!empty($row['nombre'])) {
                $map[(int) $row['id']] = (string) $row['nombre'];
            }
        }

        return $map;
    }

    /**
     * Resume cobertura L-D, médicos activos, consultorios y capacidad teórica de cupos
     * sobre un conjunto de turnos activos de una especialidad.
     *
     * @param TurnoDoctor[] $turnos
     * @param array<int, string> $consultorioNamesMap
     */
    private function buildCoverageSummary(
        array $turnos,
        int $duracionCita = 0,
        int $tiempoReceso = 0,
        array $consultorioNamesMap = []
    ): array {
        $daysMap = [];
        $dayDoctors = [];
        foreach (TurnoDoctorController::DAY_NAMES as $dayNum => $dayLabel) {
            $daysMap[$dayNum] = [
                'day' => $dayNum,
                'label' => $dayLabel,
                'shortLabel' => TurnoDoctorController::SHORT_DAY_NAMES[$dayNum] ?? $dayLabel,
                'turnos' => 0,
                'doctorsCount' => 0,
                'totalMinutes' => 0,
                'maxSlots' => $duracionCita > 0 ? 0 : null,
            ];
            $dayDoctors[$dayNum] = [];
        }

        $doctors = [];
        $consultorios = [];
        $totalSlotTime = $duracionCita > 0 ? ($duracionCita + max(0, $tiempoReceso)) : 0;

        foreach ($turnos as $turno) {
            $day = (int) $turno->getDayOfWeek();
            if (!isset($daysMap[$day])) {
                continue;
            }

            $daysMap[$day]['turnos']++;

            $doc = $turno->getDoctor();
            if ($doc && $doc->getId() !== null) {
                $docName = $doc->getNombreCompleto()
                    ?: trim(($doc->getNombre() ?? '') . ' ' . ($doc->getApellido() ?? ''));
                $doctors[$doc->getId()] = $docName ?: 'Médico';
                $dayDoctors[$day][$doc->getId()] = true;
            }

            $consId = $turno->getConsultorio()?->getId();
            if ($consId !== null && isset($consultorioNamesMap[$consId])) {
                $consultorios[$consId] = $consultorioNamesMap[$consId];
            }

            $start = $turno->getStartTime();
            $end = $turno->getEndTime();
            if ($start && $end) {
                $startMins = ((int) $start->format('H')) * 60 + (int) $start->format('i');
                $endMins = ((int) $end->format('H')) * 60 + (int) $end->format('i');
                if ($endMins > $startMins) {
                    $daysMap[$day]['totalMinutes'] += ($endMins - $startMins);

                    if ($duracionCita > 0 && $totalSlotTime > 0) {
                        $cursor = $startMins;
                        $slots = 0;
                        while (($cursor + $duracionCita) <= $endMins) {
                            $slots++;
                            $cursor += $totalSlotTime;
                        }
                        $daysMap[$day]['maxSlots'] += $slots;
                    }
                }
            }
        }

        $coveredDaysCount = 0;
        $maxCapacity = 0;
        $weeklyCapacity = 0;

        foreach ($daysMap as $dayNum => &$dayInfo) {
            $dayInfo['doctorsCount'] = count($dayDoctors[$dayNum]);
            if ($dayInfo['turnos'] > 0) {
                $coveredDaysCount++;
            }
            if ($dayInfo['maxSlots'] !== null) {
                $maxCapacity = max($maxCapacity, $dayInfo['maxSlots']);
                $weeklyCapacity += $dayInfo['maxSlots'];
            }
        }
        unset($dayInfo);

        return [
            'turnosCount' => count($turnos),
            'doctorsCount' => count($doctors),
            'doctorNames' => array_values($doctors),
            'consultorioNames' => array_values($consultorios),
            'coveredDaysCount' => $coveredDaysCount,
            'maxCapacity' => $maxCapacity,
            'weeklyCapacity' => $weeklyCapacity,
            'days' => array_values($daysMap),
        ];
    }
}
