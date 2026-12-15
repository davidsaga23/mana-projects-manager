// VIDEOS ARE .MP4 ONLY (David, 2026-12-14: "let's add a lock when uploading
// videos to anima, they should be in .mp4 extension, if they're not a warning
// should trigger and no video should be able to be uploaded").
//
// A .mov is usually ProRes, which no browser plays, so the review viewer could
// only say "This browser cannot play that file" after it was already up. This
// stops it at the door, on every page: a file picked, dropped or pasted that is
// a video and not a .mp4 is refused with a warning before any page script sees
// it, so no uploader can send it.
//
// ⚠ THE SERVER IS THE LOCK, THIS IS THE WARNING. accept_upload() in
// includes/uploads.php refuses the same files, so a page without this script,
// or an old tab, still cannot store one. This only makes the refusal immediate.
//
// Listens in the CAPTURE phase on the document, so it runs before a page's own
// change / drop / paste handler and can stop it.
(function () {
  'use strict';
  var VIDEO_EXT = /\.(mov|qt|avi|mkv|webm|m4v|wmv|flv|mxf|mpg|mpeg|3gp|ogv|mts|m2ts)$/i;

  function badVideos(files) {
    var out = [];
    if (!files) return out;
    for (var i = 0; i < files.length; i++) {
      var f = files[i];
      if (!f || !f.name) continue;
      var isVideo = (f.type && f.type.indexOf('video/') === 0) || VIDEO_EXT.test(f.name);
      if (isVideo && !/\.mp4$/i.test(f.name)) out.push(f.name);
    }
    return out;
  }

  function warn(names) {
    window.alert('Videos must be .mp4 files, so nothing was uploaded.\n\n'
      + names.join('\n') + '\n\n'
      + 'Export it as an H.264 .mp4 and upload that. A .mov (ProRes) cannot be played in the browser.');
  }

  document.addEventListener('change', function (e) {
    var input = e.target;
    if (!input || input.tagName !== 'INPUT' || input.type !== 'file') return;
    var bad = badVideos(input.files);
    if (!bad.length) return;
    e.stopImmediatePropagation();
    input.value = '';            // nothing left in the box for a form to send
    warn(bad);
  }, true);

  document.addEventListener('drop', function (e) {
    var bad = badVideos(e.dataTransfer && e.dataTransfer.files);
    if (!bad.length) return;
    e.preventDefault();
    e.stopImmediatePropagation();
    warn(bad);
  }, true);

  document.addEventListener('paste', function (e) {
    var bad = badVideos(e.clipboardData && e.clipboardData.files);
    if (!bad.length) return;
    e.preventDefault();
    e.stopImmediatePropagation();
    warn(bad);
  }, true);
}());
