<?php /** Platshållare: får INTE användas i offentlig drift. Ersätt med juridiskt granskade texter, se docs/payments.md. */ ?>
<div class="alert alert-error" role="alert">
    <b>PLATSHÅLLARE.</b> Den här texten är inte ett juridiskt avtal och måste ersättas innan tjänsten lanseras för externa användare.
</div>
<section class="card">
    <h1><?= $kind === 'terms' ? 'Användarvillkor' : 'Integritetspolicy' ?></h1>
    <p class="muted small">Version: <?= e($version) ?></p>
    <?php if ($kind === 'terms'): ?>
        <p>[Här ska de slutgiltiga användarvillkoren stå: tjänstens omfattning, pris och betalning, återbetalning, ansvarsbegränsning, tillämplig lag.]</p>
    <?php else: ?>
        <p>[Här ska den slutgiltiga integritetspolicyn stå: vilka personuppgifter som behandlas (bl.a. namn, e-post och personnummer för undertecknare), ändamål, rättslig grund, lagringstid, personuppgiftsbiträden (t.ex. PayPal) och registrerades rättigheter.]</p>
    <?php endif; ?>
</section>
