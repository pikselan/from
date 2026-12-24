<?php
use From\Billing;
use From\Plans;
/** @var array $user */
$plans = Plans::all();
$sub = Billing::subscription((int) $user['id']);
$payments = Billing::payments((int) $user['id']);
$statusColor = ['trial' => 'bg-sky-50 text-sky-700 dark:bg-sky-500/15 dark:text-sky-300', 'active' => 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300', 'past_due' => 'bg-amber-50 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300', 'expired' => 'bg-rose-50 text-rose-700 dark:bg-rose-500/15 dark:text-rose-300'];
?>
<div class="space-y-6">
    <!-- Status langganan -->
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-800 dark:bg-slate-900">
        <div class="flex flex-wrap items-center gap-3">
            <div><div class="text-xs font-semibold text-slate-400">Langganan Aktif</div><div class="mt-1 text-2xl font-extrabold"><?= e($user['plan']['name']) ?> <span class="text-sm font-medium text-slate-400">Rp<?= number_format((int) $user['plan']['price']) ?>/bln</span></div></div>
            <span class="rounded-full px-3 py-1 text-xs font-bold uppercase <?= e($statusColor[$sub['status'] ?? 'trial'] ?? '') ?>"><?= e(str_replace('_', ' ', (string) ($sub['status'] ?? 'trial'))) ?></span>
            <div class="ml-auto text-right text-xs text-slate-500 dark:text-slate-400"><div>Renewal: <strong><?= e($sub['renewal_at'] ?? '—') ?></strong></div><div>Paket aktif: <?= (int) $user['plan']['max_sites'] ?> domain · <?= number_format((int) $user['plan']['monthly_pv']) ?> pv/bln</div></div>
        </div>
        <?php if ($sub && $sub['last_downgrade_at']): ?><p class="mt-3 rounded-lg bg-amber-50 p-2.5 text-xs text-amber-800 dark:bg-amber-950/40 dark:text-amber-200">Downgrade terakhir: <?= e($sub['last_downgrade_at']) ?> UTC. Domain melebihi batas paket baru telah diarsipkan; Anda dapat memilih domain aktif di halaman <a class="font-semibold underline" href="<?= e(from_url('domains')) ?>">Domain</a>.</p><?php endif; ?>
    </section>

    <!-- Perbandingan paket -->
    <div class="grid gap-4 lg:grid-cols-3">
        <?php foreach ($plans as $code => $p): $current = $code === $user['plan_code']; ?>
            <article class="relative rounded-2xl border p-5 shadow-sm <?= $code === 'premium' ? 'border-indigo-300 bg-indigo-50/40 dark:border-indigo-800/70 dark:bg-indigo-950/20' : 'border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900' ?>">
                <?php if ($code === 'premium'): ?><span class="absolute right-4 top-4 rounded-full bg-indigo-600 px-2 py-0.5 text-[10px] font-bold text-white">PALING LENGKAP</span><?php endif; ?>
                <h3 class="text-lg font-extrabold"><?= e($p['name']) ?></h3>
                <div class="mt-1 text-3xl font-black tracking-tight">Rp<?= number_format((int) $p['price']) ?><span class="text-xs font-medium text-slate-400">/bln</span></div>
                <ul class="mt-4 space-y-1.5 text-xs text-slate-600 dark:text-slate-300">
                    <li>• <?= (int) $p['max_sites'] ?> domain aktif · <?= number_format((int) $p['monthly_pv']) ?> pv/bln</li>
                    <li>• Retensi <?= (int) $p['retention_days'] ?> hari</li>
                    <li>• Metrik inti + real-time</li>
                    <li>• <?= $p['export_csv'] ? 'Export CSV' : 'Tanpa export' ?><?= $p['export_xlsx'] ? ' + XLSX' : '' ?></li>
                    <li>• <?= (int) $p['share_links'] ?> share link read-only</li>
                    <li>• <?= $p['custom_events'] ? 'Custom events + API key + tim + CNAME' : 'Dimensi dasar' ?></li>
                    <li>• Audit SEO/Security: <?= $p['seo_audit'] === 'daily' ? 'harian' : ($p['seo_audit'] === 'weekly' ? 'mingguan' : 'manual 1×/hari') ?></li>
                    <li>• Uptime: <?= (int) $p['uptime_interval'] > 0 ? 'setiap ' . (int) $p['uptime_interval'] . ' mnt' : 'tidak otomatis' ?><?= $p['ssl_alerts'] ? ' + SSL alert & webhook' : '' ?></li>
                </ul>
                <?php if ($current): ?><div class="mt-5 rounded-xl bg-slate-100 py-2 text-center text-xs font-bold text-slate-500 dark:bg-slate-800">Paket Anda saat ini</div>
                <?php else: ?><form method="post" class="mt-5"><?= csrf_field() ?><input type="hidden" name="action" value="billing_change_plan"><input type="hidden" name="plan_code" value="<?= e($code) ?>"><input type="hidden" name="_back" value="billing"><button type="submit" class="w-full rounded-xl <?= $code === 'free' ? 'border border-slate-200 bg-white text-slate-700 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200' : 'bg-indigo-600 text-white hover:bg-indigo-700' ?> py-2 text-xs font-bold">Pilih <?= e($p['name']) ?></button></form><?php endif; ?>
            </article>
        <?php endforeach; ?>
    </div>

    <!-- Pembayaran manual -->
    <div class="grid gap-4 lg:grid-cols-2">
        <section class="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
            <h2 class="text-sm font-bold">Verifikasi Pembayaran Manual</h2>
            <p class="mt-1 text-xs text-slate-500">Transfer ke rekening/VA admin, lalu daftarkan <strong>reference_id</strong> unik. Setelah diverifikasi (manual atau webhook gateway), paket aktif 30 hari.</p>
            <form method="post" class="mt-4 space-y-3">
                <?= csrf_field() ?><input type="hidden" name="action" value="billing_pay"><input type="hidden" name="_back" value="billing">
                <div class="grid grid-cols-2 gap-2">
                    <select name="plan_code" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs dark:border-slate-700 dark:bg-slate-950">
                        <?php foreach (['starter' => 'Starter · Rp25.000', 'premium' => 'Premium · Rp100.000'] as $k => $v): ?><option value="<?= e($k) ?>"><?= e($v) ?></option><?php endforeach; ?>
                    </select>
                    <input name="reference_id" required pattern="[A-Za-z0-9._-]{4,120}" placeholder="REF-20261224-001" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs dark:border-slate-700 dark:bg-slate-950">
                </div>
                <button type="submit" class="rounded-xl bg-slate-900 px-4 py-2 text-xs font-semibold text-white dark:bg-indigo-600">Catat pembayaran</button>
            </form>
        </section>
        <section class="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
            <h2 class="text-sm font-bold">Webhook Gateway (Idempoten)</h2>
            <p class="mt-1 text-xs text-slate-500">Endpoint: <code class="rounded bg-slate-100 px-1.5 py-0.5 dark:bg-slate-800"><?= e(from_url('api/webhook.php')) ?></code></p>
            <p class="mt-2 text-xs text-slate-500">Header: <code>X-From-Signature: hash_hmac('sha256', raw_body, PAYMENT_WEBHOOK_SECRET)</code>. Duplikat <code>reference_id</code> diabaikan aman.</p>
            <p class="mt-2 text-[11px] text-slate-400">Payload: <code>{"event":"payment.success","reference_id":"...","email":"...","plan_code":"starter","amount":25000,"status":"verified"}</code></p>
        </section>
    </div>

    <!-- Payment logs -->
    <section class="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
        <h2 class="text-sm font-bold">Riwayat Pembayaran (payment_logs)</h2>
        <?php if (!$payments): ?><p class="mt-4 text-xs text-slate-400">Belum ada riwayat pembayaran.</p><?php else: ?>
            <div class="mt-3 overflow-x-auto"><table class="w-full text-left text-xs">
                <thead class="border-b border-slate-200 text-slate-400 dark:border-slate-800"><tr><th class="py-2 pr-3">Waktu</th><th class="py-2 pr-3">Referensi</th><th class="py-2 pr-3">Paket</th><th class="py-2 pr-3">Jumlah</th><th class="py-2">Status</th></tr></thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                    <?php foreach ($payments as $pl): ?><tr><td class="py-2 pr-3 text-slate-500"><?= e($pl['created_at']) ?></td><td class="py-2 pr-3 font-mono"><?= e($pl['reference_id']) ?></td><td class="py-2 pr-3"><?= e(ucfirst((string) $pl['plan_code'])) ?></td><td class="py-2 pr-3">Rp<?= number_format((int) $pl['amount']) ?></td><td class="py-2 font-semibold"><?= e($pl['status']) ?></td></tr><?php endforeach; ?>
                </tbody></table></div>
        <?php endif; ?>
    </section>
</div>
