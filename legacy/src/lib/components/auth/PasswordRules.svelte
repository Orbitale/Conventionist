<script lang="ts">
	import { t } from '#lib/i18n/index.ts';
	import { PASSWORD_RULES } from '#lib/types.ts';
	import { passwordRuleStates } from './password-check.ts';

	interface Props {
		/** Id of the list, to reference from the password field (`aria-describedby`). */
		id: string;
		password: string;
	}

	let { id, password }: Props = $props();

	// Q-08: the single password rule is shown before the user types, and checked as they type.
	let states = $derived(passwordRuleStates(password));
	let rules = $derived([
		{
			key: 'length',
			met: states.length,
			text: $t('password_rules.min_length', { count: PASSWORD_RULES.min_length })
		},
		{ key: 'strength', met: states.strength, text: $t('password_rules.strength') }
	]);
</script>

<div class="form-text mt-n2 mb-3" {id}>
	<p class="mb-1">{$t('password_rules.title')}</p>
	<ul class="list-unstyled mb-0">
		{#each rules as rule (rule.key)}
			<li class={rule.met ? 'text-success' : 'text-body-secondary'}>
				<i class="fas fa-fw {rule.met ? 'fa-check' : 'fa-circle-dot'}" aria-hidden="true"></i>
				{rule.text}
				<span class="visually-hidden">
					{rule.met ? $t('password_rules.met') : $t('password_rules.unmet')}
				</span>
			</li>
		{/each}
	</ul>
</div>
