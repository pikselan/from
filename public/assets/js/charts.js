/**
 * From — Pure Vanilla JS Responsive SVG Charts (Zero External CDN Dependency)
 */
(function (window) {
    'use strict';

    function esc(str) {
        return String(str == null ? '' : str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function locale() {
        var lang = (document.documentElement.getAttribute('lang') || 'en').toLowerCase();
        return lang.indexOf('id') === 0 ? 'id-ID' : 'en-US';
    }

    function formatNum(n) {
        return Number(n || 0).toLocaleString(locale());
    }

    function emptyMessage(container, fallback) {
        return (container && container.getAttribute('data-empty')) || fallback;
    }

    /**
     * Render dual-series interactive line/area chart (Pageviews & Unique Visitors).
     * @param {HTMLElement} container
     * @param {Array<{date: string, pageviews: number, unique_visitors: number}>} series
     */
    function renderTrendChart(container, series) {
        if (!container) return;
        if (!Array.isArray(series) || series.length === 0) {
            container.innerHTML = '<div class="flex h-full items-center justify-center px-3 text-center text-xs text-slate-400">'
                + esc(emptyMessage(container, 'No traffic data in this range.')) + '</div>';
            return;
        }

        const w = 680;
        const h = 230;
        const padL = 44;
        const padR = 16;
        const padT = 16;
        const padB = 30;
        const innerW = w - padL - padR;
        const innerH = h - padT - padB;

        const maxVal = Math.max(4, ...series.map((d) => Math.max(Number(d.pageviews || 0), Number(d.unique_visitors || 0))));
        const stepX = series.length > 1 ? innerW / (series.length - 1) : innerW / 2;

        const ptsPv = [];
        const ptsUv = [];
        series.forEach((d, i) => {
            const x = series.length > 1 ? padL + i * stepX : padL + innerW / 2;
            const yPv = padT + innerH - (Number(d.pageviews || 0) / maxVal) * innerH;
            const yUv = padT + innerH - (Number(d.unique_visitors || 0) / maxVal) * innerH;
            ptsPv.push({ x, y: yPv, date: d.date, pv: Number(d.pageviews || 0), uv: Number(d.unique_visitors || 0) });
            ptsUv.push({ x, y: yUv, date: d.date, pv: Number(d.pageviews || 0), uv: Number(d.unique_visitors || 0) });
        });

        const linePv = ptsPv.map((p, i) => (i === 0 ? `M${p.x.toFixed(1)},${p.y.toFixed(1)}` : `L${p.x.toFixed(1)},${p.y.toFixed(1)}`)).join(' ');
        const lineUv = ptsUv.map((p, i) => (i === 0 ? `M${p.x.toFixed(1)},${p.y.toFixed(1)}` : `L${p.x.toFixed(1)},${p.y.toFixed(1)}`)).join(' ');
        const areaPv = `${linePv} L${ptsPv[ptsPv.length - 1].x.toFixed(1)},${(padT + innerH).toFixed(1)} L${ptsPv[0].x.toFixed(1)},${(padT + innerH).toFixed(1)} Z`;

        // Grid lines (4 horizontal levels)
        let gridSvg = '';
        for (let g = 0; g <= 3; g++) {
            const val = Math.round((maxVal / 3) * (3 - g));
            const y = padT + (innerH / 3) * g;
            gridSvg += `<line x1="${padL}" y1="${y.toFixed(1)}" x2="${w - padR}" y2="${y.toFixed(1)}" stroke="currentColor" class="text-slate-200 dark:text-slate-800" stroke-dasharray="3 3" stroke-width="1"/>`;
            gridSvg += `<text x="${padL - 8}" y="${(y + 4).toFixed(1)}" text-anchor="end" class="fill-slate-400 text-[10px]">${formatNum(val)}</text>`;
        }

        // X-axis labels (max 7 ticks)
        let xLabels = '';
        const labelEvery = Math.max(1, Math.ceil(series.length / 7));
        series.forEach((d, i) => {
            if (i % labelEvery === 0 || i === series.length - 1) {
                const x = ptsPv[i].x;
                const shortDate = String(d.date).slice(5);
                xLabels += `<text x="${x.toFixed(1)}" y="${h - 8}" text-anchor="middle" class="fill-slate-400 text-[10px]">${esc(shortDate)}</text>`;
            }
        });

        // Interactive hover targets
        let hoverDots = '';
        ptsPv.forEach((p) => {
            hoverDots += `
                <g class="chart-point group cursor-pointer" data-tip="${esc(p.date)} — PV: ${formatNum(p.pv)}, UV: ${formatNum(p.uv)}">
                    <circle cx="${p.x.toFixed(1)}" cy="${p.y.toFixed(1)}" r="12" fill="transparent"/>
                    <circle cx="${p.x.toFixed(1)}" cy="${p.y.toFixed(1)}" r="3.5" class="fill-emerald-500 opacity-0 group-hover:opacity-100 transition-opacity"/>
                    <title>${esc(p.date)}: ${formatNum(p.pv)} pageviews, ${formatNum(p.uv)} unique visitors</title>
                </g>`;
        });

        container.innerHTML = `
            <svg viewBox="0 0 ${w} ${h}" class="h-full w-full overflow-visible" preserveAspectRatio="xMidYMid meet">
                <defs>
                    <linearGradient id="fromPvGrad" x1="0" y1="0" x2="0" y2="1">
                        <stop offset="0%" stop-color="#10b981" stop-opacity="0.30"/>
                        <stop offset="100%" stop-color="#10b981" stop-opacity="0.02"/>
                    </linearGradient>
                </defs>
                ${gridSvg}
                ${xLabels}
                <path d="${areaPv}" fill="url(#fromPvGrad)"/>
                <path d="${linePv}" fill="none" stroke="#10b981" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
                <path d="${lineUv}" fill="none" stroke="#6366f1" stroke-width="2" stroke-dasharray="4 3" stroke-linecap="round" stroke-linejoin="round"/>
                ${hoverDots}
            </svg>
        `;
    }

    /**
     * Render latency sparkline / bar chart for uptime monitor.
     * @param {HTMLElement} container
     * @param {Array<{latency_ms: number, status: string, checked_at: string, http_code: number}>} checks
     */
    function renderLatencyChart(container, checks) {
        if (!container) return;
        const items = Array.isArray(checks) ? checks.slice(-30) : [];
        if (items.length === 0) {
            container.innerHTML = '<div class="flex h-28 items-center justify-center px-3 text-center text-xs text-slate-400">'
                + esc(emptyMessage(container, 'No uptime probe history yet.')) + '</div>';
            return;
        }
        const maxLat = Math.max(200, ...items.map((c) => Number(c.latency_ms || 0)));
        const bars = items.map((c) => {
            const pct = Math.max(8, Math.min(100, (Number(c.latency_ms || 0) / maxLat) * 100));
            const color = c.status === 'up' ? 'bg-emerald-500' : (c.status === 'degraded' ? 'bg-amber-500' : 'bg-rose-500');
            return `<div class="flex-1 flex flex-col justify-end h-full group relative" title="${esc(c.checked_at)} UTC — ${esc(String(c.status).toUpperCase())} (${c.http_code || 0}, ${c.latency_ms}ms)">
                <div class="w-full rounded-t ${color} transition-all" style="height: ${pct}%"></div>
            </div>`;
        }).join('');
        container.innerHTML = `<div class="flex items-end gap-1 h-28 w-full pt-2">${bars}</div>`;
    }

    window.FromCharts = {
        renderTrendChart,
        renderLatencyChart,
        formatNum,
    };
})(window);
