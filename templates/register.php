<?php use Signera\Csrf; use Signera\Registration; ?>
<section class="card narrow">
    <h1>Skapa konto</h1>
    <p class="muted">Du kan skicka dokument för digital signering. Varje signeringsärende kostar en fast avgift som du ser innan du betalar. De som ska signera behöver inget konto.</p>
    <?php foreach ($errors as $err): ?><div class="alert alert-error"><?= e($err) ?></div><?php endforeach; ?>
    <form method="post" action="/register" class="stack" autocomplete="on">
        <?= Csrf::field() ?>
        <div class="hp" aria-hidden="true"><label>Lämna tomt<input name="website" tabindex="-1" autocomplete="off"></label></div>
        <label>Namn<input name="name" value="<?= e($old['name']) ?>" required autocomplete="name"></label>
        <label>E-post<input type="email" name="email" value="<?= e($old['email']) ?>" required autocomplete="email"></label>
        <label>Lösenord <span class="muted">(minst <?= Registration::MIN_PASSWORD ?> tecken)</span><input type="password" name="password" required autocomplete="new-password"></label>
        <label>Upprepa lösenord<input type="password" name="password_confirm" required autocomplete="new-password"></label>
        <label class="check">
            <input type="checkbox" name="accept" value="1" required>
            <span>Jag godkänner <a href="/terms" target="_blank" rel="noopener">användarvillkoren</a> och har läst <a href="/privacy" target="_blank" rel="noopener">integritetspolicyn</a>.</span>
        </label>
        <button class="btn btn-primary" type="submit">Skapa konto</button>
    </form>
    <p class="muted small"><a href="/login">Har du redan ett konto? Logga in</a></p>
</section>
