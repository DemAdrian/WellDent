<?php

function config(string $key, $default = null)
{
    $value = $GLOBALS['config'];
    foreach (explode('.', $key) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return $default;
        }
        $value = $value[$part];
    }
    return $value;
}

function e($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function money($amount): string
{
    return '₱' . number_format(abs((float) $amount), ((float) $amount == floor((float) $amount)) ? 0 : 2);
}

/**
 * Address of a page or asset, given its path inside the app folder: url('patients/view.php').
 * Works from any folder depth and wherever the app is installed (e.g. /GitHub/WellDent/).
 */
function url(string $path = ''): string
{
    static $base = null;
    if ($base === null) {
        // The running script's path inside the app (/patients/view.php) is the tail of its URL.
        $root = str_replace('\\', '/', (string) realpath(APP_ROOT));
        $script = str_replace('\\', '/', (string) realpath($_SERVER['SCRIPT_FILENAME'] ?? ''));
        $name = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
        $inApp = $root !== '' && stripos($script, $root . '/') === 0;
        $tail = $inApp ? substr($script, strlen($root)) : '';
        $base = $inApp && strcasecmp(substr($name, -strlen($tail)), $tail) === 0 ? substr($name, 0, -strlen($tail)) : '';
    }
    return $base . '/' . ltrim($path, '/');
}

function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

/**
 * Queues a message for the next page. With $key, a later message with the same key replaces
 * the earlier one instead of stacking; the same message twice is only shown once.
 */
function flash(string $type, string $message, ?string $key = null): void
{
    $key ??= $type . '|' . $message;
    $_SESSION['flash'][$key] = ['type' => $type, 'message' => $message];
}

function take_flashes(): array
{
    $messages = array_values($_SESSION['flash'] ?? []);
    unset($_SESSION['flash'], $_SESSION['reminder_run']);
    return $messages;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
}

/**
 * The Host this page was opened with ("192.168.1.20" or "localhost:8080"), but only when it is
 * this computer's own name or IP, or the host of config('app_url'). Null otherwise, so a forged
 * Host header can't make us send people to another site.
 */
function trusted_request_host(): ?string
{
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if (!preg_match('/^(\[[0-9a-f:.]+\]|[a-z0-9.-]+)(:\d{1,5})?$/D', $host, $m)) {
        return null;
    }
    $self = strtolower((string) gethostname());
    $trusted = array_merge(['localhost', '127.0.0.1', '[::1]', $self], gethostbynamel($self) ?: []);
    $configured = strtolower((string) parse_url((string) config('app_url', ''), PHP_URL_HOST));
    if ($configured !== '') {
        $trusted[] = $configured;
    }
    return in_array($m[1], $trusted, true) ? $host : null;
}

/**
 * Sends the page to the browser now and closes the connection, so slow work after it (sending
 * an email) doesn't keep the browser waiting, and can't be timed by whoever made the request.
 * Call after the page's output; only works if that output is still buffered (ob_start()).
 */
function finish_response(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close(); // don't hold up this browser's next page while we work
    }
    ignore_user_abort(true);
    set_time_limit(120);
    if (function_exists('fastcgi_finish_request')) {
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        fastcgi_finish_request();
        return;
    }
    // Apache with mod_php (XAMPP): announce the exact length and close, then flush.
    $body = '';
    while (ob_get_level() > 0) {
        $body = ob_get_clean() . $body;
    }
    if (!headers_sent()) {
        if (function_exists('apache_setenv')) {
            @apache_setenv('no-gzip', '1'); // compressing would change the length we announce
        }
        header('Connection: close');
        if (!ini_get('zlib.output_compression')) {
            header('Content-Length: ' . strlen($body));
        }
    }
    echo $body;
    flush();
}

/** Call at the top of every POST handler. */
function verify_csrf(): void
{
    if (!hash_equals($_SESSION['csrf'] ?? '', (string) ($_POST['_csrf'] ?? ''))) {
        http_response_code(419);
        exit('Your session expired. Go back, refresh the page and try again.');
    }
}

function input(string $key, $default = ''): string
{
    $value = $_POST[$key] ?? $_GET[$key] ?? $default;
    return is_string($value) ? trim($value) : (string) $default;
}

/**
 * "%term%" for a LIKE search that matches the text literally, so % and _ typed in a search box
 * aren't wildcards. Use with ESCAPE '!': WHERE name LIKE ? ESCAPE '!'.
 */
function like_contains(string $term): string
{
    return '%' . strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
}

function nullable(string $value): ?string
{
    return $value === '' ? null : $value;
}

function valid_date(string $value): bool
{
    $d = DateTime::createFromFormat('!Y-m-d', $value);
    return $d !== false && $d->format('Y-m-d') === $value;
}

/** Largest amount a DECIMAL(10,2) column holds. */
const MAX_AMOUNT = 99999999.99;

/** Largest stock count we accept in one entry. */
const MAX_QUANTITY = 1000000;

/** True for a number from 0 (or above 0 when $allowZero is false) up to MAX_AMOUNT, with at most 2 decimals. */
function valid_amount(string $value, bool $allowZero = false): bool
{
    if (!preg_match('/^\d+(\.\d{1,2})?$/', $value)) {
        return false;
    }
    $n = (float) $value;
    return ($allowZero ? $n >= 0 : $n > 0) && $n <= MAX_AMOUNT;
}

/**
 * Errors for values longer than their database column allows.
 * $limits: field => [label, max characters]
 */
function length_errors(array $values, array $limits): array
{
    $errors = [];
    foreach ($limits as $field => [$label, $max]) {
        if (mb_strlen((string) ($values[$field] ?? '')) > $max) {
            $errors[] = "$label must be at most $max characters.";
        }
    }
    return $errors;
}

/**
 * Normalizes a Philippine phone number, or returns null when it isn't one.
 *   Mobile:   0917 123 4567, +63 917 123 4567, 639171234567 → 09171234567 (11 digits)
 *   Landline: (02) 8123 4567, (032) 123 4567, +63 2 8123 4567 → 0281234567 (10 digits)
 */
function normalize_ph_phone(string $value): ?string
{
    $digits = preg_replace('/[\s().-]+/', '', $value);
    if (!preg_match('/^(?:\+?63|0)(\d{9,10})$/', $digits, $m)) {
        return null;
    }
    $national = $m[1];
    if (strlen($national) === 10 && $national[0] === '9') {
        return '0' . $national; // mobile
    }
    if (strlen($national) === 9 && $national[0] !== '9') {
        return '0' . $national; // landline: area code + local number
    }
    return null;
}

function fmt_date(?string $value, string $format = 'M j, Y'): string
{
    return $value ? date($format, strtotime($value)) : '—';
}

function fmt_time(?string $value): string
{
    return $value ? date('g:i A', strtotime($value)) : '';
}

function age(?string $birthDate): ?int
{
    return $birthDate ? (new DateTime($birthDate))->diff(new DateTime('today'))->y : null;
}

function initials(string $name): string
{
    $parts = preg_split('/\s+/', trim($name));
    $first = mb_substr($parts[0] ?? '', 0, 1);
    $last = count($parts) > 1 ? mb_substr(end($parts), 0, 1) : '';
    return mb_strtoupper($first . $last);
}

function first_name(string $name): string
{
    return explode(' ', trim($name))[0];
}

const APPOINTMENT_STATUSES = [
    'pending'      => 'Pending',
    'confirmed'    => 'Confirmed',
    'arrived'      => 'Arrived',
    'in_treatment' => 'In treatment',
    'completed'    => 'Completed',
    'cancelled'    => 'Cancelled',
    'no_show'      => 'No-show',
];

const PATIENT_STATUSES = [
    'active'     => 'Active',
    'incomplete' => 'Incomplete',
    'draft'      => 'Draft',
    'archived'   => 'Archived',
];

const CARE_TYPES = ['New patient', 'Preventive', 'Orthodontic', 'Restorative', 'Recall'];

/** The payment methods offered when recording a payment, in order. */
const PAYMENT_METHODS = ['metrobank' => 'Metrobank', 'bpi' => 'BPI', 'cash' => 'Cash', 'gcash' => 'GCash', 'other' => 'Other'];
/** Methods no longer offered, still shown on payments recorded with them. */
const OLD_PAYMENT_METHODS = ['maya' => 'Maya', 'card' => 'Card', 'bank' => 'Bank transfer'];

function payment_method_label(?string $method): string
{
    return PAYMENT_METHODS[$method] ?? OLD_PAYMENT_METHODS[$method] ?? ucfirst((string) $method);
}

function pill(string $status, ?string $label = null): string
{
    $label ??= APPOINTMENT_STATUSES[$status] ?? PATIENT_STATUSES[$status] ?? ucfirst(str_replace('_', ' ', $status));
    return '<span class="pill pill-' . e($status) . '">' . e($label) . '</span>';
}

function selected($a, $b): string
{
    return (string) $a === (string) $b ? ' selected' : '';
}

function avatar(string $name, int $seed = 0): string
{
    return '<span class="avatar avatar-' . ($seed % 3) . '">' . e(initials($name)) . '</span>';
}

/** Patients for <select> pickers. */
function patient_options(): array
{
    return q_all("SELECT id, full_name, phone, record_no FROM patients WHERE status <> 'archived' ORDER BY full_name");
}

function dentist_options(): array
{
    return q_all("SELECT id, name FROM users WHERE is_active = 1 AND role IN ('dentist','admin') ORDER BY name");
}

/** Same as the table in database/schema.sql; databases set up before the price list existed get it on first use. */
const PROCEDURES_TABLE = 'CREATE TABLE IF NOT EXISTS procedures (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name       VARCHAR(120) NOT NULL UNIQUE,
    fee        DECIMAL(10,2) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB';

/** Suggestions offered while the price list is still empty. */
const DEFAULT_PROCEDURES = ['Consultation', 'Cleaning', 'Adjustment', 'Filling', 'Extraction', 'Root canal', 'Crown fitting', 'Retainer fitting', 'Bracket repair', 'Whitening', 'X-ray'];

/** The clinic's price list (Settings → Procedures & fees), sorted by name. */
function procedure_list(): array
{
    static $ready = false;
    if (!$ready) {
        db()->exec(PROCEDURES_TABLE);
        $ready = true;
    }
    return q_all('SELECT id, name, fee FROM procedures ORDER BY name');
}

/**
 * <datalist> of procedures for a text input (list="$id"). Each option carries its standard fee, which
 * app.js copies into the amount field named by the input's data-fee-field.
 */
function procedure_datalist(string $id = 'procedure-list'): string
{
    $procedures = procedure_list();
    $html = '<datalist id="' . e($id) . '">';
    foreach ($procedures as $p) {
        $html .= '<option value="' . e($p['name']) . '" label="' . e(money($p['fee'])) . '" data-fee="' . e($p['fee']) . '">';
    }
    if (!$procedures) {
        foreach (DEFAULT_PROCEDURES as $name) {
            $html .= '<option value="' . e($name) . '">';
        }
    }
    return $html . '</datalist>';
}

/**
 * Numbered page links: « ‹ 1 … 4 5 6 7 8 9 … 120 › »
 * $link(int $page) returns the URL for a page. Shows nothing when there is only one page.
 */
function pager(int $page, int $pages, callable $link, string $label = 'Pages'): string
{
    if ($pages <= 1) return '';
    $page = max(1, min($page, $pages));
    $span = 6; // page numbers shown around the current one
    $first = max(1, min($page - 2, $pages - $span + 1));
    $last = min($pages, $first + $span - 1);
    $a = function (int $p, string $text, string $title, string $class = '') use ($link, $page) {
        if ($p === $page && $class === '') return '<span class="pager-num is-current" aria-current="page">' . $text . '</span>';
        return '<a class="pager-' . ($class ?: 'num') . '" href="' . e($link($p)) . '" title="' . e($title) . '" aria-label="' . e($title) . '">' . $text . '</a>';
    };
    $gap = '<span class="pager-gap" aria-hidden="true">…</span>';
    $html = '<nav class="pager" aria-label="' . e($label) . '">';
    $html .= $page > 1 ? $a(1, '«', 'First page', 'arrow') . $a($page - 1, '‹', 'Previous page', 'arrow') : '';
    if ($first > 1) $html .= $a(1, '1', 'Page 1') . ($first > 2 ? $gap : '');
    for ($p = $first; $p <= $last; $p++) $html .= $a($p, (string) $p, "Page $p");
    if ($last < $pages) $html .= ($last < $pages - 1 ? $gap : '') . $a($pages, (string) $pages, "Page $pages");
    $html .= $page < $pages ? $a($page + 1, '›', 'Next page', 'arrow') . $a($pages, '»', 'Last page', 'arrow') : '';
    return $html . '</nav>';
}
