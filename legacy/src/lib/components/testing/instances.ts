import type { InstancesState } from '#lib/types.ts';

/** Instances of the Tauri app (docs/INSTANCES.md §2) for the component tests. */
export const LOCAL_ACTIVE: InstancesState = {
	active_id: 'i-local',
	instances: [
		{
			id: 'i-local',
			name: 'Conventionist',
			kind: 'local',
			url: null,
			created_at: '2026-01-01 10:00:00',
			logged_in: false
		},
		{
			id: 'i-remote',
			name: 'Festival 2027',
			kind: 'remote',
			url: 'https://conv.example.org',
			created_at: '2026-01-02 10:00:00',
			logged_in: true
		},
		{
			id: 'i-other',
			name: 'Brouillon',
			kind: 'local',
			url: null,
			created_at: '2026-01-03 10:00:00',
			logged_in: false
		}
	]
};

export const REMOTE_ACTIVE: InstancesState = { ...LOCAL_ACTIVE, active_id: 'i-remote' };
