<?php
/**
 * SYSTEM MONITOR - Content File. Controller: admin/system_monitor.php.
 *
 * Variables: $range ('24h'|'7d'), $age, $collector_ok, $sync, $tiles, $now, $traffic, $pages,
 *            $max_children, $ranges, $heavy, $cap, $recs, $flash, $usage, $visitors, $people_daily, $unused,
 *            $days_covered, $site
 * Charts are drawn by js/system-monitor.js from window.MOOP_MONITOR.series; every chart has the
 * same numbers in the data table below it, so nothing is hover-only.
 */
$h = fn($s) => htmlspecialchars((string) $s);
require __DIR__ . '/system_monitor_help.php';   // $sysmon_guide, $sysmon_i()
$level_icon = ['good' => 'check-circle', 'warning' => 'exclamation-triangle', 'critical' => 'times-circle', 'unknown' => 'question-circle'];
$level_word = ['good' => 'OK', 'warning' => 'Watch', 'critical' => 'High', 'unknown' => 'Unknown'];
$span = ['24h' => 'last 24 hours', '7d' => 'last 7 days', '30d' => 'last 30 days'][$range];
$per  = ['24h' => 'minute', '7d' => 'hour', '30d' => 'day'][$range];
$pct = fn($n, $total) => $total > 0 ? round(100 * $n / $total) . '%' : '—';
// Row labels. What each one includes is spelled out in the guide (system_monitor_help.php) — keep both in step.
$ua_words = ['browser' => 'Web browsers', 'search' => 'Search engines', 'ai' => 'AI crawlers', 'script' => 'Scripts & automated tools',
             'other' => 'Unrecognized programs', 'none' => 'Did not say what it is'];
$origin_words = moop_monitor_origin_words();
$cls_words = ['page' => 'Pages', 'api' => 'AJAX / API', 'jbrowse' => 'Genome browser', 'heavy' => 'Exports, downloads, BLAST',
              'static' => 'Static files (CSS, JS, images)'];
?>

<div class="container-fluid px-4 mt-4 sysmon">

  <div class="d-flex flex-wrap align-items-center gap-3">
    <?= page_title('System Monitor', 'fa fa-chart-line') ?>
    <?= help_modal_trigger('sysmon-guide', 'How this page works') ?>
  </div>
  <p class="text-muted mb-3">
    Who is using the site and what they look for, what keeps bots out, and how the server is coping.
    <?php if ($collector_ok): ?>
      Last sample <?= (int) $age ?> s ago.
    <?php endif; ?>
  </p>

  <?php if (!empty($monitor_elsewhere)): ?>
    <div class="alert alert-info">
      <i class="fa fa-info-circle me-1"></i>
      This server&rsquo;s System Monitor runs from another MOOP site on the same server:
      <code><?= htmlspecialchars($monitor_elsewhere) ?></code>. It watches the whole server, so open
      that site&rsquo;s System Monitor for CPU, memory and traffic. There is one per server; nothing to install here.
    </div>
  <?php elseif (!$collector_ok): ?>
    <div class="alert alert-warning">
      <i class="fa fa-exclamation-triangle me-1"></i>
      <?php if ($age === null): ?>
        The collector has not written any data yet. It is installed with this (README Quick Start step 7):
        <?= adm_command('sudo ' . ConfigManager::getInstance()->getPath('site_path') . '/scripts/install_monitor.sh') ?>
      <?php else: ?>
        The collector's last sample is <?= (int) floor($age / 60) ?> minutes old — its timer is not running.
        Figures below are from then. Check the timer with:
        <?= adm_command('systemctl status moop-monitor.timer') ?>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <!-- One filter row, above everything it scopes (the view is kept) -->
  <div class="sysmon-filters mb-3" role="group" aria-label="Time range">
    <a class="btn btn-sm <?= $range === '24h' ? 'btn-primary' : 'btn-outline-primary' ?>" href="?view=<?= $h($view) ?>&amp;range=24h">Last 24 hours</a>
    <a class="btn btn-sm <?= $range === '7d' ? 'btn-primary' : 'btn-outline-primary' ?>" href="?view=<?= $h($view) ?>&amp;range=7d">Last 7 days</a>
    <a class="btn btn-sm <?= $range === '30d' ? 'btn-primary' : 'btn-outline-primary' ?>" href="?view=<?= $h($view) ?>&amp;range=30d">Last 30 days</a>
    <span class="dropdown ms-2">
      <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
        <i class="fa fa-file-arrow-down me-1"></i>Reports
      </button>
      <ul class="dropdown-menu">
        <li><h6 class="dropdown-header">For the time range chosen here</h6></li>
        <li><a class="dropdown-item" href="?report=it&amp;range=<?= $h($range) ?>" target="_blank" rel="noopener">Server report — for IT
          <div class="small text-muted">Load, capacity, what was refused, busiest addresses, security</div></a></li>
        <li><a class="dropdown-item" href="?report=usage&amp;range=<?= $h($range) ?>" target="_blank" rel="noopener">Usage report — to share
          <div class="small text-muted">How many people, where, what they used and looked for. No addresses or names</div></a></li>
        <li><hr class="dropdown-divider"></li>
        <li><a class="dropdown-item small" href="?report=it&amp;range=<?= $h($range) ?>&amp;download=1">Download server report (.html)</a></li>
        <li><a class="dropdown-item small" href="?report=usage&amp;range=<?= $h($range) ?>&amp;download=1">Download usage report (.html)</a></li>
      </ul>
    </span>
    <?php if ($range === '30d' && $days_covered !== null && $days_covered < 30): ?>
      <span class="small text-muted align-self-center">Page and visitor figures cover <?= (int) $days_covered ?> day(s) so far — the log started 2026-10-28.</span>
    <?php endif; ?>
  </div>


  <?php if (($pages['skipped'] ?? 0) > 0): ?>
    <div class="alert alert-warning small">
      <i class="fa fa-exclamation-triangle me-1" aria-hidden="true"></i>
      The request log hit its safety limit in this window (a day's log over <?= MOOP_METRICS_DAILY_CAP_MB ?> MB, or the disk
      under <?= MOOP_METRICS_MIN_FREE_PCT ?>% free): <?= number_format($pages['skipped']) ?> ordinary fast requests were counted but
      not logged, so page and usage figures below are incomplete. Slow and failed requests were all kept. Usually a crawler —
      see Busiest addresses.
    </div>
  <?php endif; ?>

  <?php if ($flash): ?>
    <div class="alert <?= $flash[0] === 'ok' ? 'alert-success' : 'alert-danger' ?>"><?= $h($flash[1]) ?></div>
  <?php endif; ?>
  <?php
    $g = ($visitors['gate'] ?? []) + ['people' => 0, 'search' => 0, 'agents' => 0, 'turned_away' => 0, 'challenge' => 0, 'not_found' => 0, 'other' => 0, 'form_bots' => 0, 'one_page' => 0];
    $s429 = (int) ($traffic['s429'] ?? 0);
    $let_in = $g['people'] + $g['search'] + $g['agents'] + $g['other'] + $g['form_bots'] + $g['one_page'];
    $refused = $g['turned_away'] + $g['challenge'] + $s429;
    $all_req = $let_in + $refused;
    $mix = ['public' => 0, 'COLLABORATOR' => 0, 'ADMIN' => 0, 'internal' => 0];
    foreach (($visitors['people'] ?? []) as $p) {
        $k = $p['kind'] === 'human' ? 'public' : ($p['kind'] === 'internal' ? 'internal' : (($p['level'] ?? '') === 'ADMIN' ? 'ADMIN' : 'COLLABORATOR'));
        $mix[$k]++;
    }
    $mix_total = array_sum($mix);
    // Categorical slots 1-4 (validated for colour-blind separation); each segment is also labelled.
    $mix_meta = ['public' => ['Public visitors', '#2a78d6', 'passed the human check'],
                 'COLLABORATOR' => ['Collaborators', '#eb6834', 'signed in'],
                 'ADMIN' => ['Admins', '#1baf7a', 'signed in'],
                 'internal' => ['Institute network', '#eda100', 'logged in automatically']];
    $tile = function ($num, $label, $sub) use ($h) {
        return '<div class="col-6 col-md-4 col-xl-2"><div class="border rounded p-2 h-100 text-center"><div class="fs-4 fw-semibold">'
             . number_format($num) . '</div><div class="small">' . $h($label) . '</div><div class="small text-muted">' . $h($sub) . '</div></div></div>';
    };
  ?>

  <!-- Three views, each summarised in one line; the box is also the way in -->
  <?php
    $worst_tile = 'good';
    foreach ($tiles as $t) { if (array_search($t['level'], ['good', 'unknown', 'warning', 'critical']) > array_search($worst_tile, ['good', 'unknown', 'warning', 'critical'])) $worst_tile = $t['level']; }
    $n_people = count($visitors['people'] ?? []);
    $n_outside = count(array_filter($visitors['people'] ?? [], fn($p) => $p['kind'] === 'human'));
    $views = [
        'visitors'   => ['Visitors & use', 'fa-users', number_format($n_people) . ' people (' . number_format($n_outside) . ' from outside) · '
                          . number_format(count($misses)) . ' search' . (count($misses) === 1 ? '' : 'es') . ' found nothing'],
        'protection' => ['Protection', 'fa-shield-alt', ($all_req ? round(100 * $refused / $all_req) : 0) . '% of requests turned away · '
                          . number_format($s429) . ' rate-limited'],
        'server'     => ['Server health', 'fa-server', ($tiles ? ($level_word[$worst_tile] ?? 'OK') . ' right now' : 'no collector data')
                          . ' · ' . (($n_act = count(array_filter($recs, fn($r) => $r['level'] === 'critical'))) ? $n_act . ' to act on now, ' : '')
                          . count(array_filter($recs, fn($r) => $r['level'] !== 'critical')) . ' worth doing'],
    ];
  ?>
  <nav class="sysmon-views mb-4" aria-label="System Monitor sections">
    <?php foreach ($views as $k => [$label, $icon, $line]): ?>
      <a class="sysmon-view<?= $view === $k ? ' active' : '' ?>" href="?view=<?= $k ?>&amp;range=<?= $h($range) ?>"<?= $view === $k ? ' aria-current="page"' : '' ?>>
        <span class="sysmon-view-title"><i class="fa <?= $icon ?> me-1" aria-hidden="true"></i><?= $h($label) ?></span>
        <span class="sysmon-view-line"><?= $h($line) ?></span>
      </a>
    <?php endforeach; ?>
  </nav>

  <!-- Needs attention: errors real people met, then recommendations, most serious first -->
      <?php $perrs = $visitors['errors'] ?? []; if ($perrs): ?>
        <div class="alert alert-danger small" role="alert">
          <strong><i class="fa fa-times-circle" aria-hidden="true"></i> Real people hit <?= count($perrs) ?> server error<?= count($perrs) === 1 ? '' : 's' ?> <?= $span ?>.</strong>
          These are visitors who passed the human check, signed-in users or the institute network — not scrapers.
          The full error is in Admin → Error Logs and the php-fpm log.
          <ul class="mb-0 mt-1">
            <?php foreach (array_slice($perrs, 0, 8) as $e): ?>
              <li><?= date('M j, H:i', (int) $e['ts']) ?> — <code><?= $h($e['script']) ?></code> (<?= (int) $e['status'] ?>),
                <?= $h(strpos($e['who'], 'user:') === 0 ? substr($e['who'], 5) : $e['who']) ?>
                <?php if ($e['params'] !== ''): ?><small class="text-muted"><?= $h(mb_strimwidth($e['params'], 0, 120, '…')) ?></small><?php endif; ?></li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>


  <!-- Recommendations: what to act on, most serious first -->
  <?php
    $worst = $recs ? $recs[0]['level'] : null;
    $rec_head = $worst === 'critical' ? 'adm-head-danger' : ($worst === 'warning' ? 'adm-head-warn' : 'adm-head');
  ?>
  <div class="card adm-card mb-4" id="sysmon-recs">
    <div class="card-header <?= $rec_head ?>"><h5 class="mb-0">Needs attention <?= $sysmon_i('recs') ?></h5></div>
    <div class="card-body">
      <?php if (!$recs): ?>
        <span class="sysmon-status sysmon-good"><i class="fa fa-check-circle" aria-hidden="true"></i> Nothing to act on.</span>
        <span class="small text-muted">Resources, workers, errors and rate-limit settings all look fine for the <?= $span ?>
          (pages judged on the last 7 days).</span>
      <?php else: ?>
        <ul class="list-unstyled mb-0 sysmon-recs">
        <?php foreach ($recs as $r): ?>
          <li class="sysmon-rec">
            <div class="sysmon-status sysmon-<?= $h($r['level']) ?>">
              <i class="fa fa-<?= $level_icon[$r['level']] ?? 'info-circle' ?>" aria-hidden="true"></i>
              <?= $r['level'] === 'critical' ? 'Act now' : ($r['level'] === 'warning' ? 'Worth doing' : 'Note') ?>
            </div>
            <div class="sysmon-rec-body">
              <details class="sysmon-rec-why">
                <summary><strong><?= $h($r['title']) ?></strong> <span class="small text-muted ms-1">Why</span></summary>
                <div class="small text-muted"><?= $h($r['detail']) ?></div>
              </details>
              <?php if (($r['action']['type'] ?? '') === 'heavy_add'): ?>
                <form method="post" action="system_monitor.php?view=<?= $h($view) ?>&amp;range=<?= $h($range) ?>" class="mt-1">
                  <?= csrf_input_field() ?>
                  <input type="hidden" name="action" value="heavy_add">
                  <input type="hidden" name="script" value="<?= $h($r['action']['script']) ?>">
                  <button type="submit" class="btn btn-sm btn-outline-primary">Add to heavy group</button>
                </form>
              <?php endif; ?>
            </div>
          </li>
        <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>
  </div>



  <?php if ($view === 'visitors'): ?>
  <!-- Visitors: people, not programs (lib/request_metrics.php moop_metrics_visitors) -->
  <?php
    $people   = $visitors['people'] ?? [];
    $n_kind   = array_count_values(array_column($people, 'kind'));
    $by_cc    = moop_metrics_visitor_places($people, 'country');
    $by_rg    = moop_metrics_visitor_places($people, 'region');
    $by_org   = moop_metrics_visitor_organisms($people);
    $org_name = fn($o) => '<i>' . $h(str_replace('_', ' ', $o)) . '</i>';
    $org_list = function (array $orgs, int $top = 4) use ($h, $org_name) {
        if (!$orgs) return '<span class="text-muted" title="No organism, gene, search, BLAST or download pages in this period -- only home, help, admin and similar pages">none used</span>';
        $out = [];
        foreach (array_slice($orgs, 0, $top, true) as $o => $n) $out[] = $org_name($o) . ' <span class="text-muted">' . (int) $n . '</span>';
        $more = count($orgs) - $top;
        $all = implode(', ', array_map(fn($o, $n) => str_replace('_', ' ', $o) . " ($n)", array_keys($orgs), $orgs));
        return implode(', ', $out) . ($more > 0 ? ' <span class="text-muted" title="' . $h($all) . '">+' . $more . ' more</span>' : '');
    };
    $kind_word = ['human' => 'Visitor', 'user' => 'Signed in', 'internal' => 'Institute network'];
    $engines   = ['google' => 'Google', 'bing' => 'Bing', 'duckduckgo' => 'DuckDuckGo'];
  ?>
  <div class="card adm-card my-4" id="sysmon-visitors">
    <div class="card-header adm-head"><h5 class="mb-0">Visitors — people, not programs, <?= $span ?> <?= $sysmon_i('visitors') ?></h5></div>
    <div class="card-body">
      <p class="small text-muted mb-3">
        A <strong>person</strong> is an outside visitor who passed the “are you human” check, someone signed in, or an
        address on the institute network. Counted by address (signed-in users by name), so one person on two
        networks counts twice and a shared office address counts once. Scrapers that never pass the check are
        not visitors and are left out; search engines are listed separately. <?= moop_geoip_attribution() ?>
        <?php if (!moop_geoip_built_at()): ?><br><span class="text-danger">No location database yet — run <code>php scripts/update_geoip.php</code> (housekeeping also fetches it monthly).</span><?php endif; ?>
      </p>
      <?php
        $pd_max = max(1, ...array_map(fn($k) => array_sum($k), array_values($people_daily) ?: [[0]]));
        $pd_colors = ['human' => 'var(--sm-series)', 'user' => '#7c3aed', 'internal' => '#94a3b8'];
      ?>
      <h6 class="mb-1">People per day, last 30 days</h6>
      <p class="small text-muted mb-1">
        <span class="sysmon-swatch" style="background: var(--sm-series)"></span> outside visitors
        <span class="sysmon-swatch ms-2" style="background: #7c3aed"></span> signed in
        <span class="sysmon-swatch ms-2" style="background: #94a3b8"></span> institute network
        · the human check went on 11-19, so earlier outside visitors cannot be told from scrapers and are not shown.
      </p>
      <div class="sysmon-pd mb-3" role="img" aria-label="People per day, last 30 days">
        <?php foreach ($people_daily as $date => $k): $tot = array_sum($k); ?>
          <div class="sysmon-pd-col" title="<?= $h(date('D M j', strtotime($date))) ?>: <?= (int) ($k['human'] ?? 0) ?> outside, <?= (int) ($k['user'] ?? 0) ?> signed in, <?= (int) ($k['internal'] ?? 0) ?> institute">
            <div class="sysmon-pd-stack">
              <?php foreach (['internal', 'user', 'human'] as $kk): if (!empty($k[$kk])): ?>
                <div style="height: <?= round(100 * $k[$kk] / $pd_max, 1) ?>%; background: <?= $pd_colors[$kk] ?>"></div>
              <?php endif; endforeach; ?>
            </div>
            <div class="sysmon-pd-n"><?= $tot ?: '' ?></div>
            <div class="sysmon-pd-d"><?= date('j', strtotime($date)) ?></div>
          </div>
        <?php endforeach; ?>
      </div>

      <h6 class="mb-1 mt-2">Who the people were: <?= number_format($mix_total) ?></h6>
      <?php if ($mix_total): ?>
      <div class="sysmon-mix mb-2" role="img" aria-label="<?= $h(implode(', ', array_map(fn($k) => $mix[$k] . ' ' . $mix_meta[$k][0], array_keys($mix)))) ?>">
        <?php foreach ($mix as $k => $n): if (!$n) continue; ?>
          <div style="flex-grow: <?= $n ?>; background: <?= $mix_meta[$k][1] ?>" title="<?= $h($mix_meta[$k][0]) ?>: <?= $n ?> (<?= round(100 * $n / $mix_total) ?>%)"></div>
        <?php endforeach; ?>
      </div>
      <div class="d-flex flex-wrap gap-3 small">
        <?php foreach ($mix as $k => $n): ?>
          <span><span class="sysmon-swatch" style="background: <?= $mix_meta[$k][1] ?>"></span>
            <strong><?= $h($mix_meta[$k][0]) ?></strong> <?= number_format($n) ?> (<?= $mix_total ? round(100 * $n / $mix_total) : 0 ?>%)
            <span class="text-muted"><?= $h($mix_meta[$k][2]) ?></span></span>
        <?php endforeach; ?>
      </div>
      <?php else: ?><p class="small text-muted">No people in this period.</p><?php endif; ?>

      <div class="row g-3 mb-3 text-center">
        <?php foreach ([
            [$n_kind['human'] ?? 0, 'Outside visitors', 'passed the human check'],
            [$n_kind['user'] ?? 0, 'Signed-in users', 'collaborators and admins'],
            [$n_kind['internal'] ?? 0, 'Institute network', 'addresses, logged in automatically'],
            [count(array_filter($by_cc, fn($r) => !in_array($r['label'], ['Unknown', 'Institute network'], true))), 'Countries', 'outside visitors and users (not counting the institute)'],
          ] as [$num, $label, $sub]): ?>
          <div class="col-6 col-lg-3"><div class="border rounded p-2 h-100">
            <div class="fs-3 fw-semibold"><?= number_format($num) ?></div>
            <div class="small"><?= $h($label) ?></div><div class="small text-muted"><?= $h($sub) ?></div>
          </div></div>
        <?php endforeach; ?>
      </div>
      <p class="small mb-3"><strong>Search engines</strong> (verified, pages only):
        <?php foreach ($engines as $e => $word): $c = $visitors['crawlers'][$e] ?? null; ?>
          <span class="me-3"><?= $word ?> <?= $c ? number_format($c['requests']) . ' requests from ' . count($c['addresses']) . ' address' . (count($c['addresses']) === 1 ? '' : 'es') : '—' ?></span>
        <?php endforeach; ?>
      </p>

      <ul class="nav nav-tabs" role="tablist">
        <?php foreach (['country' => 'By country', 'region' => 'By state / region', 'organism' => 'Organisms by location', 'people' => 'Each person'] as $k => $label): ?>
          <li class="nav-item" role="presentation">
            <button class="nav-link<?= $k === 'country' ? ' active' : '' ?>" data-bs-toggle="tab" data-bs-target="#sysmon-vis-<?= $k ?>" type="button" role="tab"><?= $label ?></button>
          </li>
        <?php endforeach; ?>
      </ul>
      <div class="tab-content pt-3">
        <?php foreach (['country' => $by_cc, 'region' => $by_rg] as $k => $rows): ?>
        <div class="tab-pane fade<?= $k === 'country' ? ' show active' : '' ?>" id="sysmon-vis-<?= $k ?>" role="tabpanel">
          <p class="small text-muted">Everyone counted as a person above. Staff on the institute network (logged in automatically, or signed in
            at work) are one row, <em>Institute network</em>. Organisms: how many of these people viewed, searched, BLASTed or downloaded from each.</p>
          <div class="table-responsive">
          <table class="table table-sm table-hover sysmon-num sysmon-vis-dt">
            <thead><tr><th><?= $k === 'country' ? 'Country' : 'State / region' ?></th><th class="text-end">People</th><th class="text-end">Requests</th><th>Organisms (people)</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): ?>
              <tr><td><?= $h($r['label']) ?></td><td class="text-end"><?= number_format($r['people']) ?></td>
                  <td class="text-end"><?= number_format($r['requests']) ?></td><td class="small"><?= $org_list($r['orgs']) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
          </table>
          </div>
          <?php if (!$rows): ?><p class="text-muted small">No outside visitors in this period.</p><?php endif; ?>
        </div>
        <?php endforeach; ?>

        <div class="tab-pane fade" id="sysmon-vis-organism" role="tabpanel">
          <p class="small text-muted">Each organism someone viewed, searched, BLASTed or downloaded from, and where those people were
            (people per place). Includes the institute network.</p>
          <div class="table-responsive">
          <table class="table table-sm table-hover sysmon-num sysmon-vis-dt">
            <thead><tr><th>Organism</th><th class="text-end">People</th><th class="text-end">Uses</th><th>Where from (people)</th></tr></thead>
            <tbody>
            <?php foreach ($by_org as $r): ?>
              <tr><td data-order="<?= $h($r['organism']) ?>"><?= $org_name($r['organism']) ?></td><td class="text-end"><?= number_format($r['people']) ?></td>
                  <td class="text-end"><?= number_format($r['uses']) ?></td>
                  <td class="small"><?= implode(', ', array_map(fn($pl, $n) => $h($pl) . ' <span class="text-muted">' . (int) $n . '</span>', array_keys($r['places']), $r['places'])) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
          </table>
          </div>
        </div>

        <div class="tab-pane fade" id="sysmon-vis-people" role="tabpanel">
          <div class="table-responsive">
          <table class="table table-sm table-hover sysmon-num sysmon-vis-dt" data-order-col="5">
            <thead><tr><th>Who</th><th>Kind</th><th>Location</th><th class="text-end">Requests</th><th>Organisms (uses)</th><th>Last seen</th></tr></thead>
            <tbody>
            <?php foreach ($people as $p): arsort($p['orgs']); ?>
              <tr><td><?= $p['kind'] === 'user' ? $h($p['user']) : '<code>' . $h($p['ip']) . '</code>' ?></td>
                  <td><small><?= $h($kind_word[$p['kind']] ?? $p['kind']) ?></small></td>
                  <td><small><?= $h(($p['region'] ?? '') !== '' ? $p['region'] . ', ' . $p['country'] : $p['country']) ?></small></td>
                  <td class="text-end"><?= number_format($p['requests']) ?></td>
                  <td class="small"><?= $org_list($p['orgs']) ?></td>
                  <td data-order="<?= (int) $p['last'] ?>"><small><?= date('M j, H:i', (int) $p['last']) ?></small></td></tr>
            <?php endforeach; ?>
            </tbody>
          </table>
          </div>
        </div>
      </div>
    </div>
  </div>

  <!-- Visits: paths and time on pages (moop_metrics_visit_stats) -->
  <?php
    $visits_all = ($_GET['visits'] ?? '') === 'all';
    $visit_list = array_values(array_filter($visitors['visits'] ?? [], fn($v) => $visits_all || $v['kind'] === 'human'));
    $vs = moop_metrics_visit_stats($visit_list); $fmt_s = fn($x) => $x === null ? '—' : ($x < 60 ? round($x) . ' s' : ($x < 3600 ? round($x / 60, 1) . ' min' : round($x / 3600, 1) . ' h')); ?>
  <div class="card adm-card my-4" id="sysmon-visits">
    <div class="card-header adm-head"><h5 class="mb-0">Visits — paths and time on pages, <?= $span ?> <?= $sysmon_i('visits') ?></h5></div>
    <div class="card-body">
      <p class="small text-muted">
        <strong><?= number_format($vs['visits']) ?></strong> visits by <?= $visits_all ? 'everyone (outside visitors, signed-in users and the institute network)' : 'outside visitors' ?>
        (<a href="?view=visitors&amp;range=<?= $h($range) ?>&amp;visits=<?= $visits_all ? 'outside' : 'all' ?>#sysmon-visits"><?= $visits_all ? 'outside visitors only' : 'include staff and signed-in users' ?></a>) ·
        typical visit <?= $fmt_s($vs['median_visit_s']) ?> ·
        <?= $vs['visits'] ? round(100 * $vs['one_page'] / $vs['visits']) : 0 ?>% saw only one page.
        A visit ends after 30 minutes with no new page. Time on a page = until the next page opened, so the LAST page of each
        visit has no time (no tool can know when someone closes a tab). Recorded from 23 Nov 2026 on; earlier visits are
        rebuilt from address alone.
      </p>
      <ul class="nav nav-tabs" role="tablist">
        <?php foreach (['pages' => 'Time on pages', 'paths' => 'Common paths', 'steps' => 'Next page', 'each' => 'Each visit'] as $k => $label): ?>
          <li class="nav-item" role="presentation"><button class="nav-link<?= $k === 'pages' ? ' active' : '' ?>" data-bs-toggle="tab" data-bs-target="#sysmon-visits-<?= $k ?>" type="button" role="tab"><?= $label ?></button></li>
        <?php endforeach; ?>
      </ul>
      <div class="tab-content pt-3">
        <div class="tab-pane fade show active" id="sysmon-visits-pages" role="tabpanel">
          <div class="table-responsive"><table class="table table-sm table-hover sysmon-num sysmon-vis-dt">
            <thead><tr><th>Page</th><th class="text-end">Views</th><th class="text-end">Visits started here</th><th class="text-end">Visits ended here</th><th class="text-end">Typical time</th><th class="text-end">Long end (9 in 10 under)</th></tr></thead>
            <tbody>
            <?php foreach ($vs['pages'] as $label => $p): ?>
              <tr><td><?= $h($label) ?></td><td class="text-end"><?= number_format($p['views']) ?></td>
                  <td class="text-end"><?= number_format($p['entrances']) ?></td><td class="text-end"><?= number_format($p['exits']) ?></td>
                  <td class="text-end" data-order="<?= (float) ($p['median_s'] ?? -1) ?>"><?= $fmt_s($p['median_s']) ?></td>
                  <td class="text-end" data-order="<?= (float) ($p['p90_s'] ?? -1) ?>"><?= $fmt_s($p['p90_s']) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
        </div>
        <div class="tab-pane fade" id="sysmon-visits-paths" role="tabpanel">
          <p class="small text-muted">How visits began: the first four different pages, in order.</p>
          <table class="table table-sm sysmon-num">
            <thead><tr><th>Path</th><th class="text-end">Visits</th></tr></thead>
            <tbody><?php foreach ($vs['paths'] as $path => $n): ?><tr><td><?= $h($path) ?></td><td class="text-end"><?= number_format($n) ?></td></tr><?php endforeach; ?></tbody>
          </table>
        </div>
        <div class="tab-pane fade" id="sysmon-visits-steps" role="tabpanel">
          <p class="small text-muted">Where people went next, from one page to the following one.</p>
          <table class="table table-sm sysmon-num">
            <thead><tr><th>From → to</th><th class="text-end">Times</th></tr></thead>
            <tbody><?php foreach ($vs['steps'] as $step => $n): ?><tr><td><?= $h($step) ?></td><td class="text-end"><?= number_format($n) ?></td></tr><?php endforeach; ?></tbody>
          </table>
        </div>
        <div class="tab-pane fade" id="sysmon-visits-each" role="tabpanel">
          <div class="table-responsive"><table class="table table-sm table-hover sysmon-vis-dt" data-order-col="1">
            <thead><tr><th>Who</th><th>Started</th><th class="text-end">Length</th><th class="text-end">Pages</th><th>Pages in order (time spent)</th></tr></thead>
            <tbody>
            <?php foreach (array_slice($visit_list, 0, 500) as $v):
                $pp = $visitors['people'][$v['who']] ?? null;
                $loc = $pp ? (($pp['region'] ?? '') !== '' ? $pp['region'] . ', ' . $pp['country'] : ($pp['country'] ?? '')) : '';
                $steps_html = [];
                foreach ($v['pages'] as $i => [$ts, $label, $org]) {
                    $dt = isset($v['pages'][$i + 1]) ? ' <span class="text-muted">' . $fmt_s($v['pages'][$i + 1][0] - $ts) . '</span>' : '';
                    $steps_html[] = $h($label) . ($org !== '' ? ' <i class="text-muted">' . $h(str_replace('_', ' ', $org)) . '</i>' : '') . $dt;
                } ?>
              <tr><td><small><?= $h(strpos($v['who'], 'user:') === 0 ? substr($v['who'], 5) : $v['who']) ?><br><span class="text-muted"><?= $h($loc) ?></span></small></td>
                  <td data-order="<?= (int) $v['start'] ?>"><small><?= date('M j, H:i', (int) $v['start']) ?></small></td>
                  <td class="text-end" data-order="<?= (int) ($v['end'] - $v['start']) ?>"><small><?= $fmt_s($v['end'] - $v['start']) ?></small></td>
                  <td class="text-end"><?= count($v['pages']) ?></td>
                  <td class="small"><?= implode(' → ', $steps_html) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
        </div>
      </div>
    </div>
  </div>


  <!-- What people looked for and did not find, and how they arrived -->
  <?php
    // This site's own Not found visits (request log, path recorded from 3 Dec 2026). The root collector's
    // list came from nginx's one log for all sites, with no host, so it is no longer shown here.
    $nf_rows = $visitors['not_found_paths'] ?? [];
    $refs = $visitors['referrers'] ?? [];
    uasort($refs, fn($a, $b) => count($b['people']) <=> count($a['people']) ?: $b['n'] <=> $a['n']);
    $miss_words = [];
    foreach ($misses as $m) { $k = mb_strtolower($m['words']); $miss_words[$k]['n'] = ($miss_words[$k]['n'] ?? 0) + 1; $miss_words[$k]['last'] = max($miss_words[$k]['last'] ?? 0, $m['ts']); $miss_words[$k]['words'] = $m['words']; $miss_words[$k]['who'][$m['who']] = true; $miss_words[$k]['maps_to'] = ($miss_words[$k]['maps_to'] ?? false) || $m['maps_to']; }
    uasort($miss_words, fn($a, $b) => $b['n'] <=> $a['n'] ?: $b['last'] <=> $a['last']);
  ?>
  <div class="card adm-card my-4" id="sysmon-find">
    <div class="card-header adm-head"><h5 class="mb-0">What people could not find, and how they arrived, <?= $span ?> <?= $sysmon_i('find') ?></h5></div>
    <div class="card-body">
      <ul class="nav nav-tabs" role="tablist">
        <?php foreach (['misses' => 'Searches with no results (' . count($misses) . ')', 'refs' => 'How people arrived (' . count($refs) . ' sites)',
                        'nf' => 'Outside links that 404 (' . count($nf_rows) . ')'] as $k => $label): ?>
          <li class="nav-item" role="presentation"><button class="nav-link<?= $k === 'misses' ? ' active' : '' ?>" data-bs-toggle="tab" data-bs-target="#sysmon-find-<?= $k ?>" type="button" role="tab"><?= $h($label) ?></button></li>
        <?php endforeach; ?>
      </ul>
      <div class="tab-content pt-3">
        <div class="tab-pane fade show active" id="sysmon-find-misses" role="tabpanel">
          <p class="small text-muted">Annotation searches that found nothing in any organism searched — the clearest sign of a gene name,
            ID style or organism people expect and the site does not have. Only searches with <em>no</em> results are recorded (words
            included), kept 30 days, admins only. Recorded from 23 Nov 2026.</p>
          <?php if (!$miss_words): ?><p class="small text-muted mb-0">None in this period.</p><?php else: ?>
          <div class="table-responsive"><table class="table table-sm table-hover sysmon-vis-dt" data-order-col="1">
            <thead><tr><th>Searched for</th><th class="text-end">Times</th><th class="text-end">People</th><th>Last</th><th>Note</th></tr></thead>
            <tbody>
            <?php foreach ($miss_words as $w): ?>
              <tr><td><code><?= $h($w['words']) ?></code></td><td class="text-end"><?= (int) $w['n'] ?></td><td class="text-end"><?= count($w['who']) ?></td>
                  <td data-order="<?= (int) $w['last'] ?>"><small><?= date('M j, H:i', (int) $w['last']) ?></small></td>
                  <td><small class="text-muted"><?= $w['maps_to'] ? 'the ID translator knew it (shown as “maps to”)' : '' ?></small></td></tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
          <?php endif; ?>
        </div>
        <div class="tab-pane fade" id="sysmon-find-refs" role="tabpanel">
          <p class="small text-muted">Other sites whose links brought people here (a search engine, a paper, a course page, Planosphere…),
            and the pages people landed on. Browsers often send only the site name, not the exact page. Recorded from 23 Nov 2026.</p>
          <?php if (!$refs): ?><p class="small text-muted mb-0">None in this period.</p><?php else: ?>
          <div class="table-responsive"><table class="table table-sm table-hover sysmon-vis-dt">
            <thead><tr><th>From</th><th class="text-end">People</th><th class="text-end">Arrivals</th><th>Landed on</th><th>Linking pages</th></tr></thead>
            <tbody>
            <?php foreach ($refs as $host => $r): arsort($r['landed']); arsort($r['pages']); ?>
              <tr><td><?= $h($host) ?></td><td class="text-end"><?= count($r['people']) ?></td><td class="text-end"><?= (int) $r['n'] ?></td>
                  <td class="small"><?= $h(implode(', ', array_map(fn($l, $n) => "$l ($n)", array_keys(array_slice($r['landed'], 0, 4, true)), array_slice($r['landed'], 0, 4, true)))) ?></td>
                  <td class="small text-muted"><?= $h(implode(', ', array_slice(array_keys($r['pages']), 0, 3))) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
          <?php endif; ?>
        </div>
        <div class="tab-pane fade" id="sysmon-find-nf" role="tabpanel">
          <p class="small text-muted">Addresses on this site that outside visitors asked for and that do not exist, with the page that
            linked them. Old addresses from papers and bookmarks show up here; each is a candidate for a redirect. One address
            asking many times is usually a bot; many addresses asking for the same thing are usually people. Probes for things
            the site never had (wp-login.php, .env) are bots and can be ignored. Recorded from 3 Dec 2026.</p>
          <?php if (!$nf_rows): ?>
            <p class="small text-muted mb-0">None in this period.</p>
          <?php else: ?>
          <div class="table-responsive"><table class="table table-sm table-hover sysmon-vis-dt" data-order-col="2">
            <thead><tr><th>Missing address</th><th>Linked from</th><th class="text-end">Addresses</th><th class="text-end">Times</th><th>Last</th></tr></thead>
            <tbody>
            <?php foreach ($nf_rows as $path => $r): $refs_nf = $r['refs'] ?? []; arsort($refs_nf); ?>
              <tr><td><code><?= $h($path) ?></code></td>
                  <td class="small"><?= $refs_nf ? $h(implode(', ', array_slice(array_keys($refs_nf), 0, 3))) : '<span class="text-muted">no link (typed, bookmark, or a bot)</span>' ?></td>
                  <td class="text-end"><?= count($r['ips']) ?></td><td class="text-end"><?= number_format($r['n']) ?></td>
                  <td data-order="<?= (int) $r['last'] ?>"><small><?= date('M j, H:i', (int) $r['last']) ?></small></td></tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>

  <!-- What people use: organisms, assemblies, gene sets -->
  <?php
    $vis = $range === '30d' ? 'visitor-days' : 'visitors';
    $usage_table = function (array $rows, string $label) use ($h, $vis) {
        uasort($rows, fn($a, $b) => ($b['in'] + $b['out']) <=> ($a['in'] + $a['out']));
        $rows = array_slice($rows, 0, 15, true);
        ob_start(); ?>
        <table class="table table-sm sysmon-num mb-0">
          <thead>
            <tr><th rowspan="2"><?= $h($label) ?></th><th colspan="2" class="text-center">Internal</th><th colspan="2" class="text-center">Public</th></tr>
            <tr><th class="text-end">Requests</th><th class="text-end"><?= ucfirst($vis) ?></th><th class="text-end">Requests</th><th class="text-end"><?= ucfirst($vis) ?></th></tr>
          </thead>
          <tbody>
          <?php foreach ($rows as $name => $c): ?>
            <?php $parts = explode('/', $name); $parts[0] = str_replace('_', ' ', $parts[0]); /* organism only: accessions keep their underscores */ ?>
            <tr><td><?= $h(implode(' / ', $parts)) ?></td>
              <td class="text-end"><?= number_format($c['in']) ?></td><td class="text-end"><?= number_format($c['in_v']) ?></td>
              <td class="text-end"><?= number_format($c['out']) ?></td><td class="text-end"><?= number_format($c['out_v']) ?></td></tr>
          <?php endforeach; ?>
          <?php if (!$rows): ?><tr><td colspan="5" class="text-muted">Nothing recorded yet.</td></tr><?php endif; ?>
          </tbody>
        </table>
        <?php return ob_get_clean();
    };
  ?>
  <div class="card adm-card my-4" id="sysmon-usage">
    <div class="card-header adm-head"><h5 class="mb-0">What people use, <?= $span ?> <?= $sysmon_i('usage') ?></h5></div>
    <div class="card-body">
      <p class="small text-muted">Which organisms, assemblies and gene sets people open, search, BLAST and download — top 15 of
        each. <em>Internal</em> = your own people (institute network, VPN, and collaborators who log in);
        <em>public</em> = everyone else. <?= $range === '30d'
          ? 'Over 30 days, visitors are counted per day (someone who came on 3 days counts 3).'
          : 'Visitors are distinct people or addresses, so one busy visitor or crawler cannot make something look popular.' ?>
        Search words are never recorded — only which organisms a search covered.</p>
      <ul class="nav nav-tabs" role="tablist">
        <?php $tabs = ['view' => 'Viewed', 'search' => 'Searched', 'blast' => 'BLAST', 'download' => 'Downloaded']; $first = true; ?>
        <?php foreach ($tabs as $k => $label): ?>
          <li class="nav-item" role="presentation">
            <button class="nav-link<?= $first ? ' active' : '' ?>" data-bs-toggle="tab" data-bs-target="#sysmon-usage-<?= $k ?>" type="button" role="tab"><?= $label ?></button>
          </li>
        <?php $first = false; endforeach; ?>
      </ul>
      <div class="tab-content pt-3">
        <?php $first = true; foreach ($tabs as $k => $label): ?>
          <div class="tab-pane fade<?= $first ? ' show active' : '' ?>" id="sysmon-usage-<?= $k ?>" role="tabpanel">
            <div class="row g-4">
              <div class="col-12 sysmon-usage-table"><div class="table-responsive"><?= $usage_table($usage[$k]['organism'] ?? [], 'Organism') ?></div></div>
              <?php if ($k !== 'search'): ?>
              <div class="col-12 sysmon-usage-table"><div class="table-responsive"><?= $usage_table($usage[$k]['assembly'] ?? [], 'Assembly') ?></div></div>
              <div class="col-12 sysmon-usage-table"><div class="table-responsive"><?= $usage_table($usage[$k]['gene_set'] ?? [], 'Gene set') ?></div></div>
              <?php endif; ?>
            </div>
          </div>
        <?php $first = false; endforeach; ?>
      </div>
    </div>
  </div>

  <!-- Data nobody used (moop_monitor_unused_data), always 30 days -->
  <?php $unused_none = array_filter($unused, fn($r) => $r['org_in'] + $r['org_out'] === 0);
        $unused_inonly = array_filter($unused, fn($r) => $r['org_out'] === 0 && $r['org_in'] > 0 && $r['public']); ?>
  <div class="card adm-card my-4" id="sysmon-unused">
    <div class="card-header adm-head"><h5 class="mb-0">Data use by gene set, last 30 days <?= $sysmon_i('unused') ?></h5></div>
    <div class="card-body">
      <p class="small text-muted">
        Every gene set on the site and how many visitor-days used its organism and the gene set itself (viewed, searched,
        BLASTed or downloaded). Least used first. <strong><?= count(array_unique(array_column($unused_none, 'organism'))) ?></strong>
        organisms were not used at all; <strong><?= count(array_unique(array_column($unused_inonly, 'organism'))) ?></strong> public
        organisms were used only from inside. Unused is not wrong — it is a list to check: is it findable, current, still needed?
      </p>
      <div class="table-responsive"><table class="table table-sm table-hover sysmon-num sysmon-vis-dt" data-order-col="-1">
        <thead><tr><th>Organism</th><th>Assembly</th><th>Gene set</th><th>Public</th><th class="text-end">Organism: outside</th><th class="text-end">Organism: inside</th><th class="text-end">Gene set: outside</th><th class="text-end">Gene set: inside</th></tr></thead>
        <tbody>
        <?php foreach ($unused as $r): ?>
          <tr><td><i><?= $h(str_replace('_', ' ', $r['organism'])) ?></i></td><td><small><?= $h($r['assembly']) ?></small></td><td><small><?= $h($r['gene_set']) ?></small></td>
              <td><small><?= $r['public'] ? 'Yes' : 'No' ?></small></td>
              <td class="text-end"><?= (int) $r['org_out'] ?></td><td class="text-end"><?= (int) $r['org_in'] ?></td>
              <td class="text-end"><?= (int) $r['gs_out'] ?></td><td class="text-end"><?= (int) $r['gs_in'] ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </div>
  </div>

  <!-- AI assistants and scripts using the agent API (api/v1/, llms.txt) -->
  <?php $ag = $visitors['agents'] ?? []; ?>
  <div class="card adm-card my-4" id="sysmon-agents">
    <div class="card-header adm-head"><h5 class="mb-0">AI assistants and the agent API, <?= $span ?> <?= $sysmon_i('agents') ?></h5></div>
    <div class="card-body">
      <p class="small text-muted">What assistants and scripts <em>do</em> on the site (api/v1/ and llms.txt) — never what their users asked.
        <strong>Busiest minute</strong> is the most calls one address made to one endpoint in one minute: a high number means an
        assistant is looping gene by gene, which a bulk endpoint (or a lower limit) would serve better. Outside = not
        logged in and not on the institute network.</p>
      <?php if (empty($ag['by_agent'])): ?>
        <p class="text-muted small mb-0">No assistant or script used the agent API in this period.</p>
      <?php else: ?>
      <div class="row g-4">
        <div class="col-xl-5">
          <h6>Who</h6>
          <table class="table table-sm sysmon-num">
            <thead><tr><th>Assistant / program</th><th class="text-end">Calls</th><th class="text-end">Outside</th><th class="text-end">Addresses</th><th>Mostly</th></tr></thead>
            <tbody>
            <?php foreach ($ag['by_agent'] as $name => $a): arsort($a['endpoints']); ?>
              <tr><td><?= $h($name) ?></td><td class="text-end"><?= number_format($a['requests']) ?></td><td class="text-end"><?= number_format($a['outside']) ?></td>
                  <td class="text-end"><?= !empty($a['address_n_upper']) ? '≤ ' : '' ?><?= number_format($a['address_n'] ?? count($a['addresses'])) ?></td><td class="small"><?= $h(implode(', ', array_slice(array_keys($a['endpoints']), 0, 3))) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <div class="col-xl-7">
          <h6>What they called</h6>
          <div class="table-responsive"><table class="table table-sm sysmon-num">
            <thead><tr><th>Endpoint</th><th class="text-end">Calls</th><th class="text-end">Outside</th><th class="text-end">Average</th><th class="text-end">Slowest</th><th class="text-end">Memory</th><th class="text-end">Errors</th><th class="text-end">Busiest minute</th><th>Organisms</th></tr></thead>
            <tbody>
            <?php foreach ($ag['by_endpoint'] as $ep => $e): arsort($e['orgs']); ?>
              <tr><td><code><?= $h($ep) ?></code></td><td class="text-end"><?= number_format($e['n']) ?></td><td class="text-end"><?= number_format($e['outside']) ?></td>
                  <td class="text-end"><?= moop_monitor_fmt_ms((int) round($e['ms'] / max(1, $e['n']))) ?></td><td class="text-end"><?= moop_monitor_fmt_ms($e['max_ms']) ?></td>
                  <td class="text-end"><?= $h($e['max_mb']) ?> MB</td>
                  <td class="text-end<?= $e['errors'] ? ' text-danger fw-semibold' : '' ?>"><?= number_format($e['errors']) ?></td>
                  <td class="text-end<?= $e['burst'] >= 30 ? ' text-danger fw-semibold' : '' ?>"><?= number_format($e['burst']) ?></td>
                  <td class="small"><?= $h(implode(', ', array_map(fn($o) => str_replace('_', ' ', $o), array_slice(array_keys($e['orgs']), 0, 3)))) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
        </div>
      </div>
      <?php endif; ?>
    </div>
  </div>

  <?php elseif ($view === 'protection'): ?>
  <div class="card adm-card my-4" id="sysmon-gate">
    <div class="card-header adm-head"><h5 class="mb-0">Who got in, <?= $span ?> <?= $sysmon_i('gate') ?></h5></div>
    <div class="card-body">
      <p class="mb-3">
        <span class="fs-3 fw-semibold"><?= $all_req ? round(100 * $refused / $all_req) : 0 ?>%</span>
        of requests were turned away — <strong><?= number_format($refused) ?></strong> refused,
        <strong><?= number_format($let_in) ?></strong> let in.
        <span class="small text-muted d-block">Requests to MOOP's pages, from outside this server. Static files (styles, scripts, images) are not counted.</span>
      </p>
      <h6 class="mb-2">Let in</h6>
      <div class="row g-2 mb-3">
        <?= $tile($g['people'], 'By people', 'public, collaborators, admins, institute') ?>
        <?= $tile($g['search'], 'Search engines', 'Google, Bing, DuckDuckGo — verified') ?>
        <?= $tile($g['agents'], 'Agent API', 'AI assistants and scripts (api/v1)') ?>
        <?php if ($g['form_bots']): ?><?= $tile($g['form_bots'], 'Message-form bots', 'passed the check, opened only the message form (' . number_format(count($visitors['form_bot_ips'] ?? [])) . ' addresses) — not counted as people') ?><?php endif; ?>
        <?php if ($g['one_page']): ?><?= $tile($g['one_page'], 'One page, nothing after', 'passed the check, then one page and no other request, from no other site (' . number_format(count($visitors['one_page_ips'] ?? [])) . ' addresses) — mostly bots that solve the check; someone who glanced once lands here too. Not counted as people') ?><?php endif; ?>
        <?php if ($g['other']): ?><?= $tile($g['other'], 'Anonymous, unchecked', 'the login page, and everything before the human check went on (19–20 Nov)') ?><?php endif; ?>
      </div>
      <?php if (!empty($visitors['one_page_ips'])): $op = moop_metrics_ip_places($visitors['one_page_ips']); ?>
      <p class="small text-muted mb-3"><strong>One page, nothing after — where from:</strong>
        <?= implode(' · ', array_map(fn($r) => $h($r[0]) . ' ' . number_format($r[1])
                . ($r[2] !== '' && $r[3] > 1 ? ' (' . $h($r[2]) . ' ' . number_format($r[3]) . ')' : ''), $op['rows'])) ?>
        <?php if ($op['more']): ?> · <?= number_format($op['more']) ?> more from <?= number_format($op['more_countries']) ?> <?= $op['more_countries'] === 1 ? 'country' : 'countries' ?><?php endif; ?>
        <span class="d-block">Addresses, not requests. Many from one region at once is a sign of a bot farm.</span></p>
      <?php endif; ?>
      <h6 class="mb-2">Turned away</h6>
      <div class="row g-2 mb-3">
        <?= $tile($g['turned_away'], 'By the human check', 'from ' . number_format(count($visitors['away_ips'] ?? [])) . ' addresses') ?>
        <?= $tile($g['challenge'], 'Challenge never solved', '“are you human” page shown') ?>
        <?= $tile($s429, 'Rate limits', 'refused by the web server before MOOP') ?>
      </div>
      <?php if ($g['not_found']): ?>
      <h6 class="mb-2">Not counted above</h6>
      <div class="row g-2 mb-3">
        <?= $tile($g['not_found'], 'Not found page', 'outside the human check on purpose, so old addresses from papers still reach a page — not in the percentage') ?>
      </div>
      <?php endif; ?>

    </div>
  </div>

  <div class="row g-4">
    <!-- Traffic -->
    <div class="col-xl-6">
      <div class="card adm-card h-100">
        <div class="card-header adm-head"><h5 class="mb-0">Traffic, <?= $span ?> <?= $sysmon_i('traffic') ?></h5></div>
        <div class="card-body">
          <p class="small text-muted mb-2">
            <?= number_format($traffic['req']) ?> requests · <?= moop_monitor_fmt_bytes($traffic['bytes']) ?> sent ·
            <strong><?= number_format($traffic['s429']) ?></strong> refused by rate limits
            <?php if ($traffic['fpm_max_children_reached'] > 0): ?>
              · <span class="sysmon-status sysmon-critical"><i class="fa fa-times-circle" aria-hidden="true"></i>
              all PHP workers busy <?= (int) $traffic['fpm_max_children_reached'] ?>×</span>
            <?php endif; ?>
          </p>

          <h6 class="mt-3">Who is visiting (by user agent)</h6>
          <table class="table table-sm sysmon-num">
            <thead><tr><th>Kind</th><th class="text-end">Requests</th><th class="text-end">Share</th><th class="w-50"></th></tr></thead>
            <tbody>
            <?php foreach ($traffic['ua'] as $k => $n): ?>
              <tr><td><?= $h($ua_words[$k] ?? $k) ?></td><td class="text-end"><?= number_format($n) ?></td>
                  <td class="text-end"><?= $pct($n, $traffic['req']) ?></td>
                  <td><span class="sysmon-bar" style="width: <?= $traffic['req'] ? round(100 * $n / $traffic['req'], 1) : 0 ?>%"></span></td></tr>
            <?php endforeach; ?>
            <?php if (!$traffic['ua']): ?><tr><td colspan="4" class="text-muted">No traffic recorded yet.</td></tr><?php endif; ?>
            </tbody>
          </table>

          <h6 class="mt-3">What they asked for</h6>
          <table class="table table-sm sysmon-num">
            <thead><tr><th>Kind of request</th><th class="text-end">Requests</th><th class="text-end">Share</th></tr></thead>
            <tbody>
            <?php foreach ($traffic['cls'] as $k => $n): ?>
              <tr><td><?= $h($cls_words[$k] ?? $k) ?></td><td class="text-end"><?= number_format($n) ?></td><td class="text-end"><?= $pct($n, $traffic['req']) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
          </table>

          <h6 class="mt-3">Responses</h6>
          <p class="small mb-0">
            <?php foreach ($traffic['status'] as $k => $n): ?>
              <span class="me-3"><strong><?= $h($k) ?></strong> <?= number_format($n) ?></span>
            <?php endforeach; ?>
          </p>
        </div>
      </div>
    </div>

    <!-- Busiest addresses -->
    <div class="col-xl-6">
      <div class="card adm-card h-100">
        <div class="card-header adm-head"><h5 class="mb-0">Busiest addresses, <?= $span ?> <?= $sysmon_i('addresses') ?></h5></div>
        <div class="card-body">
          <p class="small text-muted">From the web server's log — every request, including static files.
            Only <strong>Internet</strong> addresses come from outside your network; the guide
            (How this page works) explains each label.</p>
          <table class="table table-sm sysmon-num">
            <thead><tr><th>Address</th><th></th><th class="text-end">Requests</th></tr></thead>
            <tbody>
            <?php foreach ($traffic['ips'] as $ip => $n): ?>
              <tr><td><code><?= $h($ip) ?></code>
                    <?php $loc = moop_geoip_label(moop_geoip_lookup((string) $ip)); if ($loc !== '' && $loc !== 'Institute network'): ?><br><small class="text-muted"><?= $h($loc) ?></small><?php endif; ?></td>
                  <?php $o = moop_monitor_ip_origin((string) $ip, $ranges, $self_ips); [$o_word, $o_why] = $origin_words[$o]; ?>
                  <td><span class="badge <?= $o === 'internet' ? 'bg-warning-subtle text-dark border border-warning' : 'bg-light text-dark border' ?>"
                            title="<?= $h($o_why) ?>"><?= $h($o_word) ?></span></td>
                  <td class="text-end"><?= number_format($n) ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$traffic['ips']): ?><tr><td colspan="3" class="text-muted">No traffic recorded yet.</td></tr><?php endif; ?>
            </tbody>
          </table>
          <?php if ($traffic['limited']): ?>
            <h6 class="mt-3">Rate-limit refusals by limit</h6>
            <p class="small mb-0"><?php foreach ($traffic['limited'] as $z => $n): ?>
              <span class="me-3"><code><?= $h($z) ?></code> <?= number_format($n) ?></span><?php endforeach; ?></p>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>

  <!-- Heavy group -->
  <div class="card adm-card mb-4" id="sysmon-heavy">
    <div class="card-header adm-head"><h5 class="mb-0">Heavy group (strictest rate limit) <?= $sysmon_i('heavy') ?></h5></div>
    <div class="card-body">
      <p class="small text-muted">Exports, downloads and other expensive scripts: one address may run these at most 20 times a
        minute (burst 10, 3 at once). Changes reach nginx within a minute; nothing to re-run.
        Recommendations above suggest additions from what pages measurably cost.</p>
      <div class="sysmon-heavy-list">
        <?php foreach ($heavy as $s): ?>
          <form method="post" action="system_monitor.php<?= $range !== '24h' ? '?range=' . $h($range) : '' ?>" class="sysmon-heavy-item">
            <?= csrf_input_field() ?>
            <input type="hidden" name="action" value="heavy_remove">
            <input type="hidden" name="script" value="<?= $h($s) ?>">
            <code><?= $h($s) ?></code>
            <button type="submit" class="btn btn-link btn-sm p-0 ms-1 text-muted" title="Remove from the heavy group"
                    aria-label="Remove <?= $h($s) ?> from the heavy group"><i class="fa fa-times" aria-hidden="true"></i></button>
          </form>
        <?php endforeach; ?>
        <?php if (!$heavy): ?><span class="small text-muted">Empty — every script gets the ordinary page or AJAX limit.</span><?php endif; ?>
      </div>
    </div>
  </div>

  <!-- nginx rate-limit sync -->
  <?php if ($sync): ?>
  <div class="card adm-card mb-5">
    <div class="card-header <?= ($sync['state'] ?? '') === 'error' ? 'adm-head-danger' : 'adm-head' ?>"><h5 class="mb-0">Rate-limit settings <?= $sysmon_i('sync') ?></h5></div>
    <div class="card-body small">
      <?php $st = $sync['state'] ?? 'unknown'; $lv = $st === 'in_sync' ? 'good' : ($st === 'error' ? 'critical' : 'warning'); ?>
      <span class="sysmon-status sysmon-<?= $lv ?>"><i class="fa fa-<?= $level_icon[$lv] ?>" aria-hidden="true"></i>
        <?= $st === 'in_sync' ? 'In step with MOOP' : ($st === 'error' ? 'Not applied' : 'Waiting') ?></span>
      — <?= $h($sync['message'] ?? '') ?>.
      <?php if (!empty($sync['ranges'])): ?><br>Never limited (auto-login ranges): <?= $h($sync['ranges']) ?><?php endif; ?>
      <?php if (!empty($sync['changed'])): ?><br>Last changed <?= date('Y-m-d H:i', (int) $sync['changed']) ?>.<?php endif; ?>
      <br>Change the ranges in <a href="manage_site_config.php">Site Configuration</a>; nginx follows within a minute.
    </div>
  </div>
  <?php endif; ?>
  <?php else: ?>
  <!-- Right now -->
  <?php if ($tiles): ?>
  <h2 class="h6 text-muted mb-2">Right now <span class="fw-normal">— the latest one-minute sample (CPU: average over that
    minute; the rest: at that moment). Averages and peaks are in the charts and under Capacity.</span></h2>
  <div class="sysmon-tiles mb-4">
    <?php foreach ($tiles as $t): ?>
      <div class="sysmon-tile">
        <div class="sysmon-tile-label"><?= $h($t['label']) ?> <?= $sysmon_i(strpos($t['label'], 'Disk filling') === 0 ? 'Data disk used' : $t['label']) ?></div>
        <div class="sysmon-tile-value"><?= $h($t['value']) ?></div>
        <div class="sysmon-tile-sub"><?= $h($t['sub']) ?></div>
        <div class="sysmon-status sysmon-<?= $h($t['level']) ?>">
          <i class="fa fa-<?= $level_icon[$t['level']] ?>" aria-hidden="true"></i> <?= $level_word[$t['level']] ?>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
  <!-- Charts: one measure each (never two y-axes) -->
  <div class="card adm-card mb-4">
    <div class="card-header adm-head"><h5 class="mb-0">Over the <?= $span ?> <?= $sysmon_i('charts') ?></h5></div>
    <div class="card-body">
      <div class="sysmon-charts">
        <figure class="sysmon-chart" data-key="cpu" data-unit="%" data-max="100">
          <figcaption>CPU used</figcaption><div class="sysmon-plot"></div>
        </figure>
        <figure class="sysmon-chart" data-key="mem" data-unit="%" data-max="100">
          <figcaption>Memory used</figcaption><div class="sysmon-plot"></div>
        </figure>
        <figure class="sysmon-chart" data-key="req" data-unit=" requests">
          <figcaption>Requests per <?= $per ?></figcaption><div class="sysmon-plot"></div>
        </figure>
        <figure class="sysmon-chart" data-key="fpm" data-unit=" busy"<?= $max_children ? ' data-max="' . (int) $max_children . '"' : '' ?>>
          <figcaption>PHP workers busy<?= $max_children ? ' (of ' . (int) $max_children . ')' : '' ?></figcaption><div class="sysmon-plot"></div>
        </figure>
        <figure class="sysmon-chart" data-key="iowait" data-unit="%">
          <figcaption>Waiting on disk (iowait) — high means cold database reads</figcaption><div class="sysmon-plot"></div>
        </figure>
        <figure class="sysmon-chart" data-key="dread" data-unit=" MB/s">
          <figcaption>Reads from the database disk</figcaption><div class="sysmon-plot"></div>
        </figure>
        <figure class="sysmon-chart" data-key="s429" data-unit=" refused">
          <figcaption>Requests refused by rate limits (429) per <?= $per ?></figcaption><div class="sysmon-plot"></div>
        </figure>
      </div>
      <details class="mt-2">
        <summary class="small text-muted">Show these numbers as a table</summary>
        <div class="sysmon-table-wrap"><table class="table table-sm sysmon-num" id="sysmon-series-table"></table></div>
      </details>
    </div>
  </div>

  <!-- Capacity: when to add RAM or CPUs, and PHP workers -->
  <div class="card adm-card mb-4" id="sysmon-capacity">
    <div class="card-header adm-head"><h5 class="mb-0">Capacity — RAM, CPUs and PHP workers <?= $sysmon_i('capacity') ?></h5></div>
    <div class="card-body">
      <?php if ($cap['samples'] < 60 || ($pages['requests'] ?? 0) < 500): ?>
        <p class="small text-muted"><i class="fa fa-info-circle" aria-hidden="true"></i>
          These figures firm up after a few days of real use — so far <?= number_format($cap['samples']) ?> samples and
          <?= number_format($pages['requests']) ?> logged requests in this window.</p>
      <?php endif; ?>
      <div class="row g-4">
        <div class="col-lg-6">
          <table class="table table-sm sysmon-num mb-0">
            <tbody>
              <tr><th>CPU, average / peak</th><td class="text-end"><?= $h($cap['cpu_avg'] ?? '—') ?>% / <?= $h($cap['cpu_peak'] ?? '—') ?>%</td></tr>
              <tr><th>Share of time CPU was above 80%</th><td class="text-end"><?= $h($cap['cpu_busy_share'] ?? '—') ?>%</td></tr>
              <tr><th>Memory, peak used</th><td class="text-end"><?= $h($cap['mem_peak'] ?? '—') ?>% of <?= round($cap['total_mb'] / 1024, 1) ?> GB</td></tr>
              <tr><th>Swap, peak</th><td class="text-end"><?= (int) $cap['swap_peak_mb'] ?> MB</td></tr>
              <tr><th>Waiting on disk (iowait), average / peak</th><td class="text-end"><?= $h($cap['iowait_avg'] ?? '—') ?>% / <?= $h($cap['iowait_peak'] ?? '—') ?>%</td></tr>
              <tr><th>Databases / RAM caching files</th><td class="text-end"><?= isset($now['db_total_mb']) ? round($now['db_total_mb'] / 1024, 1) . ' GB / ' . round($now['cache_mb'] / 1024, 1) . ' GB' : '—' ?></td></tr>
              <tr><th>Requests that went cold</th><td class="text-end"><?= ($pages['io']['measured'] ?? 0) ? round(100 * $pages['io']['cold'] / $pages['io']['measured']) . '%' : '—' ?></td></tr>
              <tr><th>Times every PHP worker was busy</th><td class="text-end"><?= (int) $cap['workers_reached'] ?></td></tr>
              <tr><th>Memory per busy worker (typical-heavy request + worker)</th><td class="text-end"><?= $h($cap['per_worker_mb']) ?> MB</td></tr>
              <tr><th>PHP workers allowed now (pm.max_children)</th><td class="text-end"><?= $max_children ?? '—' ?></td></tr>
              <tr><th>…if all were busy at once, PHP would need</th><td class="text-end"><?= $cap['php_worst_mb'] !== null ? round($cap['php_worst_mb'] / 1024, 1) . ' GB' : '—' ?></td></tr>
              <?php foreach (moop_monitor_disks($now['disks'] ?? []) as $d): ?>
              <tr><th>Disk: <?= $h($d['label']) ?> <span class="fw-normal small text-muted d-block"><?= $h($d['role']) ?></span></th>
                <td class="text-end"><?= $h($d['used_pct']) ?>% · <?= $h($d['free_gb']) ?> GB free of <?= $h($d['size_gb']) ?></td></tr>
              <?php endforeach; ?>
              <tr><th>Workers that fit in 60% of RAM</th><td class="text-end"><?= $cap['suggested_max_children'] ?? '—' ?></td></tr>
              <tr><th>Largest single request seen</th><td class="text-end"><?= $h($cap['largest_mb']) ?> MB</td></tr>
              <tr><td colspan="2" class="small text-muted">The estimate uses a typical-heavy request (95th percentile), not the
                largest. Many large exports at once would need more — the heavy group's limit of 3 at once per address is what
                keeps that in check.</td></tr>
            </tbody>
          </table>
        </div>
        <div class="col-lg-6 small">
          <h6>When is it time to add…</h6>
          <ul>
            <li><strong>RAM</strong> — many requests going cold with high disk wait (the databases no longer fit in the cache), memory
              regularly above ~85–90% used, <em>any</em> swapping, or “every PHP worker busy”
              while RAM has no room for more workers. RAM runs out first on this server (capacity test, 2026-10-23), and it
              also holds the page cache that keeps the databases fast, so it is the usual first upgrade.</li>
            <li><strong>CPUs</strong> — CPU above 80% for long stretches (not short spikes), while memory is fine. Check the
              busiest addresses first: a crawler can look exactly like “we need more CPUs”.</li>
            <li><strong>PHP workers</strong> — “every PHP worker busy” keeps appearing <em>and</em> the row above says more
              workers fit in RAM.</li>
          </ul>
          <h6>How to change the number of PHP workers</h6>
          <ol>
            <li>Edit <code>/etc/php-fpm.d/www.conf</code> (as root) and set <code>pm.max_children</code>. Keep it at or below
              “workers that fit in 60% of RAM”.</li>
            <li>Check and apply (a reload finishes the requests in progress; nobody is cut off):
              <?= adm_command('sudo php-fpm -t && sudo systemctl reload php-fpm') ?></li>
            <li>Come back here after a few days: “every PHP worker busy” should fall to 0 without memory climbing.</li>
          </ol>
          <p class="mb-0 text-muted">More workers only help if the server has the memory for them; past that point they make
            things worse, because the server starts swapping.</p>
        </div>
      </div>
    </div>
  </div>

  <!-- Heaviest pages -->
  <div class="card adm-card my-4">
    <div class="card-header adm-head"><h5 class="mb-0">Heaviest pages, <?= $span ?> <?= $sysmon_i('pages') ?></h5></div>
    <div class="card-body">
      <p class="small text-muted">From MOOP's own request log (PHP only): what each page costs. Sorted by total
        time — a cheap page called constantly can cost more than a slow one called rarely. Peak memory is
        what one request held at most; it is what runs the server out of RAM.
        <?= number_format($pages['requests']) ?> requests.</p>
      <div class="table-responsive">
      <table class="table table-sm table-hover sysmon-num sysmon-dt" id="sysmon-pages">
        <thead><tr><th>Page</th><th>Limit</th><th class="text-end">Requests</th><th class="text-end">Total time</th><th class="text-end">Typical</th>
          <th class="text-end">Slowest 5%</th><th class="text-end">Slowest</th><th class="text-end">Memory, typical</th>
          <th class="text-end">Memory, peak</th><th class="text-end">Errors</th>
          <th class="text-end" title="Share of this page's time spent in SQLite (running queries and reading rows)">In database</th>
          <th class="text-end" title="Share of requests that had to read from disk rather than RAM">Cold</th></tr></thead>
        <tbody>
        <?php foreach ($pages['by_script'] as $script => $s): ?>
          <tr><td><code><?= $h($script) ?></code></td>
            <td><small><?= $h(moop_monitor_class($script, $heavy)) ?></small></td>
            <td class="text-end"><?= number_format($s['count']) ?></td>
            <td class="text-end" data-order="<?= (int) $s['total_ms'] ?>"><?= moop_monitor_fmt_ms($s['total_ms']) ?></td>
            <td class="text-end" data-order="<?= (int) $s['mean_ms'] ?>"><?= moop_monitor_fmt_ms($s['mean_ms']) ?></td>
            <td class="text-end" data-order="<?= (int) $s['p95_ms'] ?>"><?= moop_monitor_fmt_ms($s['p95_ms']) ?></td>
            <td class="text-end" data-order="<?= (int) $s['max_ms'] ?>"><?= moop_monitor_fmt_ms($s['max_ms']) ?></td>
            <td class="text-end"><?= $h($s['mean_mb']) ?> MB</td>
            <td class="text-end"><?= $h($s['max_mb']) ?> MB</td>
            <td class="text-end"><?= $s['errors'] ? '<span class="sysmon-status sysmon-critical"><i class="fa fa-times-circle" aria-hidden="true"></i> ' . (int) $s['errors'] . '</span>' : '0' ?></td>
            <td class="text-end"><?= !empty($s['db_n']) ? round(100 * ($s['db_ms'] ?? 0) / max(1, $s['total_ms'])) . '%' : '—' ?></td>
            <td class="text-end"><?= !empty($s['io_n']) ? round(100 * ($s['cold'] ?? 0) / $s['io_n']) . '%' : '—' ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      </div>
    </div>
  </div>

  <div class="row g-4 mb-4">
    <!-- Who -->
    <div class="col-12">
      <div class="card adm-card h-100">
        <div class="card-header adm-head"><h5 class="mb-0">Heaviest users of the server, <?= $span ?> <?= $sysmon_i('who') ?></h5></div>
        <div class="card-body">
          <p class="small text-muted">Logged-in users by name; everyone else by address. PHP requests only. Kept 30 days.
            Location is from the address (for a logged-in user, their latest one); <?= moop_geoip_attribution() ?>.</p>
          <div class="table-responsive">
          <table class="table table-sm table-hover sysmon-num sysmon-dt" id="sysmon-who">
            <thead><tr><th>User / address</th><th>Access</th><th>Location</th><th class="text-end">Requests</th><th class="text-end">Total time</th><th class="text-end">Memory, peak</th></tr></thead>
            <tbody>
            <?php foreach ($pages['by_who'] as $who => $w): ?>
              <tr><td><?= $h($who) ?></td><td><small><?= $h($w['level']) ?></small></td>
                <td><small><?= $h($w['ip'] === '127.0.0.1' || $w['ip'] === '::1' ? 'This server' : moop_geoip_label(moop_geoip_lookup((string) $w['ip']))) ?></small></td>
                <td class="text-end"><?= number_format($w['count']) ?></td>
                <td class="text-end" data-order="<?= (int) $w['total_ms'] ?>"><?= moop_monitor_fmt_ms($w['total_ms']) ?></td>
                <td class="text-end"><?= $h($w['max_mb']) ?> MB</td></tr>
            <?php endforeach; ?>
            </tbody>
            <?php $wr = $pages['by_who_rest'] ?? []; if (!empty($wr['count'])): ?>
            <tfoot><tr class="text-muted"><td>All other addresses <small>(each lighter than the <?= MOOP_METRICS_WHO_KEEP ?> heaviest listed)</small></td><td><small>PUBLIC</small></td><td></td>
                <td class="text-end"><?= number_format($wr['count']) ?></td>
                <td class="text-end"><?= moop_monitor_fmt_ms($wr['total_ms']) ?></td>
                <td class="text-end"><?= $h($wr['max_mb']) ?> MB</td></tr></tfoot>
            <?php endif; ?>
          </table>
          </div>
        </div>
      </div>
    </div>

    <!-- Slowest requests -->
    <div class="col-12">
      <div class="card adm-card h-100">
        <div class="card-header adm-head"><h5 class="mb-0">Slowest requests, <?= $span ?> <?= $sysmon_i('slowest') ?></h5></div>
        <div class="card-body">
          <p class="small text-muted">Requests over <?= MOOP_METRICS_SLOW_MS / 1000 ?> s or that failed keep their settings, including
            search words (not BLAST sequences or pasted gene lists), so you can see what went on: page loads get an <em>open</em>
            link to load them again exactly as they ran; background requests and forms show their settings instead. None yet if
            everything has been fast.</p>
          <div class="table-responsive">
          <table class="table table-sm sysmon-num">
            <thead><tr><th>When</th><th>Page</th><th class="text-end">Time</th><th>Why slow</th><th class="text-end">In database</th><th class="text-end">From disk</th>
              <th class="text-end">Memory</th><th>Who</th><th class="text-end">Status</th></tr></thead>
            <tbody>
            <?php foreach ($pages['slowest'] as $r): ?>
              <tr><td><small><?= date($range === '24h' ? 'H:i:s' : 'D j M H:i', (int) $r['ts']) ?></small></td>
                <td><code><?= $h($r['script']) ?></code>
                  <?php
                    // A link only for real pages; a background request (a search's per-organism call,
                    // AJAX) would open raw data, so its settings are shown as text instead.
                    $is_page = in_array(moop_monitor_class($r['script'], $heavy), ['page', 'heavy'], true) && strpos($r['script'], 'api/') !== 0;
                  ?>
                  <?php if (($r['params'] ?? '') !== '' && $r['method'] === 'GET' && $is_page): ?>
                    <a class="small ms-1" href="/<?= $h($site) ?>/<?= $h($r['script']) ?>?<?= $h($r['params']) ?>" target="_blank" rel="noopener"
                       title="Open this request again, with the same parameters">open <i class="fa fa-external-link-alt" aria-hidden="true"></i></a>
                  <?php elseif (($r['params'] ?? '') !== ''): ?>
                    <?php parse_str($r['params'], $pv); ?>
                    <div class="small text-muted text-break"><?php foreach ($pv as $pk => $pval): ?><span class="me-2"><?= $h($pk) ?>:
                      <strong><?= $h(is_array($pval) ? implode(', ', $pval) : $pval) ?></strong></span><?php endforeach; ?></div>
                  <?php endif; ?></td>
                <td class="text-end"><?= moop_monitor_fmt_ms($r['ms']) ?></td>
                <td><small><?= $h(moop_monitor_why_slow($r) ?? 'not measured') ?></small></td>
                <td class="text-end"><?= !empty($r['db_n']) ? moop_monitor_fmt_ms($r['db_ms']) : '—' ?></td>
                <td class="text-end"><?= ($r['disk_kb'] ?? null) === null ? '—' : moop_monitor_fmt_bytes($r['disk_kb'] * 1024) ?></td>
                <td class="text-end"><?= $h($r['peak_mb']) ?> MB</td>
                <td><small><?= $h($r['user'] !== '' ? $r['user'] : $r['ip']) ?></small></td>
                <td class="text-end"><?= (int) $r['status'] ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$pages['slowest']): ?><tr><td colspan="9" class="text-muted">Nothing logged yet.</td></tr><?php endif; ?>
            </tbody>
          </table>
          </div>
        </div>
      </div>
    </div>
  </div>

  <!-- Databases: warm or cold -->
  <?php $io = $pages['io'] ?? ['measured' => 0, 'cold' => 0, 'disk_kb' => 0]; ?>
  <div class="card adm-card mb-4" id="sysmon-warmcold">
    <div class="card-header adm-head"><h5 class="mb-0">Databases: warm or cold, <?= $span ?> <?= $sysmon_i('warmcold') ?></h5></div>
    <div class="card-body">
      <p class="small text-muted">A request is <em>warm</em> when everything it needed was already in RAM, and <em>cold</em> when it
        had to read from disk (more than <?= MOOP_METRICS_COLD_KB ?> KB). Cold requests are the slow ones on this site. The
        organisms below are where the disk reads go: together they are the part of the
        <?= isset($now['db_total_mb']) ? round($now['db_total_mb'] / 1024, 1) . ' GB of databases' : 'databases' ?> that people
        actually use — the <em>working set</em> — and that is what the RAM cache
        (<?= isset($now['cache_mb']) ? round($now['cache_mb'] / 1024, 1) . ' GB now' : '—' ?>) has to hold for the site to stay warm.</p>
      <?php if ($io['measured'] > 0): ?>
        <?php $cold_pct = round(100 * $io['cold'] / $io['measured']); ?>
        <p class="mb-2">Of <?= number_format($io['measured']) ?> requests: <strong><?= 100 - $cold_pct ?>% warm</strong>,
          <strong><?= $cold_pct ?>% cold</strong> · <?= moop_monitor_fmt_bytes($io['disk_kb'] * 1024) ?> read from disk in total.</p>
        <div class="table-responsive sysmon-usage-table">
        <table class="table table-sm sysmon-num mb-0">
          <thead><tr><th>Organism</th><th class="text-end">Requests</th><th class="text-end">Warm (from RAM)</th><th class="text-end">Cold (from disk)</th><th class="text-end">Read from disk</th></tr></thead>
          <tbody>
          <?php foreach (array_slice($pages['by_org_disk'] ?? [], 0, 20, true) as $org => $o): ?>
            <tr><td><?= $h(str_replace('_', ' ', $org)) ?></td><td class="text-end"><?= number_format($o['requests']) ?></td>
              <?php $cp = round(100 * $o['cold'] / max(1, $o['requests'])); ?>
              <td class="text-end"><?= 100 - $cp ?>%</td><td class="text-end"><?= $cp ?>%</td>
              <td class="text-end"><?= moop_monitor_fmt_bytes($o['disk_kb'] * 1024) ?></td></tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        </div>
      <?php else: ?>
        <p class="small text-muted mb-0">No measurements yet in this window (recorded from 2026-10-28).</p>
      <?php endif; ?>
    </div>
  </div>

  <?php endif; ?>
</div>

<?= $sysmon_guide ?>
