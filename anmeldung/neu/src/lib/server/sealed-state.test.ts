import { beforeEach, describe, expect, test, vi } from "vitest";
import { openState, sealState } from "./sealed-state";

describe("sealed state", () => {
  beforeEach(() => vi.stubEnv("ZITADEL_SESSION_COOKIE_SECRET", "test-test-test-test-test-test-test-test"));

  test("has the same length with and without a session", () => {
    const sealed = [sealState({}, 300), sealState({ sessionId: "1", sessionToken: "t" }, 300)];
    sealed.push(sealState({ sessionId: "4".repeat(20), sessionToken: "t".repeat(400) }, 300));
    expect(new Set(sealed.map((value) => value.length)).size).toBe(1);
    expect(openState(sealed[1])).toEqual({ sessionId: "1", sessionToken: "t" });
  });

  test("is refused when changed, expired or from elsewhere", () => {
    const value = sealState({ sessionId: "1" }, 300);
    expect(openState(value.slice(0, 50) + (value[50] === "A" ? "B" : "A") + value.slice(51))).toBeUndefined();
    expect(openState(value, Date.now() + 301_000)).toBeUndefined();
    expect(openState("x")).toBeUndefined();
    expect(openState(undefined)).toBeUndefined();
    vi.stubEnv("ZITADEL_SESSION_COOKIE_SECRET", "other-other-other-other-other-other-other");
    expect(openState(value)).toBeUndefined();
  });
});
