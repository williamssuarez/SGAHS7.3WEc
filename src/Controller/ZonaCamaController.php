<?php

namespace App\Controller;

use App\Entity\StatusRecord;
use App\Entity\ZonaCama;
use App\Form\ZonaCamaType;
use App\Repository\CamaRepository;
use App\Repository\StatusRecordRepository;
use App\Repository\ZonaCamaRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/zona/cama')]
final class ZonaCamaController extends AbstractController
{
    #[Route(name: 'app_zona_cama_index', methods: ['GET'])]
    public function index(ZonaCamaRepository $zonaCamaRepository, CamaRepository $camaRepository): Response
    {
        $bedStats = [];
        foreach ($camaRepository->getActivesforTable() as $cama) {
            $zona = $cama->getZona();
            if (!$zona) {
                continue;
            }
            $zonaId = $zona->getId();
            if (!isset($bedStats[$zonaId])) {
                $bedStats[$zonaId] = [
                    'total' => 0,
                    'available' => 0,
                    'ocupied' => 0,
                    'cleaning' => 0,
                    'maintenance' => 0,
                ];
            }
            $bedStats[$zonaId]['total']++;
            $state = $cama->getEstado()?->value;
            if ($state !== null && isset($bedStats[$zonaId][$state])) {
                $bedStats[$zonaId][$state]++;
            }
        }

        return $this->render('zona_cama/index.html.twig', [
            'entities' => $zonaCamaRepository->getActivesforTable(),
            'bedStats' => $bedStats,
        ]);
    }

    #[Route('/new', name: 'app_zona_cama_new', methods: ['GET', 'POST'])]
    public function new(Request $request, EntityManagerInterface $entityManager): Response
    {
        $zonaCama = new ZonaCama();
        $form = $this->createForm(ZonaCamaType::class, $zonaCama);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->persist($zonaCama);
            $entityManager->flush();

            $this->addFlash('success', 'Registro Agregado.');
            return $this->redirectToRoute('app_zona_cama_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('zona_cama/new.html.twig', [
            'entity' => $zonaCama,
            'form' => $form,
        ]);
    }

    #[Route('/{id}', name: 'app_zona_cama_show', methods: ['GET'])]
    public function show(ZonaCama $zonaCama, StatusRecordRepository $statusRecordRepository, CamaRepository $camaRepository): Response
    {
        $activeStatus = $statusRecordRepository->getActive();
        if ($zonaCama->getStatus() != $activeStatus) {
            $this->addFlash('error', 'No se pudo encontrar la informacion.');
            return $this->redirectToRoute('app_zona_cama_index', [], Response::HTTP_SEE_OTHER);
        }

        $camas = $camaRepository->findBy(
            ['zona' => $zonaCama, 'status' => $activeStatus],
            ['codigo' => 'ASC']
        );

        return $this->render('zona_cama/show.html.twig', [
            'entity' => $zonaCama,
            'camas' => $camas,
        ]);
    }

    #[Route('/{id}/edit', name: 'app_zona_cama_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, ZonaCama $zonaCama, EntityManagerInterface $entityManager): Response
    {
        if ($zonaCama->getStatus() != $entityManager->getRepository(StatusRecord::class)->getActive()) {
            $this->addFlash('error', 'No se pudo encontrar la informacion.');
            return $this->redirectToRoute('app_zona_cama_index', [], Response::HTTP_SEE_OTHER);
        }

        $form = $this->createForm(ZonaCamaType::class, $zonaCama);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->flush();

            $this->addFlash('success', 'Registro Editado.');
            return $this->redirectToRoute('app_zona_cama_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('zona_cama/edit.html.twig', [
            'entity' => $zonaCama,
            'form' => $form,
        ]);
    }

    #[Route('/{id}', name: 'app_zona_cama_delete', methods: ['POST'])]
    public function delete(
        Request $request,
        ZonaCama $zonaCama,
        EntityManagerInterface $entityManager,
        CamaRepository $camaRepository,
        StatusRecordRepository $statusRecordRepository
    ): Response {
        if (!$this->isCsrfTokenValid('delete' . $zonaCama->getId(), $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'Token de seguridad inválido.');
            return $this->redirectToRoute('app_zona_cama_index', [], Response::HTTP_SEE_OTHER);
        }

        $activeStatus = $statusRecordRepository->getActive();
        if ($zonaCama->getStatus() != $activeStatus) {
            $this->addFlash('error', 'Informacion no encontrada.');
            return $this->redirectToRoute('app_zona_cama_index', [], Response::HTTP_SEE_OTHER);
        }

        if ($camaRepository->count(['zona' => $zonaCama, 'status' => $activeStatus]) > 0) {
            $this->addFlash('error', 'Hay camas activas asignadas a esta zona, reasigne o elimine las camas para poder eliminar esta zona.');
            return $this->redirectToRoute('app_zona_cama_index', [], Response::HTTP_SEE_OTHER);
        }

        $zonaCama->setStatus($statusRecordRepository->getRemove());
        $entityManager->persist($zonaCama);
        $entityManager->flush();

        $this->addFlash('success', 'La zona ha sido eliminada.');
        return $this->redirectToRoute('app_zona_cama_index', [], Response::HTTP_SEE_OTHER);
    }
}
