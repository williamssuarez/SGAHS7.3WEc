<?php

namespace App\Controller;

use App\Entity\Articulo;
use App\Enum\ArticuloCategoria;
use App\Form\ArticuloType;
use App\Repository\ArticuloRepository;
use App\Repository\InventarioLoteRepository;
use App\Repository\StatusRecordRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/articulo')]
final class ArticuloController extends AbstractController
{
    #[Route(name: 'app_articulo_index', methods: ['GET'])]
    public function index(
        Request $request,
        ArticuloRepository $articuloRepository,
        InventarioLoteRepository $inventarioLoteRepository,
        StatusRecordRepository $statusRecordRepository
    ): Response {
        $activeStatus = $statusRecordRepository->getActive();
        $allEntities = $articuloRepository->getActivesforTable();

        $batchAgg = $inventarioLoteRepository->createQueryBuilder('l')
            ->select('IDENTITY(l.articulo) AS artId', 'COALESCE(SUM(l.cantidadActual), 0) AS totalStock', 'COUNT(l.id) AS batchCount')
            ->where('l.status = :sts')
            ->setParameter('sts', $activeStatus)
            ->groupBy('l.articulo')
            ->getQuery()
            ->getArrayResult();

        $stockByArticulo = [];
        $batchCountByArticulo = [];
        foreach ($batchAgg as $row) {
            $artId = (int) $row['artId'];
            $stockByArticulo[$artId] = (int) $row['totalStock'];
            $batchCountByArticulo[$artId] = (int) $row['batchCount'];
        }

        $categoryCounts = ['all' => count($allEntities)];
        foreach (ArticuloCategoria::cases() as $cat) {
            $categoryCounts[$cat->value] = 0;
        }

        $kpis = [
            'total' => count($allEntities),
            'healthy' => 0,
            'lowStock' => 0,
            'outOfStock' => 0,
        ];

        foreach ($allEntities as $articulo) {
            $catVal = $articulo->getCategoria()?->value;
            if ($catVal !== null && isset($categoryCounts[$catVal])) {
                $categoryCounts[$catVal]++;
            }

            $stock = $stockByArticulo[$articulo->getId()] ?? 0;
            $minStock = (int) ($articulo->getStockMinimo() ?? 0);
            if ($stock <= 0) {
                $kpis['outOfStock']++;
            } elseif ($stock <= $minStock) {
                $kpis['lowStock']++;
            } else {
                $kpis['healthy']++;
            }
        }

        $selectedCategoria = ArticuloCategoria::tryFrom((string) $request->query->get('categoria', ''));
        $entities = $selectedCategoria === null
            ? $allEntities
            : array_values(array_filter(
                $allEntities,
                static fn (Articulo $articulo): bool => $articulo->getCategoria() === $selectedCategoria
            ));

        return $this->render('articulo/index.html.twig', [
            'entities' => $entities,
            'stockByArticulo' => $stockByArticulo,
            'batchCountByArticulo' => $batchCountByArticulo,
            'kpis' => $kpis,
            'categoryCounts' => $categoryCounts,
            'categorias' => ArticuloCategoria::cases(),
            'activeCategoria' => $selectedCategoria?->value,
        ]);
    }

    #[Route('/new', name: 'app_articulo_new', methods: ['GET', 'POST'])]
    public function new(Request $request, EntityManagerInterface $entityManager): Response
    {
        $articulo = new Articulo();
        $selectedCategoria = ArticuloCategoria::tryFrom((string) $request->query->get('categoria', ''));
        if ($selectedCategoria !== null && !$request->isMethod('POST')) {
            $articulo->setCategoria($selectedCategoria);
        }

        $form = $this->createForm(ArticuloType::class, $articulo);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->persist($articulo);
            $entityManager->flush();

            $this->addFlash('success', 'Artículo creado correctamente.');
            return $this->redirectToRoute('app_articulo_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('articulo/new.html.twig', [
            'articulo' => $articulo,
            'form' => $form,
        ]);
    }

    #[Route('/{id}', name: 'app_articulo_show', methods: ['GET'])]
    public function show(
        Articulo $articulo,
        InventarioLoteRepository $inventarioLoteRepository,
        StatusRecordRepository $statusRecordRepository
    ): Response {
        $activeStatus = $statusRecordRepository->getActive();
        if ($articulo->getStatus() !== $activeStatus) {
            $this->addFlash('error', 'No se pudo encontrar el artículo solicitado.');
            return $this->redirectToRoute('app_articulo_index', [], Response::HTTP_SEE_OTHER);
        }

        $lotes = $inventarioLoteRepository->createQueryBuilder('l')
            ->where('l.articulo = :articulo')
            ->andWhere('l.status = :sts')
            ->setParameter('articulo', $articulo)
            ->setParameter('sts', $activeStatus)
            ->orderBy('l.fechaCaducidad', 'ASC')
            ->getQuery()
            ->getResult();

        $today = new \DateTimeImmutable('today');
        $limit90 = $today->modify('+90 days');
        $totalStock = 0;
        $expiredCount = 0;
        $expiringCount = 0;

        foreach ($lotes as $lote) {
            $totalStock += (int) $lote->getCantidadActual();
            $cad = $lote->getFechaCaducidad();
            if ($cad < $today) {
                $expiredCount++;
            } elseif ($cad <= $limit90) {
                $expiringCount++;
            }
        }

        return $this->render('articulo/show.html.twig', [
            'articulo' => $articulo,
            'lotes' => $lotes,
            'totalStock' => $totalStock,
            'expiredCount' => $expiredCount,
            'expiringCount' => $expiringCount,
            'canDelete' => count($lotes) === 0,
        ]);
    }

    #[Route('/{id}/edit', name: 'app_articulo_edit', methods: ['GET', 'POST'])]
    public function edit(
        Request $request,
        Articulo $articulo,
        EntityManagerInterface $entityManager,
        StatusRecordRepository $statusRecordRepository
    ): Response {
        if ($articulo->getStatus() !== $statusRecordRepository->getActive()) {
            $this->addFlash('error', 'No se pudo encontrar el artículo solicitado.');
            return $this->redirectToRoute('app_articulo_index', [], Response::HTTP_SEE_OTHER);
        }

        $form = $this->createForm(ArticuloType::class, $articulo);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->flush();

            $this->addFlash('success', 'Artículo actualizado correctamente.');
            return $this->redirectToRoute('app_articulo_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('articulo/edit.html.twig', [
            'articulo' => $articulo,
            'form' => $form,
        ]);
    }

    #[Route('/{id}', name: 'app_articulo_delete', methods: ['POST'])]
    public function delete(
        Request $request,
        Articulo $articulo,
        EntityManagerInterface $entityManager,
        InventarioLoteRepository $inventarioLoteRepository,
        StatusRecordRepository $statusRecordRepository
    ): Response {
        if (!$this->isCsrfTokenValid('delete' . $articulo->getId(), $request->getPayload()->getString('_token'))) {
            if ($request->isXmlHttpRequest()) {
                return new Response('Token inválido.', Response::HTTP_UNAUTHORIZED);
            }
            $this->addFlash('error', 'Token de seguridad inválido.');
            return $this->redirectToRoute('app_articulo_index', [], Response::HTTP_SEE_OTHER);
        }

        $activeStatus = $statusRecordRepository->getActive();
        if ($inventarioLoteRepository->count(['articulo' => $articulo, 'status' => $activeStatus]) > 0) {
            $msg = 'No se puede eliminar este artículo porque tiene lotes activos en inventario.';
            if ($request->isXmlHttpRequest()) {
                return new Response($msg, Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $this->addFlash('error', $msg);
            return $this->redirectToRoute('app_articulo_index', [], Response::HTTP_SEE_OTHER);
        }

        $articulo->setStatus($statusRecordRepository->getRemove());
        $entityManager->persist($articulo);
        $entityManager->flush();

        if ($request->isXmlHttpRequest()) {
            return new Response('Artículo eliminado correctamente.', Response::HTTP_OK);
        }

        $this->addFlash('success', 'Artículo eliminado correctamente.');
        return $this->redirectToRoute('app_articulo_index', [], Response::HTTP_SEE_OTHER);
    }
}
