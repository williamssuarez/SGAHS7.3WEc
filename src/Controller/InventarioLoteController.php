<?php

namespace App\Controller;

use App\Entity\InventarioLote;
use App\Entity\MainConfiguration;
use App\Entity\MovimientoInventario;
use App\Enum\AuditTipos;
use App\Enum\TipoMovimientoInventario;
use App\Form\InventarioLoteEditType;
use App\Form\InventarioLoteType;
use App\Form\InventarioMovimientoAjusteType;
use App\Repository\ArticuloRepository;
use App\Repository\InventarioLoteRepository;
use App\Repository\StatusRecordRepository;
use App\Service\AuditService;
use Doctrine\ORM\EntityManagerInterface;
use Dompdf\Dompdf;
use Dompdf\Options;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/inventario/lote')]
final class InventarioLoteController extends AbstractController
{
    #[Route(name: 'app_inventario_lote_index', methods: ['GET'])]
    public function index(Request $request, InventarioLoteRepository $inventarioLoteRepository): Response
    {
        $allLotes = $inventarioLoteRepository->getActivesWithArticulo();
        $today = new \DateTimeImmutable('today');
        $limit90 = $today->modify('+90 days');

        $kpis = [
            'total' => count($allLotes),
            'lowStock' => 0,
            'expiringSoon' => 0,
            'expired' => 0,
        ];
        $filterCounts = [
            'todos' => count($allLotes),
            'stock_bajo' => 0,
            'por_vencer' => 0,
            'caducados' => 0,
        ];
        $loteMeta = [];

        foreach ($allLotes as $lote) {
            $cad = $lote->getFechaCaducidad();
            $isExpired = $cad < $today;
            $isExpiringSoon = !$isExpired && $cad <= $limit90;
            $stockMin = (int) ($lote->getArticulo()?->getStockMinimo() ?? 0);
            $isOutOfStock = $lote->getCantidadActual() <= 0;
            $isLowStock = $lote->getCantidadActual() <= $stockMin;

            $compra = (float) $lote->getPrecioCompra();
            $venta = (float) $lote->getPrecioVenta();
            $marginPct = $compra > 0 ? (($venta - $compra) / $compra) * 100 : null;

            if ($isExpired) {
                $kpis['expired']++;
                $filterCounts['caducados']++;
            } elseif ($isExpiringSoon) {
                $kpis['expiringSoon']++;
                $filterCounts['por_vencer']++;
            }

            if ($isLowStock) {
                $kpis['lowStock']++;
                $filterCounts['stock_bajo']++;
            }

            $loteMeta[$lote->getId()] = [
                'isExpired' => $isExpired,
                'isExpiringSoon' => $isExpiringSoon,
                'isOutOfStock' => $isOutOfStock,
                'isLowStock' => $isLowStock,
                'marginPct' => $marginPct,
            ];
        }

        $activeFiltro = $request->query->getString('filtro', 'todos');
        if (!array_key_exists($activeFiltro, $filterCounts)) {
            $activeFiltro = 'todos';
        }

        $lotes = $activeFiltro === 'todos'
            ? $allLotes
            : array_values(array_filter($allLotes, static function (InventarioLote $lote) use ($activeFiltro, $loteMeta): bool {
                $meta = $loteMeta[$lote->getId()];
                return match ($activeFiltro) {
                    'stock_bajo' => $meta['isLowStock'],
                    'por_vencer' => $meta['isExpiringSoon'],
                    'caducados' => $meta['isExpired'],
                    default => true,
                };
            }));

        return $this->render('inventario_lote/index.html.twig', [
            'inventario_lotes' => $lotes,
            'loteMeta' => $loteMeta,
            'kpis' => $kpis,
            'filterCounts' => $filterCounts,
            'activeFiltro' => $activeFiltro,
        ]);
    }

    #[Route('/new', name: 'app_inventario_lote_new', methods: ['GET', 'POST'])]
    public function new(
        Request $request,
        EntityManagerInterface $em,
        ArticuloRepository $articuloRepository,
        StatusRecordRepository $statusRecordRepository
    ): Response {
        $lote = new InventarioLote();
        $articuloId = $request->query->getInt('articulo');
        if ($articuloId > 0 && !$request->isMethod('POST')) {
            $articulo = $articuloRepository->find($articuloId);
            if ($articulo && $articulo->getStatus() === $statusRecordRepository->getActive()) {
                $lote->setArticulo($articulo);
            }
        }

        $form = $this->createForm(InventarioLoteType::class, $lote);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $movimiento = new MovimientoInventario();
            $movimiento->setInventarioLote($lote);
            $movimiento->setTipoMovimiento(TipoMovimientoInventario::ENTRADA);
            $movimiento->setCantidad($lote->getCantidadActual());
            $movimiento->setReferenciaOrigen('Ingreso Inicial de Lote');

            $em->persist($lote);
            $em->persist($movimiento);
            $em->flush();

            $this->addFlash('success', 'Lote ingresado y movimiento registrado en el historial correctamente.');
            return $this->redirectToRoute('app_inventario_lote_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('inventario_lote/new.html.twig', [
            'lote' => $lote,
            'form' => $form->createView(),
        ]);
    }

    #[Route('/{id}', name: 'app_inventario_lote_show', methods: ['GET'])]
    public function show(InventarioLote $inventarioLote, StatusRecordRepository $statusRecordRepository): Response
    {
        if ($inventarioLote->getStatus() !== $statusRecordRepository->getActive()) {
            $this->addFlash('error', 'No se pudo encontrar el lote solicitado.');
            return $this->redirectToRoute('app_inventario_lote_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('inventario_lote/show.html.twig', array_merge(
            ['lote' => $inventarioLote],
            $this->buildLoteMetrics($inventarioLote)
        ));
    }

    #[Route('/{id}/pdf', name: 'app_inventario_lote_pdf', methods: ['GET'])]
    public function pdf(
        InventarioLote $inventarioLote,
        StatusRecordRepository $statusRecordRepository,
        EntityManagerInterface $entityManager
    ): Response {
        if ($inventarioLote->getStatus() !== $statusRecordRepository->getActive()) {
            $this->addFlash('error', 'No se pudo encontrar el lote solicitado.');
            return $this->redirectToRoute('app_inventario_lote_index', [], Response::HTTP_SEE_OTHER);
        }

        $pdfOptions = new Options();
        $pdfOptions->set('defaultFont', 'Helvetica');
        $pdfOptions->set('isRemoteEnabled', true);

        $dompdf = new Dompdf($pdfOptions);
        $html = $this->renderView('inventario_lote/pdf/historial_lote_pdf.html.twig', array_merge(
            [
                'lote' => $inventarioLote,
                'mainConfig' => $entityManager->getRepository(MainConfiguration::class)->find(1),
            ],
            $this->buildLoteMetrics($inventarioLote)
        ));

        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return new Response(
            $dompdf->output(),
            Response::HTTP_OK,
            [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="historial_lote_' . $inventarioLote->getId() . '.pdf"',
            ]
        );
    }

    private function buildLoteMetrics(InventarioLote $inventarioLote): array
    {
        $today = new \DateTimeImmutable('today', new \DateTimeZone('America/Caracas'));
        $cad = $inventarioLote->getFechaCaducidad();
        $isExpired = $cad !== null && $cad < $today;
        $daysToExpiry = $cad !== null ? (int) $today->diff($cad)->days : 0;

        $compra = (float) $inventarioLote->getPrecioCompra();
        $venta = (float) $inventarioLote->getPrecioVenta();
        $marginAmount = $venta - $compra;
        $marginPct = $compra > 0 ? ($marginAmount / $compra) * 100 : null;

        return [
            'isExpired' => $isExpired,
            'daysToExpiry' => $daysToExpiry,
            'marginAmount' => $marginAmount,
            'marginPct' => $marginPct,
        ];
    }

    #[Route('/{id}/edit', name: 'app_inventario_lote_edit', methods: ['GET', 'POST'])]
    public function edit(
        Request $request,
        InventarioLote $inventarioLote,
        EntityManagerInterface $entityManager,
        AuditService $auditService,
        StatusRecordRepository $statusRecordRepository
    ): Response {
        if ($inventarioLote->getStatus() !== $statusRecordRepository->getActive()) {
            $this->addFlash('error', 'No se pudo encontrar el lote solicitado.');
            return $this->redirectToRoute('app_inventario_lote_index', [], Response::HTTP_SEE_OTHER);
        }

        $form = $this->createForm(InventarioLoteEditType::class, $inventarioLote);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $movimiento = new MovimientoInventario();
            $movimiento->setInventarioLote($inventarioLote);
            $movimiento->setTipoMovimiento(TipoMovimientoInventario::EDICION);
            $movimiento->setCantidad($inventarioLote->getCantidadActual());
            $movimiento->setReferenciaOrigen('Edición de datos del Lote');

            $entityManager->persist($movimiento);

            $auditService->persistEditionAudit(
                $inventarioLote,
                AuditTipos::INVENTORY_BATCH_EDITION,
                null,
                null,
                null,
                null,
                null,
                $inventarioLote,
            );

            $entityManager->flush();

            $this->addFlash('success', 'Lote actualizado correctamente.');
            return $this->redirectToRoute('app_inventario_lote_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('inventario_lote/edit.html.twig', [
            'inventario_lote' => $inventarioLote,
            'lote' => $inventarioLote,
            'form' => $form->createView(),
        ]);
    }

    #[Route('/{id}/ajustar', name: 'app_inventario_lote_ajuste', methods: ['GET', 'POST'])]
    public function ajustar(
        Request $request,
        InventarioLote $lote,
        EntityManagerInterface $em,
        StatusRecordRepository $statusRecordRepository
    ): Response {
        if ($lote->getStatus() !== $statusRecordRepository->getActive()) {
            $this->addFlash('error', 'No se pudo encontrar el lote solicitado.');
            return $this->redirectToRoute('app_inventario_lote_index', [], Response::HTTP_SEE_OTHER);
        }

        $ajuste = new MovimientoInventario();
        $form = $this->createForm(InventarioMovimientoAjusteType::class, $ajuste);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $cantidadAjuste = $ajuste->getCantidad();
            $nuevoStock = $lote->getCantidadActual() + $cantidadAjuste;

            if ($nuevoStock < 0) {
                $this->addFlash('error', 'El ajuste resulta en un stock negativo. Operación cancelada.');
                return $this->redirectToRoute('app_inventario_lote_ajuste', ['id' => $lote->getId()], Response::HTTP_SEE_OTHER);
            }

            $lote->setCantidadActual($nuevoStock);

            $ajuste->setInventarioLote($lote);
            $ajuste->setTipoMovimiento(TipoMovimientoInventario::AJUSTE);

            $em->persist($ajuste);
            $em->flush();

            $this->addFlash('success', 'El inventario ha sido ajustado y auditado correctamente.');
            return $this->redirectToRoute('app_inventario_lote_show', ['id' => $lote->getId()], Response::HTTP_SEE_OTHER);
        }

        return $this->render('inventario_lote/ajustar.html.twig', [
            'lote' => $lote,
            'form' => $form->createView(),
        ]);
    }
}
