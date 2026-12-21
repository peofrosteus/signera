<?php
declare(strict_types=1);

namespace Signera\Tests;

use Signera\Db;
use Signera\Registration;

/** Scenario 2 samt skydd och verifiering vid självregistrering. */
final class RegistrationTest extends TestCase
{
    public function testSelfRegisteredUserBecomesPaidAndUnverified(): void
    {
        $result = Registration::register('Extern Kund', 'kund@example.se', 'ett-langt-losenord');

        $this->assertNotNull($result);
        $user = Db::one('SELECT * FROM users WHERE email = ?', ['kund@example.se']);
        $this->assertSame('paid', $user['tier']);
        $this->assertSame('uploader', $user['role'], 'Självregistrerade får aldrig adminroll');
        $this->assertNull($user['email_verified_at']);
        $this->assertNotSame('ett-langt-losenord', $user['password_hash']);
        $this->assertTrue(password_verify('ett-langt-losenord', $user['password_hash']));
    }

    public function testConsentToTermsAndPrivacyIsRecordedWithVersion(): void
    {
        Registration::register('Extern', 'kund@example.se', 'ett-langt-losenord');
        $rows = Db::all('SELECT document, version FROM user_consents ORDER BY id');
        $this->assertSame([['document' => 'terms', 'version' => 'PLATSHALLARE-0'], ['document' => 'privacy', 'version' => 'PLATSHALLARE-0']], $rows);
    }

    public function testEmailVerificationEnablesAccountOnce(): void
    {
        $result = Registration::register('Extern', 'kund@example.se', 'ett-langt-losenord');

        $this->assertNull(Registration::verify('fel-token-fel-token-fel-token'));
        $verified = Registration::verify($result['token']);
        $this->assertNotNull($verified['email_verified_at']);
        $this->assertNull(Registration::verify($result['token']), 'Länken ska bara fungera en gång');
    }

    public function testDuplicateEmailCreatesNoSecondAccount(): void
    {
        $this->makeUser('free', 'uploader', true, 'finns@example.se');
        $this->assertNull(Registration::register('Annan', 'finns@example.se', 'ett-langt-losenord'));
        $this->assertSame(1, (int) Db::one('SELECT COUNT(*) AS n FROM users')['n']);
    }

    public function testHoneypotAndFastSubmissionAreTreatedAsBots(): void
    {
        $_SESSION['register_shown_at'] = time() - 60;
        $_POST = ['website' => ''];
        $this->assertFalse(Registration::isBot());

        $_POST = ['website' => 'http://spam.example'];
        $this->assertTrue(Registration::isBot());

        $_POST = [];
        $_SESSION['register_shown_at'] = time();
        $this->assertTrue(Registration::isBot(), 'Ett formulär som skickas direkt är troligen en bot');

        unset($_SESSION['register_shown_at']);
        $this->assertTrue(Registration::isBot(), 'Utan att ha visat formuläret är det troligen en bot');
        $_POST = [];
    }

    public function testRegistrationIsRateLimitedPerIp(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse(Registration::rateLimited());
            Registration::recordAttempt();
        }
        $this->assertTrue(Registration::rateLimited());
    }

    public function testRegistrationRouteIsOffUnlessEnabled(): void
    {
        $this->configure('registration_enabled', false);
        $this->assertFalse(Registration::enabled());
    }
}
