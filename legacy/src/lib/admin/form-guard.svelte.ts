import { get } from 'svelte/store';
import { goto, type BeforeNavigate } from '$app/navigation';
import { confirm } from '#lib/confirm.svelte.ts';
import { t } from '#lib/i18n/index.ts';
import { isLocaleSwitch } from './locale-switch.ts';

/**
 * Q-19: unsaved changes of a back-office form are not lost silently. SvelteAdmin forms have no
 * dirty tracking: the crud page marks the form dirty on any input/change (or click on one of its
 * `type="button"` buttons: add/remove a floor, a creator, equipment…), and the guard asks before
 * leaving. Programmatic navigations of SvelteAdmin (redirect after a successful save, list URL
 * state) go through `navigate()` of `dashboard.ts`, which clears the flag first.
 */
export const formGuard: { dirty: boolean } = $state({ dirty: false });

/** Marks the form dirty when the event is an edit of one of its fields. */
export function markDirty(event: Event): void {
	const target = event.target as HTMLElement | null;
	if (!target?.closest('form')) {
		return;
	}
	if (event.type === 'click' && !target.closest('button[type="button"]')) {
		return;
	}
	formGuard.dirty = true;
}

/** `{@attach trackFormChanges}` on the element holding a form. */
export function trackFormChanges(element: HTMLElement): () => void {
	formGuard.dirty = false;
	const events = ['input', 'change', 'click'] as const;
	for (const name of events) {
		element.addEventListener(name, markDirty);
	}
	return () => {
		for (const name of events) {
			element.removeEventListener(name, markDirty);
		}
		formGuard.dirty = false;
	};
}

/**
 * `beforeNavigate` handler of a back-office form page (Q-19). Shallow navigations only update the
 * URL, closing the tab is handled by `beforeunload` (`blockUnload`), and a language switch of the
 * same page keeps the form and what was typed (QUIRKS-2 N-01). Otherwise the navigation is
 * cancelled and replayed once the user confirms; Back/Forward is replayed as a history move, so
 * that no entry is added (N-02).
 */
export function guardNavigation(navigation: BeforeNavigate): void {
	if (
		!formGuard.dirty ||
		navigation.shallow ||
		navigation.type === 'leave' ||
		isLocaleSwitch(navigation.from, navigation.to)
	) {
		return;
	}
	navigation.cancel();
	if (navigation.willUnload) {
		return;
	}
	const target = navigation.to?.url;
	const delta = navigation.type === 'popstate' ? navigation.delta : null;
	const translate = get(t);
	void confirm(translate('crud.unsaved_confirm'), {
		variant: 'danger',
		confirmLabel: translate('crud.unsaved_leave')
	}).then((leave) => {
		if (!leave) {
			return;
		}
		formGuard.dirty = false;
		if (delta) {
			history.go(delta);
		} else if (target) {
			void goto(target.href);
		}
	});
}

/** `beforeunload`: closing the tab of a changed form asks the browser's confirmation. */
export function blockUnload(event: BeforeUnloadEvent): void {
	if (formGuard.dirty) {
		event.preventDefault();
	}
}
