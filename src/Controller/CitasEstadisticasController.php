<?php

namespace App\Controller;

use App\DataTable\Type\CitasTableType;
use App\Enum\CitasEstados;
use App\Repository\CitasRepository;
use App\Repository\CitasSolicitudesRepository;
use Omines\DataTablesBundle\DataTableFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/citas/estadisticas')]
#[IsGranted('ROLE_ADMIN')]
final class CitasEstadisticasController extends AbstractController
{
    #[Route('/listado', name: 'app_citas_estadisticas_list', methods: ['GET', 'POST'])]
    public function listado(
        Request $request,
        CitasRepository $citasRepository,
        DataTableFactory $dataTableFactory
    ): Response {
        [$startDate, $endDate, $presetDates] = $this->resolveDateRange($request);

        $allowedStates = array_merge(CitasEstados::values(), ['all']);
        $rawState = $request->query->get('state', 'all');
        $state = is_string($rawState) && in_array($rawState, $allowedStates, true) ? $rawState : 'all';

        $table = $dataTableFactory->createFromType(CitasTableType::class, [
            'startDate' => $startDate,
            'endDate' => $endDate,
            'state' => $state,
            'mode' => 'stats',
        ], ['pageLength' => 10])->handleRequest($request);

        if ($table->isCallback()) {
            return $table->getResponse();
        }

        if ($request->isMethod('POST')) {
            throw new MethodNotAllowedHttpException(['GET'], 'Método POST no permitido fuera de callbacks DataTables.');
        }

        $statesConfig = [
            'expected' => ['label' => 'Pendientes', 'color' => '#ff9f0a', 'soft' => 'rgba(255, 159, 10, 0.22)'],
            'checked_in' => ['label' => 'En Espera', 'color' => '#0071e3', 'soft' => 'rgba(0, 113, 227, 0.22)'],
            'completed' => ['label' => 'Finalizadas', 'color' => '#34c759', 'soft' => 'rgba(52, 199, 89, 0.22)'],
            'canceled' => ['label' => 'Canceladas', 'color' => '#ff3b30', 'soft' => 'rgba(255, 59, 48, 0.22)'],
        ];

        $dbData = $citasRepository->countAppointmentsByDayAndState($startDate, $endDate);
        $dataMap = [];
        foreach ($dbData as $row) {
            if (!$row['fecha'] instanceof \DateTimeInterface) {
                continue;
            }
            $dateKey = $row['fecha']->format('Y-m-d');
            $stateKey = $row['estadoCita'] instanceof \BackedEnum ? $row['estadoCita']->value : (string) $row['estadoCita'];
            $dataMap[$dateKey][$stateKey] = (int) $row['total'];
        }

        $labels = [];
        $datasets = [];
        foreach ($statesConfig as $key => $config) {
            $color = ($state === 'all' || $state === $key) ? $config['color'] : $config['soft'];
            $datasets[$key] = [
                'label' => $config['label'],
                'borderColor' => $color,
                'backgroundColor' => $color,
                'data' => [],
            ];
        }

        $periodStart = (clone $startDate)->setTime(0, 0, 0);
        $periodEnd = (clone $endDate)->setTime(0, 0, 0)->modify('+1 day');
        $period = new \DatePeriod($periodStart, new \DateInterval('P1D'), $periodEnd);

        foreach ($period as $date) {
            $dateKey = $date->format('Y-m-d');
            $labels[] = $date->format('d/m');

            foreach ($statesConfig as $stateKey => $config) {
                $datasets[$stateKey]['data'][] = $dataMap[$dateKey][$stateKey] ?? 0;
            }
        }

        $chartData = [
            'labels' => $labels,
            'datasets' => array_values($datasets),
        ];

        $cardData = $citasRepository->getSummaryCountsByState($startDate, $endDate);

        return $this->render('citas_estadisticas/index.html.twig', [
            'datatable' => $table,
            'currentState' => $state,
            'startDate' => $startDate->format('Y-m-d'),
            'endDate' => $endDate->format('Y-m-d'),
            'presetDates' => $presetDates,
            'chartData' => $chartData,
            'cardData' => $cardData,
        ]);
    }

    #[Route('/especialidades', name: 'app_citas_estadisticas_especialidades', methods: ['GET'])]
    public function especialidadesStats(
        Request $request,
        CitasRepository $citasRepository,
        CitasSolicitudesRepository $solicitudesRepository
    ): Response {
        [$startDate, $endDate, $presetDates] = $this->resolveDateRange($request);

        $requestsData = $solicitudesRepository->countRequestsBySpecialty($startDate, $endDate);
        $assignedData = $citasRepository->countAssignedBySpecialty($startDate, $endDate);

        $dataMap = [];
        foreach ($requestsData as $row) {
            $name = (string) $row['specialtyName'];
            $dataMap[$name] ??= ['requests' => 0, 'assigned' => 0];
            $dataMap[$name]['requests'] = (int) $row['totalRequests'];
        }

        foreach ($assignedData as $row) {
            $name = (string) $row['specialtyName'];
            $dataMap[$name] ??= ['requests' => 0, 'assigned' => 0];
            $dataMap[$name]['assigned'] = (int) $row['totalAssigned'];
        }

        uasort($dataMap, static fn (array $a, array $b): int => [$b['requests'], $b['assigned']] <=> [$a['requests'], $a['assigned']]);

        $totalRequests = 0;
        $totalAssigned = 0;
        $topSpecialty = null;
        $topRequests = 0;
        $topGapSpecialty = null;
        $topGapCount = 0;
        $specialtyRows = [];

        foreach ($dataMap as $name => $counts) {
            $req = $counts['requests'];
            $assig = $counts['assigned'];
            $gap = max(0, $req - $assig);
            $coverage = $req > 0 ? round(min(100.0, ($assig / $req) * 100), 1) : ($assig > 0 ? 100.0 : 0.0);

            $totalRequests += $req;
            $totalAssigned += $assig;

            if ($topSpecialty === null || $req > $topRequests) {
                $topSpecialty = $name;
                $topRequests = $req;
            }
            if ($gap > $topGapCount) {
                $topGapCount = $gap;
                $topGapSpecialty = $name;
            }

            $specialtyRows[] = [
                'name' => $name,
                'requests' => $req,
                'assigned' => $assig,
                'gap' => $gap,
                'coverage' => $coverage,
            ];
        }

        $globalCoverage = $totalRequests > 0
            ? round(min(100.0, ($totalAssigned / $totalRequests) * 100), 1)
            : ($totalAssigned > 0 ? 100.0 : 0.0);

        $chartData = [
            'labels' => array_keys($dataMap),
            'datasets' => [
                [
                    'label' => 'Solicitudes (Demanda)',
                    'backgroundColor' => '#0071e3',
                    'borderColor' => '#0071e3',
                    'data' => array_column($dataMap, 'requests'),
                ],
                [
                    'label' => 'Citas Asignadas (Capacidad)',
                    'backgroundColor' => '#34c759',
                    'borderColor' => '#34c759',
                    'data' => array_column($dataMap, 'assigned'),
                ],
            ],
        ];

        return $this->render('citas_estadisticas/especialidades.html.twig', [
            'startDate' => $startDate->format('Y-m-d'),
            'endDate' => $endDate->format('Y-m-d'),
            'presetDates' => $presetDates,
            'chartData' => $chartData,
            'specialtyRows' => $specialtyRows,
            'summaryStats' => [
                'totalRequests' => $totalRequests,
                'totalAssigned' => $totalAssigned,
                'globalCoverage' => $globalCoverage,
                'topSpecialty' => $topSpecialty,
                'topRequests' => $topRequests,
                'topGapSpecialty' => $topGapSpecialty,
                'topGapCount' => $topGapCount,
            ],
        ]);
    }

    /**
     * Resuelve el rango de fechas (Últimos 7 días por defecto) con validación estricta Y-m-d.
     *
     * @return array{0: \DateTime, 1: \DateTime, 2: array<string, string>}
     */
    private function resolveDateRange(Request $request): array
    {
        $today = new \DateTime('today');
        $defaultStart = (clone $today)->modify('-6 days');

        $startDate = $this->parseStrictYmd($request->query->get('startDate'), $defaultStart, false);
        $endDate = $this->parseStrictYmd($request->query->get('endDate'), $today, true);

        if ($startDate > $endDate) {
            [$startDate, $endDate] = [
                (clone $endDate)->setTime(0, 0, 0),
                (clone $startDate)->setTime(23, 59, 59),
            ];
        }

        return [
            $startDate,
            $endDate,
            [
                'today' => $today->format('Y-m-d'),
                'last7Start' => $defaultStart->format('Y-m-d'),
                'last30Start' => (clone $today)->modify('-29 days')->format('Y-m-d'),
                'monthStart' => $today->format('Y-m-01'),
            ],
        ];
    }

    private function parseStrictYmd(mixed $raw, \DateTime $fallback, bool $endOfDay): \DateTime
    {
        if (!is_string($raw) || trim($raw) === '') {
            $dt = clone $fallback;
        } else {
            $trimmed = trim($raw);
            $parsed = \DateTime::createFromFormat('!Y-m-d', $trimmed);
            $errors = \DateTime::getLastErrors();
            $hasErrors = is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0);
            $dt = ($parsed && !$hasErrors && $parsed->format('Y-m-d') === $trimmed) ? $parsed : clone $fallback;
        }

        return $endOfDay ? $dt->setTime(23, 59, 59) : $dt->setTime(0, 0, 0);
    }
}
