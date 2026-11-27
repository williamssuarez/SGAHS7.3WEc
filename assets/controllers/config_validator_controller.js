import { Controller } from '@hotwired/stimulus';
import $ from 'jquery';

export default class extends Controller {
    static targets = [
        'especialidad', 'duracionCita', 'tieneTiempoReceso', 'tiempoReceso', 'maxPacientesDia',
        'feedbackContainer', 'feedbackIcon', 'feedbackText',
        'simulatorBadge', 'simulatorMeta', 'simulatorDays',
        'conflictNotice', 'conflictText', 'conflictLink'
    ];
    static values = {
        apiUrl: String,
        excludeId: Number
    };

    connect() {
        this.requestSeq = 0;
        this.abortController = null;
        this.debounceTimer = null;

        // Select2 dispara eventos jQuery sin propagación DOM nativa
        if (typeof $ !== 'undefined') {
            $(this.element).find('select').on('change.configValidator', () => {
                this.scheduleCalculate(0);
            });
        }

        this.calculate();
    }

    disconnect() {
        clearTimeout(this.debounceTimer);
        this.abortController?.abort();
        if (typeof $ !== 'undefined') {
            $(this.element).find('select').off('.configValidator');
        }
    }

    onInputChanged() {
        // Limpiar estado de invalidez en vivo en cuanto el usuario corrige sin anunciar errores prematuros
        this.clearNumericInvalidIfResolved(this.hasMaxPacientesDiaTarget ? this.maxPacientesDiaTarget : null, true);
        this.clearNumericInvalidIfResolved(this.hasDuracionCitaTarget ? this.duracionCitaTarget : null, true);
        this.clearNumericInvalidIfResolved(this.hasTiempoRecesoTarget ? this.tiempoRecesoTarget : null, this.isRecesoEnabled());
        this.scheduleCalculate(180);
    }

    onInputBlur(event) {
        const input = event.currentTarget;
        const requiresPositive = input === (this.hasTiempoRecesoTarget ? this.tiempoRecesoTarget : null)
            ? this.isRecesoEnabled()
            : true;

        this.validateNumericOnBlur(input, requiresPositive);
        this.scheduleCalculate(0);
    }

    onRecesoToggle() {
        if (!this.isRecesoEnabled() && this.hasTiempoRecesoTarget) {
            this.tiempoRecesoTarget.removeAttribute('aria-invalid');
        }
        this.scheduleCalculate(0);
    }

    scheduleCalculate(delayMs = 150) {
        clearTimeout(this.debounceTimer);
        if (delayMs <= 0) {
            this.calculate();
            return;
        }
        this.debounceTimer = setTimeout(() => {
            this.calculate();
        }, delayMs);
    }

    isRecesoEnabled() {
        return this.hasTieneTiempoRecesoTarget && Boolean(this.tieneTiempoRecesoTarget.checked);
    }

    parseIntOrNull(target) {
        if (!target) return null;
        const raw = String(target.value ?? '').trim();
        if (!raw) return null;
        const parsed = Number.parseInt(raw, 10);
        return Number.isFinite(parsed) ? parsed : null;
    }

    validateNumericOnBlur(input, shouldBePositive) {
        if (!input || !shouldBePositive) {
            input?.removeAttribute('aria-invalid');
            return;
        }

        const raw = String(input.value ?? '').trim();
        if (!raw) {
            // Dejar validación de campo vacío requerido al intento de envío o servidor si aún no escribe
            input.removeAttribute('aria-invalid');
            return;
        }

        const num = Number.parseInt(raw, 10);
        if (!Number.isFinite(num) || num < 1) {
            input.setAttribute('aria-invalid', 'true');
        } else {
            input.removeAttribute('aria-invalid');
        }
    }

    clearNumericInvalidIfResolved(input, shouldBePositive) {
        if (!input || input.getAttribute('aria-invalid') !== 'true') return;
        if (!shouldBePositive) {
            input.removeAttribute('aria-invalid');
            return;
        }
        const num = this.parseIntOrNull(input);
        if (num !== null && num >= 1) {
            input.removeAttribute('aria-invalid');
        }
    }

    async calculate() {
        const especialidad = this.hasEspecialidadTarget ? String(this.especialidadTarget.value || '').trim() : '';
        const duracionCita = this.parseIntOrNull(this.hasDuracionCitaTarget ? this.duracionCitaTarget : null);
        const maxPacientesDia = this.parseIntOrNull(this.hasMaxPacientesDiaTarget ? this.maxPacientesDiaTarget : null);
        const tieneTiempoReceso = this.isRecesoEnabled();
        const tiempoReceso = tieneTiempoReceso
            ? Math.max(0, this.parseIntOrNull(this.hasTiempoRecesoTarget ? this.tiempoRecesoTarget : null) ?? 0)
            : 0;

        if (!especialidad) {
            this.renderEmptySpecialty();
            return;
        }

        const currentSeq = ++this.requestSeq;
        this.abortController?.abort();
        this.abortController = new AbortController();

        const payload = {
            especialidad,
            duracionCita: duracionCita ?? 0,
            tieneTiempoReceso,
            tiempoReceso,
            maxPacientesDia: maxPacientesDia ?? 0,
            excludeId: this.hasExcludeIdValue ? this.excludeIdValue : null
        };

        try {
            const response = await fetch(this.apiUrlValue, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: JSON.stringify(payload),
                signal: this.abortController.signal
            });

            if (currentSeq !== this.requestSeq) return;

            if (!response.ok) {
                this.showFeedback('Ocurrió un error al consultar la cobertura de turnos en el servidor.', 'danger');
                return;
            }

            const data = await response.json();
            if (!data.hasSpecialty) {
                if (data.status === 'error') {
                    this.showFeedback(data.message || 'Especialidad inválida.', 'danger');
                } else {
                    this.renderEmptySpecialty();
                }
                return;
            }

            this.renderSimulatorData(data);
        } catch (error) {
            if (error.name === 'AbortError' || currentSeq !== this.requestSeq) return;
            console.error('Error validating capacity:', error);
            this.showFeedback('Error de conexión al comprobar la capacidad de turnos.', 'danger');
        }
    }

    renderEmptySpecialty() {
        this.hideFeedback();
        this.hideConflictNotice();

        if (this.hasSimulatorBadgeTarget) {
            this.simulatorBadgeTarget.textContent = 'Sin seleccionar';
            this.simulatorBadgeTarget.className = 'apple-role-pill text-bg-secondary apple-tabular-nums';
        }
        if (this.hasSimulatorMetaTarget) {
            this.simulatorMetaTarget.textContent = '';
            const span = document.createElement('span');
            span.textContent = 'Selecciona una especialidad para ver los médicos activos y su disponibilidad semanal (L–D).';
            this.simulatorMetaTarget.appendChild(span);
        }
        if (this.hasSimulatorDaysTarget) {
            this.simulatorDaysTarget.textContent = '';
        }
    }

    renderSimulatorData(data) {
        const cov = data.coverage || {};
        const turnosCount = Number(cov.turnosCount || 0);
        const doctorsCount = Number(cov.doctorsCount || 0);
        const days = Array.isArray(cov.days) ? cov.days : [];

        // 1. Píldora resumen en encabezado del simulador
        if (this.hasSimulatorBadgeTarget) {
            if (turnosCount > 0) {
                const docWord = doctorsCount === 1 ? 'médico' : 'médicos';
                const turnWord = turnosCount === 1 ? 'turno' : 'turnos';
                this.simulatorBadgeTarget.textContent = `${doctorsCount} ${docWord} · ${turnosCount} ${turnWord}`;
                this.simulatorBadgeTarget.className = 'apple-role-pill text-bg-primary apple-tabular-nums';
            } else {
                this.simulatorBadgeTarget.textContent = '0 turnos activos';
                this.simulatorBadgeTarget.className = 'apple-role-pill text-bg-warning apple-tabular-nums';
            }
        }

        // 2. Meta de médicos y enlace rápido si no hay turnos activos
        if (this.hasSimulatorMetaTarget) {
            this.simulatorMetaTarget.textContent = '';

            if (turnosCount > 0) {
                const names = Array.isArray(cov.doctorNames) ? cov.doctorNames : [];
                const preview = names.slice(0, 3).join(', ') + (names.length > 3 ? ` y ${names.length - 3} más` : '');
                const peak = Number(cov.maxCapacity || 0);
                const weekly = Number(cov.weeklyCapacity || 0);

                const p = document.createElement('span');
                p.textContent = peak > 0
                    ? `Pico físico: ${peak} cupos/día (${weekly} cupos/semana)`
                    : 'Turnos detectados — completa duración y cupo diario para estimar cupos por día';
                this.simulatorMetaTarget.appendChild(p);

                if (preview) {
                    const docs = document.createElement('span');
                    docs.className = 'text-secondary';
                    docs.textContent = ` · Médicos: ${preview}`;
                    this.simulatorMetaTarget.appendChild(docs);
                }
            } else {
                const msg = document.createElement('span');
                msg.textContent = 'Sin agenda médica activa en esta especialidad. ';
                this.simulatorMetaTarget.appendChild(msg);

                if (data.turnosNewUrl && /^\/[a-zA-Z0-9/_-]+$/.test(data.turnosNewUrl)) {
                    const link = document.createElement('a');
                    link.href = data.turnosNewUrl;
                    link.className = 'link-primary fw-semibold text-decoration-none';
                    link.textContent = 'Programar primer turno';
                    this.simulatorMetaTarget.appendChild(link);
                }
            }
        }

        // 3. Tira semanal L-D (construida exclusivamente con createElement/textContent)
        if (this.hasSimulatorDaysTarget) {
            this.simulatorDaysTarget.textContent = '';

            days.forEach((dayInfo) => {
                const pill = document.createElement('div');
                const dayTurnos = Number(dayInfo.turnos || 0);
                const isCovered = dayTurnos > 0;
                pill.className = `apple-config-day-pill ${isCovered ? 'is-covered' : 'is-empty'}`;

                const slotsLabel = dayInfo.maxSlots !== null && dayInfo.maxSlots !== undefined
                    ? `${dayInfo.maxSlots} cup.`
                    : (isCovered ? `${dayTurnos} t.` : '—');

                const tooltipSlots = dayInfo.maxSlots !== null && dayInfo.maxSlots !== undefined
                    ? ` · ${dayInfo.maxSlots} cupos teóricos`
                    : '';
                pill.title = isCovered
                    ? `${dayInfo.label}: ${dayTurnos} turno(s) · ${dayInfo.doctorsCount} médico(s)${tooltipSlots}`
                    : `${dayInfo.label}: sin turnos activos`;

                const nameEl = document.createElement('span');
                nameEl.className = 'apple-config-day-pill__name';
                nameEl.textContent = dayInfo.shortLabel || '';

                const valEl = document.createElement('span');
                valEl.className = 'apple-config-day-pill__val apple-tabular-nums';
                valEl.textContent = slotsLabel;

                pill.appendChild(nameEl);
                pill.appendChild(valEl);
                this.simulatorDaysTarget.appendChild(pill);
            });
        }

        // 4. Aviso preventivo si ya existe otra configuración activa para esta especialidad
        if (data.activeConflictConfig) {
            this.showConflictNotice(data.activeConflictConfig);
        } else {
            this.hideConflictNotice();
        }

        // 5. Alerta principal de simulación
        const statusToAlert = {
            balanced: 'success',
            exceeds: 'warning',
            no_shifts: 'warning',
            info: 'info',
            error: 'danger'
        };
        const alertType = statusToAlert[data.status] || 'info';
        if (data.message) {
            this.showFeedback(data.message, alertType);
        } else {
            this.hideFeedback();
        }
    }

    showConflictNotice(conflict) {
        if (!this.hasConflictNoticeTarget || !this.hasConflictTextTarget) return;
        this.conflictNoticeTarget.classList.remove('d-none');
        this.conflictTextTarget.textContent = `Ya existe una configuración activa (#${conflict.id}: ${conflict.maxPacientesDia} pac/día · ${conflict.duracionCita} min) para esta especialidad. Si guardas una nueva regla se creará como borrador inactivo hasta desactivar la anterior. `;
        if (this.hasConflictLinkTarget && conflict.editUrl && /^\/[a-zA-Z0-9/_-]+$/.test(conflict.editUrl)) {
            this.conflictLinkTarget.href = conflict.editUrl;
            this.conflictLinkTarget.classList.remove('d-none');
        }
    }

    hideConflictNotice() {
        if (this.hasConflictNoticeTarget) {
            this.conflictNoticeTarget.classList.add('d-none');
        }
    }

    showFeedback(message, type) {
        if (!this.hasFeedbackContainerTarget || !this.hasFeedbackTextTarget) return;

        const container = this.feedbackContainerTarget;
        container.classList.remove('d-none', 'apple-alert-success', 'apple-alert-danger', 'apple-alert-warning', 'apple-alert-info');
        container.classList.add(`apple-alert-${type}`);

        if (this.hasFeedbackIconTarget) {
            const iconMap = {
                success: 'bi-check-circle-fill',
                danger: 'bi-exclamation-octagon-fill',
                warning: 'bi-exclamation-triangle-fill',
                info: 'bi-info-circle-fill'
            };
            this.feedbackIconTarget.className = `bi ${iconMap[type] || 'bi-info-circle-fill'}`;
        }

        this.feedbackTextTarget.textContent = message;
    }

    hideFeedback() {
        if (this.hasFeedbackContainerTarget) {
            this.feedbackContainerTarget.classList.add('d-none');
        }
    }
}
