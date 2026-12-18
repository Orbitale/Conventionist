import { describe, expect, it } from 'vitest';
import type { CurrentUser, Role } from '#lib/types.ts';
import matrix from '../../../tests/contract/permissions.json';
import { contextFor } from '#lib/server/db/testing.ts';
import {
	denyUnlessGranted,
	isAdmin,
	isGranted,
	ownerScope,
	requireUser,
	type Permission,
	type Subject
} from './permissions.ts';

type MatrixUser = { id: string; roles: string[] } | null;

function toUser(user: MatrixUser): CurrentUser | null {
	if (!user) {
		return null;
	}
	const roles = user.roles as Role[];
	return {
		id: user.id,
		username: user.id,
		email: `${user.id}@test.localhost`,
		roles,
		locale: 'fr',
		timezone: 'Europe/Paris',
		is_admin: roles.includes('ROLE_ADMIN')
	};
}

const users = matrix.users as Record<string, MatrixUser>;

describe('permission matrix (tests/contract/permissions.json, shared with Rust)', () => {
	it.each(matrix.cases.map((c) => [c.permission, c.user, c.note ?? '', c] as const))(
		'%s for %s (%s)',
		(_permission, _user, _note, c) => {
			const subject = (c.subject ?? undefined) as Subject | undefined;
			expect(isGranted(toUser(users[c.user]), c.permission as Permission, subject)).toBe(
				c.expected
			);
		}
	);
});

describe('helpers', () => {
	const admin = toUser(users.admin)!;
	const owner = toUser(users.owner)!;

	it('detects admins', () => {
		expect(isAdmin(admin)).toBe(true);
		expect(isAdmin(owner)).toBe(false);
		expect(isAdmin(null)).toBe(false);
	});

	it('scopes lists to the creator, except for admins', () => {
		expect(ownerScope(admin)).toBeNull();
		expect(ownerScope(owner)).toBe('u-owner');
	});

	it('throws the matching errors', () => {
		expect(() => requireUser(contextFor(null))).toThrow(
			expect.objectContaining({ code: 'unauthenticated' })
		);
		expect(() =>
			denyUnlessGranted(contextFor(owner), 'venue.delete', { creator_ids: ['u-owner'] })
		).toThrow(expect.objectContaining({ code: 'forbidden' }));
		expect(denyUnlessGranted(contextFor(owner), 'venue.edit', { creator_ids: ['u-owner'] })).toBe(
			owner
		);
	});
});
