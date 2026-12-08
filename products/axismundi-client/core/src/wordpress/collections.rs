//! The Collections CMS view (`axismundi/activitypub/collections?context=edit`): the server's
//! collection registry. Edit context only; the bare URL of one collection is its ActivityPub
//! document, which this module never reads.
use super::{Client, Url, Value, WpError, WpPage, actors::actor_uuid, namespace_url};
use serde::{Deserialize, Serialize};

const NAMESPACE: &str = "axismundi/activitypub";

/// Without an owner the server lists site- and Actor-owned collections only; Post and
/// Object collections (replies, likes, shares) need `post` or `object`.
#[derive(Default, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct CollectionQuery {
    pub actor: Option<String>,
    pub role: Option<String>,
    pub post: Option<u64>,
    pub object: Option<String>,
}

#[derive(Debug, Serialize)]
pub struct CollectionPage {
    #[serde(flatten)]
    page: WpPage,
}

fn checked_row(row: Value) -> Result<Value, WpError> {
    let valid = row["uuid"].as_str().is_some_and(actor_uuid)
        && row["id"].as_str().is_some_and(|id| !id.is_empty())
        && (row["role"].is_null() || row["role"].is_string())
        && matches!(row["owner"]["type"].as_str(), Some("site" | "actor" | "object" | "post"))
        && matches!(row["status"].as_str(), Some("active" | "closed" | "tombstone"));
    if valid {
        Ok(row)
    } else {
        Err(WpError::new("invalid_response", "Invalid collection registry row.", None))
    }
}

impl Client {
    pub fn ax_collections_list(
        &self,
        me: &Url,
        index: &str,
        page: u32,
        per_page: u32,
        query: CollectionQuery,
    ) -> Result<CollectionPage, WpError> {
        let mut url = namespace_url(me, index, NAMESPACE)?;
        url.path_segments_mut().expect("validated WordPress URL").push("collections");
        let mut page = self.collection(
            url,
            page,
            per_page,
            [
                ("actor", query.actor),
                ("role", query.role),
                ("post", query.post.map(|id| id.to_string())),
                ("object", query.object),
                ("context", Some("edit".into())),
            ],
        )?;
        page.items = std::mem::take(&mut page.items)
            .into_iter()
            .map(checked_row)
            .collect::<Result<_, _>>()?;
        Ok(CollectionPage { page })
    }
}
