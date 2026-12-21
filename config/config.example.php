<?php
// Kopiera till config/config.php och fyll i. config.php checkas inte in.
return [
    'app_name' => 'Signera',
    // Utan avslutande snedstreck. Används i länkar i mejl.
    'base_url' => 'https://signera.frosteus.se',
    'timezone' => 'Europe/Stockholm',
    'force_https' => true,
    'debug' => false,

    'db' => [
        // one.com: värd, databasnamn och användare finns i kontrollpanelen under "Databas".
        'dsn' => 'mysql:host=localhost;dbname=signera;charset=utf8mb4',
        'user' => '',
        'pass' => '',
    ],

    'mail' => [
        // 'smtp' (rekommenderas) eller 'mail' för PHP:s mail()-funktion om SMTP inte fungerar från servern.
        'transport' => 'smtp',
        // one.com: send.one.com, port 465 med ssl. Lokalt med Mailpit: localhost, 1025, secure ''.
        'host' => 'send.one.com',
        'port' => 465,
        'secure' => 'ssl', // 'ssl', 'tls' eller ''
        'user' => 'noreply@frosteus.se', // tomt = ingen inloggning (Mailpit)
        'pass' => '',
        'from' => 'noreply@frosteus.se',
        'from_name' => 'Signera',
    ],

    // Sätt en lång slumpsträng för att aktivera /install?token=... vid första installationen.
    // Töm värdet igen när första admin är skapad.
    'install_token' => '',

    // Visa personnummer som ÅÅÅÅMMDD-XXXX på signeringsintyget (true) eller i sin helhet (false).
    'mask_personnummer_on_certificate' => true,

    // Betalning per signeringsärende via PayPal. Se docs/payments.md.
    // Varje värde kan också sättas som miljövariabel (se .env.example), som då har företräde.
    'payments' => [
        // Global strömbrytare. false = alla användare använder det kostnadsfria flödet.
        'enabled' => false,
        'paypal' => [
            'mode' => 'sandbox',   // 'sandbox' eller 'live'
            'client_id' => '',
            'client_secret' => '', // checkas aldrig in och exponeras aldrig i frontend
            'webhook_id' => '',    // id för webhooken som registrerats hos PayPal
            'merchant_id' => '',   // valfritt: om satt kontrolleras mottagaren på varje order
        ],
        // Pris per signeringsärende i minsta valutaenhet (1000 = 10,00 kr). Ändringen gäller bara nya betalningar.
        'price_ore' => 1000,
        'currency' => 'SEK',
    ],

    // Öppen självregistrering (nya användare blir betalande). Lämna false tills villkoren är juridiskt granskade.
    'registration_enabled' => false,
    // Versioner på de villkor som godkänns vid registrering. Ändra när texterna byts ut.
    'legal' => [
        'terms_version' => 'PLATSHALLARE-0',
        'privacy_version' => 'PLATSHALLARE-0',
    ],

    'max_upload_mb' => 20,
    'invite_valid_hours' => 72,
];
