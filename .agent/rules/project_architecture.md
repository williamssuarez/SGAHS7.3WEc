# Reglas de Arquitectura del Proyecto: SGAHS (Symfony 7.3)

Este documento define las directrices técnicas para el desarrollo en **SGAHS**. Todo plan, auditoría o implementación debe adherirse estrictamente a estas reglas.

---

## 1. Stack Tecnológico y Entorno Local
- **Lenguaje y Framework:** PHP `>= 8.2`, Symfony `7.3.*` (estructura estándar Symfony Flex).
- **Base de Datos:** PostgreSQL (contenedor Docker local gestionado con `compose.yaml`), Doctrine ORM `^3.6` y extensiones Gedmo (`Loggable`, `Timestampable`).
- **Frontend y Bundler:** Twig, Webpack Encore (`npm run dev`), Sass, Bootstrap `5.3.8`, Hotwired Stimulus `^3.0.0`.
- **Entorno de Ejecución (100% Local):**
  - Servidor web local: `http://127.0.0.1:8000` / `https://127.0.0.1:8000` (`symfony server:start`).
  - Logs de desarrollo: archivo local `var/log/dev.log`.
  - **CLI en Windows:** Ejecutar comandos `php bin/console` (y `validate_local.ps1`) de forma **secuencial**, nunca en paralelo, para evitar bloqueos de archivos al regenerar `var/cache/dev/`.
  - **Seguridad:** Prohibido hardcodear contraseñas o credenciales de prueba en archivos del repositorio, reglas o scripts. El formulario `/login` cuenta con Google reCAPTCHA y `login_throttling` (máx. 4 intentos).

---

## 2. Convenciones de Backend (Symfony 7.3)
1. **Estructura de Directorios:**
   - Controladores en `src/Controller/` (extienden `Symfony\Bundle\FrameworkBundle\Controller\AbstractController`).
   - Entidades en `src/Entity/` y Repositorios en `src/Repository/` (extienden `ServiceEntityRepository`).
   - Servicios de negocio en `src/Service/`, Formularios en `src/Form/`, Seguridad/Voters en `src/Security/`.
   - Vistas en `templates/` y assets fuente en `assets/`.
2. **Inyección de Dependencias y Configuración:**
   - **Autowiring y Autoconfigure ACTIVOS** por defecto en `config/services.yaml`. No registrar servicios manualmente salvo que requieran parámetros escalares específicos o tags especiales.
   - Usar atributos nativos de PHP 8 (`#[Route]`, `#[ORM\Entity]`, `#[IsGranted]`, `#[Gedmo\Loggable]`) en lugar de anotaciones en docblocks o archivos YAML de rutas.
3. **Entidades, Borrado Lógico y Auditoría:**
   - Respetar el uso de `SoftDeletetableTrait` en entidades clínicas/maestras y el versionado `#[Gedmo\Versioned]` donde ya esté establecido.
4. **Modelo de Seguridad y Roles (`ROLES.md` y `config/packages/security.yaml`):**
   - **Roles Base:** `ROLE_EXTERNAL` (Pacientes) y `ROLE_INTERNAL` (Personal del hospital).
   - **Roles de Cargo (Staff):** `ROLE_RECEPTIONIST`, `ROLE_NURSE`, `ROLE_DOCTOR`.
   - **Roles de Módulo:** `ROLE_ER` (Emergencias), `ROLE_OR` (Quirófano), `ROLE_HOSPITALIZATION` (Hospitalización).
   - **Roles Compuestos y Admin:** `ROLE_ER_NURSE`, `ROLE_ER_DOCTOR`, `ROLE_ANESTHESIOLOGIST`, `ROLE_SURGEON`, `ROLE_ADMIN_QUIROFANO`, `ROLE_ADMIN`.
5. **Integridad de Fechas, Rendimiento y Nulos:**
   - **Zonas horarias y rangos:** Resolver todo filtro o cálculo de fechas de negocio en `new \DateTimeZone('America/Caracas')` (`00:00:00`..`23:59:59`, swap si `start > end`). En Twig, usar `'h:i A'` o `'H:i'` (**prohibido** `'H:i A'`).
   - **Cero cargas masivas ni N+1:** Prohibido cargar tablas crecientes (`User`, `Paciente`) completas en `<select>` o hidratar listados sin límite para PDF; usar `.ajaxSrchSelect` (`LIMIT 20`) y `COUNT()` previo a `Dompdf`.
   - **Defensivo ante nulos y cuentas inactivas:** Proteger relaciones opcionales (`?->` / `if`) y consultar autores históricos (`AppExtension`, auditoría) sin excluir cuentas inactivas/bloqueadas, usando caché escalar por petición.

---

## 3. Arquitectura Visual Híbrida (`STACK_VISUAL.md`)
El proyecto unifica progresivamente su interfaz bajo el sistema de diseño Apple encapsulado dentro de la estructura base:
1. **Cascarón Base y Vistas Heredadas (`ROLE_INTERNAL`):**
   - AdminLTE 4 + Bootstrap 5 (`templates/base.html.twig`) provee la barra lateral y cabecera global para formularios densos aún no migrados.
   - En tablas inicializadas con DataTables (`.dtHere` / `.dtHereServer`), **PROHIBIDO** agregar filas `<tr><td colspan="...">` en `{% else %}` de Twig (causa `DataTables warning tn/4`).
2. **Estándar Apple Design (`ROLE_EXTERNAL` y Módulos Internos Nuevos o Modernizados):**
   - **MANDATO OBLIGATORIO:** Toda vista de `ROLE_EXTERNAL` (`/my_profile`), toda vista nueva y toda modernización/intervención visual sobre vistas `ROLE_INTERNAL` (Hospitalizaciones, Consultas/Citas, Emergencias, Quirófano/Cirugía, Inventario Lotes, Auditoría, Dashboards, Usuarios) debe implementar `.agent/skills/apple-design/SKILL.md` y `STACK_VISUAL.md` (física `motion` en `apple_spring_controller.js`, `@formkit/auto-animate` en `auto_animate_controller.js`, `apple_segmented_controller.js`, KPIs, pills y soporte completo Dark Mode).
   - **Encapsulación Estricta:** Todo estilo SCSS Apple reside en `assets/styles/patient_portal_apple.scss` bajo `.apple-portal-container` (`.apple-table-card`, `.apple-form-card`, `.apple-detail-surface`) sin sobrescribir clases globales de Bootstrap ni romper AdminLTE.
   - **Táctil vs Ratón:** Filtrar arrastres con `if (e.pointerType !== 'mouse') return;` y respetar `prefers-reduced-motion`.

---

## 4. Filosofía de Código y Validación Local
1. **Modo Ponytail (YAGNI):** Resolver cada tarea con el cambio más pequeño y completo posible, reutilizando los servicios, controladores Stimulus y componentes ya presentes en el repositorio.
   - Si solo se necesita pasar contexto a una acción existente (p. ej. `consulta_id` hacia un endpoint compartido), preferir un parámetro en `path(...)` desde Twig antes que modificar helpers compartidos en `assets/app.js` (en `dev`, Encore no versiona nombres de archivo y las sesiones activas pueden conservar caché del JS anterior).
   - Si el cambio resuelve limitaciones documentadas en guías de arquitectura raíz (`CONSULTAS.md`, `EMERGENCIAS.md`, `CITAS_PROCESO.md`), actualizar en el mismo ciclo las secciones, diagramas y matrices afectadas junto con la sección de limitaciones.
2. **Validación Local Determinista (`.ai/scripts/validate_local.ps1`):**
   - Valida sintaxis de plantillas modificadas (`php bin/console lint:twig`), configuración (`php bin/console lint:yaml`), contenedor DI (`php bin/console lint:container`) y compila Webpack Encore (`npm run dev`) únicamente si se modificaron archivos en `assets/`.
   - Si hay cambios de esquema en entidades Doctrine, aplica `php bin/console doctrine:schema:update --force` (o migraciones) en la base de datos local.
