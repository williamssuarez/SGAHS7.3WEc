import { Controller } from '@hotwired/stimulus';
import Swal from 'sweetalert2';
import * as bootstrap from 'bootstrap';
import $ from 'jquery';

export default class extends Controller {
    static targets = ["modal", "form", "select", "csrf", "submitButton"]
    static values = { updateUrl: String }

    connect() {
        this.isSubmitting = false;
        this.modalInstance = new bootstrap.Modal(this.modalTarget);

        this.onHideModal = (event) => {
            if (this.isSubmitting) {
                event.preventDefault();
            }
        };
        this.modalTarget.addEventListener('hide.bs.modal', this.onHideModal);

        $(this.selectTarget).select2({
            theme: 'bootstrap-5',
            width: '100%',
            dropdownParent: $(this.modalTarget)
        });
    }

    disconnect() {
        if (this.onHideModal && this.hasModalTarget) {
            this.modalTarget.removeEventListener('hide.bs.modal', this.onHideModal);
        }
    }

    openModal(event) {
        const button = event.currentTarget;
        this.currentHospitalizacionId = button.dataset.id;
        this.isSubmitting = false;
        this.setLoadingState(false);
        this.modalInstance.show();
    }

    setLoadingState(loading) {
        const submitBtn = this.hasSubmitButtonTarget
            ? this.submitButtonTarget
            : this.formTarget.querySelector('button[type="submit"]');
        const dismissButtons = this.modalTarget.querySelectorAll('[data-bs-dismiss="modal"]');

        if (loading) {
            if (submitBtn) {
                if (!this.originalSubmitHtml) {
                    this.originalSubmitHtml = submitBtn.innerHTML;
                }
                submitBtn.disabled = true;
                submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Guardando...';
            }
            dismissButtons.forEach((btn) => {
                btn.disabled = true;
            });
        } else {
            if (submitBtn) {
                submitBtn.disabled = false;
                if (this.originalSubmitHtml) {
                    submitBtn.innerHTML = this.originalSubmitHtml;
                }
            }
            dismissButtons.forEach((btn) => {
                btn.disabled = false;
            });
        }
    }

    async submitForm(event) {
        event.preventDefault();

        if (this.isSubmitting) {
            return;
        }

        const medicoId = this.selectTarget.value;
        if (!medicoId) {
            Swal.fire('Atención', 'Debe seleccionar un médico', 'warning');
            return;
        }

        const url = `/hospitalizacion/${this.currentHospitalizacionId}/asignar-medico-ajax`;
        const formData = new FormData();
        formData.append('medico_id', medicoId);
        formData.append('_token', this.csrfTarget.value);

        this.isSubmitting = true;
        this.setLoadingState(true);

        try {
            const response = await fetch(url, {
                method: 'POST',
                body: formData,
                headers: {
                    'X-Requested-With': 'XMLHttpRequest'
                }
            });

            if (response.ok) {
                // Allow modal to hide while keeping submit button disabled until reload completes
                this.isSubmitting = false;
                this.modalInstance.hide();

                await Swal.fire({
                    icon: 'success',
                    title: '¡Asignado!',
                    text: 'El médico fue asignado correctamente.',
                    timer: 1500,
                    showConfirmButton: false
                });

                window.location.reload();
            } else {
                throw new Error('Error en el servidor');
            }
        } catch (error) {
            this.isSubmitting = false;
            this.setLoadingState(false);
            Swal.fire('Error', 'No se pudo asignar el médico.', 'error');
        }
    }
}
