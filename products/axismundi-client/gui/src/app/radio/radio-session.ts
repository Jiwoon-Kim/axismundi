import { computed, DestroyRef, inject, Injectable, signal } from "@angular/core";
import { invoke } from "@tauri-apps/api/core";
import { listen, type UnlistenFn } from "@tauri-apps/api/event";
import { addToStations, DEFAULT_SETTINGS, packetRow, prependPacket, readSettings, SETTINGS_KEY, stationsByRecency, validRange,
  type LineEvent, type PacketRow, type Preset, type Region, type Settings, type Station, type StatusEvent } from "./radio-model";

/**
 * One APRS-IS receiving session for the /radio shell and its tabs. Provided by the shell, so leaving /radio
 * destroys it and closes the connection; moving between tabs keeps it.
 */
@Injectable()
export class RadioSession {
  private readonly destroyRef = inject(DestroyRef);
  private readonly cleanups: UnlistenFn[] = [];
  private sessionId: string | null = null;
  private startRequest: Promise<void> | null = null;
  private sequence = 0;
  readonly storageError = signal(false);
  readonly settings = signal<Settings>(this.restore());
  readonly presets = signal<Preset[]>([]);
  readonly rows = signal<PacketRow[]>([]);
  private readonly stationMap = signal<ReadonlyMap<string, Station>>(new Map());
  readonly stations = computed(() => stationsByRecency(this.stationMap()));
  readonly status = signal<StatusEvent | null>(null);
  readonly error = signal("");
  readonly ready = signal(false);
  readonly stopping = signal(false);
  readonly active = computed(() => {
    const state = this.status()?.state;
    return state === "connecting" || state === "connected" || state === "loggedIn";
  });
  readonly valid = computed(() => validRange(this.settings()));

  constructor() {
    this.destroyRef.onDestroy(() => {
      for (const cleanup of this.cleanups) cleanup();
      void this.stop();
    });
    void this.initialize();
  }

  private async initialize(): Promise<void> {
    try {
      await this.subscribe<StatusEvent>("radio-status", value => {
        if (value.sessionId === this.sessionId) this.status.set(value);
      });
      if (this.destroyRef.destroyed) return;
      await this.subscribe<LineEvent>("radio-line", value => {
        if (value.sessionId !== this.sessionId || value.line.type !== "packet") return;
        const row = packetRow(value.line.packet, ++this.sequence, Date.now());
        this.rows.update(rows => prependPacket(rows, row));
        this.stationMap.update(stations => addToStations(stations, row));
      });
      if (this.destroyRef.destroyed) return;
      const presets = await invoke<Preset[]>("radio_regions");
      if (this.destroyRef.destroyed) return;
      this.presets.set(presets);
      this.ready.set(true);
    } catch (error) {
      if (!this.destroyRef.destroyed) this.error.set(String(error));
    }
  }

  private async subscribe<T>(name: string, accept: (value: T) => void): Promise<void> {
    const cleanup = await listen<T>(name, event => { if (!this.destroyRef.destroyed) accept(event.payload); });
    if (this.destroyRef.destroyed) cleanup(); else this.cleanups.push(cleanup);
  }

  private restore(): Settings {
    try { return readSettings(localStorage.getItem(SETTINGS_KEY)); }
    catch { this.storageError.set(true); return {...DEFAULT_SETTINGS}; }
  }

  save(): void {
    if (!this.valid()) return;
    try {
      localStorage.setItem(SETTINGS_KEY, JSON.stringify(this.settings()));
      this.storageError.set(false);
    } catch { this.storageError.set(true); }
  }

  chooseRegion(region: Region): void {
    this.settings.update(settings => ({...settings, region}));
    this.save();
  }

  server(): string | null {
    const status = this.status();
    return status?.state === "loggedIn" ? status.server ?? null : null;
  }

  async connect(): Promise<void> {
    if (!this.ready() || this.active() || this.stopping() || !this.valid()) return;
    const sessionId = crypto.randomUUID();
    this.sessionId = sessionId;
    this.rows.set([]);
    this.stationMap.set(new Map());
    this.error.set("");
    this.status.set({sessionId, state: "connecting"});
    this.save();
    const request = invoke<void>("radio_start", {sessionId, ...this.settings()});
    this.startRequest = request;
    try { await request; }
    catch (error) {
      if (this.sessionId === sessionId) this.status.set({sessionId, state: "error", error: String(error)});
    } finally {
      if (this.startRequest === request) this.startRequest = null;
    }
  }

  async stop(): Promise<void> {
    const sessionId = this.sessionId;
    if (!sessionId) return;
    this.sessionId = null;
    this.stopping.set(true);
    try {
      await this.startRequest?.catch(() => undefined);
      await invoke("radio_stop", {sessionId});
      if (!this.destroyRef.destroyed) this.status.set({sessionId, state: "disconnected"});
    } catch (error) {
      if (!this.destroyRef.destroyed) this.status.set({sessionId, state: "error", error: String(error)});
    } finally { this.stopping.set(false); }
  }

  async apply(): Promise<void> {
    const sessionId = this.sessionId;
    if (!sessionId || this.status()?.state !== "loggedIn" || !this.valid()) return;
    this.save();
    this.error.set("");
    const {lat, lon, km} = this.settings();
    try { await invoke("radio_set_filter", {sessionId, lat, lon, km}); }
    catch (error) { if (this.sessionId === sessionId) this.error.set(String(error)); }
  }
}
