// assets/controllers/cirugia_ver_live_controller.js
import { Controller } from '@hotwired/stimulus';
import $ from 'jquery';
import Swal from 'sweetalert2';

export default class extends Controller {
    static values = {
        mercureUrl: { type: String, default: '' },
        protocoloPartialUrl: { type: String, default: '' },
        currentState: { type: String, default: '' }
    };

    static targets = [
        'headerBadge',
        'headerControls',
        'stepper',
        'phaseKpi',
        'protocoloKpi',
        'kardexCount',
        'kardexCountUnit',
        'kardexList',
        'kardexForm',
        'kardexSubmitBtn',
        'resumenTimes',
        'protocoloPane',
        'closedBanner',
        'closedBannerLink',
        'livePill'
    ];

    connect() {
        this.eventSource = null;
        this.isSubmittingKardex = false;

        this.onLocalStateUpdated = (event) => {
            if (event.detail) {
                this.applyStateUpdate(event.detail);
            }
        };
        window.addEventListener('cirugia:ver-state-updated', this.onLocalStateUpdated);

        if (this.mercureUrlValue) {
            try {
                this.eventSource = new EventSource(this.mercureUrlValue);
                this.eventSource.onmessage = (event) => {
                    try {
                        const data = JSON.parse(event.data);
                        if (data.type === 'kardex') {
                            this.applyKardexUpdate(data);
                        } else if (data.type === 'state') {
                            this.applyStateUpdate(data);
                        }
                    } catch (e) {
                        // Ignorar mensaje JSON malformado
                    }
                };
                this.eventSource.onerror = () => {
                    // EventSource reintenta automáticamente; evitar ruido en consola
                };
            } catch (e) {
                // Fallback silencioso si EventSource falla en el navegador
            }
        }
    }

    disconnect() {
        window.removeEventListener('cirugia:ver-state-updated', this.onLocalStateUpdated);
        if (this.eventSource) {
            this.eventSource.close();
            this.eventSource = null;
        }
    }

    async submitKardex(event) {
        event.preventDefault();
        if (this.isSubmittingKardex) return;

        const form = event.currentTarget;
        if (!form.noValidate && !form.checkValidity()) {
            form.reportValidity();
            return;
        }

        const btn = this.hasKardexSubmitBtnTarget ? this.kardexSubmitBtnTarget : form.querySelector('button[type="submit"]');
        const originalHtml = btn ? btn.innerHTML : '';

        this.isSubmittingKardex = true;
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Guardando...';
        }

        try {
            const response = await fetch(form.action, {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: new FormData(form)
            });

            const data = await response.json();

            if (response.ok && data.success) {
                this.applyKardexUpdate(data);
                this.resetKardexForm(form);
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: 'success',
                    title: data.message || 'Insumo agregado al Kardex',
                    showConfirmButton: false,
                    timer: 2000,
                    timerProgressBar: true
                });
            } else {
                Swal.fire('No se pudo registrar', data.message || 'Verifique los datos ingresados.', 'error');
            }
        } catch (error) {
            Swal.fire('Error de conexión', 'No fue posible comunicar con el servidor.', 'error');
        } finally {
            this.isSubmittingKardex = false;
            if (btn && (!this.currentStateValue || !['finalizada', 'cancelada'].includes(this.currentStateValue))) {
                btn.disabled = false;
                btn.innerHTML = originalHtml;
            }
        }
    }

    resetKardexForm(form) {
        form.reset();
        $(form).find('select.select2-hidden-accessible').each((_, el) => {
            $(el).val(null).trigger('change');
        });
        const toggle = form.querySelector('[data-hybrid-supply-target="toggle"]');
        if (toggle) {
            toggle.dispatchEvent(new Event('change', { bubbles: true }));
        }
    }

    applyKardexUpdate(data) {
        if (data.html && this.hasKardexListTarget) {
            this.kardexListTarget.innerHTML = data.html;
        }
        if (typeof data.count === 'number') {
            this.kardexCountTargets.forEach((el) => {
                el.textContent = String(data.count);
            });
            this.kardexCountUnitTargets.forEach((el) => {
                el.textContent = data.count === 1 ? 'registro' : 'registros';
            });
        }
    }

    async applyStateUpdate(data) {
        if (data.estado) {
            this.currentStateValue = data.estado;
        }
        if (data.headerControlsHtml && this.hasHeaderControlsTarget) {
            this.headerControlsTarget.innerHTML = data.headerControlsHtml;
        }
        if (data.stepperHtml && this.hasStepperTarget) {
            this.stepperTarget.innerHTML = data.stepperHtml;
        }
        if (data.resumenHtml && this.hasResumenTimesTarget) {
            this.resumenTimesTarget.innerHTML = data.resumenHtml;
        }
        if (data.estadoLabel) {
            if (this.hasHeaderBadgeTarget) {
                this.headerBadgeTarget.textContent = data.estadoLabel;
                if (data.badgeClass) {
                    this.headerBadgeTarget.className = `apple-role-pill ${data.badgeClass}`;
                }
            }
            if (this.hasPhaseKpiTarget) {
                this.phaseKpiTarget.textContent = data.estadoLabel;
            }
        }
        if (data.protocoloSigned && this.hasProtocoloKpiTarget) {
            this.protocoloKpiTarget.textContent = 'Firmado';
        }

        // Desbloquear pestaña Protocolo únicamente si seguía en estado bloqueado
        if (
            this.hasProtocoloPaneTarget &&
            this.protocoloPartialUrlValue &&
            data.estado &&
            !['programada', 'cancelada'].includes(data.estado) &&
            this.protocoloPaneTarget.querySelector('[data-protocolo-locked]')
        ) {
            try {
                const resp = await fetch(this.protocoloPartialUrlValue, {
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    cache: 'no-store'
                });
                if (resp.ok) {
                    this.protocoloPaneTarget.innerHTML = await resp.text();
                }
            } catch (e) {
                // Ignorar error de red al desbloquear protocolo en vivo
            }
        }

        if (data.estado && ['finalizada', 'cancelada'].includes(data.estado)) {
            if (this.hasClosedBannerTarget) {
                this.closedBannerTarget.classList.remove('d-none');
            }
            if (data.redirectUrl && this.hasClosedBannerLinkTarget) {
                this.closedBannerLinkTarget.href = data.redirectUrl;
            }
            if (this.hasKardexSubmitBtnTarget) {
                this.kardexSubmitBtnTarget.disabled = true;
            }
        }
    }
}
