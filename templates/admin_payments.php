<div class="page-head">
    <div>
        <h1>Betalningsöversikt</h1>
        <p class="muted small">Underlag för avstämning mot PayPal. Beloppen är bruttobelopp, inte vinst.</p>
    </div>
    <a class="btn" href="/admin/payments.csv<?= $query !== '' ? '?' . e($query) : '' ?>">Exportera CSV</a>
</div>

<div class="stats">
    <div class="stat"><b><?= (int) $stats['free_users'] ?></b>Gratisanvändare</div>
    <div class="stat"><b><?= (int) $stats['paid_users'] ?></b>Betalande användare</div>
    <div class="stat"><b><?= (int) $stats['captured'] ?></b>Genomförda betalningar</div>
    <div class="stat"><b><?= (int) $stats['pending'] ?></b>Väntande betalningar</div>
    <div class="stat"><b><?= (int) $stats['failed'] ?></b>Misslyckade betalningar</div>
    <div class="stat"><b><?= (int) $stats['refunded'] + (int) $stats['reversed'] ?></b>Återbetalda eller återkallade</div>
</div>

<?php if ($stats['money']): ?>
    <section class="card">
        <h2>Belopp</h2>
        <div class="table-scroll">
        <table class="table">
            <thead><tr><th>Valuta</th><th>Bruttoförsäljning (genomförda)</th><th>Återbetalningar</th><th>Verifierade PayPal-avgifter</th></tr></thead>
            <tbody>
            <?php foreach ($stats['money'] as $m): ?>
                <tr>
                    <td><?= e($m['currency']) ?></td>
                    <td><?= e(money((int) $m['gross'], $m['currency'])) ?></td>
                    <td><?= e(money((int) $m['refunded'], $m['currency'])) ?></td>
                    <td><?= e(money((int) $m['fees'], $m['currency'])) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <p class="muted small">Bruttobeloppen är det kunderna har betalat och kan inkludera moms. Avgifter visas bara när PayPal har rapporterat dem.</p>
    </section>
<?php endif; ?>

<section class="card">
    <form method="get" action="/admin/payments" class="filters">
        <label>Sök<input name="q" value="<?= e($filters['q']) ?>" placeholder="Ordernummer, e-post, PayPal-id…"></label>
        <label>Status
            <select name="status">
                <option value="">Alla</option>
                <?php foreach ($statuses as $st): ?>
                    <option value="<?= e($st) ?>" <?= $filters['status'] === $st ? 'selected' : '' ?>><?= e(payment_status_label($st)) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Från<input type="date" name="from" value="<?= e($filters['from']) ?>"></label>
        <label>Till<input type="date" name="to" value="<?= e($filters['to']) ?>"></label>
        <button class="btn btn-primary" type="submit">Filtrera</button>
        <a class="btn" href="/admin/payments">Rensa</a>
    </form>
</section>

<section class="card">
    <?php if (!$payments): ?>
        <p class="center muted">Inga betalningar matchar.</p>
    <?php else: ?>
    <div class="table-scroll">
    <table class="table">
        <thead><tr><th>Skapad</th><th>Ordernummer</th><th>Användare</th><th>Ärende</th><th>Brutto</th><th>Återbetalt</th><th>Avgift</th><th>Status</th><th>PayPal</th></tr></thead>
        <tbody>
        <?php foreach ($payments as $r): ?>
            <tr>
                <td><?= e(format_dt($r['created_at'])) ?></td>
                <td><code><?= e($r['reference']) ?></code></td>
                <td><?= e($r['user_name']) ?><div class="muted small"><?= e($r['user_email']) ?></div></td>
                <td><a href="/documents/<?= (int) $r['document_id'] ?>"><?= e($r['document_public_id']) ?></a></td>
                <td><?= e(money((int) $r['amount_ore'], $r['currency'])) ?></td>
                <td><?= (int) $r['refunded_ore'] > 0 ? e(money((int) $r['refunded_ore'], $r['currency'])) : '–' ?></td>
                <td><?= $r['fee_ore'] !== null ? e(money((int) $r['fee_ore'], $r['currency'])) : '–' ?></td>
                <td><?= payment_status_badge($r['status']) ?></td>
                <td class="small"><code><?= e($r['provider_order_id'] ?? '–') ?></code><?php if ($r['provider_capture_id']): ?><br><code><?= e($r['provider_capture_id']) ?></code><?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <p class="muted small"><?= (int) $total ?> betalningar · sida <?= (int) $page ?> av <?= (int) $pages ?>
        <?php if ($page > 1): ?> · <a href="/admin/payments?<?= e($query . ($query !== '' ? '&' : '') . 'page=' . ($page - 1)) ?>">Föregående</a><?php endif; ?>
        <?php if ($page < $pages): ?> · <a href="/admin/payments?<?= e($query . ($query !== '' ? '&' : '') . 'page=' . ($page + 1)) ?>">Nästa</a><?php endif; ?>
    </p>
    <?php endif; ?>
</section>
