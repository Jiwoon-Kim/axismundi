import { signal } from "@angular/core";
import { PLAYER_KEY, type PlayerVolume, readVolume } from "./audio-player-model";

/**
 * One volume for every audio and video player of the route (Mastodon web's playerSettings): a change shows at once
 * in the players already on screen, and is kept.
 */
let shared: ReturnType<typeof signal<PlayerVolume>> | undefined;

export function playerVolume() {
  return (shared ??= signal<PlayerVolume>(readVolume(localStorage.getItem(PLAYER_KEY)))).asReadonly();
}

export function setPlayerVolume(sound: PlayerVolume): void {
  playerVolume();
  shared!.set(sound);
  localStorage.setItem(PLAYER_KEY, JSON.stringify(sound));
}
