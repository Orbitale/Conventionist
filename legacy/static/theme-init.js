// Loaded synchronously by src/app.html before the app (an external file, so that the web
// target's Content-Security-Policy needs no inline script, F-17).
(function () {
	// Same storage key as src/lib/stores/theme.svelte.ts: no flash of the wrong theme.
	var mq = window.matchMedia('(prefers-color-scheme: dark)');
	function apply(e) {
		var mode = null;
		try {
			mode = localStorage.getItem('conventionist:theme');
		} catch (err) {}
		if (mode !== 'light' && mode !== 'dark') {
			mode = e.matches ? 'dark' : 'light';
		}
		document.documentElement.setAttribute('data-bs-theme', mode);
	}
	apply(mq);
	mq.addEventListener('change', apply);
})();
