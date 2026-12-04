<?php
// Database backups: the Settings download, plus an automatic copy saved once a quarter.

const BACKUP_DIR = APP_ROOT . '/storage/backups';
const BACKUP_KEEP = 8; // automatic backups kept (two years of quarters)

/** "2026-Q4" for the quarter $when falls in (default: now). */
function backup_quarter(?int $when = null): string
{
    $when ??= time();
    return date('Y', $when) . '-Q' . (int) ceil((int) date('n', $when) / 3);
}

/** First day of the current quarter, as Y-m-d. */
function backup_quarter_start(): string
{
    $q = (int) ceil((int) date('n') / 3);
    return date('Y') . '-' . str_pad((string) (($q - 1) * 3 + 1), 2, '0', STR_PAD_LEFT) . '-01';
}

/** Writes a plain SQL dump of every table to $out (a stream such as php://output or a file). */
function write_backup($out): void
{
    $pdo = db();
    fwrite($out, "-- WellDent+ backup of `" . config('db.name') . "` taken " . date('Y-m-d H:i:s') . "\n");
    fwrite($out, "-- Restore: create/select the database in phpMyAdmin, then Import this file.\n\n");
    fwrite($out, "SET FOREIGN_KEY_CHECKS = 0;\nSET NAMES utf8mb4;\n\n");
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $create = $pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1];
        fwrite($out, "DROP TABLE IF EXISTS `$table`;\n$create;\n\n");
        $rows = $pdo->query("SELECT * FROM `$table`");
        while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
            $vals = array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), $row);
            fwrite($out, "INSERT INTO `$table` (`" . implode('`, `', array_keys($row)) . '`) VALUES (' . implode(', ', $vals) . ");\n");
        }
        fwrite($out, "\n");
    }
    fwrite($out, "SET FOREIGN_KEY_CHECKS = 1;\n");
}

/** The automatic backups on this computer, newest first: [file name => [size, modified time]]. */
function auto_backups(): array
{
    $files = glob(BACKUP_DIR . '/welldent-*-Q[1-4].sql') ?: [];
    rsort($files);
    $list = [];
    foreach ($files as $f) $list[basename($f)] = [filesize($f), filemtime($f)];
    return $list;
}

/** True when this quarter's automatic backup hasn't been saved yet. */
function auto_backup_due(): bool
{
    return !is_file(BACKUP_DIR . '/welldent-' . backup_quarter() . '.sql');
}

/**
 * Saves this quarter's automatic backup if it isn't there yet, and removes the oldest beyond
 * BACKUP_KEEP. Run after the page has been sent (finish_response()). Returns an error or null.
 */
function run_auto_backup(): ?string
{
    if (!auto_backup_due()) return null;
    if (!is_dir(BACKUP_DIR) && !@mkdir(BACKUP_DIR, 0770, true)) return 'Could not create storage/backups.';
    $lock = @fopen(BACKUP_DIR . '/.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return null; // another page is already saving it
    try {
        if (!auto_backup_due()) return null;
        $final = BACKUP_DIR . '/welldent-' . backup_quarter() . '.sql';
        $tmp = $final . '.part';
        $out = @fopen($tmp, 'wb');
        if (!$out) return 'Could not write the backup file.';
        try {
            write_backup($out);
        } finally {
            fclose($out);
        }
        if (!@rename($tmp, $final)) {
            @unlink($tmp);
            return 'Could not save the backup file.';
        }
        log_activity('backup_saved', null, null, 'Automatic quarterly backup ' . basename($final));
        foreach (array_slice(array_keys(auto_backups()), BACKUP_KEEP) as $old) @unlink(BACKUP_DIR . '/' . $old);
        return null;
    } catch (Throwable $e) {
        @unlink($tmp ?? '');
        error_log('Automatic backup failed: ' . $e->getMessage());
        return 'The automatic backup failed.';
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * True when this quarter has no backup yet: neither the automatic one was saved nor one was
 * downloaded. The reminder then shows until a backup is made, and comes back next quarter.
 */
function backup_reminder_due(): bool
{
    return auto_backup_due()
        && !q_val("SELECT 1 FROM activity_log WHERE action = 'backup_downloaded' AND created_at >= ? LIMIT 1", [backup_quarter_start()]);
}
