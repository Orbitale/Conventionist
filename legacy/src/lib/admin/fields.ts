import {
	BaseField,
	Filter,
	type FilterOptions,
	type FilterTheme,
	lastSubmittedValue,
	type CommonFieldOptions,
	type FieldInterface,
	type FieldOptions,
	type FormFieldTheme,
	type RawSubmittedValue,
	type ViewFieldTheme
} from '@orbitale/svelte-admin';
import type { AdminCrud } from './paths.ts';

/**
 * Conventionist field types of the SvelteAdmin back office. Their components are registered as
 * extra theme keys in `theme.ts` (the theme's `formFields`/`viewFields` maps accept any key).
 */

/** Parses a JSON hidden input; `undefined` (key left out of the payload) when empty or invalid. */
export function parseJsonInput(raw: RawSubmittedValue): unknown {
	const value = lastSubmittedValue(raw);
	if (typeof value !== 'string' || value.trim() === '') {
		return undefined;
	}
	try {
		return JSON.parse(value);
	} catch {
		return undefined;
	}
}

export type LayoutLevel = 'floors' | 'rooms' | 'booths';

export type LayoutFieldOptions = CommonFieldOptions & {
	/** What the field edits: the floors of a venue, the rooms of a floor, the booths of a room. */
	level: LayoutLevel;
};

/**
 * Nested layout editor (ADM-004, ADM-007, ADM-008, BR-039): value = editable tree
 * (`FloorNode[]`, `RoomNode[]`, `BoothNode[]` of `layout.ts`). The form component submits the
 * payload (`NestedFloorPayload[]`…) as JSON only when it changed: an absent key leaves the nested
 * items untouched. The view component shows the tree with links.
 */
export class LayoutField extends BaseField<LayoutFieldOptions> {
	readonly formComponent: FormFieldTheme = 'cv_layout';
	readonly viewComponent: ViewFieldTheme = 'cv_layout';

	constructor(name: LayoutLevel, label: string, options: Omit<LayoutFieldOptions, 'level'> = {}) {
		super(name, label, { ...options, level: name });
	}

	public parseSubmittedValue(raw: RawSubmittedValue): unknown {
		const parsed = parseJsonInput(raw);
		return Array.isArray(parsed) ? parsed : undefined;
	}
}

export type LinkFieldOptions = CommonFieldOptions & {
	/** Crud of the linked entity. */
	crud: AdminCrud;
	/** Entity key holding the linked id (default: `<name>_id` without `_name`). */
	idKey: string;
};

/** View-only: the value (a name) as a link to the view page of a related entity. */
export class LinkField extends BaseField<LinkFieldOptions> {
	readonly formComponent: FormFieldTheme = 'default';
	readonly viewComponent: ViewFieldTheme = 'cv_link';
}

export type RefListFieldOptions = CommonFieldOptions & {
	/** Crud of the listed entities (`null`: plain names, no links). */
	crud: AdminCrud | null;
};

/**
 * View-only: a list of `Ref`s (`{ id, name }`), at most 5 then "… n more items" (ADM-023), each
 * a link to its view page.
 */
export class RefListField extends BaseField<RefListFieldOptions> {
	readonly formComponent: FormFieldTheme = 'default';
	readonly viewComponent: ViewFieldTheme = 'cv_ref_list';
}

/** View-only: the state badge of a scheduled activity (`ScheduleActivityState::getCssClass()`). */
export class StateBadgeField extends BaseField<CommonFieldOptions> {
	readonly formComponent: FormFieldTheme = 'default';
	readonly viewComponent: ViewFieldTheme = 'cv_state';
}

/** View-only: a boolean as the "Yes"/"No" badge of the earlier admin. */
export class BoolBadgeField extends BaseField<CommonFieldOptions> {
	readonly formComponent: FormFieldTheme = 'default';
	readonly viewComponent: ViewFieldTheme = 'cv_bool';
}

/** View-only: multi-line text (descriptions), line breaks kept. */
export class MultilineField extends BaseField<CommonFieldOptions> {
	readonly formComponent: FormFieldTheme = 'textarea';
	readonly viewComponent: ViewFieldTheme = 'cv_multiline';
}

/**
 * A field whose options depend on the edited entity (e.g. the labels of the current creators, a
 * time slot preset by `?slot_id=`): the `cv_dynamic` component renders `base` with
 * `{ ...base.options, ...derive(data, initial) }`. A field disabled this way still submits its
 * value (hidden input).
 *
 * `derive` runs once with the initial form data, then again only when one of the `dependsOn`
 * fields changes (REVIEW-SVELTEADMIN SA-02: no reload of the choices on every keystroke). `data`
 * is the initial data plus the live values of `dependsOn`; `initial` is the initial data.
 */
export class DynamicField<O extends FieldOptions = FieldOptions> implements FieldInterface<O> {
	readonly formComponent: FormFieldTheme = 'cv_dynamic';
	readonly viewComponent: ViewFieldTheme;
	readonly name: string;
	readonly label: string;
	readonly options: O;
	/** Fields whose live value re-derives the options. */
	readonly dependsOn: readonly string[];

	constructor(
		readonly base: FieldInterface<O>,
		readonly derive: (
			data: Record<string, unknown>,
			initial: Record<string, unknown>
		) => Partial<O>,
		options: { dependsOn?: readonly string[] } = {}
	) {
		this.name = base.name;
		this.label = base.label;
		this.options = base.options;
		this.viewComponent = base.viewComponent;
		this.dependsOn = options.dependsOn ?? [];
	}

	parseSubmittedValue(raw: RawSubmittedValue): unknown {
		return this.base.parseSubmittedValue ? this.base.parseSubmittedValue(raw) : raw;
	}

	/** Data given to `derive`: the initial data with the live values of `dependsOn`. */
	derivationData(
		initial: Record<string, unknown>,
		live: Record<string, unknown>
	): Record<string, unknown> {
		const data = { ...initial };
		for (const key of this.dependsOn) {
			data[key] = live[key];
		}
		return data;
	}

	/** Changes when a `dependsOn` value changes (and only then). */
	dependencyKey(live: Record<string, unknown>): string {
		return JSON.stringify(this.dependsOn.map((key) => live[key] ?? null));
	}
}

/** Password of a new user with the live rule checklist (Q-08), empty = invitation e-mail. */
export class PasswordRulesField extends BaseField<CommonFieldOptions> {
	readonly formComponent: FormFieldTheme = 'cv_password';
	readonly viewComponent: ViewFieldTheme = 'hidden';
}

/** Options of a `ChoiceFilter`. */
export type ChoiceFilterOptions = {
	/** Options of the select (loaded once when the list is displayed). */
	choices: () => Promise<{ value: string; label: string }[]>;
	/** Label of the "no filter" option (i18n key). */
	placeholder: string;
};

/**
 * A select filter of a list (`filters[<field>]=<value>` in the URL, Q-15): the venue of the floors,
 * the event of the time slots, the event and state of the scheduled activities. Rendered by the
 * `cv_choice` filter component.
 */
export class ChoiceFilter extends Filter<FilterOptions> {
	readonly componentName: FilterTheme = 'cv_choice';

	constructor(field: string, label: string, options: ChoiceFilterOptions) {
		super(field, label, options as unknown as FilterOptions);
	}

	get choiceOptions(): ChoiceFilterOptions {
		return this.options as unknown as ChoiceFilterOptions;
	}
}

/** View-only: the attendees of a scheduled activity with their total (OQ-009, D-3). */
export class AttendeesField extends BaseField<CommonFieldOptions> {
	readonly formComponent: FormFieldTheme = 'default';
	readonly viewComponent: ViewFieldTheme = 'cv_attendees';
}

/** View-only: the roles of a user as translated badges (ADM-020). */
export class RolesField extends BaseField<CommonFieldOptions> {
	readonly formComponent: FormFieldTheme = 'default';
	readonly viewComponent: ViewFieldTheme = 'cv_roles';
}
