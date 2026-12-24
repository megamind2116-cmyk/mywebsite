<?php

declare(strict_types=1);

function json_response(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!function_exists('read_json_body')) {
    function read_json_body(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || $raw === '') {
            return [];
        }

        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }
}

function str_val(array $data, string $key, int $maxLen = 500): string
{
    if (!isset($data[$key])) {
        return '';
    }

    $value = trim((string) $data[$key]);
    if ($value === '') {
        return '';
    }

    if (function_exists('mb_substr')) {
        return mb_substr($value, 0, $maxLen);
    }

    return substr($value, 0, $maxLen);
}

function mask_card_number(string $number): string
{
    $digits = preg_replace('/\D/', '', $number) ?? '';
    if (strlen($digits) < 4) {
        return '';
    }

    return '**** **** **** ' . substr($digits, -4);
}

/**
 * Remove full card numbers / CVV before anything is written to MySQL.
 *
 * @param array<string, mixed> $data
 * @return array<string, mixed>
 */
function strip_sensitive_payment_fields(array $data): array
{
    $blocked = ['card_number', 'cvv', 'cvc', 'security_code', 'card_cvv', 'card_cvc'];
    foreach ($blocked as $key) {
        unset($data[$key]);
    }

    foreach ($data as $key => $value) {
        if (is_array($value)) {
            $data[$key] = strip_sensitive_payment_fields($value);
        }
    }

    return $data;
}

function card_last_four(string $number): string
{
    $digits = preg_replace('/\D/', '', $number) ?? '';
    return strlen($digits) >= 4 ? substr($digits, -4) : '';
}

function plan_label(string $planType): string
{
    $labels = [
        'phone-sim'   => 'Phone & SIM Contract',
        'sim-current' => 'Only SIM Current Contract',
        'payg'        => 'Pay As You Go to Contract',
        'new-sim'     => 'New SIM Contract',
    ];

    return $labels[$planType] ?? $planType;
}

function status_badge_class(string $status): string
{
    return match ($status) {
        'completed'  => 'badge--green',
        'processing' => 'badge--blue',
        'paid'       => 'badge--blue',
        'cancelled'  => 'badge--red',
        default      => 'badge--amber',
    };
}

function h(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function format_uk_datetime(?string $datetime): string
{
    if ($datetime === null || $datetime === '') {
        return '—';
    }

    $ts = strtotime($datetime);
    if ($ts === false) {
        return h($datetime);
    }

    return date('d M Y, H:i', $ts);
}
