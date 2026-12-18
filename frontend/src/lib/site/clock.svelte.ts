/** Heure courante réactive, relue chaque demi-minute : « en ce moment » suit l'horloge (PUB-07). */
export function createClock(periodMs = 30_000): { readonly now: Date } {
	// eslint-disable-next-line svelte/prefer-svelte-reactivity -- instant immuable, remplacé en entier
	let now = $state.raw(new Date());
	$effect(() => {
		// eslint-disable-next-line svelte/prefer-svelte-reactivity -- idem
		const timer = setInterval(() => (now = new Date()), periodMs);
		return () => clearInterval(timer);
	});
	return {
		get now() {
			return now;
		}
	};
}
