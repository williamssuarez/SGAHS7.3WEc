# 🩺 Documentación de Arquitectura y Flujo del Módulo de Consultas Médicas (`SGAHS`)

> **Propósito del Documento:**  
> Fuente de referencia técnica y funcional sobre el ciclo de vida completo de una **Consulta Médica** en **SGAHS**: sus tres vías de ingreso (cita previa, triaje de emergencias o registro directo del médico), gestión en sala de espera, inicio de atención, espacio clínico de trabajo (altas, modificaciones, suspensiones y bajas según diagnóstico), finalización y hallazgos técnicos observados en el código.

---

## 📑 Tabla de Contenidos

1. [Visión General y Control de Acceso](#1-visión-general-y-control-de-acceso)
2. [Diagramas de Flujo y Estados (Mermaid)](#2-diagramas-de-flujo-y-estados-mermaid)
3. [Matriz de Archivos y Componentes Clave](#3-matriz-de-archivos-y-componentes-clave)
4. [Fase 1: Ingreso a Consulta (Orígenes y Sala de Espera)](#4-fase-1-ingreso-a-consulta-orígenes-y-sala-de-espera)
5. [Fase 2: Tablero de Jornada, Reasignación y Gestión en Espera](#5-fase-2-tablero-de-jornada-reasignación-y-gestión-en-espera)
6. [Fase 3: Inicio de la Consulta (`iniciar`)](#6-fase-3-inicio-de-la-consulta-iniciar)
7. [Fase 4: Espacio de Trabajo Clínico (`show`) — Altas, Cambios y Bajas según Diagnóstico](#7-fase-4-espacio-de-trabajo-clínico-show--altas-cambios-y-bajas-según-diagnóstico)
8. [Fase 5: Finalización y Cierre (`finalizar`)](#8-fase-5-finalización-y-cierre-finalizar)
9. [Observaciones Técnicas y Limitaciones Actuales](#9-observaciones-técnicas-y-limitaciones-actuales)

---

## 1. Visión General y Control de Acceso

El módulo de **Consultas** centraliza la atención médica ambulatoria en un tablero operativo único (`app_consulta_index`, `/consulta`) que combina la consulta en curso, la sala de espera (`PENDING`), las citas programadas del día por llegar (`EXPECTED`) y el histórico paginado en servidor (`ConsultaTableType`).

### Roles y Permisos (`config/packages/security.yaml`)

| Rol / Regla de Firewall | Alcance en el Módulo |
| :--- | :--- |
| `ROLE_DOCTOR` (`^/consulta`, `^/prescripciones`) | Acceso exclusivo a todo `ConsultaController` (`#[IsGranted('ROLE_DOCTOR')]` a nivel de clase) y a `PrescripcionesController`. Incluye `ROLE_ER_DOCTOR`, `ROLE_ANESTHESIOLOGIST`, `ROLE_SURGEON`, `ROLE_ADMIN_QUIROFANO` y `ROLE_ADMIN` por jerarquía. |
| `ROLE_INTERNAL` (`^/citas`, `^/vitales`, `^/alergias`, `^/paciente`, `^/historia/paciente`) | Permite a recepción/enfermería anunciar llegada de citas (`app_citas_checkin`, creando la `Consulta` en `PENDING`) y acceder a los sub-módulos clínicos transversales del paciente. |
| `ROLE_USER` + `#[IsGranted('ROLE_INTERNAL')]` (`^/attachment`) | `AttachmentController::consultaUpload` y `delete` exigen `ROLE_INTERNAL` explícito a nivel de método; cuando `delete` recibe `consulta_id`, exige además `ROLE_DOCTOR`, alcance sobre la consulta y estado `ACTIVE`. |

### Alcance de Visibilidad por Médico (`ConsultaRepository::applyActiveDoctorScope` y `ConsultaController::assertConsultaAccess`)

Todas las colas e históricos en `/consulta` —y las operaciones individuales sobre una ficha (`show`, `edit`, `iniciar`, `finalizar`, `cancel`, `reassign`)— filtran registros activos (`StatusRecord::getActive()`) para el `InternalProfile` vinculado al `User` autenticado:
- Si el médico posee **especialidades asociadas**, ve consultas donde `u.doctor = :doctor` **o** consultas sin médico asignado (`u.doctor IS NULL`) cuya `u.especialidad` pertenezca a sus especialidades.
- Si el médico **no tiene especialidades**, solo ve consultas donde `u.doctor = :doctor` (evitando cláusulas `IN ()` vacías en PostgreSQL).
- En endpoints individuales (`assertConsultaAccess`), `ROLE_ADMIN` tiene acceso completo sobre registros activos; un `ROLE_DOCTOR` fuera de este alcance recibe `403 AccessDeniedException` (y `404` si el `StatusRecord` está inactivo).
- Si la cuenta autenticada no tiene `InternalProfile` (`$doctorProfile === null`), el tablero muestra un aviso informativo, los conteos en `0` y la tabla histórica vacía (`1 = 0`).

---

## 2. Diagramas de Flujo y Estados (Mermaid)

### 2.1 Diagrama de Secuencia End-to-End

```mermaid
sequenceDiagram
    autonumber
    actor Recep as Recepción / Enfermería ER
    actor Medico as Médico (ROLE_DOCTOR)
    participant Web as Symfony (Citas / Emergencia / Consulta)
    participant DB as Base de Datos (Doctrine)

    Note over Recep,DB: Fase 1: Vías de Ingreso
    alt Vía A: Check-in de Cita (CitasController::checkIn)
        Recep->>Web: POST /citas/{id}/check-in (o Médico desde "Citas Hoy -> Admitir")
        Web->>DB: Cita -> CHECKED_IN + Crea Consulta (PENDING, CT_GENERAL, enlace 1:1)
        Web->>DB: Audit (RECEPTION_CHECKIN)
    else Vía B: Derivación desde Triaje ER (EmergenciaController::triageNew)
        Recep->>Web: POST /emergencia/{id}/triage (sendConsultation = true)
        Web->>DB: Crea Consulta (PENDING, CT_ESPECIALIDAD, observacion alerta)
        Web->>DB: Emergencia -> DERIVED_CONSULTATION
    else Vía C: Registro Directo del Médico (ConsultaController)
        Medico->>Web: GET/POST /consulta/new-pending (o /consulta/new-active)
        Web->>DB: Valida no duplicidad -> Crea Consulta (PENDING o ACTIVE) + Audit
    end

    Note over Medico,DB: Fase 2 & 3: Sala de Espera e Inicio
    opt Gestión en Espera (solo si estado == PENDING + assertConsultaAccess)
        Medico->>Web: Editar (/edit), Cancelar (/cancel), Derivar (/reassign) o Contingencia (/doctor/batch-reassign)
        Web->>DB: Actualiza Consulta (y Cita vinculada en reasignación) + Audit
    end
    Medico->>Web: POST /consulta/{id}/iniciar
    Web->>DB: assertConsultaAccess + estado == PENDING + paciente/médico sin otra ACTIVE
    Web->>DB: Consulta -> ACTIVE (asigna doctor si era null), fechaInicio = UTC + Audit (CONSULT_ACTIVE)
    Web-->>Medico: Redirige a GET /consulta/{id} (Espacio Clínico)

    Note over Medico,DB: Fase 4: Espacio de Trabajo Clínico (estado == ACTIVE)
    loop Según hallazgos y diagnóstico
        Medico->>Web: Registra Vitales (vinculados a Consulta)
        Medico->>Web: Agrega o Edita Enfermedades / Condiciones / Alergias / Discapacidades / Inmunizaciones
        Medico->>Web: Agrega o Edita/Suspende/Finaliza Prescripciones (+ PDF récipe)
        Medico->>Web: Sube o Elimina Adjuntos (POST /attachment/{id}?consulta_id={id})
        Web->>DB: Persiste cambios + Audit (CONSULT_*, incl. CONSULT_MEDICATION_NEW y CONSULT_FILE_DELETE)
    end

    Note over Medico,DB: Fase 5: Finalización
    Medico->>Web: POST /consulta/{id}/finalizar
    Web->>DB: assertConsultaAccess + estado == ACTIVE -> FINISHED, fechaFin = UTC
    opt Existe Cita vinculada activa
        Web->>DB: Cita -> COMPLETED
    end
    Web->>DB: Audit (CONSULT_FINISHED)
    Web-->>Medico: Redirige a /paciente/{id}
```

### 2.2 Máquina de Estados (`ConsultaEstados` y Acoplamiento con `CitasEstados`)

```mermaid
stateDiagram-v2
    direction LR

    [*] --> PENDING: Citas check-in (CT_GENERAL)\nTriaje ER (CT_ESPECIALIDAD)\nMédico /new-pending
    [*] --> ACTIVE: Médico /new-active\n(sin otra ACTIVE en paciente ni médico)

    PENDING --> ACTIVE: POST /consulta/{id}/iniciar\n(assertConsultaAccess, fechaInicio = UTC)
    PENDING --> CANCELED: GET/POST /consulta/{id}/cancel\n(assertConsultaAccess, observacion obligatoria)
    PENDING --> [*]: Reprogramación/reencolado de Cita (em->remove)\no Baja lógica ROLE_ADMIN (StatusRecord::getRemove)
    CANCELED --> [*]: Baja lógica ROLE_ADMIN\n(sin Cita ni Vitales)

    ACTIVE --> FINISHED: POST /consulta/{id}/finalizar\n(assertConsultaAccess, fechaFin = UTC, Cita -> COMPLETED)

    FINISHED --> [*]
```

---

## 3. Matriz de Archivos y Componentes Clave

| Capa | Archivo | Responsabilidad |
| :--- | :--- | :--- |
| **Entidad** | [Consulta.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Entity/Consulta.php) | Entidad central (`#[Gedmo\Loggable]`, `SoftDeletetableTrait`). Relaciona `Paciente`, `InternalProfile` (`$doctor`), `Especialidades`, `Citas` (1:1 inversa), `Vitales` (1:N), `Audit` (1:N) y `Cirugia` (1:N). |
| **Enums** | [ConsultaEstados.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Enum/ConsultaEstados.php) | `PENDING` (`pending`), `ACTIVE` (`active`), `FINISHED` (`finished`), `CANCELED` (`canceled`). |
| **Enums** | [ConsultaTipos.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Enum/ConsultaTipos.php) | `CT_GENERAL` (`atencion_general`), `CT_ESPECIALIDAD` (`atencion_especialidad`), `CT_SEGUIMIENTO` (`atencion_seguimiento`). |
| **Enums** | [AuditTipos.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Enum/AuditTipos.php) | Eventos de consulta (`CONSULT_PENDING`, `CONSULT_ACTIVE`, `CONSULT_FINISHED`, `CONSULT_CANCELED`, `CONSULT_REASSIGNED`, `APPOINTMENT_BATCH_REASSIGNED`, `CONSULT_VITALS`, `CONSULT_MEDICATION_*`, etc.). |
| **Controlador** | [ConsultaController.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Controller/ConsultaController.php) | Tablero `/consulta`, altas (`newPending`, `newActive`), reasignaciones (`reassign`, `batchReassign`, `apiDoctoresDisponibles`), guardas `assertConsultaAccess()`, ciclo (`show`, `edit`, `iniciar`, `finalizar`, `cancel`) y baja lógica `delete` (`ROLE_ADMIN`). |
| **Controladores Origen** | [CitasController.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Controller/CitasController.php), [EmergenciaController.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Controller/EmergenciaController.php) | `checkIn()` crea consulta desde cita; `triageNew()` deriva desde triaje de emergencias. |
| **Formularios** | [ConsultaPendingType.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Form/ConsultaPendingType.php), [ConsultaActiveType.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Form/ConsultaActiveType.php), [ConsultaCancelType.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Form/ConsultaCancelType.php) | Formularios de alta/edición (`tipoConsulta`, `fechaInicio` en `America/Caracas` -> `UTC`, búsqueda AJAX de `paciente`) y cancelación (`observacion` obligatoria). |
| **Repositorio y Tabla** | [ConsultaRepository.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Repository/ConsultaRepository.php), [ConsultaTableType.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/DataTable/Type/ConsultaTableType.php) | Colas vivas sin N+1 (`findQueueByStateForDoctor`), KPIs (`getSummaryCountsForDoctor`) y DataTable SSP histórico (`createDataTablesDoctorQueryBuilder`). |
| **Servicios** | [AppointmentReassignService.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Service/AppointmentReassignService.php), [AuditService.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/src/Service/AuditService.php) | Derivación individual/masiva, médicos elegibles por turno del día, limpieza en reprogramaciones y persistencia de auditoría clínica. |
| **Vistas Principales** | [index.html.twig](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/templates/consulta/index.html.twig), [show.html.twig](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/templates/consulta/show.html.twig), [_showPacienteTabsCompressed.html.twig](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/templates/consulta/_showPacienteTabsCompressed.html.twig) | Tablero unificado, ficha clínica de consulta, tarjeta del paciente y barra segmentada de 9 pestañas (`templates/consulta/tabs/*`). |
| **Sub-módulos Clínicos** | `VitalesController`, `PrescripcionesController`, `AlergiasController`, `PacienteCondicionesController`, `PacienteEnfermedadesController`, `PacienteDiscapacidadesController`, `PacienteInmunizacionesController`, `AttachmentController` | CRUD contextualizado (`newConsulta` / `editConsulta` / `consultaUpload` / `delete` con `consulta_id`) restringido a consultas en estado `ACTIVE`. |
| **Pruebas** | [ConsultaControllerTest.php](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/tests/Controller/ConsultaControllerTest.php) | Verificación de ruta de enfermedades, `assertConsultaAccess()`, rechazo de transiciones inválidas, baja lógica `delete()` y rechazo `409` en `AttachmentController::delete()`. |

---

## 4. Fase 1: Ingreso a Consulta (Orígenes y Sala de Espera)

Una `Consulta` puede nacer por **tres rutas** en el sistema:

### 4.1 Ingreso desde Cita Programada (`CitasController::checkIn`)
- **Ruta:** `POST /citas/{id}/check-in` (`app_citas_checkin`).
- **Activación:** Desde recepción (`citas/index` o `citas/show`) o directamente por el médico en el tablero `/consulta` mediante el botón **"Admitir"** de la tabla *Citas Programadas para Hoy* (`CitasRepository::findPendingExpectedAppointmentsForDoctor`, que lista citas del día en estado `EXPECTED` sin consulta vinculada).
- **Comportamiento:**
  1. Evita doble check-in verificando `$cita->getConsulta() !== null`.
  2. Cambia `Citas::$estadoCita` a `CitasEstados::CHECKED_IN`.
  3. Instancia `Consulta` con `paciente`, `especialidad` y `doctor` copiados de la cita, `fechaInicio = new \DateTime('now', new \DateTimeZone('UTC'))`, `tipoConsulta = ConsultaTipos::CT_GENERAL` y `estadoConsulta = ConsultaEstados::PENDING`.
  4. Vincula la relación 1:1 (`$cita->setConsulta($consulta)`).
  5. Registra `AuditTipos::RECEPTION_CHECKIN` en `AuditService`.

### 4.2 Ingreso por Derivación desde Triaje de Emergencias (`EmergenciaController::triageNew`)
- **Ruta:** `GET|POST /emergencia/{id}/triage` (`app_emergencia_triage_new`).
- **Activación:** En triaje (niveles de baja prioridad cuando se marca `sendConsultation`), exigiendo que la `Emergencia` tenga un `Paciente` vinculado y un médico con turno seleccionado.
- **Comportamiento:** Crea una `Consulta` en estado `ConsultaEstados::PENDING`, tipo `ConsultaTipos::CT_ESPECIALIDAD`, `fechaInicio = new \DateTime('now', new \DateTimeZone('UTC'))`, con la especialidad y doctor elegidos y una `observacion` de alerta: *"ALERTA: Paciente derivado desde triaje de Emergencias. Prioridad de atención requerida."* La `Emergencia` pasa a `EmergenciasEstados::DERIVED_CONSULTATION`.

### 4.3 Registro Directo por el Médico ("Nueva Consulta Extra")
Desde el menú desplegable **"Nueva Consulta Extra"** en `/consulta`, el médico dispone de dos rutas:

| Ruta / Método | Estado Inicial | Validaciones de Negocio | Auditoría y Redirección |
| :--- | :--- | :--- | :--- |
| `GET\|POST /consulta/new-pending`<br>(`ConsultaController::newPending`) | `PENDING` | Impide crearla si el `Paciente` ya tiene otra `Consulta` activa en estado `PENDING` (*"Este paciente ya se encuentra en la sala de espera"*). Asigna `doctor = $user->getInternalProfile()`. | `AuditTipos::CONSULT_PENDING` -> redirige a `app_consulta_index`. |
| `GET\|POST /consulta/new-active`<br>(`ConsultaController::newActive`) | `ACTIVE` | Impide crearla si el `Paciente` ya tiene una `Consulta` en `ACTIVE` **o** si el `doctor` ya tiene otra consulta en `ACTIVE` (*"finalízala primero"*). | `AuditTipos::CONSULT_ACTIVE` -> redirige directo a `app_consulta_show`. |

> **Nota sobre formularios (`ConsultaPendingType` / `ConsultaActiveType`):** Ambos exponen `tipoConsulta` (`ConsultaTipos`), `fechaInicio` (mostrada en `America/Caracas`, persistida en `UTC`) y `paciente` (select AJAX). El campo `especialidad` no forma parte de estos formularios (queda `null` en consultas creadas manualmente por el médico).

---

## 5. Fase 2: Tablero de Jornada, Reasignación y Gestión en Espera

### 5.1 Tablero Unificado (`ConsultaController::index`, `GET|POST /consulta`)
Soporta 6 vistas vía `?state=` (y mantiene redirecciones heredadas en `/consulta/pending` -> `jornada` y `/consulta/active` -> `active`):
- **Modo Vivo (`jornada`, `active`, `pending`):** Muestra KPIs del médico (`En Curso`, `Sala de Espera`, `Citas Hoy por Llegar`, `Finalizadas Hoy`), la tarjeta destacada de la consulta en progreso, las tarjetas de Sala de Espera (`PENDING`, ordenadas `ASC` por `fechaInicio` con botón **"Iniciar"** deshabilitado en UI si `counts.active > 0`) y la tabla de Citas de Hoy (`EXPECTED`).
- **Modo Histórico SSP (`finished`, `canceled`, `all`):** Renderiza `ConsultaTableType` (Omines DataTables con `ORMAdapter` y búsqueda case-insensitive en PostgreSQL sobre nombre/apellido/cédula del paciente, especialidad y observación), filtrable por atajos (*Hoy*, *Últimos 7 días*, *Últimos 30 días* por defecto, *Este mes*, *Todo* via `range=all`) o rango manual `startDate`/`endDate`.

### 5.2 Acciones Disponibles en Sala de Espera (`PENDING`)
Las operaciones individuales (`edit`, `cancel`, `reassign`) validan acceso previo con `assertConsultaAccess()`. Mientras `estadoConsulta === ConsultaEstados::PENDING`, se permiten:
1. **Edición (`GET|POST /consulta/{id}/edit`):** Reutiliza `ConsultaPendingType` (normaliza `fechaInicio` a `UTC` antes de cargar el formulario). Bloqueada si el estado no es `PENDING`.
2. **Cancelación (`GET|POST /consulta/{id}/cancel`):** Usa `ConsultaCancelType` para exigir `observacion` (motivo), cambia a `ConsultaEstados::CANCELED` y audita `AuditTipos::CONSULT_CANCELED`. Bloqueada si el estado no es `PENDING`.
3. **Derivación Individual (`POST /consulta/{id}/reassign`):** Ejecutada mediante `AppointmentReassignService::reassignConsulta()`. Solo opera en estado `PENDING`, exige médico distinto y motivo obligatorio, actualiza `Consulta::$doctor`, concatena nota trazable en `Consulta::$observacion`, sincroniza también `Citas::$doctor` y `Citas::$observaciones` si hay cita vinculada, y audita `AuditTipos::CONSULT_REASSIGNED`. La lista de candidatos proviene de `GET /consulta/api/doctores-disponibles/{id}` (`getEligibleDoctors()`), que ordena primero a los médicos con `TurnoDoctor` activo ese día.
4. **Contingencia Masiva (`POST /consulta/doctor/batch-reassign`):** Ejecutada por `AppointmentReassignService::batchReassignDoctorToday()`. Transfiere todas las consultas `PENDING` del médico origen y sus citas `EXPECTED` de hoy al médico sustituto, dejando traza en observaciones y auditoría `AuditTipos::APPOINTMENT_BATCH_REASSIGNED`. (Un `ROLE_ADMIN` puede enviar `origin_doctor_id` para actuar sobre otro médico).
5. **Desvinculación por Reprogramación de Cita:** Si desde Citas se ejecuta `AppointmentReassignService::rescheduleCitaManually()` o `returnCitaToSchedulerQueue()` sobre una cita en `CHECKED_IN` cuya `Consulta` aún está en `PENDING`, el servicio elimina físicamente esa `Consulta` (`$this->em->remove(...)`) y pone `$cita->setConsulta(null)`.
6. **Baja Lógica Administrativa (`POST /consulta/{id}`, `app_consulta_delete`):** Restringida con `#[IsGranted('ROLE_ADMIN')]` y token CSRF válido. Marca `StatusRecord::getRemove()` únicamente si la consulta está activa en `StatusRecord`, su estado es `PENDING` o `CANCELED` y no tiene `Citas` ni `Vitales` vinculados (evitando borrado físico o en cascada sobre `Citas`).

---

## 6. Fase 3: Inicio de la Consulta (`iniciar`)

- **Ruta:** `POST /consulta/{id}/iniciar` (`app_consulta_iniciar`), protegida con diálogo de confirmación Stimulus (`confirm-finalizar`).
- **Validaciones en `ConsultaController::iniciar()`:**
  1. Valida acceso (`assertConsultaAccess`: registro activo, `ROLE_ADMIN` o médico asignado / especialidad si `doctor` es `null`) y que `estadoConsulta === ConsultaEstados::PENDING`.
  2. Comprueba que el `Paciente` no tenga otra `Consulta` activa con `estadoConsulta = ACTIVE`.
  3. Comprueba que el `InternalProfile` del médico autenticado no tenga ya otra `Consulta` con `estadoConsulta = ACTIVE` (regla de atención de 1 paciente activo simultáneo por médico).
- **Efectos:**
  - Si `doctor` era `null`, asigna el `InternalProfile` del médico que inicia la atención.
  - Cambia `estadoConsulta` a `ConsultaEstados::ACTIVE`.
  - Actualiza `fechaInicio = new \DateTime('now', new \DateTimeZone('UTC'))` (marca la hora real de entrada al consultorio, reemplazando la hora de llegada a sala de espera).
  - Registra `AuditTipos::CONSULT_ACTIVE`.
  - Redirige a `app_consulta_show` (`/consulta/{id}`).

---

## 7. Fase 4: Espacio de Trabajo Clínico (`show`) — Altas, Cambios y Bajas según Diagnóstico

Al abrir `GET /consulta/{id}` (`app_consulta_show`), el médico visualiza la cabecera de contexto (estado, tipo, especialidad, cita vinculada y `observacion`), una alerta roja si `paciente.fallecido` es verdadero, la tarjeta de identidad del paciente y un contenedor de **9 pestañas clínicas** (`templates/consulta/_showPacienteTabsCompressed.html.twig`).

### Reglas Generales de Modificación Durante la Consulta
1. **No existe una entidad `Diagnostico` independiente:** El diagnóstico y la conducta médica se expresan registrando o actualizando **Enfermedades** (con tipo `Presuntivo` o `Definitivo`), **Condiciones**, **Alergias**, **Discapacidades**, **Inmunizaciones**, **Signos Vitales**, **Prescripciones** y **Documentos** en el expediente del paciente.
2. **Guarda estricta de estado `ACTIVE`:** Tanto en las plantillas Twig (`consultum.estadoConsulta.value == 'active'`) como en cada controlador satélite (`newConsulta`, `editConsulta`, `consultaUpload`), **solo se permite agregar o editar mientras la consulta está en estado `ACTIVE`**. En `PENDING`, `FINISHED` o `CANCELED` la ficha es de solo lectura.
3. **¿Cómo se "agregan" o "quitan" elementos según el diagnóstico?**
   - **Agregar:** Cada sub-módulo clínico expone su propia ruta `newConsulta` (o `consultaUpload`) que retorna luego a `app_consulta_show`.
   - **Quitar / Suspender / Resolver (baja clínica sin destruir historial):** En lugar de borrar diagnósticos o medicamentos, el sistema los **edita cambiando su estado** para preservar la trazabilidad:
     - En **Medicaciones (`Prescripciones`)**, `editConsulta` permite pasar de `ACTIVE` (*Activa*) a `SUSPENDED` (*Suspendida*, con campo *"Razón de la suspensión"*) o `FINISHED` (*Finalizada*); al dejar de estar `ACTIVE`, el registro pasa automáticamente de la tabla superior (*Prescripciones Activas*) a la inferior (*Prescripciones Inactivas*).
     - En **Condiciones (`PacienteCondiciones`)**, `editConsulta` permite cambiar `estado` de `ACTIVE` a `CHRONIC` o `RESOLVED` (habilitando `fechaFinalizada` vía Stimulus `toggle-date`).
     - En **Enfermedades (`PacienteEnfermedades`)**, `editConsulta` permite rectificar la enfermedad, cambiar `tipo` (`PRESUMPTIVE` <-> `DEFINITIVE`), marcar/desmarcar `cronica` y actualizar `notas`.
   - **Eliminación física directa:** Solo **Documentos (`Attachments`)** expone un botón de eliminar dentro de la pestaña de consulta (`POST /attachment/{id}?consulta_id={id}` vía `window.deleteFile()` en `assets/app.js`, visible cuando `estadoConsulta == 'active'`). `AttachmentController::delete()` valida `ROLE_DOCTOR`, acceso a la consulta, coincidencia de paciente y estado `ACTIVE`, registrando `AuditTipos::CONSULT_FILE_DELETE` vinculado a `$consulta` (y responde `409 Conflict` si la consulta no es válida o no está activa). Los demás sub-módulos solo tienen rutas `*_delete` fuera del contexto de consulta (en sus índices administrativos).

### Matriz Comparativa de las 9 Pestañas en `show.html.twig`

| Pestaña | Entidad y Vínculo | Qué se Agrega (Ruta) | Qué se Edita / Suspende / Quita (Ruta) | Auditoría (`AuditTipos`) y Notas |
| :--- | :--- | :--- | :--- | :--- |
| **1. Signos Vitales** | `Vitales` -> **`Consulta`** (`ManyToOne`) | `app_vitales_new_consulta`<br>(`/vitales/{id}/new-consulta`) | **No editable ni eliminable** desde la pestaña; solo se agregan nuevas tomas (tomas de esta consulta resaltadas en verde). | `CONSULT_VITALS` (con `$consulta`). Calcula IMC en UI (`imc` controller). |
| **2. Medicaciones** | `Prescripciones` -> `Paciente` | `app_prescripciones_new_consulta`<br>(`/prescripciones/{id}/new-consulta`) | `app_prescripciones_edit_consulta`<br>(`/prescripciones/{id}/edit-consulta/{consulta}`). Permite suspender (`SUSPENDED` + motivo) o finalizar (`FINISHED`), moviéndola a *Inactivas*. También permite imprimir récipe PDF (`app_prescripciones_print_prescripcion`). | Alta: `CONSULT_MEDICATION_NEW` (con `$consulta`).<br>Edición: `CONSULT_MEDICATION_EDIT` vía `persistEditionAudit` (registra diff campo por campo). |
| **3. Alergias** | `Alergias` -> `Paciente` | `app_alergias_new_consulta`<br>(`/alergias/new/consulta/{id}`) | `app_alergias_edit_consulta`<br>(`/alergias/{id}/edit/consulta/{consulta}`). Ajusta alérgeno, severidad (`min`/`mod`/`sev`), reacciones u observaciones. | `CONSULT_ALLERGY_NEW` / `CONSULT_ALLERGY_EDIT` (con `$consulta`). |
| **4. Condiciones** | `PacienteCondiciones` -> `Paciente` | `app_paciente_condiciones_new_consulta`<br>(`/paciente/condiciones/{id}/new/consulta`) | `app_paciente_condiciones_edit_consulta`<br>(`/paciente/condiciones/{id}/edit/{consulta}`). Permite cambiar estado (`ACTIVE` / `CHRONIC` / `RESOLVED`) y `fechaFinalizada`. | `CONSULT_CONDITION_NEW` / `CONSULT_CONDITION_EDIT` (con `$consulta`). |
| **5. Enfermedades** | `PacienteEnfermedades` -> `Paciente` | `app_paciente_enfermedades_new_consulta`<br>(`/paciente/enfermedades/{id}/new-consulta`) | `app_paciente_enfermedades_edit_consulta`<br>(`/paciente/enfermedades/{id}/edit-consulta/{consulta}`). Permite ajustar diagnóstico (`PRESUMPTIVE`/`DEFINITIVE`), cronicidad y notas. | `CONSULT_SICKNESS_NEW` / `CONSULT_SICKNESS_EDIT` (con `$consulta`). |
| **6. Discapacidades** | `PacienteDiscapacidades` -> `Paciente` | `app_paciente_discapacidades_new_consulta`<br>(`/paciente/discapacidades/{id}/new-consulta`) | `app_paciente_discapacidades_edit_consulta`<br>(`/paciente/discapacidades/{id}/edit/{consulta}`). Ajusta porcentaje, certificado, ayuda técnica y limitaciones. | `CONSULT_DISABILITY_NEW` / `CONSULT_DISABILITY_EDIT` (con `$consulta`). |
| **7. Inmunizaciones** | `PacienteInmunizaciones` -> `Paciente` | `app_paciente_inmunizaciones_new_consulta`<br>(`/paciente/inmunizaciones/{id}/new-consulta`) | `app_paciente_inmunizaciones_edit_consulta`<br>(`/paciente/inmunizaciones/{id}/edit/{consulta}`). Ajusta dosis, sitio, fabricante o reacciones post-vacuna. | `CONSULT_IMMUNIZATION_NEW` / `CONSULT_IMMUNIZATION_EDIT` (con `$consulta`). |
| **8. Documentos** | `Attachments` -> `Paciente` | `app_attachment_consulta_upload`<br>(`/attachment/consulta/{id}/upload`) | **Eliminación física y en BD** vía `POST /attachment/{id}?consulta_id={id}` (`app_attachment_delete` llamado por `deleteFile()`). Visor ampliado para imágenes y apertura de PDFs. | Alta: `CONSULT_FILE_NEW` (con `$consulta`).<br>Eliminación en consulta: `CONSULT_FILE_DELETE` (con `$consulta`); desde ficha de paciente: `PATIENT_FILE_DELETE`. |
| **9. Historial** | `Audit` -> `Paciente` / `Consulta` | Solo lectura | Solo lectura. Muestra dos tablas: **Historial de esta Consulta** (`paciente` + `consulta`) y **Historial Clínico Completo** (`paciente`, con enlaces a expedientes de Emergencia, Hospitalización y Cirugía finalizada). | Refleja los registros `Audit` activos ordenados por `id DESC`. |

> **Nota sobre edición de `Consulta::$observacion`:** Una vez creada o iniciada la consulta, `ConsultaController` no expone formulario para editar `Consulta::$observacion` mientras está en `ACTIVE` (solo en `PENDING` mediante `edit` o al cancelar en `cancel`).

---

## 8. Fase 5: Finalización y Cierre (`finalizar`)

- **Ruta:** `POST /consulta/{id}/finalizar` (`app_consulta_finalizar`).
- **Puntos de disparo:** Botón **"Finalizar"** en el banner de consulta en curso de `/consulta` o botón **"Finalizar Consulta"** en la cabecera de `/consulta/{id}`, ambos con confirmación previa (`confirm-finalizar`).
- **Acciones ejecutadas en `ConsultaController::finalizar()`:**
  1. Valida acceso (`assertConsultaAccess`) y exige `estadoConsulta === ConsultaEstados::ACTIVE`.
  2. Cambia `estadoConsulta` a `ConsultaEstados::FINISHED`.
  3. Asigna `fechaFin = new \DateTime('now', new \DateTimeZone('UTC'))`.
  4. Busca una `Citas` activa vinculada (`consulta = $consulta->getId()`); si existe, actualiza su estado a `CitasEstados::COMPLETED`.
  5. Persiste evento `AuditTipos::CONSULT_FINISHED` asociado al paciente y a la consulta.
  6. Ejecuta `flush()` y redirige a la ficha general del paciente (`app_paciente_show`, `/paciente/{id}`).
- **Post-cierre:** La consulta queda accesible en `/consulta?state=finished` (y `all`), su botón *"Abrir Ficha"* permite reabrir `/consulta/{id}` en modo solo lectura (ya sin botones de edición o alta en los tabs) y el médico queda habilitado para iniciar la siguiente consulta de la cola.

---

## 9. Observaciones Técnicas y Limitaciones Actuales

Durante la inspección del código fuente se identificaron los siguientes detalles de implementación relevantes:

1. **Trazabilidad en alta de prescripciones y borrado de adjuntos *(Resuelto)*:**
   - `PrescripcionesController::newConsulta()` ahora pasa `$consulta` en `persistAudit()`, y `AttachmentController::delete()` acepta `consulta_id` opcional para validar consulta `ACTIVE` y auditar `AuditTipos::CONSULT_FILE_DELETE` vinculado a `$consulta`.
2. **Guardas de estado, alcance y baja lógica *(Resuelto)*:**
   - `ConsultaController` aplica `assertConsultaAccess()` (`StatusRecord::getActive()`, `ROLE_ADMIN` o médico asignado / especialidad si `doctor` es `null`) en `reassign()`, `show()`, `edit()`, `iniciar()`, `finalizar()` y `cancel()`, valida transiciones `PENDING -> ACTIVE` y `ACTIVE -> FINISHED`, y restringe `delete()` a `ROLE_ADMIN` con baja lógica (`StatusRecord::getRemove()`) solo si la consulta está en `PENDING`/`CANCELED` sin `Citas` ni `Vitales`.
3. **Ruta y zonas horarias *(Resuelto)*:**
   - `app_paciente_enfermedades_new_consulta` usa `/paciente/enfermedades/{id}/new-consulta`, y `iniciar()`, `finalizar()`, `checkIn()` y `triageNew()` explicitan `new \DateTimeZone('UTC')`.
4. **Relaciones de entidad sin flujo UI desde Consultas y plantilla sin uso:**
   - `Consulta::$cirugias` (`Cirugia::$consultaOrigen`) y `Hospitalizaciones::$consulta` existen en el mapeo ORM, pero actualmente no existe ninguna acción ni pestaña dentro de `ConsultaController` o `templates/consulta/` para programar una cirugía u hospitalización directamente desde una consulta activa.
   - Existe el archivo [templates/consulta/_showPacienteTabs.html.twig](file:///c:/Users/pc/Documents/PhpStorm%202021/SGAHS7.3WEc/templates/consulta/_showPacienteTabs.html.twig) sin referencias en el código; `show.html.twig` incluye únicamente `_showPacienteTabsCompressed.html.twig`.
5. **Desacoplamiento parcial al cancelar consultas vs citas:**
   - `ConsultaController::cancel()` cambia la consulta a `CANCELED`, pero no modifica el estado de la `Citas` vinculada (`CHECKED_IN`) si existiera. A la inversa, `CitasController::cancel()` marca la cita como `CANCELED` sin cancelar una `Consulta` que ya estuviera vinculada.
