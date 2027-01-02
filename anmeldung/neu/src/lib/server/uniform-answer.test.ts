import { afterEach, beforeEach, describe, expect, test, vi } from "vitest";
import { getAnswerMs, uniformAnswer } from "./uniform-answer";

const cookie = vi.hoisted(() => vi.fn(async () => "id"));
vi.mock("@/lib/server/fingerprint", () => ({ getOrSetFingerprintId: cookie }));

const after = (ms: number, value: unknown) => () => new Promise<any>((resolve) => setTimeout(() => resolve(value), ms));

describe("uniformAnswer", () => {
  beforeEach(() => vi.useFakeTimers());
  afterEach(() => vi.useRealTimers());

  async function run(work: () => Promise<any>, always = false) {
    const start = Date.now();
    const answer = uniformAnswer("test", work, () => "refused", { ms: 1000, always }).then((value) => ({
      value,
      ms: Date.now() - start,
    }));
    await vi.advanceTimersByTimeAsync(20_000);
    return answer;
  }

  test("refuses after the same time, whatever the reason", async () => {
    const reasons = [
      after(0, undefined),
      after(400, { error: "wrong password" }),
      after(10_000, { error: "slow" }),
      after(10_000, { redirect: "/too-late" }),
      () => Promise.reject(new Error("not found")),
    ];
    for (const reason of reasons) {
      expect(await run(reason)).toEqual({ value: "refused", ms: 1000 });
    }
  });

  test("passes a success on at once, or at the same time if it proves nothing yet", async () => {
    expect(await run(after(300, { redirect: "/" }))).toEqual({ value: { redirect: "/" }, ms: 300 });
    expect(await run(after(300, { redirect: "/" }), true)).toEqual({ value: { redirect: "/" }, ms: 1000 });
  });

  test("sets the browser cookie before the step", async () => {
    const order: string[] = [];
    cookie.mockImplementationOnce(async () => (order.push("cookie"), "id"));
    await run(async () => void order.push("step"));
    expect(order).toEqual(["cookie", "step"]);
  });

  test("ignores an unusable configuration", () => {
    for (const [value, ms] of [
      ["", 3000],
      ["abc", 3000],
      ["10", 3000],
      ["4000", 4000],
    ] as const) {
      vi.stubEnv("EDUKSX_ANSWER_MS", value);
      expect(getAnswerMs()).toBe(ms);
    }
  });
});
