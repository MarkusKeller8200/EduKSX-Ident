import "server-only";

import { getOrSetFingerprintId } from "@/lib/server/fingerprint";
import { createLogger } from "@/lib/server/logger";

const logger = createLogger("uniform-answer");

const DEFAULT_ANSWER_MS = 3000;

/**
 * Duration of a refused sign-in step in milliseconds, `EDUKSX_ANSWER_MS`. It has to be longer than checking
 * a correct password takes on the server, otherwise correct sign-ins are refused.
 */
export function getAnswerMs(): number {
  const configured = Number(process.env.EDUKSX_ANSWER_MS);
  return Number.isInteger(configured) && configured >= 500 && configured <= 10000 ? configured : DEFAULT_ANSWER_MS;
}

/**
 * Runs a step that takes its user from the request. Only a success is passed on, and it is passed
 * on right away. Everything else, including a step that takes longer than `ms`, is answered with
 * `refusal` once exactly `ms` have passed. The reason is only logged.
 *
 * With `always`, a success waits for the same moment too: for steps that do not prove anything yet.
 */
export async function uniformAnswer<T, R>(
  step: string,
  work: (isLate: () => boolean) => Promise<T | undefined>,
  refusal: () => R,
  { ms = getAnswerMs(), always = false }: { ms?: number; always?: boolean } = {},
): Promise<T | R> {
  let timer: ReturnType<typeof setTimeout> | undefined;
  let late = false;
  const deadline = new Promise<void>((resolve) => {
    timer = setTimeout(() => {
      late = true;
      resolve();
    }, ms);
  });

  // creating a session sets this cookie: set it before, so it says nothing about how far the step got
  await getOrSetFingerprintId().catch((error) => logger.warn("no browser cookie", { step, error }));

  const running = (async () => {
    try {
      return await work(() => late);
    } catch (error) {
      logger.warn("step refused", { step, error });
      return undefined;
    }
  })();

  const result = await Promise.race([running, deadline.then(() => undefined)]);
  const refused =
    result === undefined || (typeof result === "object" && result !== null && "error" in result && !!result.error);

  if (!refused && !always) {
    clearTimeout(timer);
    return result as T;
  }
  if (late) {
    logger.warn("step not finished in time", { step, ms });
  }

  await deadline;
  return refused ? refusal() : (result as T);
}
