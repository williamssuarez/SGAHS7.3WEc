# SGAHS (Aun en desarrollo)
Una herramienta digital web para llevar el control de distintos procesos críticos de una clínica u hospital. Este proyecto fue realizado en el framework Symfony.

Vista Previa
<img src="Preview.png">
- Para más información del framework, click en este enlace: [Documentacion Symfony](https://symfony.com/doc)

## Procesos
### - Gestion de Citas Médicas (Completado)
Externamente, solo se permitirá la gestión de citas propias, incluyendo solicitud de la cita (si se permite, anexar ciertos archivos PDF, DICOM, JPG), cancelación y consultas de citas anteriores, Internamente se permitirá la configuración de los horarios de atención, consultorios disponibles, cupos disponibles, prioridad de asignación de cita (con base en la edad del paciente), consulta de citas pendientes para fechas específicas y permitir marcar las citas como asistidas.

### - Creación y gestión de historias clínicas (Completado)
Internamente, se permitirá el registro de pacientes, creación de la historia medica del paciente, continuación de la historia médica, consulta de la historia médica. Adicionalmente se permitirá la asociación automática de usuarios registrados con pacientes existente y viceversa.

### - Gestión de eventos de emergencia (En Desarrollo)
Se permitirá el registrar nuevas emergencias (paciente, situación, hora de entrada, hora de registro, tratamiento realizado, clasificación de la emergencia, prioridad, estado actual, observaciones) y una vez registrada se permitirá anexar entradas posteriores sobre el desarrollo de la emergencia con el fin de permitir monitorear en tiempo real, adicionalmente si el paciente de la emergencia no está registrado, se permitirá el registro y se le creara automáticamente una historia medica asociando la emergencia como primera entrada, de ser necesario también permitirá asociar la emergencia a una entrada de quirófano.

### - Gestión visitas institucionales (En Desarrollo)
Internamente se permitirá configurar los horarios de visitas, pacientes a los cuales se les permite visitar, número máximo de visitas por paciente, restricciones de visitas por paciente, registro de visitas realizadas a un paciente en específico (datos del visitante, motivo, hora de entrada y salida).

### - Gestión y organización del Quirófano (En Desarrollo)
Este proceso permitirá administrar toda la gestión del quirófano, desde la planificación de entradas, salidas, preoperatorios necesarios antes de iniciar, procedimientos a realizar, doctores permitidos, insumos necesarios, paciente a operar, monitoreo del paciente después del quirófano, y cierre del procedimiento. Todo esto también será agregado automáticamente a la historia médica del paciente.

## Seguridad y Roles
1. <strong>Jefe de Institución:</strong> Acceso a todos los módulos del sistema, incluyendo auditoria, gestión de cuentas de usuarios internos y externos, respaldo de base de datos, restauración de base de datos.
2. <strong>Administrador de Sistema:</strong> Acceso a configuraciones necesarias del sistema como configuración de citas, horarios de visititas, entre otros. También disponen de acceso a la auditoria del sistema, gestión de cuentas de usuarios internas, gestión de cuentas de usuarios externas, respaldo y restauración de la base de datos. Sin embargo, no cuentan con acceso a las historias médicas, ni a información del módulo de quirófano, ni al módulo de emergencias, ni validación de citas.
3. <strong>Doctor:</strong> Acceso completo a historias medicas de los pacientes, control de visitas, consulta y validación de citas, gestión de quirófano y gestión de emergencias, pero no cuenta con acceso a configuraciones de citas, horarios de visitas, auditoria, gestión de usuarios ni respaldo o restauración de la base de datos.
4. <strong>Receptor:</strong> Solo tiene acceso a consulta de historias médicas y continuación de las mismas, registro y continuación de emergencias, consulta de quirófano y continuación de monitoreo de entradas.
5. <strong>Paciente:</strong> Autogestión de información personal

## Despliegue Rápido con Docker (Recomendado — Sin instalar PHP, Composer ni Node)

Solo necesitas **Docker** (Docker Desktop en Windows o Docker Engine + Compose en Linux). Todas las dependencias PHP, JS, Nginx, PostgreSQL 16, Mercure y Mailpit corren en contenedores.

### 1. Modo Producción / Prueba Piloto (Cardiológico / Red LAN)

1. Clona el repositorio y entra al directorio del proyecto:
   ```bash
   git clone <URL_DEL_REPO>
   cd SGAHS7.3WEc
   ```
2. *(Opcional — Carga inicial de datos)* Si la base de datos parte desde cero y quieres iniciar con tu respaldo más reciente, copia tu archivo `.sql` (ej. `backup_XXXX.sql`) dentro de `var/backups/`. Al levantar PostgreSQL por primera vez con el volumen vacío, restaurará automáticamente el `.sql` más reciente de esa carpeta.
3. *(Opcional)* Crea `.env.local` desde `.env.prod.example` si necesitas cambiar puerto, secretos, `DEFAULT_URI` (IP de la máquina) o desactivar reCAPTCHA:
   ```bash
   cp .env.prod.example .env.local
   ```
   - **Desactivar/activar reCAPTCHA en 1 línea:** cambia `RECAPTCHA3_ENABLED=false` (o `true`) en `.env` o `.env.local` y aplica con `docker compose up -d`.
   - **IMPORTANTE antes de pasar a Producción Real:** Los valores por defecto (`RECAPTCHA3_KEY=disabled`, `RECAPTCHA3_SECRET=disabled`, `APP_SECRET`, `POSTGRES_PASSWORD` y `MERCURE_JWT_SECRET` de desarrollo) son **solo para pruebas piloto**. Antes de abrir el sistema a producción real debes configurar claves reales en `.env.local`, regenerar los secretos y volver a poner `RECAPTCHA3_ENABLED=true`.
4. Construye y levanta todo el stack en modo **`prod`** (OPcache + preload + assets compilados + Nginx en puerto `80`):
   ```bash
   docker compose up -d --build
   ```
5. Abre en el navegador:
   - En la misma máquina: `http://localhost` (o `http://localhost:<APP_PORT>` si cambiaste `APP_PORT`).
   - Desde otra PC de la red local: `http://<IP-DE-LA-MAQUINA>` (asegura que el firewall permita el puerto `80`).

### 2. Modo Desarrollo 100% Dockerizado (Cualquier PC nueva)

Levanta PHP 8.2 en `dev`, Composer, Node (`encore dev --watch`), Nginx (`8080`), PostgreSQL (`57403`), Mercure y Mailpit con el código montado en vivo:
```bash
docker compose -f compose.dev.yaml up -d
```
- Aplicación: `http://localhost:8080`
- Mailpit (correos de prueba): `http://localhost:8025`
- Ejecutar comandos dentro del contenedor (sin instalar nada en el host):
  ```bash
  docker compose -f compose.dev.yaml exec php php bin/console cache:clear
  docker compose -f compose.dev.yaml exec php composer install
  docker compose -f compose.dev.yaml exec node npm install
  ```

### 3. Modo Desarrollo Híbrido (Laptop actual con PHP/Node local en Windows)

Si prefieres seguir corriendo `symfony server:start` y `npm run dev` en Windows y usar Docker solo para la infraestructura:
```bash
docker compose -f compose.dev.yaml up -d database mercure mailpit
```
*(La base de datos sigue expuesta en `127.0.0.1:57403` igual que antes).*

### 4. Alternar rápidamente entre Dev y Prod

Ambos modos comparten el mismo volumen de base de datos (`database_data`):
```bash
# Pasar de Dev a Prod
docker compose -f compose.dev.yaml down
docker compose up -d --build

# Pasar de Prod a Dev
docker compose down
docker compose -f compose.dev.yaml up -d
```

---

## Requerimientos (Solo para instalación manual / XAMPP sin Docker)
1. Debe tener PHP >= 8.2 (Symfony 7.3 lo requiere)
2. Debe tener Composer instalado (Para instalar los paquetes y librerias necesarias)
3. Debe tener Docker instalado (Para correr la base de datos, Docker Desktop también sirve)
4. Debe tener Node instalado (Para instalar los paquetes de JS)

Si tiene los requerimientos, clone el repositorio, abra la consola, navegue hasta el directorio del proyecto y ejecute lo siguiente en la consola

### Instale las Librerias
Instalar librerias:
```bash
composer install
```
Instalar librerias js:
```bash
npm install
```
Instalar cloudflared para tunel https:
```bash
winget install --id Cloudflare.cloudflared
```

Instalar y crear contenedor de Docker:
```bash
docker compose up -d
```

### Instale la base de datos
Crear Base de datos (si el contenedor de docker esta corriendo)
```bash
php bin/console doctrine:database:create
```
Subir tablas
```bash
php bin/console doctrine:schema:update --dump-sql --force
```

### Inicie el Proyecto
Compile los js
```bash
npm run dev
```
Inicie el servidor local
```bash
symfony server:start 
```
Inicie el tunel
```bash
cloudflared tunnel --url http://127.0.0.1:8000
```

Para iniciar el servicio de correos de prueba (opcional)
```bash
php bin/console messenger:stop-workers
php bin/console messenger:consume async -vv
```

Ahora abra Goocle Cloud Console, dirijase a APIs y Servicios -> Credenciales, click en el Client ID
y agregue la nueva URI, ejemplo: https://random-words-here.trycloudflare.com/connect/google/check

Navegue hasta el servidor local en [https://127.0.0.1:8000/login](https://127.0.0.1:8000/login)
