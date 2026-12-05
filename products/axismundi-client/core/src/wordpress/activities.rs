use super::{
    Client, Url, Value, WpError, WpPage, actors::actor_uuid, csv, namespace_url, read_document,
};
use serde::{Deserialize, Serialize};

#[derive(Default, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct ActivityQuery {
    pub actor: Option<String>,
    pub collection: Option<String>,
    pub origin: Option<String>,
    pub types: Option<Vec<String>>,
    pub object: Option<String>,
    pub status: Option<String>,
    pub after: Option<String>,
    pub before: Option<String>,
    pub order: Option<String>,
}

#[derive(Debug, Serialize)]
pub struct ActivityPage {
    #[serde(flatten)]
    page: WpPage,
    edit: bool,
}

#[derive(Debug, Serialize)]
pub struct ActivityDetail {
    activity: Value,
    edit: bool,
}

fn address(me: &Url, index: &str, uuid: Option<&str>) -> Result<Url, WpError> {
    let mut url = namespace_url(me, index, "axismundi/activitypub")?;
    {
        let mut path = url.path_segments_mut().expect("validated WordPress URL");
        path.push("activities");
        if let Some(uuid) = uuid {
            if !actor_uuid(uuid) {
                return Err(WpError::new(
                    "invalid_activity_uuid",
                    "Expected an Activity ledger UUID.",
                    None,
                ));
            }
            path.push(uuid);
        }
    }
    Ok(url)
}

impl Client {
    pub fn ax_activities_list(
        &self,
        me: &Url,
        index: &str,
        page: u32,
        per_page: u32,
        query: ActivityQuery,
        fresh: bool,
    ) -> Result<ActivityPage, WpError> {
        let url = address(me, index, None)?;
        let filters = [
            ("actor", query.actor),
            ("collection", query.collection),
            ("origin", query.origin),
            ("type", query.types.and_then(csv)),
            ("object", query.object),
            ("status", query.status),
            ("after", query.after),
            ("before", query.before),
            ("order", query.order),
        ];
        self.wp_activities_edit_denied.read(fresh, |edit| {
            let page = self.collection(
                url.clone(),
                page,
                per_page,
                filters
                    .clone()
                    .into_iter()
                    .chain([("context", Some(if edit { "edit" } else { "view" }.into()))]),
            )?;
            Ok(ActivityPage { page, edit })
        })
    }

    pub fn ax_activity_get(
        &self,
        me: &Url,
        index: &str,
        uuid: &str,
    ) -> Result<ActivityDetail, WpError> {
        let address = address(me, index, Some(uuid))?;
        let read = |edit| -> Result<ActivityDetail, WpError> {
            let mut address = address.clone();
            address
                .query_pairs_mut()
                .append_pair("context", if edit { "edit" } else { "view" });
            let activity = read_document(self.wp_get(&address)?)?;
            if activity["uuid"].as_str() != Some(uuid)
                || !activity["id"].as_str().is_some_and(|id| !id.is_empty())
                || !matches!(activity["origin"].as_str(), Some("local" | "remote"))
            {
                return Err(WpError::new(
                    "invalid_response",
                    "WordPress did not return the requested Activity ledger record.",
                    None,
                ));
            }
            Ok(ActivityDetail { activity, edit })
        };
        match read(true) {
            Err(error) if error.code == "rest_forbidden_context" => read(false),
            result => result,
        }
    }
}
