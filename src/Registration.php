<?php
declare(strict_types=1);

namespace Signera;

/** Självregistrering: nya användare får kategorin PAID och måste verifiera sin e-postadress. */
final class Registration
{
    public const MIN_PASSWORD = 10;
    private const MAX_PER_IP_PER_HOUR = 5;
    private const MIN_FORM_SECONDS = 3;

    public static function enabled(): bool
    {
        return (bool) App::config('registration_enabled', false);
    }

    /** Aktuella villkorsversioner. Se docs/payments.md: texterna är platshållare tills de ersatts. */
    public static function termsVersion(): string
    {
        return (string) App::config('legal.terms_version', 'PLATSHALLARE-0');
    }

    public static function privacyVersion(): string
    {
        return (string) App::config('legal.privacy_version', 'PLATSHALLARE-0');
    }

    /** Spärrar enkel automatisk massregistrering: honeypot, minsta ifyllnadstid och IP-begränsning. */
    public static function isBot(): bool
    {
        if (Http::post('website') !== '') {
            return true;
        }
        $shownAt = (int) ($_SESSION['register_shown_at'] ?? 0);
        return $shownAt === 0 || time() - $shownAt < self::MIN_FORM_SECONDS;
    }

    public static function rateLimited(): bool
    {
        $since = date('Y-m-d H:i:s', time() - 3600);
        $n = (int) Db::one('SELECT COUNT(*) AS n FROM registration_attempts WHERE ip = ? AND created_at > ?', [Http::ip(), $since])['n'];
        return $n >= self::MAX_PER_IP_PER_HOUR;
    }

    public static function recordAttempt(): void
    {
        Db::insert('registration_attempts', ['ip' => Http::ip(), 'created_at' => Db::now()]);
    }

    /**
     * Skapar ett konto med kategorin PAID. Returnerar användaren, eller null om e-postadressen redan finns.
     * @return array{user: array, token: string}|null
     */
    public static function register(string $name, string $email, string $password): ?array
    {
        if (Db::one('SELECT id FROM users WHERE email = ?', [$email]) !== null) {
            return null;
        }
        [$token, $hash] = Token::generate();
        $now = Db::now();
        try {
            $id = Db::transaction(function () use ($name, $email, $password, $hash, $now) {
                $id = Db::insert('users', [
                    'name' => $name,
                    'email' => $email,
                    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                    'role' => 'uploader',
                    'tier' => 'paid',
                    'verify_token_hash' => $hash,
                    'verify_expires' => date('Y-m-d H:i:s', time() + 48 * 3600),
                    'created_at' => $now,
                ]);
                foreach (['terms' => self::termsVersion(), 'privacy' => self::privacyVersion()] as $document => $version) {
                    Db::insert('user_consents', [
                        'user_id' => $id,
                        'document' => $document,
                        'version' => $version,
                        'accepted_at' => $now,
                        'ip' => Http::ip(),
                    ]);
                }
                return $id;
            });
        } catch (\PDOException) {
            return null; // samtidig registrering med samma adress
        }
        return ['user' => Db::one('SELECT * FROM users WHERE id = ?', [$id]), 'token' => $token];
    }

    /** Ny verifieringslänk för en inloggad, ännu overifierad användare. */
    public static function issueVerificationToken(int $userId): string
    {
        [$token, $hash] = Token::generate();
        Db::run(
            'UPDATE users SET verify_token_hash = ?, verify_expires = ? WHERE id = ? AND email_verified_at IS NULL',
            [$hash, date('Y-m-d H:i:s', time() + 48 * 3600), $userId]
        );
        return $token;
    }

    public static function verify(string $token): ?array
    {
        $user = Db::one(
            'SELECT * FROM users WHERE verify_token_hash = ? AND verify_expires > ? AND active = 1',
            [Token::hash($token), Db::now()]
        );
        if ($user === null) {
            return null;
        }
        Db::run(
            'UPDATE users SET email_verified_at = COALESCE(email_verified_at, ?), verify_token_hash = NULL, verify_expires = NULL WHERE id = ?',
            [Db::now(), $user['id']]
        );
        return Db::one('SELECT * FROM users WHERE id = ?', [$user['id']]);
    }
}
