/**
 * From — Core Dashboard & Shared Analytics Client Controller (AJAX + CSRF + Theme + Self-Exclusion)
 */
(function () {
    'use strict';

    function csrfToken() {
        return document.body ? (document.body.getAttribute('data-csrf') || '') : '';
    }

    function toast(message, type) {
        const container = document.getElementById('toastContainer');
        if (!container) return;
        const kind = type || 'success';
        const el = document.createElement('div');
        const border = kind === 'error'
            ? 'border-rose-300 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950/90 dark:text-rose-200'
            : (kind === 'warning'
                ? 'border-amber-300 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/90 dark:text-amber-200'
                : 'border-emerald-300 bg-white text-slate-800 dark:border-emerald-800 dark:bg-[#111917] dark:text-slate-100');
        el.className = 'rounded-xl border px-4 py-3 text-xs font-medium shadow-lg transition-all ' + border;
        el.textContent = message;
        container.appendChild(el);
        setTimeout(() => {
            el.style.opacity = '0';
            setTimeout(() => el.remove(), 250);
        }, 3600);
    }

    async function apiFetch(url, options) {
        const opts = options || {};
        const method = (opts.method || 'GET').toUpperCase();
        const headers = Object.assign({ 'Accept': 'application/json' }, opts.headers || {});
        if (method !== 'GET' && method !== 'HEAD') {
            headers['X-CSRF-Token'] = csrfToken();
            if (opts.json !== undefined) {
                headers['Content-Type'] = 'application/json';
                opts.body = JSON.stringify(opts.json);
            }
        }
        const resp = await fetch(url, Object.assign({}, opts, { method, headers, credentials: 'same-origin' }));
        const text = await resp.text();
        let data = null;
        try { data = JSON.parse(text); } catch (_) { data = { ok: false, error: { message: text || 'Respons tidak valid.' } }; }
        if (!resp.ok || (data && data.ok === false)) {
            const msg = (data && data.error && data.error.message) ? data.error.message : ('HTTP ' + resp.status);
            const err = new Error(msg);
            err.status = resp.status;
            err.code = data && data.error ? data.error.code : 'HTTP_ERROR';
            err.payload = data;
            throw err;
        }
        return data;
    }

    function setSelfExclusionBrowserFlag(enabled) {
        try {
            if (enabled) {
                localStorage.setItem('from_ignore', '1');
                document.cookie = 'from_ignore=1; path=/; max-age=31536000; SameSite=Lax';
            } else {
                localStorage.removeItem('from_ignore');
                document.cookie = 'from_ignore=; path=/; max-age=0; SameSite=Lax';
            }
        } catch (e) {}
    }

    async function copyText(text, successMsg) {
        try {
            if (navigator.clipboard && navigator.clipboard.writeText) {
                await navigator.clipboard.writeText(text);
            } else {
                const ta = document.createElement('textarea');
                ta.value = text;
                ta.style.position = 'fixed';
                ta.style.opacity = '0';
                document.body.appendChild(ta);
                ta.select();
                document.execCommand('copy');
                ta.remove();
            }
            toast(successMsg || 'Berhasil disalin ke clipboard.');
        } catch (e) {
            toast('Gagal menyalin otomatis.', 'error');
        }
    }

    window.FromApp = {
        csrfToken,
        toast,
        apiFetch,
        setSelfExclusionBrowserFlag,
        copyText,
    };

    document.addEventListener('DOMContentLoaded', function () {
        // Theme Toggle (Light / Dark Mode)
        const themeBtn = document.getElementById('themeToggleBtn');
        if (themeBtn) {
            themeBtn.addEventListener('click', function () {
                const isDark = document.documentElement.classList.toggle('dark');
                try { localStorage.setItem('from_theme', isDark ? 'dark' : 'light'); } catch (e) {}
            });
        }

        // Mobile sidebar drawer
        const sidebar = document.getElementById('appSidebar');
        const backdrop = document.getElementById('sidebarBackdrop');
        const openBtn = document.getElementById('sidebarOpenBtn');
        const closeBtn = document.getElementById('sidebarCloseBtn');
        function toggleSidebar(open) {
            if (!sidebar || !backdrop) return;
            if (open) {
                sidebar.classList.remove('-translate-x-full');
                backdrop.classList.remove('hidden');
            } else {
                sidebar.classList.add('-translate-x-full');
                backdrop.classList.add('hidden');
            }
        }
        if (openBtn) openBtn.addEventListener('click', () => toggleSidebar(true));
        if (closeBtn) closeBtn.addEventListener('click', () => toggleSidebar(false));
        if (backdrop) backdrop.addEventListener('click', () => toggleSidebar(false));

        // Site Switcher in Sidebar (persists active site_id in query + cookie)
        const siteSelect = document.getElementById('sidebarSiteSelect');
        if (siteSelect) {
            siteSelect.addEventListener('change', function () {
                const val = this.value;
                try { document.cookie = 'from_active_site=' + encodeURIComponent(val) + '; path=/; max-age=2592000; SameSite=Lax'; } catch (e) {}
                const url = new URL(window.location.href);
                url.searchParams.set('site_id', val);
                window.location.href = url.toString();
            });
        }

        // Sync Self-Exclusion browser flag on load
        if (document.body) {
            const initialExcluded = document.body.getAttribute('data-self-excluded') === '1';
            try {
                if (initialExcluded && localStorage.getItem('from_ignore') !== '1') {
                    setSelfExclusionBrowserFlag(true);
                }
            } catch (e) {}
        }

        // Sidebar Self-Exclusion Quick Button
        const selfBtn = document.getElementById('selfExcludeToggleBtn');
        if (selfBtn) {
            selfBtn.addEventListener('click', async function () {
                const currentlyOn = document.body.getAttribute('data-self-excluded') === '1';
                const nextState = !currentlyOn;
                try {
                    await apiFetch('/api/sites.php', { method: 'POST', json: { action: 'self_exclusion', exclude: nextState } });
                    document.body.setAttribute('data-self-excluded', nextState ? '1' : '0');
                    setSelfExclusionBrowserFlag(nextState);
                    const lbl = document.getElementById('selfExcludeLabel');
                    if (lbl) lbl.textContent = 'Abaikan Kunjungan Saya: ' + (nextState ? 'ON' : 'OFF');
                    if (nextState) {
                        selfBtn.className = 'flex w-full items-center justify-between rounded-lg border px-3 py-2 text-xs font-medium transition border-amber-300 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-300';
                    } else {
                        selfBtn.className = 'flex w-full items-center justify-between rounded-lg border px-3 py-2 text-xs font-medium transition border-slate-200 bg-white text-slate-600 hover:bg-slate-50 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-400';
                    }
                    const cb = document.getElementById('selfExcludeCheckbox');
                    if (cb) cb.checked = nextState;
                    const st = document.getElementById('selfExcludeStatusText');
                    if (st) st.textContent = nextState ? 'Aktif (Kunjungan Diabaikan)' : 'Nonaktif';
                    toast(nextState ? 'Self-exclusion AKTIF. Kunjungan Anda akan diabaikan.' : 'Self-exclusion dinonaktifkan.');
                } catch (err) {
                    toast(err.message, 'error');
                }
            });
        }

        // Notifications Dropdown
        const notifBell = document.getElementById('notifBellBtn');
        const notifDropdown = document.getElementById('notifDropdown');
        const notifList = document.getElementById('notifList');
        const markAllBtn = document.getElementById('markAllReadBtn');

        async function loadNotifications() {
            if (!notifList) return;
            try {
                const data = await apiFetch('/api/notifications.php');
                const items = data.notifications || [];
                if (items.length === 0) {
                    notifList.innerHTML = '<div class="p-6 text-center text-xs text-slate-400">Belum ada notifikasi.</div>';
                    return;
                }
                notifList.innerHTML = items.map((n) => {
                    const dot = n.severity === 'critical' ? 'bg-rose-500' : (n.severity === 'warning' ? 'bg-amber-500' : 'bg-emerald-500');
                    const unreadCls = Number(n.is_read) === 0 ? 'bg-slate-50/80 dark:bg-slate-900/50' : '';
                    return `<div class="p-3.5 text-xs ${unreadCls}">
                        <div class="flex items-center gap-2 font-semibold text-slate-800 dark:text-slate-100">
                            <span class="h-2 w-2 rounded-full ${dot}"></span>
                            <span>${escapeHtml(n.title)}</span>
                        </div>
                        <p class="mt-1 text-slate-600 dark:text-slate-400 leading-relaxed">${escapeHtml(n.message)}</p>
                        <div class="mt-1 text-[10px] text-slate-400">${escapeHtml(n.created_at)} UTC</div>
                    </div>`;
                }).join('');
            } catch (e) {
                notifList.innerHTML = '<div class="p-4 text-xs text-rose-500">Gagal memuat notifikasi.</div>';
            }
        }

        if (notifBell && notifDropdown) {
            notifBell.addEventListener('click', function (e) {
                e.stopPropagation();
                const hidden = notifDropdown.classList.toggle('hidden');
                if (!hidden) loadNotifications();
            });
            document.addEventListener('click', function (e) {
                if (!notifDropdown.contains(e.target) && e.target !== notifBell) {
                    notifDropdown.classList.add('hidden');
                }
            });
        }
        if (markAllBtn) {
            markAllBtn.addEventListener('click', async function () {
                try {
                    await apiFetch('/api/notifications.php', { method: 'POST', json: { action: 'mark_all_read' } });
                    const badge = document.getElementById('notifBadge');
                    if (badge) { badge.classList.add('hidden'); badge.textContent = ''; }
                    loadNotifications();
                    toast('Semua notifikasi ditandai dibaca.');
                } catch (e) { toast(e.message, 'error'); }
            });
        }

        // Header realtime pill auto-refresh on dashboard pages
        const headerRtCount = document.getElementById('headerRealtimeCount');
        const siteId = document.body ? Number(document.body.getAttribute('data-site-id') || 0) : 0;
        if (headerRtCount && siteId > 0 && !document.getElementById('analyticsPageRoot')) {
            apiFetch('/api/stats.php?site_id=' + siteId + '&range=today&realtime_only=1')
                .then((d) => { if (d.realtime) headerRtCount.textContent = String(d.realtime.active_visitors || 0); })
                .catch(() => {});
        }

        // Share Page Public Controller (Read-Only)
        const shareToken = document.body ? document.body.getAttribute('data-share-token') : '';
        if (shareToken) {
            initShareView(shareToken);
        }

        // Sites Page Controller
        if (document.getElementById('domainForm')) {
            initSitesPage();
        }
    });

    function escapeHtml(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function formatDuration(sec) {
        const s = Math.max(0, Math.round(Number(sec || 0)));
        if (s < 60) return s + 'd';
        const m = Math.floor(s / 60);
        const rem = s % 60;
        return m + 'm ' + (rem > 0 ? rem + 'd' : '');
    }

    function initShareView(token) {
        const rangeSel = document.getElementById('shareRangeSelect');
        const themeBtn = document.getElementById('shareThemeToggle');
        if (themeBtn) {
            themeBtn.addEventListener('click', function () {
                const isDark = document.documentElement.classList.toggle('dark');
                try { localStorage.setItem('from_theme', isDark ? 'dark' : 'light'); } catch (e) {}
            });
        }

        async function load() {
            const range = rangeSel ? rangeSel.value : '7d';
            try {
                const data = await apiFetch('/api/stats.php?share_token=' + encodeURIComponent(token) + '&range=' + encodeURIComponent(range));
                const sum = data.summary || {};
                document.getElementById('shareUv').textContent = Number(sum.unique_visitors || 0).toLocaleString('id-ID');
                document.getElementById('sharePv').textContent = Number(sum.pageviews || 0).toLocaleString('id-ID');
                document.getElementById('shareBounce').textContent = Number(sum.bounce_rate || 0).toFixed(1).replace('.', ',') + '%';
                document.getElementById('shareDur').textContent = formatDuration(sum.avg_duration_sec || 0);
                if (window.FromCharts) {
                    window.FromCharts.renderTrendChart(document.getElementById('shareTrendChart'), data.timeseries || []);
                }
                renderDimList('shareTopPages', (data.dimensions && data.dimensions.page) || []);
                renderDimList('shareTopCountries', (data.dimensions && data.dimensions.country) || []);
                renderDimList('shareTopDevices', (data.dimensions && data.dimensions.device) || []);
            } catch (err) {
                toast(err.message, 'error');
            }
        }

        function renderDimList(id, rows) {
            const el = document.getElementById(id);
            if (!el) return;
            if (!rows.length) {
                el.innerHTML = '<div class="text-slate-400">Belum ada data.</div>';
                return;
            }
            const maxHits = Math.max(1, ...rows.map((r) => Number(r.hits || 0)));
            el.innerHTML = rows.slice(0, 8).map((r) => {
                const pct = Math.round((Number(r.hits || 0) / maxHits) * 100);
                return `<div class="relative flex items-center justify-between rounded px-2 py-1">
                    <div class="absolute inset-y-0 left-0 rounded bg-emerald-500/10 dark:bg-emerald-400/10" style="width:${pct}%"></div>
                    <span class="relative truncate font-medium text-slate-800 dark:text-slate-200">${escapeHtml(r.value)}</span>
                    <span class="relative tabular-nums text-slate-500">${Number(r.hits || 0).toLocaleString('id-ID')}</span>
                </div>`;
            }).join('');
        }

        if (rangeSel) rangeSel.addEventListener('change', load);
        load();
    }

    function initSitesPage() {
        const form = document.getElementById('domainForm');
        const formCard = document.getElementById('domainFormCard');
        const formTitle = document.getElementById('domainFormTitle');
        const siteIdInput = document.getElementById('formSiteId');
        const nameInput = document.getElementById('formSiteName');
        const domainInput = document.getElementById('formSiteDomain');
        const tzInput = document.getElementById('formSiteTz');
        const uptimeInput = document.getElementById('formUptimeUrl');
        const cnameInput = document.getElementById('formCustomCname');
        const failInput = document.getElementById('formFailThreshold');
        const resetBtn = document.getElementById('resetDomainFormBtn');
        const openAddBtn = document.getElementById('openAddDomainBtn');
        const cancelBtn = document.getElementById('cancelDomainFormBtn');

        function resetForm() {
            siteIdInput.value = '';
            nameInput.value = '';
            domainInput.value = '';
            tzInput.value = 'Asia/Jakarta';
            uptimeInput.value = '';
            if (cnameInput && !cnameInput.disabled) cnameInput.value = '';
            failInput.value = '3';
            formTitle.textContent = 'Daftarkan Domain Baru';
            if (resetBtn) resetBtn.classList.add('hidden');
        }

        if (openAddBtn) {
            openAddBtn.addEventListener('click', function () {
                resetForm();
                formCard.classList.remove('hidden');
                domainInput.focus();
            });
        }
        if (cancelBtn) {
            cancelBtn.addEventListener('click', function () {
                resetForm();
                formCard.classList.add('hidden');
            });
        }
        if (resetBtn) resetBtn.addEventListener('click', resetForm);

        form.addEventListener('submit', async function (e) {
            e.preventDefault();
            const sid = siteIdInput.value ? Number(siteIdInput.value) : 0;
            const payload = {
                action: sid > 0 ? 'update' : 'create',
                site_id: sid,
                name: nameInput.value.trim(),
                domain: domainInput.value.trim(),
                timezone: tzInput.value,
                uptime_url: uptimeInput.value.trim(),
                uptime_fail_threshold: Number(failInput.value || 3),
                custom_collector_domain: cnameInput && !cnameInput.disabled ? cnameInput.value.trim() : '',
            };
            try {
                await apiFetch('/api/sites.php', { method: 'POST', json: payload });
                toast(sid > 0 ? 'Domain berhasil diperbarui.' : 'Domain baru berhasil ditambahkan.');
                setTimeout(() => window.location.href = '/app/sites', 350);
            } catch (err) {
                toast(err.message, 'error');
            }
        });

        document.querySelectorAll('.edit-site-btn').forEach((btn) => {
            btn.addEventListener('click', function () {
                const s = JSON.parse(this.getAttribute('data-site') || '{}');
                siteIdInput.value = String(s.id || '');
                nameInput.value = s.name || '';
                domainInput.value = s.domain || '';
                tzInput.value = s.timezone || 'Asia/Jakarta';
                uptimeInput.value = s.uptime_url || '';
                if (cnameInput && !cnameInput.disabled) cnameInput.value = s.custom_collector_domain || '';
                failInput.value = String(s.uptime_fail_threshold || 3);
                formTitle.textContent = 'Pengaturan Domain: ' + (s.domain || '');
                if (resetBtn) resetBtn.classList.remove('hidden');
                formCard.classList.remove('hidden');
                formCard.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            });
        });

        document.querySelectorAll('.regen-key-btn').forEach((btn) => {
            btn.addEventListener('click', async function () {
                const sid = Number(this.getAttribute('data-site-id'));
                if (!confirm('Rotasi site_key? Snippet lama harus diperbarui di website Anda.')) return;
                try {
                    await apiFetch('/api/sites.php', { method: 'POST', json: { action: 'regenerate_key', site_id: sid } });
                    toast('Site key berhasil dirotasi.');
                    setTimeout(() => window.location.reload(), 300);
                } catch (err) { toast(err.message, 'error'); }
            });
        });

        document.querySelectorAll('.delete-site-btn').forEach((btn) => {
            btn.addEventListener('click', async function () {
                const sid = Number(this.getAttribute('data-site-id'));
                const dom = this.getAttribute('data-domain') || '';
                if (!confirm('Hapus permanen domain ' + dom + ' beserta seluruh data analitiknya?')) return;
                try {
                    await apiFetch('/api/sites.php', { method: 'POST', json: { action: 'delete', site_id: sid } });
                    toast('Domain berhasil dihapus.');
                    setTimeout(() => window.location.reload(), 300);
                } catch (err) { toast(err.message, 'error'); }
            });
        });

        document.querySelectorAll('.copy-snippet-btn').forEach((btn) => {
            btn.addEventListener('click', function () {
                copyText(this.getAttribute('data-snippet') || '', 'Snippet tracking disalin!');
            });
        });
        document.querySelectorAll('.copy-text-btn').forEach((btn) => {
            btn.addEventListener('click', function () {
                copyText(this.getAttribute('data-text') || '', 'Tautan share disalin!');
            });
        });

        document.querySelectorAll('.create-share-btn').forEach((btn) => {
            btn.addEventListener('click', async function () {
                const sid = Number(this.getAttribute('data-site-id'));
                try {
                    const res = await apiFetch('/api/sites.php', { method: 'POST', json: { action: 'share_create', site_id: sid } });
                    toast('Share link dibuat: ' + res.share_link.url);
                    setTimeout(() => window.location.reload(), 400);
                } catch (err) { toast(err.message, 'error'); }
            });
        });
        document.querySelectorAll('.revoke-share-btn').forEach((btn) => {
            btn.addEventListener('click', async function () {
                const sid = Number(this.getAttribute('data-site-id'));
                try {
                    await apiFetch('/api/sites.php', { method: 'POST', json: { action: 'share_revoke', site_id: sid } });
                    toast('Share link dinonaktifkan.');
                    setTimeout(() => window.location.reload(), 350);
                } catch (err) { toast(err.message, 'error'); }
            });
        });

        const selfCb = document.getElementById('selfExcludeCheckbox');
        if (selfCb) {
            selfCb.addEventListener('change', async function () {
                const next = this.checked;
                try {
                    await apiFetch('/api/sites.php', { method: 'POST', json: { action: 'self_exclusion', exclude: next } });
                    document.body.setAttribute('data-self-excluded', next ? '1' : '0');
                    setSelfExclusionBrowserFlag(next);
                    document.getElementById('selfExcludeStatusText').textContent = next ? 'Aktif (Kunjungan Diabaikan)' : 'Nonaktif';
                    toast(next ? 'Self-exclusion AKTIF di browser ini.' : 'Self-exclusion dinonaktifkan.');
                } catch (err) {
                    this.checked = !next;
                    toast(err.message, 'error');
                }
            });
        }
    }
})();
