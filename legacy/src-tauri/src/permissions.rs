//! Authorization rules: port of `src/lib/backend/permissions.ts` (itself a port of the legacy
//! `src/Security/Voter/*` and of the "creators" restrictions of the EasyAdmin controllers).
//! Pure functions, no database access: commands load the subject's creators, then ask. Both
//! implementations are tested with the same matrix, `tests/contract/permissions.json`.

use serde::Deserialize;

use crate::context::Ctx;
use crate::entities::users::CurrentUser;
use crate::error::{AppError, AppResult};

#[derive(Debug, Clone, Copy, PartialEq, Eq, Deserialize)]
pub enum Permission {
    #[serde(rename = "venue.create")]
    VenueCreate,
    #[serde(rename = "venue.view")]
    VenueView,
    #[serde(rename = "venue.edit")]
    VenueEdit,
    #[serde(rename = "venue.delete")]
    VenueDelete,
    #[serde(rename = "event.create")]
    EventCreate,
    #[serde(rename = "event.view")]
    EventView,
    #[serde(rename = "event.edit")]
    EventEdit,
    #[serde(rename = "event.delete")]
    EventDelete,
    #[serde(rename = "activity.create")]
    ActivityCreate,
    #[serde(rename = "activity.view")]
    ActivityView,
    #[serde(rename = "activity.edit")]
    ActivityEdit,
    #[serde(rename = "activity.delete")]
    ActivityDelete,
    #[serde(rename = "time_slot.view")]
    TimeSlotView,
    #[serde(rename = "time_slot.edit")]
    TimeSlotEdit,
    #[serde(rename = "time_slot.delete")]
    TimeSlotDelete,
    #[serde(rename = "scheduled_activity.view")]
    ScheduledActivityView,
    #[serde(rename = "scheduled_activity.validate")]
    ScheduledActivityValidate,
    #[serde(rename = "scheduled_activity.delete")]
    ScheduledActivityDelete,
    #[serde(rename = "user.manage")]
    UserManage,
    // Volunteer management (docs/VOLUNTEERS.md C.2): owner checks whose subject `creator_ids` are
    // the event's creators (`volunteering.manage`), + the team's leads (`volunteer_team.manage`),
    // + the leads of every team of the event (`volunteer.view`).
    #[serde(rename = "volunteering.manage")]
    VolunteeringManage,
    #[serde(rename = "volunteer_team.manage")]
    VolunteerTeamManage,
    #[serde(rename = "volunteer.view")]
    VolunteerView,
}

impl Permission {
    fn is_admin_only(self) -> bool {
        matches!(
            self,
            Permission::VenueDelete
                | Permission::EventDelete
                | Permission::ActivityDelete
                | Permission::TimeSlotDelete
                | Permission::ScheduledActivityDelete
                | Permission::UserManage
        )
    }

    fn is_any_user(self) -> bool {
        matches!(
            self,
            Permission::VenueCreate | Permission::EventCreate | Permission::ActivityCreate
        )
    }
}

/// What a permission is checked against. `creator_ids` are the ids of the users owning the object:
/// venue / floor / room / booth → the venue's creators; event / time slot → the event's creators;
/// activity → the activity's creators; scheduled activity → the event's creators, plus its
/// submitter and `schedule_state`.
#[derive(Debug, Clone, Default, PartialEq, Deserialize)]
pub struct Subject {
    pub creator_ids: Vec<String>,
    #[serde(default)]
    pub submitted_by_id: Option<String>,
    #[serde(default)]
    pub schedule_state: Option<String>,
}

impl Subject {
    pub fn creators(creator_ids: &[String]) -> Self {
        Subject {
            creator_ids: creator_ids.to_vec(),
            ..Subject::default()
        }
    }
}

pub fn is_admin(user: Option<&CurrentUser>) -> bool {
    user.is_some_and(|u| u.roles.iter().any(|r| r == "ROLE_ADMIN"))
}

pub fn is_owner_of(user: &CurrentUser, subject: &Subject) -> bool {
    subject.creator_ids.contains(&user.id)
}

pub fn can_change_state(state: &str) -> bool {
    state == "created" || state == "pending_review"
}

pub fn is_granted(
    user: Option<&CurrentUser>,
    permission: Permission,
    subject: Option<&Subject>,
) -> bool {
    let Some(user) = user else {
        return false;
    };
    if is_admin(Some(user)) || permission.is_any_user() {
        return true;
    }
    let Some(subject) = subject else {
        return false;
    };
    if permission.is_admin_only() {
        return false;
    }
    match permission {
        Permission::ScheduledActivityView => {
            is_owner_of(user, subject)
                || subject
                    .submitted_by_id
                    .as_deref()
                    .is_some_and(|id| id == user.id)
        }
        Permission::ScheduledActivityValidate => {
            subject
                .schedule_state
                .as_deref()
                .is_some_and(can_change_state)
                && is_owner_of(user, subject)
        }
        _ => is_owner_of(user, subject),
    }
}

/// Restriction to apply to `list_*` queries: `None` = no restriction (admin), otherwise only the
/// objects whose creators include this user id.
pub fn owner_scope(user: &CurrentUser) -> Option<&str> {
    if is_admin(Some(user)) {
        None
    } else {
        Some(user.id.as_str())
    }
}

/// `unauthenticated` without user, `forbidden` when the permission is denied.
pub fn deny_unless_granted<'a>(
    ctx: &'a Ctx,
    permission: Permission,
    subject: Option<&Subject>,
) -> AppResult<&'a CurrentUser> {
    let user = ctx.user()?;
    if !is_granted(Some(user), permission, subject) {
        return Err(AppError::forbidden());
    }
    Ok(user)
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::error::ErrorCode;
    use std::collections::HashMap;

    #[derive(Deserialize)]
    struct MatrixUser {
        id: String,
        roles: Vec<String>,
    }

    #[derive(Deserialize)]
    struct Case {
        permission: Permission,
        user: String,
        subject: Option<Subject>,
        expected: bool,
        #[serde(default)]
        note: String,
    }

    #[derive(Deserialize)]
    struct Matrix {
        users: HashMap<String, Option<MatrixUser>>,
        cases: Vec<Case>,
    }

    fn to_user(user: &MatrixUser) -> CurrentUser {
        CurrentUser {
            id: user.id.clone(),
            username: user.id.clone(),
            email: format!("{}@test.localhost", user.id),
            roles: user.roles.clone(),
            locale: "fr".into(),
            timezone: "Europe/Paris".into(),
            is_admin: user.roles.iter().any(|r| r == "ROLE_ADMIN"),
        }
    }

    #[test]
    fn shared_permission_matrix() {
        let matrix: Matrix =
            serde_json::from_str(include_str!("../../tests/contract/permissions.json"))
                .expect("invalid tests/contract/permissions.json");
        assert!(matrix.cases.len() >= 124, "matrix shrank unexpectedly");
        let mut failures = Vec::new();
        for case in &matrix.cases {
            let user = matrix
                .users
                .get(&case.user)
                .unwrap_or_else(|| panic!("unknown matrix user {}", case.user))
                .as_ref()
                .map(to_user);
            let granted = is_granted(user.as_ref(), case.permission, case.subject.as_ref());
            if granted != case.expected {
                failures.push(format!(
                    "{:?} for {} ({}): expected {}, got {granted}",
                    case.permission, case.user, case.note, case.expected
                ));
            }
        }
        assert!(failures.is_empty(), "{}", failures.join("\n"));
    }

    #[test]
    fn helpers() {
        let admin = crate::context::local_user();
        let mut owner = admin.clone();
        owner.id = "u-owner".into();
        owner.roles = vec!["ROLE_USER".into()];
        assert!(is_admin(Some(&admin)));
        assert!(!is_admin(Some(&owner)));
        assert!(!is_admin(None));
        assert_eq!(owner_scope(&admin), None);
        assert_eq!(owner_scope(&owner), Some("u-owner"));

        let now = chrono::NaiveDateTime::default();
        let anonymous = Ctx::new(None, now);
        assert_eq!(
            deny_unless_granted(&anonymous, Permission::VenueCreate, None)
                .unwrap_err()
                .code,
            ErrorCode::Unauthenticated
        );
        let ctx = Ctx::new(Some(owner), now);
        let theirs = Subject::creators(&["u-owner".to_string()]);
        assert!(deny_unless_granted(&ctx, Permission::VenueEdit, Some(&theirs)).is_ok());
        assert_eq!(
            deny_unless_granted(&ctx, Permission::VenueDelete, Some(&theirs))
                .unwrap_err()
                .code,
            ErrorCode::Forbidden
        );
    }
}
