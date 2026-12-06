# Guía Rápida de Despliegue Piloto (`prod` con Docker)

Checklist copy-paste para instalar **SGAHS 7.3** en la máquina del departamento de informática (acceso por IP en red local, sin instalar PHP, Composer, Node ni PostgreSQL).

---

## 0. Instalar Docker (si la máquina no lo tiene)

- **Windows 10/11 (64 bits, build >= 19041):** Instalar **Docker Desktop** (con WSL 2 habilitado).
- **Ubuntu / Debian (solo terminal, más ligero):**
  ```bash
  curl -fsSL https://get.docker.com | sh
  sudo usermod -aG docker $USER
  newgrp docker
  docker compose version
  ```

---

## 1. Clonar el proyecto

```bash
git clone <URL_DEL_REPO>
cd SGAHS7.3WEc
```

---

## 2. Montar el respaldo de base de datos inicial *(antes del primer arranque)*

Copia tu archivo `.sql` más reciente (ej. `backup_2026-12-06_05-05-51.sql`) dentro de `var/backups/`.  
Si `database_data` está vacío, PostgreSQL restaurará automáticamente el `.sql` más reciente al arrancar.

- **En Linux:**
  ```bash
  mkdir -p var/backups
  cp /ruta/al/backup_mas_reciente.sql var/backups/
  ```
- **En Windows (PowerShell):**
  ```powershell
  New-Item -ItemType Directory -Force -Path var\backups | Out-Null
  Copy-Item "D:\ruta\al\backup_mas_reciente.sql" -Destination "var\backups\"
  ```

---

## 3. Ajustar `.env` en la máquina destino

> [!WARNING]
> **NO copies `DATABASE_URL` ni `MAILER_DSN` del `.env.local` de tu laptop** (apuntan a `127.0.0.1` y romperían la red interna Docker). Usa los valores de abajo.

Edita `.env` (o agrega/actualiza estas líneas al final de `.env` para que `docker compose up -d` las tome directo):

```dotenv
# Cambiar por la IP real de la máquina (ej. http://192.168.1.50)
DEFAULT_URI=http://192.168.1.50

# Cambiar a 8080 solo si el puerto 80 ya está ocupado en esa PC
APP_PORT=80

# En false permite entrar sin internet o sin autorizar la IP en Google reCAPTCHA
RECAPTCHA3_ENABLED=false
RECAPTCHA3_KEY=disabled
RECAPTCHA3_SECRET=disabled

# Red interna Docker (no usar 127.0.0.1 aquí)
MAILER_DSN=smtp://mailpit:1025
```

> [!IMPORTANT]
> **Antes de pasar a Producción Real:** Cambia `APP_SECRET`, `POSTGRES_PASSWORD` y `MERCURE_JWT_SECRET` por valores seguros, pon claves reales en `RECAPTCHA3_KEY` / `RECAPTCHA3_SECRET` y vuelve a activar `RECAPTCHA3_ENABLED=true`.

---

## 4. Construir y levantar todo el sistema (`prod`)

*(Requiere internet temporalmente la primera vez para bajar imágenes y paquetes).*

```bash
docker compose up -d --build
```

Verifica que los contenedores estén corriendo y saludables (`database`, `mercure`, `php` en `healthy`):

```bash
docker compose ps
```

*(Solo si arrancaste **sin** archivo `.sql` en `var/backups/`, inicializa los estados base de la BD una vez):*
```bash
docker compose exec -u www-data php php bin/console app:create-statusrecord
```

---

## 5. Abrir el puerto en el Firewall (para acceder desde otras PCs)

- **Windows (PowerShell como Administrador):**
  ```powershell
  New-NetFirewallRule -DisplayName "SGAHS HTTP 80" -Direction Inbound -LocalPort 80 -Protocol TCP -Action Allow
  ```
  *(Si usaste `APP_PORT=8080`, cambia `80` por `8080`).*

- **Linux (Ubuntu con UFW):**
  ```bash
  sudo ufw allow 80/tcp
  ```

### Probar en el navegador
- En la misma máquina: `http://localhost`
- Desde otra PC del área: `http://<IP-DE-LA-MAQUINA>`

---

## 6. Comandos rápidos de mantenimiento en sitio

```bash
# Ejecutar agendamiento de citas manualmente
docker compose exec -u www-data php php bin/console app:schedule-appointments

# Generar respaldo manual desde consola
docker compose exec -u www-data php php bin/console app:database:backup

# Ver logs de errores PHP/Symfony en tiempo real
docker compose logs -f php

# Aplicar cambios si editaste .env (ej. cambiar RECAPTCHA3_ENABLED)
docker compose up -d

# Detener todo sin borrar la base de datos ni archivos subidos
docker compose down
```
