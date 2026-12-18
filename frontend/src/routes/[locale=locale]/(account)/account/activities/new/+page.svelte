<script lang="ts">
	/** Créer une activité (FS PROP-02) ; la proposer à un évènement est l'étape suivante. */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { createActivity } from '#lib/api/generated/endpoints/activity/activity.ts';
	import { submitting } from '#lib/account/errors.ts';
	import { navigate } from '#lib/account/navigate.ts';
	import { activityProblems, EMPTY_ACTIVITY, toActivityInput } from '#lib/activities/activity.ts';
	import ActivityFields from '#lib/activities/ActivityFields.svelte';
	import { problemTexts } from '#lib/activities/problem-texts.ts';
	import LinkButton from '#lib/site/LinkButton.svelte';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import Page from '#lib/ui/Page.svelte';

	const form = createForm({
		initial: { ...EMPTY_ACTIVITY },
		validate: (values) => problemTexts(activityProblems(values)),
		submit: (values) => submitting(api(createActivity(toActivityInput(values)))),
		onSuccess: async (activity) => {
			notifySuccess($_('activities.created', { values: { name: activity.name } }));
			await navigate(`/account/activities/${activity.id}`);
		}
	});
</script>

<Page
	title={$_('activities.new.title')}
	breadcrumb={[
		{ label: $_('account.nav.activities'), to: '/account/activities' },
		{ label: $_('activities.new.title') }
	]}
>
	<p class="intro">{$_('activities.new.intro')}</p>
	<Form {form} submitLabel={$_('activities.new.submit')}>
		<ActivityFields {form} />
		{#snippet actions()}
			<LinkButton to="/account/activities" kind="secondary">{$_('ui.confirm.cancel')}</LinkButton>
		{/snippet}
	</Form>
</Page>

<style>
	.intro {
		max-width: 44rem;
	}
</style>
