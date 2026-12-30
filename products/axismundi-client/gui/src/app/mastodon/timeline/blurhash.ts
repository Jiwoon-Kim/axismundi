/**
 * A BlurHash (https://blurha.sh, the `blurhash` Mastodon sends with media and link cards) decoded into pixels: a
 * blurred stand-in for an image that is not loaded, or that stays hidden. Display only; it decides nothing.
 */

const DIGITS = "0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz#$%*+,-.:;=?@[]^_{|}~";

function decode83(text: string): number {
  let value = 0;
  for (const char of text) {
    const digit = DIGITS.indexOf(char);
    if (digit < 0) throw new Error("not a blurhash");
    value = value * 83 + digit;
  }
  return value;
}

function toLinear(value: number): number {
  const v = value / 255;
  return v <= 0.04045 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
}

function toSrgb(value: number): number {
  const v = Math.max(0, Math.min(1, value));
  return Math.round(v <= 0.0031308 ? v * 12.92 * 255 + 0.5 : (1.055 * Math.pow(v, 1 / 2.4) - 0.055) * 255 + 0.5);
}

const signPow = (value: number, exp: number) => Math.sign(value) * Math.pow(Math.abs(value), exp);

/** True when `hash` has a BlurHash's shape (size flag, then 4 + 2 per component). */
/** The hash's average colour (its DC component, sRGB), as Mastodon web's `getAverageFromBlurhash`; null if malformed. */
export function averageColor(hash: string): {r: number; g: number; b: number} | null {
  if (!isBlurhash(hash)) return null;
  const value = decode83(hash.slice(2, 6));
  return {r: value >> 16, g: (value >> 8) & 255, b: value & 255};
}

export function isBlurhash(hash: string): boolean {
  if (hash.length < 6) return false;
  try {
    const size = decode83(hash[0]!);
    if (hash.length !== 4 + 2 * ((size % 9) + 1) * (Math.floor(size / 9) + 1)) return false;
    return [...hash].every(char => DIGITS.includes(char));
  } catch {
    return false;
  }
}

/** RGBA pixels, `width` × `height`; null for a malformed hash. */
export function decodeBlurhash(hash: string, width: number, height: number, punch = 1): Uint8ClampedArray | null {
  if (!isBlurhash(hash)) return null;
  const size = decode83(hash[0]!);
  const nx = (size % 9) + 1, ny = Math.floor(size / 9) + 1;
  const maximum = (decode83(hash[1]!) + 1) / 166;
  const colors: [number, number, number][] = [];
  for (let i = 0; i < nx * ny; i++) {
    if (i === 0) {
      const value = decode83(hash.slice(2, 6));
      colors.push([toLinear(value >> 16), toLinear((value >> 8) & 255), toLinear(value & 255)]);
    } else {
      const value = decode83(hash.slice(4 + i * 2, 6 + i * 2));
      const q = (n: number) => signPow((n - 9) / 9, 2) * maximum * punch;
      colors.push([q(Math.floor(value / 361)), q(Math.floor(value / 19) % 19), q(value % 19)]);
    }
  }
  const pixels = new Uint8ClampedArray(width * height * 4);
  for (let y = 0; y < height; y++) {
    for (let x = 0; x < width; x++) {
      let r = 0, g = 0, b = 0;
      for (let j = 0; j < ny; j++) {
        for (let i = 0; i < nx; i++) {
          const basis = Math.cos((Math.PI * x * i) / width) * Math.cos((Math.PI * y * j) / height);
          const color = colors[i + j * nx]!;
          r += color[0] * basis; g += color[1] * basis; b += color[2] * basis;
        }
      }
      const at = 4 * (x + y * width);
      pixels[at] = toSrgb(r); pixels[at + 1] = toSrgb(g); pixels[at + 2] = toSrgb(b); pixels[at + 3] = 255;
    }
  }
  return pixels;
}
