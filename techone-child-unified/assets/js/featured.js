/*
 * Featured Products slider (Elementor widget of the child theme). No libraries.
 *
 * - Slides sit in a scroll-snap track; the arrows scroll it by N slides (data-scroll).
 * - Category tabs show / hide slides (data-cats="|12|15|", data-all="1").
 * - Optional autoplay (data-autoplay, data-speed), pause on hover / focus / hidden tab, loop (data-loop).
 * - Autoplay is switched off for visitors who prefer reduced motion.
 * The pure helpers at the top are exported for the offline tests.
 */
(function (root) {
  'use strict';

  /** Does this slide belong to the tab? cat is "all" or a category id. */
  function matches(item, cat) {
    if (cat === 'all') { return item.all === '1' || item.all === 1 || item.all === true; }
    return String(item.cats || '').indexOf('|' + cat + '|') !== -1;
  }

  /** Which slides are visible for the tab (array of booleans). */
  function visibility(items, cat) {
    return items.map(function (i) { return matches(i, cat); });
  }

  /**
   * Where the next / previous click goes.
   * st = { left, max, step, loop }  (scrollLeft, maximum scrollLeft, pixels per click, loop on/off)
   * dir = 1 (next) or -1 (previous). Returns the new scrollLeft.
   */
  function target(st, dir) {
    var max = Math.max(0, st.max);
    if (dir > 0) {
      if (st.left >= max - 2) { return st.loop ? 0 : max; }
      return Math.min(max, st.left + st.step);
    }
    if (st.left <= 2) { return st.loop ? max : 0; }
    return Math.max(0, st.left - st.step);
  }

  /** Arrow states: { prev: disabled?, next: disabled? } (never disabled when looping). */
  function arrows(st) {
    if (st.loop) { return { prev: false, next: false }; }
    return { prev: st.left <= 2, next: st.left >= Math.max(0, st.max) - 2 };
  }

  var api = { matches: matches, visibility: visibility, target: target, arrows: arrows };
  if (typeof module !== 'undefined' && module.exports) { module.exports = api; }
  if (!root || !root.document) { return; }

  var doc = root.document;

  function init(el) {
    if (!el || el.getAttribute('data-apk-init') === '1') { return; }
    el.setAttribute('data-apk-init', '1');

    var track = el.querySelector('.apk-fp__track');
    var prev = el.querySelector('.apk-fp__prev');
    var next = el.querySelector('.apk-fp__next');
    var tabs = Array.prototype.slice.call(el.querySelectorAll('.apk-fp__t'));
    var items = Array.prototype.slice.call(el.querySelectorAll('.apk-fp__item'));
    if (!track) { return; }

    var loop = el.getAttribute('data-loop') === '1';
    var perClick = Math.max(1, parseInt(el.getAttribute('data-scroll'), 10) || 1);
    var timer = null;
    var paused = false;

    function state() {
      var first = items.filter(function (i) { return !i.hidden; })[0];
      var w = first ? first.getBoundingClientRect().width : track.clientWidth;
      return { left: track.scrollLeft, max: track.scrollWidth - track.clientWidth, step: Math.max(1, w * perClick), loop: loop };
    }
    function update() {
      var a = arrows(state());
      if (prev) { prev.disabled = a.prev; prev.classList.toggle('is-disabled', a.prev); }
      if (next) { next.disabled = a.next; next.classList.toggle('is-disabled', a.next); }
    }
    function go(dir) {
      var to = target(state(), dir);
      if (typeof track.scrollTo === 'function') { track.scrollTo({ left: to, behavior: 'smooth' }); } else { track.scrollLeft = to; }
    }

    if (prev) { prev.addEventListener('click', function () { go(-1); restart(); }); }
    if (next) { next.addEventListener('click', function () { go(1); restart(); }); }
    track.addEventListener('scroll', function () { root.requestAnimationFrame ? root.requestAnimationFrame(update) : update(); }, { passive: true });
    root.addEventListener('resize', update);

    tabs.forEach(function (t) {
      t.addEventListener('click', function () {
        var cat = t.getAttribute('data-cat');
        tabs.forEach(function (x) { var on = x === t; x.classList.toggle('is-active', on); x.setAttribute('aria-selected', on ? 'true' : 'false'); });
        var vis = visibility(items.map(function (i) { return { all: i.getAttribute('data-all'), cats: i.getAttribute('data-cats') }; }), cat);
        items.forEach(function (i, n) { i.hidden = !vis[n]; });
        track.scrollLeft = 0;
        update();
      });
    });

    // autoplay
    var reduce = root.matchMedia && root.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var auto = el.getAttribute('data-autoplay') === '1' && !reduce;
    var speed = Math.max(1000, parseInt(el.getAttribute('data-speed'), 10) || 4000);
    function stop() { if (timer) { root.clearInterval(timer); timer = null; } }
    function start() {
      stop();
      if (auto && !paused && !doc.hidden) {
        timer = root.setInterval(function () {
          var s = state();
          if (!loop && s.left >= s.max - 2) {
            // without loop the autoplay turns round at the end instead of stopping
            if (typeof track.scrollTo === 'function') { track.scrollTo({ left: 0, behavior: 'smooth' }); } else { track.scrollLeft = 0; }
          } else {
            go(1);
          }
        }, speed);
      }
    }
    function restart() { if (auto) { start(); } }
    if (auto && el.getAttribute('data-pause') === '1') {
      el.addEventListener('mouseenter', function () { paused = true; stop(); });
      el.addEventListener('mouseleave', function () { paused = false; start(); });
      el.addEventListener('focusin', function () { paused = true; stop(); });
      el.addEventListener('focusout', function () { paused = false; start(); });
    }
    doc.addEventListener('visibilitychange', function () { if (doc.hidden) { stop(); } else { start(); } });

    update();
    start();
  }

  function initAll(scope) {
    Array.prototype.forEach.call((scope || doc).querySelectorAll('.apk-fp'), init);
  }

  if (doc.readyState === 'loading') { doc.addEventListener('DOMContentLoaded', function () { initAll(); }); } else { initAll(); }
  // Elementor editor / live preview re-renders the widget
  root.addEventListener('elementor/frontend/init', function () {
    if (root.elementorFrontend && root.elementorFrontend.hooks) {
      root.elementorFrontend.hooks.addAction('frontend/element_ready/apk_featured.default', function ($scope) { initAll($scope && $scope[0] ? $scope[0] : undefined); });
    }
  });
  root.apkFeatured = { init: init, initAll: initAll };
})(typeof window !== 'undefined' ? window : (typeof globalThis !== 'undefined' ? globalThis : this));
