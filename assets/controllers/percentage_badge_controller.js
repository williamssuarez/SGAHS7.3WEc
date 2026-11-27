import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ["input", "badge"];

    connect() {
        this.update();
    }

    update() {
        const val = parseInt(this.inputTarget.value, 10) || 0;

        this.badgeTarget.classList.remove(
            'bg-success',
            'bg-warning',
            'bg-danger',
            'text-dark',
            'text-bg-success',
            'text-bg-warning',
            'text-bg-danger'
        );
        this.badgeTarget.classList.add('apple-role-pill');

        let severity = 'Leve';
        let toneClass = 'text-bg-success';

        if (val > 60) {
            severity = 'Severa';
            toneClass = 'text-bg-danger';
        } else if (val > 30) {
            severity = 'Moderada';
            toneClass = 'text-bg-warning';
        }

        this.badgeTarget.classList.add(toneClass);
        this.badgeTarget.dataset.severity = severity;
        this.badgeTarget.innerText = `${val}% · ${severity}`;
    }
}
