import type { ThemeConfig } from '@orbitale/svelte-admin';
import { bootstrap } from '@orbitale/svelte-admin/themes/svelte/bootstrap';
import AttendeesView from '#lib/components/admin/fields/AttendeesView.svelte';
import BoolView from '#lib/components/admin/fields/BoolView.svelte';
import ChoiceFilter from '#lib/components/admin/fields/ChoiceFilter.svelte';
import DynamicFormField from '#lib/components/admin/fields/DynamicFormField.svelte';
import EquipmentView from '#lib/components/admin/fields/EquipmentView.svelte';
import LayoutFormField from '#lib/components/admin/fields/LayoutFormField.svelte';
import LayoutView from '#lib/components/admin/fields/LayoutView.svelte';
import LinkView from '#lib/components/admin/fields/LinkView.svelte';
import MultilineView from '#lib/components/admin/fields/MultilineView.svelte';
import PasswordRulesFormField from '#lib/components/admin/fields/PasswordRulesFormField.svelte';
import RefListView from '#lib/components/admin/fields/RefListView.svelte';
import RolesView from '#lib/components/admin/fields/RolesView.svelte';
import StateView from '#lib/components/admin/fields/StateView.svelte';

/**
 * SvelteAdmin's Bootstrap 5 theme (docs/SVELTEADMIN.md §3) plus the Conventionist field and
 * filter components (`cv_*` keys, see `fields.ts`).
 */
export const adminTheme: ThemeConfig = {
	...bootstrap,
	formFields: {
		...bootstrap.formFields,
		cv_dynamic: DynamicFormField,
		cv_layout: LayoutFormField,
		cv_password: PasswordRulesFormField
	},
	viewFields: {
		...bootstrap.viewFields,
		cv_attendees: AttendeesView,
		cv_bool: BoolView,
		cv_equipment: EquipmentView,
		cv_layout: LayoutView,
		cv_link: LinkView,
		cv_multiline: MultilineView,
		cv_ref_list: RefListView,
		cv_roles: RolesView,
		cv_state: StateView
	},
	filters: {
		...bootstrap.filters,
		cv_choice: ChoiceFilter
	}
};
