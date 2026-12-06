// assets/controllers/auto_refresh_controller.js
import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static values = {
        interval: { type: Number, default: 30000 },
        partialUrl: { type: String, default: '' },
        mercureUrl: { type: String, default: '' }
    };

    static targets = ['content', 'clock', 'lastSync', 'fullscreenIcon'];

    connect() {
        this.abortController = null;
        this.isRefreshing = false;
        this.eventSource = null;
        this.mercureDebounce = null;

        this.updateClock();
        if (this.hasClockTarget) {
            this.clockTimer = setInterval(() => this.updateClock(), 1000);
        }

        if (this.intervalValue > 0) {
            this.timer = setInterval(() => {
                if (!document.hidden) {
                    this.refresh();
                }
            }, this.intervalValue);
        }

        if (this.mercureUrlValue && this.partialUrlValue) {
            try {
                this.eventSource = new EventSource(this.mercureUrlValue);
                this.eventSource.onmessage = () => {
                    clearTimeout(this.mercureDebounce);
                    this.mercureDebounce = setTimeout(() => this.refresh(), 120);
                };
                this.eventSource.onerror = () => {};
            } catch (e) {
                // Fallback silencioso al respaldo temporal si EventSource falla
            }
        }

        this.onVisibilityChange = () => {
            if (!document.hidden && this.partialUrlValue && this.hasContentTarget) {
                this.refresh();
            }
        };
        document.addEventListener('visibilitychange', this.onVisibilityChange);

        this.onFullscreenChange = () => this.syncFullscreenIcon();
        document.addEventListener('fullscreenchange', this.onFullscreenChange);
        this.syncFullscreenIcon();
    }

    disconnect() {
        if (this.timer) clearInterval(this.timer);
        if (this.clockTimer) clearInterval(this.clockTimer);
        if (this.mercureDebounce) clearTimeout(this.mercureDebounce);
        if (this.eventSource) {
            this.eventSource.close();
            this.eventSource = null;
        }
        if (this.abortController) this.abortController.abort();
        if (this.onVisibilityChange) {
            document.removeEventListener('visibilitychange', this.onVisibilityChange);
        }
        if (this.onFullscreenChange) {
            document.removeEventListener('fullscreenchange', this.onFullscreenChange);
        }
    }

    async refresh() {
        if (!this.partialUrlValue || !this.hasContentTarget) {
            window.location.reload();
            return;
        }

        if (this.isRefreshing) {
            return;
        }

        this.isRefreshing = true;
        this.abortController = new AbortController();

        try {
            const separator = this.partialUrlValue.includes('?') ? '&' : '?';
            const url = `${this.partialUrlValue}${separator}_ts=${Date.now()}`;
            const response = await fetch(url, {
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                cache: 'no-store',
                signal: this.abortController.signal
            });

            if (response.ok) {
                const html = await response.text();
                if (html.trim() !== '') {
                    this.contentTarget.innerHTML = html;
                    this.updateLastSync();
                }
            }
        } catch (error) {
            if (error.name !== 'AbortError') {
                // Mantener vista actual sin interrumpir la pizarra en errores transitorios de red
            }
        } finally {
            this.isRefreshing = false;
            this.abortController = null;
        }
    }

    updateClock() {
        if (!this.hasClockTarget) return;

        const now = new Date();
        const formattedDate = new Intl.DateTimeFormat('es-ES', {
            day: '2-digit',
            month: '2-digit',
            year: 'numeric'
        }).format(now);
        const formattedTime = new Intl.DateTimeFormat('es-ES', {
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
            hour12: false
        }).format(now);

        this.clockTargets.forEach((el) => {
            el.textContent = `${formattedDate} · ${formattedTime}`;
        });
    }

    updateLastSync() {
        if (!this.hasLastSyncTarget) return;
        const formattedTime = new Intl.DateTimeFormat('es-ES', {
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
            hour12: false
        }).format(new Date());

        this.lastSyncTargets.forEach((el) => {
            el.textContent = `Actualizado ${formattedTime}`;
        });
    }

    async toggleFullscreen(event) {
        if (event) event.preventDefault();
        try {
            if (!document.fullscreenElement) {
                await document.documentElement.requestFullscreen();
            } else {
                await document.exitFullscreen();
            }
        } catch (e) {
            // Navegadores sin soporte o bloqueado por política de usuario
        }
    }

    syncFullscreenIcon() {
        if (!this.hasFullscreenIconTarget) return;
        const isFullscreen = Boolean(document.fullscreenElement);
        this.fullscreenIconTargets.forEach((icon) => {
            icon.className = isFullscreen ? 'bi bi-fullscreen-exit' : 'bi bi-fullscreen';
        });
    }
}
