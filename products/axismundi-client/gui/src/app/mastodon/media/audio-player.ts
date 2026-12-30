import { Component, computed, DestroyRef, effect, ElementRef, inject, input, output, signal, viewChild } from "@angular/core";
import { MatIcon } from "@angular/material/icon";
import { openUrl } from "@tauri-apps/plugin-opener";
import { ApImageComponent } from "../../activitypub/ap-image.component";
import { formatTime, PLAYER_KEY, type PlayerVolume, readVolume, seekFraction, stepVolume } from "./audio-player-model";

/** Mastodon web's HOVER_FADE_DELAY: the bottom bar stays this long after the pointer last moved. */
const HOVER_FADE_DELAY = 4000;

/** One volume for every player of the route: a change shows at once in the players already on screen, and is kept. */
let shared: ReturnType<typeof signal<PlayerVolume>> | undefined;
function sharedSound() {
  return shared ??= signal<PlayerVolume>(readVolume(localStorage.getItem(PLAYER_KEY)));
}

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
 * NON-STANDARD, beside Mastodon web: the circles around the cover stay at rest (Mastodon's visualizer moves them with
 * the sound through Web Audio, which needs the file server's CORS; a later change), no download link and no picture-in-picture when the post scrolls away.
 */
@Component({
  selector: "app-mastodon-audio",
  templateUrl: "./audio-player.html",
  styleUrl: "./audio-player.css",
  imports: [MatIcon, ApImageComponent],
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

  constructor() {
    // Each player follows the shared volume once it has a source.
    effect(() => {
      const sound = this.sound();
      if (!this.requested()) return;
      const audio = this.audio().nativeElement;
      audio.volume = sound.volume;
      audio.muted = sound.muted;
    });
    // Without picture-in-picture nothing plays on when the player goes (Hide, a folded content warning, another
    // screen): a removed <audio> is not guaranteed to stop, so it is paused and its source let go.
    inject(DestroyRef).onDestroy(() => {
      clearTimeout(this.fade);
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
      this.requested.set(true);
      this.failed.set(false);
      audio.src = this.url();
      this.applySound(audio);
    }
    if (audio.paused) void audio.play().catch(() => this.failed.set(!!audio.error));
    else audio.pause();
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

  protected error(): void {
    if (this.requested()) this.failed.set(true);
  }

  protected openOutside(): void {
    void openUrl(this.url()).catch(() => {});
  }

  private setSound(sound: PlayerVolume): void {
    sharedSound().set(sound);
    localStorage.setItem(PLAYER_KEY, JSON.stringify(sound));
  }

  private applySound(audio: HTMLAudioElement): void {
    audio.volume = this.sound().volume;
    audio.muted = this.sound().muted;
  }
}
