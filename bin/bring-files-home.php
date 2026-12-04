<?php
// Moves every file out of object storage (S3 buckets) into the built-in folder on this server,
// for running the site without a bucket. Encrypted objects are decrypted on the way down.
//   php bin/bring-files-home.php                   do it; the copies in the bucket are kept
//   php bin/bring-files-home.php --dry-run         only report what would move
//   php bin/bring-files-home.php --delete-remote   also delete each object once its local copy is verified
// New uploads are switched to the built-in folder first, so nothing is sent back to a bucket.
// Files in the built-in folder are not encrypted by the site: use an encrypted disk if that matters.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__) . '/src/lib.php';
require dirname(__DIR__) . '/src/s3.php';
require dirname(__DIR__) . '/src/storage.php';
set_time_limit(0);
$dry = in_array('--dry-run', $argv, true);
$del = in_array('--delete-remote', $argv, true);

$rows = q("SELECT f.* FROM files f JOIN storage_backends b ON b.id = f.backend_id WHERE b.type = 's3' ORDER BY f.id")->fetchAll();
$waiting = (int)q('SELECT COUNT(*) FROM files WHERE ship_to IS NOT NULL')->fetchColumn();
$total = 0; foreach ($rows as $f) $total += (int)$f['size'];
$dir = rtrim((string)cfg('storage_dir'), '/');
$free = @disk_free_space($dir);
echo count($rows) . ' file(s), ' . fmt_bytes($total) . ', to bring into ' . $dir . ($free !== false ? ' (' . fmt_bytes((int)$free) . ' free)' : '') . ".\n";
if ($waiting) echo "$waiting file(s) waiting to be sent to a bucket will stay in the built-in folder instead.\n";
if ($free !== false && $total > $free) { echo "Not enough free disk space. Nothing was changed.\n"; exit(1); }
if ($dry) { echo "Dry run: nothing was changed.\n"; exit(0); }

q('UPDATE storage_backends SET is_default = 0');
q('UPDATE files SET ship_to = NULL, ship_error = NULL WHERE ship_to IS NOT NULL');
echo "New uploads now go to the built-in folder.\n";

$ok = 0; $bad = 0;
foreach ($rows as $f) {
    $dest = storage_path((int)$f['user_id'], $f['storage_key']);
    $part = $dest . '.part';
    try {
        $b = backend((int)$f['backend_id']);
        if (!$b) throw new RuntimeException('its storage location no longer exists');
        if (!is_dir(dirname($dest)) && !mkdir(dirname($dest), 0750, true) && !is_dir(dirname($dest))) throw new RuntimeException('the built-in folder is not writable');
        $conn = file_conn($b, $f);
        $fh = fopen($part, 'wb');
        if (!$fh) throw new RuntimeException('the built-in folder is not writable');
        try {
            s3_get($conn, object_key($f), function ($chunk) use ($fh) {
                if (fwrite($fh, $chunk) !== strlen($chunk)) throw new RuntimeException('the disk is full or not writable');
            });
        } finally { fclose($fh); }
        clearstatcache(true, $part);
        if (filesize($part) !== (int)$f['size']) throw new RuntimeException('downloaded ' . filesize($part) . ' bytes, expected ' . $f['size']);
        if (!rename($part, $dest)) throw new RuntimeException('could not put the file in place');
        q('UPDATE files SET backend_id = NULL, encrypted = 0, ship_to = NULL, ship_error = NULL WHERE id = ?', [$f['id']]);
        if ($del) {
            try { s3_delete($conn, object_key($f)); }
            catch (Throwable $e) { echo "  note: file {$f['id']} is home, but its copy in {$b['name']} was not deleted: " . $e->getMessage() . "\n"; }
        }
        $ok++; echo "  brought home file {$f['id']} ({$f['name']}, " . fmt_bytes((int)$f['size']) . ")\n";
    } catch (Throwable $e) {
        @unlink($part);
        $bad++; echo "  FAILED file {$f['id']} ({$f['name']}): " . $e->getMessage() . "\n";
    }
}
echo "$ok moved, $bad failed." . ($bad ? " Failed files are still in their bucket; run this again to retry.\n" : "\n");
if (!$bad && $rows) echo $del ? "The bucket copies were deleted. The storage location can now be removed in Admin > Storage.\n"
                              : "The bucket still holds its copies. Once you have checked a download, remove the location in Admin > Storage.\n";
exit($bad ? 1 : 0);
