import { Controller } from '@hotwired/stimulus';
import Inputmask from 'inputmask';

export default class extends Controller {
    static values = {
        type: String,
    };

    connect() {
        const options = {};

        if (this.typeValue === 'decimal') {
            const rawInitial = this.element.value;
            const normalizedInitial = this.normalizeDecimal(rawInitial);
            if (normalizedInitial !== rawInitial) {
                this.element.value = normalizedInitial;
            }

            options.alias = 'decimal';
            options.radixPoint = '.';
            options.groupSeparator = '';
            options.autoGroup = false;
            options.digits = 2;
            options.digitsOptional = false;
            options.placeholder = '0';
            options.rightAlign = false;
            options.onBeforePaste = (pastedValue) => this.normalizeDecimal(pastedValue);

            Inputmask(options).mask(this.element);

            if (normalizedInitial !== rawInitial) {
                this.element.dispatchEvent(new Event('input', { bubbles: true }));
            }
            return;
        }

        Inputmask(options).mask(this.element);
    }

    disconnect() {
        this.element.inputmask?.remove();
    }

    normalizeDecimal(value) {
        if (value === null || value === undefined) return '';
        const str = String(value).trim();
        if (str === '') return '';

        const lastComma = str.lastIndexOf(',');
        const lastDot = str.lastIndexOf('.');

        // Si existen ambos separadores, el último define el decimal y el otro miles
        if (lastComma !== -1 && lastDot !== -1) {
            return lastComma > lastDot
                ? str.replace(/\./g, '').replace(',', '.')
                : str.replace(/,/g, '');
        }

        return lastComma !== -1 ? str.replace(',', '.') : str;
    }
}
