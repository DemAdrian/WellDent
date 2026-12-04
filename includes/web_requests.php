<?php
// Appointment requests sent from the clinic website (welldent-web on Netlify).
// The website saves them in Supabase; this copies them into the local
// web_requests table so staff can review and approve them from the dashboard.

const WEB_REQUEST_DURATION = 60; // minutes booked when a request is approved

function ensure_web_requests_table(): void
{
    static $done = false;
    if ($done) return;
    db()->exec("CREATE TABLE IF NOT EXISTS web_requests (
        id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        remote_id      VARCHAR(64)  NOT NULL,
        full_name      VARCHAR(150) NOT NULL,
        phone          VARCHAR(30)  NULL,
        email          VARCHAR(150) NULL,
        service        VARCHAR(120) NULL,
        notes          TEXT         NULL,
        preferred_start DATETIME    NULL,
        submitted_at   DATETIME     NULL,
        received_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        opened_at      DATETIME     NULL,
        status         ENUM('new','approved','dismissed') NOT NULL DEFAULT 'new',
        appointment_id INT UNSIGNED NULL,
        handled_by     INT UNSIGNED NULL,
        handled_at     DATETIME     NULL,
        UNIQUE KEY uq_web_requests_remote (remote_id),
        KEY idx_web_requests_status (status, received_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Columns added later: automatic booking and the patient-information import.
    $have = array_map('strtolower', array_column(q_all('SHOW COLUMNS FROM web_requests'), 'Field'));
    $add = array_diff_key([
        'auto_approved'    => 'TINYINT(1) NOT NULL DEFAULT 0',
        'auto_note'        => 'VARCHAR(255) NULL',
        'patient_created'  => 'TINYINT(1) NOT NULL DEFAULT 0',
        'info_imported_at' => 'DATETIME NULL',
    ], array_flip($have));
    if ($add) {
        db()->exec('ALTER TABLE web_requests ' . implode(', ', array_map(fn($c, $d) => "ADD $c $d", array_keys($add), $add)));
    }
    $done = true;
}

/** True once the Supabase secret key is set in config.local.php. */
function web_requests_connected(): bool
{
    return config('web_requests.supabase_url', '') !== '' && config('web_requests.secret_key', '') !== '';
}

/** The short reference the website shows the patient: first 8 characters of the request id. */
function web_request_ref(array $r): string
{
    return strtoupper(substr(str_replace('-', '', $r['remote_id']), 0, 8));
}

/**
 * One call to the website's Supabase REST API with the secret key.
 * $path is after /rest/v1/, e.g. 'rpc/issue_intake_link'. Returns [HTTP status (0 = unreachable), decoded body].
 */
function supabase_request(string $method, string $path, ?array $body = null, string $prefer = 'return=minimal', int $timeout = 8): array
{
    $key = (string) config('web_requests.secret_key');
    $headers = ['apikey: ' . $key, 'Accept: application/json', 'Content-Type: application/json', 'Prefer: ' . $prefer];
    if (str_starts_with($key, 'eyJ')) { // older JWT-style service_role key
        $headers[] = 'Authorization: Bearer ' . $key;
    }
    $http = ['method' => $method, 'header' => implode("\r\n", $headers), 'timeout' => $timeout, 'ignore_errors' => true];
    if ($body !== null) {
        $http['content'] = json_encode($body, JSON_UNESCAPED_SLASHES);
    }
    $url = rtrim((string) config('web_requests.supabase_url'), '/') . '/rest/v1/' . $path;
    $raw = @file_get_contents($url, false, stream_context_create(['http' => $http]));
    $status = isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m) ? (int) $m[1] : 0;
    return [$raw === false ? 0 : $status, $raw ? json_decode($raw, true) : null];
}

/**
 * Tells the website what the clinic decided, so the patient's status page shows it:
 * approved -> confirmed (with the booked time), dismissed -> rejected.
 * $w is a web_requests row joined with the appointment's starts_at. Returns an error message or null.
 */
function push_web_request_status(array $w): ?string
{
    if ($w['status'] === 'approved') {
        // Approved requests are booked once the patient sends their information; until then the
        // confirmed time is the one they asked for.
        $when = $w['starts_at'] ?? null ?: ($w['preferred_start'] ?? null);
        if (!$when) return 'The request has no time.';
        $start = new DateTimeImmutable($when, new DateTimeZone(config('timezone', 'Asia/Manila')));
        $data = ['status' => 'confirmed', 'confirmed_start' => $start->format(DATE_ATOM)];
        if (!empty($w['appointment_id'])) $data['local_appointment_id'] = (int) $w['appointment_id'];
    } elseif ($w['status'] === 'dismissed') {
        $data = ['status' => 'rejected'];
    } else {
        return null;
    }
    [$status, $body] = supabase_request('PATCH', 'online_appointments?id=eq.' . rawurlencode($w['remote_id']), $data);
    if ($status >= 200 && $status < 300) return null;
    return $status === 0 ? 'Could not reach the website.' : 'The website answered with an error (' . $status . ')'
        . (is_array($body) && !empty($body['message']) ? ': ' . mb_substr((string) $body['message'], 0, 200) : '.');
}

/** A link to the patient-information form for a confirmed request, or null if it could not be made. */
function web_request_intake_link(string $remoteId): ?string
{
    [$status, $token] = supabase_request('POST', 'rpc/issue_intake_link', ['p_request_id' => $remoteId]);
    if ($status !== 200 || !is_string($token) || !preg_match('/^[0-9a-f]{64}$/', $token)) return null;
    return web_site_url() . '/welcome.html#t=' . $token;
}

function web_site_url(): string
{
    return rtrim((string) config('web_requests.site_url', 'https://welldent-web.netlify.app'), '/');
}

function web_requests_unread(): int
{
    ensure_web_requests_table();
    // New requests, automatic bookings and newly received patient information, until opened.
    return (int) q_val("SELECT COUNT(*) FROM web_requests WHERE opened_at IS NULL AND status <> 'dismissed'");
}

/**
 * Pulls requests from Supabase, at most once per sync interval unless forced.
 * Returns an error message, or null when it worked (or wasn't due).
 */
function sync_web_requests(bool $force = false): ?string
{
    ensure_web_requests_table();
    if (!web_requests_connected()) {
        return 'Not connected to the website yet.';
    }
    $stamp = APP_ROOT . '/storage/web_requests_sync.txt';
    $every = max(15, (int) config('web_requests.sync_seconds', 60));
    if (!$force && is_file($stamp) && time() - (int) @file_get_contents($stamp) < $every) {
        return null;
    }
    @file_put_contents($stamp, (string) time());

    $key = (string) config('web_requests.secret_key');
    $headers = ['apikey: ' . $key, 'Accept: application/json'];
    if (str_starts_with($key, 'eyJ')) { // older JWT-style service_role key
        $headers[] = 'Authorization: Bearer ' . $key;
    }
    $url = rtrim((string) config('web_requests.supabase_url'), '/') . '/rest/v1/'
        . rawurlencode((string) config('web_requests.table', 'online_requests'))
        . '?select=*&order=preferred_start.desc&limit=200';
    $body = @file_get_contents($url, false, stream_context_create([
        'http' => ['method' => 'GET', 'header' => implode("\r\n", $headers), 'timeout' => 8, 'ignore_errors' => true],
    ]));
    $status = isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m) ? (int) $m[1] : 0;
    if ($body === false || $status === 0) {
        return 'Could not reach the website’s database. Check the internet connection.';
    }
    $rows = json_decode($body, true);
    if ($status !== 200 || !is_array($rows)) {
        $msg = is_array($rows) ? trim(($rows['message'] ?? $rows['msg'] ?? '') . ' ' . ($rows['hint'] ?? '')) : '';
        return "The website’s database answered with an error ($status)" . ($msg !== '' ? ': ' . mb_substr((string) $msg, 0, 300) : '.');
    }

    $tz = new DateTimeZone(config('timezone', 'Asia/Manila'));
    $local = function ($iso) use ($tz): ?string {
        if (!is_string($iso) || $iso === '') return null;
        try {
            return (new DateTimeImmutable($iso))->setTimezone($tz)->format('Y-m-d H:i:s');
        } catch (Exception $e) {
            return null;
        }
    };
    $stillPending = [];
    foreach ($rows as $r) {
        if (!is_array($r) || empty($r['id']) || trim((string) ($r['full_name'] ?? '')) === '') continue;
        if (($r['status'] ?? '') === 'pending') $stillPending[] = mb_substr((string) $r['id'], 0, 64);
        // New requests only: anything already copied keeps the clinic's own status and notes.
        q('INSERT IGNORE INTO web_requests (remote_id, full_name, phone, email, service, notes, preferred_start, submitted_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [
            mb_substr((string) $r['id'], 0, 64),
            mb_substr(trim((string) $r['full_name']), 0, 150),
            nullable(mb_substr(trim((string) ($r['phone'] ?? '')), 0, 30)),
            nullable(mb_substr(strtolower(trim((string) ($r['email'] ?? ''))), 0, 150)),
            nullable(mb_substr(trim((string) ($r['service'] ?? '')), 0, 120)),
            nullable(trim((string) ($r['notes'] ?? ''))),
            $local($r['preferred_start'] ?? null),
            $local($r['created_at'] ?? null),
        ]);
    }

    // Requests the clinic already handled that the website still shows as pending (approved before
    // write-back existed, or the internet was down at the time): send the decision again.
    $problem = null;
    if ($stillPending) {
        $handled = q_all("SELECT w.*, a.starts_at FROM web_requests w LEFT JOIN appointments a ON a.id = w.appointment_id
            WHERE w.status IN ('approved', 'dismissed') AND w.remote_id IN (" . implode(',', array_fill(0, count($stillPending), '?')) . ')',
            $stillPending);
        foreach ($handled as $w) {
            if ($pushError = push_web_request_status($w)) {
                $problem = 'Could not update the website for ' . web_request_ref($w) . ': ' . $pushError;
                break;
            }
        }
    }

    // New requests wait for staff to approve them. Approved ones are booked here, automatically,
    // once the patient's information arrives.
    $importError = import_web_patient_info();
    $busyError = push_busy_times();
    return $problem ?? $importError ?? $busyError;
}

/**
 * Sends the times of every upcoming appointment (next 70 days) to the website's
 * online_busy_times, so the booking form hides them and submit_booking() refuses them.
 * Only times go out: no names or services. Does nothing when the schedule hasn't changed
 * since the last successful push (unless $force). Returns an error message or null.
 */
function push_busy_times(bool $force = false, int $timeout = 8): ?string
{
    if (!web_requests_connected()) return null;
    $tz = new DateTimeZone(config('timezone', 'Asia/Manila'));
    $rows = q_all("SELECT id, starts_at, duration_min FROM appointments
        WHERE status NOT IN ('cancelled','no_show','completed')
          AND starts_at + INTERVAL duration_min MINUTE > NOW() AND starts_at < NOW() + INTERVAL 70 DAY
        ORDER BY id");
    $busy = array_map(function ($a) use ($tz) {
        $start = new DateTimeImmutable($a['starts_at'], $tz);
        return [
            'local_appointment_id' => (int) $a['id'],
            'starts_at' => $start->format(DATE_ATOM),
            'ends_at' => $start->modify('+' . max(5, (int) $a['duration_min']) . ' minutes')->format(DATE_ATOM),
        ];
    }, $rows);

    // Skip when nothing changed (sent again at least every 6 hours anyway).
    $stamp = APP_ROOT . '/storage/web_busy_sync.txt';
    $hash = sha1(json_encode($busy));
    [$lastHash, $lastAt] = array_pad(explode(' ', (string) @file_get_contents($stamp)), 2, '0');
    if (!$force && $lastHash === $hash && time() - (int) $lastAt < 6 * 3600) return null;

    $fail = function (int $status, $body): string {
        if ($status === 404) return 'The website isn’t ready for booked times yet: run supabase/migrations/004_busy_times.sql in Supabase.';
        return $status === 0 ? 'Could not reach the website to update booked times.'
            : 'The website refused the booked times (' . $status . ')' . (is_array($body) && !empty($body['message']) ? ': ' . mb_substr((string) $body['message'], 0, 200) : '.');
    };
    if ($busy) {
        [$status, $body] = supabase_request('POST', 'online_busy_times?on_conflict=local_appointment_id', $busy,
            'resolution=merge-duplicates,return=minimal', $timeout);
        if ($status < 200 || $status >= 300) return $fail($status, $body);
    }
    // Remove times that are no longer booked (cancelled, moved, finished or past).
    $filter = $busy ? 'local_appointment_id=not.in.(' . implode(',', array_column($busy, 'local_appointment_id')) . ')' : 'local_appointment_id=not.is.null';
    [$status, $body] = supabase_request('DELETE', 'online_busy_times?' . $filter, null, 'return=minimal', $timeout);
    if ($status < 200 || $status >= 300) return $fail($status, $body);

    @file_put_contents($stamp, $hash . ' ' . time());
    return null;
}


/**
 * Copies patient information the patient sent from the website (online_patient_info) into
 * their local record. Records started from the website request take the website's answers;
 * records the clinic already had only get their empty fields filled. Returns an error or null.
 */
function import_web_patient_info(): ?string
{
    $waiting = q_all("SELECT w.*, a.patient_id FROM web_requests w LEFT JOIN appointments a ON a.id = w.appointment_id
        WHERE w.status = 'approved' AND w.info_imported_at IS NULL AND w.handled_at > NOW() - INTERVAL 90 DAY
        ORDER BY w.handled_at DESC LIMIT 100");
    // Website request ids are UUIDs; skip anything else so one bad id can't break the query.
    $uuid = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';
    $waiting = array_values(array_filter($waiting, fn($w) => preg_match($uuid, $w['remote_id'])));
    if (!$waiting) return null;
    $ids = implode(',', array_column($waiting, 'remote_id'));
    [$status, $rows] = supabase_request('GET', 'online_patient_info?select=request_id,submitted_at,data&request_id=in.(' . $ids . ')');
    if ($status !== 200 || !is_array($rows)) {
        return $status === 0 ? null : 'Could not read patient information from the website (' . $status . ').';
    }
    $byId = array_column($waiting, null, 'remote_id');
    foreach ($rows as $row) {
        $w = $byId[$row['request_id'] ?? ''] ?? null;
        if (!$w || !is_array($row['data'] ?? null)) continue;
        $patientId = (int) $w['patient_id'];
        if (!$w['appointment_id'] || !(int) $w['patient_created']) {
            // Not booked yet, or booked under a patient the clinic already had: the website's
            // information becomes a new patient record (an existing booking moves to it).
            $created = web_request_new_patient($w, $row['data']);
            if ($created) $patientId = $created;
        }
        if (!$patientId) continue;
        apply_web_patient_info($patientId, $row['data'], true, (string) ($row['submitted_at'] ?? ''));
        $w['patient_id'] = $patientId;
        // Unopened again, so the bell shows the patient information arrived.
        q('UPDATE web_requests SET info_imported_at = NOW(), opened_at = NULL WHERE id = ?', [$w['id']]);
        log_activity('patient_info_received', 'patient', $patientId, 'From the website · ref. ' . web_request_ref($w));
        if (!$w['appointment_id']) {
            [$ok, $message] = book_web_request($w, $patientId);
            if (!$ok) q('UPDATE web_requests SET auto_note = ? WHERE id = ?', [mb_substr("Couldn't book automatically: $message", 0, 255), $w['id']]);
        }
    }
    return null;
}

/**
 * Books an approved request's time for the given patient, after their information arrived.
 * Returns [ok, message]. Nothing is emailed: the patient was told at approval.
 */
function book_web_request(array $w, int $patientId): array
{
    $start = date('Y-m-d H:i:00', strtotime((string) $w['preferred_start']));
    $duration = WEB_REQUEST_DURATION;
    if (strtotime($start) < time()) return [false, 'The requested time has already passed.'];
    $user = current_user();
    $apptId = null;
    $error = null;
    try {
        with_booking_lock(function () use ($w, $patientId, $start, $duration, $user, &$apptId, &$error) {
            in_transaction(function () use ($w, $patientId, $start, $duration, $user, &$apptId, &$error) {
                if (q_val('SELECT appointment_id FROM web_requests WHERE id = ? FOR UPDATE', [$w['id']])) {
                    $error = 'It was already booked.';
                    return;
                }
                $chair = null;
                for ($c = 1; $c <= max(1, (int) config('clinic.chairs')); $c++) {
                    if (!appointment_clash($c, $start, $duration, 0, (int) $w['id'])) { $chair = $c; break; }
                }
                if (!$chair) {
                    $error = 'That time has been booked by someone else since it was approved.';
                    return;
                }
                $notes = trim('Website request ' . web_request_ref($w) . ($w['notes'] ? ': ' . $w['notes'] : ''));
                q("INSERT INTO appointments (patient_id, chair, starts_at, duration_min, procedure_name, status, notes, created_by)
                    VALUES (?, ?, ?, ?, ?, 'confirmed', ?, ?)",
                    [$patientId, $chair, $start, $duration, $w['service'] ?: 'Consultation', mb_substr($notes, 0, 5000), $user['id'] ?? null]);
                $apptId = (int) db()->lastInsertId();
                q('UPDATE web_requests SET appointment_id = ?, auto_approved = 1, auto_note = NULL WHERE id = ?', [$apptId, $w['id']]);
            });
        });
    } catch (BookingBusyException $e) {
        return [false, $e->getMessage()];
    }
    if ($error) return [false, $error];
    log_activity('web_request_auto_booked', 'patient', $patientId, web_request_ref($w) . ' · ' . $start);
    schedule_appointment_reminders($apptId);
    push_web_request_status(['status' => 'approved', 'remote_id' => $w['remote_id'], 'appointment_id' => $apptId, 'starts_at' => $start]);
    return [true, 'Booked.'];
}

/**
 * Starts a new patient record from the website's patient information and moves the request's
 * appointment onto it. Returns the new patient's id, or null if the appointment can't move
 * (it already has progress notes or is finished), in which case nothing changes.
 */
function web_request_new_patient(array $w, array $d): ?int
{
    $apptId = (int) $w['appointment_id']; // 0: not booked yet, so there is nothing to move
    if ($apptId) {
        $appt = q_row('SELECT status FROM appointments WHERE id = ?', [$apptId]);
        if (!$appt || in_array($appt['status'], ['completed', 'in_treatment'], true)
            || q_val('SELECT 1 FROM appointment_progress WHERE appointment_id = ? LIMIT 1', [$apptId])) {
            return null;
        }
    }
    $str = fn($k, int $max) => isset($d[$k]) && is_scalar($d[$k]) ? mb_substr(trim((string) $d[$k]), 0, $max) : '';
    $names = split_full_name($w['full_name']);
    $first = $str('first_name', 80) ?: $names['first_name'];
    $middle = $str('middle_name', 80);
    $last = $str('last_name', 80) ?: $names['last_name'];
    $fullName = mb_substr(compose_full_name($first, $middle, $last) ?: $w['full_name'], 0, 150);
    $phone = $w['phone'] ? normalize_ph_phone($w['phone']) : null;
    $email = $w['email'] && filter_var($w['email'], FILTER_VALIDATE_EMAIL) ? $w['email'] : null;
    $user = current_user();

    $patientId = in_transaction(function () use ($w, $first, $middle, $last, $fullName, $phone, $email, $user, $apptId) {
        q("INSERT INTO patients (full_name, first_name, middle_name, last_name, phone, email, consultation_reason, status, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'incomplete', ?)",
            [$fullName, $first, $middle, $last, $phone, $email, $w['service'], $user['id'] ?? null]);
        $id = (int) db()->lastInsertId();
        q('UPDATE patients SET record_no = ? WHERE id = ?', ['WD-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT), $id]);
        if ($apptId) q('UPDATE appointments SET patient_id = ? WHERE id = ?', [$id, $apptId]);
        q('UPDATE web_requests SET patient_created = 1 WHERE id = ?', [$w['id']]);
        return $id;
    });
    log_activity('patient_created', 'patient', $patientId, $fullName . ' (website patient information, ref. ' . web_request_ref($w) . ')');
    if ($apptId) schedule_appointment_reminders($apptId); // the reminders follow the appointment to the new record
    return $patientId;
}

/** Writes the website form's answers into a patient record; see import_web_patient_info(). */
function apply_web_patient_info(int $patientId, array $d, bool $replace, string $submittedAt): void
{
    $p = q_row('SELECT * FROM patients WHERE id = ?', [$patientId]);
    if (!$p) return;
    $text = fn($v, int $max) => is_scalar($v) ? mb_substr(trim((string) $v), 0, $max) : '';
    $new = [];

    // Text answers, cut to each column's size.
    $sizes = ['address' => 255, 'medications' => 5000, 'allergies' => 5000, 'conditions' => 5000, 'dental_history' => 5000];
    foreach (PATIENT_RECORD_COLUMNS as $col => $def) {
        if (preg_match('/^VARCHAR\((\d+)\)/', $def, $m) && !in_array($col, ['allergy_list', 'blood_type'], true)) $sizes[$col] = (int) $m[1];
    }
    foreach ($sizes as $col => $max) {
        if (array_key_exists($col, $d)) $new[$col] = $text($d[$col], $max);
    }
    // Answers that must be valid to be kept.
    if (isset($d['birth_date']) && valid_date((string) $d['birth_date']) && $d['birth_date'] <= date('Y-m-d')) $new['birth_date'] = $d['birth_date'];
    if (in_array($d['sex'] ?? '', ['female', 'male'], true)) $new['sex'] = $d['sex'];
    if (in_array($d['blood_type'] ?? '', BLOOD_TYPES, true)) $new['blood_type'] = $d['blood_type'];
    if (!empty($d['phone']) && ($phone = normalize_ph_phone((string) $d['phone']))) $new['phone'] = $phone;
    if (!empty($d['email']) && filter_var($d['email'], FILTER_VALIDATE_EMAIL)) $new['email'] = mb_substr(strtolower((string) $d['email']), 0, 150);
    foreach (array_merge(array_keys(MEDICAL_YES_NO), array_keys(WOMEN_YES_NO)) as $q) {
        if (isset($d[$q]) && is_bool($d[$q])) $new[$q] = $d[$q] ? 1 : 0;
    }
    $pick = fn($list, array $options) => implode(',', array_values(array_intersect(array_keys($options + [NA_OPTION => '']), (array) $list)));
    if (isset($d['allergy_list'])) $new['allergy_list'] = $pick($d['allergy_list'], ALLERGY_OPTIONS);
    if (isset($d['medical_conditions'])) $new['medical_conditions'] = $pick($d['medical_conditions'], MEDICAL_CONDITIONS);

    // Replace, or fill only what the clinic's record has empty. Blank answers never erase anything.
    $set = [];
    foreach ($new as $col => $val) {
        if ($val === '' || !array_key_exists($col, $p)) continue;
        if ($replace || $p[$col] === null || (string) $p[$col] === '') $set[$col] = $val;
    }
    // The website saves the ticked consent box as online_consent (older forms: consent), with the date signed.
    if ((($d['online_consent'] ?? false) === true || ($d['consent'] ?? false) === true) && !(int) $p['consent_signed']) {
        $set['consent_signed'] = 1;
        $set['consent_date'] = isset($d['consent_date']) && valid_date((string) $d['consent_date']) ? $d['consent_date']
            : ($submittedAt !== '' ? date('Y-m-d', strtotime($submittedAt)) : date('Y-m-d'));
    }
    $merged = array_merge($p, $set);
    $fullName = compose_full_name((string) $merged['first_name'], (string) $merged['middle_name'], (string) $merged['last_name']);
    if ($fullName !== '' && $fullName !== $p['full_name']) $set['full_name'] = mb_substr($fullName, 0, 150);
    // Complete now? Move a draft or incomplete record to active (never the other way).
    $check = array_map(fn($v) => $v === null ? '' : (string) $v, array_merge($p, $set));
    if (in_array($p['status'], ['draft', 'incomplete'], true) && chart_complete($check)) $set['status'] = 'active';
    if (!$set) return;

    q('UPDATE patients SET ' . implode(', ', array_map(fn($c) => "$c = ?", array_keys($set))) . ' WHERE id = ?',
        [...array_values($set), $patientId]);
    if (isset($set['full_name']) || isset($set['email'])) reschedule_patient_reminders($patientId);
}

/** Newest first: unhandled requests, then the most recent handled ones. */
function web_requests_list(int $limit = 50): array
{
    ensure_web_requests_table();
    return q_all("SELECT w.*, a.starts_at AS booked_at, a.patient_id FROM web_requests w
        LEFT JOIN appointments a ON a.id = w.appointment_id
        ORDER BY w.opened_at IS NULL DESC, w.status = 'new' DESC, COALESCE(w.submitted_at, w.received_at) DESC LIMIT " . (int) $limit);
}

function mark_web_request_opened(int $id): void
{
    ensure_web_requests_table();
    q('UPDATE web_requests SET opened_at = NOW() WHERE id = ? AND opened_at IS NULL', [$id]);
}

/**
/**
 * An existing (non-archived) patient with the same email or phone AND the same name, or null.
 * Names compare case-insensitively; the middle name may be left out on either side.
 */
function web_request_matching_patient(string $fullName, ?string $email, ?string $phone): ?int
{
    if (!$email && !$phone) return null;
    $key = fn(string $s) => trim(preg_replace('/\s+/', ' ', mb_strtolower($s)));
    $want = $key($fullName);
    $wantParts = explode(' ', $want);
    $candidates = q_all("SELECT id, full_name, first_name, last_name FROM patients
        WHERE status <> 'archived' AND ((? <> '' AND LOWER(email) = ?) OR (? <> '' AND phone = ?)) ORDER BY id",
        [(string) $email, (string) $email, (string) $phone, (string) $phone]);
    foreach ($candidates as $c) {
        $first = $key((string) $c['first_name']);
        $last = $key((string) $c['last_name']);
        if ($key((string) $c['full_name']) === $want
            || ($first !== '' && $last !== '' && $wantParts[0] === explode(' ', $first)[0] && end($wantParts) === $last)) {
            return (int) $c['id'];
        }
    }
    return null;
}

/**
 * Approves a request: checks the time is in clinic hours and still free, confirms it on the
 * website and emails the patient the patient-information link. Nothing is booked yet: the
 * appointment (and a new patient record) is made automatically when their information
 * arrives; see import_web_patient_info(). Returns [ok, message].
 */
function approve_web_request(int $id, array $user): array
{
    ensure_web_requests_table();
    $r = q_row('SELECT * FROM web_requests WHERE id = ?', [$id]);
    if (!$r) return [false, 'That request no longer exists.'];
    if ($r['status'] !== 'new') return [false, 'That request was already handled.'];
    if (!$r['preferred_start']) return [false, 'This request has no preferred time. Book it from New appointment instead.'];

    $start = date('Y-m-d H:i:00', strtotime($r['preferred_start']));
    $startTs = strtotime($start);
    $date = substr($start, 0, 10);
    $duration = WEB_REQUEST_DURATION;
    $opens = strtotime("$date " . config('clinic.opens'));
    $lastStart = strtotime("$date " . config('clinic.last_start', config('clinic.closes')));
    $closes = strtotime("$date " . config('clinic.closes'));
    if ($startTs < time()) return [false, 'The requested time has already passed.'];
    if ($startTs < $opens || $startTs > $lastStart || $startTs + $duration * 60 > $closes) {
        return [false, 'The requested time is outside clinic hours.'];
    }
    $free = false;
    for ($c = 1; $c <= max(1, (int) config('clinic.chairs')); $c++) {
        if (!appointment_clash($c, $start, $duration)) { $free = true; break; }
    }
    if (!$free) return [false, 'That time is already booked.'];

    q("UPDATE web_requests SET status = 'approved', appointment_id = NULL, handled_by = ?, handled_at = NOW(),
        auto_approved = 0, auto_note = NULL, opened_at = COALESCE(opened_at, NOW()) WHERE id = ? AND status = 'new'",
        [$user['id'], $r['id']]);
    log_activity('web_request_approved', null, null, web_request_ref($r) . ' · ' . $r['full_name'] . ' · ' . $start);

    // Confirm on the website (the patient's status page), then make the patient-information link.
    $pushError = push_web_request_status(['status' => 'approved', 'remote_id' => $r['remote_id'], 'preferred_start' => $start]);
    $intakeLink = $pushError ? null : web_request_intake_link($r['remote_id']);
    $statusLink = web_site_url() . '/status.html?ref=' . web_request_ref($r);

    $when = date('l, F j, Y \a\t g:i A', $startTs);
    $msg = 'Approved ' . $r['full_name'] . ' for ' . $when . '. The appointment is booked automatically when their patient information arrives.';
    if ($pushError) $msg .= ' The website will show it as confirmed after the next sync (' . $pushError . ')';
    $email = $r['email'] && filter_var($r['email'], FILTER_VALIDATE_EMAIL) ? $r['email'] : null;
    if ($email) {
        $sent = send_email($email, 'Your appointment at ' . config('clinic.name') . ' is confirmed',
            'Hi ' . (split_full_name($r['full_name'])['first_name'] ?: $r['full_name']) . ",\n\n"
            . 'Your appointment request (ref. ' . web_request_ref($r) . ') is confirmed for ' . $when . '.'
            . ($r['service'] ? "\nService: " . $r['service'] : '')
            . ($intakeLink ? "\n\nTo complete your booking, please fill in your patient information here:\n" . $intakeLink
                : "\n\nTo complete your booking, please fill in your patient information from your appointment status page.")
            . "\n\nCheck your appointment status any time (reference " . web_request_ref($r) . "):\n" . $statusLink
            . "\n\nIf you need to change the time, please call or message the clinic."
            . (config('web_requests.site_url') ? "\nVisit our website: " . config('web_requests.site_url') : '')
            . "\n\n" . config('clinic.name')
            . (config('clinic.tagline') ? "\n" . config('clinic.tagline') : ''));
        $msg .= ($sent[0] ?? false) ? ' A confirmation email was sent.' : ' The confirmation email could not be sent.';
    } else {
        $msg .= ' There is no email address, so let them know by phone.';
    }
    return [true, $msg];
}

function dismiss_web_request(int $id, array $user): bool
{
    ensure_web_requests_table();
    q("UPDATE web_requests SET status = 'dismissed', handled_by = ?, handled_at = NOW(), opened_at = COALESCE(opened_at, NOW())
        WHERE id = ? AND status = 'new'", [$user['id'], $id]);
    // Tell the website now; if that fails, the next sync sends it again.
    $w = q_row('SELECT * FROM web_requests WHERE id = ?', [$id]);
    if ($w && $w['status'] === 'dismissed') push_web_request_status($w);
    return true;
}
