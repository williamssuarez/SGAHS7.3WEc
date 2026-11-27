# 🚑 Documentación de Arquitectura y Flujo del Módulo de Emergencias (`SGAHS`)

> **Propósito del Documento:**  
> Fuente de referencia técnica y funcional sobre el ciclo de vida completo de un paciente en el módulo de **Emergencias** de **SGAHS**: ingreso, identificación, triaje, asignación de cama, evolución clínica, alta médica, integraciones y hallazgos técnicos observados en el código.

---

## 📑 Tabla de Contenidos

1. [Visión General y Control de Acceso](#1-visión-general-y-control-de-acceso)
2. [Diagramas de Flujo y Estados (Mermaid)](#2-diagramas-de-flujo-y-estados-mermaid)
3. [Matriz de Archivos y Componentes Clave](#3-matriz-de-archivos-y-componentes-clave)
4. [Fase 1: Ingreso a Emergencias (`newIngreso`)](#4-fase-1-ingreso-a-emergencias-newingreso)
5. [Fase 2: Gestión de Identidad del Paciente](#5-fase-2-gestión-de-identidad-del-paciente)
6. [Fase 3: Triaje y Enrutamiento (`triage`)](#6-fase-3-triaje-y-enrutamiento-triage)
7. [Fase 4: Infraestructura y Asignación de Cama (`Cama` / `ZonaCama`)](#7-fase-4-infraestructura-y-asignación-de-cama-cama--zonacama)
8. [Fase 5: Atención en Cama y Evolución Clínica (`pacienteShow`)](#8-fase-5-atención-en-cama-y-evolución-clínica-pacienteshow)
9. [Fase 6: Alta Médica, Liberación de Cama y Auditoría (`dischargePatient`)](#9-fase-6-alta-médica-liberación-de-cama-y-auditoría-dischargepatient)
10. [Fase 7: Historial, Expediente PDF, Mercure y Dashboard](#10-fase-7-historial-expediente-pdf-mercure-y-dashboard)
11. [Observaciones Técnicas y Limitaciones Actuales](#11-observaciones-técnicas-y-limitaciones-actuales)

---

## 1. Visión General y Control de Acceso

El módulo gestiona la atención de urgencias mediante un tablero operativo de 3 colas activas (`app_emergencia_index`) sincronizado en tiempo real con **Mercure**, acompañado de gestión de zonas/camas, historial paginado y generación de expediente en PDF.

### Roles y Permisos (`config/packages/security.yaml`)

| Rol | Alcance en el Módulo |
| :--- | :--- |
| `ROLE_ER` | Acceso base a todas las rutas bajo `/emergencia` y `/api/dashboard/emergencia` (incluye `ROLE_ER_NURSE` y `ROLE_ER_DOCTOR`). |
| `ROLE_ER_NURSE` | Combina `ROLE_NURSE` + `ROLE_ER`. Opera ingreso, identificación, triaje, asignación de cama y evoluciones; **no** ve el botón "Dar de Alta" en `pacienteShow.html.twig`. |
| `ROLE_ER_DOCTOR` | Combina `ROLE_DOCTOR` + `ROLE_ER`. Acceso completo clínico, incluido el alta médica (`#[IsGranted('ROLE_ER_DOCTOR')]` en `/emergencia/{id}/alta` y botón en `pacienteShow.html.twig`). |
| `ROLE_INTERNAL` | Acceso a `/cama` y `/zona/cama` (mapa de camas y cambios de estado). |
| `ROLE_ADMIN` | Hereda `ROLE_ER_DOCTOR`, `ROLE_ER_NURSE`, `ROLE_HOSPITALIZATION`, etc. En el menú (`config/menu.yaml`), administra Zonas y Camas. |

---

## 2. Diagramas de Flujo y Estados (Mermaid)

### 2.1 Diagrama de Secuencia End-to-End

```mermaid
sequenceDiagram
    autonumber
    actor Personal as Enfermería / Recepción ER
    actor Medico as Médico ER (ROLE_ER_DOCTOR)
    participant Web as EmergenciaController (Symfony)
    participant DB as Base de Datos (Doctrine)
    participant Hub as Mercure Hub (topic: emergencias)

    Note over Personal,Hub: Fase 1: Ingreso
    Personal->>Web: GET/POST /emergencia/new-ingreso
    Web->>DB: Crea Emergencia (estado: WAITING_TRIAGE, uuid v4)
    Web->>Hub: Publica fila HTML (_new_er_table_row)
    Hub-->>Personal: Inserta fila en tab "En Espera de Triaje"

    Note over Personal,Hub: Fase 3: Triaje y Enrutamiento
    Personal->>Web: GET/POST /emergencia/{id}/triage (Signos + Prioridad)
    alt Baja prioridad (level_4 / level_5) + Enviar a Consulta
        Web->>DB: Crea Consulta (PENDING, CT_ESPECIALIDAD)
        Web->>DB: Emergencia -> DERIVED_CONSULTATION
        Web->>Hub: Publica salida de la cola de triaje
    else Atención en Emergencias
        Web->>DB: Emergencia -> WAITING_BED
        Web->>Hub: Publica fila HTML (_new_triage_table.row)
        Hub-->>Personal: Mueve fila a tab "En Espera de Cama"
    end

    Note over Personal,Hub: Fase 4: Asignación de Cama
    Personal->>Web: POST /emergencia/{id}/asignar-cama (AJAX + CSRF)
    Web->>DB: Verifica Cama == AVAILABLE
    Web->>DB: Emergencia -> IN_TREATMENT, Cama -> OCUPIED
    Web->>Hub: Publica fila HTML (_new_treatment_table_row)
    Hub-->>Personal: Mueve fila a tab "En Atención"

    Note over Medico,DB: Fase 5: Tratamiento y Evoluciones
    Medico->>Web: GET/POST /emergencia/{id}/show
    Web->>DB: Persiste EvolucionEmergencia (nota + vitales opcionales)

    Note over Medico,Hub: Fase 6: Alta Médica
    Medico->>Web: POST /emergencia/{id}/alta (AJAX)
    Web->>DB: Persiste AltaMedica + Emergencia -> DISCHARGED
    opt CondicionAlta == ADMITTED_ROOM
        Web->>DB: Crea Hospitalizaciones (estado: PENDING_BED)
    end
    opt CondicionAlta == DECEASED
        Web->>DB: Paciente.fallecido = true + fechaFallecimiento
    end
    Web->>DB: Cama -> CLEANING o AVAILABLE (camaActual = null)
    Web->>DB: Registra AuditService (EMERGENCY_DISCHARGE_*)
    Web->>Hub: Publica estado DISCHARGED (remueve fila de tablas)
```

### 2.2 Máquinas de Estados (`EmergenciasEstados` y `CamaEstados`)

```mermaid
stateDiagram-v2
    direction LR

    state "Ciclo de Emergencia (EmergenciasEstados)" as ER {
        [*] --> WAITING_TRIAGE: Registro en /new-ingreso
        WAITING_TRIAGE --> WAITING_BED: Triaje sin derivación
        WAITING_TRIAGE --> DERIVED_CONSULTATION: Triaje nivel 4/5 derivado a Consulta
        WAITING_BED --> IN_TREATMENT: Cama asignada
        IN_TREATMENT --> DISCHARGED: Alta médica registrada
        DERIVED_CONSULTATION --> [*]
        DISCHARGED --> [*]
    }

    state "Ciclo de Cama (CamaEstados)" as Cama {
        [*] --> AVAILABLE: Alta de cama nueva
        AVAILABLE --> OCUPIED: Asignada a Emergencia
        OCUPIED --> AVAILABLE: Alta sin limpieza requerida
        OCUPIED --> CLEANING: Alta con limpieza requerida
        AVAILABLE --> CLEANING: Solicitud manual
        CLEANING --> AVAILABLE: Finalizar limpieza
        AVAILABLE --> MAINTENANCE: Mantenimiento manual
        CLEANING --> MAINTENANCE: Mantenimiento manual
        MAINTENANCE --> AVAILABLE: Reactivar cama
    }
```

---

## 3. Matriz de Archivos y Componentes Clave

| Capa | Archivo | Responsabilidad |
| :--- | :--- | :--- |
| **Controlador Principal** | [EmergenciaController.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Controller/EmergenciaController.php) | Tablero activo, listado histórico, expediente, PDF, ingreso, identidad, triaje, cama, evoluciones y alta. |
| **Controladores de Camas** | [CamaController.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Controller/CamaController.php), [ZonaCamaController.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Controller/ZonaCamaController.php) | CRUD de zonas/camas, tablero agrupado por zona y transiciones de estado (`cleaning`, `maintenance`, `available`). |
| **Dashboard** | [IndexController.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Controller/IndexController.php#L380-L517) | Vista `dashboard/emergencia.html.twig` y endpoint JSON `/api/dashboard/emergencia`. |
| **Entidades** | [Emergencia.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Entity/Emergencia.php), [Triage.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Entity/Triage.php), [EvolucionEmergencia.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Entity/EvolucionEmergencia.php), [AltaMedica.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Entity/AltaMedica.php), [Cama.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Entity/Cama.php), [ZonaCama.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Entity/ZonaCama.php) | Modelo relacional, `SoftDeletetableTrait` (`status`, `uidCreate`, `created`), `CoreVitalesTrait` y bitácora `@Gedmo\Loggable` en `Triage` y `EvolucionEmergencia`. |
| **Enums** | [EmergenciasEstados.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Enum/EmergenciasEstados.php), [EmergenciasCondicionAlta.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Enum/EmergenciasCondicionAlta.php), [TriageNivelesPrioridad.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Enum/TriageNivelesPrioridad.php), [CamaEstados.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Enum/CamaEstados.php) | Estados de flujo, prioridades Manchester/ESI (1–5), tipos de egreso y estados físicos de cama. |
| **Formularios** | [EmergenciaIngresoType.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Form/EmergenciaIngresoType.php), [EmergenciaTriageType.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Form/EmergenciaTriageType.php), [AsignarCamaType.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Form/AsignarCamaType.php), [EvolucionEmergenciaType.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Form/EvolucionEmergenciaType.php), [AltaMedicaType.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Form/AltaMedicaType.php), [AsociarPacienteType.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Form/AsociarPacienteType.php) | Validación y carga dinámica (Select2 AJAX, doctores en turno activo, camas disponibles, áreas de hospitalización). |
| **Repositorios / Tabla** | [EmergenciaRepository.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Repository/EmergenciaRepository.php), [CamaRepository.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Repository/CamaRepository.php), [EmergenciaTableType.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/DataTable/Type/EmergenciaTableType.php) | Consultas de validación de duplicados e historial paginado server-side con Omines DataTables. |
| **Stimulus JS** | `mercure_er_controller.js`, `triage_routing_controller.js`, `cascading_doctor_controller.js`, `triage_details_controller.js`, `assign_bed_controller.js`, `assign_patient_controller.js`, `unlink_patient_controller.js`, `edit_patient_controller.js`, `discharge_controller.js`, `discharge_routing_controller.js` | Modales SweetAlert2, Select2 AJAX, enrutamiento condicional en triaje/alta y DOM reactivo vía Mercure SSE. |

---

## 4. Fase 1: Ingreso a Emergencias (`newIngreso`)

- **Ruta:** `GET|POST /emergencia/new-ingreso` (`app_emergencia_new`).
- **Identificación flexible:** El formulario `EmergenciaIngresoType` permite elegir un `Paciente` registrado (o dejarlo vacío) e ingresar un `pacienteTemporal` (ej. *"Hombre alto de lentes..."*) para casos inconscientes o indocumentados.
- **Validación:** El callback `Emergencia::validateIdentity()` exige que al menos uno de los dos (`paciente` o `pacienteTemporal`) no esté vacío. Si se selecciona un `Paciente` registrado, `newIngreso` valida mediante `EmergenciaRepository::getEmergencyByPatient4Check()` que no posea otra emergencia activa.
- **Estado inicial y tiempo real:** Se inicializa `uuid` (UUID v4) y `fechaIngreso` en el constructor de `Emergencia`, se fija `estado = EmergenciasEstados::WAITING_TRIAGE`, se persiste y se publica el fragmento HTML `_new_er_table_row.html.twig` en el tópico Mercure `emergencias`.

---

## 5. Fase 2: Gestión de Identidad del Paciente

Disponible en cualquiera de las 3 pestañas activas (`WAITING_TRIAGE`, `WAITING_BED`, `IN_TREATMENT`) y dentro de la ficha `pacienteShow`:

1. **Vincular / Cambiar Paciente (`POST /emergencia/{id}/asociar-paciente`):**
   - `assign_patient_controller.js` abre un modal SweetAlert2 con Select2 buscando en `/paciente/autocomplete-paciente` (mínimo 3 caracteres).
   - El servidor ejecuta `EmergenciaRepository::getEmergencyByPatient4Check($patientId)` para rechazar la vinculación si el paciente ya tiene otra emergencia activa (distinta de `DISCHARGED` y `DERIVED_CONSULTATION`).
   - Actualiza el registro, difunde la fila actualizada vía Mercure y devuelve JSON para actualizar el encabezado en `pacienteShow`.
2. **Editar Nombre Temporal (`POST /emergencia/{id}/edit-temporary-name`):**
   - `edit_patient_controller.js` permite corregir la descripción de pacientes no identificados (`pacienteTemporal` no vacío) y sincroniza la tabla vía Mercure.
3. **Desvincular Paciente (`POST /emergencia/{id}/unlink-paciente`):**
   - `unlink_patient_controller.js` confirma la acción, limpia `emergencia->setPaciente(null)` regresando la visualización a `pacienteTemporal`, y emite actualización por Mercure.

---

## 6. Fase 3: Triaje y Enrutamiento (`triage`)

- **Ruta:** `GET|POST /emergencia/{id}/triage` (`app_emergencia_triage_new`).
- **Precondición:** Solo permite acceso si `$emergencia->getEstado() === EmergenciasEstados::WAITING_TRIAGE`.
- **Datos capturados (`EmergenciaTriageType`):**
  - Signos vitales obligatorios (`CoreVitalesTrait`): `temperatura` (34–42 °C), `paSistolica` (70–250), `paDiastolica` (40–150, validando `paDiastolica < paSistolica`), `frecuenciaCardiaca` (30–250 lpm), `frecuenciaRespiratoria` (8–80 rpm) y `spo2` (50–100 %).
  - `escalaGlasgow` (opcional en formulario, pero `Triage::validateIdentity()` y `#[Assert\Range]` validan rango 3–15).
  - `motivoIngreso` (texto obligatorio) y `nivelPrioridad` (`LEVEL_1` Resucitación hasta `LEVEL_5` No Urgente).
- **Bifurcación por Prioridad (`triage_routing_controller.js` + `cascading_doctor_controller.js`):**
  - Si se selecciona `level_4` o `level_5`, se muestra el switch **Enviar a Consulta Externa** (`sendConsultation`, no mapeado).
  - Al activarlo se despliega el selector de `specialty` (`Especialidades` activas) y, en cascada por AJAX, `doctor` (`InternalProfileRepository::getDoctorsByEspecialidadAndActiveShiftQueryBuilder` — médicos con turno activo).
  - **Camino A — Derivación a Consulta Externa (`sendConsultation = true`):**
    - Exige que la emergencia tenga un `Paciente` oficial vinculado y un `doctor` seleccionado.
    - Crea una entidad `Consulta` en estado `ConsultaEstados::PENDING`, tipo `ConsultaTipos::CT_ESPECIALIDAD`, con la observación `"ALERTA: Paciente derivado desde triaje de Emergencias. Prioridad de atención requerida."`.
    - Cambia la emergencia a `EmergenciasEstados::DERIVED_CONSULTATION` y publica por Mercure para retirarla de la cola de triaje.
  - **Camino B — Atención en Emergencias (`sendConsultation = false`):**
    - Cambia la emergencia a `EmergenciasEstados::WAITING_BED` y la mueve vía Mercure a la pestaña **En Espera de Cama**.
- **Consulta rápida del triaje:** Desde la pestaña `WAITING_BED`, el botón con `triage_details_controller.js` carga en un modal `GET /emergencia/{id}/triage-details` mostrando prioridad, motivo, signos vitales y colores de alerta (`Triage::getStatusColor()`).

---

## 7. Fase 4: Infraestructura y Asignación de Cama (`Cama` / `ZonaCama`)

### Gestión de Zonas y Camas (`/zona/cama`, `/cama`)
- Las camas (`Cama`) pertenecen a una `ZonaCama` (con `capacidadMaxima`).
- En `app_cama_index` (`templates/cama/index.html.twig`), las camas se agrupan por zona con porcentaje de ocupación y acciones según su `CamaEstados`:
  - `AVAILABLE` (`available`): elegible para emergencias; puede enviarse a `CLEANING` o `MAINTENANCE`.
  - `OCUPIED` (`ocupied`): bloqueada en el tablero de camas hasta que la emergencia dé el alta.
  - `CLEANING` (`cleaning`): puede finalizar limpieza (`app_cama_finish_cleaning` → `AVAILABLE`) o pasar a `MAINTENANCE`.
  - `MAINTENANCE` (`maintenance`): puede reactivarse (`app_cama_reactivate` → `AVAILABLE`).

### Asignación al Paciente (`GET|POST /emergencia/{id}/asignar-cama`)
- **Precondición:** `Emergencia` debe estar en `WAITING_BED`.
- **UI y Seguridad:** `assign_bed_controller.js` abre un modal SweetAlert2 con Select2, generando el token CSRF stateless vía `csrf_protection_controller.js` (`{{ form_end(form) }}`). `AsignarCamaType` consulta únicamente camas con `estado = 'available'` agrupadas por zona, y el controlador valida `$form->isValid()`.
- **Transición atómica:** Al confirmar, el controlador revalida que `$cama->getEstado() === CamaEstados::AVAILABLE` (prevención básica de colisión), cambia la emergencia a `EmergenciasEstados::IN_TREATMENT`, la cama a `CamaEstados::OCUPIED`, y publica vía Mercure para mover la fila a la pestaña **En Atención** (`_new_treatment_table_row.html.twig`).
- **Protección CSRF en Camas/Zonas:** Las transiciones POST en `CamaController` (`cleaning`, `maintenance`, `finish-cleaning`, `reactivate`) y la eliminación en `ZonaCamaController` validan token CSRF mediante `isCsrfTokenValid()`.

---

## 8. Fase 5: Atención en Cama y Evolución Clínica (`pacienteShow`)

- **Ruta:** `GET|POST /emergencia/{id}/show` (`app_emergencia_paciente_show`).
- **Vista (`templates/emergencia/pacienteShow.html.twig`):**
  - **Encabezado:** Identidad (con acciones de vincular/cambiar/desvincular o editar nombre temporal), ubicación (`camaActual.zona.nombre - camaActual.codigo`), fecha/antigüedad de ingreso y botón **Dar de Alta** (visible solo para `ROLE_ER_DOCTOR`).
  - **Columna izquierda:** Resumen del `Triage` inicial con resaltado clínico (`CoreVitalesTrait::getStatusColor()`).
  - **Columna derecha:** Formulario `EvolucionEmergenciaType` y línea de tiempo descendente de evoluciones activas, evaluando cada evolución su propio `statusColor()`.
- **Evoluciones (`EvolucionEmergencia`):**
  - Requiere `notaClinica` y admite signos vitales opcionales de seguimiento (`CoreVitalesTrait`).
  - Cada registro guarda `fechaHora` y autor automático (`uidCreate` vía `SoftDeletetableTrait` / eventos de auditoría) y cuenta con historial de versiones `@Gedmo\Loggable`.

---

## 9. Fase 6: Alta Médica, Liberación de Cama y Auditoría (`dischargePatient`)

- **Ruta:** `GET|POST /emergencia/{id}/alta` (`app_emergencia_discharge`, restringido a `ROLE_ER_DOCTOR` y estado `IN_TREATMENT`).
- **UI Dinámica:** `discharge_controller.js` abre el modal (`_alta_medica_form.html.twig`), aplica CSRF stateless y `discharge_routing_controller.js` muestra/oculta bloques según `condicionAlta` (`EmergenciasCondicionAlta`):

| Condición de Alta | Campos / Reglas Específicas | Efecto en Otros Módulos y Auditoría |
| :--- | :--- | :--- |
| `SENT_HOME` (*Alta Médica*) | `diagnosticoFinal` obligatorio; `indicacionesMedicas` opcional. | `AuditTipos::EMERGENCY_DISCHARGE_SENT_HOME`. |
| `LEFT` (*Fuga/Retiro Voluntario*) | Limpia destino, traslado y servicio. | `AuditTipos::EMERGENCY_DISCHARGE_LEFT`. |
| `TRANSFER` (*Traslado*) | Exige `hospitalDestino` y `motivoTraslado`. Limpia servicio e indicaciones. | `AuditTipos::EMERGENCY_DISCHARGE_TRANSFER`. |
| `ADMITTED_ROOM` (*Hospitalización*) | Selecciona `areaHospitalizacion` (`Area` activa). Limpia traslado e indicaciones. | Crea `Hospitalizaciones` en `PENDING_BED` conservando `diagnosticoFinal` en `diagnosticoIngreso`; `admisiones.html.twig` lee el área solicitada desde `altaMedica.areaHospitalizacion`. Registra `AuditTipos::EMERGENCY_DISCHARGE_ADMITTED_ROOM`. |
| `DECEASED` (*Fallecimiento*) | Registra `fechaMuerte`. | Marca `paciente.fallecido = true` y `paciente.fechaFallecimiento`. Registra `AuditTipos::EMERGENCY_DISCHARGE_DECEASED`. |

- **Validaciones y Cierre:**
  1. Valida `$form->isValid()` (CSRF y restricciones), exige que exista un `Paciente` oficial vinculado (no permite dar de alta a un `pacienteTemporal` sin identificar) y que `diagnosticoFinal` no esté vacío.
  2. Vincula `AltaMedica` (con `fechaEgreso` = `now`) a la `Emergencia`, pasa `emergencia.estado` a `EmergenciasEstados::DISCHARGED` y sincroniza `emergencia.fechaEgreso`.
  3. **Liberación de cama:** Si tenía `camaActual`, lee el checkbox no mapeado `needsCleaning`: pasa la cama a `CamaEstados::CLEANING` (si marcado) o `CamaEstados::AVAILABLE`, y limpia `emergencia->setCamaActual(null)`.
  4. Publica por Mercure (`estado: discharged`, `html: ''`) para retirar la fila del tablero activo y redirige al índice.

---

## 10. Fase 7: Historial, Expediente PDF, Mercure y Dashboard

- **Historial (`GET|POST /emergencia/listado`, `app_emergencia_listado`):**
  - DataTable server-side (`EmergenciaTableType`) con filtro por rango de fechas (`fechaIngreso`, por defecto el día actual) y estado/condición (`sent_home` por defecto, `admitted_room`, `transfer`, `left`, `deceased`, `derived_consultation`, o `all` para `DISCHARGED` + `DERIVED_CONSULTATION`). Permite buscar por nombre de paciente, `pacienteTemporal` o `diagnosticoFinal`.
- **Expediente de Emergencia (`GET /emergencia/{id}/expediente`):**
  - Disponible para estados finalizados (`DISCHARGED` y `DERIVED_CONSULTATION`). Muestra datos del paciente, duración (`fechaIngreso.diff(altaMedica.fechaEgreso)`), triaje, resumen de `AltaMedica` (o aviso de derivación a consulta externa) y línea de tiempo de evoluciones en modo solo lectura.
- **Exportación PDF (`GET /emergencia/{id}/pdf`):**
  - Disponible para estados `DISCHARGED` y `DERIVED_CONSULTATION`. Renderiza `emergencia/pdf/expediente_pdf.html.twig` con **Dompdf** (tamaño A4 vertical, fuente Helvetica) con guardas null-safe para `altaMedica` y `paciente`.
- **Tiempo Real (`mercure_er_controller.js`):**
  - Se suscribe por `EventSource` al tópico `emergencias`. Al recibir un evento con `id`, elimina la fila `#emergencia-{id}` de cualquier DataTable donde estuviera y decrementa su badge; luego, si `estado` es `waiting_triage`, `waiting_bed` o `in_treatment`, inserta la nueva fila en la tabla destino con resaltado temporal (`table-warning`) e incrementa el contador.
- **Dashboard de Emergencias (`IndexController::getEmergenciaDashboardData`):**
  - Expone `/api/dashboard/emergencia` para alimentar `dashboard/emergencia.html.twig`: 4 KPIs (Esperando Triaje, Esperando Cama, En Atención, Altas Hoy filtrado por `altaMedica.fechaEgreso`), gráfico de distribución activa y tendencia de ingresos de los últimos 7 días.

---

## 11. Observaciones Técnicas y Limitaciones Actuales

1. **Integración parcial con Cirugía (pendiente):** `Emergencia` posee relación `OneToMany` hacia `Cirugia` (`emergenciaOrigen`), pero actualmente no existe un botón o flujo de derivación directa a quirófano dentro de `EmergenciaController` ni sus plantillas.
