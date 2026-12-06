use super::{
    Client, Url, Value, WpError, WpPage, actors::actor_uuid, csv, namespace_url, read_document,
};
use serde::{Deserialize, Serialize};

#[derive(Default, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
pub struct LocalObjectQuery {
    pub types: Option<Vec<String>>,
    pub attributed_to: Option<String>,
    pub status: Option<String>,
    pub audience: Option<String>,
}

#[derive(Default, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
pub struct RemoteObjectQuery {
    pub types: Option<Vec<String>>,
    pub attributed_to: Option<String>,
    pub search: Option<String>,
    pub host: Option<String>,
    pub state: Option<String>,
}

#[derive(Debug, Serialize)]
pub struct ObjectPage {
    #[serde(flatten)]
    page: WpPage,
    edit: bool,
}

#[derive(Debug, Serialize)]
pub struct ObjectDetail {
    object: Value,
    edit: bool,
}

#[derive(Clone, Copy)]
enum Store {
    Local,
    Remote,
}

impl Store {
    fn address(self, me: &Url, index: &str, uuid: Option<&str>) -> Result<Url, WpError> {
        let (namespace, route) = match self {
            Self::Local => ("axismundi/activitypub", "objects"),
            Self::Remote => ("axismundi/activitypub/v1", "remote-objects"),
        };
        let mut url = namespace_url(me, index, namespace)?;
        {
            let mut path = url.path_segments_mut().expect("validated WordPress URL");
            path.push(route);
            if let Some(uuid) = uuid {
                if !actor_uuid(uuid) {
                    return Err(WpError::new(
                        "invalid_object_uuid",
                        "Expected an Object UUID.",
                        None,
                    ));
                }
                path.push(uuid);
            }
        }
        Ok(url)
    }

    fn check(self, object: &Value, uuid: Option<&str>) -> Result<(), WpError> {
        let origin = match self {
            Self::Local => "local",
            Self::Remote => "remote",
        };
        if object["origin"].as_str() != Some(origin)
            || !object["uuid"]
                .as_str()
                .is_some_and(|value| actor_uuid(value) && uuid.is_none_or(|uuid| value == uuid))
            || !object["id"].as_str().is_some_and(|id| !id.is_empty())
        {
            return Err(WpError::new(
                "invalid_response",
                "WordPress returned an invalid Object row.",
                None,
            ));
        }
        Ok(())
    }
}

fn context(edit: bool) -> &'static str {
    if edit { "edit" } else { "view" }
}

impl Client {
    pub fn ax_local_objects_list(
        &self,
        me: &Url,
        index: &str,
        page: u32,
        per_page: u32,
        query: LocalObjectQuery,
        fresh: bool,
    ) -> Result<ObjectPage, WpError> {
        let store = Store::Local;
        let url = store.address(me, index, None)?;
        let filters = [
            ("type", query.types.and_then(csv)),
            ("attributedTo", query.attributed_to),
            ("status", query.status),
            ("audience", query.audience),
        ];
        self.wp_local_objects_edit_denied.read(fresh, |edit| {
            self.read_objects(store, url.clone(), page, per_page, filters.clone(), edit)
        })
    }

    pub fn ax_remote_objects_list(
        &self,
        me: &Url,
        index: &str,
        page: u32,
        per_page: u32,
        query: RemoteObjectQuery,
    ) -> Result<ObjectPage, WpError> {
        let store = Store::Remote;
        let url = store.address(me, index, None)?;
        self.read_objects(
            store,
            url,
            page,
            per_page,
            [
                ("type", query.types.and_then(csv)),
                ("attributedTo", query.attributed_to),
                ("search", query.search),
                ("host", query.host),
                ("state", query.state),
            ],
            true,
        )
    }

    fn read_objects(
        &self,
        store: Store,
        url: Url,
        page: u32,
        per_page: u32,
        filters: impl IntoIterator<Item = (&'static str, Option<String>)>,
        edit: bool,
    ) -> Result<ObjectPage, WpError> {
        let page = self.collection(
            url,
            page,
            per_page,
            filters
                .into_iter()
                .chain([("context", Some(context(edit).into()))]),
        )?;
        for object in &page.items {
            store.check(object, None)?;
            if object.get("document").is_some() {
                return Err(WpError::new(
                    "invalid_response",
                    "The Object list unexpectedly contains a full document.",
                    None,
                ));
            }
        }
        Ok(ObjectPage { page, edit })
    }

    pub fn ax_local_object_get(
        &self,
        me: &Url,
        index: &str,
        uuid: &str,
    ) -> Result<ObjectDetail, WpError> {
        self.read_object_detail(Store::Local, me, index, uuid)
    }

    pub fn ax_remote_object_get(
        &self,
        me: &Url,
        index: &str,
        uuid: &str,
    ) -> Result<ObjectDetail, WpError> {
        self.read_object_detail(Store::Remote, me, index, uuid)
    }

    fn read_object_detail(
        &self,
        store: Store,
        me: &Url,
        index: &str,
        uuid: &str,
    ) -> Result<ObjectDetail, WpError> {
        let url = store.address(me, index, Some(uuid))?;
        let read = |edit| -> Result<ObjectDetail, WpError> {
            let mut url = url.clone();
            url.query_pairs_mut().append_pair("context", context(edit));
            let object = read_document(self.wp_get(&url)?)?;
            store.check(&object, Some(uuid))?;
            Ok(ObjectDetail { object, edit })
        };
        match read(true) {
            Err(error)
                if matches!(store, Store::Local) && error.code == "rest_forbidden_context" =>
            {
                read(false)
            }
            result => result,
        }
    }
}
