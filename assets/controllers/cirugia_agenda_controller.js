// assets/controllers/cirugia_agenda_controller.js
import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = [
        'board',
        'filterBtn',
        'searchInput',
        'roomPanel',
        'surgeryCard',
        'emptyFilterNotice',
        'dateInput'
    ];

    static values = {
        partialUrl: String,
        mercureUrl: { type: String, default: '' },
        currentFilter: { type: String, default: 'all' }
    };

    connect() {
        this.abortController = null;
        this.eventSource = null;
        this.mercureDebounce = null;
        this.lastLocalStateAt = 0;

        this.onStateUpdated = () => {
            this.lastLocalStateAt = Date.now();
            this.reloadBoard();
        };
        window.addEventListener('cirugia:state-updated', this.onStateUpdated);

        if (this.mercureUrlValue && this.partialUrlValue) {
            try {
                this.eventSource = new EventSource(this.mercureUrlValue);
                this.eventSource.onmessage = () => {
                    if (Date.now() - this.lastLocalStateAt < 800) {
                        return;
                    }
                    clearTimeout(this.mercureDebounce);
                    this.mercureDebounce = setTimeout(() => this.reloadBoard(), 150);
                };
                this.eventSource.onerror = () => {};
            } catch (e) {
                // Fallback silencioso si Mercure no está disponible
            }
        }

        this.applyFilters();
    }

    disconnect() {
        window.removeEventListener('cirugia:state-updated', this.onStateUpdated);
        if (this.mercureDebounce) clearTimeout(this.mercureDebounce);
        if (this.eventSource) {
            this.eventSource.close();
            this.eventSource = null;
        }
        if (this.abortController) {
            this.abortController.abort();
        }
    }

    selectFilter(event) {
        event.preventDefault();
        const btn = event.currentTarget;
        this.currentFilterValue = btn.dataset.filter || 'all';
        this.applyFilters();

        const bar = btn.closest('.apple-segmented-bar');
        if (bar && bar.scrollWidth > bar.clientWidth) {
            const offset = (btn.offsetLeft - (bar.clientWidth / 2)) + (btn.clientWidth / 2);
            bar.scrollTo({ left: Math.max(0, offset), behavior: 'smooth' });
        }
    }

    search() {
        this.applyFilters();
    }

    clearFilters(event) {
        if (event) event.preventDefault();
        this.currentFilterValue = 'all';
        if (this.hasSearchInputTarget) {
            this.searchInputTarget.value = '';
        }
        this.applyFilters();
    }

    changeDate(event) {
        const value = event.currentTarget.value;
        if (!value) return;
        const url = new URL(window.location.href);
        url.searchParams.set('fecha', value);
        window.location.href = url.toString();
    }

    async reloadBoard() {
        if (!this.partialUrlValue || !this.hasBoardTarget) {
            window.location.reload();
            return;
        }

        if (this.abortController) {
            this.abortController.abort();
        }
        this.abortController = new AbortController();

        const savedScroll = window.scrollY;
        try {
            const sep = this.partialUrlValue.includes('?') ? '&' : '?';
            const response = await fetch(`${this.partialUrlValue}${sep}_ts=${Date.now()}`, {
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                cache: 'no-store',
                signal: this.abortController.signal
            });

            if (response.ok) {
                this.boardTarget.innerHTML = await response.text();
                this.syncKpisFromBoard();
                this.applyFilters();
                window.scrollTo({ top: savedScroll });
            } else {
                window.location.reload();
            }
        } catch (error) {
            if (error.name !== 'AbortError') {
                window.location.reload();
            }
        }
    }

    syncKpisFromBoard() {
        const payloadEl = this.boardTarget.querySelector('[data-agenda-kpis]');
        if (!payloadEl) return;

        try {
            const kpis = JSON.parse(payloadEl.dataset.agendaKpis || '{}');
            Object.entries(kpis).forEach(([key, val]) => {
                this.element.querySelectorAll(`[data-kpi-target="${key}"]`).forEach((el) => {
                    el.textContent = String(val);
                });
            });
        } catch (e) {
            // Ignorar payload inválido
        }
    }

    applyFilters() {
        const filter = this.currentFilterValue || 'all';
        const query = this.hasSearchInputTarget
            ? this.normalize(this.searchInputTarget.value)
            : '';

        this.filterBtnTargets.forEach((btn) => {
            const isActive = (btn.dataset.filter || 'all') === filter;
            btn.classList.toggle('active', isActive);
            btn.setAttribute('aria-selected', isActive ? 'true' : 'false');
        });

        let totalVisible = 0;

        this.roomPanelTargets.forEach((panel) => {
            const cards = panel.querySelectorAll('[data-cirugia-agenda-target="surgeryCard"]');
            let roomVisible = 0;

            cards.forEach((card) => {
                const stateGroup = card.dataset.stateGroup || '';
                const isUnassigned = card.dataset.unassigned === 'true';
                const searchText = this.normalize(card.dataset.search || '');

                let matchesFilter = true;
                if (filter === 'active') {
                    matchesFilter = stateGroup === 'active';
                } else if (filter === 'programada') {
                    matchesFilter = stateGroup === 'programada';
                } else if (filter === 'unassigned') {
                    matchesFilter = isUnassigned;
                } else if (filter === 'finished') {
                    matchesFilter = stateGroup === 'finished';
                }

                const matchesQuery = query === '' || searchText.includes(query);
                const visible = matchesFilter && matchesQuery;

                card.classList.toggle('d-none', !visible);
                if (visible) {
                    roomVisible++;
                    totalVisible++;
                }
            });

            const isFiltering = filter !== 'all' || query !== '';
            const showPanel = isFiltering ? roomVisible > 0 : true;
            panel.classList.toggle('d-none', !showPanel);
        });

        if (this.hasEmptyFilterNoticeTarget) {
            const isFiltering = filter !== 'all' || query !== '';
            this.emptyFilterNoticeTarget.classList.toggle('d-none', !(isFiltering && totalVisible === 0));
        }
    }

    normalize(str) {
        return String(str || '')
            .toLowerCase()
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .trim();
    }
}
