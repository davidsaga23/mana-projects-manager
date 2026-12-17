<?php
/**
 * Franky's tab on Reviews: the pickers, the player and the timeline strip.
 * Included by review.php, which has worked out $fShows, $fShow, $fDept, $fEp and
 * $franky (franky_playlist() in includes/franky.php). The player itself is
 * assets/franky.js, reading the playlist from the JSON block at the bottom.
 *
 * The pickers are a plain GET form, so it all works, and can be bookmarked or
 * sent, before any script runs.
 */
$fEp = $fEp ?? '';
?>
<link rel="stylesheet" href="assets/franky.css<?= asset_ver('franky.css') ?>">

<p class="lead rq-lead">
  A show's shots <strong>back to back, in shot order</strong> (SH010, SH020, SH030…), to judge them in
  context. Each shot is as long as its frame count on the Shots tab; a shot with nothing up yet is a grey gap.
  Click or drag on the timeline to move through it; the arrow keys step one frame.
</p>

<?php if (!$fShows): ?>
  <div class="empty-state"><p>There are no shows here for you yet.</p></div>
<?php else: ?>
  <form method="get" class="fk-pick" id="fkPick">
    <input type="hidden" name="tab" value="franky">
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
      <select name="fdept" onchange="this.form.submit()">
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
    <?php if ($fDept === 'auto'): ?>
      <span class="muted small fk-pick-say">Each shot plays its newest film from the furthest Department that has one.</span>
    <?php endif; ?>
  </form>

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
        <button type="button" class="fk-btn fk-open" data-fk="open" title="Open this shot in the review viewer, to leave notes"
                data-rq-open="" data-project="<?= (int)$fShow ?>" data-step="" data-item="" data-spell="">Review this shot</button>
        <button type="button" class="fk-btn fk-toggle" data-fk="info" title="Show or hide the shot, frame and status over the picture (I)"
                aria-label="Overlay" aria-pressed="true">ⓘ</button>
        <button type="button" class="fk-btn" data-fk="full" title="Full screen (F)" aria-label="Full screen">⛶</button>
      </div>
      <div class="fk-strip" id="fkStrip" aria-label="Timeline">
        <div class="fk-track" id="fkTrack"><div class="fk-head" aria-hidden="true"></div></div>
      </div>
    </div>
    <?php // THE PLAYLIST, in the page: one load, nothing fetched after it but the films.
          // JSON_HEX_* keep a "</script>" in a shot code from ending this block. ?>
    <script type="application/json" id="fkData"><?= json_encode(
        ['fps' => $franky['fps'], 'clips' => $franky['clips']],
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
    ) ?></script>
    <script src="assets/franky.js<?= asset_ver('franky.js') ?>"></script>
  <?php endif; ?>
<?php endif; ?>
