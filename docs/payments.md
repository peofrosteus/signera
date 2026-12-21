# Betalning och användarkategorier

Den här sidan beskriver betalning per signeringsärende via PayPal, användarkategorierna FREE och PAID, och hur du tar funktionen i drift. Allt är **avstängt som standard**: utan ändringar i `config/config.php` fungerar Signera precis som förut.

## Hur det fungerar

### Användarkategorier

| Kategori | Betalar? | Vilka |
|---|---|---|
| **FREE** (Gratis) | Nej. Flödet är oförändrat: dokumentet skickas direkt. | Alla som fanns innan funktionen infördes, och användare som en administratör bjuder in som gratis. |
| **PAID** (Betalande) | Ja, 10,00 kr per signeringsärende, en gång, oavsett antal undertecknare. | Alla som registrerar sig själva, och användare som en administratör gör betalande. |

Kategorin (`users.tier`) är **skild från rollen** (`users.role`: admin eller uppladdare). En admin kan vara FREE eller PAID utan att behörigheterna ändras.

Bara de som **skickar** ett ärende kan behöva betala. Den som bara ska signera betalar aldrig, och det kostar inget att ladda ner det färdigsignerade dokumentet.

### Betalningsflödet (PAID)

1. Användaren laddar upp PDF och anger undertecknare ("Spara och granska"). Priset visas redan i formuläret.
2. Ärendet sparas som **utkast** (`documents.status = 'draft'`, `payment_required = 1`). Inget skickas.
3. På utkastets sida ser användaren totalpriset och trycker **"Godkänn och betala 10,00 kr med PayPal"**.
4. Servern skapar en PayPal-order (Orders v2, intent `CAPTURE`) med det pris som servern bestämmer, och användaren skickas till PayPal.
5. Efter godkännande skickas användaren tillbaka till `/payments/return`. **Omdirigeringen räknas inte som bevis.** Servern hämtar ordern från PayPal, genomför capture och verifierar svaret.
6. Vid verifierad betalning sätts betalningen till `completed`, ärendet aktiveras (`pending`) och signeringsförfrågningarna skickas, exakt en gång.
7. Webhooks från PayPal fångar upp det som missas (webbläsaren stängdes, svar försenat, återbetalning).

Servern verifierar alltid: orderns id, att ordern tillhör rätt lokal betalning (`reference_id`), mottagaren (om `merchant_id` är satt), belopp, valuta, att capture är `COMPLETED`, att capture-id:t inte redan används, och att användaren äger betalningen. Frontend bestämmer aldrig pris, status, kategori eller om ett ärende får aktiveras.

Till PayPal skickas bara ett **opakt internt ordernummer** (t.ex. `Signeringsärende 3F9A…`). Aldrig dokumentnamn, titel, personnummer, undertecknare eller användaruppgifter. Applikationen hanterar eller lagrar aldrig kortuppgifter.

### Betalningsstatus

`payments.status` är skild från dokumentets status.

| Status | Betydelse |
|---|---|
| `pending` | Lokal order skapad, väntar på att köparen godkänner hos PayPal. |
| `approved` | Köparen har godkänt, capture pågår eller är obekräftad (t.ex. timeout eller PayPal granskar). |
| `completed` | Verifierad. Ärendet är aktiverat. |
| `failed` | Nekad, eller avvisad vid verifiering (fel belopp/valuta/mottagare). |
| `cancelled` | Köparen avbröt, eller ordern gick ut. Utkastet ligger kvar. |
| `refunded` | Helt återbetald (delåterbetalning ger `completed` och `refunded_ore > 0`). |
| `reversed` | Återkallad av PayPal (t.ex. tvist). |

En återbetalning eller tvist **ändrar aldrig** ärendet, signeringarna eller de signerade PDF:erna. Den registreras bara på betalningen och syns i översikten.

### Idempotens och samtidighet

- Databasen tillåter bara **en aktiv betalning per ärende** (unikt index på `active_document_id`) och unika `provider_order_id` och `provider_capture_id`.
- Capture "claimas" atomiskt (`capturing_at`) så att retur och webhook inte capturar samtidigt. PayPal-anropen har dessutom `PayPal-Request-Id`.
- Utkast aktiveras med `UPDATE … WHERE status = 'draft'`, och varje undertecknare claimas med `last_sent_at IS NULL`. Upprepade webhooks, omladdningar och dubbelklick ger därför inga dubbla utskick.
- Webhook-händelser sparas på event-id och behandlas en gång. Återbetalningar dedupliceras på refund-id.
- Är utfallet osäkert (timeout) rör appen inte betalningen. Nästa gång användaren öppnar utkastet, eller när webhooken kommer, läses den **befintliga ordern** hos PayPal innan något nytt skapas.

### Priset

Ett enda ställe: `Signera\Payments\PricingPolicy::quote()`, som läser `payments.price_ore` och `payments.currency`. Priset sparas på betalningen när ordern skapas (`amount_ore`, `currency`), så en prisändring påverkar aldrig redan skapade ordrar eller genomförda betalningar. Belopp hanteras som heltal i minsta valutaenhet (1000 = 10,00 kr). Inga flyttal.

Priset i gränssnittet är ett **totalpris**. Appen gör inga antaganden om momsstatus.

## Konfiguration

Sätts under `payments` i `config/config.php` (se `config/config.example.php`). En miljövariabel med samma innebörd har företräde (se `.env.example`). Appen läser ingen `.env`-fil själv.

| Config | Miljövariabel | Förval | |
|---|---|---|---|
| `payments.enabled` | `PAYMENTS_ENABLED` | `false` | Global strömbrytare. |
| `payments.paypal.mode` | `PAYPAL_MODE` | `sandbox` | `sandbox` eller `live`. Byt utan kodändring. |
| `payments.paypal.client_id` | `PAYPAL_CLIENT_ID` | | |
| `payments.paypal.client_secret` | `PAYPAL_CLIENT_SECRET` | | Hemlig. Aldrig i git, frontend, loggar eller felmeddelanden. |
| `payments.paypal.webhook_id` | `PAYPAL_WEBHOOK_ID` | | Id för den registrerade webhooken. |
| `payments.paypal.merchant_id` | `PAYPAL_MERCHANT_ID` | | Valfritt. Om satt kontrolleras mottagaren på varje order. Rekommenderas i live. |
| `payments.price_ore` | `PRICE_PER_DOCUMENT_ORE` | `1000` | 10,00 kr. |
| `payments.currency` | `PAYMENT_CURRENCY` | `SEK` | |
| `registration_enabled` | | `false` | Öppnar `/register`. |
| `legal.terms_version`, `legal.privacy_version` | | `PLATSHALLARE-0` | Version som registreras när en användare godkänner. |

### Av och på

- **`enabled = false`:** nya ärenden skickas direkt för alla, som förut. Redan påbörjade betalningspliktiga utkast förblir betalningspliktiga, men betalning kan inte startas förrän funktionen slås på igen (eller så kastas utkastet). Webhooks för redan startade betalningar tas fortfarande emot och behandlas.
- **`enabled = true` men PayPal är felkonfigurerat eller nere:** betalande användare kan **inte** skicka ärenden gratis. De får ett tydligt felmeddelande och utkastet ligger kvar. **Gratisanvändare påverkas inte alls** och anropar aldrig PayPal.

## Administration

### Ändra användarkategori

Som admin: **Användare** → kolumnen *Kategori* → välj Gratis eller Betalande. Ändringen sparas direkt och loggas (`tier_changes`: vem, när, gammal och ny kategori). Listan visar när och av vem kategorin senast ändrades, kan filtreras på kategori, och har en länk till användarens betalningshistorik.

En kategoriändring gäller bara **nya** ärenden. Redan skickade eller betalda ärenden, och utkast som påbörjats som betalningspliktiga, påverkas inte. Vanliga användare kan inte ändra kategori: kontrollen sitter på servern (`Tiers::change`), inte bara i gränssnittet.

När en admin bjuder in en användare väljer admin kategori (förval Gratis).

### Betalningsöversikt och CSV

**Betalningsöversikt** (endast admin, `/admin/payments`): antal gratis- och betalande användare, genomförda/väntande/misslyckade/återbetalda betalningar, bruttoförsäljning, återbetalningar och PayPals avgifter per valuta, samt en sökbar lista (ordernummer, e-post, PayPal-id; filter på status och datum).

**Exportera CSV** ger samma lista (med aktuella filter) för avstämning mot PayPals rapporter: ordernummer, tider, användare, status, valuta, brutto, återbetalt, PayPal-avgift (bara när PayPal rapporterat den), PayPal order- och capture-id. Semikolonseparerad, UTF-8, skyddad mot formelinjektion i kalkylprogram.

Bruttobeloppen är vad kunderna betalat och kan inkludera moms. De är **inte vinst**. Det här är inte ett bokföringssystem.

### Användarens betalningshistorik

Betalande användare ser **Betalningar** i menyn: datum, ordernummer, belopp, valuta, status och referens till ärendet.

## Självregistrering

Av som standard (`registration_enabled = false`). När den slås på:

- `/register`: namn, e-post, lösenord (minst 10 tecken), godkännande av villkor och integritetspolicy. Kontot blir **PAID**.
- E-postadressen måste **verifieras** innan ett ärende får skickas (gäller alla användare, men befintliga och inbjudna räknas som verifierade).
- Skydd: honeypot-fält, minsta ifyllnadstid, högst 5 registreringsförsök per IP och timme, CSRF. Svaret avslöjar inte om en adress redan finns.
- Lösenordsåterställning finns redan (`/password/forgot`).
- Godkända villkor sparas i `user_consents` med version, tid och IP.

> **Villkoren är platshållare.** Sidorna `/terms` och `/privacy` (`templates/legal.php`) innehåller bara en tydlig platshållare. De är inte juridiska avtal och **måste ersättas med granskade texter före offentlig lansering**. Byt version i `legal.*_version` när texterna ändras.

## Migrering och återställning

### Vad migreringen gör (`migrations/002_payments.sql`)

- Lägger till `users.tier` och sätter **alla befintliga användare till `free`**. Nya rader får standardvärdet `paid`.
- Markerar befintliga användares e-post som verifierad.
- Lägger till `documents.payment_required` (0 för alla befintliga) och statusen `draft`.
- Skapar `payments`, `payment_refunds`, `webhook_events`, `tier_changes`, `user_consents` och `registration_attempts`.
- Ingen befintlig data tas bort eller ändras utöver de nya kolumnerna. Pågående och tidigare ärenden får aldrig betalningskrav i efterhand.

### Genomförande

1. **Ta en databasdump** (`mysqldump`) och en kopia av `storage/`.
2. `git pull && composer install --no-dev --optimize-autoloader`
3. `php bin/install.php`. Bara migreringar som inte körts körs, ingen ny admin skapas.
4. Kontrollera att inloggning och ett provärende fungerar. Betalningar är fortfarande avstängda.

MySQL kan inte rulla tillbaka DDL i en transaktion. Misslyckas migreringen halvvägs, återställ från dumpen och försök igen.

### Återställning

`docs/rollback-002.sql` återställer schemat. **Använd den bara om inga betalningar genomförts**, annars förloras betalningshistoriken. Den ligger utanför `migrations/` med flit så att den aldrig körs automatiskt. Det säkraste är normalt att stänga av funktionen (`payments.enabled = false`) och behålla schemat, eller att återställa från dumpen.

## PayPal: konto, app och uppgifter

1. Skapa/logga in på ett PayPal-konto på <https://developer.paypal.com> → **Dashboard**.
2. **Apps & Credentials** → välj **Sandbox** → **Create App** (typ *Merchant*). Kopiera **Client ID** och **Secret** till `payments.paypal.client_id` / `client_secret`.
3. **Testkonton:** under *Testing Tools → Sandbox Accounts* finns ett *Business*-konto (säljare) och ett *Personal*-konto (köpare). Köparkontot använder du för att betala vid test. Kontrollera att säljarkontot kan ta emot **SEK**.
4. **Webhook:** i appens inställningar → **Webhooks → Add Webhook**:
   - **URL:** `https://<din-domän>/webhooks/paypal`
   - **Händelser:** `CHECKOUT.ORDER.APPROVED`, `PAYMENT.CAPTURE.COMPLETED`, `PAYMENT.CAPTURE.DENIED`, `PAYMENT.CAPTURE.PENDING`, `PAYMENT.CAPTURE.REFUNDED`, `PAYMENT.CAPTURE.REVERSED`
   - Kopiera **Webhook ID** till `payments.paypal.webhook_id`.
5. **Live:** gör samma sak under fliken **Live** med ett verifierat PayPal Business-konto. Sätt `mode` till `live` och byt Client ID, Secret och Webhook ID. Fyll gärna i `merchant_id` (visas under kontoinställningarna).

Webhooken måste nå servern över **HTTPS** på en publik adress. Signaturen verifieras mot PayPals `verify-webhook-signature`. Allt utan giltig signatur avvisas (401) innan något behandlas.

## Testa

### Automatiska tester

Kräver `docker compose up -d` (MySQL på port 3307) och `composer install` (inkl. dev-beroenden):

```sh
vendor/bin/phpunit
```

Testerna körs mot en **separat databas** (`signera_test`) som skapas om vid varje körning, och aldrig mot din utvecklingsdatabas. PayPal ersätts med en fake (`tests/FakePayPal.php`): inga nätverksanrop och inga riktiga betalningar. Mejl fångas upp i testerna. Anslutningen kan ändras med `TEST_DB_HOST`, `TEST_DB_PORT`, `TEST_DB_USER` och `TEST_DB_PASS`.

Om `pdo_mysql` inte är aktiverat i php.ini: `php -d extension=pdo_mysql -d extension=mbstring vendor/bin/phpunit`.

### Manuellt i PayPal Sandbox

Automatiska tester kan inte bevisa att PayPals riktiga API beter sig som appen förväntar sig. Följande **måste** verifieras manuellt i Sandbox före produktion:

1. Sätt `enabled = true`, sandbox-uppgifter och `base_url` (lokalt går `http://localhost:8000`). Skapa en PAID-användare och ett utkast. Verifiera att priset 10,00 kr visas och att inget mejl skickas.
2. Klicka *Godkänn och betala*. Du ska landa på PayPals sandbox-sida. Logga in med köparkontot och godkänn. Verifiera att du kommer tillbaka, att ärendet blir *Väntar*, att undertecknarna får mejl **en gång**, och att betalningen syns som *Genomförd* (med avgift) under **Betalningar** och i översikten.
3. **Avbryt** på PayPals sida. Verifiera att utkastet ligger kvar och att *Betala* fungerar igen utan en dubblett.
4. Betala, men **stäng webbläsaren** på PayPal efter godkännande. Verifiera (kräver webhook) att ärendet ändå aktiveras.
5. Ladda om returnsidan flera gånger. Inga nya betalningar eller utskick.
6. Gör en **återbetalning** i sandbox-dashboarden. Verifiera att status blir *Återbetald* och att ärendet och de signerade filerna är orörda.
7. Prova ett köparkonto som nekar betalning, om möjligt.
8. Verifiera att `Content-Security-Policy` inte blockerar något: omdirigeringen till PayPal går via mellansidan `payment_redirect` just för att `form-action 'self'` annars kan blockera den.

**Lokalt och webhooks:** returflödet fungerar utan publik adress. För att testa webhooks lokalt behövs en tunnel (t.ex. ngrok eller Cloudflare Tunnel) vars HTTPS-adress registreras som webhook-URL. Alternativt skickar du testhändelser från Dashboard → Webhooks Simulator (de har påhittade order-id och ignoreras därför av appen, vilket bekräftar signaturverifieringen).

## Checklista: produktionssättning

- [ ] Databasdump och kopia av `storage/` tagna.
- [ ] `git pull`, `composer install --no-dev --optimize-autoloader`, `php bin/install.php` körda. Kontrollera att befintliga användare är FREE och kan logga in och skicka som förut.
- [ ] `vendor/bin/phpunit` grönt på utvecklingsmaskinen.
- [ ] Hela sandbox-listan ovan genomförd, inklusive webhook och återbetalning.
- [ ] Verifierat PayPal Business-konto med SEK. **Live**-app skapad, uppgifter i `config/config.php` (aldrig i git).
- [ ] `payments.paypal.mode = 'live'`, live Client ID/Secret/Webhook ID, och `merchant_id` satt.
- [ ] Live-webhook registrerad på `https://<domän>/webhooks/paypal` med rätt händelser. Skicka en testhändelse.
- [ ] `base_url` är den publika HTTPS-adressen och `force_https = true`.
- [ ] `config/config.php` har inte webbåtkomst (kontrollera att `/config/config.php`, `/docs/` och `/tests/` ger 403/404).
- [ ] Villkor och integritetspolicy ersatta med juridiskt granskade texter, versionerna uppdaterade. **Platshållarna får inte vara kvar.**
- [ ] Bedömning av personuppgiftsbehandling (GDPR) för externa kunder: personnummer, personuppgiftsbiträden (PayPal, webbhotell, e-post), lagringstider och radering. Det här ligger utanför koden.
- [ ] Beslut om moms och säljarens uppgifter på kvitto/faktura (appen utfärdar inga kvitton).
- [ ] Gör en **riktig provbetalning** med ett eget konto och återbetala den.
- [ ] `payments.enabled = true`. Först därefter `registration_enabled = true` om öppen registrering önskas.
- [ ] Övervaka `storage/logs/php-error.log` de första dagarna (sök efter "Betalning:" och "PayPal:").

## Känd begränsning och risker

- **Mot riktiga PayPal verifierat bara via Sandbox.** Fakeobjektet i testerna efterliknar API:t så som det är dokumenterat. Avvikelser upptäcks först i manuell Sandbox-test.
- **Betalning avslutas av en person som stänger webbläsaren utan webhook:** ärendet aktiveras först nästa gång användaren öppnar utkastet (appen kontrollerar då ordern). Registrera webhooken för att undvika fördröjningen.
- **Kasta utkast under pågående betalning:** nekas om betalningen är godkänd eller genomförd. Ett utkast med obekräftad order kan kastas, och en betalning som ändå slutförs hos PayPal efteråt syns som genomförd i översikten för ett avbrutet ärende och måste återbetalas manuellt.
- **Obetalda utkast** ligger kvar (PDF och undertecknare lagras) tills användaren kastar dem. Det finns inget cron-jobb som rensar dem.
- **PayPals avgifter** visas bara när PayPal rapporterat dem i capture-svaret.
- **Fakturering/kvitton:** appen utfärdar inga. Kunden får PayPals kvitto.
- **Rate limiting** finns för inloggning och registrering men inte för betalningsstart. Den begränsas av att den kräver inloggning, CSRF och en enda aktiv betalning per ärende.
