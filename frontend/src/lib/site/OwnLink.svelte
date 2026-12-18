<script lang="ts">
	/** Mène à l'inscription ou à la candidature que la personne a déjà (FS INS-02, BEN-05). */
	import { _ } from 'svelte-i18n';
	import AppLink from '#lib/ui/AppLink.svelte';

	let { kind, id }: { kind: 'registration' | 'volunteering'; id: string } = $props();
</script>

<p>
	<AppLink
		to={kind === 'registration' ? `/account/registrations/${id}` : `/account/volunteering/${id}`}
		class="bx--link"
		data-testid="own-link"
	>
		{$_(kind === 'registration' ? 'public.register.seeMine' : 'public.volunteer.seeMine')}
	</AppLink>
</p>
