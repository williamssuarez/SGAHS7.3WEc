<?php

namespace App\Controller;

use App\Entity\Area;
use App\Entity\Habitacion;
use App\Entity\Hospitalizaciones;
use App\Enum\HospitalizacionEstados;
use App\Form\HabitacionType;
use App\Repository\AreaRepository;
use App\Repository\CamaHospitalizacionRepository;
use App\Repository\HabitacionRepository;
use App\Repository\StatusRecordRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/habitacion')]
final class HabitacionController extends AbstractController
{
    #[Route(name: 'app_habitacion_index', methods: ['GET'])]
    public function index(
        Request $request,
        HabitacionRepository $habitacionRepository,
        AreaRepository $areaRepository,
        CamaHospitalizacionRepository $camaRepository,
        StatusRecordRepository $statusRecordRepository
    ): Response {
        $activeStatus = $statusRecordRepository->getActive();
        $areas = $areaRepository->getActivesforTable();

        $requestedAreaId = $request->query->getInt('area');
        $activeAreaId = null;
        foreach ($areas as $area) {
            if ($area->getId() === $requestedAreaId) {
                $activeAreaId = $requestedAreaId;
                break;
            }
        }

        $entities = $activeAreaId !== null
            ? $habitacionRepository->findBy(['area' => $activeAreaId, 'status' => $activeStatus], ['nombre' => 'ASC'])
            : $habitacionRepository->getActivesforTable();

        $bedStats = [];
        foreach ($camaRepository->getActivesforTable() as $cama) {
            $habId = $cama->getHabitacion()?->getId();
            if ($habId === null) {
                continue;
            }
            if (!isset($bedStats[$habId])) {
                $bedStats[$habId] = ['total' => 0, 'available' => 0, 'ocupied' => 0];
            }
            $bedStats[$habId]['total']++;
            $state = $cama->getEstado()?->value;
            if ($state !== null && isset($bedStats[$habId][$state])) {
                $bedStats[$habId][$state]++;
            }
        }

        return $this->render('habitacion/index.html.twig', [
            'entities' => $entities,
            'areas' => $areas,
            'activeAreaId' => $activeAreaId,
            'bedStats' => $bedStats,
        ]);
    }

    #[Route('/new', name: 'app_habitacion_new', methods: ['GET', 'POST'])]
    public function new(
        Request $request,
        EntityManagerInterface $entityManager,
        AreaRepository $areaRepository,
        StatusRecordRepository $statusRecordRepository
    ): Response {
        $habitacion = new Habitacion();
        $selectedAreaId = $request->query->getInt('area');
        if ($selectedAreaId > 0) {
            $areaPreseleccionada = $areaRepository->findOneBy([
                'id' => $selectedAreaId,
                'status' => $statusRecordRepository->getActive(),
            ]);
            if ($areaPreseleccionada) {
                $habitacion->setArea($areaPreseleccionada);
            } else {
                $selectedAreaId = 0;
            }
        }

        $form = $this->createForm(HabitacionType::class, $habitacion);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->persist($habitacion);
            $entityManager->flush();

            $this->addFlash('success', 'Registro Agregado.');
            return $this->redirectToRoute('app_habitacion_index', $this->getAreaRedirectParams($habitacion->getArea()), Response::HTTP_SEE_OTHER);
        }

        return $this->render('habitacion/new.html.twig', [
            'entity' => $habitacion,
            'habitacion' => $habitacion,
            'form' => $form,
            'selectedAreaId' => $selectedAreaId > 0 ? $selectedAreaId : null,
        ]);
    }

    #[Route('/{id}', name: 'app_habitacion_show', methods: ['GET'])]
    public function show(
        Habitacion $habitacion,
        StatusRecordRepository $statusRecordRepository,
        CamaHospitalizacionRepository $camaRepository,
        EntityManagerInterface $entityManager
    ): Response {
        $activeStatus = $statusRecordRepository->getActive();
        if ($habitacion->getStatus() != $activeStatus) {
            $this->addFlash('error', 'No se pudo encontrar la información solicitada.');
            return $this->redirectToRoute('app_habitacion_index', [], Response::HTTP_SEE_OTHER);
        }

        $camas = $camaRepository->findBy(
            ['habitacion' => $habitacion, 'status' => $activeStatus],
            ['codigo' => 'ASC']
        );

        $bedStats = ['total' => 0, 'available' => 0, 'ocupied' => 0, 'cleaning' => 0, 'maintenance' => 0];
        foreach ($camas as $cama) {
            $bedStats['total']++;
            $state = $cama->getEstado()?->value;
            if ($state !== null && isset($bedStats[$state])) {
                $bedStats[$state]++;
            }
        }

        $activePatientsByCama = [];
        if ($bedStats['ocupied'] > 0) {
            $admitted = $entityManager->getRepository(Hospitalizaciones::class)->createQueryBuilder('h')
                ->select('h, p, c')
                ->join('h.paciente', 'p')
                ->join('h.camaActual', 'c')
                ->where('c.habitacion = :hab')
                ->andWhere('h.status = :sts')
                ->andWhere('h.estado = :admitted')
                ->setParameter('hab', $habitacion)
                ->setParameter('sts', $activeStatus)
                ->setParameter('admitted', HospitalizacionEstados::ADMITTED)
                ->orderBy('h.id', 'DESC')
                ->getQuery()
                ->getResult();

            foreach ($admitted as $hosp) {
                $camaId = $hosp->getCamaActual()?->getId();
                if ($camaId !== null && !isset($activePatientsByCama[$camaId])) {
                    $activePatientsByCama[$camaId] = $hosp;
                }
            }
        }

        return $this->render('habitacion/show.html.twig', [
            'entity' => $habitacion,
            'camas' => $camas,
            'bedStats' => $bedStats,
            'activePatientsByCama' => $activePatientsByCama,
        ]);
    }

    #[Route('/{id}/edit', name: 'app_habitacion_edit', methods: ['GET', 'POST'])]
    public function edit(
        Request $request,
        Habitacion $habitacion,
        EntityManagerInterface $entityManager,
        StatusRecordRepository $statusRecordRepository
    ): Response {
        if ($habitacion->getStatus() != $statusRecordRepository->getActive()) {
            $this->addFlash('error', 'No se pudo encontrar la información solicitada.');
            return $this->redirectToRoute('app_habitacion_index', [], Response::HTTP_SEE_OTHER);
        }

        $form = $this->createForm(HabitacionType::class, $habitacion);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->flush();

            $this->addFlash('success', 'Registro Editado.');
            return $this->redirectToRoute('app_habitacion_index', $this->getAreaRedirectParams($habitacion->getArea()), Response::HTTP_SEE_OTHER);
        }

        return $this->render('habitacion/edit.html.twig', [
            'entity' => $habitacion,
            'habitacion' => $habitacion,
            'form' => $form,
            'selectedAreaId' => $habitacion->getArea()?->getId(),
        ]);
    }

    #[Route('/{id}', name: 'app_habitacion_delete', methods: ['POST'])]
    public function delete(
        Request $request,
        Habitacion $habitacion,
        EntityManagerInterface $entityManager,
        StatusRecordRepository $statusRecordRepository,
        CamaHospitalizacionRepository $camaRepository
    ): Response {
        $redirectParams = $this->getAreaRedirectParams($habitacion->getArea());
        if (!$this->isCsrfTokenValid('delete' . $habitacion->getId(), $request->getPayload()->getString('_token'))) {
            if ($request->isXmlHttpRequest()) {
                return new Response('Token de seguridad inválido.', Response::HTTP_FORBIDDEN);
            }
            $this->addFlash('error', 'Token de seguridad inválido.');
            return $this->redirectToRoute('app_habitacion_index', $redirectParams, Response::HTTP_SEE_OTHER);
        }

        $activeStatus = $statusRecordRepository->getActive();
        if ($habitacion->getStatus() != $activeStatus) {
            if ($request->isXmlHttpRequest()) {
                return new Response('No se pudo encontrar la información solicitada.', Response::HTTP_NOT_FOUND);
            }
            $this->addFlash('error', 'No se pudo encontrar la información solicitada.');
            return $this->redirectToRoute('app_habitacion_index', $redirectParams, Response::HTTP_SEE_OTHER);
        }

        if ($camaRepository->count(['habitacion' => $habitacion, 'status' => $activeStatus]) > 0) {
            $msg = 'Hay camas activas asignadas a esta habitación; reasígnelas o elimínelas primero.';
            if ($request->isXmlHttpRequest()) {
                return new Response($msg, Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $this->addFlash('error', $msg);
            return $this->redirectToRoute('app_habitacion_index', $redirectParams, Response::HTTP_SEE_OTHER);
        }

        $habitacion->setStatus($statusRecordRepository->getRemove());
        $entityManager->persist($habitacion);
        $entityManager->flush();

        if ($request->isXmlHttpRequest()) {
            return new Response('La habitación ha sido eliminada.', Response::HTTP_OK);
        }

        $this->addFlash('success', 'La habitación ha sido eliminada.');
        return $this->redirectToRoute('app_habitacion_index', $redirectParams, Response::HTTP_SEE_OTHER);
    }

    private function getAreaRedirectParams(?Area $area): array
    {
        return $area ? ['area' => $area->getId()] : [];
    }
}
