import { Component, DestroyRef, isDevMode, type TemplateRef, computed, effect, inject, linkedSignal, resource, signal, untracked, viewChild } from "@angular/core";
import { ActivatedRoute, Router, RouterLink } from "@angular/router";
import { BreakpointObserver } from "@angular/cdk/layout";
import { toSignal } from "@angular/core/rxjs-interop";
import { map } from "rxjs";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatSidenav, MatSidenavContainer, MatSidenavContent } from "@angular/material/sidenav";
import { MatTooltip } from "@angular/material/tooltip";
import { EXPANDED, Scaffold } from "../shell/scaffold";
import { ApImageComponent } from "./ap-image.component";
import { MatDialog } from "@angular/material/dialog";
import { ComposerDialogComponent, type ComposerInput } from "./composer-dialog.component";
import { DatePipe } from "@angular/common";
import { MatProgressBar } from "@angular/material/progress-bar";
import { invoke } from "@tauri-apps/api/core";
import { ConnectionService } from "../connection.service";
import { ActivitypubBodyComponent } from "./activitypub-body.component";
import { ActorListComponent, type ActorListTarget } from "./actor-list.component";
import { type CollectionOpen, ObjectListComponent, type ObjectListTarget } from "./object-list.component";
import { openCollectionDialog } from "./collection-dialog.component";
import { type CollectionOpening, isCollectionRole } from "./collection-open";
import { ObjectCardComponent } from "./object-card.component";
import { ObjectDetailComponent } from "./object-detail.component";
import { type ObjectRow, appendObjectRows } from "./object-list";
import { type ItemView, hostOf } from "./actor-list";
import { openRawDialog } from "./raw-dialog.component";
import { LanguageMenuComponent } from "./language-menu.component";
import { GenericCollectionComponent } from "./generic-collection.component";
import { MatMenu, MatMenuItem, MatMenuTrigger } from "@angular/material/menu";
import { MatButtonToggle, MatButtonToggleGroup } from "@angular/material/button-toggle";
import { inlineImageSources } from "./activitypub-body.component";
import { type CollectionResource, type ImagePermission, type LanguageChoice, declaredAttachmentUrls, displayImages, imageRequestAllowed, isDeclaredAttachment, localizedDocument, readStatus } from "./collection-resource";

type CollectionRole = CollectionResource["view"]["collections"][number][0];
/**
 * A visit to another Actor's profile: who, which of its collections is open (null = its default) and the documents
 * opened from there. The drawer stays the acting Actor's space; a visit only changes the content area, and every
 * read in it is still made as the acting Actor (proxyUrl or a direct signed read decides how, not the screen).
 */
type Visit = {actor: string; tab: CollectionRole | null; docs: string[]};
/** Collections that open as a list of their members rather than as a document. */
type ListRole = "following" | "followers" | "liked";
const isListRole = (role: string | null | undefined): role is ListRole =>
  role === "following" || role === "followers" || role === "liked";

@Component({
  selector: "app-activitypub-page",
  imports: [MatButton, MatIconButton, MatIcon, MatSidenav, MatSidenavContainer, MatSidenavContent, MatTooltip, ApImageComponent,
    MatProgressBar, ActivitypubBodyComponent, ActorListComponent, ObjectListComponent, DatePipe, MatMenu, MatMenuItem, MatMenuTrigger, GenericCollectionComponent, ObjectCardComponent, ObjectDetailComponent,
    MatButtonToggleGroup, MatButtonToggle, RouterLink, LanguageMenuComponent],
  templateUrl: "./activitypub-page.component.html",
  styleUrl: "./activitypub-page.component.css",
})
export class ActivitypubPageComponent {
  private readonly connection = inject(ConnectionService);
  private readonly dialogs = inject(MatDialog);
  private readonly target = computed(() => {
    const connectionId = this.connection.connected()?.id;
    const actorId = this.connection.actorId();
    return connectionId === undefined || !actorId ? undefined : {connectionId, actorId};
  });

  protected readonly actorId = computed(() => this.target()?.actorId);
  /** The own profile's language choice. Its document is kept per connection, so switching makes no request. */
  protected readonly actorLanguage = linkedSignal({source: this.target, computation: (): LanguageChoice => "auto"});
  protected readonly actor = resource({
    params: () => { const target = this.target(); return target && {...target, language: this.actorLanguage()}; },
    loader: async ({params}) => ({params, result: await invoke<CollectionResource>("collection_resource", {...params, locales: navigator.languages})}),
  });
  protected readonly actorView = computed(() => {
    const value = this.actor.hasValue() ? this.actor.value() : undefined;
    const target = this.target();
    return target && value?.params.connectionId === target.connectionId
      && value.params.actorId === target.actorId ? value.result.view : undefined;
  });
  /**
   * Profile header images: the Actor's declared icon and image load from their own URL, through the
   * Rust loader (ApImageComponent). The view does not hide that it hotlinks.
   */
  protected readonly profileImages = computed(() => {
    const view = this.actorView();
    if (!view) return {icon: null, banner: null};
    const images = displayImages(view.mediaRefs);
    const pick = (role: string) => images.find(image => image.role === role)?.url ?? null;
    return {icon: pick("icon"), banner: pick("image")};
  });
  protected readonly visitImages = computed(() => {
    const images = displayImages(this.visitedView()?.mediaRefs ?? []);
    const pick = (role: string) => images.find(image => image.role === role)?.url ?? null;
    return {icon: pick("icon"), banner: pick("image")};
  });
  protected readonly visitHandle = computed(() => {
    const view = this.visitedView(), id = this.visit()?.actor;
    const host = URL.parse(view?.id ?? id ?? "")?.host;
    return view?.preferredUsername ? `@${view.preferredUsername}${host ? "@" + host : ""}` : null;
  });
  /** Whose collection a tab belongs to, for the content's label. */
  protected readonly visitName = computed(() => {
    const view = this.visitedView();
    return view?.name || view?.preferredUsername || this.visit()?.actor || "";
  });
  protected readonly noImages = () => false;
  protected readonly profileHandle = computed(() => {
    const view = this.actorView();
    const host = view && URL.parse(view.id)?.host;
    return view?.preferredUsername ? `@${view.preferredUsername}${host ? "@" + host : ""}` : null;
  });
  /** The drawer item that matches what the content shows. */
  protected readonly activeTab = computed(() => {
    if (this.showDrafts() || this.local() || this.visit()) return null;
    if (this.actorListRole()) return this.actorListRole();
    const root = this.history()[0];
    return this.actorView()?.collections.find(([, url]) => url === root)?.[0] ?? null;
  });
  protected readonly tabLabels: Record<string, {label: string; icon: string}> = {
    inbox: {label: "Inbox", icon: "inbox"}, outbox: {label: "Outbox", icon: "outbox"},
    following: {label: "Following", icon: "group"}, followers: {label: "Followers", icon: "groups"},
    liked: {label: "Liked", icon: "favorite"},
    sharedInbox: {label: "Shared inbox", icon: "move_to_inbox"},
  };
  protected openDrafts(): void {
    this.visits.set([]);
    this.actorListRole.set(null);
    this.local.set(false);
    this.showDrafts.set(true);
    this.closeOverDrawer();
  }

  /** Navigation drawer, as Mail's mailbox panel: beside the content when expanded, over it below. */
  private readonly scaffold = inject(Scaffold);
  protected readonly layout = this.scaffold.layout;
  protected readonly large = toSignal(inject(BreakpointObserver).observe(EXPANDED).pipe(map(state => state.matches)), {requireSync: true});
  protected readonly drawerOpen = signal(false);
  private readonly drawerFolded = signal(false);
  protected readonly navOpen = computed(() => this.large() ? !this.drawerFolded() : this.drawerOpen());
  private readonly appBarLeading = viewChild<TemplateRef<unknown>>("appBarLeading");
  protected toggleNav(): void {
    if (this.large()) this.drawerFolded.update(folded => !folded);
    else this.drawerOpen.update(open => !open);
  }
  private closeOverDrawer(): void {
    if (!this.large()) this.drawerOpen.set(false);
  }
  constructor() {
    effect(() => this.scaffold.appBar.set({leading: this.appBarLeading() ?? null, search: null}));
    // `?open=<https IRI>` (other routes hand an id over, e.g. the WordPress Actors ledger): read it with the chosen
    // Actor, as if opened from here, then drop it from the URL so Back and a reload do not reopen it.
    const route = inject(ActivatedRoute), router = inject(Router);
    const pending = toSignal(route.queryParamMap.pipe(map(params => {
      const url = URL.parse(params.get("open") ?? "");
      return url?.protocol === "https:" ? url.href : null;
    })), {requireSync: true});
    effect(() => {
      const id = pending(), target = this.target();
      if (!id || !target) return;
      untracked(() => {
        this.showDrafts.set(false);
        this.local.set(false);
        this.actorListRole.set(null);
        this.visits.set([]);
        this.history.set([id]);
        void router.navigate([], {relativeTo: route, queryParams: {open: null}, queryParamsHandling: "merge", replaceUrl: true});
      });
    });
    // `?drafts` (the editor's Back): show the Drafts list, then drop it from the URL.
    const draftsRequested = toSignal(route.queryParamMap.pipe(map(params => params.has("drafts"))), {requireSync: true});
    effect(() => {
      if (!draftsRequested()) return;
      untracked(() => {
        this.openDrafts();
        void router.navigate([], {relativeTo: route, queryParams: {drafts: null}, queryParamsHandling: "merge", replaceUrl: true});
      });
    });
    // A document that turns out to be an Actor opens as its profile, not as a JSON-ish page — whether it came from a
    // link, a mention or another route. The acting Actor itself stays in its own header; Raw keeps the document view.
    effect(() => {
      const result = this.currentDocument(), shown = this.shownId(), target = this.target();
      if (!result?.view.isActor || result.tombstone || this.raw() || this.showDrafts() || this.local() || !shown || !target) return;
      if (result.view.id !== shown && result.view.id !== URL.parse(shown)?.href) return;
      untracked(() => {
        if (this.visit()) this.visits.update(visits => visits.map((visit, index) =>
          index === visits.length - 1 ? {...visit, docs: visit.docs.slice(0, -1)} : visit));
        else this.history.update(history => history.slice(0, -1));
        this.visitActor(result.view.id);
      });
    });
    inject(DestroyRef).onDestroy(() => this.scaffold.appBar.set(null));
  }
  protected readonly history = linkedSignal({source: this.target, computation: (): string[] => []});
  protected readonly local = signal(false);
  /** The local samples exist only in debug builds (their Tauri commands are compiled out of release). */
  protected readonly fixturesAvailable = isDevMode();
  /**
   * Collections that open straight into their members (AP §5: the role comes from the Actor property): Actor
   * collections as an Actor list, liked as an Object feed.
   */
  protected readonly actorListRole = linkedSignal({source: this.target, computation: (): ListRole | null => null});
  /** Profiles opened from a list, a mention or another route, newest last; Back walks out of them. */
  protected readonly visits = linkedSignal({source: this.target, computation: (): Visit[] => []});
  protected readonly visit = computed(() => this.visits().at(-1) ?? null);
  /** The visited Actor's id alone, so switching its tabs does not read the Actor document again. */
  private readonly visitedActor = computed(() => this.visit()?.actor ?? null);
  /**
   * Refresh profile presses for the visited Actor; back to 0 for each Actor visited. Above 0 the profile is read from
   * the server (`fresh`), not from the disk copy, and a refusal takes the drawn profile down with the copy.
   */
  private readonly visitRefreshes = linkedSignal({source: this.visitedActor, computation: () => 0});
  protected readonly visited = resource({
    params: () => {
      const target = this.target(), actor = this.visitedActor(), refreshes = this.visitRefreshes();
      return target && actor ? {...target, objectId: actor, fresh: refreshes > 0, refreshes} : undefined;
    },
    loader: async ({params}) => ({params, result: await invoke<CollectionResource>("collection_resource", {...params, locales: navigator.languages})}),
  });
  private readonly visitedDocument = computed(() => {
    const value = this.visited.hasValue() ? this.visited.value() : undefined;
    return value && value.params.objectId === this.visit()?.actor ? value.result : undefined;
  });
  /** Says so when the visited profile is a disk copy: when it was read, and whether a refresh just failed. */
  protected readonly visitCopyNote = computed(() => {
    const cached = this.visitedDocument()?.cached;
    if (!cached) return null;
    const when = new Intl.DateTimeFormat(document.documentElement.lang || undefined, {dateStyle: "medium", timeStyle: "short"})
      .format(new Date(cached.fetchedAt * 1000));
    return cached.stale ? `Could not refresh. Showing the copy read ${when}.` : `Saved copy, read ${when}.`;
  });
  protected refreshVisit() { this.visitRefreshes.update(count => count + 1); }
  /** The visited profile's language choice; back to Automatic for each Actor visited. */
  protected readonly visitLanguage = linkedSignal({source: this.visitedActor, computation: (): LanguageChoice => "auto"});
  private readonly localizedVisit = localizedDocument(this.visitedDocument, this.visitLanguage);
  protected readonly visitedView = computed(() => this.localizedVisit()?.view);
  /** The open tab: the chosen one, else the outbox (a profile shows what the Actor did), else the first advertised. */
  protected readonly visitTab = computed((): CollectionRole | null => {
    const visit = this.visit(), collections = this.visitedView()?.collections ?? [];
    if (!visit) return null;
    if (visit.tab) return visit.tab;
    return collections.find(([key]) => key === "outbox")?.[0] ?? collections[0]?.[0] ?? null;
  });
  private readonly visitTabUrl = computed(() => this.visitedView()?.collections.find(([key]) => key === this.visitTab())?.[1] ?? null);
  private readonly visitListTarget = computed(() => {
    const role = this.visitTab(), target = this.target(), url = this.visitTabUrl();
    return isListRole(role) && target && url && !this.visit()?.docs.length
      ? {connectionId: target.connectionId, viewer: target.actorId, role, url} : null;
  });
  protected readonly visitList = computed((): ActorListTarget | null => {
    const list = this.visitListTarget();
    return list && list.role !== "liked" ? {...list, role: list.role} : null;
  });
  protected readonly visitObjects = computed((): ObjectListTarget | null => {
    const list = this.visitListTarget();
    return list?.role === "liked" ? {...list, role: list.role} : null;
  });
  private readonly ownListTarget = computed(() => {
    const role = this.actorListRole();
    const target = this.target();
    const url = this.actorView()?.collections.find(([key]) => key === role)?.[1];
    return role && target && url ? {connectionId: target.connectionId, viewer: target.actorId, role, url} : null;
  });
  protected readonly actorList = computed((): ActorListTarget | null => {
    const list = this.ownListTarget();
    return list && list.role !== "liked" ? {...list, role: list.role} : null;
  });
  /** An Object opened from the feed replaces it until Back (the drawer history holds that Object). */
  protected readonly objectList = computed((): ObjectListTarget | null => {
    const list = this.history().length ? null : this.ownListTarget();
    return list?.role === "liked" ? {...list, role: list.role} : null;
  });
  protected readonly showDrafts = signal(false);
  protected readonly draftKey = signal<string | null>(null);
  protected readonly drafts = resource({
    params: () => this.showDrafts() ? true : undefined,
    loader: () => invoke<{key: string; draftId: string}[]>("list_ap_drafts"),
  });
  protected readonly draft = resource({
    params: () => this.showDrafts() && this.draftKey() ? this.draftKey()! : undefined,
    loader: async ({params: key}) => ({key, result: await invoke<CollectionResource>("read_ap_draft", {key, locales: navigator.languages})}),
  });
  /**
   * Which local sample is shown. The same card samples are opened two ways, so a collection member and a single
   * document can render differently: `page` embeds them in an OrderedCollectionPage read by the collection reader,
   * `object` opens the `type: Object` sample as its own document. `cards` is the quick gallery; `note` the old sample.
   */
  protected readonly localSample = signal<"cards" | "page" | "object" | "note">("cards");
  protected readonly fixture = resource({
    params: () => !this.showDrafts() && this.local() && this.localSample() !== "cards" ? this.localSample() : undefined,
    loader: ({params: sample}) => invoke<CollectionResource>("local_collection_fixture", {sample, locales: navigator.languages}),
  });
  /** The local page's members as list rows, by the same mapping the Object lists use. */
  protected readonly localRows = computed((): ObjectRow[] | null => {
    const page = this.local() && this.localSample() === "page" ? this.currentDocument()?.collection : null;
    return page ? appendObjectRows([], page.members) : null;
  });
  /** One card per standard type, from the local fixture: for checking card bodies without a server. */
  protected readonly cardFixture = resource({
    params: () => !this.showDrafts() && this.local() && this.localSample() === "cards" ? true : undefined,
    loader: async () => (await invoke<ItemView[]>("local_object_cards_fixture", {locales: navigator.languages}))
      .map((view): ObjectRow => ({id: view.id ?? "", host: hostOf(view.id ?? ""), view, state: "ready", status: null, deleted: null})),
  });
  protected readonly raw = linkedSignal({
    source: () => [this.local(), this.history(), this.showDrafts(), this.draftKey(), this.visits()],
    computation: () => false,
  });
  /** The document the content area shows: the visit's last opened document or its tab, else the drawer's history. */
  protected readonly shownId = computed(() => {
    const visit = this.visit();
    if (!visit) return this.history().at(-1) ?? null;
    return visit.docs.at(-1) ?? (this.visitListTarget() ? null : this.visitTabUrl());
  });
  protected readonly document = resource({
    params: () => {
      const target = this.target();
      const objectId = this.shownId();
      return !this.showDrafts() && !this.local() && target && objectId ? {...target, objectId} : undefined;
    },
    loader: async ({params}) => ({params, result: await invoke<CollectionResource>("collection_resource", {...params, locales: navigator.languages})}),
  });
  /** The shown document's language choice; back to Automatic whenever another document is shown. */
  protected readonly docLanguage = linkedSignal({
    source: () => [this.shownId(), this.showDrafts(), this.draftKey(), this.local(), this.localSample(), this.visits()],
    computation: (): LanguageChoice => "auto",
  });
  protected readonly currentDocument = localizedDocument(() => this.fetchedDocument(), this.docLanguage);
  private readonly fetchedDocument = computed(() => {
    if (this.showDrafts()) {
      const draft = this.draft.hasValue() ? this.draft.value() : undefined;
      return draft?.key === this.draftKey() ? draft?.result : undefined;
    }
    if (this.local()) return this.localSample() !== "cards" && this.fixture.hasValue() ? this.fixture.value() : undefined;
    const value = this.document.hasValue() ? this.document.value() : undefined;
    const target = this.target();
    return target && value?.params.connectionId === target.connectionId
      && value.params.actorId === target.actorId && value.params.objectId === this.shownId()
      ? value.result : undefined;
  });

  /**
   * The shown document as an Object on its own, for the base single-document layout. Not for a collection (it pages
   * in place) or an Actor (the profile draws it); anything else, unknown types included, starts from this fallback.
   */
  protected readonly detailItem = computed(() => {
    const result = this.currentDocument();
    return result && !result.tombstone && !result.collection && !result.view.isActor ? result.item ?? null : null;
  });
  protected readonly imagePermission = linkedSignal({
    source: () => [this.currentDocument(), this.target()],
    computation: (): ImagePermission => "declared",
  });
  /** The profile header is always the selected Actor, read through its connection. */
  protected readonly profileConnection = computed(() => this.target()?.connectionId ?? null);
  /** The connection a shown document was read through; drafts and the local fixture have none. */
  protected readonly imageConnection = computed(() =>
    this.local() || this.showDrafts() ? null : this.target()?.connectionId ?? null);
  private readonly declaredAttachments = computed(() => declaredAttachmentUrls(this.currentDocument()?.view.mediaRefs ?? []));
  protected readonly allowImage = (url: string, declared: boolean) =>
    imageRequestAllowed(url, this.imagePermission(), () => declared || isDeclaredAttachment(url, this.declaredAttachments()));
  /** `<img>` sources in the HTML body; summary is shown as text. */
  private readonly inlineImages = computed(() => {
    const view = this.currentDocument()?.view;
    return view?.contentMediaType === "text/html" ? inlineImageSources(view.content ?? "") : [];
  });
  protected readonly hasImages = computed(() => this.displayImages().length > 0 || this.inlineImages().length > 0);
  protected readonly hasHiddenImages = computed(() => this.imagePermission() !== "allowed"
    && (this.displayImages().some(({url}) => !this.allowImage(url, true))
      || this.inlineImages().some(url => !this.allowImage(url, false))));
  protected readonly displayImages = computed(() => displayImages(this.currentDocument()?.view.mediaRefs ?? []));

  protected readonly readStatus = readStatus;
  protected openFixture(): void {
    if (!this.fixturesAvailable) return;
    this.closeOverDrawer();
    this.visits.set([]);
    this.actorListRole.set(null);
    this.showDrafts.set(false);
    this.local.set(true);
  }
  protected startDraft(): void {
    this.openComposer();
  }

  protected editDraft(): void {
    const raw = this.currentDocument()?.raw;
    const key = this.draftKey();
    if (raw != null && key) this.openComposer(key, raw);
  }

  private openComposer(key?: string, raw?: string): void {
    const data: ComposerInput = {
      key, raw, target: this.target(), actorIds: this.connection.connected()?.activitypub?.map(actor => actor.id) ?? [],
    };
    this.dialogs.open(ComposerDialogComponent, {data, width: "42rem", maxWidth: "calc(100vw - 2rem)", disableClose: true})
      .afterClosed().subscribe((savedKey?: string) => {
        if (!savedKey) return;
        this.drafts.reload();
        if (this.draftKey() === savedKey) this.draft.reload();
        this.draftKey.set(savedKey);
      });
  }
  protected chooseCollection(id: string): void {
    this.closeOverDrawer();
    this.visits.set([]);
    const role = this.actorView()?.collections.find(([, address]) => address === id)?.[0];
    if (isListRole(role)) {
      this.local.set(false);
      this.showDrafts.set(false);
      this.history.set([]);
      this.actorListRole.set(role);
      return;
    }
    this.actorListRole.set(null);
    if (role) {
      this.local.set(false);
      this.showDrafts.set(false);
      this.history.set([id]);
    }
  }
  /** Leave any visited profiles and show the acting Actor's own, on its default tab (Outbox, else the first). */
  protected openProfile(): void {
    const collections = this.actorView()?.collections ?? [];
    const tab = collections.find(([role]) => role === "outbox") ?? collections[0];
    if (tab) this.chooseCollection(tab[1]);
    else { this.closeOverDrawer(); this.visits.set([]); }
  }
  protected openActorDocument(): void {
    this.closeOverDrawer();
    this.visits.set([]);
    this.actorListRole.set(null);
    const actor = this.actorView();
    if (!actor) return;
    this.local.set(false);
    this.showDrafts.set(false);
    this.history.set([actor.id]);
    this.raw.set(true);
  }
  protected open(id: string): void {
    if (this.visit()) {
      this.visits.update(visits => visits.map((visit, index) => index === visits.length - 1 && visit.docs.at(-1) !== id
        ? {...visit, docs: [...visit.docs, id]} : visit));
      return;
    }
    this.history.update(history => history.at(-1) === id ? history : [...history, id]);
  }
  /** An Object chosen in a list: its view, or Raw (the same proxy single read, shown as received). */
  protected openFromList({id, raw}: {id: string; raw: boolean}): void {
    this.open(id);
    if (raw) this.raw.set(true);
  }
  /**
   * A collection or page opened as a document (not an Actor, not a draft or the fixture) is shown in a collection
   * container read as the acting Actor, so its pages continue in place.
   */
  protected readonly documentCollection = computed(() => {
    const result = this.currentDocument(), target = this.target();
    if (!result || !target || result.tombstone || this.showDrafts() || this.local()) return null;
    // Rust decided this from the document's type through its context; GUI heuristics on first/next/items do not.
    return result.collection
      ? {connectionId: target.connectionId, viewer: target.actorId, url: result.view.id, initial: result.collection} : null;
  });
  /**
   * The property the shown collection was opened through: a profile tab, or the acting Actor's drawer item, while it
   * is the document shown. Anything opened from there by id is a bare IRI again.
   */
  protected readonly documentOpening = computed((): CollectionOpening => {
    const shown = this.shownId(), visit = this.visit();
    if (visit) {
      const role = this.visitTab();
      return !visit.docs.length && shown && shown === this.visitTabUrl() && isCollectionRole(role)
        ? {role, entryPoint: "profile"} : {role: null, entryPoint: "document"};
    }
    const history = this.history();
    const role = history.length === 1 ? this.actorView()?.collections.find(([, url]) => url === history[0])?.[0] : null;
    return isCollectionRole(role) ? {role, entryPoint: "own"} : {role: null, entryPoint: "document"};
  });
  /**
   * The Actor document this header was drawn from, as received: no second read. The acting Actor's own document is
   * kept parsed, not as bytes, so it is read once by id instead of being re-serialized into something not received.
   */
  protected showActorRaw(source: {value(): {result: CollectionResource} | undefined}, id: string): void {
    const result = source.value()?.result, target = this.target();
    if (result?.raw != null) openRawDialog(this.dialogs, {title: "Actor", id, raw: result.raw});
    else if (target) openRawDialog(this.dialogs, {title: "Actor", id, read: {connectionId: target.connectionId, actorId: target.actorId}});
  }
  /** A card's replies, likes or shares, read in a dialog as the acting Actor; where the reader goes from there lands here. */
  protected openCollection(open: CollectionOpen): void {
    const target = this.target();
    if (!target) return;
    openCollectionDialog(this.dialogs, {connectionId: target.connectionId, viewer: target.actorId, open})
      .afterClosed().subscribe(result => {
        if (result && "actor" in result) this.visitActor(result.actor);
        else if (result) this.openFromList(result.object);
      });
  }
  /** Show an Actor's profile. The acting Actor is not visited: its profile is the page's own header. */
  protected visitActor(id: string): void {
    if (id === this.target()?.actorId) {
      this.visits.set([]);
      return;
    }
    this.showDrafts.set(false);
    this.local.set(false);
    this.visits.update(visits => visits.at(-1)?.actor === id ? visits : [...visits, {actor: id, tab: null, docs: []}]);
  }
  protected chooseVisitTab(tab: CollectionRole): void {
    this.visits.update(visits => visits.map((visit, index) => index === visits.length - 1 ? {...visit, tab, docs: []} : visit));
  }
  /** An author or mention in the single document: a profile when there is a connection to read it through. */
  protected openDetailActor(id: string): void {
    if (!this.target()) return;
    this.showDrafts.set(false);
    this.local.set(false);
    this.visitActor(id);
  }
  protected openMention(id: string): void {
    if (!this.target()) return;
    this.showDrafts.set(false);
    this.local.set(false);
    this.open(id);
  }
  protected back(): void {
    const visit = this.visit();
    if (visit) {
      this.visits.update(visits => visit.docs.length
        ? visits.map((entry, index) => index === visits.length - 1 ? {...entry, docs: entry.docs.slice(0, -1)} : entry)
        : visits.slice(0, -1));
      return;
    }
    if (this.showDrafts()) {
      this.draftKey.set(null);
      return;
    }
    if (this.local()) {
      this.local.set(false);
      return;
    }
    this.history.update(history => history.slice(0, -1));
  }
}
