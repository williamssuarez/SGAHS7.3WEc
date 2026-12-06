/*
 * Welcome to your app's main JavaScript file!
 *
 * We recommend including the built version of this JavaScript file
 * (and its CSS file) in your base layout (base.html.twig).
 */

// any CSS you import will output into a single css file (app.css in this case)
import './styles/app.css';
import './styles/patient_portal_apple.scss';
import 'overlayscrollbars/styles/overlayscrollbars.css';
import 'bootstrap/dist/css/bootstrap.min.css';
import 'bootstrap-icons/font/bootstrap-icons.css';
import '@fortawesome/fontawesome-free/css/all.min.css'
import 'datatables.net-bs5/css/dataTables.bootstrap5.min.css';
import 'datatables.net-responsive-bs5/css/responsive.bootstrap5.css';
import 'select2/dist/css/select2.min.css';
import 'select2-bootstrap-5-theme/dist/select2-bootstrap-5-theme.min.css';
import 'jsvectormap/dist/jsvectormap.css';
import 'apexcharts/dist/apexcharts.css';
import 'admin-lte/dist/css/adminlte.css';
import 'viewerjs/dist/viewer.css';

// js goes here
import './stimulus_bootstrap'
import $ from 'jquery';
// Exponer jQuery globalmente para modales/widgets compartidos fuera de módulos Webpack
window.$ = window.jQuery = $;
import {OverlayScrollbars} from 'overlayscrollbars';
import * as bootstrap from 'bootstrap';
import '@fortawesome/fontawesome-free/js/all';
import 'admin-lte/dist/js/adminlte';
import 'datatables.net-bs5';
import 'datatables.net-responsive-bs5';
import '../public/bundles/datatables/js/datatables.js';
import 'select2';
import {Sortable} from 'sortablejs';
import 'jsvectormap';
import 'apexcharts';
import {Calendar} from '@fullcalendar/core';
import dayGridPlugin from '@fullcalendar/daygrid';
import interactionPlugin from '@fullcalendar/interaction';
import timeGridPlugin from '@fullcalendar/timegrid';
import esLocale from '@fullcalendar/core/locales/es';
import Swal from 'sweetalert2';
import Viewer from 'viewerjs';

/* SWEETALERTS START */
function softDeleteRecord(deleteUrl, csrfToken) {
    Swal.fire({
        title: '¿Eliminar Registro?',
        text: 'Está a punto de marcar este registro como inactivo. ¿Desea continuar?',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#d33',
        cancelButtonColor: '#3085d6',
        confirmButtonText: 'Sí, Eliminar',
        cancelButtonText: 'Cancelar'
    }).then((result) => {
        if (result.isConfirmed) {
            //loading
            Swal.fire({
                title: 'Eliminando...',
                text: 'Por favor espere mientras se procesa la solicitud.',
                allowOutsideClick: false,
                didOpen: () => {
                    Swal.showLoading();
                }
            });

            $.ajax({
                url: deleteUrl, // Use the URL passed as the first argument
                type: 'POST',
                data: {
                    _token: csrfToken
                },
                success: function(response) {
                    Swal.fire({
                        title: '¡Eliminado!',
                        text: 'El registro ha sido marcado como inactivo.',
                        icon: 'success',
                        confirmButtonColor: '#3085d6',
                        confirmButtonText: 'Ok'
                    }).then(() => {
                        window.location.reload();
                    });
                },
                error: function(xhr, status, error) {
                    Swal.fire(
                        'Error!',
                        'No se pudo completar la operación: ' + xhr.responseText,
                        'error'
                    );
                }
            });
        }
    });
}
window.softDeleteRecord = softDeleteRecord;
function deleteFile(deleteUrl, csrfToken) {
    Swal.fire({
        title: '¿Eliminar Archivo?',
        text: 'Está a punto de eliminar un archivo, esta accion no se puede revertir. ¿Desea continuar?',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#d33',
        cancelButtonColor: '#3085d6',
        confirmButtonText: 'Sí, Eliminar',
        cancelButtonText: 'Cancelar'
    }).then((result) => {
        if (result.isConfirmed) {
            //loading
            Swal.fire({
                title: 'Eliminando...',
                text: 'Por favor espere mientras se procesa la solicitud.',
                allowOutsideClick: false,
                didOpen: () => {
                    Swal.showLoading();
                }
            });

            $.ajax({
                url: deleteUrl, // Use the URL passed as the first argument
                type: 'POST',
                data: {
                    _token: csrfToken
                },
                success: function(response) {
                    Swal.fire({
                        title: '¡Eliminado!',
                        text: 'El archivo ha sido eliminado definitivamente.',
                        icon: 'success',
                        confirmButtonColor: '#3085d6',
                        confirmButtonText: 'Ok'
                    }).then(() => {
                        window.location.reload();
                    });
                },
                error: function(xhr, status, error) {
                    Swal.fire(
                        'Error!',
                        'No se pudo completar la operación: ' + xhr.responseText,
                        'error'
                    );
                }
            });
        }
    });
}
window.deleteFile = deleteFile;
/* SWEETALERTS END */

$(document).ready(function () {
    $('.dtHere').DataTable({
        pageLength: 5,
        lengthMenu: [[5, 10, 20, 50, -1], [5, 10, 20, 50, 'All']],
        autoWidth: false,
        language: {
            decimal: "",
            emptyTable: "No hay datos disponibles en la tabla",
            info: "Mostrando _START_ a _END_ de _TOTAL_ registros",
            infoEmpty: "Mostrando 0 a 0 de 0 registros",
            infoFiltered: "(filtrado de _MAX_ registros totales)",
            lengthMenu: "Mostrar _MENU_ registros",
            loadingRecords: "Cargando...",
            processing: "Procesando...",
            search: "",
            searchPlaceholder: "Buscar registros...",
            zeroRecords: "No se encontraron resultados",
        },
        responsive: true,
    });

    $('.dtHereServer').each(function() {
        var dtConfigStr = $(this).attr('data-dt-config');
        if (dtConfigStr) {
            var dtConfig = JSON.parse(dtConfigStr);
            var customLen = parseInt($(this).attr('data-page-length'), 10);
            $(this).initDataTables(dtConfig, {
                pageLength: Number.isFinite(customLen) && customLen > 0 ? customLen : 5,
                lengthMenu: [[5, 10, 20, 50, -1], [5, 10, 20, 50, 'All']],
                searching: true,
                autoWidth: false,
                dom: "<'row mt-3'<'col-sm-12 col-md-6'l><'col-sm-12 col-md-6'f>><'row'<'col-sm-12'tr>><'row'<'col-sm-12 col-md-5'i><'col-sm-12 col-md-7'p>>",
                language: {
                    decimal: "",
                    emptyTable: "No hay datos disponibles en la tabla",
                    info: "Mostrando _START_ a _END_ de _TOTAL_ registros",
                    infoEmpty: "Mostrando 0 a 0 de 0 registros",
                    infoFiltered: "(filtrado de _MAX_ registros totales)",
                    lengthMenu: "Mostrar _MENU_ registros",
                    loadingRecords: "Cargando...",
                    processing: "Procesando...",
                    search: "",
            searchPlaceholder: "Buscar registros...",
                    zeroRecords: "No se encontraron resultados",
                },
                responsive: true,
            });
        }
    });

    // Helper to init Select2 on DataTables length menus with Apple style
    function initDataTableLengthSelect2(container) {
        var $ctx = container ? $(container) : $(document);
        $ctx.find('.dt-length select, .dataTables_length select').each(function() {
            var $select = $(this);
            if (!$select.hasClass('select2-hidden-accessible')) {
                $select.select2({
                    theme: "bootstrap-5",
                    width: "auto",
                    dropdownAutoWidth: true,
                    minimumResultsForSearch: Infinity
                });
            }
        });
    }

    // ======================================================================
    // Universal Auto-Recalculate for DataTables Responsive (Uncollapse Bug Fix)
    // ======================================================================
    var dtResizeTimer = null;
    function recalcAllDataTables() {
        clearTimeout(dtResizeTimer);
        dtResizeTimer = setTimeout(function () {
            if ($.fn.dataTable) {
                try {
                    $.fn.dataTable.tables({ visible: true, api: true }).columns.adjust().responsive.recalc();
                } catch (e) {
                    // Ignore transient errors
                }
            }
        }, 100);
    }

    // 1. Window resize, orientation change & Bootstrap tabs/collapse
    $(window).on('resize orientationchange', recalcAllDataTables);
    $(document).on('shown.bs.tab shown.bs.collapse', recalcAllDataTables);

    // 2. AdminLTE 4 Sidebar collapse / expand events and button clicks
    $(document).on('collapsed.lte.sidebar expanded.lte.sidebar', function () {
        setTimeout(recalcAllDataTables, 340);
    });
    $(document).on('click', '[data-lte-toggle="sidebar"], .apple-sidebar-toggle-btn', function () {
        setTimeout(recalcAllDataTables, 340);
    });

    // 3. ResizeObserver for fluid container width changes (split-screen, devtools, zoom)
    var dtContainerObserver = null;
    if (window.ResizeObserver) {
        var lastObservedWidths = new WeakMap();
        dtContainerObserver = new ResizeObserver(function (entries) {
            var hasRealWidthChange = false;
            for (var i = 0; i < entries.length; i++) {
                var target = entries[i].target;
                var currentWidth = Math.round(entries[i].contentRect.width);
                var prevWidth = lastObservedWidths.get(target);

                if (currentWidth > 0 && (prevWidth === undefined || Math.abs(currentWidth - prevWidth) >= 4)) {
                    lastObservedWidths.set(target, currentWidth);
                    hasRealWidthChange = true;
                }
            }
            if (hasRealWidthChange) {
                recalcAllDataTables();
            }
        });

        document.querySelectorAll('.apple-table-card, .dtHereServer, .dataTables_wrapper, .dt-container').forEach(function (el) {
            dtContainerObserver.observe(el);
        });
    }

    $(document).on('init.dt', function (e, settings) {
        var api = new $.fn.dataTable.Api(settings);
        var container = api.table().container();
        initDataTableLengthSelect2(container);
        if (dtContainerObserver && container) {
            dtContainerObserver.observe(container);
        }
    });

    initDataTableLengthSelect2();

    // Helper to init select2 fixing modal focus issues and width bugs
    function initSelect2($elements, extraOptions = {}) {
        $elements.each(function() {
            let $el = $(this);
            let options = {
                theme: "bootstrap-5",
                width: $el.data('width') ? $el.data('width') : $el.hasClass('w-100') ? '100%' : 'style',
                placeholder: $el.data('placeholder'),
                language: "es"
            };
            
            // Fix for modals!
            let $modal = $el.closest('.modal');
            if ($modal.length) {
                options.dropdownParent = $modal;
            }

            Object.assign(options, extraOptions);
            $el.select2(options);
        });
    }

    //Select 2 with ajax search (supports per-element data-ajax-url, data-scope, data-min-input, data-allow-clear)
    $('.ajaxSrchSelect').each(function() {
        let $el = $(this);
        let ajaxUrl = $el.data('ajax-url') || '/paciente/autocomplete-paciente';
        let minInputAttr = $el.data('min-input');
        let minInput = minInputAttr !== undefined ? parseInt(minInputAttr, 10) : 3;
        let allowClear = Boolean($el.data('allow-clear'));

        initSelect2($el, {
            ajax: {
                url: ajaxUrl,
                dataType: 'json',
                delay: 250,
                data: function (params) {
                    const query = { q: params.term };
                    const scope = $el.data('scope');
                    if (scope) {
                        query.scope = scope;
                    }
                    return query;
                },
                processResults: function (data) {
                    return { results: data.results || [] };
                },
                cache: true
            },
            minimumInputLength: Number.isFinite(minInput) ? minInput : 3,
            allowClear: allowClear
        });
    });

    //Select 2 with search
    initSelect2($('.srchSelect'));

    //Select 2 without search
    initSelect2($('.noSrchSelect'), { minimumResultsForSearch: Infinity });

    // Fix global cross-browser (Chromium/Brave/Chrome/Edge/Firefox/Safari):
    // En Chromium moderno, hacer clic en <label for="..."> o <label><select>...</label>
    // dispara la activación nativa sobre el <select class="select2-hidden-accessible">,
    // abriendo el menú nativo sin estilos del SO en lugar del widget Select2.
    if (!window.__sgahsSelect2LabelInterceptorBound) {
        window.__sgahsSelect2LabelInterceptorBound = true;

        const resolveSelect2FromLabel = (label) => {
            if (!label) return null;
            let target = null;
            const forId = label.getAttribute('for');
            if (forId) {
                const scope = label.closest('form, .modal, .swal2-container');
                const esc = (typeof CSS !== 'undefined' && typeof CSS.escape === 'function')
                    ? CSS.escape(forId)
                    : forId;
                try {
                    target = (scope ? scope.querySelector(`#${esc}`) : null) || document.getElementById(forId);
                } catch (err) {
                    target = document.getElementById(forId);
                }
            } else {
                target = label.querySelector('select.select2-hidden-accessible');
            }
            if (!target || target.tagName !== 'SELECT' || !target.classList.contains('select2-hidden-accessible')) {
                return null;
            }
            return target;
        };

        let select2LabelPending = null;

        document.addEventListener('mousedown', (e) => {
            if (e.button !== 0) {
                select2LabelPending = null;
                return;
            }
            const label = e.target.closest('label');
            if (!label || e.target.closest('.select2-container, .select2-dropdown')) {
                select2LabelPending = null;
                return;
            }
            const target = resolveSelect2FromLabel(label);
            if (!target) {
                select2LabelPending = null;
                return;
            }
            const $target = $(target);
            const s2 = $target.data('select2');
            select2LabelPending = {
                target,
                wasOpen: Boolean(
                    s2 && typeof s2.isOpen === 'function'
                        ? s2.isOpen()
                        : $target.next('.select2-container').hasClass('select2-container--open')
                )
            };
        }, true);

        document.addEventListener('click', (e) => {
            const directSelect = e.target.closest('select.select2-hidden-accessible');
            if (directSelect) {
                e.preventDefault();
                e.stopPropagation();
                if (!directSelect.disabled && !directSelect.closest('fieldset[disabled]')) {
                    const $sel = $(directSelect);
                    const s2 = $sel.data('select2');
                    if (s2 && typeof s2.isOpen === 'function' && s2.isOpen()) {
                        $sel.select2('close');
                    } else {
                        $sel.next('.select2-container').find('.select2-selection').trigger('focus');
                        $sel.select2('open');
                    }
                }
                return;
            }

            const label = e.target.closest('label');
            if (!label) return;
            const target = resolveSelect2FromLabel(label);
            if (!target) return;

            // Cancelar siempre la activación nativa del <select> manteniendo el atributo for/id accesible
            e.preventDefault();

            if (e.target.closest('.select2-container, .select2-dropdown')) {
                select2LabelPending = null;
                return;
            }

            const pending = select2LabelPending && select2LabelPending.target === target
                ? select2LabelPending
                : null;
            select2LabelPending = null;

            if (target.disabled || target.closest('fieldset[disabled]')) {
                return;
            }

            const $target = $(target);
            if (pending && pending.wasOpen) {
                $target.select2('close');
            } else {
                $target.next('.select2-container').find('.select2-selection').trigger('focus');
                $target.select2('open');
            }
        }, true);
    }

    //make inputs number only
    $('.number-only').on('keypress keyup blur', function (e) {
        // Remove non-digit characters if pasted/typed
        $(this).val($(this).val().replace(/[^\d].+/, ""));

        // Prevent key presses that are not digits (0-9)
        if ((e.which < 48 || e.which > 57)) {
            e.preventDefault();
        }
    });

    // --- Start Event Listeners for tabs ---
    let isProgrammaticSwitch = false;
    const tabList = $('#formTab button');
    let currentTabIndex = 0;
    const totalTabs = tabList.length;
    const progressBarInner = $('#form-progress-bar'); // Target the inner bar element
    const progressBarWrapper = progressBarInner.closest('.progress'); // Target the wrapper for aria attributes

    /**
     * Updates the visibility of the navigation buttons based on the current tab.
     */
    function updateNavButtons() {
        const isFirstTab = (currentTabIndex === 0);
        const isLastTab = (currentTabIndex === totalTabs - 1);

        // Hide/Show Previous button
        if (isFirstTab){
            if ($("#prev-tab").is("[disabled]") === false) {
                $('#prev-tab').attr('disabled', 'disabled');
            }
        }

        if (!isFirstTab){
            $('#prev-tab').removeAttr('disabled');
        }

        // Manage Next/Submit button visibility
        if (isLastTab) {
            $('#next-tab').hide();      // Hide "Next"
            $('#submit-form').show();   // Show "Guardar"
        } else {
            $('#next-tab').show();      // Show "Next"
            $('#submit-form').hide();   // Hide "Guardar"
        }
    }

    /**
     * Calculates and updates the progress bar width and aria attributes inside the tab forms.
     */
    function updateProgressBar() {
        //idk how this shit works but it's neat
        // 1. Calculate Percentage
        // (currentTabIndex + 1) because the index is 0-based, and we want to show 100% on the last tab.
        // We subtract 1 from totalTabs because the progress is based on the number of steps *between* tabs.
        const progressSteps = totalTabs - 1;
        // Calculate percentage (clamped between 0 and 100)
        let percentage = (currentTabIndex / progressSteps) * 100;
        percentage = Math.max(0, Math.min(100, percentage)); // Ensure it's between 0 and 100

        // 2. Apply Updates
        progressBarInner.css('width', percentage + '%');

        // Update accessibility attributes
        progressBarWrapper.attr('aria-valuenow', Math.round(percentage));

        // Optional: Update the visual label if desired (Bootstrap 5 requires a label inside the bar)
        // progressBarInner.text(Math.round(percentage) + '%');
    }

    /**
     * Switches to the specified tab index.
     */
    function goToTab(index) {
        if (index >= 0 && index < totalTabs) {
            // 1. SET THE FLAG before initiating the programmatic switch
            isProgrammaticSwitch = true;
            currentTabIndex = index;

            // Get the Bootstrap button element for the new tab
            const newTabButton = tabList.eq(index);

            // Use the Bootstrap JavaScript API to show the tab
            const tab = new bootstrap.Tab(newTabButton[0]);
            tab.show();

            // Update button visibility
            isProgrammaticSwitch = false;
            updateProgressBar();
            updateNavButtons();
        }
    }

    // Initialize on page load (starts on tab 0)
    updateNavButtons();
    updateProgressBar();

    //Prevent free navigation between tabs
    $('#formTab').on('show.bs.tab', 'button', function(e) {
        if (isProgrammaticSwitch === true) {
            // If the flag is set, this event was triggered by our goToTab function.
            // We do NOTHING, allowing the tab switch to complete.
            //console.log('Programmatic switch detected. Allowing tab to show.');
            return;
        }

        // If the flag is FALSE, this was a manual user_internal click (or external, unwanted event).
        e.preventDefault();
        //console.log('Free tab toggle attempted and blocked finely');
    });

    // Handle "Next" button click
    $('#next-tab').on('click', function() {
        // NOTE: You can add form validation logic here before advancing:
        // if (validateCurrentTab() == true) {
        //     goToTab(currentTabIndex + 1);
        // }
        goToTab(currentTabIndex + 1);
    });

    // Handle "Previous" button click
    $('#prev-tab').on('click', function() {
        goToTab(currentTabIndex - 1);
    });

    // Optional: Keep the current index updated if the tab is changed externally
    tabList.on('shown.bs.tab', function (e) {
        const targetId = $(e.target).attr('id'); // e.g., "tab2"
        currentTabIndex = tabList.index(e.target);
        updateNavButtons();
    });
    // ---End of Event Listeners for tabs ---

    // ---Start of Viewer.js definition ---
    /* Overlayscrollbars config start */
    const SELECTOR_SIDEBAR_WRAPPER = '.sidebar-wrapper';
    const container = document.getElementById('photo-container');
    if (container) {
        // 1. Declare the variable that will hold the Viewer instance
        let viewerInstance;

        // 2. Initialize the Viewer, assigning the instance to the variable
        viewerInstance = new Viewer(container, {
            inline: false,
            title: false,
            navbar: false,
            zIndex: 9999,

            url(image) {
                return image.getAttribute('data-original');
            },

            toolbar: {
                zoomIn: true,
                zoomOut: true,
                oneToOne: true,
                reset: true,
                download: {
                    show: true,
                    title: 'Descargar',
                    content: '<i class="bi bi-download"></i>',
                    click: function () {
                            // This logic is already proven to work:
                            const imageUrl = viewerInstance.image.src;
                            const filename = imageUrl.substring(imageUrl.lastIndexOf('/') + 1);

                            const link = document.createElement('a');
                            link.href = imageUrl;
                            link.download = filename;

                            document.body.appendChild(link);
                            link.click();
                            document.body.removeChild(link);
                        }
                    },

                rotateLeft: true,
                rotateRight: true,
                flipHorizontal: true,
                flipVertical: true,
            },
        });
    }
    // ---End of Viewer.js definition ---

    //OverlayScrollbars
    const sidebarWrapper = document.querySelector(SELECTOR_SIDEBAR_WRAPPER);
    if (sidebarWrapper) {//check
        OverlayScrollbars(sidebarWrapper, {
            scrollbars: {
                theme: 'os-theme-light',
                autoHide: 'leave',
                clickScroll: true,
            },
        });
    }
});

/*new Sortable(document.querySelector('.connectedSortable'), {
    group: 'shared',
    handle: '.card-header',
});

const cardHeaders = document.querySelectorAll('.connectedSortable .card-header');
cardHeaders.forEach((cardHeader) => {
    cardHeader.style.cursor = 'move';
});*/

//ALL DOMCONTENTLOADED EVENTS GO HERE
document.addEventListener('DOMContentLoaded', function () {
    //console.log('IT LOADS CORRECTLY SO IDK WHATS WRONG');

    //fullcalendar
    var calendarEl = document.getElementById('calendar');
    if (calendarEl) {
        var calendar = new Calendar(calendarEl, {
            // 1. Register the plugins you imported
            plugins: [ dayGridPlugin, interactionPlugin, timeGridPlugin ],
            locales: [ esLocale ],

            // 2. Set the initial view and other options
            initialView: 'dayGridMonth',
            headerToolbar: {
                left: 'prev,next today',
                center: 'title',
                right: 'dayGridMonth,timeGridWeek,timeGridDay'
            },
            locale: 'es',

            // 3. Add sample data
            events: [
                { title: 'Meeting', start: '2025-11-14' },
                { title: 'Project Deadline', start: '2025-11-20', end: '2025-11-22' }
            ]
        });

        // 4. Render the calendar
        calendar.render();
    }

    // Universal Apple Alert Dismissal with fluid spring collapse
    $(document).on('click', '[data-bs-dismiss="alert"], .apple-alert .btn-close, .alert .btn-close', function (e) {
        const $btn = $(this);
        const $alert = $btn.closest('.apple-alert, .alert');
        if ($alert.length) {
            e.preventDefault();
            e.stopPropagation();

            const currentHeight = $alert.outerHeight();
            $alert.css({
                maxHeight: currentHeight + 'px',
                overflow: 'hidden'
            });

            // Force reflow
            if ($alert[0]) {
                void $alert[0].offsetHeight;
            }

            $alert.addClass('apple-alert-dismissing');

            setTimeout(function () {
                $alert.css({
                    maxHeight: '0',
                    paddingTop: '0',
                    paddingBottom: '0',
                    marginTop: '0',
                    marginBottom: '0',
                    borderTopWidth: '0',
                    borderBottomWidth: '0'
                });

                setTimeout(function () {
                    $alert.remove();
                }, 260);
            }, 140);
        }
    });
});
/* Overlayscrollbars config end */

// World map by jsVectorMap
/*new jsVectorMap({
    selector: '#world-map',
    map: 'world',
});

// Sparkline charts
const option_sparkline1 = {
    series: [
        {
            data: [1000, 1200, 920, 927, 931, 1027, 819, 930, 1021],
        },
    ],
    chart: {
        type: 'area',
        height: 50,
        sparkline: {
            enabled: true,
        },
    },
    stroke: {
        curve: 'straight',
    },
    fill: {
        opacity: 0.3,
    },
    yaxis: {
        min: 0,
    },
    colors: ['#DCE6EC'],
};

const sparkline1 = new ApexCharts(document.querySelector('#sparkline-1'), option_sparkline1);
sparkline1.render();

const option_sparkline2 = {
    series: [
        {
            data: [515, 519, 520, 522, 652, 810, 370, 627, 319, 630, 921],
        },
    ],
    chart: {
        type: 'area',
        height: 50,
        sparkline: {
            enabled: true,
        },
    },
    stroke: {
        curve: 'straight',
    },
    fill: {
        opacity: 0.3,
    },
    yaxis: {
        min: 0,
    },
    colors: ['#DCE6EC'],
};

const sparkline2 = new ApexCharts(document.querySelector('#sparkline-2'), option_sparkline2);
sparkline2.render();

const option_sparkline3 = {
    series: [
        {
            data: [15, 19, 20, 22, 33, 27, 31, 27, 19, 30, 21],
        },
    ],
    chart: {
        type: 'area',
        height: 50,
        sparkline: {
            enabled: true,
        },
    },
    stroke: {
        curve: 'straight',
    },
    fill: {
        opacity: 0.3,
    },
    yaxis: {
        min: 0,
    },
    colors: ['#DCE6EC'],
};

const sparkline3 = new ApexCharts(document.querySelector('#sparkline-3'), option_sparkline3);
sparkline3.render();*/

/*Color Mode Toggler Start*/
//CLAUSURADO DEBIDO A QUE NO FUNCIONA BIEN CON SELECT2
/*(() => {
    "use strict";

    const storedTheme = localStorage.getItem("theme");

    const getPreferredTheme = () => {
        if (storedTheme) {
            return storedTheme;
        }

        return window.matchMedia("(prefers-color-scheme: light)").matches
            ? "light"
            : "dark";
    };

    const setTheme = function (theme) {
        if (
            theme === "auto" &&
            window.matchMedia("(prefers-color-scheme: light)").matches
        ) {
            document.documentElement.setAttribute("data-bs-theme", "light");
        } else {
            document.documentElement.setAttribute("data-bs-theme", theme);
        }
    };

    setTheme(getPreferredTheme());

    const showActiveTheme = (theme, focus = false) => {
        const themeSwitcher = document.querySelector("#bd-theme");

        if (!themeSwitcher) {
            return;
        }

        const themeSwitcherText = document.querySelector("#bd-theme-text");
        const activeThemeIcon = document.querySelector(".theme-icon-active i");
        const btnToActive = document.querySelector(
            `[data-bs-theme-value="${theme}"]`
        );
        const svgOfActiveBtn = btnToActive.querySelector("i").getAttribute("class");

        for (const element of document.querySelectorAll("[data-bs-theme-value]")) {
            element.classList.remove("active");
            element.setAttribute("aria-pressed", "false");
        }

        btnToActive.classList.add("active");
        btnToActive.setAttribute("aria-pressed", "true");
        activeThemeIcon.setAttribute("class", svgOfActiveBtn);
        const themeSwitcherLabel = `${themeSwitcherText.textContent} (${btnToActive.dataset.bsThemeValue})`;
        themeSwitcher.setAttribute("aria-label", themeSwitcherLabel);

        if (focus) {
            themeSwitcher.focus();
        }
    };

    window
        .matchMedia("(prefers-color-scheme: dark)")
        .addEventListener("change", () => {
            if (storedTheme !== "light" || storedTheme !== "dark") {
                setTheme(getPreferredTheme());
            }
        });

    window.addEventListener("DOMContentLoaded", () => {
        showActiveTheme(getPreferredTheme());

        for (const toggle of document.querySelectorAll("[data-bs-theme-value]")) {
            toggle.addEventListener("click", () => {
                const theme = toggle.getAttribute("data-bs-theme-value");
                localStorage.setItem("theme", theme);
                setTheme(theme);
                showActiveTheme(theme, true);
            });
        }
    });
})();*/
/*Color Mode Toggler End*/
