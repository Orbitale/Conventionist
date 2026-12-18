<script lang="ts">
	import { page } from '$app/state';
	import ProposalDetail from '#lib/proposals/ProposalDetail.svelte';

	const proposalId = $derived(page.params.proposalId ?? '');
</script>

{#key proposalId}<ProposalDetail {proposalId} />{/key}
