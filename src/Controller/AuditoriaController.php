<?php

namespace App\Controller;

use App\DataTable\Type\AuditoriaTableType;
use App\Enum\AuditTipos;
use App\Repository\AuditRepository;
use App\Repository\UserRepository;
use Dompdf\Dompdf;
use Dompdf\Options;
use Omines\DataTablesBundle\DataTableFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/auditoria')]
final class AuditoriaController extends AbstractController
{
    private const ALLOWED_SCOPES = ['all', 'internal', 'external', 'system'];

    #[Route(name: 'app_auditoria_index', methods: ['GET', 'POST'])]
    public function index(
        Request $request,
        DataTableFactory $dataTableFactory,
        AuditRepository $auditRepository,
        UserRepository $userRepository
    ): Response {
        $rawScope = $request->query->get('scope', 'all');
        $scope = is_string($rawScope) && in_array($rawScope, self::ALLOWED_SCOPES, true) ? $rawScope : 'all';

        [$startDate, $endDate, $isAllRange, $presetDates] = $this->resolveAuditDateRange($request);

        $tiposDisponibles = AuditTipos::casesForScope($scope);
        $allowedStates = array_map(static fn (AuditTipos $case): string => $case->value, $tiposDisponibles);
        $rawState = $request->query->get('state', AuditTipos::ALL->value);
        $state = is_string($rawState) && in_array($rawState, $allowedStates, true)
            ? $rawState
            : AuditTipos::ALL->value;

        $userId = null;
        $selectedUserOption = null;
        $rawUser = $request->query->get('user');
        if ($scope !== 'system' && is_string($rawUser) && $rawUser !== '' && ctype_digit($rawUser)) {
            $candidate = $userRepository->find((int) $rawUser);
            if ($candidate !== null) {
                $isCompatible = match ($scope) {
                    'internal' => $candidate->getInternalProfile() !== null,
                    'external' => $candidate->getExternalProfile() !== null,
                    default => true,
                };
                if ($isCompatible) {
                    $userId = (string) $candidate->getId();
                    $selectedUserOption = [
                        'id' => $candidate->getId(),
                        'text' => $userRepository->formatAuditUserLabel($candidate),
                    ];
                }
            }
        }

        $table = $dataTableFactory->createFromType(AuditoriaTableType::class, [
            'startDate' => $startDate,
            'endDate' => $endDate,
            'state' => $state,
            'userId' => $userId,
            'scope' => $scope,
        ], ['pageLength' => 10])->handleRequest($request);

        if ($table->isCallback()) {
            return $table->getResponse();
        }

        if ($request->query->get('export') === 'pdf') {
            return $this->generatePdfReport($request, $auditRepository, $startDate, $endDate, $state, $userId, $scope);
        }

        return $this->render('auditoria/index.html.twig', [
            'datatable' => $table,
            'currentScope' => $scope,
            'currentState' => $state,
            'currentUser' => $userId ?? '',
            'selectedUserOption' => $selectedUserOption,
            'tipos' => $tiposDisponibles,
            'counts' => $auditRepository->getScopeCountsByPeriod($startDate, $endDate),
            'startDate' => $startDate ? $startDate->format('Y-m-d') : '',
            'endDate' => $endDate ? $endDate->format('Y-m-d') : '',
            'isAllRange' => $isAllRange,
            'presetDates' => $presetDates,
        ]);
    }

    #[Route('/autocomplete-usuarios', name: 'app_auditoria_autocomplete_users', methods: ['GET'])]
    public function autocompleteUsers(Request $request, UserRepository $userRepository): JsonResponse
    {
        $query = trim((string) $request->query->get('q', ''));
        $rawScope = (string) $request->query->get('scope', 'all');
        $scope = in_array($rawScope, ['all', 'internal', 'external'], true) ? $rawScope : 'all';

        if (mb_strlen($query) < 2) {
            return new JsonResponse(['results' => []]);
        }

        $users = $userRepository->searchUsersForAudit($query, $scope, 20);
        $results = [];
        foreach ($users as $user) {
            $results[] = [
                'id' => $user->getId(),
                'text' => $userRepository->formatAuditUserLabel($user),
            ];
        }

        return new JsonResponse(['results' => $results]);
    }

    private function resolveAuditDateRange(Request $request): array
    {
        $hospitalTz = new \DateTimeZone('America/Caracas');
        $today = new \DateTime('now', $hospitalTz);
        $presetDates = [
            'today' => $today->format('Y-m-d'),
            'yesterday' => (clone $today)->modify('-1 day')->format('Y-m-d'),
            'last7Start' => (clone $today)->modify('-6 days')->format('Y-m-d'),
            'last30Start' => (clone $today)->modify('-29 days')->format('Y-m-d'),
        ];

        if ($request->query->get('range') === 'all') {
            return [null, null, true, $presetDates];
        }

        $rawStart = $request->query->get('startDate');
        $rawEnd = $request->query->get('endDate');

        $startDate = null;
        if (is_string($rawStart) && $rawStart !== '') {
            $parsedStart = \DateTime::createFromFormat('!Y-m-d', $rawStart, $hospitalTz);
            if ($parsedStart instanceof \DateTime && $parsedStart->format('Y-m-d') === $rawStart) {
                $startDate = $parsedStart;
            }
        }
        $startDate ??= (clone $today)->setTime(0, 0, 0);

        $endDate = null;
        if (is_string($rawEnd) && $rawEnd !== '') {
            $parsedEnd = \DateTime::createFromFormat('!Y-m-d', $rawEnd, $hospitalTz);
            if ($parsedEnd instanceof \DateTime && $parsedEnd->format('Y-m-d') === $rawEnd) {
                $endDate = $parsedEnd->setTime(23, 59, 59);
            }
        }
        $endDate ??= (clone $today)->setTime(23, 59, 59);

        if ($startDate > $endDate) {
            [$startDate, $endDate] = [
                (clone $endDate)->setTime(0, 0, 0),
                (clone $startDate)->setTime(23, 59, 59),
            ];
        }

        return [$startDate, $endDate, false, $presetDates];
    }

    private function generatePdfReport(
        Request $request,
        AuditRepository $auditRepository,
        ?\DateTimeInterface $startDate,
        ?\DateTimeInterface $endDate,
        string $state,
        ?string $userId,
        string $scope
    ): Response {
        $total = $auditRepository->countForReport($startDate, $endDate, $state, $userId, $scope);

        if ($total > 1000) {
            $this->addFlash('danger', sprintf('Demasiados registros para exportar (%d). El límite es 1000. Por favor, ajuste los filtros.', $total));
            $params = $request->query->all();
            unset($params['export']);
            return $this->redirectToRoute('app_auditoria_index', $params);
        }

        if ($total === 0) {
            $this->addFlash('warning', 'No hay registros para exportar con los filtros actuales.');
            $params = $request->query->all();
            unset($params['export']);
            return $this->redirectToRoute('app_auditoria_index', $params);
        }

        $audits = $auditRepository->findForReport($startDate, $endDate, $state, $userId, $scope);

        $html = $this->renderView('auditoria/pdf_report.html.twig', [
            'audits' => $audits,
            'startDate' => $startDate ? $startDate->format('d/m/Y') : 'Inicio',
            'endDate' => $endDate ? $endDate->format('d/m/Y') : 'Actualidad',
            'state' => $state,
            'generatedBy' => $this->getUser(),
            'generationDate' => new \DateTime('now', new \DateTimeZone('America/Caracas')),
        ]);

        $pdfOptions = new Options();
        $pdfOptions->set('defaultFont', 'Helvetica');
        $pdfOptions->set('isRemoteEnabled', true);

        $dompdf = new Dompdf($pdfOptions);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        return new Response(
            $dompdf->output(),
            Response::HTTP_OK,
            [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="reporte_auditoria.pdf"',
            ]
        );
    }
}
