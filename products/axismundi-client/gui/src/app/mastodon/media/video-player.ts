import { afterNextRender, Component, computed, DestroyRef, effect, ElementRef, inject, input, output, signal, viewChild } from "@angular/core";
import { MatIcon } from "@angular/material/icon";
import { MatSlider, MatSliderThumb } from "@angular/material/slider";
import { openUrl } from "@tauri-apps/plugin-opener";
import { ApImageComponent } from "../../activitypub/ap-image.component";
import { formatTime, seekFraction, stepVolume } from "./audio-player-model";
import type { ViewerStart } from "./media-viewer-model";
import { playerVolume, setPlayerVolume } from "./player-volume";

/** Mastodon web's HOVER_FADE_DELAY: the controls stay this long after the pointer last moved. */
const HOVER_FADE_DELAY = 4000;
/** Mastodon's frame step when the server gave no frame rate (features/video/index.tsx: frameRate = '25'). */
const FRAME = 1 / 25;

/**
 * Mastodon web's video player (features/video/index.tsx) for a status whose one attachment is a video: the video at
 * its own ratio on black, letterboxed, and over its bottom a gradient with the seek bar and a row of play, mute, the
 * volume and, in a detailed status, the time, with "Expand video" at the end in a card. The controls show while the
 * video is paused, while the pointer moves over it (and 4 seconds after) and, NON-STANDARD, while focus is inside, so a
 * keyboard reaches them. A click on the video plays and pauses. The keys are Mastodon's: k or Space plays and pauses,
 * m mutes, j or the left arrow goes back 5 seconds, l or the right arrow forward, "," and "." step
 * a frame, the up and down arrows change the volume. The volume is the one every player shares.
 *
 * Nothing is asked for until Play (preload "none"): the WebView's `<video>` then streams `url` itself. The poster is
 * `preview_url` through the image reader, laid over the video until it has a frame, rather than the element's own
 * `poster`, which would be a direct load. Hiding the media is the gallery's own button, as Mastodon's wrapper.
 * "Expand video" pauses here and hands the position, and whether it was playing, to the media viewer, which goes on
 * from there (Mastodon's onOpenVideo): one video never plays in two places.
 * NON-STANDARD, beside Mastodon web: no full screen (the
 * WebView refuses the element's requestFullscreen, "not granted"; the Tauri window's own full screen is a later step),
 * no picture-in-picture of its own, no hotkey toast, and frames step at 25 per second (the frame rate is not read).
 */
@Component({
  selector: "app-mastodon-video",
  templateUrl: "./video-player.html",
  styleUrl: "./video-player.css",
  imports: [MatIcon, MatSlider, MatSliderThumb, ApImageComponent],
  host: {"(click)": "$event.stopPropagation()"},
})
export class VideoPlayer {
  readonly url = input.required<string>();
  readonly poster = input<string | null>(null);
  readonly duration = input<number | null>(null);
  readonly description = input<string | null>(null);
  readonly connectionId = input<number | null>(null);
  /** A detailed status shows the time, as Mastodon's. */
  readonly detailed = input(false);
  /** In a card: offer "Expand video" (Mastodon's onOpenVideo). */
  readonly expandable = input(false);
  /** Handed over from a card: start here, playing if it was (Mastodon's startTime and startPlaying). */
  readonly start = input<ViewerStart | null>(null);
  readonly expand = output<ViewerStart>();

  private readonly video = viewChild.required<ElementRef<HTMLVideoElement>>("video");
  private readonly seek = viewChild.required<ElementRef<HTMLElement>>("seek");
  protected readonly requested = signal(false);
  /** The video has a frame to show: the poster goes. */
  protected readonly framed = signal(false);
  protected readonly paused = signal(true);
  protected readonly failed = signal(false);
  protected readonly current = signal(0);
  private readonly loadedDuration = signal<number | null>(null);
  protected readonly length = computed(() => this.loadedDuration() ?? this.duration() ?? 0);
  protected readonly buffered = signal(0);
  protected readonly sound = playerVolume();
  protected readonly progress = computed(() => this.length() ? Math.min(100, this.current() / this.length() * 100) : 0);
  protected readonly time = computed(() => `${formatTime(this.current())} / ${formatTime(this.length())}`);
  protected readonly hovered = signal(false);
  private fade: ReturnType<typeof setTimeout> | undefined;
  private gone = false;

  constructor() {
    afterNextRender(() => {
      const start = this.start();
      if (!start) return;
      const video = this.video().nativeElement;
      this.request(video);
      // Before the metadata, this is where playback will begin (the default playback start position).
      video.currentTime = start.time;
      if (start.playing) this.play(video);
    });
    effect(() => {
      const {volume, muted} = this.sound();
      const video = this.video().nativeElement;
      video.volume = volume;
      video.muted = muted;
    });
    // Without picture-in-picture nothing plays on when the player goes (Hide, a folded content warning, another
    // screen): a removed <video> is not guaranteed to stop, so it is paused and its source let go.
    inject(DestroyRef).onDestroy(() => {
      this.gone = true;
      clearTimeout(this.fade);
      const video = this.video().nativeElement;
      video.pause();
      video.removeAttribute("src");
      video.load();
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
    const video = this.video().nativeElement;
    this.request(video);
    if (video.paused) this.play(video);
    else video.pause();
  }

  private request(video: HTMLVideoElement): void {
    if (this.requested()) return;
    this.requested.set(true);
    this.failed.set(false);
    video.src = this.url();
  }

  protected expanded(): void {
    const video = this.video().nativeElement;
    const playing = !video.paused;
    video.pause();
    this.expand.emit({time: video.currentTime, playing});
  }

  /**
   * play(), and what its refusal means: an interrupted play (a pause, or the player going) and a refusal after the
   * player has gone mean nothing; the browser's refusal leaves Play for one more press; a file that cannot be played
   * sends an `error` event, which offers "Can't play · Open"; any other refusal offers it at once.
   */
  private play(video: HTMLVideoElement): void {
    video.play().catch((reason: unknown) => {
      const name = (reason as DOMException | undefined)?.name;
      if (this.gone || name === "AbortError" || name === "NotSupportedError") return;
      this.paused.set(video.paused);
      if (name !== "NotAllowedError") this.failed.set(true);
    });
  }

  protected seekBy(seconds: number): void {
    if (!this.requested()) return;
    const video = this.video().nativeElement;
    const next = video.currentTime + seconds;
    if (!Number.isNaN(next)) video.currentTime = Math.max(0, Math.min(next, this.length() || next));
  }

  protected seekTo(event: PointerEvent): void {
    event.preventDefault();
    if (!this.requested() || !this.length()) return;
    const bar = this.seek().nativeElement.getBoundingClientRect();
    const rtl = getComputedStyle(this.seek().nativeElement).direction === "rtl";
    this.video().nativeElement.currentTime = seekFraction(event.clientX, bar.left, bar.width, rtl) * this.length();
  }

  protected toggleMute(): void {
    const {volume, muted} = this.sound();
    setPlayerVolume(muted && volume === 0 ? {volume: 0.5, muted: false} : {volume, muted: !muted});
  }

  protected setVolume(value: string): void {
    const volume = Math.min(1, Math.max(0, Number(value)));
    setPlayerVolume({volume, muted: volume === 0});
  }

  protected key(event: KeyboardEvent): void {
    if (event.altKey || event.ctrlKey || event.metaKey) return;
    const target = event.target as HTMLElement;
    // The volume slider takes its own arrow keys; a focused button keeps Space and Enter.
    if (target.matches("input[type=range]") && event.key.startsWith("Arrow")) return;
    if (target.matches("button") && (event.key === " " || event.key === "Enter")) return;
    const act = (run: () => void) => { event.preventDefault(); event.stopPropagation(); run(); };
    switch (event.key) {
      case "k": case " ": act(() => this.toggle()); break;
      case "m": act(() => this.toggleMute()); break;
      case "j": case "ArrowLeft": act(() => this.seekBy(-5)); break;
      case "l": case "ArrowRight": act(() => this.seekBy(5)); break;
      case ",": act(() => this.seekBy(-FRAME)); break;
      case ".": act(() => this.seekBy(FRAME)); break;
      case "ArrowUp": act(() => setPlayerVolume(stepVolume(this.sound(), 0.15))); break;
      case "ArrowDown": act(() => setPlayerVolume(stepVolume(this.sound(), -0.15))); break;
    }
  }

  protected played(video: HTMLVideoElement): void {
    this.paused.set(video.paused);
  }

  protected timed(video: HTMLVideoElement): void {
    this.current.set(video.currentTime);
    if (Number.isFinite(video.duration) && video.duration > 0) this.loadedDuration.set(video.duration);
    const ranges = video.buffered;
    this.buffered.set(ranges.length && this.length() ? Math.min(100, ranges.end(ranges.length - 1) / this.length() * 100) : 0);
  }

  protected error(): void {
    if (this.requested() && !this.gone) this.failed.set(true);
  }

  protected openOutside(): void {
    void openUrl(this.url()).catch(() => {});
  }
}
