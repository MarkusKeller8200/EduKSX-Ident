import "server-only";

import { deriveSigningKey, getPrimarySigningSecret, getSessionCookieSecrets } from "@/lib/server/session-cookie-signature";
import { createCipheriv, createDecipheriv, randomBytes } from "crypto";

// Every sealed state has the same length, whatever it holds.
const PLAIN_LENGTH = 1024;
const PURPOSE = "eduksx-login-passkey-entry-v1";

type State = { sessionId?: string; sessionToken?: string; bindingId?: string };

/** Encrypts the state of a passkey sign-in for the browser, which hands it back with the answer. */
export function sealState(state: State, ttlSeconds: number, now: number = Date.now()): string {
  const plain = Buffer.alloc(PLAIN_LENGTH, " ");
  const json = Buffer.from(JSON.stringify({ ...state, expiresAt: now + ttlSeconds * 1000 }));
  if (json.length > PLAIN_LENGTH) {
    throw new Error("state too long");
  }
  json.copy(plain);

  const iv = randomBytes(12);
  const cipher = createCipheriv("aes-256-gcm", deriveSigningKey(getPrimarySigningSecret(), PURPOSE), iv);
  const sealed = Buffer.concat([cipher.update(plain), cipher.final()]);
  return Buffer.concat([iv, cipher.getAuthTag(), sealed]).toString("base64url");
}

/** The state, or undefined if it was not sealed here, was changed or has expired. */
export function openState(value: unknown, now: number = Date.now()): State | undefined {
  if (typeof value !== "string" || value.length > 2 * PLAIN_LENGTH) {
    return undefined;
  }
  const raw = Buffer.from(value, "base64url");
  if (raw.length !== 28 + PLAIN_LENGTH) {
    return undefined;
  }

  for (const secret of getSessionCookieSecrets()) {
    try {
      const decipher = createDecipheriv("aes-256-gcm", deriveSigningKey(secret, PURPOSE), raw.subarray(0, 12), {
        authTagLength: 16,
      });
      decipher.setAuthTag(raw.subarray(12, 28));
      const plain = Buffer.concat([decipher.update(raw.subarray(28)), decipher.final()]);
      const { expiresAt, ...state } = JSON.parse(plain.toString("utf8"));
      return expiresAt > now ? state : undefined;
    } catch {
      // another secret may fit
    }
  }
  return undefined;
}
