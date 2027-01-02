import { expect, test, vi } from "vitest";
import { takePasswordSlot } from "./password-load";

test("only as many password checks as slots, the others wait in order", async () => {
  vi.stubEnv("EDUKSX_PASSWORD_SLOTS", "2");
  const order: number[] = [];
  const [first, second] = [await takePasswordSlot(), await takePasswordSlot()];
  const third = takePasswordSlot().then((free) => (order.push(3), free));
  const fourth = takePasswordSlot().then((free) => (order.push(4), free));
  await Promise.resolve();
  expect(order).toEqual([]);

  first!();
  first!(); // freeing twice frees one slot only
  const third_ = await third;
  await Promise.resolve();
  expect(order).toEqual([3]);

  second!();
  (await fourth)!();
  third_!();
  expect(order).toEqual([3, 4]);
  expect(await takePasswordSlot()).toBeTypeOf("function");
});
