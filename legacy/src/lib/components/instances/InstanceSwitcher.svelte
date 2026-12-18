<script lang="ts">
	import Dropdown from '#lib/components/Dropdown.svelte';
	import { paths } from '#lib/components/public/paths.ts';
	import { errorMessage } from '#lib/errors.ts';
	import { locale, t } from '#lib/i18n/index.ts';
	import {
		currentInstance,
		hasInstances,
		instances,
		selectInstance
	} from '#lib/instances.svelte.ts';
	import { toast } from '#lib/toast.svelte.ts';

	interface Props {
		id?: string;
		buttonClass?: string;
		end?: boolean;
	}

	let { id = 'instance-menu', buttonClass = 'nav-link', end = true }: Props = $props();

	// docs/INSTANCES.md §5: switch instance (Tauri app only), or manage them.
	let active = $derived(currentInstance());

	async function use(instanceId: string, close: () => void) {
		close();
		try {
			await selectInstance(instanceId);
		} catch (error) {
			toast(errorMessage(error, $t), 'danger');
		}
	}
</script>

{#if hasInstances() && instances.state && active}
	<Dropdown {id} label={$t('app_instances.switcher', { name: active.name })} {buttonClass} {end}>
		{#snippet button()}
			<i class="fas {active.kind === 'local' ? 'fa-mobile-screen' : 'fa-cloud'}" aria-hidden="true"
			></i>
			<span class="d-lg-none d-xl-inline ms-1">{active.name}</span>
		{/snippet}
		{#snippet children(close)}
			{#each instances.state?.instances ?? [] as instance (instance.id)}
				<li>
					{#if instance.id === active.id}
						<span class="dropdown-item active" aria-current="true">
							{instance.name}
						</span>
					{:else}
						<button type="button" class="dropdown-item" onclick={() => use(instance.id, close)}>
							{instance.name}
						</button>
					{/if}
				</li>
			{/each}
			<li><hr class="dropdown-divider" /></li>
			<li>
				<a class="dropdown-item" href={paths.instances($locale)} onclick={close}>
					<i class="fas fa-server fa-fw" aria-hidden="true"></i>
					{$t('app_instances.manage')}
				</a>
			</li>
		{/snippet}
	</Dropdown>
{/if}
