<?php

namespace App\Controller;

use App\Entity\AltaMedica;
use App\Entity\Discapacidades;
use App\Entity\Emergencia;
use App\Entity\EvolucionEmergencia;
use App\Entity\Hospitalizaciones;
use App\Entity\MainConfiguration;
use App\Entity\StatusRecord;
use App\Entity\Triage;
use App\Enum\AuditTipos;
use App\Enum\CamaEstados;
use App\Enum\EmergenciasCondicionAlta;
use App\Enum\EmergenciasEstados;
use App\Enum\HospitalizacionEstados;
use App\Form\AltaMedicaType;
use App\Form\AsignarCamaType;
use App\Form\AsociarPacienteType;
use App\Form\DiscapacidadesType;
use App\Form\EditTemporaryNameType;
use App\Form\EmergenciaIngresoType;
use App\Form\EmergenciaTriageType;
use App\Form\EvolucionEmergenciaType;
use App\Repository\EmergenciaRepository;
use App\Service\AuditService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Dompdf\Dompdf;
use Dompdf\Options;

#[Route('/emergencia')]
final class EmergenciaController extends AbstractController
{
    #[Route(name: 'app_emergencia_index', methods: ['GET'])]
    public function index(EntityManagerInterface $em): Response
    {
        // 1. Pass the actual Enum cases to findBy, let Doctrine handle the string conversion
        $activas = $em->getRepository(Emergencia::class)->findBy([
            'estado' => [
                EmergenciasEstados::WAITING_TRIAGE,
                EmergenciasEstados::WAITING_BED,
                EmergenciasEstados::IN_TREATMENT
            ],
            'status' => $em->getRepository(StatusRecord::class)->getActive()
            ], ['fechaIngreso' => 'DESC']
        );

        // 2. These keys are EXACTLY what Twig expects: emergencias['WAITING_TRIAGE']
        $emergencias = [
            'WAITING_TRIAGE' => [],
            'WAITING_BED' => [],
            'IN_TREATMENT' => []
        ];

        foreach ($activas as $emergencia) {
            // ->name extracts the uppercase constant name (e.g., 'WAITING_TRIAGE')
            // regardless of whether the database value is lowercase.
            $estadoName = $emergencia->getEstado()->name;

            if (isset($emergencias[$estadoName])) {
                $emergencias[$estadoName][] = $emergencia;
            }
        }

        return $this->render('emergencia/index.html.twig', [
            'emergencias' => $emergencias,
        ]);
    }

    #[Route('/listado', name: 'app_emergencia_listado', methods: ['GET', 'POST'])]
    public function listado(Request $request, \Omines\DataTablesBundle\DataTableFactory $dataTableFactory, EmergenciaRepository $emergenciaRepository): Response
    {
        $allowedStates = [
            'all',
            EmergenciasCondicionAlta::SENT_HOME->value,
            EmergenciasCondicionAlta::ADMITTED_ROOM->value,
            EmergenciasCondicionAlta::TRANSFER->value,
            EmergenciasCondicionAlta::LEFT->value,
            EmergenciasCondicionAlta::DECEASED->value,
            EmergenciasEstados::DERIVED_CONSULTATION->value,
        ];

        $rawState = $request->query->get('state', 'all');
        $state = is_string($rawState) && in_array($rawState, $allowedStates, true) ? $rawState : 'all';

        [$startDate, $endDate, $isAllRange, $presetDates] = $this->resolveHistoryDateRange($request);

        $table = $dataTableFactory->createFromType(\App\DataTable\Type\EmergenciaTableType::class, [
            'startDate' => $startDate,
            'endDate' => $endDate,
            'state' => $state,
        ], ['pageLength' => 10])->handleRequest($request);

        if ($table->isCallback()) {
            return $table->getResponse();
        }

        return $this->render('emergencia/listado.html.twig', [
            'datatable' => $table,
            'currentState' => $state,
            'startDate' => $startDate ? $startDate->format('Y-m-d') : '',
            'endDate' => $endDate ? $endDate->format('Y-m-d') : '',
            'isAllRange' => $isAllRange,
            'presetDates' => $presetDates,
            'counts' => $emergenciaRepository->getHistoryCountsByPeriod($startDate, $endDate),
        ]);
    }

    private function resolveHistoryDateRange(Request $request): array
    {
        $today = new \DateTime('now');
        $presetDates = [
            'today' => $today->format('Y-m-d'),
            'last7Start' => (clone $today)->modify('-6 days')->format('Y-m-d'),
            'last30Start' => (clone $today)->modify('-29 days')->format('Y-m-d'),
            'monthStart' => (clone $today)->modify('first day of this month')->format('Y-m-d'),
        ];

        if ($request->query->get('range') === 'all') {
            return [null, null, true, $presetDates];
        }

        $rawStart = $request->query->get('startDate');
        $rawEnd = $request->query->get('endDate');

        $startDate = null;
        if (is_string($rawStart) && $rawStart !== '') {
            $parsedStart = \DateTime::createFromFormat('Y-m-d', $rawStart);
            if ($parsedStart instanceof \DateTime) {
                $startDate = $parsedStart->setTime(0, 0, 0);
            }
        }
        $startDate ??= (clone $today)->modify('-29 days')->setTime(0, 0, 0);

        $endDate = null;
        if (is_string($rawEnd) && $rawEnd !== '') {
            $parsedEnd = \DateTime::createFromFormat('Y-m-d', $rawEnd);
            if ($parsedEnd instanceof \DateTime) {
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

    #[Route('/{id}/expediente', name: 'app_emergencia_show_record', methods: ['GET'])]
    public function showRecord(Emergencia $emergencia, EntityManagerInterface $entityManager): Response
    {
        if (!in_array($emergencia->getEstado(), [EmergenciasEstados::DISCHARGED, EmergenciasEstados::DERIVED_CONSULTATION], true)) {
            $this->addFlash('error', 'Esta emergencia aun esta activa');
            return $this->redirectToRoute('app_emergencia_listado');
        }

        $evo = $entityManager->getRepository(EvolucionEmergencia::class)->findBy([
            'emergencia' => $emergencia,
            'status' => $entityManager->getRepository(StatusRecord::class)->getActive(),
        ], ['id' => 'DESC']);

        return $this->render('emergencia/show_record.html.twig', [
            'entity' => $emergencia,
            'evo' => $evo,
        ]);
    }

    #[Route('/{id}/pdf', name: 'app_emergencia_pdf', methods: ['GET'])]
    public function generatePdf(Emergencia $emergencia, EntityManagerInterface $entityManager): Response
    {
        if (!in_array($emergencia->getEstado(), [EmergenciasEstados::DISCHARGED, EmergenciasEstados::DERIVED_CONSULTATION], true)) {
            $this->addFlash('error', 'Esta emergencia aun esta activa');
            return $this->redirectToRoute('app_emergencia_listado');
        }
        // 1. Configure Dompdf Options
        $pdfOptions = new Options();
        $pdfOptions->set('defaultFont', 'Helvetica');
        $pdfOptions->set('isRemoteEnabled', true); // Allows loading external images like a hospital logo

        // 2. Instantiate Dompdf
        $dompdf = new Dompdf($pdfOptions);

        // 3. Render the HTML using a dedicated PDF Twig template
        $html = $this->renderView('emergencia/pdf/expediente_pdf.html.twig', [
            'entity' => $emergencia,
            'mainConfig' => $entityManager->getRepository(MainConfiguration::class)->find(1),
        ]);

        // 4. Load the HTML into Dompdf
        $dompdf->loadHtml($html);

        // 5. Setup paper size (A4 is standard for medical docs)
        $dompdf->setPaper('A4', 'portrait');

        // 6. Render the PDF
        $dompdf->render();

        // 7. Stream the PDF to the browser
        return new Response(
            $dompdf->output(),
            Response::HTTP_OK,
            [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="Expediente_Emergencia_' . $emergencia->getId() . '.pdf"'
            ]
        );
    }

    #[Route('/new-ingreso', name: 'app_emergencia_new', methods: ['GET', 'POST'])]
    public function newIngreso(Request $request, EntityManagerInterface $entityManager, HubInterface $hub): Response
    {
        $emergencia = new Emergencia();
        $form = $this->createForm(EmergenciaIngresoType::class, $emergencia);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if ($emergencia->getPaciente()) {
                $activeEmergency = $entityManager->getRepository(Emergencia::class)->getEmergencyByPatient4Check($emergencia->getPaciente()->getId());
                if ($activeEmergency) {
                    $form->get('paciente')->addError(new FormError('El paciente ya tiene una emergencia activa.'));
                    return $this->render('emergencia/newIngreso.html.twig', [
                        'entity' => $emergencia,
                        'form' => $form,
                    ]);
                }
            }

            $emergencia->setEstado(EmergenciasEstados::WAITING_TRIAGE);
            $entityManager->persist($emergencia);
            $entityManager->flush();

            // 1. Render the HTML fragment we just created
            $html = $this->renderView('emergencia/tableRows/_new_er_table_row.html.twig', [
                'emergencia' => $emergencia
            ]);

            // 2. Publish to Mercure on the topic "emergencias"
            $update = new Update(
                'emergencias',
                json_encode([
                    'estado' => EmergenciasEstados::WAITING_TRIAGE->value,
                    'html' => $html
                ])
            );
            $hub->publish($update);

            $this->addFlash('success', 'Emergencia Agregada.');
            return $this->redirectToRoute('app_emergencia_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('emergencia/newIngreso.html.twig', [
            'entity' => $emergencia,
            'form' => $form,
        ]);
    }

    #[Route('/{id}/show', name: 'app_emergencia_paciente_show', methods: ['GET', 'POST'])]
    public function pacienteShow(Request $request, Emergencia $emergencia, EntityManagerInterface $entityManager): Response
    {
        $evolucion = new EvolucionEmergencia();
        $form = $this->createForm(EvolucionEmergenciaType::class, $evolucion);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $evolucion->setEmergencia($emergencia);

            $entityManager->persist($evolucion);
            $entityManager->flush();

            $this->addFlash('success', 'Evolución clínica agregada correctamente.');
            return $this->redirectToRoute('app_emergencia_paciente_show', ['id' => $emergencia->getId()]);
        }

        $evo = $entityManager->getRepository(EvolucionEmergencia::class)->findBy([
            'emergencia' => $emergencia,
            'status' => $entityManager->getRepository(StatusRecord::class)->getActive(),
        ], ['id' => 'DESC']);

        return $this->render('emergencia/pacienteShow.html.twig', [
            'entity' => $emergencia,
            'form' => $form->createView(),
            'evo' => $evo,
        ]);
    }

    #[Route('/{id}/asociar-paciente', name: 'app_emergencia_associate_patient', methods: ['GET', 'POST'])]
    public function associatePatient(Request $request, Emergencia $emergencia, EntityManagerInterface $em, HubInterface $hub, CsrfTokenManagerInterface $csrfTokenManager): Response
    {
        $form = $this->createForm(AsociarPacienteType::class, $emergencia, [
            'action' => $this->generateUrl('app_emergencia_associate_patient', ['id' => $emergencia->getId()]),
        ]);

        $form->handleRequest($request);

        if ($form->isSubmitted()) {
            if (!$form->isValid()) {
                return $this->json([
                    'success' => false,
                    'message' => $this->extractFormError($form),
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            if (!$emergencia->getPaciente()) {
                return $this->json([
                    'success' => false,
                    'message' => 'Debe seleccionar un paciente válido.',
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $checkEmergency = $em->getRepository(Emergencia::class)->getEmergencyByPatient4Check($emergencia->getPaciente()->getId());
            if ($checkEmergency && $checkEmergency->getId() !== $emergencia->getId()) {
                return $this->json([
                    'success' => false,
                    'message' => 'El paciente ya tiene una emergencia activa.'
                ]);
            }

            $em->persist($emergencia);
            $em->flush();

            // Figure out which template to render based on current state
            $template = match($emergencia->getEstado()) {
                EmergenciasEstados::WAITING_TRIAGE => 'emergencia/tableRows/_new_er_table_row.html.twig',
                EmergenciasEstados::WAITING_BED => 'emergencia/tableRows/_new_triage_table.row.html.twig',
                EmergenciasEstados::IN_TREATMENT => 'emergencia/tableRows/_new_treatment_table_row.html.twig',
                default => null
            };

            if ($template) {
                $html = $this->renderView($template, ['emergencia' => $emergencia]);

                // Push update to Mercure. The JS will automatically update the row in place!
                $update = new Update(
                    'emergencias',
                    json_encode([
                        'id' => $emergencia->getId(),
                        'estado' => $emergencia->getEstado()->value,
                        'html' => $html
                    ])
                );
                $hub->publish($update);
            }

            return $this->json([
                'success' => true,
                'message' => 'Paciente vinculado exitosamente.',
                'paciente_nombre' => $emergencia->getPaciente()->getNombre() . ' ' . $emergencia->getPaciente()->getApellido(),
                'paciente_url' => $this->generateUrl('app_paciente_show', ['id' => $emergencia->getPaciente()->getId()]),
                'unlink_url' => $this->generateUrl('app_emergencia_unlink_patient', ['id' => $emergencia->getId()]),
                'unlink_token' => $csrfTokenManager->getToken('unlink_patient' . $emergencia->getId())->getValue(),
            ]);
        }

        return $this->render('emergencia/forms/_associate_patient_form.html.twig', [
            'form' => $form->createView(),
        ]);
    }

    #[Route('/{id}/edit-temporary-name', name: 'app_emergencia_edit_temporary_name', methods: ['GET', 'POST'])]
    public function editTempPatientName(Request $request, Emergencia $emergencia, EntityManagerInterface $em, HubInterface $hub): Response
    {
        $form = $this->createForm(EditTemporaryNameType::class, $emergencia, [
            'action' => $this->generateUrl('app_emergencia_edit_temporary_name', ['id' => $emergencia->getId()]),
        ]);

        $form->handleRequest($request);

        if ($form->isSubmitted()) {
            if (!$form->isValid()) {
                return $this->json([
                    'success' => false,
                    'message' => $this->extractFormError($form),
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $data = $form->getData();
            if (!$data->getPacienteTemporal()){
                return $this->json([
                    'success' => false,
                    'message' => 'El nombre temporal no puede esta vacio.'
                ]);
            }

            $em->persist($emergencia);
            $em->flush();

            // Figure out which template to render based on current state
            $template = match($emergencia->getEstado()) {
                EmergenciasEstados::WAITING_TRIAGE => 'emergencia/tableRows/_new_er_table_row.html.twig',
                EmergenciasEstados::WAITING_BED => 'emergencia/tableRows/_new_triage_table.row.html.twig',
                EmergenciasEstados::IN_TREATMENT => 'emergencia/tableRows/_new_treatment_table_row.html.twig',
                default => null
            };

            if ($template) {
                $html = $this->renderView($template, ['emergencia' => $emergencia]);

                // Push update to Mercure. The JS will automatically update the row in place!
                $update = new Update(
                    'emergencias',
                    json_encode([
                        'id' => $emergencia->getId(),
                        'estado' => $emergencia->getEstado()->value,
                        'html' => $html
                    ])
                );
                $hub->publish($update);
            }

            return $this->json([
                'success' => true,
                'message' => 'Descripcion de paciente guardada exitosamente.',
                'paciente_nombre' => $emergencia->getPacienteTemporal(),
                'paciente_url' => $this->generateUrl('app_emergencia_edit_temporary_name', ['id' => $emergencia->getId()]),
            ]);
        }

        return $this->render('emergencia/forms/_edit_temporary_name.html.twig', [
            'form' => $form->createView(),
        ]);
    }

    #[Route('/{id}/unlink-paciente', name: 'app_emergencia_unlink_patient', methods: ['POST'])]
    public function unlinkPatient(Request $request, Emergencia $emergencia, EntityManagerInterface $em, HubInterface $hub): Response
    {
        if (!$this->isCsrfTokenValid('unlink_patient' . $emergencia->getId(), $request->getPayload()->getString('_token'))) {
            return $this->json([
                'success' => false,
                'message' => 'Token de seguridad inválido.',
            ], Response::HTTP_FORBIDDEN);
        }

        // 1. Unlink the patient
        $emergencia->setPaciente(null);
        $em->flush();

        // 3. Mercure Broadcast (Updates the tables instantly!)
        $template = match($emergencia->getEstado()) {
            EmergenciasEstados::WAITING_TRIAGE => 'emergencia/tableRows/_new_er_table_row.html.twig',
            EmergenciasEstados::WAITING_BED => 'emergencia/tableRows/_new_triage_table.row.html.twig',
            EmergenciasEstados::IN_TREATMENT => 'emergencia/tableRows/_new_treatment_table_row.html.twig',
            default => null
        };

        if ($template) {
            $html = $this->renderView($template, ['emergencia' => $emergencia]);

            $update = new Update(
                'emergencias',
                json_encode([
                    'id' => $emergencia->getId(),
                    'estado' => strtolower($emergencia->getEstado()->value),
                    'html' => $html
                ])
            );
            $hub->publish($update);
        }

        // 4. Return the JSON payload for Stimulus
        return $this->json([
            'success' => true,
            'message' => 'Paciente desvinculado correctamente.',
            'paciente_nombre' => $emergencia->getPacienteTemporal(),
            'paciente_url' => $this->generateUrl('app_emergencia_edit_temporary_name', ['id' => $emergencia->getId()]),
        ]);
    }

    #[Route('/{id}/triage', name: 'app_emergencia_triage_new', methods: ['GET', 'POST'])]
    public function triage(Request $request, Emergencia $emergencia, EntityManagerInterface $em, HubInterface $hub): Response
    {
        if ($emergencia->getEstado() !== EmergenciasEstados::WAITING_TRIAGE) {
            $this->addFlash('warning', 'Esta emergencia ya superó la etapa de triage.');
            return $this->redirectToRoute('app_emergencia_index');
        }

        $triage = new Triage();
        $form = $this->createForm(EmergenciaTriageType::class, $triage);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $emergencia->setTriage($triage);

            $sendToConsultation = $form->get('sendConsultation')->getData();
            $specialty = $form->get('specialty')->getData();

            if ($sendToConsultation) {
                if (!$emergencia->getPaciente()) {
                    $this->addFlash('danger', '¡Debe identificar y vincular al paciente (crear su perfil) antes de poder derivarlo a consulta externa!');
                    return $this->redirectToRoute('app_emergencia_index');
                }

                $doctor = $form->get('doctor')->getData();
                if (!$doctor) {
                    $this->addFlash('danger', 'Debe seleccionar un médico con turno activo para derivar la consulta.');
                    return $this->redirectToRoute('app_emergencia_triage_new', ['id' => $emergencia->getId()]);
                }

                $consulta = new \App\Entity\Consulta();
                $consulta->setPaciente($emergencia->getPaciente());
                $consulta->setDoctor($doctor);
                $consulta->setEspecialidad($specialty);
                $consulta->setFechaInicio(new \DateTime('now', new \DateTimeZone('UTC')));
                $consulta->setEstadoConsulta(\App\Enum\ConsultaEstados::PENDING);
                $consulta->setTipoConsulta(\App\Enum\ConsultaTipos::CT_ESPECIALIDAD);
                $consulta->setObservacion("ALERTA: Paciente derivado desde triaje de Emergencias. Prioridad de atención requerida.");

                $em->persist($consulta);

                $emergencia->setEstado(EmergenciasEstados::DERIVED_CONSULTATION);

                $em->persist($triage);
                $em->persist($emergencia);
                $em->flush();

                $html = $this->renderView('emergencia/tableRows/_new_triage_table.row.html.twig', [
                    'emergencia' => $emergencia
                ]);

                $update = new Update(
                    'emergencias',
                    json_encode([
                        'id' => $emergencia->getId(),
                        'estado' => EmergenciasEstados::DERIVED_CONSULTATION->value,
                        'html' => $html
                    ])
                );
                $hub->publish($update);
                $this->addFlash('success', 'Paciente enviado a consulta externa con el Dr. ' . $doctor->getApellido());
            } else {
                $emergencia->setEstado(EmergenciasEstados::WAITING_BED);

                $em->persist($triage);
                $em->persist($emergencia);
                $em->flush();

                $html = $this->renderView('emergencia/tableRows/_new_triage_table.row.html.twig', [
                    'emergencia' => $emergencia
                ]);

                $update = new Update(
                    'emergencias',
                    json_encode([
                        'id' => $emergencia->getId(),
                        'estado' => EmergenciasEstados::WAITING_BED->value,
                        'html' => $html
                    ])
                );
                $hub->publish($update);
                $this->addFlash('success', 'Triaje registrado. Paciente en espera de cama.');
            }

            return $this->redirectToRoute('app_emergencia_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('emergencia/newTriage.html.twig', [
            'emergencia' => $emergencia,
            'form' => $form,
        ]);
    }

    #[Route('/{id}/triage-details', name: 'app_emergencia_triage_details', methods: ['GET'])]
    public function triageDetails(Emergencia $emergencia): Response
    {
        // Make sure we actually have a triage to show
        if (!$emergencia->getTriage()) {
            return new Response('<p class="text-danger">No hay datos de triage disponibles para este paciente.</p>');
        }

        return $this->render('emergencia/triageDetails.html.twig', [
            'emergencia' => $emergencia,
            'triage' => $emergencia->getTriage(),
        ]);
    }

    #[Route('/{id}/asignar-cama', name: 'app_emergencia_assign_bed', methods: ['GET', 'POST'])]
    public function assignBed(Request $request, Emergencia $emergencia, EntityManagerInterface $em, HubInterface $hub): Response
    {
        if ($emergencia->getEstado() !== EmergenciasEstados::WAITING_BED) {
            if ($request->isXmlHttpRequest()) {
                return $this->json(['success' => false, 'error' => 'Estado inválido para asignar cama.']);
            }
            $this->addFlash('danger', 'Estado inválido para asignar cama.');
            return $this->redirectToRoute('app_emergencia_index');
        }

        $form = $this->createForm(AsignarCamaType::class, $emergencia, [
            'action' => $this->generateUrl('app_emergencia_assign_bed', ['id' => $emergencia->getId()]),
        ]);

        $form->handleRequest($request);

        if ($form->isSubmitted()) {
            if (!$form->isValid()) {
                return $this->json(['success' => false, 'error' => $this->extractFormError($form)], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $cama = $emergencia->getCamaActual();

            if (!$cama || $cama->getEstado() !== CamaEstados::AVAILABLE) {
                return $this->json(['success' => false, 'error' => 'Esta cama acaba de ser ocupada.']);
            }

            $emergencia->setEstado(EmergenciasEstados::IN_TREATMENT);
            $cama->setEstado(CamaEstados::OCUPIED);

            $em->persist($emergencia);
            $em->persist($cama);
            $em->flush();

            $html = $this->renderView('emergencia/tableRows/_new_treatment_table_row.html.twig', ['emergencia' => $emergencia]);

            $update = new Update(
                'emergencias',
                json_encode([
                    'id' => $emergencia->getId(),
                    'estado' => EmergenciasEstados::IN_TREATMENT->value,
                    'html' => $html
                ])
            );
            $hub->publish($update);

            return $this->json(['success' => true, 'message' => 'Cama asignada exitosamente.']);
        }

        return $this->render('emergencia/forms/_assign_bed_form.html.twig', [
            'form' => $form->createView(),
        ]);
    }

    #[Route('/{id}/alta', name: 'app_emergencia_discharge', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ER_DOCTOR')]
    public function dischargePatient(Request $request, Emergencia $emergencia, EntityManagerInterface $em, HubInterface $hub, AuditService $auditService): Response
    {
        if ($emergencia->getEstado() !== EmergenciasEstados::IN_TREATMENT) {
            if ($request->isXmlHttpRequest()) {
                return $this->json(['success' => false, 'message' => 'Estado inválido para procesar el alta médica.'], Response::HTTP_BAD_REQUEST);
            }
            $this->addFlash('danger', 'Estado inválido para procesar el alta médica.');
            return $this->redirectToRoute('app_emergencia_index');
        }

        $alta = new AltaMedica();
        // Automatically set the exit timestamp right now
        $alta->setFechaEgreso(new \DateTimeImmutable());

        $form = $this->createForm(AltaMedicaType::class, $alta, [
            'action' => $this->generateUrl('app_emergencia_discharge', ['id' => $emergencia->getId()]),
        ]);

        $form->handleRequest($request);

        if ($form->isSubmitted()) {
            if (!$form->isValid()) {
                return $this->json([
                    'success' => false,
                    'message' => $this->extractFormError($form),
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $data = $form->getData();

            if (!$emergencia->getPaciente()) {
                return $this->json([
                    'success' => false,
                    'message' => '¡Debe identificar y vincular al paciente (crear su perfil) antes de procesar el alta!'
                ]);
            }

            if (!$data->getDiagnosticoFinal()){
                return $this->json([
                    'success' => false,
                    'message' => 'El diagnostico no puede estar vacio.'
                ]);
            }

            // 2. Dynamic Validation & Sanitization
            switch ($alta->getCondicionAlta()) {
                case EmergenciasCondicionAlta::TRANSFER:
                    if (!$alta->getHospitalDestino() || !$alta->getMotivoTraslado()) {
                        return $this->json(['success' => false, 'message' => 'Debe especificar el hospital de destino y el motivo del traslado.']);
                    }
                    // Wipe irrelevant data
                    $alta->setServicioIngreso(null);
                    $alta->setAreaHospitalizacion(null);
                    $alta->setIndicacionesMedicas(null);

                    $nombre = $emergencia->getPaciente()->getNombre();
                    $diagnose = $alta->getMotivoTraslado();
                    $auditService->persistAudit(
                        AuditTipos::EMERGENCY_DISCHARGE_TRANSFER,
                        "El Paciente $nombre debe ser trasladado a otro hospital debido a: $diagnose",
                        $emergencia->getPaciente(),
                        null,
                        null,
                        $emergencia
                    );

                    break;

                case EmergenciasCondicionAlta::ADMITTED_ROOM:
                    if (!$alta->getAreaHospitalizacion()) {
                        return $this->json(['success' => false, 'message' => 'Debe seleccionar el servicio de hospitalización.']);
                    }
                    // Wipe irrelevant data
                    $alta->setHospitalDestino(null);
                    $alta->setMotivoTraslado(null);
                    $alta->setServicioIngreso(null);
                    $alta->setIndicacionesMedicas(null);

                    // --- THE NEW HANDOFF LOGIC ---
                    $hospitalizacion = new Hospitalizaciones();
                    $hospitalizacion->setPaciente($emergencia->getPaciente());
                    $hospitalizacion->setEmergencia($emergencia);
                    $hospitalizacion->setFechaIngreso(new \DateTime()); // Exact moment of ER discharge
                    $hospitalizacion->setDiagnosticoIngreso($alta->getDiagnosticoFinal());
                    $hospitalizacion->setEstado(HospitalizacionEstados::PENDING_BED);
                    $hospitalizacion->setVisitasPermitidas(true);

                    $em->persist($hospitalizacion);
                    // ------------------------------

                    $nombre = $emergencia->getPaciente()->getNombre();
                    $unit = $alta->getAreaHospitalizacion()->getNombre();
                    $diagnose = $alta->getDiagnosticoFinal();
                    $auditService->persistAudit(
                        AuditTipos::EMERGENCY_DISCHARGE_ADMITTED_ROOM,
                        "El Paciente $nombre debe ser hospitalizado en $unit debido a: $diagnose",
                        $emergencia->getPaciente(),
                        null,
                        null,
                        $emergencia
                    );

                    break;

                case EmergenciasCondicionAlta::DECEASED:
                    $paciente = $emergencia->getPaciente();
                    $paciente->setFallecido(true);
                    $paciente->setFechaFallecimiento($alta->getFechaMuerte());
                    $em->persist($paciente);
                    // Wipe irrelevant data
                    $alta->setHospitalDestino(null);
                    $alta->setMotivoTraslado(null);
                    $alta->setServicioIngreso(null);
                    $alta->setAreaHospitalizacion(null);
                    $alta->setIndicacionesMedicas(null);

                    $nombre = $emergencia->getPaciente()->getNombre();
                    $diagnose = $alta->getDiagnosticoFinal();
                    $auditService->persistAudit(
                        AuditTipos::EMERGENCY_DISCHARGE_DECEASED,
                        "El Paciente $nombre ha fallecido durante una emergencia. Diagnostico: $diagnose",
                        $emergencia->getPaciente(),
                        null,
                        null,
                        $emergencia
                    );

                    break;

                case EmergenciasCondicionAlta::SENT_HOME:
                    $alta->setHospitalDestino(null);
                    $alta->setMotivoTraslado(null);
                    $alta->setServicioIngreso(null);
                    $alta->setAreaHospitalizacion(null);

                    $nombre = $emergencia->getPaciente()->getNombre();
                    $diagnose = $alta->getDiagnosticoFinal();
                    $auditService->persistAudit(
                        AuditTipos::EMERGENCY_DISCHARGE_SENT_HOME,
                        "El Paciente $nombre fue dado de alta exitosamente. Diagnostico: $diagnose",
                        $emergencia->getPaciente(),
                        null,
                        null,
                        $emergencia
                    );
                    break;
                case EmergenciasCondicionAlta::LEFT:
                    $alta->setHospitalDestino(null);
                    $alta->setMotivoTraslado(null);
                    $alta->setServicioIngreso(null);
                    $alta->setAreaHospitalizacion(null);

                    $nombre = $emergencia->getPaciente()->getNombre();
                    $diagnose = $alta->getDiagnosticoFinal();
                    $auditService->persistAudit(
                        AuditTipos::EMERGENCY_DISCHARGE_LEFT,
                        "El Paciente $nombre se ha retirado contra opinion medica. Diagnostico: $diagnose",
                        $emergencia->getPaciente(),
                        null,
                        null,
                        $emergencia
                    );

                    break;
            }

            // 3. Link the Alta to the Emergencia
            $emergencia->setAltaMedica($alta);
            $alta->setEmergencia($emergencia);

            // 4. State Transitions
            $emergencia->setEstado(EmergenciasEstados::DISCHARGED);
            $emergencia->setFechaEgreso(\DateTime::createFromImmutable($alta->getFechaEgreso()));

            // 5. FREE THE BED! (Crucial step)
            $needsCleaning = $form->has('needsCleaning') && $form->get('needsCleaning')->getData();

            if ($cama = $emergencia->getCamaActual()) {
                $cama->setEstado($needsCleaning ? CamaEstados::CLEANING : CamaEstados::AVAILABLE);
                $em->persist($cama);
                $emergencia->setCamaActual(null);
            }

            $em->persist($alta);
            $em->persist($emergencia);
            $em->flush();

            // 6. Mercure Push (Tells the tables to remove this row)
            $update = new Update(
                'emergencias',
                json_encode([
                    'id' => $emergencia->getId(),
                    'estado' => EmergenciasEstados::DISCHARGED->value,
                    'html' => ''
                ])
            );
            $hub->publish($update);

            return $this->json(['success' => true, 'message' => 'Paciente dado de alta exitosamente.']);
        }

        return $this->render('emergencia/forms/_alta_medica_form.html.twig', [
            'form' => $form->createView(),
        ]);
    }

    private function extractFormError(FormInterface $form): string
    {
        foreach ($form->getErrors(true) as $error) {
            return $error->getMessage();
        }

        return 'Datos de formulario inválidos o token CSRF expirado.';
    }
}

