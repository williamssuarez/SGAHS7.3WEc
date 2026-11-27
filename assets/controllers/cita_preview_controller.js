import { Controller } from '@hotwired/stimulus';
import Swal from 'sweetalert2';

const ALLOWED_STATE_CLASSES = new Set([
    'text-bg-warning',
    'text-bg-primary',
    'text-bg-info',
    'text-bg-success',
    'text-bg-danger',
    'text-bg-secondary',
]);

export default class extends Controller {
    static values = {
        patient: String,
        document: String,
        specialty: String,
        doctor: String,
        consultorio: String,
        date: String,
        time: String,
        stateLabel: String,
        stateClass: String,
        observations: String,
        showUrl: String,
    };

    open(event) {
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button === 1) {
            return;
        }
        event.preventDefault();

        const safeUrl = this.isSafeShowUrl(this.showUrlValue) ? this.showUrlValue.trim() : '';

        Swal.fire({
            html: this.buildModalContent(),
            width: '440px',
            showCloseButton: true,
            showCancelButton: true,
            cancelButtonText: 'Cerrar',
            showConfirmButton: Boolean(safeUrl),
            confirmButtonText: 'Abrir ficha completa',
            reverseButtons: true,
            focusCancel: false,
            returnFocus: true,
            customClass: {
                popup: 'apple-swal-popup',
            },
            didOpen: (popup) => {
                const heading = popup.querySelector('#apple-cita-modal-title');
                if (heading) {
                    popup.setAttribute('aria-labelledby', heading.id);
                }
            },
        }).then((result) => {
            if (result.isConfirmed && safeUrl) {
                window.location.assign(safeUrl);
            }
        });
    }

    buildModalContent() {
        const root = this.el('div', 'apple-doctor-modal');
        const patientName = (this.patientValue || 'Paciente').trim() || 'Paciente';

        const header = this.el('div', 'apple-doctor-modal__header');
        const avatar = this.el('div', 'apple-doctor-avatar apple-doctor-avatar--lg');
        avatar.setAttribute('aria-hidden', 'true');
        avatar.appendChild(this.el('span', 'apple-doctor-avatar__initials', this.extractInitials(patientName)));

        const heading = this.el('h3', 'apple-doctor-modal__name', patientName);
        heading.id = 'apple-cita-modal-title';

        const badgesWrap = this.el('div', 'apple-doctor-modal__roles');
        if (this.hasSpecialtyValue && this.specialtyValue.trim()) {
            badgesWrap.appendChild(this.el('span', 'apple-role-pill text-bg-secondary bg-opacity-25 text-body', this.specialtyValue.trim()));
        }

        const stateLabel = (this.stateLabelValue || '').trim();
        if (stateLabel) {
            const stateClass = ALLOWED_STATE_CLASSES.has(this.stateClassValue) ? this.stateClassValue : 'text-bg-secondary';
            badgesWrap.appendChild(this.el('span', `apple-role-pill ${stateClass}`, stateLabel));
        }

        header.append(avatar, heading);
        if (badgesWrap.childElementCount > 0) {
            header.appendChild(badgesWrap);
        }
        root.appendChild(header);

        const list = this.el('dl', 'apple-doctor-modal__list');
        const scheduleText = [this.dateValue, this.timeValue].filter((v) => v && v.trim()).join(' · ') || 'No especificado';

        list.append(
            this.buildRow('bi-person-vcard', 'Documento', this.documentValue || 'No registrado'),
            this.buildRow('bi-calendar-event', 'Fecha y Horario', scheduleText),
            this.buildRow('bi-person-badge', 'Médico', this.doctorValue || 'Sin asignar'),
            this.buildRow('bi-door-open', 'Consultorio', this.consultorioValue || 'Sin asignar')
        );
        root.appendChild(list);

        const obs = this.hasObservationsValue ? this.observationsValue.trim() : '';
        if (obs) {
            const section = this.el('div', 'apple-doctor-modal__section');
            section.appendChild(this.el('div', 'apple-doctor-modal__label', 'Observaciones'));
            section.appendChild(this.el('p', 'small mb-0 text-break', obs));
            root.appendChild(section);
        }

        return root;
    }

    buildRow(iconClass, label, value) {
        const row = this.el('div', 'apple-doctor-modal__row');
        const iconWrap = this.el('span', 'apple-doctor-modal__row-icon');
        iconWrap.setAttribute('aria-hidden', 'true');
        iconWrap.appendChild(this.el('i', `bi ${iconClass}`));

        const body = this.el('div', 'apple-doctor-modal__row-body');
        body.append(
            this.el('dt', 'apple-doctor-modal__dt', label),
            this.el('dd', 'apple-doctor-modal__dd', value)
        );
        row.append(iconWrap, body);
        return row;
    }

    extractInitials(name) {
        const parts = name.split(/\s+/).filter(Boolean);
        if (parts.length === 0) return 'CT';
        if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase();
        return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase();
    }

    el(tag, className = '', text = null) {
        const node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== null) {
            node.textContent = text;
        }
        return node;
    }

    isSafeShowUrl(url) {
        return typeof url === 'string' && /^\/citas\/\d+\/show$/.test(url.trim());
    }
}
