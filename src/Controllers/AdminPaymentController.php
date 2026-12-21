<?php
declare(strict_types=1);

namespace Signera\Controllers;

use Signera\Auth;
use Signera\Db;
use Signera\View;

/** Administrativ betalningsöversikt och CSV-export. Ingen bokföring: bara underlag för avstämning mot PayPal. */
final class AdminPaymentController
{
    private const PAGE_SIZE = 50;
    private const STATUSES = ['pending', 'approved', 'completed', 'failed', 'cancelled', 'refunded', 'reversed'];

    public static function index(): void
    {
        Auth::requireAdmin();
        [$where, $params, $filters] = self::filters();
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $total = (int) Db::one('SELECT COUNT(*) AS n ' . self::FROM . $where, $params)['n'];

        $rows = Db::all(
            self::SELECT . self::FROM . $where . ' ORDER BY p.created_at DESC, p.id DESC LIMIT ' . self::PAGE_SIZE . ' OFFSET ' . (($page - 1) * self::PAGE_SIZE),
            $params
        );
        View::render('admin_payments', [
            'title' => 'Betalningsöversikt',
            'stats' => self::stats(),
            'payments' => $rows,
            'filters' => $filters,
            'statuses' => self::STATUSES,
            'page' => $page,
            'pages' => max(1, (int) ceil($total / self::PAGE_SIZE)),
            'total' => $total,
            'query' => http_build_query(array_filter($filters, fn ($v) => $v !== '')),
        ]);
    }

    public static function csv(): void
    {
        Auth::requireAdmin();
        [$where, $params] = self::filters();
        $rows = Db::all(self::SELECT . self::FROM . $where . ' ORDER BY p.created_at, p.id', $params);

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="betalningar-' . date('Ymd') . '.csv"');
        header('Cache-Control: private, no-store');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF"); // BOM så att Excel läser UTF-8
        fputcsv($out, [
            'Ordernummer', 'Skapad', 'Betald', 'Användare', 'E-post', 'Ärende', 'Status', 'Valuta',
            'Brutto', 'Återbetalt', 'PayPal-avgift (verifierad)', 'PayPal order-ID', 'PayPal capture-ID',
        ], ';');
        foreach ($rows as $r) {
            fputcsv($out, array_map([self::class, 'safeCell'], [
                $r['reference'], $r['created_at'], $r['paid_at'] ?? '', $r['user_name'], $r['user_email'], $r['document_public_id'],
                $r['status'], $r['currency'],
                self::decimal((int) $r['amount_ore']), self::decimal((int) $r['refunded_ore']),
                $r['fee_ore'] === null ? '' : self::decimal((int) $r['fee_ore']),
                $r['provider_order_id'] ?? '', $r['provider_capture_id'] ?? '',
            ]), ';');
        }
        fclose($out);
        exit;
    }

    private const SELECT = 'SELECT p.*, u.name AS user_name, u.email AS user_email, d.public_id AS document_public_id ';
    private const FROM = 'FROM payments p JOIN users u ON u.id = p.user_id JOIN documents d ON d.id = p.document_id';

    /** @return array{0: string, 1: list<string>, 2: array<string, string>} */
    private static function filters(): array
    {
        $status = in_array($_GET['status'] ?? '', self::STATUSES, true) ? (string) $_GET['status'] : '';
        $q = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['from'] ?? '')) ? (string) $_GET['from'] : '';
        $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['to'] ?? '')) ? (string) $_GET['to'] : '';

        $clauses = [];
        $params = [];
        if ($status !== '') {
            $clauses[] = 'p.status = ?';
            $params[] = $status;
        }
        if ($q !== '') {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $clauses[] = '(p.reference LIKE ? OR p.provider_order_id LIKE ? OR p.provider_capture_id LIKE ? OR u.email LIKE ? OR u.name LIKE ? OR d.public_id LIKE ?)';
            array_push($params, $like, $like, $like, $like, $like, $like);
        }
        if ($from !== '') {
            $clauses[] = 'p.created_at >= ?';
            $params[] = $from . ' 00:00:00';
        }
        if ($to !== '') {
            $clauses[] = 'p.created_at <= ?';
            $params[] = $to . ' 23:59:59';
        }
        return [$clauses ? ' WHERE ' . implode(' AND ', $clauses) : '', $params, compact('status', 'q', 'from', 'to')];
    }

    /** @return array<string, mixed> */
    private static function stats(): array
    {
        $users = Db::all('SELECT tier, COUNT(*) AS n FROM users GROUP BY tier');
        $tiers = array_column($users, 'n', 'tier');
        $counts = array_column(Db::all('SELECT status, COUNT(*) AS n FROM payments GROUP BY status'), 'n', 'status');
        $captured = (int) Db::one('SELECT COUNT(*) AS n FROM payments WHERE paid_at IS NOT NULL')['n'];
        $money = Db::all(
            'SELECT currency,
                    COALESCE(SUM(CASE WHEN paid_at IS NOT NULL THEN amount_ore END), 0) AS gross,
                    COALESCE(SUM(refunded_ore), 0) AS refunded,
                    COALESCE(SUM(fee_ore), 0) AS fees
             FROM payments GROUP BY currency ORDER BY currency'
        );
        return [
            'free_users' => (int) ($tiers['free'] ?? 0),
            'paid_users' => (int) ($tiers['paid'] ?? 0),
            'captured' => $captured,
            'pending' => (int) ($counts['pending'] ?? 0) + (int) ($counts['approved'] ?? 0),
            'failed' => (int) ($counts['failed'] ?? 0),
            'cancelled' => (int) ($counts['cancelled'] ?? 0),
            'refunded' => (int) ($counts['refunded'] ?? 0),
            'reversed' => (int) ($counts['reversed'] ?? 0),
            'money' => $money,
        ];
    }

    private static function decimal(int $ore): string
    {
        return intdiv($ore, 100) . ',' . str_pad((string) ($ore % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Skyddar mot formelinjektion när CSV:n öppnas i ett kalkylprogram. */
    public static function safeCell(mixed $value): string
    {
        $value = (string) $value;
        return $value !== '' && strpbrk($value[0], "=+-@\t\r") !== false ? "'" . $value : $value;
    }
}
