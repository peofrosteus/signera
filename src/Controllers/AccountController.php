<?php
declare(strict_types=1);

namespace Signera\Controllers;

use Signera\App;
use Signera\Auth;
use Signera\Db;
use Signera\Http;
use Signera\HttpError;
use Signera\Mailer;
use Signera\Registration;
use Signera\Session;
use Signera\View;

/** Självregistrering, e-postverifiering och villkorssidor. */
final class AccountController
{
    public static function registerForm(): void
    {
        self::requireEnabled();
        $_SESSION['register_shown_at'] = time();
        View::render('register', ['title' => 'Skapa konto', 'errors' => [], 'old' => ['name' => '', 'email' => '']]);
    }

    public static function register(): void
    {
        self::requireEnabled();
        if (Registration::rateLimited()) {
            throw new HttpError(429, 'För många registreringar. Försök igen senare.');
        }
        Registration::recordAttempt();

        $name = mb_substr(Http::post('name'), 0, 190);
        $email = mb_strtolower(Http::post('email'));
        $password = (string) ($_POST['password'] ?? '');

        // Botar får samma svar som alla andra, men inget konto skapas.
        if (Registration::isBot()) {
            self::done($email);
        }

        $errors = [];
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Ange namn och en giltig e-postadress.';
        }
        if (mb_strlen($password) < Registration::MIN_PASSWORD) {
            $errors[] = 'Lösenordet måste vara minst ' . Registration::MIN_PASSWORD . ' tecken.';
        } elseif ($password !== (string) ($_POST['password_confirm'] ?? '')) {
            $errors[] = 'Lösenorden matchar inte.';
        }
        if (Http::post('accept') !== '1') {
            $errors[] = 'Du måste godkänna användarvillkoren och integritetspolicyn.';
        }
        if ($errors) {
            View::render('register', ['title' => 'Skapa konto', 'errors' => $errors, 'old' => compact('name', 'email')]);
            return;
        }

        $created = Registration::register($name, $email, $password);
        if ($created === null) {
            // Avslöjar inte att adressen redan finns: användaren får ett mejl i stället.
            $existing = Db::one('SELECT * FROM users WHERE email = ?', [$email]);
            if ($existing !== null) {
                Mailer::send($email, $existing['name'], 'Du har redan ett konto i Signera', 'already_registered', [
                    'user' => $existing,
                    'link' => App::url('login'),
                    'reset' => App::url('password/forgot'),
                ]);
            }
        } else {
            self::sendVerification($created['user'], $created['token']);
        }
        self::done($email);
    }

    public static function verifyEmail(array $p): void
    {
        $user = Registration::verify($p['token']);
        if ($user === null) {
            Session::flash('error', 'Verifieringslänken är ogiltig eller har gått ut. Logga in och be om en ny.');
            Http::redirect(Auth::user() ? '/' : '/login');
        }
        Session::flash('success', 'Din e-postadress är verifierad.');
        Http::redirect(Auth::user() ? '/' : '/login');
    }

    public static function resendVerification(): void
    {
        $user = Auth::require();
        if (empty($user['email_verified_at'])) {
            $token = Registration::issueVerificationToken((int) $user['id']);
            self::sendVerification($user, $token);
            Session::flash('success', 'Ett nytt verifieringsmejl är skickat till ' . $user['email'] . '.');
        }
        Http::redirect('/');
    }

    public static function terms(): void
    {
        View::render('legal', ['title' => 'Användarvillkor', 'kind' => 'terms', 'version' => Registration::termsVersion()]);
    }

    public static function privacy(): void
    {
        View::render('legal', ['title' => 'Integritetspolicy', 'kind' => 'privacy', 'version' => Registration::privacyVersion()]);
    }

    private static function sendVerification(array $user, string $token): void
    {
        Mailer::send($user['email'], $user['name'], 'Verifiera din e-postadress', 'verify_email', [
            'user' => $user,
            'link' => App::url('verify-email/' . $token),
        ]);
    }

    private static function done(string $email): never
    {
        Session::flash('success', 'Tack! Om adressen kan användas har vi skickat ett mejl till ' . $email . ' med en länk för att verifiera den. Därefter kan du logga in.');
        Http::redirect('/login');
    }

    private static function requireEnabled(): void
    {
        if (!Registration::enabled()) {
            throw new HttpError(404);
        }
    }
}
