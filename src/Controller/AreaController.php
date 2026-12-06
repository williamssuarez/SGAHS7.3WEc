<?php

namespace App\Controller;

use App\Entity\Area;
use App\Form\AreaType;
use App\Repository\AreaRepository;
use App\Repository\CamaHospitalizacionRepository;
use App\Repository\HabitacionRepository;
use App\Repository\HorarioVisitasRepository;
use App\Repository\StatusRecordRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/area')]
final class AreaController extends AbstractController
{
    #[Route(name: 'app_area_index', methods: ['GET'])]
    public function index(
        AreaRepository $areaRepository,
        HabitacionRepository $habitacionRepository,
        CamaHospitalizacionRepository $camaRepository,
        HorarioVisitasRepository $horarioVisitasRepository,
        StatusRecordRepository $statusRecordRepository
    ): Response {
        $activeStatus = $statusRecordRepository->getActive();

        $roomStats = [];
        foreach ($habitacionRepository->getActivesforTable() as $habitacion) {
            $areaId = $habitacion->getArea()?->getId();
            if ($areaId !== null) {
                $roomStats[$areaId] = ($roomStats[$areaId] ?? 0) + 1;
            }
        }

        $bedStats = [];
        foreach ($camaRepository->getActivesforTable() as $cama) {
            $areaId = $cama->getHabitacion()?->getArea()?->getId();
            if ($areaId === null) {
                continue;
            }
            if (!isset($bedStats[$areaId])) {
                $bedStats[$areaId] = ['total' => 0, 'available' => 0, 'ocupied' => 0];
            }
            $bedStats[$areaId]['total']++;
            $state = $cama->getEstado()?->value;
            if ($state !== null && isset($bedStats[$areaId][$state])) {
                $bedStats[$areaId][$state]++;
            }
        }

        $visitasCount = [];
        foreach ($horarioVisitasRepository->findBy(['status' => $activeStatus]) as $horario) {
            $areaId = $horario->getArea()?->getId();
            if ($areaId !== null) {
                $visitasCount[$areaId] = ($visitasCount[$areaId] ?? 0) + 1;
            }
        }

        return $this->render('area/index.html.twig', [
            'entities' => $areaRepository->getActivesforTable(),
            'roomStats' => $roomStats,
            'bedStats' => $bedStats,
            'visitasCount' => $visitasCount,
        ]);
    }

    #[Route('/new', name: 'app_area_new', methods: ['GET', 'POST'])]
    public function new(Request $request, EntityManagerInterface $entityManager): Response
    {
        $area = new Area();
        $form = $this->createForm(AreaType::class, $area);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->persist($area);
            $entityManager->flush();

            $this->addFlash('success', 'Registro Agregado.');
            return $this->redirectToRoute('app_area_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('area/new.html.twig', [
            'entity' => $area,
            'area' => $area,
            'form' => $form,
        ]);
    }

    #[Route('/{id}', name: 'app_area_show', methods: ['GET'])]
    public function show(
        Area $area,
        StatusRecordRepository $statusRecordRepository,
        HabitacionRepository $habitacionRepository,
        CamaHospitalizacionRepository $camaRepository,
        HorarioVisitasRepository $horarioVisitasRepository
    ): Response {
        $activeStatus = $statusRecordRepository->getActive();
        if ($area->getStatus() != $activeStatus) {
            $this->addFlash('error', 'No se pudo encontrar la información solicitada.');
            return $this->redirectToRoute('app_area_index', [], Response::HTTP_SEE_OTHER);
        }

        $habitaciones = $habitacionRepository->findBy(
            ['area' => $area, 'status' => $activeStatus],
            ['nombre' => 'ASC']
        );

        $roomBedCounts = [];
        $bedStats = ['total' => 0, 'available' => 0, 'ocupied' => 0, 'cleaning' => 0, 'maintenance' => 0];
        foreach ($camaRepository->getActivesforTable() as $cama) {
            $hab = $cama->getHabitacion();
            if (!$hab || $hab->getArea()?->getId() !== $area->getId()) {
                continue;
            }
            $habId = $hab->getId();
            $roomBedCounts[$habId] = ($roomBedCounts[$habId] ?? 0) + 1;
            $bedStats['total']++;
            $state = $cama->getEstado()?->value;
            if ($state !== null && isset($bedStats[$state])) {
                $bedStats[$state]++;
            }
        }

        $horarios = $horarioVisitasRepository->findBy(
            ['area' => $area, 'status' => $activeStatus],
            ['diaSemana' => 'ASC', 'horaInicio' => 'ASC']
        );

        return $this->render('area/show.html.twig', [
            'entity' => $area,
            'habitaciones' => $habitaciones,
            'roomBedCounts' => $roomBedCounts,
            'bedStats' => $bedStats,
            'horarios' => $horarios,
        ]);
    }

    #[Route('/{id}/edit', name: 'app_area_edit', methods: ['GET', 'POST'])]
    public function edit(
        Request $request,
        Area $area,
        EntityManagerInterface $entityManager,
        StatusRecordRepository $statusRecordRepository
    ): Response {
        if ($area->getStatus() != $statusRecordRepository->getActive()) {
            $this->addFlash('error', 'No se pudo encontrar la información solicitada.');
            return $this->redirectToRoute('app_area_index', [], Response::HTTP_SEE_OTHER);
        }

        $form = $this->createForm(AreaType::class, $area);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->flush();

            $this->addFlash('success', 'Registro Editado.');
            return $this->redirectToRoute('app_area_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('area/edit.html.twig', [
            'entity' => $area,
            'area' => $area,
            'form' => $form,
        ]);
    }

    #[Route('/{id}', name: 'app_area_delete', methods: ['POST'])]
    public function delete(
        Request $request,
        Area $area,
        EntityManagerInterface $entityManager,
        StatusRecordRepository $statusRecordRepository,
        HabitacionRepository $habitacionRepository,
        HorarioVisitasRepository $horarioVisitasRepository
    ): Response {
        if (!$this->isCsrfTokenValid('delete' . $area->getId(), $request->getPayload()->getString('_token'))) {
            if ($request->isXmlHttpRequest()) {
                return new Response('Token de seguridad inválido.', Response::HTTP_FORBIDDEN);
            }
            $this->addFlash('error', 'Token de seguridad inválido.');
            return $this->redirectToRoute('app_area_index', [], Response::HTTP_SEE_OTHER);
        }

        $activeStatus = $statusRecordRepository->getActive();
        if ($area->getStatus() != $activeStatus) {
            if ($request->isXmlHttpRequest()) {
                return new Response('No se pudo encontrar la información solicitada.', Response::HTTP_NOT_FOUND);
            }
            $this->addFlash('error', 'No se pudo encontrar la información solicitada.');
            return $this->redirectToRoute('app_area_index', [], Response::HTTP_SEE_OTHER);
        }

        if ($habitacionRepository->count(['area' => $area, 'status' => $activeStatus]) > 0) {
            $msg = 'Hay habitaciones activas asignadas a esta área; reasígnelas o elimínelas primero.';
            if ($request->isXmlHttpRequest()) {
                return new Response($msg, Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $this->addFlash('error', $msg);
            return $this->redirectToRoute('app_area_index', [], Response::HTTP_SEE_OTHER);
        }

        if ($horarioVisitasRepository->count(['area' => $area, 'status' => $activeStatus]) > 0) {
            $msg = 'Hay horarios de visita activos vinculados a esta área; elimínelos primero.';
            if ($request->isXmlHttpRequest()) {
                return new Response($msg, Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $this->addFlash('error', $msg);
            return $this->redirectToRoute('app_area_index', [], Response::HTTP_SEE_OTHER);
        }

        $area->setStatus($statusRecordRepository->getRemove());
        $entityManager->persist($area);
        $entityManager->flush();

        if ($request->isXmlHttpRequest()) {
            return new Response('El área ha sido eliminada.', Response::HTTP_OK);
        }

        $this->addFlash('success', 'El área ha sido eliminada.');
        return $this->redirectToRoute('app_area_index', [], Response::HTTP_SEE_OTHER);
    }
}
