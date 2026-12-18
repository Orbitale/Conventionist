import { theme } from '#lib/ui/theme.svelte.ts';
import { native } from './native.ts';

/** Barres du système (heure, gestes) aux couleurs du thème, y compris quand il change. */
export function followTheme(): void {
	$effect.root(() => {
		$effect(() => {
			void native.setBars(theme.dark).catch(() => undefined);
		});
	});
}
