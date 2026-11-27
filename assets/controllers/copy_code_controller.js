import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static values = {
        code: String
    };

    static targets = ['label', 'icon'];

    disconnect() {
        if (this.resetTimer) {
            clearTimeout(this.resetTimer);
        }
    }

    async copy() {
        const text = (this.codeValue || '').trim();
        if (!text) return;

        let copied = false;
        if (navigator.clipboard && window.isSecureContext) {
            try {
                await navigator.clipboard.writeText(text);
                copied = true;
            } catch {
                copied = false;
            }
        }

        if (!copied) {
            const temp = document.createElement('textarea');
            temp.value = text;
            temp.setAttribute('readonly', '');
            temp.style.position = 'fixed';
            temp.style.opacity = '0';
            document.body.appendChild(temp);
            temp.select();
            try {
                copied = document.execCommand('copy');
            } catch {
                copied = false;
            }
            document.body.removeChild(temp);
        }

        if (copied && this.hasLabelTarget) {
            const originalLabel = this.labelTarget.dataset.originalLabel || this.labelTarget.textContent;
            this.labelTarget.dataset.originalLabel = originalLabel;
            this.labelTarget.textContent = 'Copiado';

            if (this.hasIconTarget) {
                this.iconTarget.className = 'bi bi-check2';
            }

            clearTimeout(this.resetTimer);
            this.resetTimer = setTimeout(() => {
                this.labelTarget.textContent = originalLabel;
                if (this.hasIconTarget) {
                    this.iconTarget.className = 'bi bi-clipboard';
                }
            }, 1800);
        }
    }
}
