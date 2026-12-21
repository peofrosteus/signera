<div class="page-head">
    <div>
        <h1><?= isset($subject) ? 'Betalningar: ' . e($subject['name']) : 'Betalningar' ?></h1>
        <?php if (isset($subject)): ?><p class="muted small"><?= e($subject['email']) ?> · <a href="/users">Tillbaka till användare</a></p><?php endif; ?>
    </div>
</div>

<?php if (!$payments): ?>
    <section class="card center"><p>Inga betalningar ännu.</p></section>
<?php else: ?>
    <section class="card">
        <div class="table-scroll">
        <table class="table">
            <thead><tr><th>Datum</th><th>Ordernummer</th><th>Belopp</th><th>Valuta</th><th>Status</th><th>Signeringsärende</th></tr></thead>
            <tbody>
            <?php foreach ($payments as $pay): ?>
                <tr>
                    <td><?= e(format_dt($pay['paid_at'] ?? $pay['created_at'])) ?></td>
                    <td><code><?= e($pay['reference']) ?></code></td>
                    <td><?= e(money((int) $pay['amount_ore'], $pay['currency'])) ?>
                        <?php if ((int) $pay['refunded_ore'] > 0): ?><div class="muted small">Återbetalt <?= e(money((int) $pay['refunded_ore'], $pay['currency'])) ?></div><?php endif; ?></td>
                    <td><?= e($pay['currency']) ?></td>
                    <td><?= payment_status_badge($pay['status']) ?></td>
                    <td><a href="/documents/<?= (int) $pay['document_id'] ?>"><?= e($pay['document_public_id']) ?></a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </section>
<?php endif; ?>
