<?php
/**
 * FEATURED EXPRESSION EXPERIMENTS — content (no <html>/<body>; rendered via layout.php).
 * Variables from $data: $gene_sets [prefix => organism, assembly, gene_set, label, experiments
 * [slug, label, unit, groups, samples, featured, access], skipped [slug => why], example],
 * $write_error, $ov_file, $flash, $tool_on. No JavaScript: one form per gene set.
 */
$h   = fn($s) => htmlspecialchars((string) $s);
$dis = $write_error !== '' ? ' disabled' : '';
?>
<div class="container my-4">

  <div class="d-flex align-items-center gap-3 mb-3">
    <h3 class="mb-0"><i class="fa fa-chart-bar me-2" style="color:var(--moop-tool-header);"></i>Featured expression experiments</h3>
    <a href="manage_tools.php" class="btn btn-outline-secondary btn-sm ms-auto"><i class="fa fa-arrow-left me-1"></i>Manage Tools</a>
  </div>

  <p class="text-muted mb-2">
    Choose which experiments a gene page shows in its <strong>Expression</strong> section, and in what order.
    Featured experiments are shown; the others are one click away, behind <em>Show all N experiments</em>.
    With nothing featured, a gene page shows the first five, in folder order (A&ndash;Z).
    The Expression tool lists featured experiments first too.
  </p>
  <p class="text-muted small">
    Saved in <code><?= $h($ov_file) ?></code>, next to the other web-side changes to experiments. The data shipped
    from the compute box is never changed, so a new copy of an experiment keeps its place here.
    <strong>Who can see each experiment</strong> is shown here but changed in one place,
    <a href="access_overview.php#kind=kind%3Aexpression">Access Overview</a>, with everything else on the site.
    A featured experiment a visitor may not see is simply not shown to them.
  </p>

  <?php if (!$tool_on): ?>
    <div class="alert alert-light border small"><i class="fa fa-info-circle me-1"></i>The Expression tool is switched off on this
      site (<a href="manage_tools.php">Manage Tools</a>). Gene pages still show their Expression section.</div>
  <?php endif; ?>
  <?php if ($write_error !== ''): ?>
    <div class="alert alert-danger"><i class="fa fa-exclamation-triangle me-1"></i><?= $h($write_error) ?></div>
  <?php endif; ?>
  <?php if ($flash): ?>
    <div class="alert alert-<?= $h($flash['type']) ?>"><?= $flash['msg'] ?></div>
  <?php endif; ?>

  <?php if (!$gene_sets): ?>
    <div class="alert alert-light border">No gene set on this site has expression data yet. Experiments arrive from the compute box
      into <code>organisms/&lt;organism&gt;/&lt;assembly&gt;/&lt;gene set&gt;/expression/</code>.</div>
  <?php endif; ?>

  <?php foreach ($gene_sets as $prefix => $gs): $n_feat = count(array_filter(array_column($gs['experiments'], 'featured'))); ?>
  <div class="card adm-card mb-3" id="gs-<?= md5($prefix) ?>">
    <div class="card-header adm-head d-flex align-items-center flex-wrap gap-2">
      <h5 class="mb-0"><?= $h($gs['label']) ?></h5>
      <span class="badge bg-secondary"><?= count($gs['experiments']) ?> experiment<?= count($gs['experiments']) === 1 ? '' : 's' ?></span>
      <span class="small text-muted ms-auto">
        <?= $n_feat ? $n_feat . ' featured' : 'none featured &mdash; gene pages show the first five' ?>
      </span>
    </div>
    <div class="card-body">
      <?php if ($gs['experiments']): ?>
      <form method="post" action="manage_expression.php">
        <?= csrf_input_field() ?>
        <input type="hidden" name="gene_set" value="<?= $h($prefix) ?>">
        <table class="table table-sm align-middle mb-2">
          <thead class="table-light">
            <tr>
              <th style="width:6rem;">Featured</th>
              <th style="width:7rem;">Position</th>
              <th>Experiment</th>
              <th class="text-end">Conditions</th>
              <th>Unit</th>
              <th>Who can see it</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($gs['experiments'] as $e): $id = 'f-' . md5($prefix . $e['slug']); ?>
            <tr>
              <td>
                <input type="hidden" name="listed[]" value="<?= $h($e['slug']) ?>">
                <div class="form-check form-switch mb-0">
                  <input class="form-check-input" type="checkbox" role="switch" id="<?= $id ?>" name="featured[]"
                         value="<?= $h($e['slug']) ?>" <?= $e['featured'] ? 'checked' : '' ?><?= $dis ?>>
                </div>
              </td>
              <td>
                <input type="number" min="1" step="1" class="form-control form-control-sm" style="width:5rem;"
                       name="position[<?= $h($e['slug']) ?>]" value="<?= $e['featured'] ?: '' ?>"
                       aria-label="Position of <?= $h($e['label']) ?>"<?= $dis ?>>
              </td>
              <td>
                <label for="<?= $id ?>" class="mb-0"><strong><?= $h($e['label']) ?></strong></label>
                <span class="d-block small text-muted"><code><?= $h($e['slug']) ?></code></span>
              </td>
              <td class="text-end small"><?= $e['groups'] ?> <span class="text-muted">(<?= $e['samples'] ?> samples)</span></td>
              <td class="small"><?= $h($e['unit']) ?></td>
              <td class="small">
                <?php if ($e['restricted']): ?><i class="fa fa-lock text-warning me-1" title="Not everyone"></i><?php else: ?><i class="fa fa-lock-open text-muted me-1" title="Everyone"></i><?php endif; ?>
                <span title="<?= $h($e['why']) ?>"><?= $h($e['access']) ?></span>
                <a class="d-block" href="access_overview.php#<?= $h(http_build_query(['kind' => 'kind:expression', 'org' => $gs['organism'], 'q' => $e['label']], '', '&', PHP_QUERY_RFC3986)) ?>">Change <i class="fa fa-arrow-right small"></i></a>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        <div class="d-flex align-items-center flex-wrap gap-3">
          <button type="submit" class="btn btn-primary btn-sm"<?= $dis ?>><i class="fa fa-save me-1"></i>Save</button>
          <span class="small text-muted">Position 1 is shown first. Leave it blank to keep the order above.</span>
          <?php if ($gs['example'] !== ''): ?>
            <a class="small ms-auto" target="_blank" rel="noopener"
               href="<?= $h(moop_url('tools/parent.php') . '?organism=' . rawurlencode($gs['organism']) . '&uniquename=' . rawurlencode($gs['example'])) ?>#pnav-expression">
              <i class="fa fa-external-link-alt me-1"></i>See it on a gene page (<?= $h($gs['example']) ?>)</a>
          <?php endif; ?>
        </div>
      </form>
      <?php endif; ?>

      <?php if ($gs['skipped']): ?>
        <div class="alert alert-warning small mt-3 mb-0">
          <strong>Not shown anywhere &mdash; the site cannot read <?= count($gs['skipped']) === 1 ? 'this experiment' : 'these experiments' ?>:</strong>
          <ul class="mb-0">
            <?php foreach ($gs['skipped'] as $slug => $why): ?>
              <li><code><?= $h($slug) ?></code> &mdash; <?= $h($why) ?></li>
            <?php endforeach; ?>
          </ul>
          Fix it on the compute box and copy it again.
        </div>
      <?php endif; ?>
    </div>
  </div>
  <?php endforeach; ?>
</div>
