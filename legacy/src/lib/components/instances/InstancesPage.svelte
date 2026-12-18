<script lang="ts">
	import PageTitle from '#lib/components/PageTitle.svelte';
	import Spinner from '#lib/components/display/Spinner.svelte';
	import { errorMessage } from '#lib/errors.ts';
	import { t } from '#lib/i18n/index.ts';
	import { instances, selectInstance } from '#lib/instances.svelte.ts';
	import { toast } from '#lib/toast.svelte.ts';
	import type { Instance } from '#lib/types.ts';
	import InstanceFormModal from './InstanceFormModal.svelte';
	import InstanceRemoveModal from './InstanceRemoveModal.svelte';

	// docs/INSTANCES.md §5: the instances of the Tauri app (list, add, edit, delete, use).
	let editing: Instance | 'new' | null = $state(null);
	let removing: Instance | null = $state(null);
	let selecting: string | null = $state(null);

	let list = $derived(instances.state);

	async function use(instance: Instance) {
		selecting = instance.id;
		try {
			// Full reload of the app on `/` once selected.
			await selectInstance(instance.id);
		} catch (error) {
			toast(errorMessage(error, $t), 'danger');
			selecting = null;
		}
	}

	function saved(instance: Instance) {
		toast(
			$t(editing === 'new' ? 'app_instances.added' : 'app_instances.saved', { name: instance.name })
		);
		editing = null;
	}

	function removed(instance: Instance) {
		toast($t('app_instances.removed', { name: instance.name }));
		removing = null;
	}
</script>

<PageTitle parts={[$t('app_instances.title')]} />

<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
	<h1 class="me-auto mb-0">{$t('app_instances.title')}</h1>
	<button type="button" class="btn btn-primary" onclick={() => (editing = 'new')}>
		<i class="fas fa-plus" aria-hidden="true"></i>
		{$t('app_instances.add')}
	</button>
</div>
<p class="text-body-secondary">{$t('app_instances.help')}</p>

{#if !instances.loaded}
	<Spinner />
{:else if !list}
	<div class="alert alert-danger" role="alert">{$t('errors.internal')}</div>
{:else}
	<ul class="list-group" aria-label={$t('app_instances.list')}>
		{#each list.instances as instance (instance.id)}
			{@const active = instance.id === list.active_id}
			<li class="list-group-item d-flex flex-wrap align-items-center gap-2" aria-current={active}>
				<div class="me-auto">
					<div class="fw-semibold">
						<i
							class="fas fa-fw {instance.kind === 'local' ? 'fa-mobile-screen' : 'fa-cloud'}"
							aria-hidden="true"
						></i>
						{instance.name}
						{#if active}
							<span class="badge text-bg-success ms-1">{$t('app_instances.active')}</span>
						{/if}
						{#if instance.logged_in}
							<span class="badge text-bg-info ms-1">{$t('app_instances.logged_in')}</span>
						{/if}
					</div>
					<div class="small text-body-secondary text-break">
						{`${$t(`app_instances.kind.${instance.kind}`)}${instance.url ? ` · ${instance.url}` : ''}`}
					</div>
				</div>
				<div class="d-flex flex-wrap gap-2">
					{#if !active}
						<button
							type="button"
							class="btn btn-sm btn-primary"
							disabled={selecting !== null}
							aria-label={$t('app_instances.use_named', { name: instance.name })}
							onclick={() => use(instance)}
						>
							{#if selecting === instance.id}
								<span class="spinner-border spinner-border-sm" aria-hidden="true"></span>
							{:else}
								<i class="fas fa-right-to-bracket" aria-hidden="true"></i>
							{/if}
							{$t('app_instances.use')}
						</button>
					{/if}
					<button
						type="button"
						class="btn btn-sm btn-outline-secondary"
						aria-label={$t('app_instances.edit_named', { name: instance.name })}
						onclick={() => (editing = instance)}
					>
						<i class="fas fa-pen" aria-hidden="true"></i>
						{$t('common.edit')}
					</button>
					<!-- docs/INSTANCES.md §1: the active instance cannot be deleted. -->
					<button
						type="button"
						class="btn btn-sm btn-outline-danger"
						disabled={active}
						title={active ? $t('app_instances.active_not_removable') : undefined}
						aria-label={$t('app_instances.remove_named', { name: instance.name })}
						onclick={() => (removing = instance)}
					>
						<i class="fas fa-trash" aria-hidden="true"></i>
						{$t('common.delete')}
					</button>
				</div>
			</li>
		{/each}
	</ul>
{/if}

{#if editing}
	<InstanceFormModal
		instance={editing === 'new' ? null : editing}
		onSaved={saved}
		onClose={() => (editing = null)}
	/>
{/if}
{#if removing}
	<InstanceRemoveModal instance={removing} onRemoved={removed} onClose={() => (removing = null)} />
{/if}
