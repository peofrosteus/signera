<?php use Signera\View; ?>
<p>Hej <?= e($user['name']) ?>,</p>
<p>Någon försökte skapa ett nytt konto i Signera med den här e-postadressen, men du har redan ett konto.</p>
<?= View::fetch('mail/_button', ['href' => $link, 'label' => 'Logga in']) ?>
<p style="font-size:13px;color:#52606d;">Har du glömt lösenordet kan du <a href="<?= e($reset) ?>">välja ett nytt</a>. Var det inte du kan du bortse från det här mejlet.</p>
