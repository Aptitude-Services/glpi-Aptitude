/**
 * Tableau de bord avancé – « Vue générale ».
 *
 *  - barre du haut : bouton « Nouveau ticket », période, outils de GLPI derrière « … » ;
 *  - courbes « Créés / Résolus » (ECharts, chargé par les tableaux de bord de GLPI) ;
 *  - fond sombre derrière les logos de clients blancs ;
 *  - repère des tableaux du plugin, pour la bordure de leurs cartes (overview.css).
 *
 * Tout passe par le tableau de bord de GLPI : la période est enregistrée dans son filtre
 * « Date de création », qui recharge les cartes.
 */
(() => {
    const BOARD = 'advdash-general';
    const PREFIX = 'advdash-'; // clés de tous les tableaux du plugin
    const DEFAULT_DAYS = 30; // comme Period::DEFAULT_DAYS

    const t = (text) => (typeof window.__ === 'function' ? window.__(text, 'advanceddashboard') : text);
    const lang = () => document.documentElement.lang || 'fr';

    const icon = (name) => {
        const i = document.createElement('i');
        i.className = `ti ${name}`;
        i.setAttribute('aria-hidden', 'true');
        return i;
    };

    // ------------------------------------------------------------------
    // Dates (jours locaux « AAAA-MM-JJ », sans passage par l'heure UTC)
    // ------------------------------------------------------------------

    const parse = (day) => {
        const [y, m, d] = String(day).split('-').map(Number);
        return new Date(y, m - 1, d);
    };
    const iso = (date) => [date.getFullYear(), String(date.getMonth() + 1).padStart(2, '0'), String(date.getDate()).padStart(2, '0')].join('-');
    const format = (date, options) => new Intl.DateTimeFormat(lang(), options).format(date);
    const daysAgo = (days) => {
        const date = new Date();
        return new Date(date.getFullYear(), date.getMonth(), date.getDate() - days);
    };

    // ------------------------------------------------------------------
    // Barre du haut
    // ------------------------------------------------------------------

    const boardOf = (dash) => Object.values(window.GLPI?.Dashboard?.dashboards || {}).find((d) => d.elem_dom === dash);

    /** Période affichée : filtre enregistré, sinon les 30 derniers jours. */
    const period = (dash) => {
        const board = boardOf(dash);
        const dates = board?.current_name === BOARD ? board.getFiltersFromDB()?.dates : null;
        return Array.isArray(dates) && dates.length === 2
            ? dates.map(parse)
            : [daysAgo(DEFAULT_DAYS - 1), daysAgo(0)];
    };

    const setPeriod = (dash, dates) => {
        const board = boardOf(dash);
        const days = dates.map(iso);
        if (!board || JSON.stringify(board.getFiltersFromDB()?.dates ?? []) === JSON.stringify(days)) {
            return; // période déjà affichée
        }
        // Cartes atténuées jusqu'à leur remplacement par GLPI.
        dash.querySelectorAll('.card.filter-dates').forEach((card) => card.classList.add('advdash-ov-loading'));
        board.saveFilter('dates', days);
        board.initFilters(); // le filtre natif, visible en mode « Modifier », suit le bouton
    };

    const setup = (dash) => {
        dash.dataset.advdashOv = '1';
        const select = dash.querySelector('.toolbar .dashboard_select');
        const left = dash.querySelector('.toolbar.left-toolbar .change-dashboard');
        const right = dash.querySelector('.toolbar:not(.left-toolbar)');
        if (!select || !left || !right) {
            return; // tableau intégré (partage) ou réduit
        }

        const new_ticket = document.querySelector('meta[name="advdash-new-ticket"]')?.content;
        if (new_ticket) {
            const link = document.createElement('a');
            link.className = 'advdash-ov-new';
            link.href = new_ticket;
            link.append(icon('ti-plus'), t('Nouveau ticket'));
            select.after(link);
        }

        const date = document.createElement('button');
        date.type = 'button';
        date.className = 'advdash-ov-date';
        date.title = t('Changer la période');
        const label = document.createElement('span');
        date.append(icon('ti-calendar'), label);

        const more = document.createElement('button');
        more.type = 'button';
        more.className = 'advdash-ov-more';
        more.title = t('Outils du tableau de bord');
        more.setAttribute('aria-label', more.title);
        more.setAttribute('aria-expanded', 'false');
        more.append(icon('ti-dots'));
        more.addEventListener('click', () => {
            more.setAttribute('aria-expanded', String(dash.classList.toggle('advdash-ov-tools')));
        });
        right.append(date, more);

        const showPeriod = () => {
            const options = { day: 'numeric', month: 'short', year: 'numeric' };
            label.textContent = period(dash).map((day) => format(day, options)).join(' – ');
        };

        let picker = null;
        date.addEventListener('click', () => {
            if (typeof window.flatpickr !== 'function' || !boardOf(dash)) {
                return;
            }
            if (!picker) {
                const input = document.createElement('input');
                input.type = 'text';
                input.hidden = true;
                date.after(input);
                const apply = (dates) => {
                    setPeriod(dash, dates);
                    showPeriod();
                };
                const locale = lang().slice(0, 2);
                picker = window.flatpickr(input, {
                    mode: 'range',
                    dateFormat: 'Y-m-d',
                    positionElement: date,
                    position: 'below right',
                    locale: window.flatpickr.l10ns?.[locale] ? locale : 'default',
                    onClose: (selected) => {
                        // Un seul jour choisi : la période est ce jour.
                        const dates = selected.length === 1 ? [selected[0], selected[0]] : selected;
                        if (dates.length === 2 && dates.map(iso).join() !== period(dash).map(iso).join()) {
                            apply(dates);
                        }
                    },
                    onReady: (selected, text, instance) => {
                        instance.calendarContainer.classList.add('advdash-ov-calendar');
                        const presets = document.createElement('div');
                        presets.className = 'advdash-ov-presets';
                        [[7, t('7 jours')], [30, t('30 jours')], [90, t('3 mois')], [365, t('12 mois')]].forEach(([days, name]) => {
                            const button = document.createElement('button');
                            button.type = 'button';
                            button.textContent = name;
                            button.addEventListener('click', () => {
                                // « 30 jours » est la période par défaut : filtre vidé, elle avance avec la date du jour.
                                apply(days === DEFAULT_DAYS ? [] : [daysAgo(days - 1), daysAgo(0)]);
                                instance.setDate(period(dash), false);
                                instance.close();
                            });
                            presets.append(button);
                        });
                        instance.calendarContainer.append(presets);
                    },
                });
            }
            picker.setDate(period(dash), false);
            picker.open();
        });

        const sync = () => {
            const active = select.value === BOARD;
            dash.classList.toggle('advdash-ov', active);
            dash.classList.toggle('advdash-board', select.value.startsWith(PREFIX));
            if (active) {
                showPeriod();
            }
        };
        // jQuery : GLPI déclenche aussi ce changement par .trigger(), invisible pour addEventListener.
        // Relu juste après : GLPI ne connaît la période de ce tableau qu'une fois son propre code passé.
        window.jQuery(select).on('change', () => {
            sync();
            setTimeout(sync);
        });
        sync();

        // Le tableau de GLPI est créé après la page : la période enregistrée n'est connue qu'ensuite.
        let tries = 0;
        const wait = setInterval(() => {
            tries += 1;
            if (boardOf(dash) || tries > 200 || !dash.isConnected) {
                clearInterval(wait);
                sync();
            }
        }, 50);
    };

    const scan = () => document.querySelectorAll('.dashboard:not([data-advdash-ov])').forEach(setup);
    new MutationObserver(scan).observe(document.documentElement, { childList: true, subtree: true });
    scan();

    // ------------------------------------------------------------------
    // Courbes
    // ------------------------------------------------------------------

    const drawChart = async (element) => {
        const data = JSON.parse(element.dataset.chart);
        await import(`${window.CFG_GLPI?.root_doc || ''}/js/modules/Dashboard/Dashboard.js`);
        if (!element.isConnected || !window.echarts) {
            return;
        }
        const chart = window.echarts.init(element);
        const days = data.dates.map(parse);
        const short = data.step === 'month' ? { month: 'short', year: 'numeric' } : { day: 'numeric', month: 'short' };
        const long = data.step === 'month' ? { month: 'long', year: 'numeric' } : { weekday: 'long', day: 'numeric', month: 'long' };
        const title = (index) => (data.step === 'week'
            ? data.week.replace('%s', format(days[index], { day: 'numeric', month: 'long' }))
            : format(days[index], long));

        const paint = () => {
            const css = getComputedStyle(element);
            const color = (name) => css.getPropertyValue(`--ov-${name}`).trim();
            const text = { color: color('muted'), fontFamily: css.fontFamily, fontSize: 12 };
            chart.setOption({
                animation: !window.matchMedia('(prefers-reduced-motion: reduce)').matches,
                grid: { top: 10, right: 14, bottom: 0, left: 0, containLabel: true },
                xAxis: {
                    type: 'category',
                    data: data.dates,
                    boundaryGap: false,
                    axisTick: { show: false },
                    axisLine: { lineStyle: { color: color('line') } },
                    axisLabel: { ...text, hideOverlap: true, margin: 10, formatter: (value) => format(parse(value), short) },
                },
                yAxis: {
                    type: 'value',
                    minInterval: 1,
                    splitNumber: 4,
                    axisLabel: text,
                    splitLine: { lineStyle: { color: color('line'), type: 'dashed' } },
                },
                tooltip: {
                    trigger: 'axis',
                    confine: true,
                    backgroundColor: color('surface'),
                    borderColor: color('line'),
                    textStyle: { ...text, color: color('text') },
                    axisPointer: { lineStyle: { color: color('muted') } },
                    formatter: (points) => {
                        const box = document.createElement('div');
                        box.className = 'advdash-ov-tooltip';
                        const date = document.createElement('span');
                        date.className = 'advdash-ov-tooltip-date';
                        date.textContent = title(points[0].dataIndex);
                        box.append(date);
                        points.forEach((point) => {
                            const dot = document.createElement('span');
                            dot.className = `advdash-ov-dot advdash-ov-dot-${data.series[point.seriesIndex].key}`;
                            const name = document.createElement('span');
                            name.textContent = point.seriesName;
                            const value = document.createElement('strong');
                            value.textContent = point.value;
                            box.append(dot, name, value);
                        });
                        return box;
                    },
                },
                series: data.series.map((serie) => ({
                    type: 'line',
                    name: serie.name,
                    data: serie.data,
                    smooth: 0.4,
                    smoothMonotone: 'x', // pas de creux sous zéro entre deux points
                    showSymbol: data.dates.length === 1,
                    symbol: 'circle',
                    symbolSize: 8,
                    color: color(serie.key),
                    lineStyle: { width: 2 },
                    areaStyle: {
                        opacity: 0.16,
                        color: new window.echarts.graphic.LinearGradient(0, 0, 0, 1, [
                            { offset: 0, color: color(serie.key) },
                            { offset: 1, color: 'transparent' },
                        ]),
                    },
                })),
            });
        };
        paint();

        // Mode nuit du tableau de bord : mêmes courbes, couleurs du thème.
        const dash = element.closest('.dashboard');
        let dark = dash?.classList.contains('theme-dark');
        const theme = new MutationObserver(() => {
            if (dash.classList.contains('theme-dark') !== dark && !chart.isDisposed()) {
                dark = !dark;
                paint();
            }
        });
        if (dash) {
            theme.observe(dash, { attributes: true, attributeFilter: ['class'] });
        }

        const size = new ResizeObserver(() => {
            if (element.isConnected) {
                chart.resize();
                return;
            }
            // Carte rechargée ou retirée.
            size.disconnect();
            theme.disconnect();
            if (!chart.isDisposed()) {
                chart.dispose();
            }
        });
        size.observe(element);
    };

    // ------------------------------------------------------------------
    // Logos des clients
    // ------------------------------------------------------------------

    /** Logo presque blanc (version pour fond sombre) : fond sombre derrière lui. */
    const checkLogo = (img) => {
        const size = 24;
        const canvas = document.createElement('canvas');
        canvas.width = size;
        canvas.height = size;
        const context = canvas.getContext('2d', { willReadFrequently: true });
        context.drawImage(img, 0, 0, size, size);
        const pixels = context.getImageData(0, 0, size, size).data;
        let light = 0;
        let weight = 0;
        for (let i = 0; i < pixels.length; i += 4) {
            const alpha = pixels[i + 3] / 255;
            light += alpha * (0.2126 * pixels[i] + 0.7152 * pixels[i + 1] + 0.0722 * pixels[i + 2]) / 255;
            weight += alpha;
        }
        // Image pleine (sans transparence) : elle a déjà son fond.
        if (weight > 0 && weight < 0.95 * size * size && light / weight > 0.85) {
            img.parentElement.classList.add('is-light');
        }
    };

    window.advdashOverview = {
        /** Appelé par chaque carte dès qu'elle est affichée (OverviewWidget::card()). */
        mount(card) {
            card?.querySelectorAll('.advdash-ov-chart').forEach(drawChart);
            card?.querySelectorAll('img[data-logo]').forEach((img) => {
                if (img.complete && img.naturalWidth > 0) {
                    checkLogo(img);
                } else {
                    img.addEventListener('load', () => checkLogo(img), { once: true });
                    img.addEventListener('error', () => img.replaceWith(icon('ti-building')), { once: true });
                }
            });
        },
    };
})();
