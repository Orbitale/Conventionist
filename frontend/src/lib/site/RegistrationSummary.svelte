<script lang="ts">
	/** Rappel d'une inscription : séance, lieu, horaires, personnes, état. */
	import { _, locale } from 'svelte-i18n';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { longRange } from './format.ts';
	import TimezoneNotice from './TimezoneNotice.svelte';
	import type { RegistrationByLink } from './types.ts';

	let { registration }: { registration: RegistrationByLink } = $props();
</script>

<dl data-testid="registration-summary" data-status={registration.status}>
	<dt>{$_('public.manage.session')}</dt>
	<dd>
		<AppLink
			to={`/e/${registration.eventSlug}/sessions/${registration.sessionId}`}
			class="bx--link"
		>
			{registration.sessionTitle}
		</AppLink><br />
		{registration.eventName}
	</dd>
	<dt>{$_('public.manage.when')}</dt>
	<dd>{longRange(registration, registration.timezone, $locale ?? 'fr')}</dd>
	<dt>{$_('public.manage.where')}</dt>
	<dd>{registration.locationFullName}</dd>
	<dt>{$_('public.manage.who')}</dt>
	<dd>
		{$_('public.manage.people', {
			values: { name: registration.name, count: registration.partySize }
		})}
		{#if registration.companions.length > 0}<br />{registration.companions.join(', ')}{/if}
	</dd>
	<dt>{$_('public.manage.state')}</dt>
	<dd><strong>{$_(`public.manage.status.${registration.status}`)}</strong></dd>
</dl>
<TimezoneNotice timeZone={registration.timezone} at={registration.startsAt} />

<style>
	dt {
		font-size: 0.875rem;
		color: var(--cds-text-secondary, #525252);
	}
	dd {
		margin: 0 0 0.75rem;
		overflow-wrap: anywhere;
	}
	dd :global(a) {
		font-size: 1.125rem;
	}
</style>
