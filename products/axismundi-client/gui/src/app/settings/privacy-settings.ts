import { Service, signal } from "@angular/core";
import { PRIVACY_KEY, type Privacy, readPrivacy } from "./privacy";

function stored(): string | null {
  try { return localStorage.getItem(PRIVACY_KEY); } catch { return null; }
}

/** The privacy preferences for this window; a change applies to what is rendered next and is saved on this device. */
@Service()
export class PrivacySettings {
  readonly value = signal<Privacy>(readPrivacy(stored()));
  readonly storageFailed = signal(false);

  set<K extends keyof Privacy>(key: K, value: Privacy[K]): void {
    const next = {...this.value(), [key]: value};
    this.value.set(next);
    try { localStorage.setItem(PRIVACY_KEY, JSON.stringify(next)); this.storageFailed.set(false); }
    catch { this.storageFailed.set(true); }
  }
}
