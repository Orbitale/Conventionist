import type { Translate, TranslatePlural } from '#lib/i18n/index.ts';
import type { DeleteBlocker, KeptLayoutItem } from '#lib/types.ts';

/** `a`, `a and b`, `a, b and c` in the current language. */
export function joinList(items: string[], translate: Translate): string {
	if (items.length <= 1) {
		return items.join('');
	}
	return `${items.slice(0, -1).join(', ')} ${translate('common.and')} ${items[items.length - 1]}`;
}

/**
 * Q-23: why a deletion was refused, from the `blocking` children of a `conflict`
 * (`it is still used by 3 scheduled activities and 1 time slot.`); `null` without details.
 */
export function blockersReason(
	blocking: DeleteBlocker[] | undefined,
	translate: Translate,
	translatePlural: TranslatePlural
): string | null {
	const parts = (blocking ?? [])
		.filter((blocker) => blocker.count > 0)
		.map((blocker) => translatePlural(`errors.blocked_by.${blocker.kind}`, blocker.count));
	return parts.length > 0
		? translate('errors.delete_blocked', { list: joinList(parts, translate) })
		: null;
}

/** Q-13: the items a layout save kept although the form removed them, one line each. */
export function keptItemsLines(kept: KeptLayoutItem[], translatePlural: TranslatePlural): string[] {
	return kept.map((item) =>
		translatePlural('admin.layout.kept_item', item.time_slots_count, { label: item.label })
	);
}
