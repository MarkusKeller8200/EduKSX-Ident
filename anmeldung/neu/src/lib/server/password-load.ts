import "server-only";

import { pbkdf2 } from "crypto";
import { availableParallelism } from "os";
import { promisify } from "util";

const derive = promisify(pbkdf2);
const work = (iterations: number) => derive("password", "salt", iterations, 32, "sha256");

const MAX_WAITING = 200;
const waiting: (() => void)[] = [];
let running = 0;

function getSlots(): number {
  const configured = Number(process.env.EDUKSX_PASSWORD_SLOTS);
  return Number.isInteger(configured) && configured > 0 ? configured : Math.max(2, availableParallelism() - 1);
}

/**
 * Waits for one of the few slots for password checks, which are expensive on purpose: many at once would
 * slow each other down until correct ones are refused. Returns the function that frees the slot, or
 * undefined if too many are waiting already.
 */
export async function takePasswordSlot(): Promise<(() => void) | undefined> {
  if (running < getSlots()) {
    running++;
  } else {
    if (waiting.length >= MAX_WAITING) {
      return undefined;
    }
    await new Promise<void>((resolve) => waiting.push(resolve));
  }

  let freed = false;
  return () => {
    if (freed) {
      return;
    }
    freed = true;
    const next = waiting.shift();
    if (next) {
      next();
    } else {
      running--;
    }
  };
}

// how long the last real checks took, and how much work this server does in a millisecond
const recent: number[] = [];
let iterationsPerMs: Promise<number> | undefined;

export function recordPasswordCheck(ms: number): void {
  recent.push(ms);
  if (recent.length > 20) {
    recent.shift();
  }
}

/** Keeps the server as busy as a password check, for requests that end without one. */
export async function imitatePasswordCheck(): Promise<void> {
  iterationsPerMs ??= (async () => {
    const start = performance.now();
    await work(200_000);
    return 200_000 / Math.max(1, performance.now() - start);
  })();
  const ms = recent.length ? Math.min(...recent) : 1000;
  await work(Math.max(1, Math.round((await iterationsPerMs) * Math.min(ms, 2000))));
}
