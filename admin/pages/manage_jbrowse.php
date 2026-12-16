<?php
/**
 * JBROWSE MANAGEMENT - Content File
 *
 * Available variables (extracted from $data by render_display_page):
 * - $config, $site
 * - $organisms              array of ALL organism => [assemblies] on disk
 * - $registered_assemblies  array of organism => [assemblies] registered in JBrowse
 * - $registered_count       int
 * - $unregistered_assemblies array of ['organism','assembly','has_genome']
 * - $orphaned_registrations array of ['organism','assembly','reason','detail'] — registered
 *                           in JBrowse but the source data under organisms/ is gone
 * - $track_stats            ['total','by_type','by_access','warnings']
 * - $assembly_rows          one entry per registered assembly (gene sets + sheet status);
 *                           also passed to JS as jbrowseAssemblyRows, which renders the table
 */
?>

<div class="container mt-5">
  <div class="d-flex flex-wrap align-items-center gap-3 mb-3">
    <h2 class="mb-0"><i class="fa fa-dna"></i> JBrowse Track Management</h2>
    <?= help_modal_trigger('jbrowse-guide', 'How this page works') ?>
  </div>


  <!-- Quick Stats -->
  <div class="row mb-4">
    <div class="col-md-3">
      <div class="card text-center">
        <div class="card-body">
          <h3 class="text-primary"><?php echo $registered_count; ?></h3>
          <p class="mb-0">Registered Assemblies</p>
          <?php if (!empty($unregistered_assemblies)): ?>
          <small class="text-warning"><?php echo count($unregistered_assemblies); ?> unregistered</small>
          <?php endif; ?>
        </div>
      </div>
    </div>
    <div class="col-md-3">
      <div class="card text-center">
        <div class="card-body">
          <h3 class="text-success"><?php echo $track_stats['total']; ?></h3>
          <p class="mb-0">Total Tracks</p>
          <small class="text-muted">Updated: <?php echo date('M d, Y H:i'); ?></small>
        </div>
      </div>
    </div>
    <div class="col-md-3">
      <div class="card text-center">
        <div class="card-body">
          <h3 class="text-info"><?php echo count($track_stats['by_type']); ?></h3>
          <p class="mb-0">Track Types</p>
        </div>
      </div>
    </div>
    <div class="col-md-3">
      <div class="card text-center">
        <div class="card-body">
          <h3 class="<?php echo $track_stats['warnings'] > 0 ? 'text-warning' : 'text-muted'; ?>">
            <?php echo $track_stats['warnings']; ?>
          </h3>
          <p class="mb-0">Warnings</p>
        </div>
      </div>
    </div>
  </div>

  <!-- Broken registrations — source data gone. Opens expanded: this is live breakage. -->
  <?php if (!empty($orphaned_registrations)): ?>
  <div class="card mb-4 border-danger" id="orphaned-registrations">
    <div class="card-header adm-head-danger">
      <h5 class="mb-0">
        <i class="fa fa-unlink text-danger"></i> Broken Registrations
        <span class="badge bg-danger ms-2"><?= count($orphaned_registrations) ?></span>
      </h5>
    </div>
    <div class="card-body">
      <?php if (!empty($orphans_systemic)): ?>
      <div class="alert alert-danger">
        <strong><i class="fa fa-plug"></i> Do not unregister these yet.</strong>
        Every registration is reporting missing source data at the same time, which points at the
        <code>organisms/</code> directory being unavailable — an unmounted share or a wrong
        <code>organism_data</code> path — rather than at these assemblies individually. They are
        probably fine. Unregistering would mean rebuilding all of them once the data is back, so
        the buttons below are disabled until the data directory is readable again.
      </div>
      <?php endif; ?>
      <p class="text-muted">
        <i class="fa fa-exclamation-triangle text-danger"></i>
        These assemblies are registered in JBrowse, but the source data they were built from
        is gone — renamed or removed outside MOOP. The genome browser still lists them and
        their reference sequence returns <strong>404</strong> for every user who opens them.
        <br>
        Unregistering removes only what registration created (the <code>data/genomes/</code>
        link directory and the registry entry). <strong>Nothing under <code>organisms/</code>
        is touched</strong>, and any existing track configuration is kept — so if the data
        still exists under a different name, register that name below and the tracks remain.
      </p>
      <table class="table table-sm table-hover mb-0">
        <thead>
          <tr>
            <th>Organism</th>
            <th>Registered as</th>
            <th>Problem</th>
            <th style="width:130px"></th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($orphaned_registrations as $o): ?>
          <tr id="orphan-<?= htmlspecialchars($o['organism'] . '_' . $o['assembly']) ?>">
            <td class="small"><?= htmlspecialchars($o['organism']) ?></td>
            <td class="small"><code><?= htmlspecialchars($o['assembly']) ?></code></td>
            <td class="small text-muted"><?= htmlspecialchars($o['detail']) ?></td>
            <td>
              <button class="btn btn-sm btn-outline-danger unregister-assembly-btn"
                      data-organism="<?= htmlspecialchars($o['organism']) ?>"
                      data-assembly="<?= htmlspecialchars($o['assembly']) ?>"
                      <?= !empty($orphans_systemic) ? 'disabled title="Disabled while the organism data directory looks unavailable"' : '' ?>>
                <i class="fa fa-unlink"></i> Unregister
              </button>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
  <?php endif; ?>

  <!-- Register Assemblies (collapsible, starts closed) -->
  <?php if (!empty($unregistered_assemblies)): ?>
  <div class="card mb-4">
    <div class="card-header adm-head" style="cursor: pointer;" data-bs-toggle="collapse" data-bs-target="#registerAssemblies">
      <h5 class="mb-0">
        <i class="fa fa-plus-circle"></i> Register Assemblies in JBrowse
        <span class="badge bg-primary ms-2"><?php echo count($unregistered_assemblies); ?></span>
        <i class="fa fa-chevron-down float-end"></i>
      </h5>
    </div>
    <div class="collapse" id="registerAssemblies">
      <div class="card-body">
        <p class="text-muted">
          <i class="fa fa-info-circle"></i>
          These assemblies exist on disk but are not yet registered in JBrowse.
          Registering prepares genome files (FASTA index, compressed GFF) and creates the assembly config.
          After registering you are asked for that assembly's track sheet, in case it has other tracks.
        </p>
        <table class="table table-sm table-hover mb-0">
          <thead>
            <tr>
              <th>Organism</th>
              <th>Assembly</th>
              <th>genome.fa</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($unregistered_assemblies as $item): ?>
            <tr id="unregistered-row-<?php echo htmlspecialchars($item['organism'] . '_' . $item['assembly']); ?>">
              <td><?php echo htmlspecialchars($item['organism']); ?></td>
              <td><?php echo htmlspecialchars($item['assembly']); ?></td>
              <td>
                <?php if ($item['has_genome']): ?>
                  <span class="text-success"><i class="fa fa-check"></i></span>
                <?php else: ?>
                  <span class="text-danger"><i class="fa fa-times"></i> missing</span>
                <?php endif; ?>
              </td>
              <td>
                <?php if ($item['has_genome']): ?>
                <button type="button" class="btn btn-sm btn-primary" data-action="register-assembly"
                        data-organism="<?php echo htmlspecialchars($item['organism']); ?>"
                        data-assembly="<?php echo htmlspecialchars($item['assembly']); ?>">
                  <i class="fa fa-plus"></i> Register
                </button>
                <?php else: ?>
                <button class="btn btn-sm btn-secondary" disabled title="genome.fa required">Register</button>
                <?php endif; ?>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        <div id="registerLog" class="mt-3" style="display:none;">
          <pre class="border rounded p-3 bg-light mb-0" id="registerLogOutput" style="max-height:200px; overflow-y:auto;"></pre>
        </div>
      </div>
    </div>
  </div>
  <?php endif; ?>

  <!-- Assemblies & Tracks: one row per registered assembly. Rendered by js/jbrowse-admin.js
       from jbrowseAssemblyRows, so a row is redrawn in place after a sync or a sheet change. -->
  <div class="card adm-card mb-4" id="assemblyTracks">
    <div class="card-header adm-head d-flex align-items-center flex-wrap gap-2">
      <h5 class="mb-0 me-auto">
        <i class="fa fa-table"></i> Assemblies &amp; Tracks
        <span class="badge bg-secondary ms-2" id="asmRowCount"></span>
      </h5>
      <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#syncOptions">
        <i class="fa fa-sliders-h"></i> Sync options
      </button>
      <button type="button" class="btn btn-sm btn-outline-primary" id="syncAllBtn">
        <i class="fa fa-sync"></i> Sync all sheets
      </button>
    </div>
    <div class="card-body">
      <p class="text-muted small mb-2">
        Every assembly registered in JBrowse, with its gene annotation track and the Google Sheet
        that supplies its other tracks (RNA-seq, alignments…). <strong>Add sheet</strong> saves the
        link and creates the tracks in one step. Press <strong>Sync</strong> after editing a sheet.
      </p>

      <div class="collapse mb-3" id="syncOptions">
        <div class="border rounded p-3 bg-light">
          <div class="form-check">
            <input class="form-check-input" type="checkbox" id="optRewrite" checked>
            <label class="form-check-label" for="optRewrite">Rewrite existing tracks from the sheet</label>
            <small class="text-muted d-block">Rebuilds every track, which re-reads each file and is slow on a large sheet. Only needed when a row's file path, color or track type changed: names, categories, descriptions and the other columns are updated on every sync.</small>
          </div>
          <div class="form-check">
            <input class="form-check-input" type="checkbox" id="optRemove">
            <label class="form-check-label" for="optRemove">Remove tracks that are no longer in the sheet</label>
            <small class="text-muted d-block">Only tracks that came from a sheet. The gene annotation track is never removed by a sync.</small>
          </div>
          <div class="form-check">
            <input class="form-check-input" type="checkbox" id="optDryRun">
            <label class="form-check-label" for="optDryRun">Dry run (report what would change, change nothing)</label>
          </div>
        </div>
      </div>

      <div class="row g-2 align-items-center mb-2">
        <div class="col-md-5">
          <input type="search" class="form-control form-control-sm" id="asmFilter" placeholder="Filter by organism or assembly…">
        </div>
        <div class="col-md-7">
          <div class="form-check form-check-inline mb-0">
            <input class="form-check-input" type="checkbox" id="asmOnlySheet">
            <label class="form-check-label small" for="asmOnlySheet">Has a sheet</label>
          </div>
          <div class="form-check form-check-inline mb-0">
            <input class="form-check-input" type="checkbox" id="asmOnlyAttention">
            <label class="form-check-label small" for="asmOnlyAttention">Gene track needs attention</label>
          </div>
        </div>
      </div>

      <div id="asmLog" class="mb-3" style="display:none;">
        <div class="alert py-2 mb-2" id="asmLogStatus"></div>
        <pre class="border rounded p-3 bg-light small mb-0" id="asmLogOutput"
             style="max-height:260px;overflow-y:auto;white-space:pre-wrap;"></pre>
      </div>

      <div class="table-responsive" style="max-height:520px;overflow-y:auto;">
        <table class="table table-sm table-hover align-middle mb-0" id="asmTable">
          <thead class="sticky-top bg-white">
            <tr>
              <th>Organism</th>
              <th>Assembly</th>
              <th>Gene track</th>
              <th>Track sheet</th>
              <th></th>
            </tr>
          </thead>
          <tbody><!-- rendered by jbrowse-admin.js --></tbody>
        </table>
      </div>
      <p class="text-muted small mt-2 mb-0" id="asmEmpty" style="display:none;">No assemblies match.</p>
    </div>
  </div>

  <!-- Gene page picture: which tracks are drawn on gene pages (lib/gene_track_picture.php,
       js/gene-track-picture-admin.js). Closed: set up once per assembly. -->
  <div class="card adm-card mb-4" id="geneTrackPicture">
    <div class="card-header adm-head" style="cursor: pointer;" data-bs-toggle="collapse" data-bs-target="#gtpBody">
      <h5 class="mb-0">
        <i class="fa fa-image"></i> Gene page picture
        <small class="text-muted ms-2" style="font-size: 0.75rem;">(click to expand)</small>
      </h5>
    </div>
    <div class="collapse" id="gtpBody">
      <div class="card-body">
        <p class="text-muted small mb-3">
          Choose genome-browser tracks (ChIP-seq, methylation, ATAC…) to draw as a picture on this
          assembly's gene pages, around the gene. Each track gets a <strong>fixed height and scale</strong>,
          the same on every gene, so a tall peak means the same thing on every page. Only
          <strong>public</strong> bigWig and grouped tracks can be chosen: one picture is drawn per gene
          and shown to every visitor. The gene's own model is always drawn above the tracks.
          <strong>Grouped tracks are the best choice:</strong> each is drawn as one row with its replicates
          overlaid (where they agree, the signal is reproducible) and one input (control) file on top as a
          see-through dark band, so colour above the band is enrichment over the control. The full data is one
          click away in the genome browser.
        </p>

        <div class="row g-2 align-items-end mb-3">
          <div class="col-md-6">
            <label class="form-label small mb-1" for="gtpAssembly">Assembly</label>
            <select class="form-select form-select-sm" id="gtpAssembly">
              <option value="">Loading…</option>
            </select>
          </div>
        </div>

        <div id="gtpEditor" hidden>
          <div class="row g-3 mb-3">
            <div class="col-md-6">
              <div class="form-check form-switch">
                <input class="form-check-input" type="checkbox" id="gtpEnabled">
                <label class="form-check-label" for="gtpEnabled">Show the picture on this assembly's gene pages</label>
              </div>
              <small class="text-muted">Off: the settings are kept, but no gene page shows the picture.</small>
              <label class="form-label small text-muted mb-0 mt-3 d-block" for="gtpTitle">Card title on the gene page</label>
              <input type="text" class="form-control form-control-sm" id="gtpTitle">
              <small class="text-muted">Say what the rows are. "Chromatin" fits histone marks, p300 and Pol II;
                rows of RNA-seq or DNA methylation need other words.</small>
            </div>
            <div class="col-md-6">
              <div class="small mb-1">Region shown around the gene (follows the gene's strand)</div>
              <div class="row g-2">
                <div class="col-6">
                  <label class="form-label small text-muted mb-0" for="gtpUp">Upstream (before the start), bp</label>
                  <input type="number" class="form-control form-control-sm" id="gtpUp" min="0" step="500">
                </div>
                <div class="col-6">
                  <label class="form-label small text-muted mb-0" for="gtpDown">Downstream (after the end), bp</label>
                  <input type="number" class="form-control form-control-sm" id="gtpDown" min="0" step="500">
                </div>
              </div>
              <small class="text-muted" id="gtpFlankHelp"></small>
            </div>
          </div>

          <h6 class="mb-1">Tracks in the picture <span class="badge bg-secondary" id="gtpCount">0</span></h6>
          <p class="text-muted small mb-2">
            Top to bottom, as drawn. <strong>Scale maximum</strong> is the value at the top of the track:
            anything higher is cut off and marked with a red line. Use the same maximum for tracks of the
            same mark so they can be compared. To choose one, open a few typical genes in the genome
            browser and note how high the peaks reach.
          </p>
          <div class="table-responsive mb-2">
            <table class="table table-sm align-middle mb-0" id="gtpChosen">
              <thead>
                <tr>
                  <th style="width:4.5rem;">Order</th>
                  <th>Track</th>
                  <th style="width:16rem;">Label in the picture</th>
                  <th style="width:7rem;">Height (px)</th>
                  <th style="width:7.5rem;">Scale maximum</th>
                  <th style="width:6rem;">Unit</th>
                  <th style="width:3rem;"></th>
                </tr>
              </thead>
              <tbody></tbody>
            </table>
          </div>
          <p class="text-muted small" id="gtpNone">No tracks chosen yet. Add some below.</p>

          <div class="border rounded p-2 mb-3 bg-light">
            <div class="alert alert-warning small py-1 px-2 mb-2" id="gtpFull" hidden>
              The picture is full. Remove a row above to add another track.
            </div>
            <div class="row g-2 align-items-center mb-2">
              <div class="col-md-6">
                <input type="search" class="form-control form-control-sm" id="gtpSearch"
                       placeholder="Find tracks to add: name, mark, stage, lab…" aria-label="Find tracks to add">
              </div>
              <div class="col-md-4">
                <select class="form-select form-select-sm" id="gtpTechnique" aria-label="Technique">
                  <option value="">All techniques</option>
                </select>
              </div>
              <div class="col-md-2 small text-muted" id="gtpFound"></div>
            </div>
            <div style="max-height:260px;overflow-y:auto;">
              <table class="table table-sm table-hover align-middle mb-0" id="gtpCandidates">
                <tbody></tbody>
              </table>
            </div>
          </div>

          <div class="d-flex align-items-center gap-2">
            <button type="button" class="btn btn-sm btn-primary" id="gtpSave"><i class="fa fa-save"></i> Save</button>
            <span class="small" id="gtpStatus" role="status"></span>
          </div>

          <!-- Test with the SAVED settings (drawn before "Show on gene pages" is on) + empty this assembly's picture cache. -->
          <div class="border-top mt-3 pt-3">
            <h6 class="mb-1">Test the picture</h6>
            <p class="small text-muted mb-2">Draws one gene with the <strong>saved</strong> settings, so you can check heights and
              scales before turning the picture on. Pictures are kept once drawn; they are redrawn by themselves after a
              settings change, a track-sheet edit or a gene-set reload. Use <em>Redraw all pictures</em> when a track's data file
              was replaced under the same name.</p>
            <div class="row g-2 align-items-end mb-2">
              <div class="col-md-4">
                <label class="form-label small text-muted mb-0" for="gtpTestGene">Gene ID</label>
                <input type="text" class="form-control form-control-sm" id="gtpTestGene" placeholder="e.g. a gene of this assembly">
              </div>
              <div class="col-md-8 d-flex gap-2 flex-wrap">
                <button type="button" class="btn btn-sm btn-outline-primary" id="gtpTest"><i class="fa fa-image"></i> Draw test picture</button>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="gtpClear"
                        data-confirm="Forget every drawn picture of this assembly? Each is redrawn the next time a visitor asks for it.">
                  <i class="fa fa-sync-alt"></i> Redraw all pictures</button>
              </div>
            </div>
            <div class="small mb-2" id="gtpTestStatus" role="status"></div>
            <div id="gtpTestPicture" class="border rounded bg-white" hidden></div>
          </div>
        </div>
      </div>
    </div>
  </div>

  <!-- Tracks Server Configuration -->
  <div class="card mb-4">
    <div class="card-header adm-head" style="cursor: pointer;" data-bs-toggle="collapse" data-bs-target="#tracksServerConfig">
      <h5 class="mb-0">
        <i class="fa fa-server"></i> Tracks Server Configuration
        <span id="tracksServerBadge" class="badge bg-secondary ms-2">Loading...</span>
        <i class="fa fa-chevron-down float-end"></i>
      </h5>
    </div>
    <div class="collapse" id="tracksServerConfig">
      <div class="card-body">
        <p class="text-muted">
          <i class="fa fa-info-circle"></i>
          Track data files can be served from this MOOP server or a dedicated remote tracks server.
          Each file request is checked either against the visitor's login (switch below) or with a
          short-lived JWT token in its address, signed by your private key.
          The remote server only needs the <strong>public key</strong> — never share the private key.
        </p>

        <div class="border rounded p-3 mb-3">
          <div class="form-check form-switch mb-1">
            <input class="form-check-input" type="checkbox" id="sessionTrackUrls">
            <label class="form-check-label" for="sessionTrackUrls">
              <strong>Check track files against the visitor's login</strong> (recommended)
            </label>
          </div>
          <small class="text-muted d-block">
            Track and genome files on this server get plain addresses, with no token in them, so no
            token ends up in server logs, browser history or shared links. Each file is still checked:
            a visitor gets only the files in their own genome-browser setup. Pages that are already open
            keep working either way.
          </small>
          <small class="text-muted d-block mt-1" id="sessionTrackUrlsRemote" hidden></small>
          <div id="sessionTrackUrlsResult" class="small mt-2" role="status"></div>
        </div>

        <div class="row mb-3">
          <div class="col-md-6">
            <div class="card border-light bg-light p-3 mb-3">
              <h6><i class="fa fa-lock"></i> JWT Status</h6>
              <div id="jwtStatusDisplay">
                <span class="text-muted"><i class="fa fa-spinner fa-spin"></i> Checking...</span>
              </div>
              <button type="button" class="btn btn-sm btn-outline-secondary mt-2" id="testJwtBtn">
                <i class="fa fa-check-circle"></i> Test JWT Key Pair
              </button>
            </div>
          </div>
          <div class="col-md-6">
            <div class="card border-light bg-light p-3 mb-3">
              <h6><i class="fa fa-key"></i> JWT Public Key</h6>
              <p class="text-muted small mb-2">Copy this to your remote tracks server's <code>certs/jwt_public_key.pem</code></p>
              <div class="d-flex gap-2">
                <button type="button" class="btn btn-sm btn-outline-primary" id="showJwtKeyBtn">
                  <i class="fa fa-eye"></i> Show Public Key
                </button>
                <button type="button" class="btn btn-sm btn-outline-success" id="copyJwtKeyBtn">
                  <i class="fa fa-copy"></i> Copy to Clipboard
                </button>
              </div>
              <pre id="jwtPublicKeyDisplay" class="mt-2 p-2 border rounded bg-white small" style="display:none; max-height:120px; overflow-y:auto; font-size:0.7rem; word-break:break-all;"></pre>
            </div>
          </div>
        </div>

        <form id="tracksServerForm">
          <div class="mb-3 form-check form-switch">
            <input class="form-check-input" type="checkbox" id="tracksServerEnabled" name="enabled">
            <label class="form-check-label" for="tracksServerEnabled">
              <strong>Use Remote Tracks Server</strong>
              <small class="text-muted d-block">When disabled, tracks are served from this machine via <code>api/jbrowse2/tracks.php</code></small>
            </label>
          </div>

          <div id="remoteServerFields">
            <div class="mb-3">
              <label for="tracksServerUrl" class="form-label">Remote Server URL</label>
              <input type="url" class="form-control" id="tracksServerUrl" name="url"
                     placeholder="https://tracks.yourlab.edu/moop">
              <small class="text-muted">
                Include the full path prefix if the server is deployed under a subdirectory (e.g. <code>https://tracks.yourlab.edu/moop</code>, not just <code>https://tracks.yourlab.edu</code>).
                The remote server must have <code>api/jbrowse2/tracks.php</code> deployed with your JWT public key.
                Track data files go in <code>data/tracks/{organism}/{assembly}/{type}/</code>.
              </small>
            </div>

            <div class="alert alert-warning py-2">
              <i class="fa fa-exclamation-triangle"></i>
              <strong>Remote server deployment checklist:</strong>
              <ol class="mb-0 mt-2 small">
                <li>Copy <code>api/jbrowse2/tracks.php</code> and <code>lib/jbrowse/track_token.php</code> to remote server</li>
                <li>Copy <strong>only</strong> <code>certs/jwt_public_key.pem</code> (NOT the private key)</li>
                <li>Install Firebase JWT (on the remote server): <?= adm_command('composer require firebase/php-jwt') ?></li>
                <li>Place track data files in <code>data/tracks/{organism}/{assembly}/{type}/</code></li>
                <li>Add <code>data/tracks/.htaccess</code> to block direct file access</li>
                <li>Re-sync tracks from Google Sheet so URIs point to the remote server</li>
              </ol>
            </div>
          </div>

          <div class="d-flex gap-2">
            <button type="submit" class="btn btn-dark">
              <i class="fa fa-save"></i> Save Configuration
            </button>
            <button type="button" class="btn btn-outline-secondary" id="tracksServerResetBtn">
              <i class="fa fa-undo"></i> Reset
            </button>
          </div>
        </form>

        <div id="tracksServerResult" class="mt-3" style="display:none;"></div>
      </div>
    </div>
  </div>

  <!-- Track Listing -->
  <div class="card mb-4">
    <div class="card-header adm-head">
      <h5 class="mb-0"><i class="fa fa-list"></i> Track Listing</h5>
    </div>
    <div class="card-body">
      <!-- Filters -->
      <div class="row mb-3">
        <div class="col-md-3">
          <label for="filterOrganism" class="form-label">Organism</label>
          <select class="form-select" id="filterOrganism">
            <option value="">All</option>
            <?php foreach ($organisms as $org => $assemblies): ?>
            <option value="<?php echo htmlspecialchars($org); ?>"><?php echo htmlspecialchars($org); ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-3">
          <label for="filterAssembly" class="form-label">Assembly</label>
          <select class="form-select" id="filterAssembly" disabled>
            <option value="">All</option>
          </select>
        </div>
        <div class="col-md-3">
          <label for="filterType" class="form-label">Track Type</label>
          <select class="form-select" id="filterType">
            <option value="">All</option>
            <?php foreach ($track_stats['by_type'] as $type => $count): ?>
            <option value="<?php echo htmlspecialchars($type); ?>"><?php echo htmlspecialchars($type); ?> (<?php echo $count; ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-3">
          <label for="filterAccess" class="form-label">Access Level</label>
          <select class="form-select" id="filterAccess">
            <option value="">All</option>
            <?php foreach ($track_stats['by_access'] as $access => $count): ?>
            <option value="<?php echo htmlspecialchars($access); ?>"><?php echo htmlspecialchars($access); ?> (<?php echo $count; ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>

      <!-- DataTable -->
      <div class="table-responsive">
        <table id="tracksTable" class="table table-striped table-hover" style="width:100%">
          <thead>
            <tr>
              <th><input type="checkbox" id="selectAll" aria-label="Select all tracks"></th>
              <th>Track Name</th>
              <th>Organism</th>
              <th>Assembly</th>
              <th>Type</th>
              <th>Access</th>
              <th>Status</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            <!-- Populated by DataTables -->
          </tbody>
        </table>
      </div>

      <!-- Bulk Actions -->
      <div class="mt-3">
        <button class="btn btn-sm btn-outline-danger" disabled id="bulkDeleteBtn">
          <i class="fa fa-trash"></i> Delete Selected
        </button>
        <span id="selectedCount" class="ms-2 text-muted">0 selected</span>
      </div>
    </div>
  </div>

</div>

<!-- Track details modal (View Details in the track listing) -->
<div class="modal fade" id="trackDetailsModal" tabindex="-1" aria-labelledby="trackDetailsTitle" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header adm-head">
        <h5 class="modal-title" id="trackDetailsTitle">Track details</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body" id="trackDetailsBody"></div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
      </div>
    </div>
  </div>
</div>

<!-- Track sheet modal (Add sheet / Edit sheet) -->
<div class="modal fade" id="sheetModal" tabindex="-1" aria-labelledby="sheetModalTitle" aria-hidden="true">
  <div class="modal-dialog modal-lg">
    <div class="modal-content">
      <div class="modal-header adm-head">
        <h5 class="modal-title" id="sheetModalTitle">Track sheet</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <form id="sheetForm">
        <div class="modal-body">
          <div class="alert alert-success py-2" id="sheetModalIntro" style="display:none;"></div>
          <div class="mb-3">
            <label for="sheetUrl" class="form-label">Google Sheet link <span class="text-danger">*</span></label>
            <input type="text" class="form-control" id="sheetUrl" required
                   placeholder="https://docs.google.com/spreadsheets/d/…/edit#gid=…">
            <small class="text-muted">Paste the link with the right tab open — the tab is read from it.</small>
          </div>
          <div class="mb-3" style="max-width:220px;">
            <label for="sheetGid" class="form-label small text-muted mb-1">Tab id (gid), if not in the link</label>
            <input type="text" class="form-control form-control-sm" id="sheetGid" value="0" inputmode="numeric" pattern="[0-9]+">
          </div>
          <div id="sheetModalResult" style="display:none;">
            <div class="alert py-2 mb-2" id="sheetModalStatus"></div>
            <pre class="border rounded p-3 bg-light small mb-0" id="sheetModalLog"
                 style="display:none;max-height:240px;overflow-y:auto;white-space:pre-wrap;"></pre>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-outline-secondary me-auto" id="sheetTestBtn">
            <i class="fa fa-check-circle"></i> Test link
          </button>
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
          <button type="submit" class="btn btn-primary" id="sheetSaveBtn">
            <i class="fa fa-save"></i> Save &amp; sync tracks
          </button>
        </div>
      </form>
    </div>
  </div>
</div>


<!-- GFF Action Modal (Rebuild / Index Names) -->
<div class="modal fade" id="gffActionModal" tabindex="-1" aria-labelledby="gffActionModalTitle" aria-hidden="true">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="gffActionModalTitle">GFF Action</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <p id="gffActionModalDesc" class="text-muted mb-3"></p>

        <div id="gffActionAttrsGroup">
          <label for="gffActionAttrs" class="form-label fw-semibold">
            Text-index attributes
            <small class="text-muted fw-normal">(leave blank to skip indexing)</small>
          </label>
          <input type="text" class="form-control" id="gffActionAttrs"
                 value="<?= htmlspecialchars(MOOP_JBROWSE_TEXT_INDEX_ATTRIBUTES) ?>" placeholder="e.g. Name,ID,Alias,gene_id">
          <div class="form-text">Comma-separated GFF attribute names to index for feature name search.</div>
        </div>

        <div id="gffActionResult" class="mt-3" style="display:none;">
          <hr class="my-2">
          <pre id="gffActionLog"
               class="bg-light border rounded p-3 small mb-0"
               style="max-height:220px;overflow-y:auto;white-space:pre-wrap;word-break:break-all;"></pre>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal" id="gffActionCancelBtn">Cancel</button>
        <button type="button" class="btn btn-primary" id="gffActionBtn">Run</button>
      </div>
    </div>
  </div>
</div>

<?php include __DIR__ . '/guides/manage_jbrowse.php';   // the "How this page works" guide ?>
