<?php

namespace App\Controller;

use App\Entity\HospitalizacionCama;
use App\Entity\Hospitalizaciones;
use App\Enum\CamaEstados;
use App\Enum\HospitalizacionEstados;
use App\Form\CamaHospitalizacionType;
use App\Repository\AreaRepository;
use App\Repository\CamaHospitalizacionRepository;
use App\Repository\HabitacionRepository;
use App\Repository\StatusRecordRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/hospitalizacioncama')]
final class CamaHospitalizacionController extends AbstractController
{
    #[Route(name: 'app_hospitalizacioncama_index', methods: ['GET'])]
    public function index(
        Request $request,
        CamaHospitalizacionRepository $camaRepository,
        AreaRepository $areaRepository,
        HabitacionRepository $habitacionRepository,
        StatusRecordRepository $statusRecordRepository,
        EntityManagerInterface $entityManager
    ): Response {
        $activeStatus = $statusRecordRepository->getActive();
        $areas = $areaRepository->getActivesforTable();
        $habitaciones = $habitacionRepository->getActivesforTable();
        $camas = $camaRepository->getActivesforTable();

        $habitacionesByArea = [];
        $camasByHabitacion = [];
        $areaBedStats = [];

        foreach ($areas as $area) {
            $areaId = $area->getId();
            $habitacionesByArea[$areaId] = [];
            $areaBedStats[$areaId] = ['total' => 0, 'available' => 0, 'ocupied' => 0];
        }

        foreach ($habitaciones as $habitacion) {
            $areaId = $habitacion->getArea()?->getId();
            if ($areaId !== null && isset($habitacionesByArea[$areaId])) {
                $habitacionesByArea[$areaId][] = $habitacion;
                $camasByHabitacion[$habitacion->getId()] = [];
            }
        }

        $kpis = [
            'total' => 0,
            'available' => 0,
            'ocupied' => 0,
            'cleaning' => 0,
            'maintenance' => 0,
        ];

        foreach ($camas as $cama) {
            $hab = $cama->getHabitacion();
            $areaId = $hab?->getArea()?->getId();
            if (!$hab || $areaId === null || !isset($camasByHabitacion[$hab->getId()])) {
                continue;
            }
            $camasByHabitacion[$hab->getId()][] = $cama;
            $kpis['total']++;
            $areaBedStats[$areaId]['total']++;
            $state = $cama->getEstado()?->value;
            if ($state !== null && isset($kpis[$state])) {
                $kpis[$state]++;
            }
            if ($state !== null && isset($areaBedStats[$areaId][$state])) {
                $areaBedStats[$areaId][$state]++;
            }
        }

        $requestedAreaId = $request->query->getInt('area');
        $activeAreaId = null;
        if ($requestedAreaId > 0 && isset($habitacionesByArea[$requestedAreaId])) {
            $activeAreaId = $requestedAreaId;
        } elseif (!empty($areas)) {
            $activeAreaId = $areas[0]->getId();
        }

        $activeHospitalizacionesByCama = [];
        $activeHospitalizaciones = $entityManager->getRepository(Hospitalizaciones::class)->createQueryBuilder('h')
            ->select('h, p, c')
            ->leftJoin('h.paciente', 'p')
            ->innerJoin('h.camaActual', 'c')
            ->where('h.status = :sts')
            ->andWhere('h.camaActual IS NOT NULL')
            ->andWhere('h.estado = :hospEstado')
            ->orderBy('h.id', 'DESC')
            ->setParameter('sts', $activeStatus)
            ->setParameter('hospEstado', HospitalizacionEstados::ADMITTED)
            ->getQuery()
            ->getResult();

        foreach ($activeHospitalizaciones as $hosp) {
            $camaId = $hosp->getCamaActual()?->getId();
            if ($camaId !== null && !isset($activeHospitalizacionesByCama[$camaId])) {
                $activeHospitalizacionesByCama[$camaId] = $hosp;
            }
        }

        return $this->render('cama_hospitalizacion/index.html.twig', [
            'areas' => $areas,
            'habitacionesByArea' => $habitacionesByArea,
            'camasByHabitacion' => $camasByHabitacion,
            'areaBedStats' => $areaBedStats,
            'kpis' => $kpis,
            'activeAreaId' => $activeAreaId,
            'activeHospitalizacionesByCama' => $activeHospitalizacionesByCama,
        ]);
    }

    #[Route('/new', name: 'app_hospitalizacioncama_new', methods: ['GET', 'POST'])]
    public function new(
        Request $request,
        EntityManagerInterface $entityManager,
        HabitacionRepository $habitacionRepository,
        StatusRecordRepository $statusRecordRepository
    ): Response {
        $cama = new HospitalizacionCama();
        $activeStatus = $statusRecordRepository->getActive();
        $selectedAreaId = $request->query->getInt('area');
        $selectedHabitacionId = $request->query->getInt('habitacion');

        if ($selectedHabitacionId > 0) {
            $hab = $habitacionRepository->findOneBy(['id' => $selectedHabitacionId, 'status' => $activeStatus]);
            if ($hab) {
                $cama->setHabitacion($hab);
                $selectedAreaId = $hab->getArea()?->getId() ?? 0;
            }
        } elseif ($selectedAreaId > 0) {
            $hab = $habitacionRepository->findOneBy(['area' => $selectedAreaId, 'status' => $activeStatus], ['nombre' => 'ASC']);
            if ($hab) {
                $cama->setHabitacion($hab);
            }
        }

        $form = $this->createForm(CamaHospitalizacionType::class, $cama);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $cama->setEstado(CamaEstados::AVAILABLE);
            $entityManager->persist($cama);
            $entityManager->flush();

            $this->addFlash('success', 'Registro creado.');
            return $this->redirectToRoute('app_hospitalizacioncama_index', $this->getAreaRedirectParams($cama), Response::HTTP_SEE_OTHER);
        }

        return $this->render('cama_hospitalizacion/new.html.twig', [
            'entity' => $cama,
            'form' => $form,
            'selectedAreaId' => $selectedAreaId > 0 ? $selectedAreaId : null,
        ]);
    }

    #[Route('/{id}', name: 'app_hospitalizacioncama_show', methods: ['GET'])]
    public function show(
        HospitalizacionCama $cama,
        StatusRecordRepository $statusRecordRepository,
        EntityManagerInterface $entityManager
    ): Response {
        $activeStatus = $statusRecordRepository->getActive();
        if ($cama->getStatus() != $activeStatus) {
            $this->addFlash('error', 'Información no encontrada.');
            return $this->redirectToRoute('app_hospitalizacioncama_index', [], Response::HTTP_SEE_OTHER);
        }

        $activeHospitalizacion = null;
        if ($cama->getEstado() === CamaEstados::OCUPIED) {
            $activeHospitalizacion = $entityManager->getRepository(Hospitalizaciones::class)->findOneBy(
                [
                    'camaActual' => $cama,
                    'status' => $activeStatus,
                    'estado' => HospitalizacionEstados::ADMITTED,
                ],
                ['id' => 'DESC']
            );
        }

        return $this->render('cama_hospitalizacion/show.html.twig', [
            'entity' => $cama,
            'cama' => $cama,
            'activeHospitalizacion' => $activeHospitalizacion,
        ]);
    }

    #[Route('/{id}/edit', name: 'app_hospitalizacioncama_edit', methods: ['GET', 'POST'])]
    public function edit(
        Request $request,
        HospitalizacionCama $cama,
        EntityManagerInterface $entityManager,
        StatusRecordRepository $statusRecordRepository
    ): Response {
        if ($cama->getStatus() != $statusRecordRepository->getActive()) {
            $this->addFlash('error', 'Información no encontrada.');
            return $this->redirectToRoute('app_hospitalizacioncama_index', [], Response::HTTP_SEE_OTHER);
        }

        $form = $this->createForm(CamaHospitalizacionType::class, $cama);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->flush();

            $this->addFlash('success', 'Registro actualizado.');
            return $this->redirectToRoute('app_hospitalizacioncama_index', $this->getAreaRedirectParams($cama), Response::HTTP_SEE_OTHER);
        }

        return $this->render('cama_hospitalizacion/edit.html.twig', [
            'entity' => $cama,
            'form' => $form,
            'selectedAreaId' => $cama->getHabitacion()?->getArea()?->getId(),
        ]);
    }

    #[Route('/{id}/maintenance', name: 'app_hospitalizacioncama_maintenance', methods: ['POST'])]
    public function maintenance(Request $request, HospitalizacionCama $cama, EntityManagerInterface $entityManager, StatusRecordRepository $statusRecordRepository): Response
    {
        return $this->transitionBedState(
            $request,
            $cama,
            'maintenance',
            $entityManager,
            $statusRecordRepository,
            CamaEstados::MAINTENANCE,
            'La cama ha sido mandada a mantenimiento.'
        );
    }

    #[Route('/{id}/cleaning', name: 'app_hospitalizacioncama_cleaning', methods: ['POST'])]
    public function cleaning(Request $request, HospitalizacionCama $cama, EntityManagerInterface $entityManager, StatusRecordRepository $statusRecordRepository): Response
    {
        return $this->transitionBedState(
            $request,
            $cama,
            'cleaning',
            $entityManager,
            $statusRecordRepository,
            CamaEstados::CLEANING,
            'La cama ha sido mandada a limpiar.'
        );
    }

    #[Route('/{id}/finish-cleaning', name: 'app_hospitalizacioncama_finish_cleaning', methods: ['POST'])]
    public function finishClening(Request $request, HospitalizacionCama $cama, EntityManagerInterface $entityManager, StatusRecordRepository $statusRecordRepository): Response
    {
        return $this->transitionBedState(
            $request,
            $cama,
            'finish_cleaning',
            $entityManager,
            $statusRecordRepository,
            CamaEstados::AVAILABLE,
            'La cama ya está limpia y disponible para hospitalizaciones.',
            true
        );
    }

    #[Route('/{id}/reactivate', name: 'app_hospitalizacioncama_reactivate', methods: ['POST'])]
    public function reactivate(Request $request, HospitalizacionCama $cama, EntityManagerInterface $entityManager, StatusRecordRepository $statusRecordRepository): Response
    {
        return $this->transitionBedState(
            $request,
            $cama,
            'reactivate',
            $entityManager,
            $statusRecordRepository,
            CamaEstados::AVAILABLE,
            'La cama ha sido reactivada exitosamente.'
        );
    }

    #[Route('/{id}', name: 'app_hospitalizacioncama_delete', methods: ['POST'])]
    public function delete(
        Request $request,
        HospitalizacionCama $cama,
        EntityManagerInterface $entityManager,
        StatusRecordRepository $statusRecordRepository
    ): Response {
        $redirectParams = $this->getAreaRedirectParams($cama);
        if (!$this->isCsrfTokenValid('delete' . $cama->getId(), $request->getPayload()->getString('_token'))) {
            if ($request->isXmlHttpRequest()) {
                return new Response('Token de seguridad inválido.', Response::HTTP_FORBIDDEN);
            }
            $this->addFlash('error', 'Token de seguridad inválido.');
            return $this->redirectToRoute('app_hospitalizacioncama_index', $redirectParams, Response::HTTP_SEE_OTHER);
        }

        if ($cama->getStatus() != $statusRecordRepository->getActive()) {
            if ($request->isXmlHttpRequest()) {
                return new Response('Información no encontrada.', Response::HTTP_NOT_FOUND);
            }
            $this->addFlash('error', 'Información no encontrada.');
            return $this->redirectToRoute('app_hospitalizacioncama_index', $redirectParams, Response::HTTP_SEE_OTHER);
        }

        if ($cama->getEstado() === CamaEstados::OCUPIED) {
            $msg = 'No se puede eliminar la cama porque se encuentra ocupada por un paciente.';
            if ($request->isXmlHttpRequest()) {
                return new Response($msg, Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $this->addFlash('error', $msg);
            return $this->redirectToRoute('app_hospitalizacioncama_index', $redirectParams, Response::HTTP_SEE_OTHER);
        }

        $cama->setStatus($statusRecordRepository->getRemove());
        $entityManager->persist($cama);
        $entityManager->flush();

        if ($request->isXmlHttpRequest()) {
            return new Response('La cama ha sido eliminada.', Response::HTTP_OK);
        }

        $this->addFlash('success', 'La cama ha sido eliminada.');
        return $this->redirectToRoute('app_hospitalizacioncama_index', $redirectParams, Response::HTTP_SEE_OTHER);
    }

    private function transitionBedState(
        Request $request,
        HospitalizacionCama $cama,
        string $tokenPrefix,
        EntityManagerInterface $entityManager,
        StatusRecordRepository $statusRecordRepository,
        CamaEstados $targetState,
        string $successMessage,
        bool $requireCleaning = false
    ): Response {
        $redirectParams = $this->getAreaRedirectParams($cama);
        if (!$this->isCsrfTokenValid($tokenPrefix . $cama->getId(), $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'Token de seguridad inválido.');
            return $this->redirectToRoute('app_hospitalizacioncama_index', $redirectParams, Response::HTTP_SEE_OTHER);
        }

        if ($cama->getStatus() != $statusRecordRepository->getActive()) {
            $this->addFlash('error', 'Información no encontrada.');
            return $this->redirectToRoute('app_hospitalizacioncama_index', $redirectParams, Response::HTTP_SEE_OTHER);
        }

        if ($requireCleaning && $cama->getEstado() !== CamaEstados::CLEANING) {
            $this->addFlash('error', 'La cama no se encuentra en proceso de limpieza.');
            return $this->redirectToRoute('app_hospitalizacioncama_index', $redirectParams, Response::HTTP_SEE_OTHER);
        }

        if (!$requireCleaning && $cama->getEstado() === CamaEstados::OCUPIED) {
            $this->addFlash('error', 'No se puede cambiar el estado de la cama porque está ocupada.');
            return $this->redirectToRoute('app_hospitalizacioncama_index', $redirectParams, Response::HTTP_SEE_OTHER);
        }

        $cama->setEstado($targetState);
        $entityManager->persist($cama);
        $entityManager->flush();

        $this->addFlash('success', $successMessage);
        return $this->redirectToRoute('app_hospitalizacioncama_index', $redirectParams, Response::HTTP_SEE_OTHER);
    }

    private function getAreaRedirectParams(HospitalizacionCama $cama): array
    {
        $area = $cama->getHabitacion()?->getArea();
        return $area ? ['area' => $area->getId()] : [];
    }
}
