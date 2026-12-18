import { waitFor } from '@testing-library/svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { goto, type BeforeNavigate } from '$app/navigation';
import { _respond, confirmState } from '#lib/confirm.svelte.ts';
import { blockUnload, formGuard, guardNavigation, trackFormChanges } from './form-guard.svelte.ts';

vi.mock('$app/navigation', () => ({ goto: vi.fn() }));

function navigate(overrides: Partial<BeforeNavigate> = {}) {
	const cancel = vi.fn();
	guardNavigation({
		type: 'link',
		willUnload: false,
		shallow: false,
		to: { url: new URL('http://localhost/fr/admin/floors/list') },
		cancel,
		...overrides
	} as unknown as BeforeNavigate);
	return cancel;
}

/** A SvelteAdmin form as rendered by the crud page: tracked by `trackFormChanges`. */
function mountForm() {
	const holder = document.createElement('div');
	holder.innerHTML =
		'<form><input id="name"><button type="button" id="add">+</button><button type="submit" id="save">OK</button></form><a id="out">x</a>';
	document.body.append(holder);
	const detach = trackFormChanges(holder);
	return {
		holder,
		input: holder.querySelector('#name') as HTMLInputElement,
		detach: () => {
			detach();
			holder.remove();
		}
	};
}

describe('back-office unsaved changes guard (Q-19)', () => {
	let form: ReturnType<typeof mountForm>;

	beforeEach(() => {
		vi.mocked(goto).mockReset();
		if (confirmState.isOpen) {
			_respond(false);
		}
		form = mountForm();
	});

	afterEach(() => form.detach());

	it('lets the user leave a pristine form', () => {
		expect(formGuard.dirty).toBe(false);
		expect(navigate()).not.toHaveBeenCalled();
	});

	it('marks the form dirty on input and on its own buttons only', () => {
		(form.holder.querySelector('#out') as HTMLElement).click();
		(form.holder.querySelector('#save') as HTMLButtonElement).addEventListener('click', (e) =>
			e.preventDefault()
		);
		(form.holder.querySelector('#save') as HTMLElement).click();
		expect(formGuard.dirty).toBe(false);
		(form.holder.querySelector('#add') as HTMLElement).click();
		expect(formGuard.dirty).toBe(true);
	});

	it('asks before leaving a changed form, and leaves only when confirmed', async () => {
		form.input.dispatchEvent(new Event('input', { bubbles: true }));
		expect(formGuard.dirty).toBe(true);

		expect(navigate()).toHaveBeenCalled();
		await waitFor(() => expect(confirmState.isOpen).toBe(true));
		expect(confirmState.variant).toBe('danger');
		_respond(false);
		await Promise.resolve();
		expect(goto).not.toHaveBeenCalled();

		navigate();
		_respond(true);
		await waitFor(() => expect(goto).toHaveBeenCalledWith('http://localhost/fr/admin/floors/list'));
		expect(formGuard.dirty).toBe(false);
	});

	it('ignores shallow navigations and blocks closing the tab', () => {
		form.input.dispatchEvent(new Event('input', { bubbles: true }));
		expect(navigate({ shallow: true })).not.toHaveBeenCalled();
		const event = new Event('beforeunload', { cancelable: true }) as BeforeUnloadEvent;
		blockUnload(event);
		expect(event.defaultPrevented).toBe(true);
	});

	it('is clean again once the form is left (unmounted)', () => {
		form.input.dispatchEvent(new Event('input', { bubbles: true }));
		form.detach();
		expect(formGuard.dirty).toBe(false);
		form = mountForm();
	});

	it('lets a language switch of the same page through, keeping the form (QUIRKS-2 N-01)', () => {
		form.input.dispatchEvent(new Event('input', { bubbles: true }));
		const route = { id: '/[locale=locale]/admin/[crud]/[operation]' };
		const cancel = navigate({
			from: {
				route,
				params: { locale: 'en', crud: 'floors', operation: 'new' },
				url: new URL('http://localhost/en/admin/floors/new')
			},
			to: {
				route,
				params: { locale: 'fr', crud: 'floors', operation: 'new' },
				url: new URL('http://localhost/fr/admin/floors/new')
			}
		} as Partial<BeforeNavigate>);
		expect(cancel).not.toHaveBeenCalled();
		expect(confirmState.isOpen).toBe(false);
		expect(formGuard.dirty).toBe(true);
	});

	it('replays a confirmed browser Back as a history move, not a new entry (QUIRKS-2 N-02)', async () => {
		const go = vi.spyOn(history, 'go').mockImplementation(() => {});
		form.input.dispatchEvent(new Event('input', { bubbles: true }));
		expect(navigate({ type: 'popstate', delta: -1 } as Partial<BeforeNavigate>)).toHaveBeenCalled();
		await waitFor(() => expect(confirmState.isOpen).toBe(true));
		_respond(true);
		await waitFor(() => expect(go).toHaveBeenCalledWith(-1));
		expect(goto).not.toHaveBeenCalled();
		go.mockRestore();
	});
});
