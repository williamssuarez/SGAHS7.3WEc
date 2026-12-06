import { Controller } from '@hotwired/stimulus';
import Swal from 'sweetalert2';

export default class extends Controller {
    static values = {
        title: String,
        text: String,
        icon: String,
        confirmButtonText: String,
        cancelButtonText: String,
        inputLabel: String,
        inputName: String,
        inputPlaceholder: String
    }

    confirm(event) {
        event.preventDefault();

        const swalOptions = {
            title: this.titleValue || '¿Estás seguro?',
            text: this.textValue || 'Una vez cerrada, no podrás modificar los datos de esta consulta.',
            icon: this.iconValue || 'warning',
            showCancelButton: true,
            confirmButtonColor: '#3085d6',
            cancelButtonColor: '#d33',
            confirmButtonText: this.confirmButtonTextValue || 'Sí, finalizar',
            cancelButtonText: this.cancelButtonTextValue || 'Cancelar',
            reverseButtons: false
        };

        if (this.hasInputLabelValue && this.inputLabelValue.trim() !== '') {
            swalOptions.input = 'textarea';
            swalOptions.inputLabel = this.inputLabelValue;
            swalOptions.inputPlaceholder = this.inputPlaceholderValue || '';
            swalOptions.inputAttributes = {
                rows: '2',
                'aria-label': this.inputLabelValue
            };
        }

        Swal.fire(swalOptions).then((result) => {
            if (result.isConfirmed) {
                if (this.hasInputLabelValue && this.hasInputNameValue) {
                    const note = typeof result.value === 'string' ? result.value.trim() : '';
                    let hiddenInput = this.element.querySelector(`input[name="${this.inputNameValue}"]`);
                    if (note !== '') {
                        if (!hiddenInput) {
                            hiddenInput = document.createElement('input');
                            hiddenInput.type = 'hidden';
                            hiddenInput.name = this.inputNameValue;
                            this.element.appendChild(hiddenInput);
                        }
                        hiddenInput.value = note;
                    } else if (hiddenInput) {
                        hiddenInput.remove();
                    }
                }

                Swal.fire({
                    title: 'Cargando...',
                    allowOutsideClick: false,
                    allowEscapeKey: false,
                    didOpen() {
                        Swal.showLoading();
                    }
                });

                this.element.submit();
            }
        });
    }
}
