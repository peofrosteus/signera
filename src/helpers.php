<?php
declare(strict_types=1);

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function format_dt(?string $datetime): string
{
    return $datetime ? date('Y-m-d H:i', strtotime($datetime)) : '–';
}

function status_label(string $status): string
{
    return [
        'pending' => 'Väntar',
        'signed' => 'Signerat',
        'completed' => 'Klart',
        'declined' => 'Avböjt',
        'cancelled' => 'Avbrutet',
        'draft' => 'Utkast',
    ][$status] ?? $status;
}

function status_badge(string $status): string
{
    return '<span class="badge badge-' . e($status) . '">' . e(status_label($status)) . '</span>';
}

function money(int $ore, string $currency = 'SEK'): string
{
    return \Signera\Payments\Money::format($ore, $currency);
}

function payment_status_label(string $status): string
{
    return [
        'pending' => 'Väntar på betalning',
        'approved' => 'Bekräftas',
        'completed' => 'Genomförd',
        'failed' => 'Misslyckad',
        'cancelled' => 'Avbruten',
        'refunded' => 'Återbetald',
        'reversed' => 'Återkallad',
    ][$status] ?? $status;
}

function payment_status_badge(string $status): string
{
    $class = ['completed' => 'completed', 'failed' => 'declined', 'reversed' => 'declined', 'pending' => 'pending', 'approved' => 'pending'][$status] ?? 'cancelled';
    return '<span class="badge badge-' . e($class) . '">' . e(payment_status_label($status)) . '</span>';
}
