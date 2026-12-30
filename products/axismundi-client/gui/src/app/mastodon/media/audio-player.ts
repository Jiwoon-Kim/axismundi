import { Component, computed, DestroyRef, effect, ElementRef, inject, input, output, signal, viewChild } from "@angular/core";
import { MatIcon } from "@angular/material/icon";
import { MatSlider, MatSliderThumb } from "@angular/material/slider";
import { openUrl } from "@tauri-apps/plugin-opener";
import { ApImageComponent } from "../../activitypub/ap-image.component";
import { formatTime, frequencyBands, PLAYER_KEY, type PlayerVolume, readVolume, seekFraction, type Spring, springStep, stepVolume } from "./audio-player-model";

/** Mastodon web's HOVER_FADE_DELAY: the bottom bar stays this long after the pointer last moved. */
const HOVER_FADE_DELAY = 4000;

/** One volume for every player of the route: a change shows at once in the players already on screen, and is kept. */
let shared: ReturnType<typeof signal<PlayerVolume>> | undefined;
function sharedSound() {
  return shared ??= signal<PlayerVolume>(readVolume(localStorage.getItem(PLAYER_KEY)));
}

/** The sound graph of one player: the element's output through an analyser, and a gain for the volume (Mastodon's). */
type Graph = {context: AudioContext; analyser: AnalyserNode; gain: GainNode; source?: MediaElementAudioSourceNode};

type Colors = {background: string | null; foreground: string | null; accent: string | null};

/**
 * Mastodon web's audio player (features/audio/index.tsx) for one audio attachment: 16:9 in the server's colours, a
 * seek bar along the top, back 5 seconds / play over the cover / forward 5 seconds, and a bar with mute, volume, the
 * time and Hide. The bottom bar lies over the player and shows only while the pointer moves over it (and 4 seconds
 * after), or after a touch, as Mastodon's; NON-STANDARD, it also shows while focus is inside the player, so a keyboard
 * reaches mute, volume and Hide. The keys are Mastodon's: k or Space plays and pauses, m mutes, j or the left arrow goes back 5 seconds,
 * l or the right arrow forward, the up and down arrows change the volume. The volume is kept for every player.
 *
 * The file is not asked for until Play is pressed (Mastodon web: preload "none"): the WebView's own `<audio>` then reads
 * `url` itself, streaming it, rather than through the image reader. The cover goes through the image reader.
 *
 * The circles around the cover move with the sound as Mastodon's visualizer (hooks/useAudioVisualizer.ts: three bands of
 * an analyser, r = 50 + band × 10, on a wobbly spring). Web Audio may read only a file its server lets this app read
 * (CORS), and an element routed into Web Audio without that plays silence, so the element is routed only when it is
 * safe: the file is always asked for with crossOrigin "anonymous" (so the copy it leaves in the HTTP cache carries the
 * CORS header), and routed only once that load plays. If that load fails (a server without CORS, a copy cached by a
 * plain load, the network), the same file is tried once more as a plain element, playing without a second press, and
 * the circles stay at rest; only if that fails too is "Can't play · Open" offered. Nothing is remembered from a failure:
 * two files of one server can differ. If the reader asked for less motion, nothing is routed.
 * NON-STANDARD, beside Mastodon web: Mastodon's own files come from its origin or a CDN it configured, so it routes
 * every player; here the file server decides. No download link, and no picture-in-picture when the post scrolls away.
 */
@Component({
  selector: "app-mastodon-audio",
  templateUrl: "./audio-player.html",
  styleUrl: "./audio-player.css",
  imports: [MatIcon, MatSlider, MatSliderThumb, ApImageComponent],
  host: {"(click)": "$event.stopPropagation()"},
})
export class AudioPlayer {
  readonly url = input.required<string>();
  readonly poster = input<string | null>(null);
  readonly colors = input<Colors | null>(null);
  readonly duration = input<number | null>(null);
  readonly description = input<string | null>(null);
  readonly connectionId = input<number | null>(null);
  /** Hide, as the gallery's own button: the card hides the media again. */
  readonly hide = output<Event>();

  private readonly audio = viewChild.required<ElementRef<HTMLAudioElement>>("audio");
  private readonly seek = viewChild.required<ElementRef<HTMLElement>>("seek");
  /** Until the first Play, the element has no source and nothing is read. */
  protected readonly requested = signal(false);
  protected readonly paused = signal(true);
  protected readonly failed = signal(false);
  protected readonly current = signal(0);
  private readonly loadedDuration = signal<number | null>(null);
  protected readonly length = computed(() => this.loadedDuration() ?? this.duration() ?? 0);
  protected readonly buffered = signal(0);
  protected readonly sound = sharedSound().asReadonly();
  protected readonly progress = computed(() => this.length() ? Math.min(100, this.current() / this.length() * 100) : 0);
  protected readonly time = computed(() => `${formatTime(this.current())} / ${formatTime(this.length())}`);
  // Mastodon web's defaults when the server sent no colours: white on black.
  protected readonly background = computed(() => this.colors()?.background ?? "#000000");
  protected readonly foreground = computed(() => this.colors()?.foreground ?? "#ffffff");
  protected readonly accent = computed(() => this.colors()?.accent ?? "#ffffff");
  protected readonly formatTime = formatTime;
  protected readonly hovered = signal(false);
  private fade: ReturnType<typeof setTimeout> | undefined;
  /** The circles' radii, Mastodon's resting 50 until the sound moves them. */
  protected readonly rings = signal([50, 50, 50]);
  private springs: Spring[] = [0, 1, 2].map(() => ({value: 50, velocity: 0}));
  private graph: Graph | null = null;
  /** The plain retry after a failed CORS load has been made. */
  private retried = false;
  private gone = false;
  private frame = 0;
  private last = 0;

  constructor() {
    // Each player follows the shared volume once it has a source.
    effect(() => {
      const sound = this.sound();
      if (!this.requested()) return;
      this.applySound(this.audio().nativeElement);
    });
    // Without picture-in-picture nothing plays on when the player goes (Hide, a folded content warning, another
    // screen): a removed <audio> is not guaranteed to stop, so it is paused and its source let go.
    inject(DestroyRef).onDestroy(() => {
      this.gone = true;
      clearTimeout(this.fade);
      cancelAnimationFrame(this.frame);
      if (this.graph && this.graph.context.state !== "closed") void this.graph.context.close();
      this.graph = null;
      const audio = this.audio().nativeElement;
      audio.pause();
      audio.removeAttribute("src");
      audio.load();
    });
  }

  protected wake(): void {
    this.hovered.set(true);
    clearTimeout(this.fade);
    this.fade = setTimeout(() => this.hovered.set(false), HOVER_FADE_DELAY);
  }

  protected rest(): void {
    clearTimeout(this.fade);
    this.hovered.set(false);
  }

  protected toggle(): void {
    const audio = this.audio().nativeElement;
    if (!this.requested()) {
      this.start(audio);
      return;
    }
    if (audio.paused) {
      this.play(audio);
      void this.graph?.context.resume();
    } else {
      audio.pause();
    }
  }

  /** The first Play: load the file for analysis (CORS) and play it. */
  private start(audio: HTMLAudioElement): void {
    this.requested.set(true);
    this.failed.set(false);
    // Made inside the press, so the browser lets it run.
    if (typeof AudioContext !== "undefined" && !matchMedia("(prefers-reduced-motion: reduce)").matches) {
      const context = new AudioContext();
      const analyser = context.createAnalyser();
      analyser.smoothingTimeConstant = 0.6;
      analyser.fftSize = 2048;
      this.graph = {context, analyser, gain: context.createGain()};
    }
    audio.crossOrigin = "anonymous";
    audio.src = this.url();
    this.applySound(audio);
    this.play(audio);
  }

  /** Once a CORS-loaded file plays, its element is routed through the analyser (never before: see the class note). */
  protected playing(): void {
    const graph = this.graph;
    const audio = this.audio().nativeElement;
    if (!graph || audio.crossOrigin !== "anonymous") return;
    if (!graph.source) {
      graph.source = graph.context.createMediaElementSource(audio);
      graph.source.connect(graph.analyser);
      graph.source.connect(graph.gain);
      graph.gain.connect(graph.context.destination);
      this.applySound(audio);
    }
    void graph.context.resume();
    this.animate();
  }

  private animate(): void {
    cancelAnimationFrame(this.frame);
    this.last = performance.now();
    const data = new Float32Array(this.graph?.analyser.frequencyBinCount ?? 0);
    const tick = (now: number) => {
      const graph = this.graph, audio = this.audio().nativeElement;
      const playing = !!graph?.source && !audio.paused;
      let targets = [50, 50, 50];
      if (playing) {
        graph!.analyser.getFloatFrequencyData(data);
        targets = frequencyBands(data, 3).map((band) => 50 + band * 10);
      }
      const seconds = (now - this.last) / 1000;
      this.last = now;
      this.springs = this.springs.map((spring, i) => springStep(spring, targets[i]!, seconds));
      this.rings.set(this.springs.map((spring) => spring.value));
      // Paused, the circles settle back to rest and the loop stops.
      const settled = this.springs.every((spring) => Math.abs(spring.value - 50) < 0.01 && Math.abs(spring.velocity) < 0.01);
      if (playing || !settled) this.frame = requestAnimationFrame(tick);
    };
    this.frame = requestAnimationFrame(tick);
  }

  protected seekBy(seconds: number): void {
    const audio = this.audio().nativeElement;
    if (!this.requested()) return;
    const next = audio.currentTime + seconds;
    if (!Number.isNaN(next)) audio.currentTime = Math.max(0, Math.min(next, this.length() || next));
  }

  protected seekTo(event: PointerEvent): void {
    event.preventDefault();
    if (!this.requested() || !this.length()) return;
    const bar = this.seek().nativeElement.getBoundingClientRect();
    const rtl = getComputedStyle(this.seek().nativeElement).direction === "rtl";
    this.audio().nativeElement.currentTime = seekFraction(event.clientX, bar.left, bar.width, rtl) * this.length();
  }

  protected toggleMute(): void {
    const {volume, muted} = this.sound();
    this.setSound(muted && volume === 0 ? {volume: 0.5, muted: false} : {volume, muted: !muted});
  }

  protected setVolume(value: string): void {
    const volume = Math.min(1, Math.max(0, Number(value)));
    this.setSound({volume, muted: volume === 0});
  }

  protected key(event: KeyboardEvent): void {
    if (event.altKey || event.ctrlKey || event.metaKey) return;
    // The volume range takes its own arrow keys.
    if ((event.target as HTMLElement).matches("input[type=range]") && event.key.startsWith("Arrow")) return;
    // A focused button keeps Space and Enter for itself (Hide hides, Mute mutes); the player's other keys still work.
    if ((event.target as HTMLElement).matches("button") && (event.key === " " || event.key === "Enter")) return;
    const act = (run: () => void) => { event.preventDefault(); event.stopPropagation(); run(); };
    switch (event.key) {
      case "k": case " ": act(() => this.toggle()); break;
      case "m": act(() => this.toggleMute()); break;
      case "j": case "ArrowLeft": act(() => this.seekBy(-5)); break;
      case "l": case "ArrowRight": act(() => this.seekBy(5)); break;
      case "ArrowUp": act(() => this.setSound(stepVolume(this.sound(), 0.15))); break;
      case "ArrowDown": act(() => this.setSound(stepVolume(this.sound(), -0.15))); break;
    }
  }

  protected played(audio: HTMLAudioElement): void {
    this.paused.set(audio.paused);
  }

  protected timed(audio: HTMLAudioElement): void {
    this.current.set(audio.currentTime);
    if (Number.isFinite(audio.duration) && audio.duration > 0) this.loadedDuration.set(audio.duration);
    const ranges = audio.buffered;
    this.buffered.set(ranges.length && this.length() ? Math.min(100, ranges.end(ranges.length - 1) / this.length() * 100) : 0);
  }

  /**
   * play(), and what its refusal means. An interrupted play (a pause, or the player going) and a refusal after the
   * player has gone mean nothing. A refusal by the browser (no user activation, so on a plain retry that came too late)
   * leaves the player paused, so Play is shown and one more press plays it. A file that cannot be played
   * (NotSupportedError) sends an `error` event of its own, which tries the plain element or offers "Can't play · Open";
   * its refusal arrives after that event, when a retry may already be loading, so it decides nothing. Any other refusal
   * offers "Can't play · Open" at once.
   */
  private play(audio: HTMLAudioElement): void {
    audio.play().catch((reason: unknown) => {
      const name = (reason as DOMException | undefined)?.name;
      if (this.gone || name === "AbortError" || name === "NotSupportedError") return;
      this.paused.set(audio.paused);
      if (name !== "NotAllowedError") this.failed.set(true);
    });
  }

  protected error(): void {
    if (!this.requested() || this.gone) return;
    const audio = this.audio().nativeElement;
    // The CORS load failed before anything was routed: the same file once more as a plain element, playing on.
    if (!this.retried && audio.crossOrigin === "anonymous" && !this.graph?.source) {
      this.retried = true;
      void this.graph?.context.close();
      this.graph = null;
      audio.removeAttribute("crossorigin");
      audio.src = this.url();
      this.applySound(audio);
      this.play(audio);
      return;
    }
    this.failed.set(true);
  }

  protected openOutside(): void {
    void openUrl(this.url()).catch(() => {});
  }

  private setSound(sound: PlayerVolume): void {
    sharedSound().set(sound);
    localStorage.setItem(PLAYER_KEY, JSON.stringify(sound));
  }

  private applySound(audio: HTMLAudioElement): void {
    const {volume, muted} = this.sound();
    if (this.graph?.source) {
      // Routed, the volume is the gain after the analyser (Mastodon sets a gain too); the element stays at full
      // volume, so the circles follow the sound itself, muted or quiet, and the volume is not applied twice.
      audio.volume = 1;
      audio.muted = false;
      this.graph.gain.gain.value = muted ? 0 : volume;
      return;
    }
    audio.volume = volume;
    audio.muted = muted;
  }
}
