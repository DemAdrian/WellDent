<?php
// Website appointment requests: the dashboard bell loads this list and posts actions here.
require dirname(__DIR__) . '/includes/bootstrap.php';
$user = require_login();

$back = input('back');
if (!is_string($back) || !str_starts_with($back, url()) || str_contains($back, "\n")) {
    $back = url();
}

if (is_post()) {
    verify_csrf();
    $id = (int) input('id');
    $action = input('action');
    if ($action === 'open') {
        mark_web_request_opened($id);
        header('Content-Type: application/json');
        exit(json_encode(['unread' => web_requests_unread()]));
    }
    if ($action === 'approve') {
        [$ok, $message] = approve_web_request($id, $user);
        flash($ok ? 'success' : 'error', $ok ? $message : 'Not approved: ' . $message . ' Use “Book another time” to pick a different slot.');
    } elseif ($action === 'dismiss') {
        dismiss_web_request($id, $user);
        log_activity('web_request_dismissed', null, null, '#' . $id);
        flash('success', 'Request dismissed.');
    }
    redirect($back);
}

$error = sync_web_requests(input('refresh') === '1');
$requests = web_requests_list();

$ago = function (?string $when): string {
    if (!$when) return '';
    $s = max(0, time() - strtotime($when));
    if ($s < 60) return 'just now';
    if ($s < 3600) return floor($s / 60) . 'm ago';
    if ($s < 86400) return floor($s / 3600) . 'h ago';
    if ($s < 7 * 86400) return floor($s / 86400) . 'd ago';
    return date('M j', strtotime($when));
};

ob_start();
?>
<?php if ($error && web_requests_connected()): ?>
  <p class="inbox-note inbox-note-error"><?= e($error) ?></p>
<?php elseif (!web_requests_connected()): ?>
  <p class="inbox-note">Not connected to the website yet. Add the Supabase secret key to <code>config/config.local.php</code> to start receiving requests.</p>
<?php endif; ?>
<?php if (!$requests): ?>
  <p class="inbox-empty">No requests from the website yet.</p>
<?php else: ?>
  <ul class="inbox-list">
    <?php foreach ($requests as $r):
        $unread = $r['status'] !== 'dismissed' && !$r['opened_at'];
        $tag = $r['status'] === 'dismissed' ? 'Dismissed'
            : ($r['status'] === 'new' ? null
            : (!$r['appointment_id'] ? ($r['auto_note'] ? null : 'Awaiting info')
            : ($r['auto_approved'] ? 'Auto-booked' : ($r['info_imported_at'] ? 'Info received' : 'Approved'))));
        $when = $r['preferred_start'] ? date('D, M j · g:i A', strtotime($r['preferred_start'])) : 'No time given';
        $past = $r['preferred_start'] && strtotime($r['preferred_start']) < time(); ?>
      <li class="inbox-item<?= $unread ? ' is-unread' : '' ?> is-<?= e($r['status']) ?>" data-id="<?= (int) $r['id'] ?>">
        <button type="button" class="inbox-row" aria-expanded="false">
          <span class="inbox-dot" aria-hidden="true"></span>
          <span class="inbox-main">
            <strong><?= e($r['full_name']) ?></strong>
            <span><?= e($r['service'] ?: 'Appointment request') ?> · <?= e($when) ?></span>
          </span>
          <span class="inbox-side">
            <span class="inbox-time"><?= e($ago($r['submitted_at'] ?: $r['received_at'])) ?></span>
            <?php if ($tag): ?><?= pill($r['status'] === 'dismissed' ? 'cancelled' : 'confirmed', $tag) ?><?php elseif ($r['auto_note']): ?><?= pill('pending', 'Needs review') ?><?php endif; ?>
            <?php if ($unread): ?><span class="sr-only">Unread</span><?php endif; ?>
          </span>
        </button>
        <div class="inbox-body" hidden>
          <?php if ($r['status'] !== 'dismissed' && $r['auto_note']): ?>
            <p class="inbox-note"><?= e($r['auto_note']) ?><?= $r['status'] === 'approved' ? ' Book them from New appointment.' : '' ?></p>
          <?php elseif ($r['status'] === 'approved' && !$r['appointment_id']): ?>
            <p class="inbox-note inbox-note-ok">Approved and confirmed by email. Waiting for the patient’s information: the appointment is booked automatically when it arrives.</p>
          <?php elseif ($r['status'] === 'approved'): ?>
            <p class="inbox-note inbox-note-ok"><?= $r['auto_approved'] ? 'Patient information received, so the appointment was booked automatically.' : 'Approved and booked.' ?>
              <?= $r['info_imported_at'] ? ' Information received ' . e(date('M j, g:i A', strtotime($r['info_imported_at']))) . '.' : ' Waiting for the patient to send their information.' ?></p>
          <?php endif; ?>
          <dl class="inbox-details">
            <dt>Requested time</dt><dd><?= e($when) ?><?= $past && $r['status'] === 'new' ? ' <span class="amount-due">(already passed)</span>' : '' ?></dd>
            <?php if ($r['phone']): ?><dt>Phone</dt><dd><a href="tel:<?= e($r['phone']) ?>"><?= e($r['phone']) ?></a></dd><?php endif; ?>
            <?php if ($r['email']): ?><dt>Email</dt><dd><?= e($r['email']) ?></dd><?php endif; ?>
            <?php if ($r['notes']): ?><dt>Notes</dt><dd><?= nl2br(e($r['notes'])) ?></dd><?php endif; ?>
            <dt>Reference</dt><dd><?= e(web_request_ref($r)) ?></dd>
            <?php if ($r['status'] === 'approved' && $r['appointment_id']): ?>
              <dt>Booked</dt><dd><a href="<?= url('appointments/form.php') ?>?id=<?= (int) $r['appointment_id'] ?>"><?= $r['booked_at'] ? e(date('M j, g:i A', strtotime($r['booked_at']))) : 'Open appointment' ?></a></dd>
              <?php if ($r['patient_id']): ?><dt>Patient</dt><dd><a href="<?= url('patients/view.php') ?>?id=<?= (int) $r['patient_id'] ?>&amp;tab=info">Open patient record</a></dd><?php endif; ?>
            <?php endif; ?>
          </dl>
          <?php if ($r['status'] === 'new'): ?>
            <div class="inbox-actions">
              <?php if ($r['preferred_start'] && !$past): ?>
                <form method="post" action="<?= url('web-requests/') ?>" data-confirm="Approve <?= e($r['full_name']) ?> for <?= e($when) ?> and email them the patient information form? The appointment is booked when they send it.">
                  <?= csrf_field() ?><input type="hidden" name="action" value="approve"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><input type="hidden" name="back" value="" data-back>
                  <button class="btn btn-sm btn-primary" type="submit">Approve</button>
                </form>
              <?php endif; ?>
              <a class="btn btn-sm" href="<?= url('appointments/form.php') ?>?<?= e(http_build_query(array_filter([
                  'date' => $r['preferred_start'] ? substr($r['preferred_start'], 0, 10) : null,
                  'procedure' => $r['service'],
              ]))) ?>">Book another time</a>
              <form method="post" action="<?= url('web-requests/') ?>" data-confirm="Dismiss this request from <?= e($r['full_name']) ?>? They won’t be emailed.">
                <?= csrf_field() ?><input type="hidden" name="action" value="dismiss"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><input type="hidden" name="back" value="" data-back>
                <button class="link-btn" type="submit">Dismiss</button>
              </form>
            </div>
          <?php endif; ?>
        </div>
      </li>
    <?php endforeach; ?>
  </ul>
<?php endif; ?>
<?php
$html = ob_get_clean();
header('Content-Type: application/json');
header('Cache-Control: no-store');
echo json_encode(['unread' => web_requests_unread(), 'html' => $html, 'error' => $error]);
