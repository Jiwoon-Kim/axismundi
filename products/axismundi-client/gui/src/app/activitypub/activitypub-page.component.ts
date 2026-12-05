import { Component, DestroyRef, type TemplateRef, computed, effect, inject, linkedSignal, resource, signal, viewChild } from "@angular/core";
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
import { decideImage, siteOrigin } from "../wordpress/wordpress-images";
import { type CollectionResource, type ImagePermission, automaticallyAllowedImages, displayImages, imageRequestAllowed, readStatus } from "./collection-resource";

@Component({
  selector: "app-activitypub-page",
  imports: [MatButton, MatIconButton, MatIcon, MatSidenav, MatSidenavContainer, MatSidenavContent, MatTooltip, ApImageComponent,
    MatProgressBar, ActivitypubBodyComponent, ActorListComponent, DatePipe],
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
  protected readonly actor = resource({
    params: () => this.target(),
    loader: async ({params}) => ({params, result: await invoke<CollectionResource>("collection_resource", {...params, locales: navigator.languages})}),
  });
  protected readonly actorView = computed(() => {
    const value = this.actor.hasValue() ? this.actor.value() : undefined;
    const target = this.target();
    return target && value?.params.connectionId === target.connectionId
      && value.params.actorId === target.actorId ? value.result.view : undefined;
  });
  /**
   * Profile header images. The selected Actor's own site images load without asking; any other
   * waits for the reader. Either way the bytes come through the Rust loader (ApImageComponent).
   */
  protected readonly profileImagesAllowed = linkedSignal({source: this.target, computation: () => false});
  protected readonly profileImages = computed(() => {
    const view = this.actorView();
    if (!view) return {icon: null, banner: null, hidden: false};
    const images = displayImages(view.mediaRefs);
    const site = this.connection.connected()?.activitypub?.length ? siteOrigin(this.connection.connected()!.server) : null;
    const own = new Set(automaticallyAllowedImages(images, view.id, site, (url, origin) => {
      const decision = decideImage(url, origin, false, false);
      return decision.action === "load" && !decision.external;
    }).map(({url}) => url));
    const show = (url: string) => this.profileImagesAllowed() || own.has(url);
    const pick = (role: string) => images.find(image => image.role === role && image.url && show(image.url))?.url ?? null;
    return {icon: pick("icon"), banner: pick("image"), hidden: images.some(image => image.role !== "attachment" && !show(image.url))};
  });
  protected readonly profileHandle = computed(() => {
    const view = this.actorView();
    const host = view && URL.parse(view.id)?.host;
    return view?.preferredUsername ? `@${view.preferredUsername}${host ? "@" + host : ""}` : null;
  });
  /** The drawer item that matches what the content shows. */
  protected readonly activeTab = computed(() => {
    if (this.showDrafts() || this.local()) return null;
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
    inject(DestroyRef).onDestroy(() => this.scaffold.appBar.set(null));
  }
  protected readonly history = linkedSignal({source: this.target, computation: (): string[] => []});
  protected readonly local = signal(false);
  /** Actor collections (AP §5: the role comes from the Actor property) open as an Actor list. */
  protected readonly actorListRole = linkedSignal({source: this.target, computation: (): ActorListTarget["role"] | null => null});
  protected readonly actorList = computed((): ActorListTarget | null => {
    const role = this.actorListRole();
    const target = this.target();
    const url = this.actorView()?.collections.find(([key]) => key === role)?.[1];
    return role && target && url ? {connectionId: target.connectionId, viewer: target.actorId, role, url} : null;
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
  protected readonly fixture = resource({
    params: () => !this.showDrafts() && this.local() ? true : undefined,
    loader: () => invoke<CollectionResource>("local_collection_fixture", {locales: navigator.languages}),
  });
  protected readonly raw = linkedSignal({
    source: () => [this.local(), this.history(), this.showDrafts(), this.draftKey()],
    computation: () => false,
  });
  protected readonly document = resource({
    params: () => {
      const target = this.target();
      const objectId = this.history().at(-1);
      return !this.showDrafts() && !this.local() && target && objectId ? {...target, objectId} : undefined;
    },
    loader: async ({params}) => ({params, result: await invoke<CollectionResource>("collection_resource", {...params, locales: navigator.languages})}),
  });
  protected readonly currentDocument = computed(() => {
    if (this.showDrafts()) {
      const draft = this.draft.hasValue() ? this.draft.value() : undefined;
      return draft?.key === this.draftKey() ? draft?.result : undefined;
    }
    if (this.local()) return this.fixture.hasValue() ? this.fixture.value() : undefined;
    const value = this.document.hasValue() ? this.document.value() : undefined;
    const target = this.target();
    return target && value?.params.connectionId === target.connectionId
      && value.params.actorId === target.actorId && value.params.objectId === this.history().at(-1)
      ? value.result : undefined;
  });

  protected readonly imagePermission = linkedSignal({
    source: () => [this.currentDocument(), this.target()],
    computation: (): ImagePermission => "site",
  });
  private readonly imageSite = computed(() => {
    const connection = this.connection.connected();
    return !this.local() && !this.showDrafts() && connection?.activitypub?.length
      ? siteOrigin(connection.server) : null;
  });
  protected readonly allowImage = (url: string) => {
    const view = this.currentDocument()?.view;
    return !!view && imageRequestAllowed(url, this.imagePermission(), () =>
      automaticallyAllowedImages([{url}], view.id, this.imageSite(), (url, site) => {
          const decision = decideImage(url, site, false, false);
          return decision.action === "load" && !decision.external;
        }).length > 0);
  };
  protected readonly hasHiddenImages = computed(() => {
    const view = this.currentDocument()?.view;
    return this.imagePermission() !== "allowed" && !!view
      && (this.displayImages().some(({url}) => !this.allowImage(url)) || this.htmlMayHaveImages());
  });
  protected readonly htmlMayHaveImages = computed(() => {
    const view = this.currentDocument()?.view;
    return view?.contentMediaType === "text/html" && /<img\b/i.test(view.content ?? "");
  });
  protected readonly displayImages = computed(() => displayImages(this.currentDocument()?.view.mediaRefs ?? []));

  protected readonly readStatus = readStatus;
  protected openFixture(): void {
    this.closeOverDrawer();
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
    const role = this.actorView()?.collections.find(([, address]) => address === id)?.[0];
    if (role === "following" || role === "followers") {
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
  protected openActorDocument(): void {
    this.closeOverDrawer();
    this.actorListRole.set(null);
    const actor = this.actorView();
    if (!actor) return;
    this.local.set(false);
    this.showDrafts.set(false);
    this.history.set([actor.id]);
    this.raw.set(true);
  }
  protected open(id: string): void {
    this.history.update(history => history.at(-1) === id ? history : [...history, id]);
  }
  protected openMention(id: string): void {
    if (!this.target()) return;
    this.showDrafts.set(false);
    this.local.set(false);
    this.open(id);
  }
  protected back(): void {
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
