import { Controller } from '@hotwired/stimulus';
import $ from 'jquery';

export default class extends Controller {
    static values = { url: String }
    static targets = [
        "triageTableBody", "countTriage",
        "bedTableBody", "countBed",
        "treatmentTableBody", "countTreatment",
        "countTotal"
    ]

    connect() {
        this.eventSource = new EventSource(this.urlValue);

        this.eventSource.onmessage = (event) => {
            const data = JSON.parse(event.data);

            // 1. GLOBAL REMOVAL: Does this emergency already exist in ANY table?
            if (data.id) {
                const $existingRow = $(`#emergencia-${data.id}`);

                if ($existingRow.length > 0) {
                    const $table = $existingRow.closest('table');
                    const dtExisting = $table.DataTable();

                    dtExisting.row($existingRow).remove().draw(false);

                    const targetName = $table.find('tbody').data('mercure-er-target');
                    if (targetName === 'triageTableBody') this.updateBadges(this.countTriageTargets, -1);
                    if (targetName === 'bedTableBody') this.updateBadges(this.countBedTargets, -1);
                    if (targetName === 'treatmentTableBody') this.updateBadges(this.countTreatmentTargets, -1);
                    this.updateBadges(this.countTotalTargets, -1);
                }
            }

            // 2. INSERTION: Where does the new row belong?
            if (data.estado === 'waiting_triage' && data.html) {
                this.insertRowIntoTable(this.triageTableBodyTarget, $(data.html));
                this.updateBadges(this.countTriageTargets, 1);
                this.updateBadges(this.countTotalTargets, 1);
            } else if (data.estado === 'waiting_bed' && data.html) {
                this.insertRowIntoTable(this.bedTableBodyTarget, $(data.html));
                this.updateBadges(this.countBedTargets, 1);
                this.updateBadges(this.countTotalTargets, 1);
            } else if (data.estado === 'in_treatment' && data.html) {
                this.insertRowIntoTable(this.treatmentTableBodyTarget, $(data.html));
                this.updateBadges(this.countTreatmentTargets, 1);
                this.updateBadges(this.countTotalTargets, 1);
            }
        };
    }

    disconnect() {
        if (this.eventSource) this.eventSource.close();
    }

    insertRowIntoTable(targetBody, $row) {
        const dt = $(targetBody).closest('table').DataTable();
        dt.row.add($row).draw(false);

        $row.addClass('table-warning');
        setTimeout(() => $row.removeClass('table-warning'), 3000);
    }

    updateBadges(targets, changeAmount) {
        targets.forEach((badgeTarget) => {
            const currentCount = parseInt(badgeTarget.innerText, 10) || 0;
            badgeTarget.innerText = Math.max(0, currentCount + changeAmount);
        });
    }
}
