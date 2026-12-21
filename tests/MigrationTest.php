<?php
declare(strict_types=1);

namespace Signera\Tests;

use PHPUnit\Framework\TestCase;
use Signera\App;
use Signera\Db;
use Signera\Documents;

/** Scenario 1 och 14: migreringen på en databas som har data från före betalningsfunktionen. */
final class MigrationTest extends TestCase
{
    private \PDO $legacy;
    private \PDO $main;

    protected function setUp(): void
    {
        $this->main = Db::pdo();
        $dsn = preg_replace('/dbname=[^;]+/', 'dbname=signera_test_legacy', (string) App::config('db.dsn'));
        $this->legacy = new \PDO($dsn, (string) App::config('db.user'), (string) App::config('db.pass'), [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->legacy->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($this->legacy->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) as $t) {
            $this->legacy->exec("DROP TABLE `$t`");
        }
        $this->legacy->exec('SET FOREIGN_KEY_CHECKS = 1');
        $this->usePdo($this->legacy);
    }

    protected function tearDown(): void
    {
        $this->usePdo($this->main);
    }

    private function usePdo(\PDO $pdo): void
    {
        (new \ReflectionClass(Db::class))->getProperty('pdo')->setValue(null, $pdo);
    }

    /** Bygger databasen så som den såg ut före migrering 002, med riktiga data. */
    private function seedLegacy(): void
    {
        $sql = (string) file_get_contents(App::path('migrations/001_init.sql'));
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            $this->legacy->exec($statement);
        }
        $this->legacy->exec('CREATE TABLE migrations (name VARCHAR(190) PRIMARY KEY, run_at DATETIME NOT NULL) ENGINE=InnoDB');
        $this->legacy->exec("INSERT INTO migrations VALUES ('001_init.sql', NOW())");
        $this->legacy->exec("INSERT INTO users (name, email, password_hash, role, created_at) VALUES
            ('Ordförande', 'ordf@example.se', 'x', 'admin', '2026-01-01 10:00:00'),
            ('Kassör', 'kassor@example.se', 'x', 'uploader', '2026-01-02 10:00:00'),
            ('Inbjuden', 'inb@example.se', NULL, 'uploader', '2026-01-03 10:00:00')");
        $this->legacy->exec("INSERT INTO documents (public_id, title, original_filename, stored_path, sha256, page_count, status, created_by, created_at)
            VALUES ('AAAAAAAAAAAAAAAA', 'Protokoll', 'p.pdf', 'p.pdf', '" . str_repeat('a', 64) . "', 2, 'pending', 2, '2026-02-01 10:00:00')");
        foreach ([1, 2] as $i) {
            $this->legacy->exec("INSERT INTO signers (document_id, position, name, email, personnummer, token_hash, last_sent_at)
                VALUES (1, $i, 'S$i', 's$i@example.se', '19900101-1234', '" . str_repeat((string) $i, 64) . "', '2026-02-01 10:00:00')");
        }
    }

    public function testExistingUsersBecomeFreeAndKeepTheirData(): void
    {
        $this->seedLegacy();
        $ran = Db::migrate();

        $this->assertSame(['002_payments.sql'], $ran);
        $users = Db::all('SELECT * FROM users ORDER BY id');
        $this->assertCount(3, $users);
        foreach ($users as $user) {
            $this->assertSame('free', $user['tier'], 'Alla befintliga användare ska bli FREE');
            $this->assertNotNull($user['email_verified_at'], 'Befintliga användare räknas som verifierade');
        }
        $this->assertSame(['admin', 'uploader', 'uploader'], array_column($users, 'role'), 'Roller ska vara orörda');
        $this->assertSame('ordf@example.se', $users[0]['email']);
        $this->assertSame('x', $users[0]['password_hash'], 'Lösenordshash ska vara orörd');
    }

    public function testUsersCreatedAfterMigrationDefaultToPaid(): void
    {
        $this->seedLegacy();
        Db::migrate();
        $id = Db::insert('users', ['name' => 'Ny', 'email' => 'ny@example.se', 'created_at' => Db::now()]);
        $this->assertSame('paid', Db::one('SELECT tier FROM users WHERE id = ?', [$id])['tier']);
    }

    public function testExistingDocumentsAreUntouchedAndNeverRequirePayment(): void
    {
        $this->seedLegacy();
        Db::migrate();

        $doc = Documents::find(1);
        $this->assertSame('pending', $doc['status']);
        $this->assertSame('Protokoll', $doc['title']);
        $this->assertSame(0, (int) $doc['payment_required'], 'Pågående ärenden får aldrig beläggas med betalningskrav i efterhand');
        $this->assertSame(0, (int) Db::one('SELECT COUNT(*) AS n FROM payments')['n']);
        $this->assertCount(2, Documents::signers(1));
    }

    public function testExistingSigningStillWorksAfterMigration(): void
    {
        $this->seedLegacy();
        Db::migrate();

        $signer = Documents::signers(1)[0];
        Documents::sign($signer);

        $this->assertSame('signed', Db::one('SELECT status FROM signers WHERE id = ?', [$signer['id']])['status']);
        $this->assertSame('pending', Documents::find(1)['status'], 'Ärendet väntar på den andra undertecknaren');
    }

    public function testRerunningMigrationIsHarmless(): void
    {
        $this->seedLegacy();
        Db::migrate();
        $this->assertSame([], Db::migrate());
        $this->assertCount(3, Db::all('SELECT id FROM users'));
    }
}
