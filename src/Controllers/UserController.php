<?php
declare(strict_types=1);

namespace Signera\Controllers;

use Signera\Auth;
use Signera\Db;
use Signera\HttpError;
use Signera\Http;
use Signera\Mailer;
use Signera\Session;
use Signera\Tiers;
use Signera\View;

final class UserController
{
    public static function index(): void
    {
        Auth::requireAdmin();
        View::render('users', self::listData(['name' => '', 'email' => '', 'role' => 'uploader', 'tier' => 'free']));
    }

    /** Användarlista med kategori, filter (?tier=free|paid) och vem som senast ändrade kategorin. */
    private static function listData(array $old): array
    {
        $filter = in_array($_GET['tier'] ?? '', Tiers::ALL, true) ? (string) $_GET['tier'] : '';
        $users = Db::all(
            'SELECT u.*, c.name AS tier_changed_by_name,
                    (SELECT COUNT(*) FROM payments p WHERE p.user_id = u.id) AS payment_count
             FROM users u LEFT JOIN users c ON c.id = u.tier_changed_by'
            . ($filter !== '' ? ' WHERE u.tier = ?' : '') . ' ORDER BY u.active DESC, u.name',
            $filter !== '' ? [$filter] : []
        );
        return ['title' => 'Användare', 'users' => $users, 'old' => $old, 'tierFilter' => $filter];
    }

    public static function invite(): void
    {
        $admin = Auth::requireAdmin();
        $name = Http::post('name');
        $email = mb_strtolower(Http::post('email'));
        $role = Http::post('role') === 'admin' ? 'admin' : 'uploader';
        $tier = Http::post('tier') === 'paid' ? 'paid' : 'free';

        $error = null;
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Ange namn och en giltig e-postadress.';
        } elseif (Db::one('SELECT id FROM users WHERE email = ?', [$email])) {
            $error = 'Det finns redan en användare med den e-postadressen.';
        }
        if ($error !== null) {
            Session::flash('error', $error);
            View::render('users', self::listData(compact('name', 'email', 'role', 'tier')));
            return;
        }

        // Inbjudna användare får den kategori administratören väljer (gratis som förval).
        $id = Db::insert('users', ['name' => $name, 'email' => $email, 'role' => $role, 'tier' => $tier, 'created_at' => Db::now()]);
        self::sendInvite(Db::one('SELECT * FROM users WHERE id = ?', [$id]), $admin);
        Http::redirect('/users');
    }

    public static function reinvite(array $p): void
    {
        $admin = Auth::requireAdmin();
        $user = Db::one('SELECT * FROM users WHERE id = ? AND active = 1', [(int) $p['id']]) ?? throw new HttpError(404);
        self::sendInvite($user, $admin);
        Http::redirect('/users');
    }

    public static function toggle(array $p): void
    {
        $admin = Auth::requireAdmin();
        if ((int) $p['id'] === (int) $admin['id']) {
            Session::flash('error', 'Du kan inte inaktivera dig själv.');
            Http::redirect('/users');
        }
        Db::run('UPDATE users SET active = 1 - active WHERE id = ?', [(int) $p['id']]);
        Http::redirect('/users');
    }

    /** Ändrar kategori. Endast administratörer: kontrolleras både här och i Tiers::change(). */
    public static function setTier(array $p): void
    {
        $admin = Auth::requireAdmin();
        $changed = Tiers::change($admin, (int) $p['id'], Http::post('tier'));
        Session::flash('success', $changed ? 'Kategorin är ändrad. Befintliga ärenden påverkas inte.' : 'Ingen ändring: användaren hade redan den kategorin.');
        Http::redirect('/users');
    }

    public static function payments(array $p): void
    {
        Auth::requireAdmin();
        $subject = Db::one('SELECT * FROM users WHERE id = ?', [(int) $p['id']]) ?? throw new HttpError(404);
        View::render('payments_history', [
            'title' => 'Betalningar',
            'payments' => PaymentController::paymentsFor((int) $subject['id']),
            'subject' => $subject,
        ]);
    }

    private static function sendInvite(array $user, array $admin): void
    {
        $link = AuthController::issuePasswordToken($user);
        $ok = Mailer::send($user['email'], $user['name'], 'Du är inbjuden till Signera', 'invite', [
            'user' => $user,
            'admin' => $admin,
            'link' => $link,
        ]);
        $ok
            ? Session::flash('success', 'Inbjudan skickad till ' . $user['email'] . '.')
            : Session::flash('error', 'Mejlet kunde inte skickas: ' . Mailer::$lastError . ' Kontrollera mail-inställningarna i config/config.php.');
    }
}
