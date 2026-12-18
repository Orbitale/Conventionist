/** Noms courts des ressources du bénévolat (client généré). */
export type { ShiftAssignmentViewJsonld as Assignment } from '#lib/api/generated/model/shiftAssignmentViewJsonld.ts';
export type { ShiftWishViewJsonld as Wish } from '#lib/api/generated/model/shiftWishViewJsonld.ts';
export type { VolunteerAssignmentViewJsonld as PersonAssignment } from '#lib/api/generated/model/volunteerAssignmentViewJsonld.ts';
export type { VolunteerForLeadJsonld as AcceptedPerson } from '#lib/api/generated/model/volunteerForLeadJsonld.ts';
export type { VolunteerForManagerJsonld as Person } from '#lib/api/generated/model/volunteerForManagerJsonld.ts';
export type { VolunteerPostViewJsonld as Post } from '#lib/api/generated/model/volunteerPostViewJsonld.ts';
export type { VolunteerRequestForManagerJsonld as HostRequest } from '#lib/api/generated/model/volunteerRequestForManagerJsonld.ts';
export type { VolunteerShiftViewJsonld as Shift } from '#lib/api/generated/model/volunteerShiftViewJsonld.ts';
export type { VolunteerTeamViewJsonld as Team } from '#lib/api/generated/model/volunteerTeamViewJsonld.ts';
export type { VolunteerWishViewJsonld as PersonWish } from '#lib/api/generated/model/volunteerWishViewJsonld.ts';

export type AssignmentStatus = 'assigned' | 'present' | 'done' | 'absent' | 'resigned' | 'removed';
export type PersonStatus =
	'pending_confirmation' | 'pending' | 'accepted' | 'declined' | 'withdrawn';
