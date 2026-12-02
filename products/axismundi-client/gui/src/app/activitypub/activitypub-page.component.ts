import { Component, computed, inject, linkedSignal, resource, signal } from "@angular/core";
import { MatButton } from "@angular/material/button";
import { MatProgressBar } from "@angular/material/progress-bar";
import { invoke } from "@tauri-apps/api/core";
import { ConnectionService } from "../connection.service";
import { type CollectionResource, readStatus } from "./collection-resource";

@Component({
  selector: "app-activitypub-page",
  imports: [MatButton, MatProgressBar],
  templateUrl: "./activitypub-page.component.html",
  styleUrl: "./activitypub-page.component.css",
})
export class ActivitypubPageComponent {
  private readonly connection = inject(ConnectionService);
  private readonly target = computed(() => {
    const connectionId = this.connection.connected()?.id;
    const actorId = this.connection.actorId();
    return connectionId === undefined || !actorId ? undefined : {connectionId, actorId};
  });

  protected readonly actorId = computed(() => this.target()?.actorId);
  protected readonly actor = resource({
    params: () => this.target(),
    loader: async ({params}) => ({params, result: await invoke<CollectionResource>("collection_resource", params)}),
  });
  protected readonly actorView = computed(() => {
    const value = this.actor.hasValue() ? this.actor.value() : undefined;
    const target = this.target();
    return target && value?.params.connectionId === target.connectionId
      && value.params.actorId === target.actorId ? value.result.view : undefined;
  });
  protected readonly history = linkedSignal({source: this.target, computation: (): string[] => []});
  protected readonly local = signal(false);
  protected readonly fixture = resource({
    params: () => this.local() ? true : undefined,
    loader: () => invoke<CollectionResource>("local_collection_fixture"),
  });
  protected readonly raw = linkedSignal({
    source: () => [this.local(), this.history()],
    computation: () => false,
  });
  protected readonly document = resource({
    params: () => {
      const target = this.target();
      const objectId = this.history().at(-1);
      return !this.local() && target && objectId ? {...target, objectId} : undefined;
    },
    loader: async ({params}) => ({params, result: await invoke<CollectionResource>("collection_resource", params)}),
  });
  protected readonly currentDocument = computed(() => {
    if (this.local()) return this.fixture.hasValue() ? this.fixture.value() : undefined;
    const value = this.document.hasValue() ? this.document.value() : undefined;
    const target = this.target();
    return target && value?.params.connectionId === target.connectionId
      && value.params.actorId === target.actorId && value.params.objectId === this.history().at(-1)
      ? value.result : undefined;
  });

  protected readonly readStatus = readStatus;
  protected chooseCollection(id: string): void {
    if (this.actorView()?.collections.some(([, address]) => address === id)) {
      this.local.set(false);
      this.history.set([id]);
    }
  }
  protected open(id: string): void {
    this.history.update(history => history.at(-1) === id ? history : [...history, id]);
  }
  protected back(): void {
    if (this.local()) {
      this.local.set(false);
      return;
    }
    this.history.update(history => history.slice(0, -1));
  }
}
