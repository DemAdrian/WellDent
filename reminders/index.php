<?php
require dirname(__DIR__) . '/includes/bootstrap.php';
require_login();

$tab = in_array(input('tab'), ['scheduled', 'sent', 'failed', 'all'], true) ? input('tab') : 'scheduled';

if (is_post()) {
    verify_csrf();
    $action = input('action');
    if ($action === 'run') {
        [$sent, $failed, $skipped] = process_due_reminders();
        log_activity('reminders_run', null, null, "$sent sent, $failed failed, $skipped skipped (appointment passed)");
        // Clicked again before the page reloaded: one message with the totals, not one per click.
        $run = $_SESSION['reminder_run'] ?? [0, 0, 0];
        [$sent, $failed, $skipped] = $_SESSION['reminder_run'] = [$run[0] + $sent, $run[1] + $failed, $run[2] + $skipped];
        unset($_SESSION['flash']['reminder_run']);
        flash($failed ? 'error' : 'success', "$sent reminder(s) sent"
            . ($failed ? ", $failed failed. See the Failed tab." : '.')
            . ($skipped ? " $skipped were cancelled because their appointment had already passed." : ''), 'reminder_run');
    } elseif ($action === 'send_now' || $action === 'retry') {
        $rid = (int) input('id');
        q("UPDATE reminders SET status = 'scheduled', send_at = NOW() WHERE id = ? AND status IN ('scheduled','failed')", [$rid]);
        [$sent, , $skipped] = process_due_reminders($rid);
        if ($skipped) {
            flash('error', 'Not sent: that appointment has already passed, so the reminder was cancelled.');
        } else {
            flash($sent ? 'success' : 'error', $sent ? 'Reminder sent.' : 'Sending failed. See the error on the Failed tab.');
        }
    } elseif ($action === 'cancel') {
        q("UPDATE reminders SET status = 'cancelled' WHERE id = ? AND status IN ('scheduled','failed')", [(int) input('id')]);
        flash('success', 'Reminder cancelled.');
    } elseif ($action === 'create') {
        $patient = q_row('SELECT * FROM patients WHERE id = ?', [(int) input('patient_id')]);
        $recipient = $patient && filter_var((string) $patient['email'], FILTER_VALIDATE_EMAIL) ? $patient['email'] : null;
        $sendAt = str_replace('T', ' ', input('send_at'));
        if (!$patient || !$recipient) {
            flash('error', 'That patient has no email address on file.');
        } elseif (input('message') === '' || strtotime($sendAt) === false) {
            flash('error', 'Enter a message and a send time.');
        } elseif (mb_strlen(input('message')) > 2000) {
            flash('error', 'Keep the message to 2,000 characters or less.');
        } else {
            q('INSERT INTO reminders (patient_id, recipient, message, send_at) VALUES (?, ?, ?, ?)',
                [$patient['id'], $recipient, input('message'), date('Y-m-d H:i:s', strtotime($sendAt))]);
            flash('success', 'Reminder scheduled.');
        }
    }
    redirect(url('reminders/') . '?tab=' . $tab . ((int) ($_GET['page'] ?? 0) > 1 ? '&page=' . (int) $_GET['page'] : ''));
}

$where = $tab === 'all' ? '' : 'WHERE r.status = ?';
$whereParams = $tab === 'all' ? [] : [$tab];
$perPage = 10;
$total = (int) q_val("SELECT COUNT(*) FROM reminders r JOIN patients p ON p.id = r.patient_id $where", $whereParams);
$pages = max(1, (int) ceil($total / $perPage));
$page = min(max(1, (int) input('page', '1')), $pages);
$reminders = q_all("SELECT r.*, p.full_name, a.starts_at FROM reminders r JOIN patients p ON p.id = r.patient_id
    LEFT JOIN appointments a ON a.id = r.appointment_id $where
    ORDER BY " . ($tab === 'scheduled' ? 'r.send_at ASC, r.id ASC' : 'r.send_at DESC, r.id DESC') . " LIMIT $perPage OFFSET " . (($page - 1) * $perPage), $whereParams);
$counts = array_column(q_all('SELECT status, COUNT(*) AS n FROM reminders GROUP BY status'), 'n', 'status');
$due = (int) q_val("SELECT COUNT(*) FROM reminders WHERE status = 'scheduled' AND send_at <= NOW()");

layout_start('Reminders', 'reminders', [
    'subtitle' => 'Automatic email reminders, sent ' . fmt_time(config('reminders.send_time')) . ' the day before each appointment',
    'action'   => '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="run"><button class="btn btn-primary" type="submit">Send due now' . ($due ? " ($due)" : '') . '</button></form>',
]);
?>
<?php if (!email_enabled()): ?>
  <div class="banner"><p><b>Test mode:</b> email reminders are written to <code>storage/outbox.log</code> instead of being sent. Set up email in <code>config/config.local.php</code> to send for real.</p></div>
<?php endif; ?>

<div class="toolbar">
  <nav class="tabs" style="margin:0">
    <?php foreach (['scheduled' => 'Scheduled', 'sent' => 'Sent', 'failed' => 'Failed', 'all' => 'All'] as $k => $lbl): ?>
      <a href="<?= url('reminders/') ?>?tab=<?= $k ?>" class="<?= $tab === $k ? 'active' : '' ?>"><?= $lbl ?><?= $k !== 'all' && !empty($counts[$k]) ? ' (' . (int) $counts[$k] . ')' : '' ?></a>
    <?php endforeach; ?>
  </nav>
  <button class="btn" data-open="#reminder-dialog">+ Custom reminder</button>
</div>

<section class="card">
  <div class="table-wrap"><table class="table-cards">
    <thead><tr><th>Send at</th><th>Patient</th><th>Message</th><th>Status</th><th></th></tr></thead>
    <tbody>
      <?php foreach ($reminders as $r): ?>
        <tr>
          <td data-label="Send at" style="white-space:nowrap"><?= e(fmt_date($r['send_at'], 'M j, g:i A')) ?></td>
          <td data-label="Patient"><a href="<?= url('patients/view.php') ?>?id=<?= $r['patient_id'] ?>"><?= e($r['full_name']) ?></a><br><small class="muted"><?= e($r['recipient']) ?></small></td>
          <td class="small" data-label="Message" style="max-width:420px"><?= e($r['message']) ?><?= $r['error'] ? '<br><span class="amount-due">' . e($r['error']) . '</span>' : '' ?></td>
          <td data-label="Status"><?= pill($r['status']) ?></td>
          <td class="num" style="white-space:nowrap">
            <?php if (in_array($r['status'], ['scheduled', 'failed'], true)): ?>
              <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $r['id'] ?>"><button class="link-btn" name="action" value="<?= $r['status'] === 'failed' ? 'retry' : 'send_now' ?>"><?= $r['status'] === 'failed' ? 'Retry' : 'Send now' ?></button></form> ·
              <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $r['id'] ?>"><button class="link-btn" name="action" value="cancel">Cancel</button></form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$reminders): ?><tr><td colspan="5" class="empty">No <?= $tab === 'all' ? '' : $tab ?> reminders.</td></tr><?php endif; ?>
    </tbody>
  </table></div>
  <?php if ($pages > 1): ?>
    <div class="pager-bar">
      <span class="muted small"><?= $total ?> reminders · page <?= $page ?> of <?= $pages ?></span>
      <?= pager($page, $pages, fn($n) => url('reminders/') . '?tab=' . $tab . ($n > 1 ? '&page=' . $n : ''), 'Reminder pages') ?>
    </div>
  <?php endif; ?>
</section>

<dialog id="reminder-dialog">
  <form class="dialog-body" method="post">
    <div class="dialog-head"><h2>Custom reminder</h2><button type="button" class="close" aria-label="Close">×</button></div>
    <?= csrf_field() ?><input type="hidden" name="action" value="create">
    <div class="field"><label for="r-p">Patient</label>
      <select id="r-p" name="patient_id" required><option value="">Choose patient…</option>
        <?php foreach (patient_options() as $p): ?><option value="<?= $p['id'] ?>"><?= e($p['full_name']) ?></option><?php endforeach; ?>
      </select></div>
    <div class="field"><label for="r-t">Send at</label><input type="datetime-local" id="r-t" name="send_at" value="<?= date('Y-m-d\TH:i') ?>" required></div>
    <div class="field"><label for="r-m">Email message</label><textarea id="r-m" name="message" maxlength="2000" required placeholder="Hi! Your recall cleaning is due. Call us to book."></textarea></div>
    <div><button class="btn btn-primary" type="submit">Schedule</button></div>
  </form>
</dialog>
<?php layout_end();
