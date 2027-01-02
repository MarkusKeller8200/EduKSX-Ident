import { afterEach, beforeEach, describe, expect, test, vi } from "vitest";

const api = vi.hoisted(() => ({
  createSessionFromChecksAndChallenges: vi.fn(),
  deleteSession: vi.fn(async () => ({})),
  getLoginSettings: vi.fn(async () => ({})),
  getSecuritySettings: vi.fn(async () => ({})),
  getSession: vi.fn(),
  setSession: vi.fn(),
}));
const bindingCookie = vi.hoisted(() => vi.fn(async () => ({ value: "browser" })));
const addSessionToCookie = vi.hoisted(() => vi.fn());
const completePasskeyLogin = vi.hoisted(() => vi.fn(async () => ({ redirect: "/next" })));
vi.mock("@/lib/server/zitadel", () => api);
vi.mock("@/lib/server/cookies", () => ({ addSessionToCookie }));
vi.mock("@/lib/server/passkey-login", () => ({ completePasskeyLogin }));
vi.mock("@/lib/server/fingerprint", () => ({
  getOrSetFingerprintId: vi.fn(async () => "id"),
  getOrSetBindingId: vi.fn(async () => "browser"),
  getBindingIdCookie: bindingCookie,
}));
vi.mock("@/lib/server/service-url", () => ({ getServiceConfig: () => ({ serviceConfig: {} }) }));
vi.mock("next/headers", () => ({ headers: async () => new Headers({ host: "login.example" }) }));
vi.mock("next-intl/server", () => ({ getTranslations: async () => (key: string) => key }));

import { openState } from "@/lib/server/sealed-state";
import { finishPasskeyEntry, startPasskeyEntry } from "./passkey-entry";

const challenge = "c".repeat(43);
const known = { credentialId: "passkey", userHandle: Buffer.from("user").toString("base64url") };
const created = (ids: string[]) => ({
  sessionId: "s",
  sessionToken: "t",
  challenges: {
    webAuthN: {
      publicKeyCredentialRequestOptions: { publicKey: { challenge, allowCredentials: ids.map((id) => ({ id })) } },
    },
  },
});

async function settle<T>(answer: Promise<T>): Promise<T> {
  await vi.advanceTimersByTimeAsync(5000);
  return answer;
}

describe("passkey entry", () => {
  beforeEach(() => {
    vi.useFakeTimers();
    vi.clearAllMocks();
    vi.stubEnv("ZITADEL_SESSION_COOKIE_SECRET", "test-test-test-test-test-test-test-test");
  });
  afterEach(() => vi.useRealTimers());

  test("the first answer looks the same for every outcome", async () => {
    api.createSessionFromChecksAndChallenges.mockResolvedValueOnce(created(["passkey", "another"]));
    const answers = [await settle(startPasskeyEntry(known))];
    expect(openState(answers[0].state)).toEqual({ sessionId: "s", sessionToken: "t", bindingId: "browser" });

    api.createSessionFromChecksAndChallenges.mockResolvedValueOnce(created(["another"]));
    answers.push(await settle(startPasskeyEntry(known)));
    expect(api.deleteSession).toHaveBeenCalledOnce();

    api.createSessionFromChecksAndChallenges.mockRejectedValueOnce(new Error("not found"));
    answers.push(await settle(startPasskeyEntry(known)));
    answers.push(await settle(startPasskeyEntry({ credentialId: "x", userHandle: "///" })));

    for (const answer of answers) {
      expect(Object.keys(answer)).toEqual(Object.keys(answers[0]));
      expect(answer.challenge).toMatch(/^[\w-]{43}$/);
      expect(answer.rpId).toBe("login.example");
      expect(answer.state).toHaveLength(answers[0].state.length);
    }
    expect(answers.slice(1).map(({ state }) => openState(state))).toEqual([{}, {}, {}]);
    expect(addSessionToCookie).not.toHaveBeenCalled();
  });

  async function start() {
    api.createSessionFromChecksAndChallenges.mockResolvedValueOnce(created(["passkey"]));
    return (await settle(startPasskeyEntry(known))).state;
  }

  test("signs in only with a verified passkey", async () => {
    const state = await start();
    const user = { id: "user", loginName: "anna@schule.example", organizationId: "org" };
    api.getSession.mockResolvedValueOnce({ session: { factors: { user } } });
    api.setSession.mockResolvedValueOnce({ sessionToken: "new" });
    api.getSession.mockResolvedValueOnce({
      session: { id: "s", factors: { user, webAuthN: { verifiedAt: {}, userVerified: true } } },
    });
    expect(await settle(finishPasskeyEntry({ state, assertion: {}, requestId: "oidc_1" }))).toEqual({ redirect: "/next" });
    expect(addSessionToCookie.mock.calls[0][0].session).toMatchObject({ id: "s", token: "new", requestId: "oidc_1" });
  });

  test("refuses alike and keeps nothing: wrong signature, no user verification, no session, foreign state", async () => {
    const wrong = await start();
    api.getSession.mockResolvedValue({ session: { factors: { user: { loginName: "anna", organizationId: "org" } } } });
    api.setSession.mockRejectedValueOnce(new Error("signature"));
    const answers = [await settle(finishPasskeyEntry({ state: wrong, assertion: {} }))];
    expect(api.deleteSession).toHaveBeenCalledOnce();

    const elsewhere = await start();
    bindingCookie.mockResolvedValueOnce({ value: "another browser" });
    answers.push(await settle(finishPasskeyEntry({ state: elsewhere, assertion: {} })));
    expect(api.setSession).toHaveBeenCalledOnce();

    api.setSession.mockResolvedValueOnce({ sessionToken: "new" });
    answers.push(await settle(finishPasskeyEntry({ state: await start(), assertion: {} })));

    api.createSessionFromChecksAndChallenges.mockRejectedValueOnce(new Error("not found"));
    const { state } = await settle(startPasskeyEntry(known));
    answers.push(await settle(finishPasskeyEntry({ state, assertion: {} })));
    answers.push(await settle(finishPasskeyEntry({ state: "x", assertion: {} })));

    expect(answers).toEqual(answers.map(() => ({ error: "passkeyEntry.failed" })));
    expect(addSessionToCookie).not.toHaveBeenCalled();
    expect(completePasskeyLogin).not.toHaveBeenCalled();
  });
});
