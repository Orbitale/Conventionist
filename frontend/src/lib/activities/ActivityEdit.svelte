<script lang="ts">
	/**
	 * Modification d'une activité. Si des séances sont déjà placées, les champs publics changés
	 * partent en validation chez l'organisation (PROP-14) : c'est dit avant ET après l'envoi.
	 */
	import { untrack } from 'svelte';
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { getActivity, updateActivity } from '#lib/api/generated/endpoints/activity/activity.ts';
	import { submitting } from '#lib/account/errors.ts';
	import { navigate } from '#lib/account/navigate.ts';
	import Notice from '#lib/account/Notice.svelte';
	import type { MyActivity } from '#lib/account/types.ts';
	import LinkButton from '#lib/site/LinkButton.svelte';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import {
		activityProblems,
		activityValues,
		changesPublicFields,
		toActivityInput
	} from './activity.ts';
	import ActivityFields from './ActivityFields.svelte';
	import { problemTexts } from './problem-texts.ts';

	let { activity, onreload }: { activity: MyActivity; onreload: () => Promise<void> } = $props();

	let version = untrack(() => activity.version);
	let saved = untrack(() => activityValues(activity));

	const form = createForm({
		initial: untrack(() => activityValues(activity)),
		validate: (values) => problemTexts(activityProblems(values)),
		submit: (values) =>
			submitting(api(updateActivity(activity.id, { ...toActivityInput(values), version }))),
		onSuccess: async (next, values) => {
			const reviewed = next.pendingUpdateCount > 0 && changesPublicFields(saved, values);
			notifySuccess(
				$_('activities.saved', { values: { name: next.name } }),
				reviewed ? $_('activities.edit.reviewed') : undefined
			);
			await navigate(`/account/activities/${activity.id}`);
		}
	});

	async function reload() {
		const fresh = await api(getActivity(activity.id));
		version = fresh.version;
		saved = activityValues(fresh);
		form.reset(activityValues(fresh));
		await onreload();
	}
</script>

{#if activity.sessionCount > 0}
	<Notice title={$_('activities.edit.reviewTitle')} testid="review-notice">
		<p>{$_('activities.edit.reviewText')}</p>
	</Notice>
{/if}
<Form {form} onreload={reload}>
	<ActivityFields {form} />
	{#snippet actions()}
		<LinkButton to={`/account/activities/${activity.id}`} kind="secondary">
			{$_('ui.confirm.cancel')}
		</LinkButton>
	{/snippet}
</Form>
