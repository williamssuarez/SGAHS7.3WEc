<?php

namespace App\Controller;

use App\Entity\Cama;
use App\Entity\Emergencia;
use App\Entity\StatusRecord;
use App\Entity\ZonaCama;
use App\Enum\CamaEstados;
use App\Enum\EmergenciasEstados;
use App\Form\CamaType;
use App\Repository\CamaRepository;
use App\Repository\StatusRecordRepository;
use App\Repository\ZonaCamaRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/cama')]
final class CamaController extends AbstractController
{
    #[Route(name: 'app_cama_index', methods: ['GET'])]
    public function index(
        Request $request,
        CamaRepository $camaRepository,
        ZonaCamaRepository $zonaCamaRepository,
        StatusRecordRepository $statusRecordRepository,
        EntityManagerInterface $entityManager
    ): Response {
        $zonas = $zonaCamaRepository->getActivesforTable();
        $camas = $camaRepository->getActivesforTable();

        $camasAgrupadas = [];
        foreach ($zonas as $zona) {
            $camasAgrupadas[$zona->getId()] = [];
        }

        $kpis = [
            'total' => 0,
            'available' => 0,
            'ocupied' => 0,
            'cleaning' => 0,
            'maintenance' => 0,
        ];

        foreach ($camas as $cama) {
            if ($cama->getZona() && isset($camasAgrupadas[$cama->getZona()->getId()])) {
                $camasAgrupadas[$cama->getZona()->getId()][] = $cama;
                $kpis['total']++;
                $state = $cama->getEstado()?->value;
                if ($state !== null && isset($kpis[$state])) {
                    $kpis[$state]++;
                }
            }
        }

        $requestedZonaId = $request->query->getInt('zona');
        $activeZonaId = null;
        if ($requestedZonaId > 0 && isset($camasAgrupadas[$requestedZonaId])) {
            $activeZonaId = $requestedZonaId;
        } elseif (!empty($zonas)) {
            $activeZonaId = $zonas[0]->getId();
        }

        $activeEmergenciasByCama = [];
        $activeEmergencias = $entityManager->getRepository(Emergencia::class)->createQueryBuilder('e')
            ->select('e, p, t, c')
            ->leftJoin('e.paciente', 'p')
            ->leftJoin('e.triage', 't')
            ->innerJoin('e.camaActual', 'c')
            ->where('e.status = :sts')
            ->andWhere('e.camaActual IS NOT NULL')
            ->andWhere('e.estado = :emEstado')
            ->orderBy('e.id', 'DESC')
            ->setParameter('sts', $statusRecordRepository->getActive())
            ->setParameter('emEstado', EmergenciasEstados::IN_TREATMENT)
            ->getQuery()
            ->getResult();

        foreach ($activeEmergencias as $emergencia) {
            $camaId = $emergencia->getCamaActual()?->getId();
            if ($camaId !== null) {
                $activeEmergenciasByCama[$camaId] = $emergencia;
            }
        }

        return $this->render('cama/index.html.twig', [
            'zonas' => $zonas,
            'camasAgrupadas' => $camasAgrupadas,
            'kpis' => $kpis,
            'activeZonaId' => $activeZonaId,
            'activeEmergenciasByCama' => $activeEmergenciasByCama,
        ]);
    }

    #[Route('/new', name: 'app_cama_new', methods: ['GET', 'POST'])]
    public function new(
        Request $request,
        EntityManagerInterface $entityManager,
        ZonaCamaRepository $zonaCamaRepository,
        StatusRecordRepository $statusRecordRepository
    ): Response {
        $cama = new Cama();
        $selectedZonaId = $request->query->getInt('zona');
        if ($selectedZonaId > 0) {
            $zonaPreseleccionada = $zonaCamaRepository->findOneBy([
                'id' => $selectedZonaId,
                'status' => $statusRecordRepository->getActive(),
            ]);
            if ($zonaPreseleccionada) {
                $cama->setZona($zonaPreseleccionada);
            } else {
                $selectedZonaId = 0;
            }
        }

        $form = $this->createForm(CamaType::class, $cama);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $cama->setEstado(CamaEstados::AVAILABLE);
            $entityManager->persist($cama);
            $entityManager->flush();

            $this->addFlash('success', 'Registro creado.');
            return $this->redirectToRoute('app_cama_index', $this->getZonaRedirectParams($cama->getZona()), Response::HTTP_SEE_OTHER);
        }

        return $this->render('cama/new.html.twig', [
            'entity' => $cama,
            'form' => $form,
            'selectedZonaId' => $selectedZonaId > 0 ? $selectedZonaId : null,
        ]);
    }

    #[Route('/{id}', name: 'app_cama_show', methods: ['GET'])]
    public function show(Cama $cama, StatusRecordRepository $statusRecordRepository, EntityManagerInterface $entityManager): Response
    {
        $activeStatus = $statusRecordRepository->getActive();
        if ($cama->getStatus() != $activeStatus) {
            $this->addFlash('error', 'Información no encontrada.');
            return $this->redirectToRoute('app_cama_index', [], Response::HTTP_SEE_OTHER);
        }

        $activeEmergencia = null;
        if ($cama->getEstado() === CamaEstados::OCUPIED) {
            $activeEmergencia = $entityManager->getRepository(Emergencia::class)->findOneBy(
                [
                    'camaActual' => $cama,
                    'status' => $activeStatus,
                    'estado' => EmergenciasEstados::IN_TREATMENT,
                ],
                ['id' => 'DESC']
            );
        }

        return $this->render('cama/show.html.twig', [
            'entity' => $cama,
            'cama' => $cama,
            'activeEmergencia' => $activeEmergencia,
        ]);
    }

    #[Route('/{id}/edit', name: 'app_cama_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, Cama $cama, EntityManagerInterface $entityManager, StatusRecordRepository $statusRecordRepository): Response
    {
        if ($cama->getStatus() != $statusRecordRepository->getActive()) {
            $this->addFlash('error', 'Información no encontrada.');
            return $this->redirectToRoute('app_cama_index', [], Response::HTTP_SEE_OTHER);
        }

        $form = $this->createForm(CamaType::class, $cama);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->flush();

            $this->addFlash('success', 'Registro actualizado.');
            return $this->redirectToRoute('app_cama_index', $this->getZonaRedirectParams($cama->getZona()), Response::HTTP_SEE_OTHER);
        }

        return $this->render('cama/edit.html.twig', [
            'entity' => $cama,
            'form' => $form,
            'selectedZonaId' => $cama->getZona()?->getId(),
        ]);
    }

    #[Route('/{id}/maintenance', name: 'app_cama_maintenance', methods: ['POST'])]
    public function maintenance(Request $request, Cama $cama, EntityManagerInterface $entityManager, StatusRecordRepository $statusRecordRepository): Response
    {
        $redirectParams = $this->getZonaRedirectParams($cama->getZona());
        if (!$this->isCsrfTokenValid('maintenance' . $cama->getId(), $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'Token de seguridad inválido.');
            return $this->redirectToRoute('app_cama_index', $redirectParams, Response::HTTP_SEE_OTHER);
        }

        if ($cama->getStatus() != $statusRecordRepository->getActive()) {
            $this->addFlash('error', 'Información no encontrada.');
            return $this->redirectToRoute('app_cama_index', $redirectParams, Response::HTTP_SEE_OTHER);
        }

        if ($cama->getEstado() == CamaEstados::OCUPIED) {
            $this->addFlash('error', 'No se puede mandar la cama a mantenimiento porque está ocupada.');
            return $this->redirectToRoute('app_cama_index', $redirectParams, Response::HTTP_SEE_OTHER);
        }

        $cama->setEstado(CamaEstados::MAINTENANCE);
        $entityManager->persist($cama);
        $entityManager->flush();

        $this->addFlash('success', 'La cama ha sido mandada a mantenimiento.');
        return $this->redirectToRoute('app_cama_index', $redirectParams, Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}/cleaning', name: 'app_cama_cleaning', methods: ['POST'])]
    public function cleaning(Request $request, Cama $cama, EntityManagerInterface $entityManager, StatusRecordRepository $statusRecordRepository): Response
    {
        $redirectParams = $this->getZonaRedirectParams($cama->getZona());
        if (!$this->isCsrfTokenValid('cleaning' . $cama->getId(), $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'Token de seguridad inválido.');
            return $this->redirectToRoute('app_cama_index', $redirectParams, Response::HTTP_SEE_OTHER);
        }

        if ($cama->getStatus() != $statusRecordRepository->getActive()) {
            $this->addFlash('error', 'Información no encontrada.');
            return $this->redirectToRoute('app_cama_index', $redirectParams, Response::HTTP_SEE_OTHER);
        }

        if ($cama->getEstado() == CamaEstados::OCUPIED) {
            $this->addFlash('error', 'No se puede mandar la cama a limpiar porque está ocupada.');
            return $this->redirectToRoute('app_cama_index', $redirectParams, Response::HTTP_SEE_OTHER);
        }

        $cama->setEstado(CamaEstados::CLEANING);
        $entityManager->persist($cama);
        $entityManager->flush();

        $this->addFlash('success', 'La cama ha sido mandada a limpiar.');
        return $this->redirectToRoute('app_cama_index', $redirectParams, Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}/finish-cleaning', name: 'app_cama_finish_cleaning', methods: ['POST'])]
    public function finishClening(Request $request, Cama $cama, EntityManagerInterface $entityManager, StatusRecordRepository $statusRecordRepository): Response
    {
        $redirectParams = $this->getZonaRedirectParams($cama->getZona());
        if (!$this->isCsrfTokenValid('finish_cleaning' . $cama->getId(), $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'Token de seguridad inválido.');
            return $this->redirectToRoute('app_cama_index', $redirectParams, Response::HTTP_SEE_OTHER);
        }

        if ($cama->getStatus() != $statusRecordRepository->getActive()) {
            $this->addFlash('error', 'Información no encontrada.');
            return $this->redirectToRoute('app_cama_index', $redirectParams, Response::HTTP_SEE_OTHER);
        }

        if ($cama->getEstado() != CamaEstados::CLEANING) {
            $this->addFlash('error', 'La cama no se encuentra en proceso de limpieza.');
            return $this->redirectToRoute('app_cama_index', $redirectParams, Response::HTTP_SEE_OTHER);
        }

        $cama->setEstado(CamaEstados::AVAILABLE);
        $entityManager->persist($cama);
        $entityManager->flush();

        $this->addFlash('success', 'La cama ya está limpia y puede ser usada en emergencias.');
        return $this->redirectToRoute('app_cama_index', $redirectParams, Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}/reactivate', name: 'app_cama_reactivate', methods: ['POST'])]
    public function reactivate(Request $request, Cama $cama, EntityManagerInterface $entityManager, StatusRecordRepository $statusRecordRepository): Response
    {
        $redirectParams = $this->getZonaRedirectParams($cama->getZona());
        if (!$this->isCsrfTokenValid('reactivate' . $cama->getId(), $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'Token de seguridad inválido.');
            return $this->redirectToRoute('app_cama_index', $redirectParams, Response::HTTP_SEE_OTHER);
        }

        if ($cama->getStatus() != $statusRecordRepository->getActive()) {
            $this->addFlash('error', 'Información no encontrada.');
            return $this->redirectToRoute('app_cama_index', $redirectParams, Response::HTTP_SEE_OTHER);
        }

        $cama->setEstado(CamaEstados::AVAILABLE);
        $entityManager->persist($cama);
        $entityManager->flush();

        $this->addFlash('success', 'La cama ha sido reactivada exitosamente.');
        return $this->redirectToRoute('app_cama_index', $redirectParams, Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}', name: 'app_cama_delete', methods: ['POST'])]
    public function delete(Request $request, Cama $cama, EntityManagerInterface $entityManager, StatusRecordRepository $statusRecordRepository): Response
    {
        $redirectParams = $this->getZonaRedirectParams($cama->getZona());
        if (!$this->isCsrfTokenValid('delete' . $cama->getId(), $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'Token de seguridad inválido.');
            return $this->redirectToRoute('app_cama_index', $redirectParams, Response::HTTP_SEE_OTHER);
        }

        if ($cama->getStatus() != $statusRecordRepository->getActive()) {
            $this->addFlash('error', 'Información no encontrada.');
            return $this->redirectToRoute('app_cama_index', $redirectParams, Response::HTTP_SEE_OTHER);
        }

        if ($cama->getEstado() === CamaEstados::OCUPIED) {
            $this->addFlash('error', 'No se puede eliminar la cama porque se encuentra ocupada por un paciente.');
            return $this->redirectToRoute('app_cama_index', $redirectParams, Response::HTTP_SEE_OTHER);
        }

        $cama->setStatus($statusRecordRepository->getRemove());
        $entityManager->persist($cama);
        $entityManager->flush();

        $this->addFlash('success', 'La cama ha sido eliminada.');
        return $this->redirectToRoute('app_cama_index', $redirectParams, Response::HTTP_SEE_OTHER);
    }

    private function getZonaRedirectParams(?ZonaCama $zona): array
    {
        return $zona ? ['zona' => $zona->getId()] : [];
    }
}
