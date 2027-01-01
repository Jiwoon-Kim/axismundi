use std::sync::{Arc, Mutex};

use axismundi_client_core::activitypub::LanguageChoice;
use axismundi_client_core::{
    Error,
    activitypub::pre_fep::session::ActingActor,
    discovery::{Discovery, DiscoveryOptions, Probe, discover_selected},
    http::{Client, Credentials},
};
use serde::{Deserialize, Serialize};
use serde_json::Value;
use tauri::Manager;
use url::{Host, Url};

#[derive(Default)]
pub struct Connection(Mutex<ConnectionState>);

/// Every signed-in connection, by id. The GUI chooses which one it shows; each command names its
/// connection, so an answer for one never lands in another.
#[derive(Default)]
pub(crate) struct ConnectionState {
    /// Ids are never reused within a run, so a late answer cannot match a newer connection.
    next_id: u32,
    /// Bumped by each discovery, so an older discovery's result does not replace a newer plan.
    discovery: u32,
    /// Bumped by signing out of everything. A sign-in or restore that started before is not
    /// admitted when it finishes: it read a secret that has since been forgotten.
    pub(crate) epoch: u64,
    pub(crate) plan: Option<LoginPlan>,
    pub(crate) connections: std::collections::BTreeMap<u32, Arc<Active>>,
    mail_watch: Option<(u32, crate::mail_push::Worker)>,
    /// The browser sign-in waiting for its redirect, which Cancel stops.
    pub(crate) oauth_cancel: Option<Arc<std::sync::atomic::AtomicBool>>,
}

impl Connection {
    pub(crate) fn watch_mail<R: tauri::Runtime>(&self, app: tauri::AppHandle<R>, id: Option<u32>) -> Result<(), String> {
        let mut state = self.lock()?;
        if state.mail_watch.as_ref().map(|(id, _)| *id) == id { return Ok(()); }
        state.mail_watch = None;
        if let Some(id) = id {
            let active = state.connections.get(&id).ok_or("This connection has ended")?;
            if let Some(worker) = crate::mail_push::Worker::start(app, id, Arc::clone(active))? {
                state.mail_watch = Some((id, worker));
            }
        }
        Ok(())
    }

    /// The connection `connection_id` names, while it is still signed in.
    pub(crate) fn current(&self, connection_id: u32) -> Result<Arc<Active>, String> {
        self.lock()?
            .connections
            .get(&connection_id)
            .cloned()
            .ok_or_else(|| "This connection has ended".into())
    }

    pub(crate) fn lock(&self) -> Result<std::sync::MutexGuard<'_, ConnectionState>, String> {
        self.0
            .lock()
            .map_err(|_| "Connection state is unavailable".into())
    }
}

type ProxyRead = Arc<ProxySlot>;

/// One proxy read shared by concurrent callers. A finished read is reused only briefly: an Object
/// can be edited, deleted or have its audience narrowed, and the reader must see that on refresh.
#[derive(Default)]
pub(crate) struct ProxySlot {
    started: Option<std::time::Instant>,
    read: tokio::sync::OnceCell<Result<Arc<axismundi_client_core::activitypub::ProxyDocument>, ProxyFailure>>,
}

/// Why a proxy read brought no document. `target` is set only when our proxy relayed the target server's own
/// refusal (`ax_op_proxy_refused`); every other status is about the proxy or the connection, not the resource.
#[derive(Clone, Copy, Debug, PartialEq)]
pub(crate) struct ProxyFailure {
    pub(crate) status: Option<u16>,
    pub(crate) target: bool,
}

impl ProxyFailure {
    /// The request did not complete: offline, a transport error, or a task that did not finish.
    const UNREAD: Self = Self { status: None, target: false };

    fn from_error(error: &Error) -> Self {
        match error {
            Error::Status { status, body } => Self {
                status: Some(*status),
                target: serde_json::from_str::<Value>(body).is_ok_and(|body| body["code"] == "ax_op_proxy_refused"),
            },
            Error::Problem { status, .. } => Self { status: Some(*status), target: false },
            _ => Self::UNREAD,
        }
    }
}

/// What a failed read means for an Actor copy already on disk.
#[derive(Debug, PartialEq)]
enum CopyAfterFailure {
    /// The Actor's own server refused or no longer has it: drop the copy and take it off the screen.
    Forget,
    /// Our connection may not act right now (sign-in lapsed, Actor not usable): keep the copy, show none of it.
    Withhold,
    /// Offline, rate limited, timed out or a server error: the stored copy is still the best answer.
    Keep,
}

fn copy_after_failure(failure: ProxyFailure) -> CopyAfterFailure {
    match (failure.target, failure.status) {
        (true, Some(403 | 404 | 410)) => CopyAfterFailure::Forget,
        (_, Some(401)) | (false, Some(403)) => CopyAfterFailure::Withhold,
        _ => CopyAfterFailure::Keep,
    }
}

/// How long a finished proxy read answers later requests without asking the server again.
const PROXY_READ_REUSE: std::time::Duration = std::time::Duration::from_secs(60);

/// The slot a read joins: one still in flight always, a finished one only while recent and not
/// `fresh`. Anything else is replaced, and expired finished reads are dropped on the way.
fn proxy_slot(
    cache: &mut std::collections::BTreeMap<(String, String), ProxyRead>, key: &(String, String), fresh: bool,
    now: std::time::Instant,
) -> ProxyRead {
    let recent = |slot: &ProxySlot| slot.started.is_some_and(|started| now.saturating_duration_since(started) < PROXY_READ_REUSE);
    cache.retain(|_, slot| !slot.read.initialized() || recent(slot));
    if let Some(slot) = cache.get(key).filter(|slot| !slot.read.initialized() || (!fresh && recent(slot))) {
        return slot.clone();
    }
    let slot = Arc::new(ProxySlot { started: Some(now), read: Default::default() });
    cache.insert(key.clone(), slot.clone());
    slot
}

#[derive(Clone)]
pub(crate) struct Active {
    pub(crate) summary: Connected,
    /// Origin, username and auth method: one live connection per login, whichever services it
    /// reaches. Not a credential id — the saved key is.
    pub(crate) login: (String, String, &'static str),
    /// The saved-connection key whose secret this connection was signed in with, if saved.
    pub(crate) saved: Option<String>,
    pub(crate) client: Arc<Client>,
    jmap_address: Option<String>,
    /// The JMAP Session and Mail cache, when the connection signed in to a Mail server.
    pub(crate) mail: Option<crate::mail::Mail>,
    pub(crate) contacts: Option<crate::contacts::Contacts>,
    pub(crate) files_session: Option<axismundi_client_core::jmap::Session>,
    /// The JMAP Session, when an Account offers the RFC example Todo capability.
    pub(crate) todo_session: Option<axismundi_client_core::jmap::Session>,
    /// The JMAP Session, when an Account offers Stalwart's management extension.
    pub(crate) stalwart_session: Option<axismundi_client_core::jmap::Session>,
    /// The Mastodon API client, when this connection signed in through the browser to one.
    pub(crate) mastodon: Option<Arc<axismundi_client_core::mastodon::Client>>,
    /// The Misskey API client, when this connection signed in with MiAuth.
    pub(crate) misskey: Option<Arc<axismundi_client_core::misskey::Client>>,
    pub(crate) wordpress_me: Option<Url>,
    pub(crate) wordpress_types: Arc<Mutex<Option<Arc<Vec<axismundi_client_core::wordpress::WpType>>>>>,
    pub(crate) wordpress_taxonomies: Arc<Mutex<std::collections::BTreeMap<String, Arc<Value>>>>,
    actors_url: Option<Url>,
    ap_session_url: Option<String>,
    actor_ids: Vec<String>,
    actor_documents: Arc<Mutex<std::collections::BTreeMap<String, Value>>>,
    outboxes: Arc<Mutex<std::collections::BTreeMap<String, String>>>,
    collection_reads: Arc<Mutex<std::collections::BTreeMap<(String, String), ProxyRead>>>,
}

impl Active {
    /// A Mastodon API connection: only the Bearer client. The Basic `client` carries no secret and
    /// is never used, because no WordPress, JMAP or ActivityPub address is set on it.
    pub(crate) fn mastodon(login: (String, String, &'static str), client: axismundi_client_core::mastodon::Client) -> Self {
        Self {
            summary: Connected::default(),
            client: Arc::new(Client::without_redirects(Credentials { user: login.1.clone(), secret: String::new() })),
            login,
            saved: None,
            jmap_address: None,
            mail: None,
            contacts: None,
            files_session: None,
            todo_session: None,
            stalwart_session: None,
            mastodon: Some(Arc::new(client)),
            misskey: None,
            wordpress_me: None,
            wordpress_types: Default::default(),
            wordpress_taxonomies: Default::default(),
            actors_url: None,
            ap_session_url: None,
            actor_ids: vec![],
            actor_documents: Default::default(),
            outboxes: Default::default(),
            collection_reads: Default::default(),
        }
    }

    /// A Misskey API connection: only the token client, as for [`Active::mastodon`].
    pub(crate) fn misskey(login: (String, String, &'static str), client: axismundi_client_core::misskey::Client) -> Self {
        let mut active = Self::mastodon_less(login);
        active.misskey = Some(Arc::new(client));
        active
    }

    fn mastodon_less(login: (String, String, &'static str)) -> Self {
        Self {
            summary: Connected::default(),
            client: Arc::new(Client::without_redirects(Credentials { user: login.1.clone(), secret: String::new() })),
            login,
            saved: None,
            jmap_address: None,
            mail: None,
            contacts: None,
            files_session: None,
            todo_session: None,
            stalwart_session: None,
            mastodon: None,
            misskey: None,
            wordpress_me: None,
            wordpress_types: Default::default(),
            wordpress_taxonomies: Default::default(),
            actors_url: None,
            ap_session_url: None,
            actor_ids: vec![],
            actor_documents: Default::default(),
            outboxes: Default::default(),
            collection_reads: Default::default(),
        }
    }

    pub(crate) fn wordpress_type_index(
        &self,
        me: &Url,
        namespace: &str,
    ) -> Result<Url, &'static str> {
        if self.summary.wordpress_rest.is_none() && namespace == "wp/v2" {
            return me
                .join("../../../")
                .map_err(|_| "Invalid WordPress REST root.");
        }
        Url::parse(self.wordpress_namespace_index(namespace)?)
            .map_err(|_| "Invalid WordPress REST root.")
    }

    pub(crate) fn wordpress_namespace_index(&self, namespace: &str) -> Result<&str, &'static str> {
        let rest = self.summary.wordpress_rest.as_ref().ok_or("No WordPress discovery information.")?;
        if !rest.namespaces.iter().any(|name| name == namespace) {
            return Err("This connection did not advertise that WordPress namespace.");
        }
        Ok(&rest.index_url)
    }

    fn remember_actor_document(&self, actor_id: &str, document: &Value) -> Result<(), String> {
        if document["id"].as_str() != Some(actor_id)
            || !matches!(
                document["type"].as_str(),
                Some("Person" | "Group" | "Organization" | "Service" | "Application")
            )
        {
            return Err("The document does not describe the selected Actor".into());
        }
        if let Some(address) = self.actors_url.as_ref().and_then(|root| {
            document["outbox"].as_str().filter(|address| validated_outbox(root, address).is_some())
        }) {
            self.outboxes.lock().map_err(|_| "Actor state is unavailable")?
                .insert(actor_id.into(), address.into());
        }
        self.actor_documents.lock().map_err(|_| "Actor state is unavailable")?
            .insert(actor_id.into(), document.clone());
        Ok(())
    }
    fn actor_document_url(&self, actor_id: &str) -> Option<Url> {
        self.actor_ids.iter().find(|id| id.as_str() == actor_id)?;
        credential_url(actor_id)
    }

    fn outbox_page_url(&self, actor_id: &str) -> Option<Url> {
        let outboxes = self.outboxes.lock().ok()?;
        let address = outboxes.get(actor_id)?;
        let mut url = validated_outbox(self.actors_url.as_ref()?, address)?;
        url.query_pairs_mut().append_pair("page", "1");
        Some(url)
    }

    fn object_url(&self, actor_id: &str, object_id: &str) -> Option<Url> {
        self.actor_ids.iter().find(|id| id.as_str() == actor_id)?;
        let id = Url::parse(object_id).ok()?;
        if !matches!(id.scheme(), "http" | "https")
            || id.host().is_none()
            || !id.username().is_empty()
            || id.password().is_some()
            || object_id.len() > 6000
        {
            return None;
        }
        Some(id)
    }
}

#[derive(Clone, Debug, Default, Deserialize, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub(crate) struct LoginPlan {
    pub(crate) wordpress: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub(crate) wordpress_rest: Option<WordPressRest>,
    pub(crate) jmap: Option<String>,
    pub(crate) activitypub: Option<String>,
    /// The Mastodon API origin. Not one of `addresses`: no password goes there, only the browser
    /// sign-in, which opens the server's own page.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub(crate) mastodon: Option<String>,
    /// The Misskey API origin. Like `mastodon`, not one of `addresses`: MiAuth opens the server's page.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub(crate) misskey: Option<String>,
}

#[derive(Clone, Debug, Deserialize, PartialEq, Eq, Serialize)]
pub(crate) struct WordPressRest {
    index_url: String,
    found_by: String,
    namespaces: Vec<String>,
    application_passwords: Option<String>,
}

impl LoginPlan {
    /// The one origin a plan's addresses share (an address on another origin is dropped).
    pub(crate) fn origin(&self) -> String {
        self.addresses()
            .first()
            .copied()
            .or(self.mastodon.as_deref())
            .or(self.misskey.as_deref())
            .and_then(|address| Url::parse(address).ok())
            .map(|url| url.origin().ascii_serialization())
            .unwrap_or_default()
    }

    pub(crate) fn addresses(&self) -> Vec<&str> {
        [&self.wordpress, &self.jmap, &self.activitypub]
            .into_iter()
            .filter_map(|s| s.as_deref())
            .collect()
    }
}

#[derive(Serialize)]
pub struct DiscoveryResult {
    discovery: Discovery,
    login: LoginPlan,
    notices: Vec<String>,
}

#[derive(Clone, Serialize)]
#[serde(rename_all = "camelCase")]
struct AccountSummary {
    id: String,
    name: String,
    is_personal: bool,
    is_read_only: bool,
    capabilities: Vec<String>,
}

fn summarize_jmap(summary: &mut Connected, session: &axismundi_client_core::jmap::Session, document: Value) {
    summary.jmap = Some(session.accounts.iter().map(|(id, account)| AccountSummary {
        id: id.clone(),
        name: account.name.clone(),
        is_personal: account.is_personal,
        is_read_only: account.is_read_only,
        capabilities: account.account_capabilities.keys().cloned().collect(),
    }).collect());
    summary.jmap_primary_accounts = Some(session.primary_accounts.clone());
    summary.stalwart_account = axismundi_client_core::jmap::stalwart::management_account(session).map(str::to_owned);
    summary.jmap_document = Some(document);
}

#[tauri::command]
pub async fn jmap_session_refresh<R: tauri::Runtime>(
    connection_id: u32,
    app: tauri::AppHandle<R>,
    state: tauri::State<'_, Connection>,
) -> Result<Connected, String> {
    use axismundi_client_core::jmap::{contacts, filenode, mail, todo};
    let current = state.current(connection_id)?;
    let original = Arc::clone(&current);
    let dir = data_dir(&app);
    let next = tauri::async_runtime::spawn_blocking(move || {
        let address = original.jmap_address.as_deref().ok_or("No JMAP Session for this connection.")?;
        let (session, document) = original.client.session_document(address).map_err(|error| failure("JMAP", &error))?;
        if !same_origin(address, &session.api_url) {
            return Err("JMAP API origin differs from the approved Session origin.".into());
        }
        let mut next = (*original).clone();
        summarize_jmap(&mut next.summary, &session, document);
        next.files_session = (!session.accounts_with(filenode::CAPABILITY).is_empty()).then(|| session.clone());
        next.todo_session = (!session.accounts_with(todo::CAPABILITY).is_empty()).then(|| session.clone());
        next.stalwart_session = axismundi_client_core::jmap::stalwart::management_account(&session).is_some().then(|| session.clone());
        next.contacts = if session.accounts_with(contacts::CAPABILITY).is_empty() {
            None
        } else if let Some(mut existing) = next.contacts.filter(|c| c.session.api_url == session.api_url) {
            existing.session = session.clone();
            Some(existing)
        } else {
            let dir = dir.as_deref().ok_or("Contacts cache: no app data folder.")?;
            Some(crate::contacts::Contacts::open(dir, session.clone(), &next.summary.username)?)
        };
        next.mail = if session.accounts_with(mail::CAPABILITY).is_empty() {
            None
        } else if let Some(mut existing) = next.mail.filter(|m| m.session.api_url == session.api_url) {
            existing.session = session;
            Some(existing)
        } else {
            let dir = dir.as_deref().ok_or("Mail cache: no app data folder.")?;
            Some(crate::mail::Mail::open(dir, session, &next.summary.username)?)
        };
        Ok::<_, String>(Arc::new(next))
    }).await.map_err(|_| "JMAP Session refresh did not complete.")??;
    let mut guard = state.lock()?;
    if !guard.connections.get(&connection_id).is_some_and(|live| Arc::ptr_eq(live, &current)) {
        return Err("The connection changed during Session refresh.".into());
    }
    let watch = guard.mail_watch.as_ref().is_some_and(|(id, _)| *id == connection_id);
    if watch {
        guard.mail_watch = crate::mail_push::Worker::start(app, connection_id, Arc::clone(&next))
            .ok().flatten().map(|worker| (connection_id, worker));
    }
    let summary = next.summary.clone();
    guard.connections.insert(connection_id, next);
    Ok(summary)
}

#[derive(Clone, Default, Serialize)]
pub struct Connected {
    pub(crate) id: u32,
    /// The saved-connection key, when the sign-in is kept in the credential store.
    pub(crate) saved_key: Option<String>,
    /// Who signed in, and where: the label of this connection in the GUI.
    pub(crate) username: String,
    pub(crate) server: String,
    wordpress: Option<String>,
    wordpress_document: Option<Value>,
    wordpress_rest: Option<WordPressRest>,
    jmap: Option<Vec<AccountSummary>>,
    /// Session.primaryAccounts: capability URI → the Account the server suggests for it.
    jmap_primary_accounts: Option<std::collections::BTreeMap<String, String>>,
    jmap_document: Option<Value>,
    /// The Account Stalwart management goes through (`stalwart::management_account`); null hides the route.
    stalwart_account: Option<String>,
    activitypub: Option<Vec<ActingActor>>,
    activitypub_document: Option<Value>,
    /// The Mastodon API sign-in: instance, account, role and granted scopes.
    pub(crate) mastodon: Option<crate::mastodon::Summary>,
    /// `verify_credentials` as the server sent it.
    pub(crate) mastodon_document: Option<Value>,
    /// The Misskey API sign-in: instance, account, its flags, roles and policies.
    pub(crate) misskey: Option<crate::misskey::Summary>,
    /// `/api/i` as the server sent it.
    pub(crate) misskey_document: Option<Value>,
    pub(crate) errors: Vec<String>,
}

impl Connected {
    pub(crate) fn mastodon(username: String, server: String, summary: crate::mastodon::Summary, document: Value) -> Self {
        Self { username, server, mastodon: Some(summary), mastodon_document: Some(document), ..Self::default() }
    }

    pub(crate) fn misskey(username: String, server: String, summary: crate::misskey::Summary, document: Value) -> Self {
        Self { username, server, misskey: Some(summary), misskey_document: Some(document), ..Self::default() }
    }
}

#[tauri::command]
pub async fn discover_server(
    input: String,
    options: Option<DiscoveryOptions>,
    state: tauri::State<'_, Connection>,
) -> Result<DiscoveryResult, String> {
    // Discovering another server leaves the signed-in connections alone: it may be adding one.
    let revision = {
        let mut state = state.lock()?;
        state.discovery += 1;
        state.plan = None;
        state.discovery
    };
    let discovery = tauri::async_runtime::spawn_blocking(move || discover_selected(&input, options.unwrap_or_default()))
        .await
        .map_err(|_| "Discovery did not complete")??;
    let (login, notices) = login_plan(&discovery);
    let mut state = state.lock()?;
    if state.discovery != revision {
        return Err("Discovery was superseded".into());
    }
    state.plan = Some(login.clone());
    Ok(DiscoveryResult {
        discovery,
        login,
        notices,
    })
}

/// What a finished sign-in should keep on this device, if anything.
pub(crate) struct Persist {
    pub(crate) dir: std::path::PathBuf,
    pub(crate) entry: crate::saved::Saved,
    pub(crate) secret: String,
}

/// Signs in over the network without holding any lock, then hands the result to
/// [`finish_sign_in`], the one place a sign-in becomes a connection and a saved entry.
async fn add_connection(
    state: &Connection,
    plan: LoginPlan,
    credentials: Credentials,
    data_dir: Option<std::path::PathBuf>,
    persist: Option<Persist>,
    still_saved: Option<(std::path::PathBuf, String)>,
    secrets: &dyn crate::saved::Secrets,
) -> Result<Connected, String> {
    let login = (plan.origin(), credentials.user.clone(), crate::saved::PASSWORD);
    let epoch = {
        let state = state.lock()?;
        if let Some(active) = state.connections.values().find(|active| active.login == login) {
            // A typed password is checked over the network first, never taken on trust.
            if persist.is_none() || !restores(active, still_saved.as_ref()) {
                return already_connected(active, still_saved.as_ref());
            }
        }
        state.epoch
    };
    let (connected, active) = tauri::async_runtime::spawn_blocking(move || connect(plan, credentials, data_dir))
        .await
        .map_err(|_| "Sign-in did not complete")??;
    finish_sign_in(state, epoch, active, connected, persist, still_saved, secrets)
}

/// Whether a restore of `still_saved` is for the saved entry `active` was signed in with.
pub(crate) fn restores(active: &Active, still_saved: Option<&(std::path::PathBuf, String)>) -> bool {
    matches!((still_saved, &active.saved), (Some((_, key)), Some(saved)) if key == saved)
}

/// The same login is live already. Restoring the saved entry it was signed in with answers with
/// that connection: two restores can overlap (a page reloaded while a restart was still signing
/// saved connections in), and the later one must not leave the entry looking signed out. Any
/// other second sign-in of the login is refused. Only a restore with the stored secret gets here
/// with a match; one with a typed password signs in first (see [`finish_sign_in`]).
pub(crate) fn already_connected(active: &Active, still_saved: Option<&(std::path::PathBuf, String)>) -> Result<Connected, String> {
    if restores(active, still_saved) {
        Ok(active.summary.clone())
    } else {
        Err("This login is already connected. Switch to it instead.".into())
    }
}

/// Stores a sign-in's secret and its list entry, or neither.
fn save_sign_in(Persist { dir, entry, secret }: Persist, secrets: &dyn crate::saved::Secrets) -> Result<String, String> {
    let key = entry.key.clone();
    secrets.put(&key, &secret).and_then(|()| {
        crate::saved::upsert(&dir, entry).inspect_err(|_| {
            let _ = secrets.delete(&key); // no secret without its list entry
        })
    })?;
    Ok(key)
}

/// Decides a finished sign-in under the connection lock, which every sign-out also holds, so the
/// two cannot interleave: a sign-out that came first leaves nothing to save or admit, and one that
/// comes after finds and forgets what was just saved.
///
/// In order: refused if everything was signed out since it began (`epoch`), if a restored entry
/// was removed meanwhile (`still_saved`), or if the same login finished first; then it saves the
/// secret and list entry when asked, and admits the connection. A failure to save keeps the
/// sign-in in memory and says so.
pub(crate) fn finish_sign_in(
    state: &Connection,
    epoch: u64,
    active: Active,
    connected: Connected,
    persist: Option<Persist>,
    still_saved: Option<(std::path::PathBuf, String)>,
    secrets: &dyn crate::saved::Secrets,
) -> Result<Connected, String> {
    finish_sign_in_if(state, epoch, active, connected, persist, still_saved, secrets, false, |_| Ok(()))
}

/// [`finish_sign_in`] with one more check made under the same lock, before anything is saved or
/// admitted: a browser sign-in uses it to refuse an attempt that was cancelled or superseded.
///
/// With `must_save`, a secret that cannot be saved refuses the sign-in instead of admitting it with
/// a warning. A browser re-authorization uses it: its new token replaces one that is then revoked,
/// so a token kept only in memory would leave nothing to restore after a restart. It re-authorizes
/// the saved entry itself (`still_saved` is the same key), so only the secret is replaced: the list
/// is not written, and a failed write leaves the previous secret where it was.
#[allow(clippy::too_many_arguments)]
pub(crate) fn finish_sign_in_if(
    state: &Connection,
    epoch: u64,
    mut active: Active,
    mut connected: Connected,
    persist: Option<Persist>,
    still_saved: Option<(std::path::PathBuf, String)>,
    secrets: &dyn crate::saved::Secrets,
    must_save: bool,
    admit: impl FnOnce(&mut ConnectionState) -> Result<(), String>,
) -> Result<Connected, String> {
    let mut state = state.lock()?;
    if state.epoch != epoch {
        return Err("Signed out while signing in".into());
    }
    admit(&mut state)?;
    if let Some((dir, key)) = &still_saved {
        if !crate::saved::list(dir)?.iter().any(|item| &item.key == key) {
            return Err("This saved connection was removed while it was signing in".into());
        }
        active.saved = Some(key.clone());
        connected.saved_key = Some(key.clone());
    }
    // A password typed for the saved entry that is already live has just signed in: it takes over
    // that connection's id, so the next request on it uses the new secret, not the old one.
    let replaces = match state.connections.values().find(|other| other.login == active.login) {
        Some(other) if persist.is_some() && restores(other, still_saved.as_ref()) => Some(other.summary.id),
        Some(other) => return already_connected(other, still_saved.as_ref()),
        None => None,
    };
    if let Some(persist) = persist {
        let same_entry = still_saved.as_ref().is_some_and(|(_, key)| *key == persist.entry.key);
        if must_save && !same_entry {
            return Err("A re-authorization replaces its own saved sign-in only".into());
        }
        let saved = if must_save {
            secrets.put(&persist.entry.key, &persist.secret).map(|()| persist.entry.key.clone())
        } else {
            save_sign_in(persist, secrets)
        };
        match saved {
            Err(reason) if must_save => {
                return Err(format!("Not saved on this device: {reason}. The previous sign-in is kept."));
            }
            Ok(key) => {
                active.saved = Some(key.clone());
                connected.saved_key = Some(key);
            }
            Err(reason) => connected.errors.push(format!("Not saved on this device: {reason}.")),
        }
    }
    connected.id = replaces.unwrap_or_else(|| {
        state.next_id += 1;
        state.next_id
    });
    active.summary = connected.clone();
    state.connections.insert(connected.id, Arc::new(active));
    Ok(connected)
}

pub(crate) fn data_dir<R: tauri::Runtime>(app: &tauri::AppHandle<R>) -> Option<std::path::PathBuf> {
    use tauri::Manager;
    app.path().app_data_dir().ok()
}

#[tauri::command]
pub async fn connect_server<R: tauri::Runtime>(
    approved: Vec<String>,
    username: String,
    password: String,
    remember_sign_in: Option<bool>,
    app: tauri::AppHandle<R>,
    state: tauri::State<'_, Connection>,
) -> Result<Connected, String> {
    let data_dir = data_dir(&app);
    if username.trim().is_empty() || username.contains(':') || password.is_empty() {
        return Err("Enter a valid username and password".into());
    }
    let plan = {
        let state = state.lock()?;
        let plan = state
            .plan
            .clone()
            .ok_or("Discover the server before signing in")?;
        if approved.is_empty() || plan.addresses() != approved {
            return Err("The approved addresses changed. Discover the server again.".into());
        }
        plan
    };
    let mut cannot_save = None;
    let persist = if remember_sign_in.unwrap_or(true) {
        match &data_dir {
            Some(dir) => Some(Persist {
                dir: dir.clone(),
                entry: crate::saved::Saved {
                    key: crate::saved::key_for(Some(dir), &plan.origin(), &username, crate::saved::PASSWORD),
                    username: username.clone(),
                    server: plan.origin(),
                    auth: crate::saved::PASSWORD.into(),
                    plan: plan.clone(),
                    forget_failed: false,
                    scopes: None,
                },
                secret: password.clone(),
            }),
            None => {
                cannot_save = Some("Not saved on this device: no app data folder.");
                None
            }
        }
    } else {
        None
    };
    let credentials = Credentials { user: username, secret: password };
    let vault = crate::saved::Vault::platform();
    let mut connected = add_connection(&state, plan, credentials, data_dir, persist, None, &vault).await?;
    connected.errors.extend(cannot_save.map(String::from));
    Ok(connected)
}

/// What the app can restore at start: the saved list, and whether secrets can be stored here.
#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub struct SavedConnections {
    can_store_secrets: bool,
    items: Vec<crate::saved::Saved>,
    active: Vec<Connected>,
}

#[tauri::command]
pub fn saved_connections<R: tauri::Runtime>(app: tauri::AppHandle<R>, state: tauri::State<'_, Connection>) -> Result<SavedConnections, String> {
    let state = state.lock()?;
    let items = match data_dir(&app) {
        Some(dir) => crate::saved::list(&dir)?,
        None => Vec::new(),
    };
    let active = state.connections.values().map(|entry| entry.summary.clone()).collect();
    Ok(SavedConnections { can_store_secrets: crate::saved::Vault::platform().available(), items, active })
}

/// Signs a saved connection in. With no `password` the stored secret is used, and a missing one
/// answers "Sign-in required"; a password typed again replaces the stored secret once it works.
#[tauri::command]
pub async fn restore_connection<R: tauri::Runtime>(
    key: String,
    password: Option<String>,
    app: tauri::AppHandle<R>,
    state: tauri::State<'_, Connection>,
) -> Result<Connected, String> {
    let dir = data_dir(&app).ok_or("No app data folder")?;
    let saved = crate::saved::list(&dir)?
        .into_iter()
        .find(|item| item.key == key)
        .ok_or("This saved connection no longer exists")?;
    saved.restorable()?;
    if saved.auth == crate::saved::MASTODON_OAUTH {
        return crate::mastodon::restore(&state, saved, dir).await;
    }
    if saved.auth == crate::saved::MISSKEY_MIAUTH {
        return crate::misskey::restore(&state, saved, dir).await;
    }
    let vault = crate::saved::Vault::platform();
    let typed = password.filter(|value| !value.is_empty());
    let secret = match &typed {
        Some(value) => value.clone(),
        None => vault.get(&key)?.ok_or("Sign-in required")?,
    };
    let persist = typed.map(|secret| Persist { dir: dir.clone(), entry: saved.clone(), secret });
    let credentials = Credentials { user: saved.username.clone(), secret };
    add_connection(&state, saved.plan.clone(), credentials, Some(dir.clone()), persist, Some((dir, key)), &vault).await
}

/// Signing out always ends the connection; forgetting the saved sign-in can fail on its own and
/// is reported apart, so the GUI never keeps showing a connection that is gone.
#[derive(Default, Serialize)]
pub struct SignedOut {
    warnings: Vec<String>,
}

/// Forgets one saved sign-in: the secret first, and the list entry only once the secret is gone,
/// so a failure leaves an entry the person can see and retry rather than an orphaned secret.
/// Callers hold the connection lock, which a finishing sign-in also holds.
fn forget(dir: &std::path::Path, key: &str, secrets: &dyn crate::saved::Secrets) -> Result<(), String> {
    // A Mastodon API token is revoked on the server as well, in the background: it may fail
    // offline, and the local secret is forgotten either way.
    if let Ok(Some(stored)) = secrets.get(key) {
        crate::mastodon::revoke_stored(&stored);
        crate::misskey::revoke_stored(&stored);
    }
    if let Err(reason) = secrets.delete(key) {
        // The secret is still there: keep the entry for another try, but never restore it.
        let _ = crate::saved::mark_forget_failed(dir, key);
        return Err(reason);
    }
    crate::saved::remove(dir, key)
}

/// Removes a saved connection and its secret. A Mastodon API token is also revoked on the server
/// (best effort); a password is not, because there is no grant to end.
#[tauri::command]
pub fn forget_connection<R: tauri::Runtime>(
    key: String,
    app: tauri::AppHandle<R>,
    state: tauri::State<'_, Connection>,
) -> Result<(), String> {
    let dir = data_dir(&app).ok_or("No app data folder")?;
    let _held = state.lock()?;
    forget(&dir, &key, &crate::saved::Vault::platform())
}

fn sign_out_one(state: &Connection, connection_id: u32, dir: Option<&std::path::Path>, secrets: &dyn crate::saved::Secrets) -> Result<SignedOut, String> {
    let mut state = state.lock()?;
    let ended = state.connections.remove(&connection_id);
    if state.mail_watch.as_ref().is_some_and(|(id, _)| *id == connection_id) {
        state.mail_watch = None;
    }
    let mut result = SignedOut::default();
    // A saved connection's token is revoked by `forget`; one that was never saved is revoked here.
    if let Some(client) = ended.as_ref().filter(|active| active.saved.is_none()).and_then(|active| active.mastodon.clone()) {
        std::thread::spawn(move || { let _ = client.revoke(); });
    }
    if let Some(client) = ended.as_ref().filter(|active| active.saved.is_none()).and_then(|active| active.misskey.clone()) {
        std::thread::spawn(move || { let _ = client.revoke(); });
    }
    if let Some(mail) = ended.as_ref().and_then(|active| active.mail.as_ref()) {
        if let Err(error) = mail.forget_attachment_refs() { result.warnings.push(error); }
    }
    if let Some(key) = ended.and_then(|active| active.saved.clone()) {
        match dir {
            Some(dir) => {
                if let Err(reason) = forget(dir, &key, secrets) {
                    result.warnings.push(format!("Signed out, but the saved sign-in was not removed: {reason}"));
                }
            }
            None => result.warnings.push("Signed out, but the saved sign-in could not be reached".into()),
        }
    }
    Ok(result)
}

fn sign_out_all(state: &Connection, dir: Option<&std::path::Path>, secrets: &dyn crate::saved::Secrets) -> Result<SignedOut, String> {
    let mut state = state.lock()?;
    state.epoch += 1;
    let ended = std::mem::take(&mut state.connections);
    state.mail_watch = None;
    state.plan = None;
    if let Some(cancel) = state.oauth_cancel.take() {
        cancel.store(true, std::sync::atomic::Ordering::SeqCst);
    }
    // Saved connections' tokens are revoked by `forget` below; unsaved ones here.
    for client in ended.values().filter(|active| active.saved.is_none()).filter_map(|active| active.mastodon.clone()) {
        std::thread::spawn(move || { let _ = client.revoke(); });
    }
    for client in ended.values().filter(|active| active.saved.is_none()).filter_map(|active| active.misskey.clone()) {
        std::thread::spawn(move || { let _ = client.revoke(); });
    }
    let mut result = SignedOut::default();
    for mail in ended.values().filter_map(|active| active.mail.as_ref()) {
        if let Err(error) = mail.forget_attachment_refs() { result.warnings.push(error); }
    }
    if let Some(dir) = dir {
        match crate::saved::list(dir) {
            Ok(items) => {
                for item in items {
                    if let Err(reason) = forget(dir, &item.key, secrets) {
                        result.warnings.push(format!("{} @ {}: the saved sign-in was not removed: {reason}", item.username, item.server));
                    }
                }
            }
            Err(reason) => result.warnings.push(format!("Signed out, but saved sign-ins were not removed: {reason}")),
        }
    }
    Ok(result)
}

/// Ends one connection and forgets its saved sign-in. Its Mail cache stays on disk. A Mastodon API
/// token is revoked on the server (best effort); a password sign-in has nothing to revoke.
#[tauri::command]
pub fn disconnect_server<R: tauri::Runtime>(
    connection_id: u32,
    app: tauri::AppHandle<R>,
    state: tauri::State<'_, Connection>,
) -> Result<SignedOut, String> {
    let result = sign_out_one(&state, connection_id, data_dir(&app).as_deref(), &crate::saved::Vault::platform());
    if let Some(previews) = app.try_state::<crate::files_preview::Previews>() {
        previews.purge(|id| state.current(id).is_ok());
    }
    result
}

/// Ends every connection, cancels sign-ins in flight, and forgets every saved sign-in it can.
#[tauri::command]
pub fn disconnect_all<R: tauri::Runtime>(app: tauri::AppHandle<R>, state: tauri::State<'_, Connection>) -> Result<SignedOut, String> {
    let result = sign_out_all(&state, data_dir(&app).as_deref(), &crate::saved::Vault::platform());
    if let Some(previews) = app.try_state::<crate::files_preview::Previews>() {
        previews.purge(|id| state.current(id).is_ok());
    }
    result
}

async fn read_ap(
    state: &Connection,
    connection_id: u32,
    address: impl FnOnce(&Active) -> Option<Url>,
) -> Result<Value, String> {
    let active = state.current(connection_id)?;
    let url =
        address(&active).ok_or("This Actor or endpoint is not available on the connection")?;
    let document = tauri::async_runtime::spawn_blocking(move || {
        active.client.activitypub_document(url.as_str())
    })
    .await
    .map_err(|_| "ActivityPub request did not complete")?
    .map_err(|error| failure("ActivityPub", &error))?;
    state.current(connection_id)?;
    Ok(document)
}

#[tauri::command]
pub async fn actor_document(
    connection_id: u32,
    actor_id: String,
    state: tauri::State<'_, Connection>,
) -> Result<Value, String> {
    let active = state.current(connection_id)?;
    let url = active
        .actor_document_url(&actor_id)
        .ok_or("Actor is not available on this connection")?;
    let expected = actor_id.clone();
    if let Some(document) = active.actor_documents.lock()
        .map_err(|_| "Actor state is unavailable")?.get(&actor_id).cloned()
    {
        state.current(connection_id)?;
        return Ok(document);
    }
    let viewer = active.clone();
    let document =
        tauri::async_runtime::spawn_blocking(move || {
            let session = viewer.ap_session_url.as_deref()
                .ok_or_else(|| Error::Shape("No approved AP Session".into()))?;
            viewer.client.session_actor_document(session, url.as_str())
        })
            .await
            .map_err(|_| "Actor request did not complete")?
            .map_err(|error| failure("Actor", &error))?;
    state.current(connection_id)?;
    active.remember_actor_document(&expected, &document)?;
    Ok(document)
}

#[tauri::command]
pub async fn proxy_document(
    connection_id: u32,
    actor_id: String,
    object_id: String,
    state: tauri::State<'_, Connection>,
) -> Result<axismundi_client_core::activitypub::ProxyDocument, String> {
    proxy_read(connection_id, actor_id, object_id, state).await?.map_err(|error| failure("ActivityPub proxy", &error))
}

/// One proxy read, with the proxy's own answer kept apart from failures of this connection (the outer error).
async fn proxy_read(
    connection_id: u32,
    actor_id: String,
    object_id: String,
    state: tauri::State<'_, Connection>,
) -> Result<Result<axismundi_client_core::activitypub::ProxyDocument, Error>, String> {
    let active = state.current(connection_id)?;
    let actor = actor_document(connection_id, actor_id, state.clone()).await?;
    state.current(connection_id)?;
    let result = tauri::async_runtime::spawn_blocking(move || {
        let session = active.ap_session_url.as_deref()
            .ok_or_else(|| Error::Shape("No approved AP Session".into()))?;
        active.client.proxy_document(session, &actor, &object_id)
    })
    .await
    .map_err(|_| "Proxy request did not complete")?;
    state.current(connection_id)?;
    Ok(result)
}

#[tauri::command]
pub async fn ap_collection_page(
    connection_id: u32, viewer: String, url: String, item_properties: Option<Vec<String>>,
    locales: Option<Vec<String>>, state: tauri::State<'_, Connection>,
) -> Result<axismundi_client_core::activitypub::reader::CollectionPage, String> {
    use axismundi_client_core::activitypub::{pre_fep::session::advertises_item_properties, reader};
    let active = state.current(connection_id)?;
    active.actor_document_url(&viewer).ok_or("Viewer is not available on this connection.")?;
    let session = active.ap_session_url.as_deref().ok_or("No approved AP Session.")?;
    let supported = active.summary.activitypub_document.as_ref().is_some_and(advertises_item_properties);
    let mut projection = reader::projected_url(session, supported, &url, item_properties.as_deref());
    if let Some((_, canonical)) = &projection {
        let actor = actor_document(connection_id, viewer.clone(), state.clone()).await?;
        // This slice only supports the selected viewer's advertised follow collections.
        let advertised = ["following", "followers"].iter().any(|key| {
            actor[*key].as_str().and_then(credential_url).is_some_and(|candidate|
                candidate.origin() == canonical.origin() && candidate.path() == canonical.path()
            )
        });
        if !advertised { projection = None; }
    }
    let partial = projection.is_some();
    let document = if let Some((target, canonical)) = projection {
        tauri::async_runtime::spawn_blocking(move || active.client.read_collection_projection(&target, &canonical))
            .await.map_err(|_| "Collection request did not complete.")?
            .map_err(|error| failure("ActivityPub collection", &error))?
    } else {
        proxy_document(connection_id, viewer, url, state.clone()).await?.document
    };
    state.current(connection_id)?;
    let locales: Vec<_> = locales.iter().flatten().map(String::as_str).collect();
    reader::collection_page(&document, partial, &locales).map_err(|error| failure("ActivityPub collection", &error))
}

#[derive(Serialize)]
#[serde(tag = "state", rename_all = "camelCase")]
pub enum IdentityResult {
    Available { id: String, host: Option<String>, view: Box<axismundi_client_core::activitypub::reader::ItemView> },
    Unavailable { id: String, status: Option<u16> },
}

#[tauri::command]
pub async fn ap_resolve_identities<R: tauri::Runtime>(
    app: tauri::AppHandle<R>,
    connection_id: u32, viewer: String, ids: Vec<String>, locales: Option<Vec<String>>, fresh: Option<bool>,
    state: tauri::State<'_, Connection>,
) -> Result<Vec<IdentityResult>, String> {
    use axismundi_client_core::activitypub::{ResourceView, actor_cache, reader};
    let fresh = fresh.unwrap_or(false);
    let locales: Vec<_> = locales.iter().flatten().map(String::as_str).collect();
    let available = |id: &str, document: &Value| IdentityResult::Available {
        host: Url::parse(id).ok().and_then(|url| url.host_str().map(str::to_owned)),
        view: Box::new(reader::item(document, &locales)),
        id: id.to_owned(),
    };
    // The disk copy answers first; only Actors without a current copy (or all of them, on an explicit refresh) are
    // read through the proxy. One record per Actor IRI, whoever reads it (the Actor ledger), the acting Actor included.
    state.current(connection_id)?;
    let mut ids = ids;
    let mut seen = std::collections::BTreeSet::new();
    ids.retain(|id| seen.insert(id.clone()));
    let stored = {
        let ids = ids.clone();
        with_actor_cache(app.clone(), move |cache| Ok(ids.into_iter()
            .filter_map(|id| cache.get(&id).ok().flatten().map(|copy| (id, copy)))
            .collect::<std::collections::BTreeMap<_, _>>())).await.unwrap_or_default()
    };
    let current = |id: &String| !fresh && stored.get(id).is_some_and(|copy| actor_cache::is_current_now(copy.fetched_at));
    let misses: Vec<String> = ids.iter().filter(|id| !current(id)).cloned().collect();
    let reads = if misses.is_empty() { Vec::new() } else { resolve_collection_targets(connection_id, viewer.clone(), misses, fresh, state).await? };
    let mut read: std::collections::BTreeMap<String, Result<Arc<axismundi_client_core::activitypub::ProxyDocument>, ProxyFailure>> =
        reads.into_iter().collect();

    let fetched_at = actor_cache::now_seconds();
    let mut store = Vec::new();
    let mut forget = Vec::new();
    let results = ids.iter().map(|id| {
        if current(id) { return available(id, &stored[id].document); }
        match read.remove(id) {
            Some(Ok(response)) if !response.tombstone && ResourceView::from_document(&response.document, id.clone()).is_actor => {
                store.push((id.clone(), response.raw.clone()));
                available(id, &response.document)
            }
            Some(Ok(response)) => {
                forget.push(id.clone());
                IdentityResult::Unavailable { id: id.clone(), status: response.tombstone.then_some(response.status) }
            }
            Some(Err(failure)) => match (copy_after_failure(failure), stored.get(id)) {
                (CopyAfterFailure::Keep, Some(copy)) => available(id, &copy.document),
                (fate, _) => {
                    if fate == CopyAfterFailure::Forget { forget.push(id.clone()); }
                    IdentityResult::Unavailable { id: id.clone(), status: failure.status }
                }
            },
            None => IdentityResult::Unavailable { id: id.clone(), status: None },
        }
    }).collect();
    if !store.is_empty() || !forget.is_empty() {
        // Storing is best effort: a failure costs a later request, never this answer.
        let _ = with_actor_cache(app, move |cache| {
            for (id, raw) in store { cache.put(&id, &raw, fetched_at)?; }
            for id in forget { cache.remove(&id)?; }
            Ok(())
        }).await;
    }
    Ok(results)
}

async fn with_actor_cache<R: tauri::Runtime, T: Send + 'static>(
    app: tauri::AppHandle<R>,
    action: impl FnOnce(axismundi_client_core::activitypub::actor_cache::ActorCache) -> Result<T, String> + Send + 'static,
) -> Result<T, String> {
    let dir = data_dir(&app).ok_or("Local Actor cache is unavailable.")?;
    tauri::async_runtime::spawn_blocking(move || {
        std::fs::create_dir_all(&dir).map_err(|_| "Local Actor cache is unavailable.")?;
        action(axismundi_client_core::activitypub::actor_cache::ActorCache::open(&dir.join("activitypub-actor-cache.sqlite"))?)
    }).await.map_err(|_| "Actor cache operation did not complete.")?
}

#[derive(Serialize)]
#[serde(tag = "state", rename_all = "camelCase")]
pub enum ObjectResult {
    Available { id: String, view: Box<axismundi_client_core::activitypub::reader::ItemView> },
    Tombstone { id: String, deleted: Option<String> },
    Unavailable { id: String, status: Option<u16> },
}

#[tauri::command]
pub async fn ap_resolve_objects(
    connection_id: u32, viewer: String, ids: Vec<String>, locales: Option<Vec<String>>, fresh: Option<bool>,
    state: tauri::State<'_, Connection>,
) -> Result<Vec<ObjectResult>, String> {
    let reads = resolve_collection_targets(connection_id, viewer, ids, fresh.unwrap_or(false), state).await?;
    let locales: Vec<_> = locales.iter().flatten().map(String::as_str).collect();
    Ok(reads.into_iter().map(|(id, result)| object_result(id, result.as_deref().map_err(|failure| failure.status), &locales)).collect())
}

fn object_result(
    id: String, result: Result<&axismundi_client_core::activitypub::ProxyDocument, Option<u16>>, locales: &[&str],
) -> ObjectResult {
    match result {
        Ok(response) if response.tombstone => ObjectResult::Tombstone {
            id,
            deleted: response.document["deleted"].as_str().map(str::to_owned),
        },
        Ok(response) => ObjectResult::Available {
            id,
            view: Box::new(axismundi_client_core::activitypub::reader::item(&response.document, locales)),
        },
        Err(Some(410)) => ObjectResult::Tombstone { id, deleted: None },
        Err(status) => ObjectResult::Unavailable { id, status },
    }
}

#[cfg(test)]
#[test]
fn proxy_reads_join_in_flight_and_expire_when_finished() {
    use std::time::{Duration, Instant};
    let mut cache = std::collections::BTreeMap::new();
    let key = ("viewer".to_owned(), "https://example.test/note".to_owned());
    let start = Instant::now();
    let first = proxy_slot(&mut cache, &key, false, start);
    // In flight: every caller joins, even one asking for a fresh read.
    assert!(Arc::ptr_eq(&first, &proxy_slot(&mut cache, &key, true, start + Duration::from_secs(600))));
    first.read.set(Err(ProxyFailure { status: Some(503), target: false })).unwrap();
    // Finished and recent: reused, unless the caller refreshes.
    assert!(Arc::ptr_eq(&first, &proxy_slot(&mut cache, &key, false, start + Duration::from_secs(30))));
    let refreshed = proxy_slot(&mut cache, &key, true, start + Duration::from_secs(30));
    assert!(!Arc::ptr_eq(&first, &refreshed));
    refreshed.read.set(Err(ProxyFailure { status: Some(404), target: true })).unwrap();
    // Finished and old: asked again, and other expired reads are dropped.
    let other = ("viewer".to_owned(), "https://example.test/other".to_owned());
    proxy_slot(&mut cache, &other, false, start).read.set(Err(ProxyFailure::UNREAD)).unwrap();
    let later = start + PROXY_READ_REUSE + Duration::from_secs(31);
    assert!(!Arc::ptr_eq(&refreshed, &proxy_slot(&mut cache, &key, false, later)));
    assert!(!cache.contains_key(&other));
}

#[cfg(test)]
#[test]
fn the_same_404_drops_the_copy_only_when_the_target_said_it() {
    // What axismundi-object-projections/includes/proxy.php sends for each: `ax_op_proxy_refused` comes only from
    // axismundi_op_proxy_answer, i.e. the id's own origin (a remote server, or this site for its own ids) answered 404.
    let remote_404 = r#"{"code":"ax_op_proxy_refused","message":"The origin server did not provide this resource.","data":{"origin_status":404,"status":404}}"#;
    // The proxy route itself missing (plugin off): WordPress's own 404, nothing about the Actor.
    let proxy_404 = r#"{"code":"rest_no_route","message":"No route was found matching the URL and request method.","data":{"status":404}}"#;
    let fate = |body: &str| copy_after_failure(ProxyFailure::from_error(&Error::Status { status: 404, body: body.into() }));
    assert_eq!(fate(remote_404), CopyAfterFailure::Forget);
    assert_eq!(fate(proxy_404), CopyAfterFailure::Keep);
}

#[cfg(test)]
#[test]
fn only_the_target_servers_refusal_drops_a_stored_actor() {
    let status = |code: &str, status: u16| ProxyFailure::from_error(&Error::Status {
        status, body: serde_json::json!({"code": code, "data": {"status": status}}).to_string(),
    });
    let fate = |failure| copy_after_failure(failure);
    // Relayed from the Actor's own server: refused, missing or gone.
    for code in [403, 404, 410] { assert_eq!(fate(status("ax_op_proxy_refused", code)), CopyAfterFailure::Forget); }
    // Our side cannot act right now: neither drop the copy nor show it.
    assert_eq!(fate(status("ax_op_proxy_refused", 401)), CopyAfterFailure::Withhold);
    assert_eq!(fate(status("rest_not_logged_in", 401)), CopyAfterFailure::Withhold);
    assert_eq!(fate(status("ax_op_proxy_actor_forbidden", 403)), CopyAfterFailure::Withhold);
    // Transient, or about the proxy route rather than the Actor: the old copy stands.
    for (code, value) in [("ax_op_proxy_rate_limited", 429), ("ax_op_proxy_timeout", 504), ("ax_op_proxy_unreachable", 502),
        ("ax_op_proxy_invalid", 502), ("rest_no_route", 404), ("ax_op_proxy_blocked", 400)] {
        assert_eq!(fate(status(code, value)), CopyAfterFailure::Keep, "{code}");
    }
    assert_eq!(fate(ProxyFailure { status: Some(408), target: false }), CopyAfterFailure::Keep);
    assert_eq!(fate(ProxyFailure::UNREAD), CopyAfterFailure::Keep);
    // A body that is not our proxy's JSON is never read as the target's answer.
    assert_eq!(fate(ProxyFailure::from_error(&Error::Status { status: 404, body: "<html>".into() })), CopyAfterFailure::Keep);
}

#[cfg(test)]
#[test]
fn object_resolution_ipc_distinguishes_available_tombstone_and_refusal() {
    let id = "https://example.test/note";
    let response = axismundi_client_core::activitypub::ProxyDocument {
        status: 410, tombstone: true, raw: String::new(),
        document: serde_json::json!({"id": id, "type": "Tombstone", "deleted": "2026-12-05T00:00:00Z"}),
    };
    let render = |result| serde_json::to_value(object_result(id.into(), result, &[])).unwrap();
    assert_eq!(render(Ok(&response)), serde_json::json!({"state":"tombstone","id":id,"deleted":"2026-12-05T00:00:00Z"}));
    assert_eq!(render(Err(Some(410))), serde_json::json!({"state":"tombstone","id":id,"deleted":null}));
    assert_eq!(render(Err(Some(403))), serde_json::json!({"state":"unavailable","id":id,"status":403}));
    let available = axismundi_client_core::activitypub::ProxyDocument {
        status: 200, tombstone: false, raw: String::new(),
        document: serde_json::json!({"id": id, "type": "Note", "content": "current"}),
    };
    let available = serde_json::to_value(object_result(id.into(), Ok(&available), &[])).unwrap();
    assert_eq!(available["state"], "available");
    assert_eq!(available["view"]["content"], "current");
}

type CollectionTarget = (String, Result<Arc<axismundi_client_core::activitypub::ProxyDocument>, ProxyFailure>);

async fn resolve_collection_targets(
    connection_id: u32, viewer: String, ids: Vec<String>, fresh: bool, state: tauri::State<'_, Connection>,
) -> Result<Vec<CollectionTarget>, String> {
    // This command only uses proxy. Concurrent reads of one ID share a request; a finished read is
    // reused for PROXY_READ_REUSE unless the caller asks for a fresh one (an explicit refresh).
    static LIMIT: tokio::sync::Semaphore = tokio::sync::Semaphore::const_new(4);
    if ids.len() > 40 { return Err("At most 40 ActivityPub IDs may be resolved.".into()); }
    let active = state.current(connection_id)?;
    let actor = Arc::new(actor_document(connection_id, viewer.clone(), state.clone()).await?);
    let session = active.ap_session_url.clone().ok_or("No approved AP Session.")?;
    let mut seen = std::collections::BTreeSet::new();
    let mut tasks = Vec::new();
    for id in ids.into_iter().filter(|id| seen.insert(id.clone())) {
        let active = active.clone();
        let actor = actor.clone();
        let session = session.clone();
        let key = (viewer.clone(), id.clone());
        let slot = proxy_slot(&mut *active.collection_reads.lock().map_err(|_| "ActivityPub cache unavailable.")?,
            &key, fresh, std::time::Instant::now());
        tasks.push(tauri::async_runtime::spawn(async move {
            let result = slot.read.get_or_init(|| async {
                let _permit = LIMIT.acquire().await.map_err(|_| ProxyFailure::UNREAD)?;
                let active = active.clone();
                let target = id.clone();
                let response = tauri::async_runtime::spawn_blocking(move || active.client.proxy_document(&session, &actor, &target))
                    .await.map_err(|_| ProxyFailure::UNREAD)?
                    .map_err(|error| ProxyFailure::from_error(&error))?;
                Ok(Arc::new(response))
            }).await.clone();
            if result.is_err() && let Ok(mut cache) = active.collection_reads.lock()
                && cache.get(&key).is_some_and(|current| Arc::ptr_eq(current, &slot)) {
                    cache.remove(&key);
            }
            (id, result)
        }));
    }
    let mut resolved = Vec::new();
    for task in tasks {
        resolved.push(task.await.map_err(|_| "ActivityPub request did not complete.")?);
    }
    state.current(connection_id)?;
    Ok(resolved)
}

/// Opens a document by id. An Actor document comes from the Actor ledger on disk while that copy is current,
/// and `fresh` (Refresh profile) always asks the server; any other document is read through the proxy every time.
/// What a failed read does to a stored copy follows `copy_after_failure`: the Actor's own server refusing or no longer
/// having it drops the copy, so the caller shows the error instead of the old profile.
#[tauri::command]
#[allow(clippy::too_many_arguments)]
pub async fn collection_resource<R: tauri::Runtime>(
    app: tauri::AppHandle<R>,
    connection_id: u32,
    actor_id: String,
    object_id: Option<String>,
    locales: Option<Vec<String>>,
    language: Option<String>,
    fresh: Option<bool>,
    state: tauri::State<'_, Connection>,
) -> Result<CollectionResource, String> {
    use axismundi_client_core::activitypub::{ResourceView, actor_cache};
    if let Some(id) = object_id {
        let locales: Vec<_> = locales.iter().flatten().map(String::as_str).collect();
        state.current(connection_id)?;
        let key = id.clone();
        let stored = {
            let key = key.clone();
            with_actor_cache(app.clone(), move |cache| cache.get(&key)).await.ok().flatten()
        };
        let from_copy = |copy: &actor_cache::CachedActor, stale: bool| {
            let mut resource = CollectionResource::document(&copy.document, id.clone(), copy.raw.clone(), false, &locales);
            resource.cached = Some(CachedCopy { fetched_at: copy.fetched_at, stale });
            resource
        };
        if !fresh.unwrap_or(false) && let Some(copy) = stored.as_ref().filter(|copy| actor_cache::is_current_now(copy.fetched_at)) {
            return Ok(from_copy(copy, false));
        }
        let forget = |app: tauri::AppHandle<R>, key: String| async move {
            let _ = with_actor_cache(app, move |cache| cache.remove(&key)).await;
        };
        let response = match proxy_read(connection_id, actor_id.clone(), id.clone(), state).await? {
            Ok(response) => response,
            Err(error) => {
                let fate = copy_after_failure(ProxyFailure::from_error(&error));
                match (&fate, stored.as_ref()) {
                    (CopyAfterFailure::Keep, Some(copy)) => return Ok(from_copy(copy, true)),
                    (CopyAfterFailure::Forget, Some(_)) => forget(app, key).await,
                    _ => {}
                }
                return Err(failure("ActivityPub proxy", &error));
            }
        };
        if !response.tombstone && ResourceView::from_document(&response.document, id.clone()).is_actor {
            // Storing is best effort: a failure costs a later request, never this answer.
            let raw = response.raw.clone();
            let _ = with_actor_cache(app, move |cache| cache.put(&key, &raw, actor_cache::now_seconds())).await;
        } else if stored.is_some() {
            forget(app, key).await;
        }
        let mut resource = CollectionResource::document(&response.document, id, response.raw, response.tombstone, &locales);
        // The same response as a collection page, so a collection opened by id starts from it instead of reading it
        // again; anything that is not a Collection type stays a plain document.
        if !response.tombstone {
            resource.collection = axismundi_client_core::activitypub::reader::collection_page(&response.document, false, &locales).ok();
        }
        return Ok(resource);
    }
    // The acting Actor's document is kept per connection, so a language switch reads it again without a request.
    let document = actor_document(connection_id, actor_id.clone(), state).await?;
    let locales: Vec<_> = locales.iter().flatten().map(String::as_str).collect();
    Ok(CollectionResource {
        view: ResourceView::from_document_choosing(&document, actor_id, &locales, &LanguageChoice::parse(language.as_deref())),
        raw: None,
        tombstone: false,
        collection: None,
        item: None,
        cached: None,
    })
}

#[derive(Serialize)]
pub struct CollectionResource {
    view: axismundi_client_core::activitypub::ResourceView,
    raw: Option<String>,
    tombstone: bool,
    /// Set when the document is a Collection or CollectionPage (by its type, through its context).
    collection: Option<axismundi_client_core::activitypub::reader::CollectionPage>,
    /// The same document read as a card reads a collection member, for the single-document layout. Null for the
    /// acting Actor's own document, which the profile header draws.
    item: Option<axismundi_client_core::activitypub::reader::ItemView>,
    /// Set when the document is the Actor ledger's disk copy rather than an answer read just now.
    cached: Option<CachedCopy>,
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub struct CachedCopy {
    /// Unix seconds of the read the copy came from.
    fetched_at: i64,
    /// The server was asked and could not answer (offline, rate limited, a server error), so this is the old copy.
    stale: bool,
}

impl CollectionResource {
    fn document(document: &Value, id: String, raw: String, tombstone: bool, locales: &[&str]) -> Self {
        Self::document_choosing(document, id, raw, tombstone, locales, &LanguageChoice::Auto)
    }

    fn document_choosing(
        document: &Value, id: String, raw: String, tombstone: bool, locales: &[&str], choice: &LanguageChoice,
    ) -> Self {
        Self {
            view: axismundi_client_core::activitypub::ResourceView::from_document_choosing(document, id, locales, choice),
            raw: Some(raw),
            tombstone,
            collection: None,
            item: Some(axismundi_client_core::activitypub::reader::item_choosing(document, locales, choice)),
            cached: None,
        }
    }
}

/// The local fixture, opened as a document the way `collection_resource` opens one by id.
///
/// - `note` (default): the original Note fixture.
/// - `object`: the card fixture's `type: Object` sample on its own, with its root `@context`.
/// - `page`: every card sample embedded in one OrderedCollectionPage. The members drop their own `@context` and
///   inherit the page's, as members of a real page do, and the page goes through the same collection reader.
/// Debug builds only: the sample documents are not shipped.
#[cfg(any(debug_assertions, test))]
#[tauri::command]
pub fn local_collection_fixture(sample: Option<String>, locales: Option<Vec<String>>) -> Result<CollectionResource, String> {
    let locales: Vec<&str> = locales.iter().flatten().map(String::as_str).collect();
    let raw = match sample.as_deref().unwrap_or("note") {
        "note" => include_str!("../fixtures/activitypub-note.jsonld").to_owned(),
        "object" => {
            let object = card_samples()?.into_iter().find(|card| card["type"] == "Object").ok_or("Card fixture has no Object")?;
            serde_json::to_string_pretty(&object).map_err(|_| "Invalid card fixture")?
        }
        "page" => {
            let members: Vec<Value> = card_samples()?.into_iter().map(|mut card| {
                if let Some(card) = card.as_object_mut() { card.remove("@context"); }
                card
            }).collect();
            serde_json::to_string_pretty(&serde_json::json!({
                "@context": "https://www.w3.org/ns/activitystreams",
                "id": "https://example.test/cards?page=1",
                "type": "OrderedCollectionPage",
                "partOf": "https://example.test/cards",
                "totalItems": members.len(),
                "orderedItems": members,
            })).map_err(|_| "Invalid card fixture")?
        }
        _ => return Err("Unknown local fixture".into()),
    };
    let document: Value = serde_json::from_str(&raw).map_err(|_| "Invalid local fixture")?;
    let id = document["id"].as_str().ok_or("Local fixture has no ID")?.to_owned();
    let mut resource = CollectionResource::document(&document, id, raw.clone(), false, &locales);
    resource.collection = axismundi_client_core::activitypub::reader::collection_page(&document, false, &locales).ok();
    Ok(resource)
}

#[cfg(any(debug_assertions, test))]
fn card_samples() -> Result<Vec<Value>, String> {
    serde_json::from_str(include_str!("../fixtures/activitypub-cards.jsonld")).map_err(|_| "Invalid card fixture".into())
}

/// One AS2 document per card type, read through the same projection as any Object. For checking card bodies by hand.
#[cfg(any(debug_assertions, test))]
#[tauri::command]
pub fn local_object_cards_fixture(locales: Option<Vec<String>>) -> Result<Vec<axismundi_client_core::activitypub::reader::ItemView>, String> {
    let documents = card_samples()?;
    let locales: Vec<&str> = locales.iter().flatten().map(String::as_str).collect();
    Ok(documents.iter().map(|document| axismundi_client_core::activitypub::reader::item(document, &locales)).collect())
}

async fn with_drafts<R: tauri::Runtime, T: Send + 'static>(
    app: tauri::AppHandle<R>,
    action: impl FnOnce(axismundi_client_core::activitypub::drafts::DraftStore) -> Result<T, String> + Send + 'static,
) -> Result<T, String> {
    let dir = data_dir(&app).ok_or("Local draft storage is unavailable.")?;
    tauri::async_runtime::spawn_blocking(move || {
        std::fs::create_dir_all(&dir).map_err(|_| "Local draft storage is unavailable.")?;
        action(axismundi_client_core::activitypub::drafts::DraftStore::open(&dir.join("activitypub-drafts.sqlite"))?)
    }).await.map_err(|_| "Draft operation did not complete.")?
}

#[tauri::command]
pub async fn list_ap_drafts<R: tauri::Runtime>(app: tauri::AppHandle<R>) -> Result<Vec<axismundi_client_core::activitypub::drafts::DraftRow>, String> {
    with_drafts(app, |store| store.list()).await
}

#[tauri::command]
pub async fn save_ap_draft<R: tauri::Runtime>(app: tauri::AppHandle<R>, key: Option<String>, raw: String) -> Result<axismundi_client_core::activitypub::drafts::DraftRow, String> {
    let key = key.map(|key| key.parse::<i64>().map_err(|_| "Invalid draft key.")).transpose()?;
    with_drafts(app, move |store| store.save(key, raw)).await
}

#[tauri::command]
pub async fn read_ap_draft<R: tauri::Runtime>(app: tauri::AppHandle<R>, key: String, locales: Option<Vec<String>>) -> Result<CollectionResource, String> {
    let key = key.parse::<i64>().map_err(|_| "Invalid draft key.")?;
    with_drafts(app, move |store| {
        let draft = store.read(key)?;
        if draft.media_type != "application/activity+json" {
            return Err("Unsupported draft document format.".into());
        }
        let id = draft.document["id"].as_str().unwrap_or_default().to_owned();
        Ok(CollectionResource::document(&draft.document, id, draft.raw, false, &locales.iter().flatten().map(String::as_str).collect::<Vec<_>>()))
    }).await
}

#[tauri::command]
pub async fn read_ap_image(
    url: String, follow_redirects: Option<bool>, connection_id: Option<u32>, full: Option<bool>, state: tauri::State<'_, Connection>,
) -> Result<tauri::ipc::Response, String> {
    // Only the server of the connection showing this document may be on a private network. Other
    // signed-in servers are not exempt, and a document read without a connection exempts nothing.
    let trusted: Vec<String> = match connection_id {
        Some(id) => vec![state.current(id)?.login.0.clone()],
        None => Vec::new(),
    };
    tauri::async_runtime::spawn_blocking(move || {
        // `full`: an image the reader opened on purpose (a media viewer) may be larger than one shown inline.
        let read = if full.unwrap_or(false) { axismundi_client_core::activitypub::read_full_public_image }
            else { axismundi_client_core::activitypub::read_public_image };
        read(&url, follow_redirects.unwrap_or(false), &trusted)
            .map(tauri::ipc::Response::new).map_err(|error| failure("Image", &error))
    }).await.map_err(|_| "Image request did not complete.")?
}

/// A document already read, read again with another language choice ("auto", "default" or a tag). Nothing is
/// requested: the translations are in the text the reader already has, so switching never goes back to the server.
#[tauri::command]
pub fn ap_localize(raw: String, id: String, language: Option<String>, locales: Option<Vec<String>>) -> Result<CollectionResource, String> {
    let document: Value = serde_json::from_str(&raw).map_err(|_| "The document is not valid JSON.")?;
    let locales: Vec<_> = locales.iter().flatten().map(String::as_str).collect();
    Ok(CollectionResource::document_choosing(&document, id, raw, false, &locales, &LanguageChoice::parse(language.as_deref())))
}

/// What each top-level key of a Draft means through the client's bundled contexts, for the editor's blocks.
#[tauri::command]
pub fn ap_draft_terms(raw: String) -> Result<Vec<axismundi_client_core::activitypub::reader::KeyTerm>, String> {
    if raw.len() > 1024 * 1024 { return Err("Draft exceeds 1 MiB.".into()); }
    let document: Value = serde_json::from_str(&raw).map_err(|_| "Invalid JSON.")?;
    Ok(axismundi_client_core::activitypub::reader::key_terms(&document))
}

#[tauri::command]
pub fn preview_ap_draft(raw: String, locales: Vec<String>) -> Result<CollectionResource, String> {
    if raw.len() > 1024 * 1024 { return Err("Draft exceeds 1 MiB.".into()); }
    let doc: Value = serde_json::from_str(&raw).map_err(|_| "Invalid JSON.")?;
    let id = doc["id"].as_str().unwrap_or_default().to_owned();
    Ok(CollectionResource::document(&doc, id, raw, false, &locales.iter().map(String::as_str).collect::<Vec<_>>()))
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub struct DraftSubmission {
    actor_id: Option<String>,
    outcome: axismundi_client_core::activitypub::submission::Submission,
}

#[tauri::command]
pub async fn ap_draft_submission<R: tauri::Runtime>(app: tauri::AppHandle<R>, key: String) -> Result<DraftSubmission, String> {
    let key = key.parse::<i64>().map_err(|_| "Invalid draft key.")?;
    with_drafts(app, move |store| {
        let draft = store.read(key)?;
        Ok(DraftSubmission { actor_id: draft.actor_id, outcome: draft.submission })
    }).await
}

#[tauri::command]
pub async fn submit_ap_draft<R: tauri::Runtime>(
    app: tauri::AppHandle<R>, connection_id: u32, actor_id: String, key: String,
    state: tauri::State<'_, Connection>,
) -> Result<axismundi_client_core::activitypub::submission::Submission, String> {
    use axismundi_client_core::activitypub::submission::Submission;
    let key = key.parse::<i64>().map_err(|_| "Invalid draft key.")?;
    let active = state.current(connection_id)?;
    let actor = actor_document(connection_id, actor_id.clone(), state.clone()).await?;
    let outbox = active.actors_url.as_ref()
        .and_then(|root| validated_outbox(root, actor["outbox"].as_str()?))
        .ok_or("The Actor does not advertise an approved outbox.")?;
    let session = active.ap_session_url.clone().ok_or("No approved AP Session.")?;
    state.current(connection_id)?;
    with_drafts(app, move |mut store| {
        let (idempotency_key, raw) = store.begin_submission(key, &actor_id)?;
        let result = active.client.submit_note(&session, outbox.as_str(), &idempotency_key, &raw)
            .unwrap_or(Submission::Unknown);
        store.finish_submission(key, &result)?;
        Ok(result)
    }).await
}

async fn with_likes<R: tauri::Runtime, T: Send + 'static>(
    app: tauri::AppHandle<R>,
    action: impl FnOnce(axismundi_client_core::activitypub::likes::LikeStore) -> Result<T, String> + Send + 'static,
) -> Result<T, String> {
    let dir = data_dir(&app).ok_or("Local Like records are unavailable.")?;
    tauri::async_runtime::spawn_blocking(move || {
        std::fs::create_dir_all(&dir).map_err(|_| "Local Like records are unavailable.")?;
        action(axismundi_client_core::activitypub::likes::LikeStore::open(&dir.join("activitypub-likes.sqlite"))?)
    }).await.map_err(|_| "Like operation did not complete.")?
}

/// Asks the connection's WordPress Activity ledger for `actor_id`'s effective Like of `object_id`. `None` when it
/// cannot be asked (no WordPress on this connection, the namespace not advertised, a failed read): the button then
/// keeps this client's own record, which is "not known" for a Like made elsewhere. Blocking.
fn ledger_like(active: &Active, actor_id: &str, object_id: &str) -> Option<Option<String>> {
    let me = active.wordpress_me.as_ref()?;
    // Only the Actor's own server records its Likes; another server's "none" says nothing about this Actor and
    // must not settle the record (Like records are per Actor, shared by every connection).
    if url::Url::parse(actor_id).ok()?.origin() != me.origin() {
        return None;
    }
    let index = active.wordpress_namespace_index("axismundi/activitypub").ok()?;
    active.client.wp_effective_like(me, index, actor_id, object_id).ok()
}

/// The Like button's state for `actor_id` and `object_id`: the server ledger's answer when it can be asked, so a
/// Like made on another device or the web shows as Liked and can be undone here; otherwise this client's record.
#[tauri::command]
pub async fn ap_like_state<R: tauri::Runtime>(
    app: tauri::AppHandle<R>, connection_id: u32, actor_id: String, object_id: String,
    state: tauri::State<'_, Connection>,
) -> Result<axismundi_client_core::activitypub::likes::LikeState, String> {
    let active = state.current(connection_id)?;
    with_likes(app, move |likes| match ledger_like(&active, &actor_id, &object_id) {
        Some(effective) => likes.settle(&actor_id, &object_id, effective.as_deref()),
        None => likes.state(&actor_id, &object_id),
    }).await
}

/// Likes (`undo` false) or unlikes `object_id` as `actor_id` through its outbox. No draft is made: the Activity is
/// one fixed shape, and the local record keeps the Idempotency-Key until the result is known.
#[tauri::command]
pub async fn ap_like<R: tauri::Runtime>(
    app: tauri::AppHandle<R>, connection_id: u32, actor_id: String, object_id: String, undo: Option<bool>,
    state: tauri::State<'_, Connection>,
) -> Result<axismundi_client_core::activitypub::likes::LikeState, String> {
    use axismundi_client_core::activitypub::submission::Submission;
    let undo = undo.unwrap_or(false);
    let active = state.current(connection_id)?;
    let actor = actor_document(connection_id, actor_id.clone(), state.clone()).await?;
    let outbox = active.actors_url.as_ref()
        .and_then(|root| validated_outbox(root, actor["outbox"].as_str()?))
        .ok_or("The Actor does not advertise an approved outbox.")?;
    let session = active.ap_session_url.clone().ok_or("No approved AP Session.")?;
    state.current(connection_id)?;
    with_likes(app, move |likes| {
        let step = if undo { likes.begin_unlike(&actor_id, &object_id)? } else { likes.begin_like(&actor_id, &object_id)? };
        let raw = serde_json::json!({
            "@context": "https://www.w3.org/ns/activitystreams",
            "type": if undo { "Undo" } else { "Like" },
            "actor": actor_id,
            "object": step.like.as_deref().unwrap_or(&object_id),
        }).to_string();
        let result = active.client.submit_note(&session, outbox.as_str(), &step.key, &raw).unwrap_or(Submission::Unknown);
        let recorded = match step.like {
            Some(like) => likes.finish_unlike(&actor_id, &object_id, &like, &result)?,
            None => likes.finish_like(&actor_id, &object_id, &result)?,
        };
        // A 200 replay names the Activity first answered, which another device may since have undone: the ledger,
        // when it can be asked, decides what the button shows now.
        match ledger_like(&active, &actor_id, &object_id) {
            Some(effective) => likes.settle(&actor_id, &object_id, effective.as_deref()),
            None => Ok(recorded),
        }
    }).await
}

#[tauri::command]
pub async fn outbox_page(
    connection_id: u32,
    actor_id: String,
    state: tauri::State<'_, Connection>,
) -> Result<Value, String> {
    read_ap(&state, connection_id, |active| {
        active.outbox_page_url(&actor_id)
    })
    .await
}

#[tauri::command]
pub async fn object_by_id(
    connection_id: u32,
    actor_id: String,
    object_id: String,
    state: tauri::State<'_, Connection>,
) -> Result<Value, String> {
    let active = state.current(connection_id)?;
    let url = active
        .object_url(&actor_id, &object_id)
        .ok_or("Invalid Object URI or Actor")?;
    let expected = object_id.clone();
    let document =
        tauri::async_runtime::spawn_blocking(move || Client::public_as2_document(url.as_str()))
            .await
            .map_err(|_| "Object request did not complete")?
            .map_err(|error| failure("Object", &error))?;
    state.current(connection_id)?;
    if document["id"].as_str() != Some(expected.as_str()) {
        return Err("The response does not identify the requested Object".into());
    }
    Ok(document)
}

fn validated_outbox(actors_url: &Url, address: &str) -> Option<Url> {
    let url = credential_url(address)?;
    let prefix = format!("{}/", actors_url.path());
    let collection_prefix = format!("{}/collections/", actors_url.path().strip_suffix("/actors")?);
    let actor_uuid = url.path().strip_prefix(&collection_prefix).or_else(|| {
        url.path().strip_prefix(&prefix)?.strip_suffix("/outbox")
    })?;
    (url.origin() == actors_url.origin()
        && url.query().is_none()
        && actor_uuid.len() == 36
        && actor_uuid
            .bytes()
            .all(|ch| ch.is_ascii_hexdigit() || ch == b'-'))
    .then_some(url)
}

fn login_plan(discovery: &Discovery) -> (LoginPlan, Vec<String>) {
    let mut plan = LoginPlan::default();
    let mut notices = Vec::new();
    if let Probe::Found(info) | Probe::LoginRequired(info) = &discovery.jmap {
        plan.jmap = credential_url(&info.session_url).map(|url| url.to_string());
        if plan.jmap.is_none() {
            notices.push("JMAP requires HTTPS outside loopback development.".into());
        }
    }
    if let Probe::Found(info) = &discovery.wordpress {
        if let Some(index) = credential_url(&info.index_url) {
            if plan
                .jmap
                .as_deref()
                .is_some_and(|jmap| !same_origin(jmap, index.as_str()))
            {
                notices.push("WordPress and JMAP are on different origins. Only JMAP will receive these credentials.".into());
            } else if index.path().ends_with("/wp-json/") && index.query().is_none() {
                if info.namespaces.iter().any(|name| name == "wp/v2") {
                    plan.wordpress = index.join("wp/v2/users/me").ok().map(|url| url.to_string());
                    if plan.wordpress.is_some() {
                        plan.wordpress_rest = Some(WordPressRest {
                            index_url: info.index_url.clone(),
                            found_by: info.found_by.into(),
                            namespaces: info.namespaces.clone(),
                            application_passwords: info.application_passwords.clone(),
                        });
                    }
                }
            } else {
                // Found through ?rest_route=/ (or another non-path root). Discovery can use it;
                // signing in cannot yet, because the Actor and outbox routes are derived by path.
                notices.push(
                    "WordPress was found at a ?rest_route= address. Signing in through it is not supported yet."
                        .into(),
                );
            }
        } else {
            notices.push("WordPress requires HTTPS outside loopback development.".into());
        }
    }
    if let Probe::Found(instance) = &discovery.mastodon {
        match credential_url(&instance.base) {
            Some(url) => plan.mastodon = Some(url.origin().ascii_serialization()),
            None => notices.push("The Mastodon API requires HTTPS outside loopback development.".into()),
        }
    }
    if let Probe::Found(instance) = &discovery.misskey {
        match credential_url(&instance.base) {
            Some(url) if instance.miauth => plan.misskey = Some(url.origin().ascii_serialization()),
            Some(_) => notices.push("This Misskey API server does not offer MiAuth sign-in.".into()),
            None => notices.push("The Misskey API requires HTTPS outside loopback development.".into()),
        }
    }
    // Only the well-known endpoint can advertise the AP Session.
    if let Probe::Found(info) = &discovery.activitypub_session {
        match credential_url(&info.session_url) {
            Some(url) if plan.addresses().iter().all(|address| same_origin(address, url.as_str())) => {
                plan.activitypub = Some(url.to_string());
            }
            Some(_) => notices.push("ActivityPub is on a different origin and will not receive these credentials.".into()),
            None => notices.push("ActivityPub requires HTTPS outside loopback development.".into()),
        }
    }
    (plan, notices)
}

pub(crate) fn credential_url(value: &str) -> Option<Url> {
    let url = Url::parse(value).ok()?;
    let loopback = match url.host() {
        Some(Host::Domain("localhost")) => true,
        Some(Host::Ipv4(ip)) => ip.is_loopback(),
        Some(Host::Ipv6(ip)) => ip.is_loopback(),
        _ => false,
    };
    (url.host().is_some()
        && url.username().is_empty()
        && url.password().is_none()
        && url.fragment().is_none()
        && (url.scheme() == "https" || (url.scheme() == "http" && loopback)))
        .then_some(url)
}

fn same_origin(a: &str, b: &str) -> bool {
    matches!((credential_url(a), credential_url(b)), (Some(a), Some(b)) if a.origin() == b.origin())
}

fn connect(
    plan: LoginPlan,
    credentials: Credentials,
    data_dir: Option<std::path::PathBuf>,
) -> Result<(Connected, Active), String> {
    let username = credentials.user.clone();
    let login = (plan.origin(), username.clone(), crate::saved::PASSWORD);
    let server = plan.origin();
    let client = Client::new(credentials);
    let mut mail = None;
    let mut contacts = None;
    let mut files_session = None;
    let mut todo_session = None;
    let mut stalwart_session = None;
    let mut connected = Connected {
        username: username.clone(),
        server,
        ..Connected::default()
    };
    if let Some(address) = &plan.wordpress {
        match client.wordpress_user_document(address) {
            Ok(document) => {
                connected.wordpress = document["name"].as_str().map(str::to_owned);
                connected.wordpress_document = Some(document);
                connected.wordpress_rest = plan.wordpress_rest.clone();
            }
            Err(error) => {
                let message = match error.code.as_str() {
                    "incorrect_password" => "The application password is incorrect or was revoked.",
                    "invalid_username" | "invalid_email" => "WordPress could not find that user.",
                    "application_passwords_disabled" => "This site has disabled application passwords.",
                    "application_passwords_disabled_for_user" => "Application passwords are disabled for this user.",
                    "rest_not_logged_in" => "Authentication failed. Check the credentials and whether the server receives the Authorization header.",
                    "transport" => &error.message,
                    _ => "Could not sign in.",
                };
                let status = error.status.map(|status| format!(" (HTTP {status})")).unwrap_or_default();
                connected.errors.push(format!("WordPress: {message}{status}"));
            }
        }
    }
    if let Some(address) = &plan.jmap {
        let session = client
            .session_document(address)
            .and_then(|(session, document)| {
                if !same_origin(address, &session.api_url) {
                    return Err(Error::Shape(
                        "JMAP API origin differs from the approved Session origin".into(),
                    ));
                }
                // A server may return its Session document to anonymous visitors.
                client.echo(
                    &session,
                    serde_json::json!({"connectionProbe": true}),
                    "connect",
                )?;
                Ok((session, document))
            });
        match session {
            Ok((session, document)) => {
                if let Some(reason) = session.empty_account_diagnostic() {
                    connected.errors.push(format!("JMAP: {reason}"));
                }
                summarize_jmap(&mut connected, &session, document);
                if !session.accounts_with(axismundi_client_core::jmap::filenode::CAPABILITY).is_empty() {
                    files_session = Some(session.clone());
                }
                if !session.accounts_with(axismundi_client_core::jmap::todo::CAPABILITY).is_empty() {
                    todo_session = Some(session.clone());
                }
                if axismundi_client_core::jmap::stalwart::management_account(&session).is_some() {
                    stalwart_session = Some(session.clone());
                }
                if session.capabilities.contains_key(axismundi_client_core::jmap::contacts::CAPABILITY) {
                    match data_dir.as_deref() {
                        Some(dir) => match crate::contacts::Contacts::open(dir, session.clone(), &username) {
                            Ok(opened) => contacts = Some(opened),
                            Err(error) => connected.errors.push(error),
                        },
                        None => connected.errors.push("Contacts cache: no app data folder.".into()),
                    }
                }
                if session.capabilities.contains_key(axismundi_client_core::jmap::mail::CAPABILITY) {
                    match data_dir.as_deref() {
                        Some(dir) => match crate::mail::Mail::open(dir, session, &username) {
                            Ok(opened) => mail = Some(opened),
                            Err(error) => connected.errors.push(error),
                        },
                        None => connected.errors.push("Mail cache: no app data folder.".into()),
                    }
                }
            }
            Err(error) => connected.errors.push(failure("JMAP", &error)),
        }
    }
    if let Some(address) = &plan.activitypub {
        match client.acting_session(address) {
            Ok((actors, document)) => {
                connected.activitypub = Some(actors);
                connected.activitypub_document = Some(document);
            }
            Err(error) => connected.errors.push(failure("ActivityPub", &error)),
        }
    }
    if connected.wordpress.is_none() && connected.jmap.is_none() && connected.activitypub.is_none()
    {
        return Err(connected.errors.join(" "));
    }
    let actors_url = plan
        .activitypub
        .as_deref()
        .and_then(credential_url)
        .and_then(|url| url.join("../../activitypub/actors").ok());
    let actor_ids = connected
        .activitypub
        .iter()
        .flatten()
        .map(|actor| actor.id.clone())
        .collect();
    let wordpress_me = connected.wordpress.as_ref()
        .and_then(|_| plan.wordpress.as_deref())
        .and_then(credential_url);
    let active = Active {
            summary: Connected::default(),
            login,
            saved: None,
            client: Arc::new(client),
            jmap_address: connected.jmap.as_ref().and(plan.jmap.clone()),
            mail,
            contacts,
            files_session,
            todo_session,
            stalwart_session,
            mastodon: None,
            misskey: None,
            wordpress_me,
            wordpress_types: Default::default(),
            wordpress_taxonomies: Default::default(),
            actors_url,
            ap_session_url: plan.activitypub.clone(),
            actor_ids,
            actor_documents: Default::default(),
            outboxes: Default::default(),
            collection_reads: Default::default(),
    };
    if let Some(session) = active.ap_session_url.as_deref() {
        for id in &active.actor_ids {
            match active.client.session_actor_document(session, id) {
                Ok(document) => {
                    if let Err(error) = active.remember_actor_document(id, &document) {
                        connected.errors.push(format!("Actor: {error}"));
                    }
                }
                Err(error) => connected.errors.push(failure("Actor", &error)),
            }
        }
    }
    Ok((connected, active))
}

pub(crate) fn failure(service: &str, error: &Error) -> String {
    // Never send arbitrary remote response bodies back to the webview.
    match error {
        Error::Problem { status, .. } | Error::Status { status, .. } => {
            format!("{service}: HTTP {status}.")
        }
        Error::Transport(_) => format!("{service}: request failed."),
        Error::Shape(_) => format!("{service}: unexpected response or unapproved API origin."),
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::saved::Secrets;
    use axismundi_client_core::discovery::{Jmap, WordPress, discover};

    #[test]
    fn local_fixture_uses_the_same_projection_and_preserves_raw() {
        let result = serde_json::to_value(local_collection_fixture(None, None).unwrap()).unwrap();
        let raw = include_str!("../fixtures/activitypub-note.jsonld");
        let note: Value = serde_json::from_str(raw).unwrap();
        assert_eq!(result["raw"], raw);
        assert_eq!(result["view"]["id"], note["id"]);
        assert_eq!(result["view"]["name"], "Local Note");
        assert_eq!(result["view"]["media"], serde_json::json!(["https://example.test/fixture-image.png"]));
        assert_eq!(result["view"]["mediaRefs"][0]["role"], "attachment");
        assert_eq!(result["view"]["mediaRefs"][0]["candidates"][0]["href"], "https://example.test/fixture-image.png");
        assert!(result["view"].get("https://example.test/ns#fixtureMarker").is_none());
    }

    #[test]
    fn the_card_samples_read_the_same_as_page_members_and_as_one_document() {
        let cards = serde_json::to_value(local_object_cards_fixture(None).unwrap()).unwrap();
        // Every sample names only the AS2 context, so dropping it on a member changes nothing but where it comes from.
        assert!(card_samples().unwrap().iter().all(|card| card["@context"] == "https://www.w3.org/ns/activitystreams"));
        let page = serde_json::to_value(local_collection_fixture(Some("page".into()), None).unwrap()).unwrap();
        let raw: Value = serde_json::from_str(page["raw"].as_str().unwrap()).unwrap();
        assert!(raw["orderedItems"].as_array().unwrap().iter().all(|member| member.get("@context").is_none()));
        assert_eq!(page["collection"]["kind"], "page");
        assert_eq!(page["collection"]["totalItems"], 17);
        let members = page["collection"]["members"].as_array().unwrap();
        assert_eq!(members.len(), 17);
        for (member, card) in members.iter().zip(cards.as_array().unwrap()) {
            assert_eq!(member["form"], "embedded");
            assert_eq!(&member["view"], card, "a member inherits the page context and reads as the standalone card");
        }
        let object = serde_json::to_value(local_collection_fixture(Some("object".into()), None).unwrap()).unwrap();
        assert_eq!(object["view"]["id"], "https://example.test/cards/object");
        assert!(object["collection"].is_null(), "a single Object is not read as a collection");
        assert!(local_collection_fixture(Some("other".into()), None).is_err());
    }

    #[test]
    fn the_card_fixture_reads_every_type_through_the_projection() {
        let cards = serde_json::to_value(local_object_cards_fixture(None).unwrap()).unwrap();
        let by = |kind: &str| cards.as_array().unwrap().iter().find(|card| card["types"][0] == kind).unwrap().clone();
        assert_eq!(by("Event")["location"][0]["name"], "Busan Hall");
        assert_eq!(by("Question")["oneOf"][0]["totalItems"], 6);
        assert_eq!(by("Place")["latitude"], 35.153);
        assert_eq!(by("Video")["duration"], "PT2M30S");
        // A Note's `url` stays a link; only Image, Video, Audio and Document cards read it as media.
        assert_eq!(by("Note")["urls"][0], "https://example.test/@alice/note");
        assert_eq!(cards.as_array().unwrap().len(), 17);
        let card = |id: &str| cards.as_array().unwrap().iter().find(|card| card["id"] == id).unwrap().clone();
        // `as:Event` reads as Event; a bare url string takes the Image's own mediaType and size.
        assert_eq!(card("https://example.test/cards/event-iri")["types"], serde_json::json!(["Event"]));
        let bare = card("https://example.test/cards/image-bare-url");
        let candidate = &bare["mediaRefs"].as_array().unwrap().iter().find(|r| r["role"] == "url").unwrap()["candidates"][0];
        assert_eq!((candidate["mediaType"].clone(), candidate["width"].clone()), (serde_json::json!("image/png"), serde_json::json!(640)));
    }

    #[test]
    fn collection_resource_matches_gui_fixture() {
        use axismundi_client_core::activitypub::ResourceView;
        let raw = r#"{"@context":"https://www.w3.org/ns/activitystreams","id":"https://example.test/page","type":"OrderedCollectionPage","orderedItems":[{"id":"https://example.test/item","type":"Create"}],"next":"https://example.test/next","publicKey":{"owner":"ignored"}}"#;
        let doc = serde_json::from_str(raw).unwrap();
        let response = CollectionResource {
            view: ResourceView::from_document(&doc, "https://example.test/page".into()),
            raw: Some(raw.into()),
            tombstone: false,
            collection: axismundi_client_core::activitypub::reader::collection_page(&doc, false, &[]).ok(),
            item: Some(axismundi_client_core::activitypub::reader::item(&doc, &[])),
            cached: Some(CachedCopy { fetched_at: 1_796_642_781, stale: true }),
        };
        let actual = serde_json::to_value(response).unwrap();
        let path = std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("../src/app/activitypub/collection-resource.fixture.json");
        if std::env::var_os("AXISMUNDI_UPDATE_FIXTURES").is_some() {
            std::fs::write(&path, serde_json::to_string_pretty(&actual).unwrap() + "
").unwrap();
        }
        let expected: Value = serde_json::from_str(&std::fs::read_to_string(&path).unwrap()).unwrap();
        assert_eq!(actual, expected, "GUI fixture is stale; rerun with AXISMUNDI_UPDATE_FIXTURES=1");
    }

    /// The Like button reads this file (like-state.spec.ts); regenerate it with AXISMUNDI_UPDATE_FIXTURES=1.
    #[test]
    fn like_states_match_gui_fixture() {
        use axismundi_client_core::activitypub::likes::LikeState;
        let actual = serde_json::to_value([
            LikeState::Unknown,
            LikeState::Liking,
            LikeState::Liked { like: Some("https://example.test/activities/9".into()) },
            LikeState::Liked { like: None },
            LikeState::Unliking { like: "https://example.test/activities/9".into() },
            LikeState::Unliked,
        ]).unwrap();
        let path = std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("../src/app/activitypub/like-state.fixture.json");
        if std::env::var_os("AXISMUNDI_UPDATE_FIXTURES").is_some() {
            std::fs::write(&path, serde_json::to_string_pretty(&actual).unwrap() + "
").unwrap();
        }
        let expected: Value = serde_json::from_str(&std::fs::read_to_string(&path).unwrap()).unwrap();
        assert_eq!(actual, expected, "GUI fixture is stale; rerun with AXISMUNDI_UPDATE_FIXTURES=1");
    }

    /// The Actor list reads this file; regenerate it with AXISMUNDI_UPDATE_FIXTURES=1.
    #[test]
    fn collection_page_and_identities_match_gui_fixture() {
        use axismundi_client_core::activitypub::reader;
        let page: Value = serde_json::from_str(r#"{
            "@context":"https://www.w3.org/ns/activitystreams",
            "id":"https://example.test/collections/1?page=1","type":"OrderedCollectionPage",
            "partOf":"https://example.test/collections/1","next":"https://example.test/collections/1?page=2",
            "orderedItems":[
                {"id":"https://example.test/actors/a","type":"Person","name":"Same","preferredUsername":"same",
                 "icon":{"type":"Image","url":"https://example.test/a.png","mediaType":"image/png"}},
                {"id":"https://example.test/actors/b","type":"Group","nameMap":{"ko":"그룹","en":"Group"},"preferredUsername":"same"},
                "https://remote.test/users/c",
                {"type":"Link","href":"https://remote.test/users/d","name":"Linked"}
            ]}"#).unwrap();
        let actor: Value = serde_json::from_str(r#"{"@context":"https://www.w3.org/ns/activitystreams",
            "id":"https://remote.test/users/c","type":"Service","preferredUsername":"bot","summary":"<p>Hi</p>"}"#).unwrap();
        let identities = vec![
            IdentityResult::Available {
                id: "https://remote.test/users/c".into(), host: Some("remote.test".into()),
                view: Box::new(reader::item(&actor, &["en"])),
            },
            IdentityResult::Unavailable { id: "https://remote.test/users/d".into(), status: Some(410) },
        ];
        let actual = serde_json::json!({
            "page": reader::collection_page(&page, true, &["en"]).unwrap(),
            "identities": identities,
        });
        let path = std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("../src/app/activitypub/actor-list.fixture.json");
        if std::env::var_os("AXISMUNDI_UPDATE_FIXTURES").is_some() {
            std::fs::write(&path, serde_json::to_string_pretty(&actual).unwrap() + "\n").unwrap();
        }
        let expected: Value = serde_json::from_str(&std::fs::read_to_string(&path).unwrap()).unwrap();
        assert_eq!(actual, expected, "GUI fixture is stale; rerun with AXISMUNDI_UPDATE_FIXTURES=1");
    }

    #[test]
    #[ignore = "requires a local Axismundi instance and a temporary Application Password"]
    fn real_axismundi_connection() {
        let origin = std::env::var("AX_GUI_TEST_ORIGIN").expect("local server URL");
        let origin = credential_url(&origin).expect("valid test URL");
        assert!(matches!(origin.host_str(), Some("localhost" | "127.0.0.1")));
        let (plan, _) = login_plan(&discover(origin.as_str()).expect("discover local server"));
        assert_eq!(plan.addresses().len(), 3);
        let (result, active) = connect(
            plan,
            Credentials {
                user: std::env::var("AX_GUI_TEST_USER").expect("test username"),
                secret: std::env::var("AX_GUI_TEST_SECRET").expect("test Application Password"),
            },
            None,
        )
        .expect("sign in to local server");
        assert!(result.errors.is_empty(), "{:?}", result.errors);
        assert!(result.wordpress.is_some());
        assert!(result.wordpress_document.unwrap()["id"].is_number());
        assert!(result.jmap_document.unwrap()["accounts"].is_object());
        assert_eq!(result.activitypub_document.unwrap()["type"], "Session");
        let accounts = result.jmap.expect("JMAP Accounts");
        let actors = result.activitypub.expect("ActivityPub Actors");
        // JMAP Accounts and ActivityPub Actors are separate sessions sharing only
        // authentication; the fixture needs both, never a pairing between them.
        assert!(!accounts.is_empty(), "the fixture login needs a JMAP Account");
        assert!(!actors.is_empty(), "the fixture login needs an ActivityPub Actor");
        let mut resolved = false;
        for actor in actors {
            let document = active.actor_documents.lock().unwrap()[&actor.id].clone();
            assert_eq!(document["id"], actor.id);
            let outbox_url = active.outbox_page_url(&actor.id).unwrap();
            let page = active
                .client
                .activitypub_document(outbox_url.as_str())
                .unwrap();
            for item in page["orderedItems"]
                .as_array()
                .into_iter()
                .flatten()
                .take(8)
            {
                let Some(id) = item["object"]
                    .as_str()
                    .or_else(|| item["object"]["id"].as_str())
                else {
                    continue;
                };
                let Some(object_url) = active.object_url(&actor.id, id) else {
                    continue;
                };
                let Ok(object) = Client::public_as2_document(object_url.as_str()) else {
                    continue;
                };
                if object["id"] == id {
                    resolved = true;
                    break;
                }
            }
            if resolved {
                break;
            }
        }
        assert!(
            resolved,
            "the fixture login needs an outbox Object available in the registry"
        );
    }

    #[test]
    fn outbox_credentials_are_bound_to_the_approved_rest_origin_and_route() {
        let actors =
            Url::parse("https://blog.test/sub/wp-json/axismundi/activitypub/actors").unwrap();
        let uuid = "12345678-1234-1234-1234-123456789abc";
        let address = format!("{actors}/{uuid}/outbox");
        assert!(validated_outbox(&actors, &address).is_some());
        assert!(validated_outbox(&actors, &address.replace("blog.test", "other.test")).is_none());
        assert!(validated_outbox(&actors, &address.replace("/outbox", "/inbox")).is_none());
        assert!(validated_outbox(&actors, &format!("{address}?rest_route=/wp/v2/users")).is_none());
    }

    fn offline(user: &str) -> Arc<Active> {
        Arc::new(Active {
            summary: Connected::default(),
            login: ("https://mail.test".into(), user.into(), crate::saved::PASSWORD),
            saved: None,
            client: Arc::new(Client::without_redirects(Credentials { user: user.into(), secret: "secret".into() })),
            jmap_address: None,
            mail: None,
            contacts: None,
            files_session: None,
            todo_session: None,
            stalwart_session: None,
            mastodon: None,
            misskey: None,
            wordpress_me: None,
            wordpress_types: Default::default(),
            wordpress_taxonomies: Default::default(),
            actors_url: None,
            ap_session_url: None,
            actor_ids: vec![],
            actor_documents: Default::default(),
            outboxes: Default::default(),
            collection_reads: Default::default(),
        })
    }

    /// An in-memory credential store, so the ordering tests touch no real vault. `refuse_delete`
    /// stands in for a vault that will not let a secret go.
    #[derive(Default)]
    struct FakeSecrets(Mutex<std::collections::BTreeMap<String, String>>, std::sync::atomic::AtomicBool, std::sync::atomic::AtomicBool);
    impl FakeSecrets {
        fn refuse_put(&self, refuse: bool) {
            self.2.store(refuse, std::sync::atomic::Ordering::SeqCst);
        }
        fn refuse_delete(&self) {
            self.1.store(true, std::sync::atomic::Ordering::SeqCst);
        }
    }
    impl crate::saved::Secrets for FakeSecrets {
        fn put(&self, key: &str, secret: &str) -> Result<(), String> {
            if self.2.load(std::sync::atomic::Ordering::SeqCst) {
                return Err("Credential store: value too long".into());
            }
            self.0.lock().unwrap().insert(key.into(), secret.into());
            Ok(())
        }
        fn get(&self, key: &str) -> Result<Option<String>, String> {
            Ok(self.0.lock().unwrap().get(key).cloned())
        }
        fn delete(&self, key: &str) -> Result<(), String> {
            if self.1.load(std::sync::atomic::Ordering::SeqCst) {
                return Err("Credential store: access denied".into());
            }
            self.0.lock().unwrap().remove(key);
            Ok(())
        }
    }

    /// Signing out when the vault will not delete: the connection ends, the entry stays for another
    /// try, and it is not restorable — the person signed out.
    #[test]
    fn a_secret_that_cannot_be_deleted_is_not_restored_next_time() {
        let (state, dir, secrets) = (Connection::default(), scratch("refused"), FakeSecrets::default());
        let epoch = state.lock().unwrap().epoch;
        let connected = finish_sign_in(&state, epoch, unwrap(offline("alice")), Connected::default(), Some(persist(&dir, "conn-a")), None, &secrets).unwrap();
        secrets.refuse_delete();
        let out = sign_out_one(&state, connected.id, Some(&dir), &secrets).unwrap();
        assert_eq!(out.warnings.len(), 1);
        assert!(state.lock().unwrap().connections.is_empty());
        let left = crate::saved::list(&dir).unwrap();
        assert_eq!(left.len(), 1);
        assert!(left[0].forget_failed);
        assert!(left[0].restorable().is_err());
        std::fs::remove_dir_all(&dir).unwrap();
    }

    /// A browser sign-in refused at admission (cancelled while its token was exchanged) adds no
    /// connection and saves nothing, though the same call would otherwise have done both.
    #[test]
    fn a_refused_admission_neither_connects_nor_saves() {
        let (state, dir, secrets) = (Connection::default(), scratch("refused-admission"), FakeSecrets::default());
        let epoch = state.lock().unwrap().epoch;
        let refused = finish_sign_in_if(&state, epoch, unwrap(offline("alice")), Connected::default(),
            Some(persist(&dir, "conn-a")), None, &secrets, false, |_| Err("Sign-in cancelled".into()));
        assert_eq!(refused.err().as_deref(), Some("Sign-in cancelled"));
        assert!(state.lock().unwrap().connections.is_empty());
        assert!(crate::saved::list(&dir).unwrap().is_empty());
        assert_eq!(secrets.get("conn-a").unwrap(), None);
        std::fs::remove_dir_all(&dir).unwrap();
    }

    /// A re-authorization whose new secret cannot be saved leaves the live connection and the saved
    /// secret as they were: it is refused, not admitted in memory only.
    #[test]
    fn a_reauthorization_that_cannot_save_keeps_the_previous_sign_in() {
        let (state, dir, secrets) = (Connection::default(), scratch("must-save"), FakeSecrets::default());
        let epoch = state.lock().unwrap().epoch;
        let first = finish_sign_in(&state, epoch, unwrap(offline("alice")), Connected::default(), Some(persist(&dir, "conn-a")), None, &secrets).unwrap();
        let before = secrets.get("conn-a").unwrap();
        let live = Arc::clone(state.lock().unwrap().connections.get(&first.id).unwrap());
        secrets.refuse_put(true);
        let mut typed = persist(&dir, "conn-a");
        typed.secret = "new token".into();
        let refused = finish_sign_in_if(&state, epoch, unwrap(offline("alice")), Connected::default(),
            Some(typed), Some((dir.clone(), "conn-a".into())), &secrets, true, |_| Ok(()));
        assert!(refused.err().is_some_and(|error| error.contains("The previous sign-in is kept")));
        secrets.refuse_put(false);
        assert_eq!(secrets.get("conn-a").unwrap(), before);
        let state = state.lock().unwrap();
        assert_eq!(state.connections.len(), 1);
        assert!(Arc::ptr_eq(state.connections.get(&first.id).unwrap(), &live), "the live connection is not replaced");
        std::fs::remove_dir_all(&dir).unwrap();
    }

    /// A Misskey re-authorization of a saved connection that did not restore: the previous token is
    /// read from the store, and it is revoked only once the new one is saved. When the new one cannot
    /// be saved, the new one is revoked and the previous one stays in the store.
    #[test]
    fn a_misskey_reauthorization_revokes_the_previous_token_only_after_saving() {
        use axismundi_client_core::misskey::Secret;
        let secret = |token: &str| Secret { base: "https://k.test".into(), token: token.into(), permissions: vec!["read:account".into()] };
        let stored = |secret: &Secret| serde_json::to_string(secret).unwrap();
        let (state, dir, secrets) = (Connection::default(), scratch("misskey-reauth"), FakeSecrets::default());
        let epoch = state.lock().unwrap().epoch;
        // Saved earlier; not live now, as after a restore that failed.
        let mut first = persist(&dir, "conn-k");
        first.secret = stored(&secret("old"));
        finish_sign_in(&state, epoch, unwrap(offline("alice")), Connected::default(), Some(first), None, &secrets).unwrap();
        state.lock().unwrap().connections.clear();
        let previous = crate::misskey::previous_for(None, Some("conn-k"), &secrets);
        assert_eq!(previous.as_ref().map(|s| s.token.as_str()), Some("old"), "the stored token, with no live client");

        // The new token cannot be saved: refused, the new one revoked, the previous one kept.
        secrets.refuse_put(true);
        let mut typed = persist(&dir, "conn-k");
        typed.secret = stored(&secret("new-1"));
        let finished = finish_sign_in_if(&state, epoch, unwrap(offline("alice")), Connected::default(),
            Some(typed), Some((dir.clone(), "conn-k".into())), &secrets, true, |_| Ok(()));
        let mut revoked = vec![];
        assert!(crate::misskey::settle(finished, secret("new-1"), previous.clone(), |s| revoked.push(s.token)).is_err());
        assert_eq!(revoked, ["new-1"]);
        secrets.refuse_put(false);
        assert_eq!(secrets.get("conn-k").unwrap(), Some(stored(&secret("old"))));

        // Saved: admitted, and then the previous one is revoked.
        let mut typed = persist(&dir, "conn-k");
        typed.secret = stored(&secret("new-2"));
        let finished = finish_sign_in_if(&state, epoch, unwrap(offline("alice")), Connected::default(),
            Some(typed), Some((dir.clone(), "conn-k".into())), &secrets, true, |_| Ok(()));
        let mut revoked = vec![];
        assert!(crate::misskey::settle(finished, secret("new-2"), previous, |s| revoked.push(s.token)).is_ok());
        assert_eq!(revoked, ["old"]);
        assert_eq!(secrets.get("conn-k").unwrap(), Some(stored(&secret("new-2"))));
        std::fs::remove_dir_all(&dir).unwrap();
    }

    /// The Mastodon re-authorization of a saved connection that did not restore: as for Misskey, the
    /// previous token comes from the store and is revoked only after the new one is saved; and when
    /// the server hands back the same token (Doorkeeper reuses a live one), nothing is revoked.
    #[test]
    fn a_mastodon_reauthorization_revokes_the_previous_token_only_after_saving() {
        use axismundi_client_core::{mastodon::Secret, oauth};
        let secret = |token: &str| Secret { client: oauth::ClientId { id: "c".into(), secret: None },
            token: oauth::Token { access_token: token.into(), scopes: vec!["read".into()] }, base: "https://m.test".into() };
        let stored = |secret: &Secret| serde_json::to_string(secret).unwrap();
        let (state, dir, secrets) = (Connection::default(), scratch("mastodon-reauth"), FakeSecrets::default());
        let epoch = state.lock().unwrap().epoch;
        let mut first = persist(&dir, "conn-m");
        first.secret = stored(&secret("old"));
        finish_sign_in(&state, epoch, unwrap(offline("alice")), Connected::default(), Some(first), None, &secrets).unwrap();
        state.lock().unwrap().connections.clear();
        let previous = crate::mastodon::previous_for(None, Some("conn-m"), &secrets);
        assert_eq!(previous.as_ref().map(|s| s.token.access_token.as_str()), Some("old"));
        let reauthorize = |token: &str| {
            let mut typed = persist(&dir, "conn-m");
            typed.secret = stored(&secret(token));
            finish_sign_in_if(&state, epoch, unwrap(offline("alice")), Connected::default(),
                Some(typed), Some((dir.clone(), "conn-m".into())), &secrets, true, |_| Ok(()))
        };

        secrets.refuse_put(true);
        let mut revoked = vec![];
        assert!(crate::mastodon::settle(reauthorize("new-1"), secret("new-1"), previous.clone(), |s| revoked.push(s.token.access_token)).is_err());
        assert_eq!(revoked, ["new-1"]);
        let mut revoked = vec![];
        assert!(crate::mastodon::settle(reauthorize("old"), secret("old"), previous.clone(), |s| revoked.push(s.token.access_token)).is_err());
        assert!(revoked.is_empty(), "a refused sign-in that got the kept token back revokes nothing");
        secrets.refuse_put(false);
        assert_eq!(secrets.get("conn-m").unwrap(), Some(stored(&secret("old"))));

        let mut revoked = vec![];
        assert!(crate::mastodon::settle(reauthorize("old"), secret("old"), previous.clone(), |s| revoked.push(s.token.access_token)).is_ok());
        assert!(revoked.is_empty(), "the same token handed back is not revoked");
        let mut revoked = vec![];
        assert!(crate::mastodon::settle(reauthorize("new-2"), secret("new-2"), previous, |s| revoked.push(s.token.access_token)).is_ok());
        assert_eq!(revoked, ["old"]);
        assert_eq!(secrets.get("conn-m").unwrap(), Some(stored(&secret("new-2"))));
        std::fs::remove_dir_all(&dir).unwrap();
    }

    /// The same re-authorization replaces only the secret: a list that cannot be written does not
    /// stop it, and nothing else about the saved entry changes.
    #[test]
    fn a_reauthorization_does_not_write_the_saved_list() {
        let (state, dir, secrets) = (Connection::default(), scratch("secret-only"), FakeSecrets::default());
        let epoch = state.lock().unwrap().epoch;
        let first = finish_sign_in(&state, epoch, unwrap(offline("alice")), Connected::default(), Some(persist(&dir, "conn-a")), None, &secrets).unwrap();
        let list = crate::saved::list(&dir).unwrap();
        let mut typed = persist(&dir, "conn-a");
        typed.secret = "new token".into();
        // A folder that cannot hold the list: writing it would fail.
        let unwritable = dir.join("not-a-folder");
        std::fs::write(&unwritable, "").unwrap();
        typed.dir = unwritable;
        let again = finish_sign_in_if(&state, epoch, unwrap(offline("alice")), Connected::default(),
            Some(typed), Some((dir.clone(), "conn-a".into())), &secrets, true, |_| Ok(())).unwrap();
        assert_eq!(again.id, first.id, "the live connection is replaced in place");
        assert!(again.errors.is_empty());
        assert_eq!(secrets.get("conn-a").unwrap().as_deref(), Some("new token"));
        assert_eq!(crate::saved::list(&dir).unwrap().len(), list.len());
        std::fs::remove_dir_all(&dir).unwrap();
    }

    fn scratch(name: &str) -> std::path::PathBuf {
        let dir = std::env::temp_dir().join(format!("axismundi-{name}-{}", std::process::id()));
        let _ = std::fs::remove_dir_all(&dir);
        std::fs::create_dir_all(&dir).unwrap();
        dir
    }

    fn persist(dir: &std::path::Path, key: &str) -> Persist {
        Persist {
            dir: dir.into(),
            entry: crate::saved::Saved {
                key: key.into(),
                username: "alice".into(),
                server: "https://mail.test".into(),
                auth: crate::saved::PASSWORD.into(),
                plan: LoginPlan { jmap: Some("https://mail.test/session".into()), ..LoginPlan::default() },
                forget_failed: false,
                scopes: None,
            },
            secret: "test-only".into(),
        }
    }

    fn unwrap(active: Arc<Active>) -> Active {
        Arc::try_unwrap(active).ok().unwrap()
    }

    /// Sign-out of everything lands while the network sign-in is in flight: nothing is admitted,
    /// and nothing is saved — no list entry, no secret.
    #[test]
    fn sign_out_first_leaves_nothing_saved_or_connected() {
        let (state, dir, secrets) = (Connection::default(), scratch("out-first"), FakeSecrets::default());
        let epoch = state.lock().unwrap().epoch;
        sign_out_all(&state, Some(&dir), &secrets).unwrap();
        let late = finish_sign_in(&state, epoch, unwrap(offline("alice")), Connected::default(), Some(persist(&dir, "conn-a")), None, &secrets);
        assert_eq!(late.err().as_deref(), Some("Signed out while signing in"));
        assert!(state.lock().unwrap().connections.is_empty());
        assert!(crate::saved::list(&dir).unwrap().is_empty());
        assert_eq!(secrets.get("conn-a").unwrap(), None);
        std::fs::remove_dir_all(&dir).unwrap();
    }

    /// Two restores of one saved entry overlap: the later one answers with the connection the
    /// first admitted instead of an error, and admits nothing new. A fresh sign-in is still refused.
    #[test]
    fn an_overlapping_restore_answers_with_the_live_connection() {
        let (state, dir, secrets) = (Connection::default(), scratch("overlap"), FakeSecrets::default());
        let epoch = state.lock().unwrap().epoch;
        let first = finish_sign_in(&state, epoch, unwrap(offline("alice")), Connected::default(), Some(persist(&dir, "conn-a")), None, &secrets).unwrap();
        let again = finish_sign_in(&state, epoch, unwrap(offline("alice")), Connected::default(), None, Some((dir.clone(), "conn-a".into())), &secrets).unwrap();
        assert_eq!(again.id, first.id);
        assert_eq!(again.saved_key.as_deref(), Some("conn-a"));
        assert_eq!(state.lock().unwrap().connections.len(), 1);
        let fresh = finish_sign_in(&state, epoch, unwrap(offline("alice")), Connected::default(), None, None, &secrets);
        assert_eq!(fresh.err().as_deref(), Some("This login is already connected. Switch to it instead."));
        std::fs::remove_dir_all(&dir).unwrap();
    }

    /// A password typed for a saved entry that is already live, once its own sign-in succeeded,
    /// replaces that connection under the same id: the stored secret is the new one, and so is
    /// the authorization the next request on that id sends.
    #[test]
    fn a_typed_password_over_a_live_restore_takes_over_the_same_connection_id() {
        use std::io::{BufRead, BufReader, Write};
        let (state, dir, secrets) = (Connection::default(), scratch("typed-live"), FakeSecrets::default());
        let epoch = state.lock().unwrap().epoch;
        let first = finish_sign_in(&state, epoch, unwrap(offline("alice")), Connected::default(), Some(persist(&dir, "conn-a")), None, &secrets).unwrap();
        let mut typed = persist(&dir, "conn-a");
        typed.secret = "typed-again".into();
        let mut fresh = unwrap(offline("alice"));
        fresh.client = Arc::new(Client::without_redirects(Credentials { user: "alice".into(), secret: "typed-again".into() }));
        let again = finish_sign_in(&state, epoch, fresh, Connected::default(), Some(typed), Some((dir.clone(), "conn-a".into())), &secrets).unwrap();
        assert_eq!(again.id, first.id);
        assert_eq!(again.saved_key.as_deref(), Some("conn-a"));
        assert!(again.errors.is_empty());
        assert_eq!(state.lock().unwrap().connections.len(), 1);
        assert_eq!(secrets.get("conn-a").unwrap().as_deref(), Some("typed-again"));

        // The next request on that id carries the new secret.
        let listener = std::net::TcpListener::bind("127.0.0.1:0").unwrap();
        let origin = format!("http://{}", listener.local_addr().unwrap());
        let server = std::thread::spawn(move || {
            let (mut socket, _) = listener.accept().unwrap();
            let mut reader = BufReader::new(&mut socket);
            let mut authorization = String::new();
            loop {
                let mut line = String::new();
                reader.read_line(&mut line).unwrap();
                if line.trim().is_empty() { break; }
                if let Some(value) = line.strip_prefix("Authorization: ").or_else(|| line.strip_prefix("authorization: ")) {
                    authorization = value.trim().to_owned();
                }
            }
            let body = "{}";
            write!(socket, "HTTP/1.1 200 OK
Content-Length: {}
Connection: close

{body}", body.len()).unwrap();
            authorization
        });
        let url = url::Url::parse(&format!("{origin}/c?page=1")).unwrap();
        let _ = state.current(again.id).unwrap().client.read_collection_projection(&url, &url);
        // Basic base64("alice:typed-again")
        assert_eq!(server.join().unwrap(), "Basic YWxpY2U6dHlwZWQtYWdhaW4=");
        std::fs::remove_dir_all(&dir).unwrap();
    }

    /// The sign-in finishes and saves first; signing out after forgets what it saved.
    #[test]
    fn save_first_then_sign_out_forgets_what_was_saved() {
        let (state, dir, secrets) = (Connection::default(), scratch("save-first"), FakeSecrets::default());
        let epoch = state.lock().unwrap().epoch;
        let connected = finish_sign_in(&state, epoch, unwrap(offline("alice")), Connected::default(), Some(persist(&dir, "conn-a")), None, &secrets).unwrap();
        assert_eq!(connected.saved_key.as_deref(), Some("conn-a"));
        let attached = state.current(connected.id).unwrap();
        assert_eq!(attached.summary.id, connected.id);
        assert_eq!(attached.summary.saved_key.as_deref(), Some("conn-a"));
        assert_eq!(secrets.get("conn-a").unwrap().as_deref(), Some("test-only"));
        assert_eq!(crate::saved::list(&dir).unwrap().len(), 1);
        let out = sign_out_one(&state, connected.id, Some(&dir), &secrets).unwrap();
        assert!(out.warnings.is_empty());
        assert!(state.lock().unwrap().connections.is_empty());
        assert!(crate::saved::list(&dir).unwrap().is_empty());
        assert_eq!(secrets.get("conn-a").unwrap(), None);
        std::fs::remove_dir_all(&dir).unwrap();
    }

    /// A restore whose saved entry is removed while it signs in is neither admitted nor re-saved,
    /// even when a password was typed again.
    #[test]
    fn a_restore_whose_entry_was_removed_does_not_come_back() {
        let (state, dir, secrets) = (Connection::default(), scratch("removed"), FakeSecrets::default());
        let epoch = state.lock().unwrap().epoch;
        // The entry existed when the restore began, and was then removed.
        crate::saved::upsert(&dir, persist(&dir, "conn-a").entry).unwrap();
        forget(&dir, "conn-a", &secrets).unwrap();
        let late = finish_sign_in(&state, epoch, unwrap(offline("alice")), Connected::default(),
            Some(persist(&dir, "conn-a")), Some((dir.clone(), "conn-a".into())), &secrets);
        assert!(late.is_err());
        assert!(state.lock().unwrap().connections.is_empty());
        assert!(crate::saved::list(&dir).unwrap().is_empty());
        assert_eq!(secrets.get("conn-a").unwrap(), None);
        std::fs::remove_dir_all(&dir).unwrap();
    }

    /// Two logins live side by side; ending one leaves the other, and its id never comes back.
    #[test]
    fn connections_are_independent_and_an_ended_one_stays_ended() {
        let state = Connection::default();
        {
            let mut inner = state.lock().unwrap();
            inner.next_id = 2;
            inner.connections.insert(1, offline("alice"));
            inner.connections.insert(2, offline("team"));
        }
        assert!(state.current(1).is_ok() && state.current(2).is_ok());
        state.lock().unwrap().connections.remove(&1);
        assert_eq!(state.current(1).err().as_deref(), Some("This connection has ended"));
        assert_eq!(state.current(2).unwrap().login.1, "team");
        state.lock().unwrap().connections.clear();
        assert!(state.current(2).is_err());
    }

    #[test]
    fn actor_reference_is_not_a_collection_query_and_outbox_comes_from_document() {
        let id = "https://blog.test/actors/12345678-1234-1234-1234-123456789abc";
        let root = Url::parse("https://blog.test/wp-json/axismundi/activitypub/actors").unwrap();
        let address = format!("{root}/12345678-1234-1234-1234-123456789abc/outbox");
        let active = Active {
            summary: Connected::default(),
            login: (String::new(), "user".into(), crate::saved::PASSWORD),
            saved: None,
            client: Arc::new(Client::without_redirects(Credentials {
                user: "user".into(),
                secret: "secret".into(),
            })),
            jmap_address: None,
            mail: None,
            contacts: None,
            files_session: None,
            todo_session: None,
            stalwart_session: None,
            mastodon: None,
            misskey: None,
            wordpress_me: None,
            wordpress_types: Default::default(),
            wordpress_taxonomies: Default::default(),
            actors_url: Some(root),
            ap_session_url: None,
            actor_ids: vec![id.into()],
            actor_documents: Default::default(),
            outboxes: Default::default(),
            collection_reads: Default::default(),
        };
        assert_eq!(active.actor_document_url(id).unwrap().as_str(), id);
        assert!(
            active
                .actor_document_url("https://other.test/actor")
                .is_none()
        );
        assert!(active.outbox_page_url(id).is_none());
        let object_id = "https://other.test/?p=123&example=2";
        assert_eq!(
            active.object_url(id, object_id).unwrap().as_str(),
            object_id
        );
        assert!(
            active
                .remember_actor_document(
                    id,
                    &serde_json::json!({
                        "id": "https://other.test/actor", "type": "Person", "outbox": address
                    })
                )
                .is_err()
        );
        active
            .remember_actor_document(
                id,
                &serde_json::json!({
                    "id": id, "type": "Person", "outbox": address
                }),
            )
            .unwrap();
        assert_eq!(
            active.outbox_page_url(id).unwrap().as_str(),
            format!("{address}?page=1")
        );
    }

    #[test]
    fn the_well_known_activitypub_session_supplies_the_login_target() {
        let discovery = Discovery {
            input: "blog.test".into(),
            base: "https://blog.test".into(),
            wordpress: Probe::Found(WordPress {
                index_url: "https://blog.test/wp-json/".into(),
                found_by: "link_header",
                name: "Blog".into(),
                namespaces: vec!["wp/v2".into()],
                application_passwords: None,
            }),
            jmap: Probe::Skipped,
            activitypub: Probe::Skipped,
            activitypub_session: Probe::Found(axismundi_client_core::discovery::ActivityPubSession {
                session_url: "https://blog.test/wp-json/axismundi/activitypub/session".into(),
            }),
            mastodon: Probe::Skipped,
            misskey: Probe::Skipped,
        };
        let (plan, _) = login_plan(&discovery);
        assert_eq!(plan.activitypub.as_deref(), Some("https://blog.test/wp-json/axismundi/activitypub/session"));
    }

    #[test]
    fn wordpress_only_does_not_sign_in_to_advertised_activitypub() {
        let discovery = Discovery {
            input: "blog.test".into(),
            base: "https://blog.test".into(),
            wordpress: Probe::Found(WordPress {
                index_url: "https://blog.test/wp-json/".into(),
                found_by: "link_header",
                name: "Blog".into(),
                namespaces: vec!["wp/v2".into()],
                application_passwords: None,
            }),
            jmap: Probe::Skipped,
            activitypub: Probe::Skipped,
            activitypub_session: Probe::Skipped,
            mastodon: Probe::Skipped,
            misskey: Probe::Skipped,
        };
        let (plan, _) = login_plan(&discovery);
        assert!(plan.activitypub.is_none());
        assert_eq!(plan.addresses(), ["https://blog.test/wp-json/wp/v2/users/me"]);
    }

    #[test]
    fn credentials_never_share_a_plan_across_origins() {
        let mut discovery = Discovery {
            input: "blog.test".into(),
            base: "https://blog.test".into(),
            wordpress: Probe::Found(WordPress {
                index_url: "https://blog.test/sub/wp-json/".into(),
                found_by: "html_link",
                name: "Blog".into(),
                namespaces: vec!["wp/v2".into(), "axismundi/activitypub".into()],
                application_passwords: None,
            }),
            jmap: Probe::LoginRequired(Jmap {
                session_url: "https://jmap.test/session".into(),
                origin_changed: true,
                srv: None,
            }),
            activitypub: Probe::NotFound("not advertised".into()),
            activitypub_session: Probe::Skipped,
            mastodon: Probe::Skipped,
            misskey: Probe::Skipped,
        };
        let (plan, _) = login_plan(&discovery);
        assert_eq!(plan.addresses(), ["https://jmap.test/session"]);
        discovery.jmap = Probe::LoginRequired(Jmap {
            session_url: "https://blog.test/session".into(),
            origin_changed: false,
            srv: None,
        });
        let (plan, _) = login_plan(&discovery);
        assert_eq!(
            plan.addresses(),
            [
                "https://blog.test/sub/wp-json/wp/v2/users/me",
                "https://blog.test/session",
            ]
        );
        assert!(credential_url("http://blog.test/session").is_none());
        assert!(credential_url("http://localhost:8884/session").is_some());
        assert!(login_plan(&discovery).0.activitypub.is_none());
    }
}
