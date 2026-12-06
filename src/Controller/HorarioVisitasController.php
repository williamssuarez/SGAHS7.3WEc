<?php

namespace App\Controller;

use App\Entity\Area;
use App\Entity\HorarioVisitas;
use App\Entity\StatusRecord;
use App\Form\HorarioVisitasType;
use App\Repository\AreaRepository;
use App\Repository\HorarioVisitasRepository;
use App\Repository\StatusRecordRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/horario/visitas')]
final class HorarioVisitasController extends AbstractController
{
    #[Route(name: 'app_horario_visitas_index', methods: ['GET'])]
    public function index(
        Request $request,
        HorarioVisitasRepository $horarioVisitasRepository,
        AreaRepository $areaRepository,
        StatusRecordRepository $statusRecordRepository
    ): Response {
        $activeStatus = $statusRecordRepository->getActive();
        $areas = $areaRepository->getActivesforTable();
        $horarios = $horarioVisitasRepository->findBy(
            ['status' => $activeStatus],
            ['diaSemana' => 'ASC', 'horaInicio' => 'ASC']
        );

        $now = new \DateTime();
        $currentDay = (int) $now->format('N');
        $currentTimeStr = $now->format('H:i:s');

        $horariosByArea = [];
        foreach ($areas as $area) {
            $horariosByArea[$area->getId()] = [];
        }

        $coveredAreas = [];
        $openAreas = [];
        $totalHorarios = 0;

        foreach ($horarios as $horario) {
            $areaId = $horario->getArea()?->getId();
            $dia = $horario->getDiaSemana();
            if ($areaId === null || $dia === null || !isset($horariosByArea[$areaId])) {
                continue;
            }
            $horariosByArea[$areaId][$dia] = $horario;
            $coveredAreas[$areaId] = true;
            $totalHorarios++;

            $inicioStr = $horario->getHoraInicio()?->format('H:i:s');
            $finStr = $horario->getHoraFin()?->format('H:i:s');
            if ($dia === $currentDay && $inicioStr !== null && $finStr !== null && $inicioStr <= $currentTimeStr && $finStr >= $currentTimeStr) {
                $openAreas[$areaId] = true;
            }
        }

        $requestedAreaId = $request->query->getInt('area');
        $activeAreaId = null;
        if ($requestedAreaId > 0 && isset($horariosByArea[$requestedAreaId])) {
            $activeAreaId = $requestedAreaId;
        } elseif (!empty($areas)) {
            $activeAreaId = $areas[0]->getId();
        }

        return $this->render('horario_visitas/index.html.twig', [
            'areas' => $areas,
            'horariosByArea' => $horariosByArea,
            'activeAreaId' => $activeAreaId,
            'diasMap' => HorarioVisitas::DIAS_SEMANA,
            'currentDay' => $currentDay,
            'currentTimeStr' => $currentTimeStr,
            'kpis' => [
                'total' => $totalHorarios,
                'areasCubiertas' => count($coveredAreas),
                'abiertasAhora' => count($openAreas),
                'totalAreas' => count($areas),
            ],
        ]);
    }

    #[Route('/new', name: 'app_horario_visitas_new', methods: ['GET', 'POST'])]
    public function new(
        Request $request,
        EntityManagerInterface $entityManager,
        AreaRepository $areaRepository,
        HorarioVisitasRepository $horarioVisitasRepository,
        StatusRecordRepository $statusRecordRepository
    ): Response {
        $activeStatus = $statusRecordRepository->getActive();
        $horarioVisita = new HorarioVisitas();

        $selectedAreaId = $request->query->getInt('area');
        if ($selectedAreaId > 0) {
            $area = $areaRepository->findOneBy(['id' => $selectedAreaId, 'status' => $activeStatus]);
            if ($area) {
                $horarioVisita->setArea($area);
            } else {
                $selectedAreaId = 0;
            }
        }

        $selectedDia = $request->query->getInt('dia');
        if (isset(HorarioVisitas::DIAS_SEMANA[$selectedDia])) {
            $horarioVisita->setDiaSemana($selectedDia);
        }

        $form = $this->createForm(HorarioVisitasType::class, $horarioVisita);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->validateSchedule($form, $horarioVisita, $horarioVisitasRepository, $activeStatus);

            if ($form->isValid()) {
                $entityManager->persist($horarioVisita);
                $entityManager->flush();

                $this->addFlash('success', 'Horario de visita creado satisfactoriamente.');
                return $this->redirectToRoute('app_horario_visitas_index', $this->getAreaRedirectParams($horarioVisita->getArea()), Response::HTTP_SEE_OTHER);
            }
        }

        return $this->render('horario_visitas/new.html.twig', [
            'entity' => $horarioVisita,
            'form' => $form,
            'selectedAreaId' => $selectedAreaId > 0 ? $selectedAreaId : null,
        ]);
    }

    #[Route('/{id}', name: 'app_horario_visitas_show', methods: ['GET'])]
    public function show(HorarioVisitas $horarioVisita, StatusRecordRepository $statusRecordRepository): Response
    {
        if ($horarioVisita->getStatus() != $statusRecordRepository->getActive()) {
            $this->addFlash('error', 'No se pudo encontrar la información solicitada.');
            return $this->redirectToRoute('app_horario_visitas_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('horario_visitas/show.html.twig', [
            'entity' => $horarioVisita,
            'horario_visita' => $horarioVisita,
        ]);
    }

    #[Route('/{id}/edit', name: 'app_horario_visitas_edit', methods: ['GET', 'POST'])]
    public function edit(
        Request $request,
        HorarioVisitas $horarioVisita,
        EntityManagerInterface $entityManager,
        HorarioVisitasRepository $horarioVisitasRepository,
        StatusRecordRepository $statusRecordRepository
    ): Response {
        $activeStatus = $statusRecordRepository->getActive();
        if ($horarioVisita->getStatus() != $activeStatus) {
            $this->addFlash('error', 'No se pudo encontrar la información solicitada.');
            return $this->redirectToRoute('app_horario_visitas_index', [], Response::HTTP_SEE_OTHER);
        }

        $form = $this->createForm(HorarioVisitasType::class, $horarioVisita);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->validateSchedule($form, $horarioVisita, $horarioVisitasRepository, $activeStatus, $horarioVisita->getId());

            if ($form->isValid()) {
                $entityManager->flush();

                $this->addFlash('success', 'Horario de visita actualizado.');
                return $this->redirectToRoute('app_horario_visitas_index', $this->getAreaRedirectParams($horarioVisita->getArea()), Response::HTTP_SEE_OTHER);
            }
        }

        return $this->render('horario_visitas/edit.html.twig', [
            'entity' => $horarioVisita,
            'form' => $form,
            'selectedAreaId' => $horarioVisita->getArea()?->getId(),
        ]);
    }

    #[Route('/{id}', name: 'app_horario_visitas_delete', methods: ['POST'])]
    public function delete(
        Request $request,
        HorarioVisitas $horarioVisitas,
        EntityManagerInterface $entityManager,
        StatusRecordRepository $statusRecordRepository
    ): Response {
        $redirectParams = $this->getAreaRedirectParams($horarioVisitas->getArea());
        $submittedToken = $request->getPayload()->getString('_token');

        if (!$this->isCsrfTokenValid('delete' . $horarioVisitas->getId(), $submittedToken)) {
            if ($request->isXmlHttpRequest()) {
                return new JsonResponse('Token de seguridad inválido.', Response::HTTP_FORBIDDEN);
            }
            $this->addFlash('error', 'Token de seguridad inválido.');
            return $this->redirectToRoute('app_horario_visitas_index', $redirectParams, Response::HTTP_SEE_OTHER);
        }

        $activeStatus = $statusRecordRepository->getActive();
        if ($horarioVisitas->getStatus() != $activeStatus) {
            if ($request->isXmlHttpRequest()) {
                return new JsonResponse('No se pudo encontrar la información solicitada.', Response::HTTP_NOT_FOUND);
            }
            $this->addFlash('error', 'No se pudo encontrar la información solicitada.');
            return $this->redirectToRoute('app_horario_visitas_index', $redirectParams, Response::HTTP_SEE_OTHER);
        }

        $horarioVisitas->setStatus($statusRecordRepository->getRemove());
        $entityManager->persist($horarioVisitas);
        $entityManager->flush();

        if ($request->isXmlHttpRequest()) {
            return new JsonResponse('Horario eliminado con éxito.', Response::HTTP_OK);
        }

        $this->addFlash('success', 'El horario de visita ha sido eliminado.');
        return $this->redirectToRoute('app_horario_visitas_index', $redirectParams, Response::HTTP_SEE_OTHER);
    }

    private function validateSchedule(
        FormInterface $form,
        HorarioVisitas $horario,
        HorarioVisitasRepository $repository,
        StatusRecord $activeStatus,
        ?int $excludeId = null
    ): void {
        $inicio = $horario->getHoraInicio();
        $fin = $horario->getHoraFin();
        if ($inicio !== null && $fin !== null && $fin->format('H:i:s') <= $inicio->format('H:i:s')) {
            $form->get('horaFin')->addError(new FormError('La hora de finalización debe ser posterior a la hora de inicio.'));
        }

        $area = $horario->getArea();
        $dia = $horario->getDiaSemana();
        if ($area !== null && $dia !== null) {
            $existing = $repository->findOneBy([
                'status' => $activeStatus,
                'area' => $area,
                'diaSemana' => $dia,
            ]);
            if ($existing && $existing->getId() !== $excludeId) {
                $form->get('diaSemana')->addError(new FormError('Ya existe un horario activo configurado para esta área y día.'));
            }
        }
    }

    private function getAreaRedirectParams(?Area $area): array
    {
        return $area ? ['area' => $area->getId()] : [];
    }
}
