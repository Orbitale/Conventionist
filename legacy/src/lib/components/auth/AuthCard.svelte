<script lang="ts">
	import type { Snippet } from 'svelte';
	import PageTitle from '../PageTitle.svelte';

	interface Props {
		title: string;
		children: Snippet;
	}

	let { title, children }: Props = $props();
</script>

<PageTitle parts={[title]} />

<!-- Minimal layout of the account pages (legacy templates/admin/admin_minimal.html.twig). -->
<div class="row justify-content-center">
	<div class="col-sm-10 col-md-8 col-lg-6 col-xl-5">
		<div class="card shadow-sm">
			<div class="card-body p-4">
				<h1 class="h3 mb-4">{title}</h1>
				{@render children()}
			</div>
		</div>
	</div>
</div>
