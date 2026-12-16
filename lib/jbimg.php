<?php
/**
 * Genome-browser pictures drawn by jb2export (@jbrowse/img), through the moop-jbimg service.
 *
 * PHP never runs jb2export itself: it needs executable memory (JBrowse 4.3 decodes bigWig,
 * bgzip and BAM with WebAssembly), which SELinux denies php-fpm, and --jitless turns WebAssembly
 * off. So a request is dropped into this site's queue ({cache_path}/jbimg-queue/) and a sandboxed
 * systemd service draws it (scripts/jbimg_worker.mjs -- protocol in its header; installed by
 * scripts/install_jbrowse_cli.sh). One picture at a time, host-wide; a normal one takes 3-5 s.
 *
 * Plan: docs/plans/GENE_PAGE_TRACK_IMAGE_PLAN_2026-12-03.md.
 */

require_once __DIR__ . '/cache_paths.php';

/** At most this many requests waiting per site; beyond it, "busy" (queues must never pile up). */
const MOOP_JBIMG_MAX_PENDING = 6;

/** Host config the installer writes: which queues the service watches. */
const MOOP_JBIMG_SITES_FILE = '/etc/moop-jbimg.json';

/** This site's queue. $cache_root: for callers without ConfigManager (setup-check.php). */
function moop_jbimg_queue_dir(?string $cache_root = null): string
{
    return rtrim($cache_root ?? moop_cache_root(), '/') . '/jbimg-queue';
}

/**
 * Is the service set up to watch THIS site's queue?
 * @return array{ok: bool, why: string}
 */
function moop_jbimg_service_status(?string $queue = null): array
{
    $sites = @file_get_contents(MOOP_JBIMG_SITES_FILE);
    if ($sites === false) {
        return ['ok' => false, 'why' => 'not installed (' . MOOP_JBIMG_SITES_FILE . ' missing)'];
    }
    $conf  = json_decode($sites, true);
    $queue = $queue ?? moop_jbimg_queue_dir();
    foreach (($conf['queues'] ?? []) as $q) {
        if (($q['queue'] ?? '') === $queue) {
            return is_dir($queue)
                ? ['ok' => true, 'why' => '']
                : ['ok' => false, 'why' => "queue directory $queue missing"];
        }
    }
    return ['ok' => false, 'why' => "this site's queue ($queue) is not in " . MOOP_JBIMG_SITES_FILE
        . ' -- rerun the installer, which lists every site on the host'];
}

/**
 * Draw one picture. Blocks up to $wait seconds.
 *
 * @param array $req  ['assembly' => name in config, 'loc' => 'chr:1-2', 'width' => px,
 *                     'format' => 'svg'|'png', 'config' => JBrowse config, 'session' => session]
 * @param string|null $dir  the queue (default: this site's)
 * @return array{ok: bool, data?: string, error?: string, busy?: bool, ms?: int}
 */
function moop_jbimg_render(array $req, int $wait = 30, ?string $dir = null): array
{
    $dir    = $dir ?? moop_jbimg_queue_dir();
    $status = moop_jbimg_service_status($dir);
    if (!$status['ok']) {
        return ['ok' => false, 'error' => 'Picture service ' . $status['why']];
    }

    $pending = glob("$dir/*.req") ?: [];
    if (count($pending) >= MOOP_JBIMG_MAX_PENDING) {
        return ['ok' => false, 'busy' => true, 'error' => 'Busy drawing other pictures; try again in a moment.'];
    }

    $format = ($req['format'] ?? 'svg') === 'png' ? 'png' : 'svg';
    $id     = bin2hex(random_bytes(16));
    $file   = "$dir/$id.req";
    // The request holds signed track URLs: group-only, never world-readable.
    $old = umask(0007);
    $okw = file_put_contents("$file.part", json_encode($req, JSON_UNESCAPED_SLASHES)) !== false
        && rename("$file.part", $file);
    umask($old);
    if (!$okw) {
        @unlink("$file.part");
        return ['ok' => false, 'error' => "Could not write to the picture queue ($dir)"];
    }

    $result_file = "$dir/$id.done";
    $deadline    = microtime(true) + $wait;
    while (microtime(true) < $deadline) {
        clearstatcache(true, $result_file);
        if (is_file($result_file)) {
            $result = json_decode((string)file_get_contents($result_file), true) ?: ['ok' => false, 'error' => 'unreadable result'];
            $out = "$dir/$id.out.$format";
            if (!empty($result['ok'])) {
                $result['data'] = (string)@file_get_contents($out);
            }
            @unlink($out);
            @unlink($result_file);
            return $result;
        }
        usleep(150000);
    }
    // Withdraw it if the worker has not claimed it yet; otherwise the worker's sweep tidies up.
    @unlink($file);
    return ['ok' => false, 'busy' => true, 'error' => "No picture after $wait s; the service may be busy or stopped."];
}
