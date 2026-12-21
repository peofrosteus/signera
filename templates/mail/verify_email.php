<?php use Signera\View; ?>
<p>Hej <?= e($user['name']) ?>,</p>
<p>Välkommen till Signera! Bekräfta din e-postadress så att du kan skicka dokument för signering.</p>
<?= View::fetch('mail/_button', ['href' => $link, 'label' => 'Verifiera e-postadress']) ?>
<p style="font-size:13px;color:#52606d;">Länken gäller i 48 timmar. Om det inte var du som skapade kontot kan du bortse från det här mejlet.</p>
