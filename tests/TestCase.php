<?php
declare(strict_types=1);

namespace Signera\Tests;

use PHPUnit\Framework\TestCase as BaseTestCase;
use Signera\App;
use Signera\Auth;
use Signera\Db;
use Signera\Documents;
use Signera\Mailer;
use Signera\Payments\PaymentService;

abstract class TestCase extends BaseTestCase
{
    protected FakePayPal $paypal;
    /** @var list<array{to: string, template: string, data: array}> */
    protected array $mails = [];
    private array $baseConfig = [];

    protected function setUp(): void
    {
        $this->baseConfig = (new \ReflectionClass(App::class))->getProperty('config')->getValue();
        $this->cleanDatabase();
        $_SESSION = [];
        Auth::forget();
        $this->paypal = new FakePayPal();
        PaymentService::useApi($this->paypal);
        $this->mails = [];
        Mailer::$sink = function (string $to, string $name, string $subject, string $template, array $data): bool {
            $this->mails[] = ['to' => $to, 'template' => $template, 'data' => $data];
            return true;
        };
    }

    protected function tearDown(): void
    {
        App::setConfig($this->baseConfig);
        PaymentService::useApi(null);
        Mailer::$sink = null;
        $this->cleanDatabase();
    }

    private function cleanDatabase(): void
    {
        $pdo = Db::pdo();
        foreach ($pdo->query('SELECT stored_path FROM documents')->fetchAll(\PDO::FETCH_COLUMN) as $file) {
            @unlink(App::path('storage/originals/' . $file));
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach (['payment_refunds', 'payments', 'webhook_events', 'tier_changes', 'user_consents', 'registration_attempts',
                  'audit_log', 'signers', 'documents', 'login_attempts', 'users'] as $table) {
            $pdo->exec("DELETE FROM $table");
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    /** Ändrar en konfigurationsnyckel under ett test (återställs i tearDown). */
    protected function configure(string $path, mixed $value): void
    {
        $config = (new \ReflectionClass(App::class))->getProperty('config')->getValue();
        $ref = &$config;
        foreach (explode('.', $path) as $part) {
            $ref = &$ref[$part];
        }
        $ref = $value;
        App::setConfig($config);
    }

    protected function makeUser(string $tier = 'paid', string $role = 'uploader', bool $verified = true, ?string $email = null): array
    {
        static $n = 0;
        $n++;
        $id = Db::insert('users', [
            'name' => "Användare $n",
            'email' => $email ?? "user$n@example.se",
            'password_hash' => password_hash('losenord12345', PASSWORD_DEFAULT),
            'role' => $role,
            'tier' => $tier,
            'email_verified_at' => $verified ? Db::now() : null,
            'created_at' => Db::now(),
        ]);
        return Db::one('SELECT * FROM users WHERE id = ?', [$id]);
    }

    /** Skapar ett ärende på samma sätt som DocumentController::store, med betalningskrav enligt servern. */
    protected function makeDocument(array $user, ?bool $paymentRequired = null, int $signers = 2): array
    {
        $paymentRequired ??= PaymentService::requiredFor($user);
        $tmp = tempnam(sys_get_temp_dir(), 'sig');
        file_put_contents($tmp, "%PDF-1.4\n%test\n");
        $list = [];
        for ($i = 1; $i <= $signers; $i++) {
            $list[] = ['name' => "Undertecknare $i", 'email' => "signer$i@example.se", 'personnummer' => '19900101-1234'];
        }
        $id = Documents::create($user, 'Hemligt avtal', '', 'avtal.pdf', $tmp, 1, $list, $paymentRequired);
        return Documents::find($id);
    }

    protected function reload(array $row, string $table): array
    {
        return Db::one("SELECT * FROM $table WHERE id = ?", [$row['id']]);
    }

    /** Antal gånger en inbjudan har skickats (eller försökt skickas) för ärendet. */
    protected function invitesSent(int $documentId): int
    {
        return (int) Db::one("SELECT COUNT(*) AS n FROM audit_log WHERE document_id = ? AND event IN ('sent', 'mail_failed')", [$documentId])['n'];
    }

    /** Antal skickade signeringsförfrågningar (mejl) hittills i testet. */
    protected function signRequestMails(): int
    {
        return count(array_filter($this->mails, fn ($m) => $m['template'] === 'sign_request'));
    }

    protected function paymentCount(?int $documentId = null): int
    {
        return (int) ($documentId === null
            ? Db::one('SELECT COUNT(*) AS n FROM payments')['n']
            : Db::one('SELECT COUNT(*) AS n FROM payments WHERE document_id = ?', [$documentId])['n']);
    }

    /** Hela vägen: starta, godkänn hos PayPal och ta emot returen. */
    protected function payFully(array $user, array $document): array
    {
        $start = PaymentService::startCheckout($user, $document);
        $this->assertSame('redirect', $start['result']);
        $orderId = $this->paypal->lastOrderId();
        $this->paypal->approve($orderId);
        return PaymentService::handleReturn($user, $orderId);
    }
}
