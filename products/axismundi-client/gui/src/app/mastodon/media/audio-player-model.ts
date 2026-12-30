/** Mastodon web's player time (features/video/index.tsx formatTime): mm:ss, with hh: in front from an hour. */
export function formatTime(seconds: number): string {
  const whole = Number.isFinite(seconds) && seconds > 0 ? Math.floor(seconds) : 0;
  const hours = Math.floor(whole / 3600), minutes = Math.floor((whole % 3600) / 60), rest = whole % 60;
  const two = (value: number) => `${value < 10 ? "0" : ""}${value}`;
  return (hours ? `${two(hours)}:` : "") + `${two(minutes)}:${two(rest)}`;
}

export type PlayerVolume = {volume: number; muted: boolean};

/** Where the player keeps its volume, for every player of the route (Mastodon web's playerSettings). */
export const PLAYER_KEY = "mastodon-player";

/** The stored volume, or Mastodon web's start: half volume, not muted. */
export function readVolume(stored: string | null): PlayerVolume {
  try {
    const value = JSON.parse(stored ?? "null") as Partial<PlayerVolume> | null;
    const volume = typeof value?.volume === "number" && value.volume >= 0 && value.volume <= 1 ? value.volume : 0.5;
    return {volume, muted: value?.muted === true};
  } catch {
    return {volume: 0.5, muted: false};
  }
}

/** Mastodon web's volume step (0.15 a key press): muted at zero, unmuted above it. */
export function stepVolume(current: PlayerVolume, by: number): PlayerVolume {
  const volume = Math.min(1, Math.max(0, current.volume + by));
  return {volume, muted: volume === 0};
}

/** The point of a seek bar a pointer is at, 0..1, mirrored right to left. */
export function seekFraction(x: number, left: number, width: number, rtl: boolean): number {
  if (width <= 0) return 0;
  const fraction = Math.min(1, Math.max(0, (x - left) / width));
  return rtl ? 1 - fraction : fraction;
}

/**
 * Mastodon web's visualizer bands (hooks/useAudioVisualizer.ts): of an analyser's float frequency data (dB), bins
 * 100..600, each clamped to -100..-10 dB and read as sqrt(1 - |dB|/100) (silence, -Infinity, is 0), averaged over
 * `count` equal chunks.
 */
export function frequencyBands(data: ArrayLike<number>, count: number): number[] {
  const values = Array.from(data).slice(100, 600)
    .map((value) => value === -Infinity ? 0 : Math.sqrt(1 - (Math.max(-100, Math.min(-10, value)) * -1) / 100));
  const size = Math.ceil(values.length / count);
  return Array.from({length: count}, (_, i) => size ? values.slice(i * size, (i + 1) * size).reduce((sum, value) => sum + value, 0) / size : 0);
}

export type Spring = {value: number; velocity: number};

/**
 * One step of react-spring's "wobbly" spring (tension 180, friction 12, mass 1), which Mastodon's visualizer circles
 * follow toward their radius; `seconds` is the frame's length, cut to 1/15 so a stalled frame does not fling it.
 */
export function springStep(spring: Spring, target: number, seconds: number): Spring {
  let {value, velocity} = spring;
  const total = Math.min(seconds, 1 / 15), step = 1 / 240;
  for (let done = 0; done < total; done += step) {
    const dt = Math.min(step, total - done);
    velocity += (-180 * (value - target) - 12 * velocity) * dt;
    value += velocity * dt;
  }
  return {value, velocity};
}
