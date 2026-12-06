<?php

namespace App\Controller;

use App\DataTable\Type\VisitaHospitalariaTableType;
use App\Entity\Hospitalizaciones;
use App\Entity\StatusRecord;
use App\Entity\VisitaHospitalaria;
use App\Enum\HospitalizacionEstados;
use App\Form\VisitaHospitalariaType;
use App\Repository\HorarioVisitasRepository;
use App\Repository\StatusRecordRepository;
use App\Repository\VisitaHospitalariaRepository;
use Doctrine\ORM\EntityManagerInterface;
use Omines\DataTablesBundle\DataTableFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/visita/hospitalaria')]
#[IsGranted('ROLE_RECEPTIONIST')]
final class VisitaHospitalariaController extends AbstractController
{
    #[Route(name: 'app_visita_hospitalaria_index', methods: ['GET'])]
    public function index(
        VisitaHospitalariaRepository $visitaHospitalariaRepository,
        HorarioVisitasRepository $horarioVisitasRepository
    ): Response {
        $entities = $visitaHospitalariaRepository->findActiveVisitsWithRelations();
        $openAreas = $horarioVisitasRepository->findOpenAreasAt(new \DateTime('now'));
        $todayVisitsCount = $visitaHospitalariaRepository->countTodayVisits();

        return $this->render('visita_hospitalaria/index.html.twig', [
            'entities' => $entities,
            'openAreas' => $openAreas,
            'metrics' => [
                'activas' => count($entities),
                'areasAbiertas' => count($openAreas),
                'hoy' => $todayVisitsCount,
            ],
        ]);
    }

    #[Route('/historial', name: 'app_visita_hospitalaria_historial', methods: ['GET', 'POST'])]
    public function historial(
        Request $request,
        DataTableFactory $dataTableFactory,
        VisitaHospitalariaRepository $visitaRepository
    ): Response {
        $allowedStates = ['all', 'ACTIVA', 'FINALIZADA'];
        $rawState = $request->query->get('state', 'all');
        $state = is_string($rawState) && in_array($rawState, $allowedStates, true) ? $rawState : 'all';

        [$startDate, $endDate, $isAllRange, $presetDates] = $this->resolveHistoryDateRange($request);

        $table = $dataTableFactory->createFromType(VisitaHospitalariaTableType::class, [
            'startDate' => $startDate,
            'endDate' => $endDate,
            'state' => $state,
        ], ['pageLength' => 10])->handleRequest($request);

        if ($table->isCallback()) {
            return $table->getResponse();
        }

        return $this->render('visita_hospitalaria/historial.html.twig', [
            'datatable' => $table,
            'currentState' => $state,
            'startDate' => $startDate ? $startDate->format('Y-m-d') : '',
            'endDate' => $endDate ? $endDate->format('Y-m-d') : '',
            'isAllRange' => $isAllRange,
            'presetDates' => $presetDates,
            'counts' => $visitaRepository->getHistoryCountsByPeriod($startDate, $endDate),
        ]);
    }

    #[Route('/pre-registrar', name: 'app_visitas_pre_registrar', methods: ['POST'])]
    public function preRegistrar(Request $request, EntityManagerInterface $em, StatusRecordRepository $statusRepo): Response
    {
        if (!$this->isCsrfTokenValid('pre_registrar_visita', $request->request->get('_token'))) {
            $this->addFlash('danger', 'Token de seguridad inválido.');
            return $this->redirectToRoute('app_visita_hospitalaria_index');
        }

        $pacienteId = $request->request->get('paciente_id');
        if (!$pacienteId) {
            $this->addFlash('danger', 'Debe seleccionar un paciente válido.');
            return $this->redirectToRoute('app_visita_hospitalaria_index');
        }

        $hospitalizacion = $em->getRepository(Hospitalizaciones::class)->findOneBy([
            'paciente' => $pacienteId,
            'estado' => HospitalizacionEstados::ADMITTED,
            'status' => $statusRepo->getActive(),
        ]);

        if (!$hospitalizacion) {
            $this->addFlash('danger', 'El paciente seleccionado no se encuentra hospitalizado actualmente.');
            return $this->redirectToRoute('app_visita_hospitalaria_index');
        }

        return $this->redirectToRoute('app_visitas_registrar', ['id' => $hospitalizacion->getId()]);
    }

    #[Route('/{id<\d+>}/registrar-visita', name: 'app_visitas_registrar', methods: ['GET', 'POST'])]
    public function registrarVisita(
        Request $request,
        Hospitalizaciones $hospitalizacion,
        EntityManagerInterface $em,
        HorarioVisitasRepository $horarioRepository,
        StatusRecordRepository $statusRepo
    ): Response {
        if ($hospitalizacion->getStatus()?->getId() !== $statusRepo->getActive()->getId()) {
            $this->addFlash('danger', 'El registro de hospitalización indicado no está activo.');
            return $this->redirectToRoute('app_visita_hospitalaria_index');
        }

        // 1. CHECK: Is the patient actually admitted?
        if ($hospitalizacion->getEstado() !== HospitalizacionEstados::ADMITTED) {
            $this->addFlash('danger', 'Este paciente no se encuentra hospitalizado actualmente.');
            return $this->redirectToRoute('app_visita_hospitalaria_index');
        }

        // 2. CHECK: Explicit medical restriction (null defaults to allowed)
        if ($hospitalizacion->isVisitasPermitidas() === false) {
            $nota = $hospitalizacion->getNotaRestriccionVisitas() ?: 'Restricción médica general.';
            $this->addFlash('danger', 'VISITAS RESTRINGIDAS: ' . $nota);
            return $this->redirectToRoute('app_visita_hospitalaria_index');
        }

        // 3. CHECK: Bed & area existence + visiting hours
        $cama = $hospitalizacion->getCamaActual();
        $area = $cama?->getHabitacion()?->getArea();
        if (!$area) {
            $this->addFlash('warning', 'El paciente no tiene una ubicación física asignada para validar horario de visitas.');
            return $this->redirectToRoute('app_visita_hospitalaria_index');
        }

        if (!$horarioRepository->isAreaOpenForVisits($area, new \DateTime())) {
            $this->addFlash('warning', 'Fuera de horario de visitas para el área de ' . $area->getNombre() . '.');
            return $this->redirectToRoute('app_visita_hospitalaria_index');
        }

        $visitaHospitalarium = new VisitaHospitalaria();
        $visitaHospitalarium->setHospitalizacion($hospitalizacion);

        $form = $this->createForm(VisitaHospitalariaType::class, $visitaHospitalarium);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $visitaHospitalarium->setEstado('ACTIVA');
            $visitaHospitalarium->setFechaHoraEntrada(new \DateTime());
            $em->persist($visitaHospitalarium);
            $em->flush();

            $this->addFlash('success', 'Visita registrada. Entregar pase de visitante.');
            return $this->redirectToRoute('app_visita_hospitalaria_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('visita_hospitalaria/new.html.twig', [
            'entity' => $visitaHospitalarium,
            'form' => $form,
        ]);
    }

    #[Route('/{id<\d+>}/marcar-salida', name: 'app_visitas_marcar_salida', methods: ['POST'])]
    public function marcarSalida(
        Request $request,
        VisitaHospitalaria $visita,
        EntityManagerInterface $em,
        StatusRecordRepository $statusRepo
    ): Response {
        if ($visita->getStatus()?->getId() !== $statusRepo->getActive()->getId()) {
            throw $this->createNotFoundException('Visita no encontrada.');
        }

        if ($this->isCsrfTokenValid('checkout' . $visita->getId(), $request->request->get('_token'))) {
            if ($visita->getEstado() === 'FINALIZADA') {
                $this->addFlash('warning', 'La salida de este visitante ya había sido registrada.');
            } else {
                $visita->setEstado('FINALIZADA');
                $visita->setFechaHoraSalida(new \DateTime());
                $em->flush();

                $this->addFlash('success', 'Salida registrada correctamente. Pase de visitante invalidado.');
            }
        } else {
            $this->addFlash('danger', 'Token de seguridad inválido.');
        }

        return $this->redirectToRoute('app_visita_hospitalaria_index', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id<\d+>}', name: 'app_visita_hospitalaria_show', methods: ['GET'])]
    public function show(VisitaHospitalaria $visitaHospitalarium, StatusRecordRepository $statusRepo): Response
    {
        if ($visitaHospitalarium->getStatus()?->getId() !== $statusRepo->getActive()->getId()) {
            throw $this->createNotFoundException('Visita no encontrada.');
        }

        return $this->render('visita_hospitalaria/show.html.twig', [
            'visita_hospitalarium' => $visitaHospitalarium,
        ]);
    }

    #[Route('/{id<\d+>}/edit', name: 'app_visita_hospitalaria_edit', methods: ['GET', 'POST'])]
    public function edit(
        Request $request,
        VisitaHospitalaria $visitaHospitalarium,
        EntityManagerInterface $entityManager,
        StatusRecordRepository $statusRepo
    ): Response {
        if ($visitaHospitalarium->getStatus()?->getId() !== $statusRepo->getActive()->getId()) {
            throw $this->createNotFoundException('Visita no encontrada.');
        }

        $form = $this->createForm(VisitaHospitalariaType::class, $visitaHospitalarium);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->flush();
            $this->addFlash('success', 'Datos de la visita actualizados correctamente.');

            return $this->redirectToRoute('app_visita_hospitalaria_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('visita_hospitalaria/edit.html.twig', [
            'visita_hospitalarium' => $visitaHospitalarium,
            'form' => $form,
        ]);
    }

    #[Route('/{id<\d+>}', name: 'app_visita_hospitalaria_delete', methods: ['POST'])]
    public function delete(
        Request $request,
        VisitaHospitalaria $visitaHospitalarium,
        EntityManagerInterface $entityManager,
        StatusRecordRepository $statusRepo
    ): Response {
        if ($visitaHospitalarium->getStatus()?->getId() !== $statusRepo->getActive()->getId()) {
            throw $this->createNotFoundException('Visita no encontrada.');
        }

        if ($this->isCsrfTokenValid('delete' . $visitaHospitalarium->getId(), $request->getPayload()->getString('_token'))) {
            $status = $statusRepo->getRemove();
            $visitaHospitalarium->setStatus($status);
            $entityManager->persist($visitaHospitalarium);
            $entityManager->flush();

            $this->addFlash('success', 'Registro de visita eliminado correctamente.');
        } else {
            $this->addFlash('danger', 'Token de seguridad inválido.');
        }

        return $this->redirectToRoute('app_visita_hospitalaria_index', [], Response::HTTP_SEE_OTHER);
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

        $rawStart = $request->query->get('start_date');
        $rawEnd = $request->query->get('end_date');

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
}
