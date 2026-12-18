import {
	DashboardDefinition,
	Submenu,
	UrlAction,
	type AdminNotification,
	type ConfirmRequest,
	type CrudDefinition
} from '@orbitale/svelte-admin';
import { getContext, setContext } from 'svelte';
import { get } from 'svelte/store';
import { browser } from '$app/env';
import { _ as svelteAdminTranslate } from 'svelte-i18n';
import { goto } from '$app/navigation';
import { confirm } from '#lib/confirm.svelte.ts';
import { paths } from '#lib/components/public/paths.ts';
import { toast, type ToastLevel } from '#lib/toast.svelte.ts';
import { translate, type CrudContext } from './cruds/common.ts';
import { eventsCrud } from './cruds/events.ts';
import { boothsCrud, floorsCrud, roomsCrud } from './cruds/layout-cruds.ts';
import { activitiesCrud, scheduledActivitiesCrud, timeSlotsCrud } from './cruds/planning-cruds.ts';
import { usersCrud } from './cruds/users.ts';
import { venuesCrud } from './cruds/venues.ts';
import {
	volunteerPostsCrud,
	volunteersCrud,
	volunteerShiftsCrud,
	volunteerTeamsCrud
} from './cruds/volunteer-cruds.ts';
import { clearCarriedFormValues } from './carry-over.ts';
import { formGuard } from './form-guard.svelte.ts';
import { ADMIN_DICTIONARIES } from './i18n.ts';
import { entityLoadedHandler } from './loaded-entity.svelte.ts';
import { itemHref, visibleNav } from './nav.ts';
import { adminPath } from './paths.ts';
import { adminTheme } from './theme.ts';

/**
 * The Conventionist back office as a SvelteAdmin dashboard (docs/SVELTEADMIN.md §4): one crud per
 * resource, state providers/processors calling `api_call` (all three targets), the Bootstrap theme
 * with the Conventionist fields, and the app's own navigation, toasts and confirmation dialog.
 */

const NOTIFY_LEVELS: Record<AdminNotification['kind'], ToastLevel> = {
	success: 'success',
	error: 'danger',
	info: 'info',
	warning: 'warning'
};

/**
 * A message of SvelteAdmin (REVIEW-SVELTEADMIN SA-16, no guessing): `translated` messages are shown
 * as they are; other messages are keys, Conventionist ones (the cruds' labels) first, else
 * SvelteAdmin's own (generic errors…) through svelte-i18n. The cruds' own success messages are
 * toasted by the cruds themselves (`savedMessage`), already translated.
 */
export function adminText(
	key: string,
	params?: Record<string, unknown>,
	translated = false
): string {
	if (translated) {
		return key;
	}
	const text = translate()(key, params as Record<string, string | number> | undefined);
	if (text !== key) {
		return text;
	}
	try {
		return get(svelteAdminTranslate)(key, { values: params as Record<string, string> });
	} catch {
		return key;
	}
}

/** SvelteAdmin notifications → Conventionist toasts. */
export function notify(notification: AdminNotification): void {
	toast(
		adminText(notification.message, notification.params, notification.translated),
		NOTIFY_LEVELS[notification.kind]
	);
}

/** SvelteAdmin confirmations → the Conventionist dialog (Cancel focused when destructive, Q-20). */
export function confirmRequest(request: ConfirmRequest): Promise<boolean> {
	return confirm(adminText(request.message, request.params, request.translated), {
		variant: request.danger === false ? 'primary' : 'danger'
	});
}

/** SvelteAdmin navigation → SvelteKit client-side navigation (list URL state, redirects). */
export function navigate(url: string, options?: { replace?: boolean }): Promise<void> {
	// A redirect after a successful save: the form is not "dirty" any more (Q-19).
	formGuard.dirty = false;
	clearCarriedFormValues();
	// SvelteKit 3: `replace` (list URL state, Q-15) keeps the scroll position and the focus (the
	// search field while typing): `reset: false`.
	return options?.replace ? goto(url, { replace: true, reset: false }) : goto(url);
}

/** Side menu of ADM-001 (`DashboardController::configureMenuItems()`), per role and target. */
export function sideMenu(ctx: CrudContext) {
	return [
		new UrlAction('labels.back_to_website', paths.home(ctx.locale), 'fas fa-arrow-left'),
		...visibleNav(ctx.isAdmin, ctx.isWeb).map((section) => {
			const links = section.items.map(
				(item) => new UrlAction(item.label, itemHref(item, ctx.locale), item.icon)
			);
			return section.title === null
				? links
				: [new Submenu(section.title, null, links, { isOpen: true })];
		})
	].flat();
}

export function createCruds(ctx: CrudContext): CrudDefinition<unknown>[] {
	return [
		eventsCrud(ctx) as CrudDefinition<unknown>,
		venuesCrud(ctx),
		floorsCrud(ctx),
		roomsCrud(ctx),
		boothsCrud(ctx),
		activitiesCrud(ctx),
		timeSlotsCrud(ctx),
		scheduledActivitiesCrud(ctx),
		volunteerTeamsCrud(ctx),
		volunteerPostsCrud(ctx),
		volunteerShiftsCrud(ctx),
		volunteersCrud(ctx),
		...(ctx.isWeb && ctx.isAdmin ? [usersCrud(ctx)] : [])
	];
}

export function createDashboard(ctx: CrudContext): DashboardDefinition {
	const cruds = createCruds(ctx);
	return new DashboardDefinition({
		theme: adminTheme,
		adminConfig: {
			defaultLocale: ctx.locale,
			rootUrl: adminPath(ctx.locale),
			head: { brandName: 'app.name', appName: '' },
			navigate,
			notify,
			confirm: confirmRequest,
			onEntityLoaded: entityLoadedHandler(cruds)
		},
		cruds,
		sideMenu: sideMenu(ctx),
		localeDictionaries: ADMIN_DICTIONARIES
	});
}

const dashboards = new Map<string, DashboardDefinition>();

/**
 * The dashboard of a locale, role and target. In the browser it is built once (cruds are bound to
 * one dashboard); on the server every call builds a new one, so that nothing is shared between
 * the requests of different users (REVIEW-SVELTEADMIN SA-15).
 */
export function getDashboard(ctx: CrudContext): DashboardDefinition {
	if (!browser) {
		return createDashboard(ctx);
	}
	const key = `${ctx.locale}|${ctx.isAdmin ? 'admin' : 'user'}|${ctx.isWeb ? 'web' : 'local'}`;
	let dashboard = dashboards.get(key);
	if (!dashboard) {
		dashboard = createDashboard(ctx);
		dashboards.set(key, dashboard);
	}
	return dashboard;
}

const DASHBOARD_CONTEXT = Symbol('conventionist-admin-dashboard');

/** Shares the dashboard of the admin layout with its pages (built once per page, SA-15). */
export function setDashboardContext(current: () => DashboardDefinition | null): void {
	setContext(DASHBOARD_CONTEXT, current);
}

/** The dashboard of the admin layout (`setDashboardContext`), `null` before the session loads. */
export function dashboardContext(): () => DashboardDefinition | null {
	return (
		getContext<(() => DashboardDefinition | null) | undefined>(DASHBOARD_CONTEXT) ?? (() => null)
	);
}
