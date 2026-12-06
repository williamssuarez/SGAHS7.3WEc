import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['peso', 'altura', 'result'];

    connect() {
        this.calculate();
    }

    calculate() {
        const peso = parseFloat(String(this.pesoTarget.value ?? '').replace(',', '.'));
        const altura = parseFloat(String(this.alturaTarget.value ?? '').replace(',', '.'));

        if (peso > 0 && altura > 0) {
            const alturaMeters = altura / 100;
            const imc = peso / (alturaMeters * alturaMeters);

            this.resultTarget.value = imc.toFixed(2);
            this.dispatch('updated', { detail: { imc: imc } });
        } else {
            this.resultTarget.value = '';
        }
    }
}
