<?php
/**
 * ALL SITES ON THIS MACHINE — content file (controller: admin/all_sites.php).
 * Variables: $sites (each: title, base_url, here, alerts[type,label,tone,page]), $hidden, $host, $host_name
 */
$h = fn($s) => htmlspecialchars((string) $s);
$tone_icon = ['danger' => 'fa-times-circle text-danger', 'warn' => 'fa-exclamation-circle text-warning'];
?>
<div class="container mt-4">
  <div class="d-flex flex-wrap align-items-center gap-3 mb-2">
    <h1 class="mb-0"><i class="fas fa-server"></i> All sites on this machine</h1>
    <?= help_modal_trigger('allsites-guide', 'How this page works') ?>
  </div>
  <p class="text-muted">What each site needs you to look at. Each line links to the page on that site that deals with it.</p>

  <?php if ($host): ?>
  <div class="card adm-card mb-3">
    <div class="card-header adm-head adm-head-warn"><h5 class="mb-0">This machine (<?= $h($host_name) ?>)</h5></div>
    <ul class="list-group list-group-flush">
      <?php foreach ($host as $a): ?>
      <li class="list-group-item"><i class="fas <?= $tone_icon[$a['tone']] ?? '' ?> me-2"></i><?= $h($a['label']) ?></li>
      <?php endforeach; ?>
    </ul>
  </div>
  <?php endif; ?>

  <?php foreach ($sites as $s):
      $worst = in_array('danger', array_column($s['alerts'], 'tone'), true) ? 'danger' : ($s['alerts'] ? 'warn' : ''); ?>
  <div class="card adm-card mb-3">
    <div class="card-header adm-head<?= $worst ? ' adm-head-' . $worst : '' ?> d-flex flex-wrap align-items-center gap-2">
      <h5 class="mb-0 me-auto"><?= $h($s['title']) ?><?= $s['here'] ? ' <span class="badge bg-secondary fw-normal">this site</span>' : '' ?></h5>
      <a class="small" href="<?= $h($s['base_url']) ?>/admin/admin.php">Admin dashboard <i class="fas fa-external-link-alt"></i></a>
    </div>
    <?php if (!$s['alerts']): ?>
      <div class="card-body py-2"><i class="fas fa-check-circle text-success me-2"></i>Nothing needs attention.</div>
    <?php else: ?>
    <ul class="list-group list-group-flush">
      <?php foreach ($s['alerts'] as $a): ?>
      <li class="list-group-item d-flex align-items-center">
        <i class="fas <?= $tone_icon[$a['tone']] ?? '' ?> me-2"></i>
        <span class="me-auto"><?= $h($a['label']) ?></span>
        <a class="small" href="<?= $h($s['base_url'] . '/' . $a['page']) ?>">Open <i class="fas fa-arrow-right"></i></a>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>

  <?php if ($hidden): ?>
  <p class="small text-muted"><?= (int) $hidden ?> other site<?= $hidden === 1 ? '' : 's' ?> on this machine not shown: you are not an admin there under this username.</p>
  <?php endif; ?>
</div>

<?= help_modal('allsites-guide', 'All sites on this machine', [
    ['label' => 'What it shows', 'text' => 'Every MOOP site installed beside this one, with what needs attention: maintenance checks, new messages, the error log, permissions, server setup, genome browser tracks, libraries with security problems, the site-data backup and ontology builds. The OS security updates belong to the machine, so they are shown once at the top.'],
    ['label' => 'Who sees which site', 'text' => 'A site is listed only if your username is an admin in that site\'s own user list. Use the same username on each site to see them all.'],
    ['label' => 'How fresh it is', 'text' => 'Nothing is checked when this page opens: it reads what each site saved on its last maintenance run. A site\'s checks run only when one of its admins opens its pages, so a site nobody has visited shows "Last checked … ago" — open its dashboard and the figures refresh within a minute or two.'],
]) ?>
