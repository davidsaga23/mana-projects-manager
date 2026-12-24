<?php
/**
 * Franky: the pickers, the player and the timeline strip. Included by review.php
 * (its tab on Reviews) and by franky.php (for everybody else), with $fShows,
 * $fShow, $fDept, $fEp, $franky, $fSaves and $fSaved from franky_page_state() in
 * includes/franky.php. The player itself is assets/franky.js, reading the
 * playlist from the JSON block at the bottom.
 *
 * $fWatch (franky.php sets it) is WATCH ONLY, for artists (David, 2026-12-24):
 * no Save or Delete, no "Review this shot" (it opens the viewer that leaves
 * review notes), and no Export video (a whole show in one file to take away).
 *
 * The pickers are a plain GET form, so it all works, and can be bookmarked or
 * sent, before any script runs.
 */
$fEp = $fEp ?? '';
$fSaves = $fSaves ?? [];
$fSaved = $fSaved ?? null;
$fWatch = $fWatch ?? false;
?>
<link rel="stylesheet" href="assets/franky.css<?= asset_ver('franky.css') ?>">

<?php // No intro paragraph (David, 2026-12-17, crossed out on a screenshot): the
      // pickers and Save sit at the top, so the player starts higher up. ?>
<?php if (!$fShows): ?>
  <div class="empty-state"><p><?= $fWatch
      ? 'You are not on a running show yet, so there is nothing to watch. Production adds you to a show on its Staffing tab.'
      : 'There are no shows here for you yet.' ?></p></div>
<?php else: ?>
  <div class="fk-top">
  <form method="get" class="fk-pick" id="fkPick">
    <?php if (!$fWatch): ?><input type="hidden" name="tab" value="franky"><?php endif; ?>
    <label>Show
      <select name="show" onchange="this.form.submit()">
        <?php foreach ($fShows as $s): ?>
          <option value="<?= (int)$s['id'] ?>"<?= (int)$s['id'] === $fShow ? ' selected' : '' ?>
                  title="<?= e((string)$s['name']) ?>"><?= e((string)$s['code']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <?php // A different show starts on its own Departments: the picked one only applies here. ?>
    <label>Department
      <select name="fdept" onchange="this.form.submit()" title="Furthest along (auto): each shot plays its newest film from the furthest Department that has one">
        <option value="auto"<?= $fDept === 'auto' ? ' selected' : '' ?>>Furthest along (auto)</option>
        <?php foreach (($franky['depts'] ?? []) as $sid => $d): ?>
          <option value="<?= (int)$sid ?>"<?= (string)$sid === $fDept ? ' selected' : '' ?>><?= e($d['name']) ?> (<?= (int)$d['n'] ?>)</option>
        <?php endforeach; ?>
      </select>
    </label>
    <?php if (count($franky['episodes'] ?? []) > 1): ?>
      <label>Episode
        <select name="ep" onchange="this.form.submit()">
          <option value="">All episodes</option>
          <?php foreach ($franky['episodes'] as $ep): ?>
            <option value="<?= e($ep) ?>"<?= $ep === $fEp ? ' selected' : '' ?>><?= e($ep !== '' ? $ep : 'No episode') ?></option>
          <?php endforeach; ?>
        </select>
      </label>
    <?php endif; ?>
    <noscript><button type="submit" class="secondary">Show</button></noscript>
  </form>

  <?php // SAVED FRANKIES (David, 2026-12-17: "a save button, that will save a copy of
        // the timeline with those versions, status and so on through time ... we could
        // be able to take a look at previous frankies"). Save keeps the timeline as it
        // is now; the picker opens an earlier one; Now goes back to the live one.
        $canSave = $fShow && franky_saves_available($pdo);
        $me = current_user(); ?>
  <div class="fk-saves">
    <?php if ($fSaves): ?>
      <form method="get" class="fk-saves-pick">
        <?php if (!$fWatch): ?><input type="hidden" name="tab" value="franky"><?php endif; ?>
        <input type="hidden" name="show" value="<?= (int)$fShow ?>">
        <label>Saved Frankies
          <select name="save" onchange="this.form.submit()">
            <option value="">Now (live)</option>
            <?php foreach ($fSaves as $sv): ?>
              <option value="<?= (int)$sv['id'] ?>"<?= $fSaved && (int)$fSaved['id'] === (int)$sv['id'] ? ' selected' : '' ?>><?= e(franky_save_label($sv)) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <noscript><button type="submit" class="secondary">Open</button></noscript>
      </form>
    <?php endif; ?>
    <?php if ($fWatch): // watching only: nothing to save ?>
    <?php elseif (!$fSaved && $canSave): ?>
      <form method="post" class="fk-saves-save">
        <input type="hidden" name="action" value="franky_save">
        <input type="hidden" name="tab" value="franky">
        <input type="hidden" name="show" value="<?= (int)$fShow ?>">
        <input type="hidden" name="fdept" value="<?= e($fDept) ?>">
        <input type="hidden" name="ep" value="<?= e($fEp) ?>">
        <input type="text" name="title" maxlength="150" placeholder="Name it (optional)" aria-label="Name for this save">
        <button type="submit" title="Keep a copy of this timeline, its versions and statuses as they are now">Save this Franky</button>
      </form>
    <?php elseif (!$fSaved && $fShow): ?>
      <span class="muted small">Saving a Franky needs a database update: migration 117 in migrate.php.</span>
    <?php endif; ?>
  </div>
  </div><?php // .fk-top ?>
  <?php if ($fSaved):
      $mine = $me && $fSaved['saved_by'] !== null && (int)$fSaved['saved_by'] === (int)$me['id']; ?>
    <div class="fk-saved-banner">
      <span><strong>Saved Franky</strong> · <?= e(franky_save_label($fSaved)) ?> · <?= (int)$fSaved['shot_count'] ?> shots.
        The versions and statuses are as they were when it was saved.</span>
      <a class="fk-saved-back" href="<?= $fWatch ? 'franky.php' : 'review.php' ?>?<?= e(http_build_query(($fWatch ? [] : ['tab' => 'franky']) + ['show' => $fShow])) ?>">Back to now</a>
      <?php if (!$fWatch && ($mine || is_admin())): ?>
        <form method="post" class="fk-saved-del" onsubmit="return confirm('Delete this saved Franky? The versions themselves are not touched.');">
          <input type="hidden" name="action" value="franky_delete">
          <input type="hidden" name="tab" value="franky">
          <input type="hidden" name="show" value="<?= (int)$fShow ?>">
          <input type="hidden" name="save" value="<?= (int)$fSaved['id'] ?>">
          <button type="submit" class="secondary danger">Delete this save</button>
        </form>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <?php if (!empty($franky['error'])): ?>
    <p class="flash flash-err"><?= e($franky['error']) ?></p>
  <?php elseif (!$franky || !$franky['clips']): ?>
    <div class="empty-state"><p>This show has no shots yet. Shots are added on the show's Shots tab.</p></div>
  <?php else: ?>
    <?php // Drawn empty here; assets/franky.js builds the player and the strip. ?>
    <div class="fk" id="fk" tabindex="-1">
      <div class="fk-stage" id="fkStage">
        <video class="fk-vid" playsinline preload="metadata"></video>
        <video class="fk-vid" playsinline preload="metadata"></video>
        <img class="fk-img" alt="" hidden>
        <div class="fk-gap" hidden><span></span></div>
        <?php // The overlay: shot and version, frame, status and when it last changed. ?>
        <div class="fk-label" aria-live="polite">
          <div class="fk-ov-shot"></div>
          <div class="fk-ov-frame"></div>
          <div class="fk-ov-status" hidden></div>
        </div>
        <div class="fk-wait" hidden>Loading…</div>
      </div>
      <div class="fk-bar">
        <?php // A frame at a time either side of Play (David, 2026-12-17: "frame by frame
              // controls and be able to pass frames with the arrows"): ← → step a frame,
              // Shift + ← → a whole shot. ?>
        <button type="button" class="fk-btn" data-fk="prev" title="Previous shot (Shift + ←)" aria-label="Previous shot">⏮</button>
        <button type="button" class="fk-btn fk-frame" data-fk="fback" title="Back one frame (←)" aria-label="Back one frame">◂ 1f</button>
        <button type="button" class="fk-btn fk-play" data-fk="play" title="Play (space)" aria-label="Play">▶</button>
        <button type="button" class="fk-btn fk-frame" data-fk="ffwd" title="Forward one frame (→)" aria-label="Forward one frame">1f ▸</button>
        <button type="button" class="fk-btn" data-fk="next" title="Next shot (Shift + →)" aria-label="Next shot">⏭</button>
        <?php // The whole sequence, a line, then the shot on screen (David, 2026-12-17). ?>
        <span class="fk-time" aria-live="off">
          <span class="fk-time-seq" title="The whole sequence: shot, timecode, frame"></span>
          <span class="fk-time-shot" title="This shot: its own timecode and frame"></span>
        </span>
        <span class="fk-spacer"></span>
        <button type="button" class="fk-btn fk-toggle" data-fk="loop" title="Loop the whole sequence (L)" aria-pressed="false">⟲ Loop</button>
        <button type="button" class="fk-btn fk-toggle" data-fk="mute" title="Sound on or off (M)" aria-pressed="false">🔊</button>
        <?php if (!$fWatch): ?>
        <button type="button" class="fk-btn fk-open" data-fk="open" title="Open this shot in the review viewer, to leave notes"
                data-rq-open="" data-project="<?= (int)$fShow ?>" data-step="" data-item="" data-spell="">Review this shot</button>
        <?php endif; ?>
        <button type="button" class="fk-btn fk-toggle" data-fk="info" title="Show or hide the shot, frame and status over the picture (I)"
                aria-label="Overlay" aria-pressed="true">ⓘ</button>
        <?php if (!$fWatch): ?>
        <button type="button" class="fk-btn" data-fk="export" title="Record the whole sequence as one video file">Export video</button>
        <?php endif; ?>
        <button type="button" class="fk-btn" data-fk="full" title="Full screen (F)" aria-label="Full screen">⛶</button>
      </div>
      <div class="fk-strip" id="fkStrip" aria-label="Timeline">
        <div class="fk-track" id="fkTrack"><div class="fk-head" aria-hidden="true"></div></div>
      </div>
    </div>
    <?php // THE PLAYLIST, in the page: one load, nothing fetched after it but the films.
          // JSON_HEX_* keep a "</script>" in a shot code from ending this block. ?>
    <script type="application/json" id="fkData"><?= json_encode(
        // show and saved: only to name an exported video ("FCM_Franky_2026-12-17.mp4").
        ['fps' => $franky['fps'], 'clips' => $franky['clips'],
         'show' => (string)(array_values(array_filter($fShows, fn($x) => (int)$x['id'] === $fShow))[0]['code'] ?? ''),
         'saved' => (bool)$fSaved],
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
    ) ?></script>
    <script src="assets/franky.js<?= asset_ver('franky.js') ?>"></script>
  <?php endif; ?>
<?php endif; ?>
