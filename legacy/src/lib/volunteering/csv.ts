import type { VolunteeringOverview } from '#lib/types.ts';
import { formatDate, formatTime } from '#lib/utils/format.ts';
import { formatMinutes } from './planning.ts';

/**
 * Client-side CSV exports of the "Bénévolat" page (V-16): built from `get_volunteering_overview`,
 * nothing is sent to a server. RFC 4180 (CRLF, `"` doubled, fields quoted when needed), with a
 * UTF-8 BOM so that spreadsheets read the accents.
 */

type Translate = (key: string, params?: Record<string, string | number>) => string;

export function csvField(value: string | number | null | undefined): string {
	const text = value === null || value === undefined ? '' : String(value);
	return /[",;\r\n]/.test(text) || /^\s|\s$/.test(text) ? `"${text.replace(/"/g, '""')}"` : text;
}

export function toCsv(rows: (string | number | null | undefined)[][]): string {
	return `﻿${rows.map((row) => row.map(csvField).join(',')).join('\r\n')}\r\n`;
}

/** One row per assignment (shifts without anyone get one empty row): the planning to print. */
export function planningCsv(overview: VolunteeringOverview, locale: string, t: Translate): string {
	const rows: (string | number | null)[][] = [
		[
			t('volunteering.csv.date'),
			t('volunteering.csv.start'),
			t('volunteering.csv.end'),
			t('volunteering.team'),
			t('volunteering.post'),
			t('labels.booth'),
			t('volunteering.volunteer'),
			t('labels.email'),
			t('volunteering.fields.phone'),
			t('volunteering.csv.assignment_status'),
			t('volunteering.csv.checked_in_at'),
			t('volunteering.csv.checked_out_at'),
			t('volunteering.csv.no_show')
		]
	];
	const volunteers = new Map(overview.volunteers.map((v) => [v.id, v]));
	for (const shift of overview.shifts) {
		const base = [
			formatDate(shift.starts_at, locale),
			formatTime(shift.starts_at, locale),
			formatTime(shift.ends_at, locale),
			shift.team_name,
			shift.post_name,
			shift.booth_label
		];
		if (shift.assignments.length === 0) {
			rows.push([...base, '', '', '', '', '', '', '']);
		}
		for (const assignment of shift.assignments) {
			const volunteer = volunteers.get(assignment.volunteer_id);
			rows.push([
				...base,
				assignment.volunteer_name,
				volunteer?.email ?? '',
				volunteer?.phone ?? '',
				t(`volunteering.assignment_status.${assignment.status}`),
				assignment.checked_in_at ? formatTime(assignment.checked_in_at, locale) : '',
				assignment.checked_out_at ? formatTime(assignment.checked_out_at, locale) : '',
				assignment.no_show ? t('common.yes') : ''
			]);
		}
	}
	return toCsv(rows);
}

/** One row per application. */
export function volunteersCsv(overview: VolunteeringOverview, t: Translate): string {
	const rows: (string | number | null)[][] = [
		[
			t('labels.name'),
			t('labels.email'),
			t('volunteering.fields.phone'),
			t('volunteering.fields.status'),
			t('volunteering.fields.preferred_teams'),
			t('volunteering.fields.skills'),
			t('volunteering.shifts'),
			t('volunteering.fields.waitlisted'),
			t('volunteering.fields.planned_hours'),
			t('volunteering.fields.worked_hours')
		]
	];
	for (const volunteer of overview.volunteers) {
		rows.push([
			volunteer.name,
			volunteer.email,
			volunteer.phone,
			t(`volunteering.status.${volunteer.status}`),
			volunteer.teams.map((team) => team.name).join(', '),
			volunteer.skills.join(', '),
			volunteer.confirmed_count,
			volunteer.waitlisted_count,
			formatMinutes(volunteer.planned_minutes),
			formatMinutes(volunteer.worked_minutes)
		]);
	}
	return toCsv(rows);
}

/** One row per shift with its fill (BR-V-15). */
export function shiftsCsv(overview: VolunteeringOverview, locale: string, t: Translate): string {
	const rows: (string | number | null)[][] = [
		[
			t('volunteering.csv.date'),
			t('volunteering.csv.start'),
			t('volunteering.csv.end'),
			t('volunteering.team'),
			t('volunteering.post'),
			t('volunteering.fields.min_volunteers'),
			t('volunteering.fields.max_volunteers'),
			t('volunteering.csv.confirmed'),
			t('volunteering.fields.waitlisted'),
			t('volunteering.fields.fill')
		]
	];
	for (const shift of overview.shifts) {
		rows.push([
			formatDate(shift.starts_at, locale),
			formatTime(shift.starts_at, locale),
			formatTime(shift.ends_at, locale),
			shift.team_name,
			shift.post_name,
			shift.min_volunteers,
			shift.max_volunteers,
			shift.confirmed_count,
			shift.waitlisted_count,
			t(`volunteering.fill.${shift.fill_status}`)
		]);
	}
	return toCsv(rows);
}

/** `volunteers-tdc-planning.csv`. */
export function csvFileName(slug: string, kind: string): string {
	return `volunteers-${slug || 'event'}-${kind}.csv`;
}

/** Saves a CSV through a temporary `<a download>` (browser, demo and the Tauri webview). */
export function downloadCsv(fileName: string, content: string): void {
	const url = URL.createObjectURL(new Blob([content], { type: 'text/csv;charset=utf-8' }));
	const link = document.createElement('a');
	link.href = url;
	link.download = fileName;
	link.rel = 'noopener';
	document.body.append(link);
	link.click();
	link.remove();
	setTimeout(() => URL.revokeObjectURL(url), 0);
}
