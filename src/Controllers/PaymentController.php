<?php
declare(strict_types=1);

namespace Signera\Controllers;

use Signera\Auth;
use Signera\Db;
use Signera\Documents;
use Signera\Http;
use Signera\HttpError;
use Signera\Payments\PaymentException;
use Signera\Payments\PaymentService;
use Signera\Session;
use Signera\View;

final class PaymentController
{
    /** Betala ett utkast. Priset, statusen och behörigheten avgörs här på servern, aldrig av formuläret. */
    public static function start(array $p): void
    {
        $user = Auth::require();
        $document = Documents::find((int) $p['id']) ?? throw new HttpError(404);
        if ((int) $document['created_by'] !== (int) $user['id']) {
            throw new HttpError(403);
        }

        try {
            $outcome = PaymentService::startCheckout($user, $document);
        } catch (PaymentException $e) {
            Session::flash('error', $e->getMessage());
            Http::redirect('/documents/' . $document['id']);
        }

        if ($outcome['result'] === 'redirect' && PaymentService::isPayPalUrl($outcome['url'])) {
            // Mellansida i stället för direkt 303: CSP form-action 'self' hindrar vissa webbläsare från att följa en
            // omdirigering från ett formulär till en annan domän.
            View::render('payment_redirect', [
                'title' => 'Skickar dig till PayPal',
                'url' => $outcome['url'],
                'headExtra' => '<meta http-equiv="refresh" content="1;url=' . e($outcome['url']) . '">',
            ]);
            return;
        }
        self::flashOutcome($outcome);
        Http::redirect('/documents/' . $document['id']);
    }

    /** PayPal skickar tillbaka köparen hit. Själva omdirigeringen är inget betalningsbevis: PayPal tillfrågas. */
    public static function returnFromPayPal(): void
    {
        $user = Auth::require();
        $outcome = PaymentService::handleReturn($user, (string) ($_GET['token'] ?? ''));
        self::flashOutcome($outcome);
        Http::redirect('/documents/' . $outcome['payment']['document_id']);
    }

    public static function cancel(): void
    {
        $user = Auth::require();
        $payment = PaymentService::handleCancel($user, (string) ($_GET['ref'] ?? ''));
        Session::flash('error', 'Betalningen avbröts. Ingenting har dragits. Ditt utkast finns kvar och du kan betala när du vill.');
        Http::redirect('/documents/' . $payment['document_id']);
    }

    public static function history(): void
    {
        $user = Auth::require();
        View::render('payments_history', [
            'title' => 'Betalningar',
            'payments' => self::paymentsFor((int) $user['id']),
            'owner' => $user,
        ]);
    }

    /** @return list<array> */
    public static function paymentsFor(int $userId): array
    {
        return Db::all(
            'SELECT p.*, d.public_id AS document_public_id, d.title AS document_title
             FROM payments p JOIN documents d ON d.id = p.document_id
             WHERE p.user_id = ? ORDER BY p.created_at DESC',
            [$userId]
        );
    }

    /** Tar emot PayPal-webhooks. Allt som inte har en giltig PayPal-signatur avvisas innan det behandlas. */
    public static function webhook(): void
    {
        $raw = (string) file_get_contents('php://input', false, null, 0, 262144);
        $headers = [];
        foreach (['auth-algo', 'cert-url', 'transmission-id', 'transmission-sig', 'transmission-time'] as $name) {
            $headers['paypal-' . $name] = (string) ($_SERVER['HTTP_PAYPAL_' . strtoupper(str_replace('-', '_', $name))] ?? '');
        }

        [$status, $message] = PaymentService::receiveWebhook($headers, $raw);
        self::respond($status, $message);
    }

    private static function respond(int $status, string $message): never
    {
        http_response_code($status);
        header('Content-Type: application/json');
        echo json_encode(['status' => $message]);
        exit;
    }

    /** @param array{result: string, message?: string} $outcome */
    private static function flashOutcome(array $outcome): void
    {
        switch ($outcome['result']) {
            case 'paid':
                Session::flash('success', 'Betalningen är genomförd. Signeringsförfrågningarna har skickats.');
                break;
            case 'processing':
                Session::flash('info', ($outcome['message'] ?? 'Betalningen behandlas.') . ' Ärendet skickas automatiskt så snart betalningen är bekräftad.');
                break;
            default:
                Session::flash('error', $outcome['message'] ?? 'Betalningen genomfördes inte.');
        }
    }
}
