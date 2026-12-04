<?php
require dirname(__DIR__) . '/includes/bootstrap.php';
require_login();

$view = input('view', 'day') === 'week' ? 'week' : 'day';
$date = valid_date(input('date')) ? input('date') : date('Y-m-d');
$search = mb_substr(input('q'), 0, 150);
$page = max(1, min(1000000, (int) input('page', '1')));
$self = fn(array $extra = []) => url('appointments/') . '?' . http_build_query(array_merge(
    ['view' => $view, 'date' => $date], $search === '' ? [] : ['q' => $search, 'page' => $page], $extra));

if (is_post()) {
    verify_csrf();
    $action = input('action');

    if ($action === 'status') {
        $id = (int) input('id');
        $status = input('status');
        if (isset(APPOINTMENT_STATUSES[$status])) {
            try {
                $error = with_booking_lock(function () use ($id, $status) {
                    return in_transaction(function () use ($id, $status) {
                        $appt = q_row('SELECT a.*, p.status AS patient_status FROM appointments a
                            JOIN patients p ON p.id = a.patient_id WHERE a.id = ? FOR UPDATE', [$id]);
                        if (!$appt) {
                            return 'Appointment could not be found.';
                        }
                        if ($appt['status'] === $status) {
                            return null;
                        }
                        $blocking = !in_array($status, NON_BLOCKING_STATUSES, true);
                        if ($blocking && $appt['patient_status'] === 'archived') {
                            return 'Restore the patient record before reopening this appointment.';
                        }
                        if ($blocking && ($clash = appointment_clash((int) $appt['chair'], $appt['starts_at'], (int) $appt['duration_min'], $id))) {
                            return "Chair {$appt['chair']} is already booked at " . fmt_time($clash['starts_at']) . " ({$clash['full_name']}). Choose another time.";
                        }
                        q('UPDATE appointments SET status = ? WHERE id = ?', [$status, $id]);
                        schedule_appointment_reminders($id);
                        log_activity('appointment_status', 'appointment', $id, $status);
                        return null;
                    });
                });
                if ($error) {
                    flash('error', $error);
                } elseif ($status === 'no_show') {
                    flash('success', 'Marked as no-show. The appointment no longer blocks chair time.');
                } else {
                    flash('success', 'Status updated to ' . APPOINTMENT_STATUSES[$status] . '.');
                }
            } catch (BookingBusyException $ex) {
                flash('error', $ex->getMessage());
            }
        }
    } elseif ($action === 'waitlist_add') {
        $patientId = (int) input('patient_id');
        $validPatient = q_val("SELECT 1 FROM patients WHERE id = ? AND status <> 'archived'", [$patientId]);
        if (!$validPatient || input('procedure_name') === '') {
            flash('error', 'Choose a patient and enter the procedure.');
        } elseif (mb_strlen(input('procedure_name')) > 120 || mb_strlen(input('notes')) > 255) {
            flash('error', 'Keep the procedure to 120 characters and notes to 255.');
        } else {
            q('INSERT INTO waitlist (patient_id, procedure_name, notes) VALUES (?, ?, ?)',
                [$patientId, input('procedure_name'), nullable(input('notes'))]);
            flash('success', 'Added to the waitlist.');
        }
    } elseif ($action === 'waitlist_remove') {
        q('UPDATE waitlist SET resolved_at = NOW() WHERE id = ?', [(int) input('id')]);
        flash('success', 'Removed from the waitlist.');
    } elseif ($action === 'notice_add' && can('notices.manage')) {
        $from = input('starts_on');
        $to = input('ends_on') ?: $from;
        if (input('message') !== '' && mb_strlen(input('message')) <= 255 && valid_date($from) && valid_date($to) && $to >= $from) {
            q('INSERT INTO notices (message, starts_on, ends_on, created_by) VALUES (?, ?, ?, ?)',
                [input('message'), $from, $to, current_user()['id']]);
            flash('success', 'Notice posted.');
        } else {
            flash('error', 'Enter a message and a valid date range.');
        }
    } elseif ($action === 'notice_remove' && can('notices.manage')) {
        q('DELETE FROM notices WHERE id = ?', [(int) input('id')]);
        flash('success', 'Notice removed.');
    }
    redirect($self());
}

if ($view === 'week') {
    $rangeStart = date('Y-m-d', strtotime('monday this week', strtotime($date)));
    $rangeEnd = date('Y-m-d', strtotime($rangeStart . ' +6 day'));
    $prev = date('Y-m-d', strtotime($date . ' -7 day'));
    $next = date('Y-m-d', strtotime($date . ' +7 day'));
    $label = fmt_date($rangeStart, 'M j') . ' – ' . fmt_date($rangeEnd, 'M j, Y');
} else {
    $rangeStart = $rangeEnd = $date;
    $prev = date('Y-m-d', strtotime($date . ' -1 day'));
    $next = date('Y-m-d', strtotime($date . ' +1 day'));
    $label = fmt_date($date, 'M j, Y');
}

$appointments = q_all('SELECT a.*, p.full_name, p.phone, p.status AS patient_status FROM appointments a JOIN patients p ON p.id = a.patient_id
    WHERE a.starts_at >= ? AND a.starts_at < ? + INTERVAL 1 DAY ORDER BY a.starts_at, a.chair',
    [$rangeStart, $rangeEnd]);
$matches = [];
$hasNext = false;
if ($search !== '') {
    $like = like_contains($search);
    $offset = ($page - 1) * 25;
    $matches = q_all("SELECT a.id, a.starts_at, a.status, a.procedure_name, a.patient_id, p.full_name, p.status AS patient_status
        FROM appointments a JOIN patients p ON p.id = a.patient_id
        WHERE p.full_name LIKE ? ESCAPE '!' OR p.phone LIKE ? ESCAPE '!' OR p.record_no LIKE ? ESCAPE '!'
            OR a.procedure_name LIKE ? ESCAPE '!'
        ORDER BY a.starts_at DESC, a.id DESC LIMIT 26 OFFSET $offset", [$like, $like, $like, $like]);
    $hasNext = count($matches) > 25;
    $matches = array_slice($matches, 0, 25);
}

$notices = q_all('SELECT * FROM notices WHERE starts_on <= ? AND ends_on >= ? ORDER BY starts_on', [$rangeEnd, $rangeStart]);
$waitlist = q_all('SELECT w.*, p.full_name FROM waitlist w JOIN patients p ON p.id = w.patient_id
    WHERE w.resolved_at IS NULL ORDER BY w.created_at');

// Capacity for the selected day: booked minutes vs. open chair hours.
$active = array_filter($appointments, fn($a) => !in_array($a['status'], NON_BLOCKING_STATUSES, true));
$history = array_filter($appointments, fn($a) => in_array($a['status'], NON_BLOCKING_STATUSES, true));
$openMinutes = (strtotime(config('clinic.closes')) - strtotime(config('clinic.opens'))) / 60 * config('clinic.chairs');
$bookedMinutes = array_sum(array_column($view === 'day' ? $active : [], 'duration_min'));
$capacity = $openMinutes > 0 ? min(100, (int) round($bookedMinutes / $openMinutes * 100)) : 0;
$counts = array_count_values(array_column($appointments, 'status'));

layout_start('Appointments', 'appointments', [
    'subtitle' => $search === '' ? $label : 'Search across all dates',
    'action'   => '<a class="btn btn-primary" href="' . url('appointments/form.php') . '?date=' . e($date) . '">+ New appointment</a>',
]);
?>
<form method="get" class="toolbar appointment-search" role="search">
  <input type="hidden" name="view" value="<?= e($view) ?>">
  <input type="hidden" name="date" value="<?= e($date) ?>">
  <input type="search" class="spacer" name="q" value="<?= e($search) ?>" maxlength="150" aria-label="Search appointments" placeholder="Name, phone, record ID, or procedure">
  <button class="btn btn-primary" type="submit">Search</button>
  <?php if ($search !== ''): ?><a class="btn" href="<?= e($self(['q' => '', 'page' => 1])) ?>">Back to schedule</a><?php endif; ?>
</form>

<?php if ($search !== ''): ?>
<section class="card">
  <h2>Results for “<?= e($search) ?>”</h2>
  <div class="table-wrap"><table class="table-cards">
    <thead><tr><th>Patient</th><th>Appointment</th><th>Procedure</th><th>Status</th><th>Actions</th></tr></thead>
    <tbody>
      <?php foreach ($matches as $a): ?>
        <tr>
          <td><a href="<?= url('patients/view.php') ?>?id=<?= $a['patient_id'] ?>&amp;tab=chart"><?= e($a['full_name']) ?></a></td>
          <td data-label="Appointment"><?= e(fmt_date($a['starts_at'], 'M j, Y · g:i A')) ?></td>
          <td data-label="Procedure"><?= e($a['procedure_name']) ?></td>
          <td data-label="Status"><?= pill($a['status']) ?></td>
          <td data-label="Actions"><a href="<?= url('appointments/form.php') ?>?id=<?= $a['id'] ?>">Open</a>
            <?php if ($a['patient_status'] !== 'archived'): ?> · <a href="<?= url('appointments/form.php') ?>?rebook=<?= $a['id'] ?>">Rebook</a><?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$matches): ?><tr><td class="empty" colspan="5">No appointments found. <a href="<?= url('patients/') ?>?q=<?= e(rawurlencode($search)) ?>">Search patient records</a></td></tr><?php endif; ?>
    </tbody>
  </table></div>
  <?php if ($page > 1 || $hasNext): ?>
    <div class="row">
      <?php if ($page > 1): ?><a class="btn btn-sm" href="<?= e($self(['page' => $page - 1])) ?>">‹ Previous</a><?php endif; ?>
      <?php if ($hasNext): ?><a class="btn btn-sm" href="<?= e($self(['page' => $page + 1])) ?>">Next ›</a><?php endif; ?>
    </div>
  <?php endif; ?>
</section>
<?php else: ?>
<div class="toolbar">
  <div class="row">
    <a class="btn<?= $view === 'day' ? ' is-on' : '' ?>" href="<?= url('appointments/') ?>?view=day&amp;date=<?= e($date) ?>">Day</a>
    <a class="btn<?= $view === 'week' ? ' is-on' : '' ?>" href="<?= url('appointments/') ?>?view=week&amp;date=<?= e($date) ?>">Week</a>
  </div>
  <div class="row">
    <a class="btn" href="<?= e($self(['date' => $prev])) ?>" aria-label="Previous">‹</a>
    <form method="get" class="row">
      <input type="hidden" name="view" value="<?= $view ?>">
      <input type="date" name="date" value="<?= e($date) ?>" onchange="this.form.submit()" aria-label="Jump to date" style="width:auto">
    </form>
    <a class="btn" href="<?= e($self(['date' => $next])) ?>" aria-label="Next">›</a>
  </div>
</div>

<?php foreach ($notices as $n): ?>
  <div class="banner">
    <p><?= e($n['message']) ?> <span class="small">(<?= e(fmt_date($n['starts_on'], 'M j')) ?><?= $n['ends_on'] !== $n['starts_on'] ? ' – ' . e(fmt_date($n['ends_on'], 'M j')) : '' ?>)</span></p>
    <?php if (can('notices.manage')): ?>
      <form method="post" data-confirm="Remove this notice?">
        <?= csrf_field() ?><input type="hidden" name="action" value="notice_remove"><input type="hidden" name="id" value="<?= $n['id'] ?>">
        <button class="btn btn-sm" type="submit">Dismiss</button>
      </form>
    <?php endif; ?>
  </div>
<?php endforeach; ?>

<div class="layout-side<?= $view === 'week' ? ' layout-week' : '' ?>">
  <div>
    <?php if ($view === 'day'): ?>
      <div class="day-table">
        <div class="day-head"><span>TIME</span><span>CHAIR<?= config('clinic.chairs') > 1 ? 'S' : ' 1' ?> · <?= round($bookedMinutes / 60, 1) ?> of <?= round($openMinutes / 60, 1) ?> hours booked</span></div>
        <?php if (!$active): ?>
          <div class="slot"><span class="t"></span><p class="open-slot">Nothing booked on this day. <a href="<?= url('appointments/form.php') ?>?date=<?= e($date) ?>">Book an appointment</a></p></div>
        <?php endif; ?>
        <?php foreach ($active as $a): ?>
          <div class="slot">
            <span class="t"><?= fmt_time($a['starts_at']) ?></span>
            <div class="appt <?= e($a['status']) ?>">
              <div class="appt-top"><strong><?= e($a['full_name']) ?></strong><?= pill($a['status']) ?></div>
              <div class="meta"><?= e($a['procedure_name']) ?> · <?= (int) $a['duration_min'] ?> min<?= config('clinic.chairs') > 1 ? ' · Chair ' . (int) $a['chair'] : '' ?><?= $a['notes'] ? ' · ' . e($a['notes']) : '' ?></div>
              <div class="actions">
                <a href="<?= url('appointments/form.php') ?>?id=<?= $a['id'] ?>">Open appointment</a>
                <form method="post" class="row" style="display:inline-flex">
                  <?= csrf_field() ?><input type="hidden" name="action" value="status"><input type="hidden" name="id" value="<?= $a['id'] ?>">
                  <label for="st<?= $a['id'] ?>" style="font-weight:600;color:var(--teal-d)">Update status</label>
                  <select id="st<?= $a['id'] ?>" name="status" data-autosubmit>
                    <?php foreach (APPOINTMENT_STATUSES as $k => $lbl): ?><option value="<?= $k ?>"<?= selected($k, $a['status']) ?>><?= $lbl ?></option><?php endforeach; ?>
                  </select>
                  <noscript><button class="btn btn-sm">Save</button></noscript>
                </form>
                <a href="<?= url('patients/view.php') ?>?id=<?= $a['patient_id'] ?>&amp;tab=chart">Dental chart</a>
                <?php if ($a['status'] === 'completed' && $a['patient_status'] !== 'archived'): ?>
                  <a href="<?= url('appointments/form.php') ?>?rebook=<?= $a['id'] ?>">Rebook</a>
                <?php endif; ?>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php else: ?>
<?php
      // Time-grid calendar: clinic hours down the side, stretched to fit any booking outside them.
      $toMin = fn(string $hm) => (int) substr($hm, 0, 2) * 60 + (int) substr($hm, 3, 2);
      $gridStart = intdiv($toMin(config('clinic.opens')), 60) * 60;
      $gridEnd = (int) ceil($toMin(config('clinic.closes')) / 60) * 60;
      foreach ($active as $a) {
          $s = $toMin(substr($a['starts_at'], 11, 5));
          $gridStart = min($gridStart, intdiv($s, 60) * 60);
          $gridEnd = max($gridEnd, (int) min(1440, ceil(($s + (int) $a['duration_min']) / 60) * 60));
      }
      $hourPx = 64;
      $hours = range($gridStart / 60, $gridEnd / 60 - 1);
      $today = date('Y-m-d');
      $nowMin = (int) date('G') * 60 + (int) date('i');
      ?>
      <div class="cal" style="--hour-px:<?= $hourPx ?>px">
        <div class="cal-scroll">
          <div class="cal-grid">
            <div class="cal-head">
              <div class="cal-corner"></div>
              <?php for ($i = 0; $i < 7; $i++): $d = date('Y-m-d', strtotime("$rangeStart +$i day")); ?>
                <a class="cal-dh<?= $d === $today ? ' is-today' : '' ?><?= $d < $today ? ' is-past' : '' ?>" href="<?= url('appointments/') ?>?view=day&amp;date=<?= $d ?>" title="Open day view">
                  <span><?= date('D', strtotime($d)) ?></span><b><?= date('j', strtotime($d)) ?></b>
                </a>
              <?php endfor; ?>
            </div>
            <div class="cal-body" style="height:<?= count($hours) * $hourPx ?>px">
              <div class="cal-times">
                <?php foreach ($hours as $h): ?><span><?= e(date('g A', mktime($h, 0))) ?></span><?php endforeach; ?>
              </div>
              <?php for ($i = 0; $i < 7; $i++):
                  $d = date('Y-m-d', strtotime("$rangeStart +$i day"));
                  $dayAppts = array_values(array_filter($active, fn($a) => substr($a['starts_at'], 0, 10) === $d));
                  // Side-by-side lanes for overlapping bookings.
                  $events = [];
                  $cluster = [];
                  $clusterEnd = -1;
                  $laneEnds = [];
                  $flush = function () use (&$cluster, &$events, &$laneEnds) {
                      $n = max(1, count($laneEnds));
                      foreach ($cluster as $ev) { $ev['lanes'] = $n; $events[] = $ev; }
                      $cluster = [];
                      $laneEnds = [];
                  };
                  foreach ($dayAppts as $a) {
                      $s = $toMin(substr($a['starts_at'], 11, 5));
                      $e = $s + max(15, (int) $a['duration_min']);
                      if ($s >= $clusterEnd) {
                          $flush(); // nothing earlier still running: start a new group
                          $clusterEnd = $e;
                      } else {
                          $clusterEnd = max($clusterEnd, $e);
                      }
                      $lane = 0;
                      while (isset($laneEnds[$lane]) && $laneEnds[$lane] > $s) $lane++;
                      $laneEnds[$lane] = $e;
                      $cluster[] = ['a' => $a, 's' => $s, 'e' => $e, 'lane' => $lane];
                  }
                  $flush();
              ?>
                <div class="cal-col<?= $d === $today ? ' is-today' : '' ?>">
                  <?php foreach ($hours as $h):
                      $bookable = $h * 60 <= $toMin(config('clinic.last_start', config('clinic.closes')))
                          && ($d > $today || ($d === $today && ($h + 1) * 60 > $nowMin)); ?>
                    <?php if ($bookable): ?>
                      <a class="cal-slot" href="<?= url('appointments/form.php') ?>?date=<?= $d ?>&amp;time=<?= sprintf('%02d:00', $h) ?>" aria-label="Book <?= e(date('D M j', strtotime($d))) ?> at <?= e(date('g A', mktime($h, 0))) ?>"><span>+ Book</span></a>
                    <?php else: ?>
                      <div class="cal-slot is-past"></div>
                    <?php endif; ?>
                  <?php endforeach; ?>
                  <?php foreach ($events as $ev):
                      $a = $ev['a'];
                      $top = ($ev['s'] - $gridStart) / 60 * $hourPx;
                      $height = max(26, ($ev['e'] - $ev['s']) / 60 * $hourPx - 3);
                      $w = 100 / $ev['lanes']; ?>
                    <a class="cal-ev st-<?= e($a['status']) ?><?= $height < 52 ? ' is-short' : '' ?>" href="<?= url('appointments/form.php') ?>?id=<?= $a['id'] ?>"
                       style="top:<?= round($top, 1) ?>px;height:<?= round($height, 1) ?>px;left:calc(<?= round($ev['lane'] * $w, 3) ?>% + 3px);width:calc(<?= round($w, 3) ?>% - 6px)"
                       title="<?= e(fmt_time($a['starts_at']) . ' · ' . $a['full_name'] . ' · ' . $a['procedure_name'] . ' · ' . (int) $a['duration_min'] . ' min · ' . APPOINTMENT_STATUSES[$a['status']]) ?>">
                      <b><?= fmt_time($a['starts_at']) ?></b>
                      <span class="cal-ev-name"><?= e($a['full_name']) ?></span>
                      <span class="cal-ev-proc"><?= e($a['procedure_name']) ?></span>
                    </a>
                  <?php endforeach; ?>
                  <?php if ($d === $today && $nowMin >= $gridStart && $nowMin < $gridEnd): ?>
                    <div class="cal-now" style="top:<?= round(($nowMin - $gridStart) / 60 * $hourPx, 1) ?>px"></div>
                  <?php endif; ?>
                </div>
              <?php endfor; ?>
            </div>
          </div>
        </div>
        <div class="cal-key">
          <?php foreach (['pending', 'confirmed', 'arrived', 'in_treatment', 'completed'] as $k): ?>
            <span><i class="st-<?= $k ?>"></i><?= APPOINTMENT_STATUSES[$k] ?></span>
          <?php endforeach; ?>
          <span class="muted">Click an empty hour to book it.</span>
        </div>
      </div>
    <?php endif; ?>
    <?php if ($history): ?>
      <details class="card appointment-history" <?= $view === 'day' ? 'open' : '' ?>>
        <summary>No-shows and cancellations (<?= count($history) ?>)</summary>
        <ul class="kv">
          <?php foreach ($history as $a):
              // Bookings go in 5-minute steps, so the released slot starts on the next 5-minute mark.
              $slotStart = max((int) ceil(strtotime($a['starts_at']) / 300) * 300, (int) (floor(time() / 300) + 1) * 300);
              $slotEnd = strtotime($a['starts_at']) + (int) $a['duration_min'] * 60;
              $remaining = (int) (($slotEnd - $slotStart) / 60);
              $slotDate = date('Y-m-d', $slotStart);
              $fitsClinicHours = $slotStart >= strtotime($slotDate . ' ' . config('clinic.opens'))
                  && $slotStart <= strtotime($slotDate . ' ' . config('clinic.last_start', config('clinic.closes')))
                  && $slotEnd <= strtotime($slotDate . ' ' . config('clinic.closes'));
              $hasOverlap = false;
              if ($a['status'] === 'no_show' && $remaining >= 10 && $fitsClinicHours
                  && (int) $a['chair'] <= (int) config('clinic.chairs')) {
                  foreach ($active as $other) {
                      $otherStart = strtotime($other['starts_at']);
                      if ((int) $other['chair'] === (int) $a['chair'] && $otherStart < $slotEnd
                          && $otherStart + (int) $other['duration_min'] * 60 > $slotStart) {
                          $hasOverlap = true;
                          break;
                      }
                  }
                  $slotQuery = http_build_query(['date' => $slotDate, 'time' => date('H:i', $slotStart),
                      'chair' => $a['chair'], 'duration_min' => $remaining]);
              } else {
                  $slotQuery = '';
              }
          ?>
            <li class="history-entry">
              <div><strong><?= e($a['full_name']) ?></strong> <?= pill($a['status']) ?>
                <div class="muted small"><?= e(fmt_date($a['starts_at'], 'M j · g:i A')) ?> · <?= e($a['procedure_name']) ?></div>
              </div>
              <div class="row">
                <a class="btn btn-sm" href="<?= url('appointments/form.php') ?>?id=<?= $a['id'] ?>">Open</a>
                <?php if ($a['patient_status'] !== 'archived'): ?><a class="btn btn-sm" href="<?= url('appointments/form.php') ?>?rebook=<?= $a['id'] ?>">Rebook</a><?php endif; ?>
                <?php if ($slotQuery !== '' && !$hasOverlap): ?><a class="btn btn-sm btn-primary" href="<?= url('appointments/form.php') ?>?<?= e($slotQuery) ?>">Book released slot</a><?php endif; ?>
              </div>
            </li>
          <?php endforeach; ?>
        </ul>
      </details>
    <?php endif; ?>
  </div>

  <div class="stack">
    <?php if ($view === 'day'): ?>
      <section class="card">
        <h2>Chair capacity</h2>
        <div class="stat"><div class="value" style="margin:0"><?= $capacity ?>%</div></div>
        <div class="meter"><span style="width:<?= $capacity ?>%"></span></div>
        <p class="muted small"><?= max(0, round(($openMinutes - $bookedMinutes) / 60, 1)) ?> hours remain · open <?= e(fmt_time(config('clinic.opens'))) ?>–<?= e(fmt_time(config('clinic.closes'))) ?></p>
      </section>
    <?php endif; ?>

    <section class="card">
      <h2>Waitlist</h2>
      <?php if (!$waitlist): ?><p class="muted small">No one is waiting for a slot.</p><?php endif; ?>
      <ul class="kv" style="margin-bottom:16px">
        <?php foreach ($waitlist as $w): ?>
          <li class="row">
            <span class="spacer"><?= e($w['full_name']) ?> · <?= e($w['procedure_name']) ?></span>
            <a class="btn btn-sm" href="<?= url('appointments/form.php') ?>?<?= e(http_build_query(['patient_id' => $w['patient_id'], 'procedure' => $w['procedure_name'], 'waitlist_id' => $w['id'], 'date' => $date])) ?>">Fill open slot</a>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="waitlist_remove"><input type="hidden" name="id" value="<?= $w['id'] ?>"><button class="link-btn" title="Remove" aria-label="Remove <?= e($w['full_name']) ?> from waitlist">✕</button></form>
          </li>
        <?php endforeach; ?>
      </ul>
      <button class="btn btn-sm" data-open="#waitlist-dialog">Add to waitlist</button>
    </section>

    <section class="card">
      <h2>Status summary</h2>
      <ul class="kv">
        <li><?= (int) ($counts['confirmed'] ?? 0) ?> Confirmed · <?= (int) ($counts['pending'] ?? 0) ?> Pending</li>
        <li><?= (int) ($counts['arrived'] ?? 0) + (int) ($counts['in_treatment'] ?? 0) ?> Arrived / in treatment · <?= (int) ($counts['completed'] ?? 0) ?> Completed</li>
        <li><?= (int) ($counts['cancelled'] ?? 0) ?> Cancelled · <?= (int) ($counts['no_show'] ?? 0) ?> No-show</li>
        <li class="muted small">Reminders go out at <?= e(fmt_time(config('reminders.send_time'))) ?>, one day before.</li>
      </ul>
      <?php if (can('notices.manage')): ?>
        <p style="margin-top:16px"><button class="btn btn-sm" data-open="#notice-dialog">Post a notice</button></p>
      <?php endif; ?>
    </section>
  </div>
</div>

<dialog id="waitlist-dialog">
  <form class="dialog-body" method="post">
    <div class="dialog-head"><h2>Add to waitlist</h2><button type="button" class="close" aria-label="Close">×</button></div>
    <?= csrf_field() ?><input type="hidden" name="action" value="waitlist_add">
    <div class="field"><label for="wl-p">Patient</label>
      <select id="wl-p" name="patient_id" required><option value="">Choose patient…</option>
        <?php foreach (patient_options() as $p): ?><option value="<?= $p['id'] ?>"><?= e($p['full_name']) ?></option><?php endforeach; ?>
      </select></div>
    <div class="field"><label for="wl-proc">Procedure</label><input type="text" id="wl-proc" name="procedure_name" maxlength="120" required placeholder="e.g. Cleaning"></div>
    <div class="field"><label for="wl-n">Notes</label><input type="text" id="wl-n" name="notes" maxlength="255" placeholder="Preferred days or times"></div>
    <div><button class="btn btn-primary" type="submit">Add</button></div>
  </form>
</dialog>

<?php if (can('notices.manage')): ?>
<dialog id="notice-dialog">
  <form class="dialog-body" method="post">
    <div class="dialog-head"><h2>Post a clinic notice</h2><button type="button" class="close" aria-label="Close">×</button></div>
    <?= csrf_field() ?><input type="hidden" name="action" value="notice_add">
    <div class="field"><label for="n-m">Message</label><input type="text" id="n-m" name="message" maxlength="255" required placeholder="Heavy rain expected after 3 PM; lab delivery may be delayed."></div>
    <div class="row">
      <div class="field spacer"><label for="n-s">From</label><input type="date" id="n-s" name="starts_on" value="<?= e($date) ?>" required></div>
      <div class="field spacer"><label for="n-e">Until</label><input type="date" id="n-e" name="ends_on" value="<?= e($date) ?>"></div>
    </div>
    <div><button class="btn btn-primary" type="submit">Post notice</button></div>
  </form>
</dialog>
<?php endif; ?>
<?php endif; ?>
<?php layout_end();