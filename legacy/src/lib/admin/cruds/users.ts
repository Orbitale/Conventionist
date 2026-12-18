import {
	CheckboxField,
	CrudDefinition,
	EmailField,
	Edit,
	List,
	New,
	TextField,
	UrlAction
} from '@orbitale/svelte-admin';
import { api_call } from '#lib/api.ts';
import type { Paginated, Role, User, UserPayload, UserUpdatePayload } from '#lib/types.ts';
import { createProcessor, createProvider, type CrudBackend } from '../crud-api.ts';
import { BoolBadgeField, DynamicField, PasswordRulesField, RolesField } from '../fields.ts';
import { adminItemUrl } from '../paths.ts';
import {
	dateTimeFormatter,
	newAction,
	redirectToView,
	formOptions,
	rowActions,
	str,
	type CrudContext
} from './common.ts';
import { editViewAction, viewOperation } from './view-actions.ts';

function roles(admin: boolean): Role[] {
	return admin ? ['ROLE_USER', 'ROLE_ADMIN'] : ['ROLE_USER'];
}

/** New user (ADM-020): empty password → invitation e-mail (Q-07, OQ-022). */
export function userPayload(data: Record<string, unknown>): UserPayload {
	return {
		username: str(data, 'username'),
		email: str(data, 'email'),
		password: str(data, 'password'),
		roles: roles(data.is_admin === true)
	};
}

/** Edit: username and e-mail are read-only, roles can only be added (BR-025). */
export function userUpdatePayload(data: Record<string, unknown>, current: User): UserUpdatePayload {
	return {
		email_confirmed: data.email_confirmed === true,
		roles: roles(data.is_admin === true || current.roles.includes('ROLE_ADMIN'))
	};
}

/** Users crud: web target, administrators only (ADM-020, D-4). */
export function usersCrud(ctx: CrudContext): CrudDefinition<unknown> {
	const backend: CrudBackend<User> = {
		list: (query) => api_call<Paginated<User>>('list_users', { ...query }),
		get: (userId) => api_call<User>('get_user', { userId }),
		toForm: (user) => ({ ...user, is_admin: user.roles.includes('ROLE_ADMIN') }),
		defaults: () => ({ is_admin: false, email_confirmed: true }),
		create: async (data) => {
			const saved = await api_call<User>('create_user', { payload: userPayload(data) });
			return saved;
		},
		update: async (userId, data) => {
			const current = await api_call<User>('get_user', { userId });
			const saved = await api_call<User>('update_user', {
				userId,
				payload: userUpdatePayload(data, current)
			});
			return saved;
		}
	};
	const formatDate = dateTimeFormatter(ctx);
	const adminRole = new DynamicField(new CheckboxField('is_admin', 'labels.role_admin'), (data) =>
		data.id && data.is_admin === true
			? { disabled: true, help: 'admin.user.roles_help' }
			: { disabled: false }
	);
	return new CrudDefinition<unknown>({
		name: 'users',
		label: { singular: 'labels.user', plural: 'admin.user.list_title' },
		operations: [
			new List(
				[
					new TextField('username', 'registration.username', { sortable: true }),
					new TextField('email', 'labels.email', { sortable: true, hideBelow: 'md' }),
					new RolesField('roles', 'labels.roles', { hideBelow: 'lg' }),
					new BoolBadgeField('email_confirmed', 'labels.email_confirmed'),
					new TextField('created_at', 'labels.created_at', {
						hideBelow: 'xl',
						sortable: true,
						formatter: formatDate
					})
				],
				rowActions(ctx, 'users'),
				{
					// The list heading is the section name, as in the earlier admin.
					title: 'admin.user.list_title',
					search: { placeholder: 'crud.search_placeholder' },
					emptyMessage: 'crud.no_results',
					pagination: { enabled: true, itemsPerPage: 20 },
					globalActions: [newAction(ctx, 'users')],
					rowLink: new UrlAction('common.view', adminItemUrl(ctx.locale, 'users', 'view')),
					itemLabel: (item: unknown) => (item as User).username
				}
			),
			new New(
				[
					new TextField('username', 'registration.username', {
						required: true,
						attributes: { maxlength: '180', autocomplete: 'off' }
					}),
					new EmailField('email', 'labels.email', {
						required: true,
						attributes: { autocomplete: 'off' }
					}),
					new PasswordRulesField('password', 'admin.user.password', {
						help: 'admin.entities.users.password_help'
					}),
					adminRole
				],
				[],
				{
					redirectTo: redirectToView(ctx, 'users'),
					...formOptions('user', true, (saved: User) => saved.username)
				}
			),
			new Edit(
				[
					new TextField('username', 'registration.username', { disabled: true }),
					new EmailField('email', 'labels.email', { disabled: true }),
					new CheckboxField('email_confirmed', 'labels.email_confirmed', { switch: true }),
					adminRole
				],
				[],
				{
					redirectTo: redirectToView(ctx, 'users'),
					...formOptions('user', false, (saved: User) => saved.username)
				}
			),
			viewOperation<User>(
				[
					new TextField('id', 'labels.id'),
					new TextField('username', 'registration.username'),
					new TextField('email', 'labels.email'),
					new RolesField('roles', 'labels.roles'),
					new BoolBadgeField('email_confirmed', 'labels.email_confirmed'),
					new TextField('created_at', 'labels.created_at', { formatter: formatDate }),
					new TextField('updated_at', 'labels.updated_at', { formatter: formatDate })
				],
				[editViewAction(ctx, 'users')],
				(user) => user.username
			)
		],
		stateProvider: createProvider(backend),
		stateProcessor: createProcessor(backend)
	});
}
