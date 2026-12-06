import { Controller } from '@hotwired/stimulus';
import $ from 'jquery';

export default class extends Controller {
    static targets = [
        'priority',
        'consultationSection',
        'checkbox',
        'specialtySection',
        'specialty',
        'doctor',
        'specialtyError',
        'doctorError'
    ];

    connect() {
        this.hasSelectedSpecialty = false;
        this.hasSelectedDoctor = false;
        this.hasAttemptedSubmit = false;
        this.isResettingRouting = false;

        this.onPriorityChange = () => this.toggleSections();
        this.onSpecialtyChange = () => this.handleSpecialtyChange();
        this.onDoctorChange = () => this.handleDoctorChange();
        this.onDoctorLoaded = () => this.clearDoctorError();
        this.onFieldResolved = (event) => this.handleGenericFieldChange(event.target);

        $(this.priorityTarget).on('change.triageRouting', this.onPriorityChange);
        if (this.hasSpecialtyTarget) {
            $(this.specialtyTarget).on('select2:select.triageRouting select2:clear.triageRouting change.triageRouting', this.onSpecialtyChange);
        }
        if (this.hasDoctorTarget) {
            $(this.doctorTarget).on('select2:select.triageRouting select2:clear.triageRouting change.triageRouting', this.onDoctorChange);
            this.doctorTarget.addEventListener('cascading-doctor:loaded', this.onDoctorLoaded);
        }

        this.element.addEventListener('input', this.onFieldResolved);
        this.element.addEventListener('change', this.onFieldResolved);

        this.toggleSections();
    }

    disconnect() {
        $(this.priorityTarget).off('.triageRouting');
        if (this.hasSpecialtyTarget) {
            $(this.specialtyTarget).off('.triageRouting');
        }
        if (this.hasDoctorTarget) {
            $(this.doctorTarget).off('.triageRouting');
            this.doctorTarget.removeEventListener('cascading-doctor:loaded', this.onDoctorLoaded);
        }
        this.element.removeEventListener('input', this.onFieldResolved);
        this.element.removeEventListener('change', this.onFieldResolved);
    }

    isLowPrioritySelected() {
        const priority = String(this.priorityTarget.value || '').toLowerCase();
        return priority === 'level_4' || priority === 'level_5';
    }

    isDerivationActive() {
        return this.isLowPrioritySelected() && this.hasCheckboxTarget && this.checkboxTarget.checked;
    }

    toggleSections() {
        const isLowPriority = this.isLowPrioritySelected();

        if (isLowPriority) {
            this.consultationSectionTarget.classList.remove('d-none');
        } else {
            this.consultationSectionTarget.classList.add('d-none');
            if (this.hasCheckboxTarget) {
                this.checkboxTarget.checked = false;
            }
        }

        this.toggleSpecialty();
    }

    toggleSpecialty() {
        if (this.isDerivationActive()) {
            this.specialtySectionTarget.classList.remove('d-none');
            if (this.hasSpecialtyTarget) {
                this.specialtyTarget.disabled = false;
            }
            if (this.hasDoctorTarget) {
                this.doctorTarget.disabled = !this.hasSpecialtyTarget || !this.specialtyTarget.value;
            }
        } else {
            this.specialtySectionTarget.classList.add('d-none');
            this.resetRoutingSelection();
        }
    }

    resetRoutingSelection() {
        this.isResettingRouting = true;
        try {
            this.hasSelectedSpecialty = false;
            this.hasSelectedDoctor = false;

            if (this.hasSpecialtyTarget) {
                this.specialtyTarget.value = '';
                this.specialtyTarget.disabled = true;
                $(this.specialtyTarget).val('').trigger('change.select2');
            }

            if (this.hasDoctorTarget) {
                this.doctorTarget.innerHTML = '';
                this.doctorTarget.add(new Option('Seleccione una Especialidad primero', '', true, true));
                this.doctorTarget.disabled = true;
                $(this.doctorTarget).trigger('change.select2');
            }

            this.clearSpecialtyError();
            this.clearDoctorError();
        } finally {
            this.isResettingRouting = false;
        }
    }

    handleSpecialtyChange() {
        if (this.isResettingRouting || !this.isDerivationActive() || !this.hasSpecialtyTarget) {
            return;
        }

        if (this.specialtyTarget.value) {
            this.hasSelectedSpecialty = true;
            this.hasSelectedDoctor = false;
            this.clearSpecialtyError();
            this.clearDoctorError();
        } else if (this.hasSelectedSpecialty || this.hasAttemptedSubmit) {
            this.showSpecialtyError('Debe seleccionar una especialidad para derivar la consulta.');
            this.clearDoctorError();
        }
    }

    handleDoctorChange() {
        if (this.isResettingRouting || !this.isDerivationActive() || !this.hasDoctorTarget) {
            return;
        }

        if (this.doctorTarget.value) {
            this.hasSelectedDoctor = true;
            this.clearDoctorError();
        } else if (!this.doctorTarget.disabled && (this.hasSelectedDoctor || this.hasAttemptedSubmit)) {
            this.showDoctorError('Debe seleccionar un doctor en turno activo para derivar la consulta.');
        }
    }

    validateBeforeSubmit(event) {
        this.hasAttemptedSubmit = true;
        let firstInvalidTarget = null;

        // 1. Validar controles visibles obligatorios sin burbuja HTML5 sobre selects ocultos
        const requiredControls = this.element.querySelectorAll('input[required]:not(:disabled), textarea[required]:not(:disabled), select[required]:not(:disabled)');
        requiredControls.forEach((control) => {
            if (control.closest('.d-none')) {
                this.clearGenericError(control);
                return;
            }
            if ((this.hasSpecialtyTarget && control === this.specialtyTarget) || (this.hasDoctorTarget && control === this.doctorTarget)) {
                return;
            }

            const raw = String(control.value || '').trim();
            if (!raw || !control.checkValidity()) {
                this.showGenericError(control, control.validationMessage || 'Este campo es obligatorio.');
                if (!firstInvalidTarget) {
                    firstInvalidTarget = this.getVisibleFocusElement(control);
                }
            } else {
                this.clearGenericError(control);
            }
        });

        // 2. Validar derivación a consulta solo cuando está activa
        if (this.isDerivationActive()) {
            if (this.hasSpecialtyTarget && !this.specialtyTarget.value) {
                this.showSpecialtyError('Debe seleccionar una especialidad para derivar la consulta.');
                if (!firstInvalidTarget) {
                    firstInvalidTarget = this.getVisibleFocusElement(this.specialtyTarget);
                }
            } else {
                this.clearSpecialtyError();
                if (this.hasDoctorTarget && (this.doctorTarget.disabled || !this.doctorTarget.value)) {
                    this.showDoctorError('Debe seleccionar un doctor en turno activo para derivar la consulta.');
                    if (!firstInvalidTarget) {
                        firstInvalidTarget = this.getVisibleFocusElement(this.doctorTarget);
                    }
                } else {
                    this.clearDoctorError();
                }
            }
        } else {
            this.clearSpecialtyError();
            this.clearDoctorError();
        }

        if (firstInvalidTarget) {
            event.preventDefault();
            firstInvalidTarget.scrollIntoView({ behavior: 'smooth', block: 'center', inline: 'nearest' });
            firstInvalidTarget.focus({ preventScroll: true });
        }
    }

    handleGenericFieldChange(control) {
        if (!control || !control.matches('input, textarea, select')) {
            return;
        }
        if ((this.hasSpecialtyTarget && control === this.specialtyTarget) || (this.hasDoctorTarget && control === this.doctorTarget)) {
            return;
        }
        const raw = String(control.value || '').trim();
        if (raw && control.checkValidity()) {
            this.clearGenericError(control);
        }
    }

    getVisibleFocusElement(control) {
        if (!control) return null;
        if (control.classList.contains('select2-hidden-accessible')) {
            const selection = control.nextElementSibling?.querySelector('.select2-selection');
            if (selection) return selection;
        }
        return control;
    }

    setSelect2Invalid(selectEl, isInvalid) {
        const selection = selectEl?.nextElementSibling?.querySelector('.select2-selection');
        if (selection) {
            if (isInvalid) {
                selection.setAttribute('aria-invalid', 'true');
            } else {
                selection.removeAttribute('aria-invalid');
            }
        }
    }

    showSpecialtyError(message) {
        if (this.hasSpecialtyTarget) {
            this.setSelect2Invalid(this.specialtyTarget, true);
        }
        if (this.hasSpecialtyErrorTarget) {
            this.specialtyErrorTarget.textContent = message;
            this.specialtyErrorTarget.classList.remove('d-none');
        }
    }

    clearSpecialtyError() {
        if (this.hasSpecialtyTarget) {
            this.setSelect2Invalid(this.specialtyTarget, false);
        }
        if (this.hasSpecialtyErrorTarget) {
            this.specialtyErrorTarget.textContent = '';
            this.specialtyErrorTarget.classList.add('d-none');
        }
    }

    showDoctorError(message) {
        if (this.hasDoctorTarget) {
            this.setSelect2Invalid(this.doctorTarget, true);
        }
        if (this.hasDoctorErrorTarget) {
            this.doctorErrorTarget.textContent = message;
            this.doctorErrorTarget.classList.remove('d-none');
        }
    }

    clearDoctorError() {
        if (this.hasDoctorTarget) {
            this.setSelect2Invalid(this.doctorTarget, false);
        }
        if (this.hasDoctorErrorTarget) {
            this.doctorErrorTarget.textContent = '';
            this.doctorErrorTarget.classList.add('d-none');
        }
    }

    showGenericError(control, message) {
        const visible = this.getVisibleFocusElement(control);
        visible?.setAttribute('aria-invalid', 'true');

        const group = control.closest('.apple-form-group') || control.parentElement;
        if (!group) return;

        let errEl = group.querySelector('.apple-field-error[data-client-error]');
        if (!errEl) {
            errEl = document.createElement('div');
            errEl.className = 'apple-field-error';
            errEl.dataset.clientError = 'true';
            errEl.setAttribute('aria-live', 'polite');
            group.appendChild(errEl);
        }
        errEl.textContent = message;
    }

    clearGenericError(control) {
        const visible = this.getVisibleFocusElement(control);
        visible?.removeAttribute('aria-invalid');

        const group = control.closest('.apple-form-group') || control.parentElement;
        const errEl = group?.querySelector('.apple-field-error[data-client-error]');
        errEl?.remove();
    }
}
