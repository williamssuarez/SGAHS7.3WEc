import { Controller } from '@hotwired/stimulus';
import $ from 'jquery';
import { initDoctorSelect2, destroyDoctorSelect2 } from '../utils/doctor_select2';

export default class extends Controller {
    static targets = ['especialidad', 'doctor'];

    connect() {
        // Trigger the cascade when the specialty changes via Select2
        $(this.especialidadTarget).on('select2:select.cascadingDoctor select2:clear.cascadingDoctor', () => {
            this.updateForm(this.especialidadTarget, this.doctorTarget, 'Cargando doctores...');
        });

        // Handle initial load state (for new records)
        if (!this.especialidadTarget.value) {
            this.disableAndReset(this.doctorTarget, 'Seleccione una Especialidad primero');
        } else {
            const placeholder = this.doctorTarget.querySelector('option[value=""]')?.textContent?.trim() || 'Seleccione un Doctor';
            initDoctorSelect2(this.doctorTarget, { placeholder });
        }
    }

    disconnect() {
        $(this.especialidadTarget).off('.cascadingDoctor');
        if (this.hasDoctorTarget) {
            destroyDoctorSelect2(this.doctorTarget);
        }
    }

    async updateForm(sourceTarget, nextTarget, loadingMessage) {
        if (!sourceTarget.value) {
            this.disableAndReset(nextTarget, 'Seleccione una Especialidad primero');
            nextTarget.dispatchEvent(new CustomEvent('cascading-doctor:reset', { bubbles: true }));
            return;
        }

        this.disableAndReset(nextTarget, loadingMessage);

        const form = sourceTarget.closest('form');
        const formData = new FormData(form);

        try {
            const response = await fetch(form.action || window.location.href, {
                method: form.getAttribute('method') || 'POST',
                body: formData,
                credentials: 'same-origin',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest'
                }
            });

            const html = await response.text();
            const parser = new DOMParser();
            const doc = parser.parseFromString(html, 'text/html');

            const newSelect = doc.getElementById(nextTarget.id);
            if (newSelect) {
                nextTarget.innerHTML = newSelect.innerHTML;
                nextTarget.disabled = false;
                const placeholder = newSelect.querySelector('option[value=""]')?.textContent?.trim() || 'Seleccione un Doctor';
                initDoctorSelect2(nextTarget, { placeholder });
                $(nextTarget).trigger('change');
                nextTarget.dispatchEvent(new CustomEvent('cascading-doctor:loaded', { bubbles: true }));
            }
        } catch (error) {
            this.disableAndReset(nextTarget, 'Error de conexión');
        }
    }

    disableAndReset(selectElement, placeholder) {
        selectElement.innerHTML = '';
        selectElement.add(new Option(placeholder, '', true, true));
        selectElement.disabled = true;
        initDoctorSelect2(selectElement, { placeholder });
        $(selectElement).trigger('change');
    }
}
