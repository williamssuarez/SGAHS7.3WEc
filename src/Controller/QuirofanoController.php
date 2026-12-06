<?php

namespace App\Controller;

use App\Entity\Quirofano;
use App\Enum\CirugiaEstados;
use App\Form\QuirofanoType;
use App\Repository\CirugiaRepository;
use App\Repository\QuirofanoRepository;
use App\Repository\StatusRecordRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/quirofano')]
final class QuirofanoController extends AbstractController
{
    #[Route(name: 'app_quirofano_index', methods: ['GET'])]
    public function index(
        QuirofanoRepository $quirofanoRepository,
        CirugiaRepository $cirugiaRepository,
        StatusRecordRepository $statusRecordRepository
    ): Response {
        $activeStatus = $statusRecordRepository->getActive();
        $quirofanos = $quirofanoRepository->getActivesforTable();

        $todayStart = (new \DateTime('today'))->setTime(0, 0, 0);
        $todayEnd = (new \DateTime('today'))->setTime(23, 59, 59);
        $inUseStates = [
            CirugiaEstados::EN_SALA,
            CirugiaEstados::PRE_OP,
            CirugiaEstados::TRANS_OP,
            CirugiaEstados::POST_OP,
        ];
        $blockingDeleteStates = [
            CirugiaEstados::PROGRAMADA,
            ...$inUseStates,
        ];

        $stats = [];
        foreach ($quirofanos as $quirofano) {
            $stats[$quirofano->getId()] = [
                'countToday' => 0,
                'inUse' => false,
                'nextSurgery' => null,
                'canDelete' => true,
            ];
        }

        if ($quirofanos !== []) {
            $activeCirugias = $cirugiaRepository->createQueryBuilder('c')
                ->select('c', 'p', 'q')
                ->leftJoin('c.paciente', 'p')
                ->innerJoin('c.quirofano', 'q')
                ->where('c.status = :sts')
                ->andWhere('c.quirofano IN (:rooms)')
                ->setParameter('sts', $activeStatus)
                ->setParameter('rooms', $quirofanos)
                ->orderBy('c.fechaHoraProgramada', 'ASC')
                ->getQuery()
                ->getResult();

            foreach ($activeCirugias as $cirugia) {
                $roomId = $cirugia->getQuirofano()?->getId();
                if ($roomId === null || !isset($stats[$roomId])) {
                    continue;
                }

                $estado = $cirugia->getEstado();
                $fecha = $cirugia->getFechaHoraProgramada();

                if ($estado !== CirugiaEstados::CANCELADA && $fecha >= $todayStart && $fecha <= $todayEnd) {
                    $stats[$roomId]['countToday']++;
                }

                if ($estado !== null && in_array($estado, $inUseStates, true)) {
                    $stats[$roomId]['inUse'] = true;
                }

                if ($estado !== null && in_array($estado, $blockingDeleteStates, true)) {
                    $stats[$roomId]['canDelete'] = false;

                    if ($stats[$roomId]['nextSurgery'] === null && $fecha >= $todayStart) {
                        $stats[$roomId]['nextSurgery'] = $cirugia;
                    }
                }
            }
        }

        $kpis = [
            'total' => count($quirofanos),
            'available' => 0,
            'inUse' => 0,
            'maintenance' => 0,
            'surgeriesToday' => 0,
        ];

        foreach ($quirofanos as $quirofano) {
            $stat = $stats[$quirofano->getId()];
            $kpis['surgeriesToday'] += $stat['countToday'];
            if ($quirofano->getEstado() === 'maintenance') {
                $kpis['maintenance']++;
            } elseif ($stat['inUse']) {
                $kpis['inUse']++;
            } else {
                $kpis['available']++;
            }
        }

        return $this->render('quirofano/index.html.twig', [
            'entities' => $quirofanos,
            'stats' => $stats,
            'kpis' => $kpis,
        ]);
    }

    #[Route('/new', name: 'app_quirofano_new', methods: ['GET', 'POST'])]
    public function new(Request $request, EntityManagerInterface $entityManager): Response
    {
        $quirofano = new Quirofano();
        $form = $this->createForm(QuirofanoType::class, $quirofano);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->persist($quirofano);
            $entityManager->flush();

            $this->addFlash('success', 'Quirófano registrado correctamente.');
            return $this->redirectToRoute('app_quirofano_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('quirofano/new.html.twig', [
            'entity' => $quirofano,
            'form' => $form,
        ]);
    }

    #[Route('/{id}', name: 'app_quirofano_show', methods: ['GET'])]
    public function show(
        Quirofano $quirofano,
        CirugiaRepository $cirugiaRepository,
        StatusRecordRepository $statusRecordRepository
    ): Response {
        $activeStatus = $statusRecordRepository->getActive();
        if ($quirofano->getStatus() !== $activeStatus) {
            $this->addFlash('error', 'No se pudo encontrar el quirófano solicitado.');
            return $this->redirectToRoute('app_quirofano_index', [], Response::HTTP_SEE_OTHER);
        }

        $cirugias = $cirugiaRepository->findBy(
            [
                'status' => $activeStatus,
                'quirofano' => $quirofano,
            ],
            ['fechaHoraProgramada' => 'DESC']
        );

        $todayStart = (new \DateTime('today'))->setTime(0, 0, 0);
        $todayEnd = (new \DateTime('today'))->setTime(23, 59, 59);
        $inProgressStates = [
            CirugiaEstados::EN_SALA,
            CirugiaEstados::PRE_OP,
            CirugiaEstados::TRANS_OP,
            CirugiaEstados::POST_OP,
        ];
        $blockingStates = [CirugiaEstados::PROGRAMADA, ...$inProgressStates];

        $roomStats = [
            'total' => count($cirugias),
            'today' => 0,
            'inProgress' => 0,
            'completed' => 0,
        ];
        $canDelete = true;

        foreach ($cirugias as $cirugia) {
            $estado = $cirugia->getEstado();
            $fecha = $cirugia->getFechaHoraProgramada();

            if ($estado !== CirugiaEstados::CANCELADA && $fecha >= $todayStart && $fecha <= $todayEnd) {
                $roomStats['today']++;
            }
            if ($estado !== null && in_array($estado, $inProgressStates, true)) {
                $roomStats['inProgress']++;
            }
            if ($estado === CirugiaEstados::FINALIZADA) {
                $roomStats['completed']++;
            }
            if ($estado !== null && in_array($estado, $blockingStates, true)) {
                $canDelete = false;
            }
        }

        return $this->render('quirofano/show.html.twig', [
            'quirofano' => $quirofano,
            'cirugias' => $cirugias,
            'roomStats' => $roomStats,
            'canDelete' => $canDelete,
        ]);
    }

    #[Route('/{id}/edit', name: 'app_quirofano_edit', methods: ['GET', 'POST'])]
    public function edit(
        Request $request,
        Quirofano $quirofano,
        EntityManagerInterface $entityManager,
        StatusRecordRepository $statusRecordRepository
    ): Response {
        if ($quirofano->getStatus() !== $statusRecordRepository->getActive()) {
            $this->addFlash('error', 'No se pudo encontrar el quirófano solicitado.');
            return $this->redirectToRoute('app_quirofano_index', [], Response::HTTP_SEE_OTHER);
        }

        $form = $this->createForm(QuirofanoType::class, $quirofano);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->flush();

            $this->addFlash('success', 'Quirófano actualizado correctamente.');
            return $this->redirectToRoute('app_quirofano_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('quirofano/edit.html.twig', [
            'entity' => $quirofano,
            'form' => $form,
        ]);
    }

    #[Route('/{id}', name: 'app_quirofano_delete', methods: ['POST'])]
    public function delete(
        Request $request,
        Quirofano $quirofano,
        EntityManagerInterface $entityManager,
        CirugiaRepository $cirugiaRepository,
        StatusRecordRepository $statusRecordRepository
    ): Response {
        if (!$this->isCsrfTokenValid('delete' . $quirofano->getId(), $request->getPayload()->getString('_token'))) {
            if ($request->isXmlHttpRequest()) {
                return new Response('Token de seguridad inválido.', Response::HTTP_UNAUTHORIZED);
            }
            $this->addFlash('error', 'Token de seguridad inválido.');
            return $this->redirectToRoute('app_quirofano_index', [], Response::HTTP_SEE_OTHER);
        }

        $activeStatus = $statusRecordRepository->getActive();
        $blockingCount = $cirugiaRepository->createQueryBuilder('c')
            ->select('COUNT(c.id)')
            ->where('c.quirofano = :room')
            ->andWhere('c.status = :sts')
            ->andWhere('c.estado IN (:states)')
            ->setParameter('room', $quirofano)
            ->setParameter('sts', $activeStatus)
            ->setParameter('states', [
                CirugiaEstados::PROGRAMADA,
                CirugiaEstados::EN_SALA,
                CirugiaEstados::PRE_OP,
                CirugiaEstados::TRANS_OP,
                CirugiaEstados::POST_OP,
            ])
            ->getQuery()
            ->getSingleScalarResult();

        if ((int) $blockingCount > 0) {
            $msg = 'No se puede eliminar este quirófano porque tiene cirugías programadas o en curso.';
            if ($request->isXmlHttpRequest()) {
                return new Response($msg, Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $this->addFlash('error', $msg);
            return $this->redirectToRoute('app_quirofano_index', [], Response::HTTP_SEE_OTHER);
        }

        $quirofano->setStatus($statusRecordRepository->getRemove());
        $entityManager->persist($quirofano);
        $entityManager->flush();

        if ($request->isXmlHttpRequest()) {
            return new Response('El quirófano ha sido eliminado.', Response::HTTP_OK);
        }

        $this->addFlash('success', 'El quirófano ha sido eliminado.');
        return $this->redirectToRoute('app_quirofano_index', [], Response::HTTP_SEE_OTHER);
    }
}
