import { Controller } from '@hotwired/stimulus';
import $ from 'jquery';

export default class extends Controller {
    static targets = ['chip', 'censoTable'];

    connect() {
        this.activeArea = '';

        this.searchHook = (settings, data, dataIndex) => {
            if (!this.activeArea) {
                return true;
            }
            const targetTable = this.hasCensoTableTarget ? this.censoTableTarget : null;
            if (!targetTable || settings.nTable !== targetTable) {
                return true;
            }
            const rowNode = settings.aoData?.[dataIndex]?.nTr;
            if (!rowNode) {
                return true;
            }
            return (rowNode.dataset.area || '') === this.activeArea;
        };

        if ($.fn.dataTable?.ext?.search) {
            $.fn.dataTable.ext.search.push(this.searchHook);
        }

        this.onTabShown = () => {
            this.element.querySelectorAll('table.dtHere').forEach((table) => {
                if ($.fn.dataTable?.isDataTable(table)) {
                    const dt = $(table).DataTable();
                    dt.columns.adjust();
                    if (dt.responsive?.recalc) {
                        dt.responsive.recalc();
                    }
                }
            });
        };

        this.element.addEventListener('shown.bs.tab', this.onTabShown);
    }

    disconnect() {
        if (this.onTabShown) {
            this.element.removeEventListener('shown.bs.tab', this.onTabShown);
        }

        if (this.searchHook && $.fn.dataTable?.ext?.search) {
            const idx = $.fn.dataTable.ext.search.indexOf(this.searchHook);
            if (idx !== -1) {
                $.fn.dataTable.ext.search.splice(idx, 1);
            }
        }
    }

    filterArea(event) {
        const clicked = event.currentTarget;
        this.activeArea = clicked.dataset.area || '';

        this.chipTargets.forEach((chip) => {
            const isSelected = (chip.dataset.area || '') === this.activeArea;
            chip.classList.toggle('is-active', isSelected);
            chip.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
        });

        if (this.hasCensoTableTarget && $.fn.dataTable?.isDataTable(this.censoTableTarget)) {
            $(this.censoTableTarget).DataTable().draw();
        }
    }
}
