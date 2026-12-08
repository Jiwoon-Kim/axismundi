use super::{
    Client, ListEditAccess, Url, Value, WpError, WpPage, csv, namespace_url, read_document,
};
use serde::{Deserialize, Serialize};

const NAMESPACE: &str = "axismundi/activitypub";
const TYPES: [&str; 5] = ["Person", "Group", "Organization", "Service", "Application"];

#[derive(Default, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct ActorQuery {
    pub search: Option<String>,
    pub origin: Option<String>,
    pub types: Option<Vec<String>>,
    pub status: Option<String>,
    /// A registry collection UUID: only its members (Following, for now). Edit-only, like status.
    pub collection: Option<String>,
}

#[derive(Debug, Serialize)]
pub struct ActorPage {
    #[serde(flatten)]
    page: WpPage,
    edit: bool,
}

#[derive(Debug, Serialize)]
pub struct ActorDetail {
    actor: Value,
    edit: bool,
}

#[derive(Debug, Serialize)]
pub struct ActorImport {
    actor: Value,
    created: bool,
}

fn address(me: &Url, index: &str, uuid: Option<&str>) -> Result<Url, WpError> {
    let mut url = namespace_url(me, index, NAMESPACE)?;
    {
        let mut path = url.path_segments_mut().expect("validated WordPress URL");
        path.push("actors");
        if let Some(uuid) = uuid {
            if !actor_uuid(uuid) {
                return Err(WpError::new(
                    "invalid_actor_uuid",
                    "Expected a lowercase Actor UUID.",
                    None,
                ));
            }
            path.push(uuid);
        }
    }
    Ok(url)
}

pub(super) fn actor_uuid(uuid: &str) -> bool {
    uuid.len() == 36
        && uuid.bytes().enumerate().all(|(i, byte)| {
            if matches!(i, 8 | 13 | 18 | 23) {
                byte == b'-'
            } else {
                byte.is_ascii_digit() || (b'a'..=b'f').contains(&byte)
            }
        })
}

fn validate_actor(actor: &Value, expected_uuid: Option<&str>) -> Result<(), WpError> {
    if actor["uuid"].as_str().is_some_and(|uuid| {
        actor_uuid(uuid) && expected_uuid.is_none_or(|expected| uuid == expected)
    }) && actor["id"].as_str().is_some_and(|id| !id.is_empty())
        && matches!(actor["origin"].as_str(), Some("local" | "remote"))
    {
        Ok(())
    } else {
        Err(WpError::new(
            "invalid_response",
            "WordPress did not return the requested Actor ledger record.",
            None,
        ))
    }
}

impl ActorQuery {
    fn validate(&self) -> Result<(), WpError> {
        if self
            .origin
            .as_deref()
            .is_some_and(|origin| !matches!(origin, "local" | "remote"))
            || self.types.as_ref().is_some_and(|types| {
                types.len() > 5 || types.iter().any(|kind| !TYPES.contains(&kind.as_str()))
            })
            || self.status.as_deref().is_some_and(|status| {
                !matches!(status, "public" | "disabled" | "tombstone" | "any")
            })
            || self.collection.as_deref().is_some_and(|uuid| !actor_uuid(uuid))
        {
            return Err(WpError::new(
                "invalid_actor_filters",
                "Invalid Actor origin, types, status or collection.",
                None,
            ));
        }
        Ok(())
    }
}

impl Client {
    pub fn ax_actors_list(
        &self,
        me: &Url,
        index: &str,
        page: u32,
        per_page: u32,
        query: ActorQuery,
        fresh: bool,
    ) -> Result<ActorPage, WpError> {
        query.validate()?;
        let url = address(me, index, None)?;
        let status = query.status;
        let scoped = query.collection.is_some();
        let filters = [
            ("collection", query.collection),
            ("search", query.search),
            ("origin", query.origin),
            ("type", query.types.and_then(csv)),
        ];
        let read = |edit: bool| {
            let page = self
                .collection(
                    url.clone(),
                    page,
                    per_page,
                    filters.clone().into_iter().chain([
                        ("context", Some(if edit { "edit" } else { "view" }.into())),
                        ("status", if edit { status.clone() } else { None }),
                    ]),
                )
                .map_err(|mut error| {
                    if error.code == "invalid_pagination" {
                        error.code = "invalid_response".into();
                    }
                    error
                })?;
            Ok(ActorPage { page, edit })
        };
        let access: &ListEditAccess = &self.wp_actors_edit_denied;
        if status.is_some() || scoped {
            // Status and collection are edit-only. Do not turn a filtered request into an unfiltered view.
            if fresh {
                access.epoch(true);
            }
            return read(true);
        }
        access.read(fresh, read)
    }

    pub fn ax_actor_get(&self, me: &Url, index: &str, uuid: &str) -> Result<ActorDetail, WpError> {
        let address = address(me, index, Some(uuid))?;
        let read = |edit| -> Result<ActorDetail, WpError> {
            let mut address = address.clone();
            address
                .query_pairs_mut()
                .append_pair("context", if edit { "edit" } else { "view" });
            let actor = read_document(self.wp_get(&address)?)?;
            validate_actor(&actor, Some(uuid))?;
            Ok(ActorDetail { actor, edit })
        };
        match read(true) {
            Err(error) if error.code == "rest_forbidden_context" => read(false),
            result => result,
        }
    }

    pub fn ax_actor_import(
        &self,
        me: &Url,
        index: &str,
        resource: &str,
    ) -> Result<ActorImport, WpError> {
        let resource = resource.trim();
        if resource.is_empty() || resource.len() > 2048 {
            return Err(WpError::new(
                "invalid_actor_resource",
                "Enter an Actor address of at most 2048 bytes.",
                None,
            ));
        }
        let address = address(me, index, None)?;
        // The import is a write. Do not replay it at a redirect or retry after failure.
        let response = self
            .agent
            .post(address.as_str())
            .header("Accept", "application/json")
            .header("Content-Type", "application/json")
            .header("Authorization", self.authorization())
            .send(serde_json::json!({ "resource": resource }).to_string())
            .map_err(|error| {
                WpError::new(
                    "transport",
                    &format!("Could not reach WordPress: {error}"),
                    None,
                )
            })?;
        let status = response.status().as_u16();
        let actor = read_document(response)?;
        if !matches!(status, 200 | 201) {
            return Err(WpError::new(
                "invalid_response",
                "Unexpected Actor import status.",
                Some(status),
            ));
        }
        validate_actor(&actor, None)?;
        Ok(ActorImport {
            actor,
            created: status == 201,
        })
    }
}
