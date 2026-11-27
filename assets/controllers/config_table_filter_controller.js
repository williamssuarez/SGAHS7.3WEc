import { Controller } from '@hotwired/stimulus';
import $ from 'jquery';

export default class extends Controller {
    static targets = ['table', 'button', 'visibleCount'];
    static values = {
        currentFilter: { type: String, default: 'all' }
    };

    connect() {
        this.searchPredicate = (settings, _searchData, dataIndex) => {
            if (!this.hasTableTarget || settings.nTable !== this.tableTarget) {
                return true;
            }
            if (this.currentFilterValue === 'all') {
                return true;
            }
            const rowNode = settings.aoData && settings.aoData[dataIndex]
                ? settings.aoData[dataIndex].nTr
                : null;
            return rowNode ? rowNode.dataset.configStatus === this.currentFilterValue : true;
        };

        if (typeof $ !== 'undefined' && $.fn?.dataTable?.ext?.search) {
            $.fn.dataTable.ext.search.push(this.searchPredicate);
        }

        if (typeof $ !== 'undefined' && this.hasTableTarget) {
            $(this.tableTarget).on('init.dt.configFilter draw.dt.configFilter', () => {
                this.syncVisibleCount();
            });
        }

        this.syncButtons();
        this.syncVisibleCount();
    }

    disconnect() {
        if (typeof $ !== 'undefined' && $.fn?.dataTable?.ext?.search) {
            const idx = $.fn.dataTable.ext.search.indexOf(this.searchPredicate);
            if (idx !== -1) {
                $.fn.dataTable.ext.search.splice(idx, 1);
            }
        }
        if (typeof $ !== 'undefined' && this.hasTableTarget) {
            $(this.tableTarget).off('.configFilter');
        }
    }

    select(event) {
        event.preventDefault();
        const button = event.currentTarget;
        this.currentFilterValue = button.dataset.filter || 'all';
        this.syncButtons();
        this.scrollButtonIntoView(button);

        if (typeof $ !== 'undefined' && this.hasTableTarget && $.fn?.dataTable?.isDataTable(this.tableTarget)) {
            const dt = $(this.tableTarget).DataTable();
            dt.draw();
            dt.columns.adjust();
            dt.responsive?.recalc();
        } else {
            this.syncVisibleCount();
        }
    }

    syncButtons() {
        this.buttonTargets.forEach((btn) => {
            const isActive = (btn.dataset.filter || 'all') === this.currentFilterValue;
            btn.classList.toggle('active', isActive);
            btn.setAttribute('aria-selected', isActive ? 'true' : 'false');
        });
    }

    syncVisibleCount() {
        if (!this.hasVisibleCountTarget || !this.hasTableTarget) return;

        let count = 0;
        if (typeof $ !== 'undefined' && $.fn?.dataTable?.isDataTable(this.tableTarget)) {
            count = $(this.tableTarget).DataTable().rows({ filter: 'applied' }).count();
        } else {
            const rows = this.tableTarget.querySelectorAll('tbody tr');
            rows.forEach((row) => {
                if (this.currentFilterValue === 'all' || row.dataset.configStatus === this.currentFilterValue) {
                    count++;
                }
            });
        }

        const label = count === 1 ? 'configuración visible' : 'configuraciones visibles';
        this.visibleCountTarget.textContent = `${count} ${label}`;
    }

    scrollButtonIntoView(button) {
        const bar = button?.closest('.apple-segmented-bar');
        if (!bar || bar.scrollWidth <= bar.clientWidth) return;

        const scrollOffset = (button.offsetLeft - (bar.clientWidth / 2)) + (button.clientWidth / 2);
        bar.scrollTo({
            left: Math.max(0, scrollOffset),
            behavior: 'smooth'
        });
    }
}
