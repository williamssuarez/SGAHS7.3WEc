import $ from 'jquery';

function normalizeSearchText(value) {
    return String(value || '')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .trim();
}

function isSafeAvatarUrl(url) {
    return typeof url === 'string' && /^(\/(?!\/)|https?:\/\/)/i.test(url);
}

function deriveInitials(name) {
    const parts = String(name || '').trim().split(/\s+/).filter(Boolean);
    if (parts.length === 0) return 'DR';
    if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase();
    return (parts[0][0] + parts[1][0]).toUpperCase();
}

function renderDoctorOption(item) {
    if (!item || item.loading) {
        return item?.text || 'Cargando...';
    }

    if (!item.id) {
        const emptyRow = document.createElement('span');
        emptyRow.className = 'apple-doctor-opt apple-doctor-opt--empty';
        const emptyLabel = document.createElement('span');
        emptyLabel.className = 'apple-doctor-opt__name';
        emptyLabel.textContent = item.text || '';
        emptyRow.appendChild(emptyLabel);
        return emptyRow;
    }

    if (!item.element) {
        return item.text || '';
    }

    const ds = item.element.dataset || {};
    const name = ds.name || item.text || 'Médico';
    const doc = ds.doc || '';
    const specs = ds.specs || '';
    const initials = ds.initials || deriveInitials(name);
    const avatarUrl = ds.avatar || '';

    const row = document.createElement('span');
    row.className = 'apple-doctor-opt';

    const avatar = document.createElement('span');
    avatar.className = 'apple-doctor-avatar apple-doctor-avatar--sm';
    avatar.setAttribute('aria-hidden', 'true');

    const initialsEl = document.createElement('span');
    initialsEl.className = 'apple-doctor-avatar__initials';
    initialsEl.textContent = initials;

    if (isSafeAvatarUrl(avatarUrl)) {
        const img = document.createElement('img');
        img.className = 'apple-doctor-avatar__img';
        img.alt = '';
        img.src = avatarUrl;
        img.addEventListener('error', () => {
            img.remove();
            avatar.appendChild(initialsEl);
        }, { once: true });
        avatar.appendChild(img);
    } else {
        avatar.appendChild(initialsEl);
    }
    row.appendChild(avatar);

    const meta = document.createElement('span');
    meta.className = 'apple-doctor-opt__meta';

    const nameEl = document.createElement('span');
    nameEl.className = 'apple-doctor-opt__name';
    nameEl.textContent = name;
    meta.appendChild(nameEl);

    const subParts = [doc, specs].filter(Boolean);
    if (subParts.length > 0) {
        const subEl = document.createElement('span');
        subEl.className = 'apple-doctor-opt__sub apple-tabular-nums';
        subEl.textContent = subParts.join(' · ');
        meta.appendChild(subEl);
    }

    row.appendChild(meta);
    return row;
}

function renderDoctorSelection(item) {
    if (!item) return '';
    return item.element?.dataset?.name || item.text || '';
}

function doctorMatcher(params, data) {
    const term = normalizeSearchText(params?.term);
    if (!term) {
        return data;
    }

    if (!data.id) {
        return normalizeSearchText(data.text).includes(term) ? data : null;
    }

    const ds = data.element?.dataset || {};
    const haystack = normalizeSearchText(
        `${ds.name || ''} ${data.text || ''} ${ds.doc || ''} ${ds.specs || ''}`
    );
    const tokens = term.split(/\s+/).filter(Boolean);
    return tokens.every((token) => haystack.includes(token)) ? data : null;
}

export function initDoctorSelect2(selectEl, { placeholder = null } = {}) {
    if (!selectEl) return null;
    const jq = window.jQuery || $;
    if (!jq || !jq.fn || !jq.fn.select2) return null;

    const $el = jq(selectEl);
    if ($el.data('select2')) {
        $el.select2('destroy');
    }

    const opts = {
        theme: 'bootstrap-5',
        width: '100%',
        language: 'es',
        minimumResultsForSearch: 0,
        dropdownCssClass: 'apple-doctor-select2-dropdown',
        templateResult: renderDoctorOption,
        templateSelection: renderDoctorSelection,
        matcher: doctorMatcher
    };

    if (placeholder) {
        opts.placeholder = placeholder;
    }

    const $modal = $el.closest('.modal');
    if ($modal.length) {
        opts.dropdownParent = $modal;
    }

    $el.select2(opts);
    return $el;
}

export function destroyDoctorSelect2(selectEl) {
    if (!selectEl) return;
    const jq = window.jQuery || $;
    if (!jq || !jq.fn || !jq.fn.select2) return;

    const $el = jq(selectEl);
    if ($el.data('select2')) {
        $el.select2('destroy');
    }
}
