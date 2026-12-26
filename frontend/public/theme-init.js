/* CSP-safe pre-paint theme initializer (no inline script required). */
(function () {
  try {
    var PREF_KEY = 'wifiroam_theme_preference';
    var LEGACY_KEY = 'wifiroam_theme_mode';
    var stored = window.localStorage ? window.localStorage.getItem(PREF_KEY) : null;
    if (!stored && window.localStorage) {
      var legacy = window.localStorage.getItem(LEGACY_KEY);
      if (legacy === 'night') stored = 'dark';
      else if (legacy === 'day') stored = 'light';
    }
    var pref = stored === 'light' || stored === 'dark' || stored === 'system' ? stored : 'system';
    var systemDark =
      typeof window.matchMedia === 'function' &&
      window.matchMedia('(prefers-color-scheme: dark)').matches;
    var effective = pref === 'system' ? (systemDark ? 'night' : 'day') : pref === 'dark' ? 'night' : 'day';
    var root = document.documentElement;
    root.setAttribute('data-theme', effective);
    root.setAttribute('data-theme-preference', pref);
    if (effective === 'night') {
      root.classList.add('dark');
    } else {
      root.classList.remove('dark');
    }
  } catch (_e) {
    document.documentElement.setAttribute('data-theme', 'day');
    document.documentElement.setAttribute('data-theme-preference', 'light');
  }
})();
