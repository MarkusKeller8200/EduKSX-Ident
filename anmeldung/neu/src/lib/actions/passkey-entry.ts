"use server";

import { addSessionToCookie } from "@/lib/server/cookies";
import { getBindingIdCookie, getOrSetBindingId } from "@/lib/server/fingerprint";
import { getPublicHostWithProtocol } from "@/lib/server/host";
import { completePasskeyLogin } from "@/lib/server/passkey-login";
import { openState, sealState } from "@/lib/server/sealed-state";
import { getServiceConfig } from "@/lib/server/service-url";
import { uniformAnswer } from "@/lib/server/uniform-answer";
import {
  createSessionFromChecksAndChallenges,
  deleteSession,
  getLoginSettings,
  getSecuritySettings,
  getSession,
  setSession,
} from "@/lib/server/zitadel";
import { create, Duration, JsonObject, timestampMs } from "@zitadel/client";
import { RequestChallengesSchema, UserVerificationRequirement } from "@zitadel/proto/zitadel/session/v2/challenge_pb";
import { ChecksSchema } from "@zitadel/proto/zitadel/session/v2/session_service_pb";
import { randomBytes } from "crypto";
import { getTranslations } from "next-intl/server";
import { headers } from "next/headers";

const ENTRY_SECONDS = 5 * 60;
// no password is hashed here, and the person waits for the second prompt
const START_MS = 1000;

export type PasskeyEntry = { challenge: string; rpId: string; state: string };

/**
 * First step of a sign-in without a login name. The browser has offered its passkeys for this page,
 * and the chosen one names itself and its user. That proves nothing yet, so the answer always has
 * the same form, length and duration, and holds nothing but what the browser sent and a challenge.
 */
export async function startPasskeyEntry(command: { credentialId: string; userHandle: string }): Promise<PasskeyEntry> {
  const _headers = await headers();
  const { serviceConfig } = getServiceConfig(_headers);
  const rpId = new URL(getPublicHostWithProtocol(_headers)).hostname;

  // only this browser can go on with the sign-in
  const bindingId = await getOrSetBindingId();

  return uniformAnswer(
    "startPasskeyEntry",
    async () => {
      const { credentialId, userHandle } = command;
      if (typeof credentialId !== "string" || typeof userHandle !== "string" || !/^[\w-]{1,300}$/.test(userHandle)) {
        return undefined;
      }

      const session = await createSessionFromChecksAndChallenges({
        serviceConfig,
        checks: create(ChecksSchema, {
          user: { search: { case: "userId", value: Buffer.from(userHandle, "base64url").toString("utf8") } },
        }),
        challenges: create(RequestChallengesSchema, {
          webAuthN: { domain: rpId, userVerificationRequirement: UserVerificationRequirement.REQUIRED },
        }),
        lifetime: { seconds: BigInt(ENTRY_SECONDS), nanos: 0 } as Duration,
      });

      const options = session.challenges?.webAuthN?.publicKeyCredentialRequestOptions as any;
      const known = options?.publicKey?.allowCredentials?.some(
        (credential: { id: string }) => credential.id === credentialId,
      );
      if (!known) {
        await deleteSession({ serviceConfig, sessionId: session.sessionId, sessionToken: session.sessionToken });
        return undefined;
      }

      const state = sealState(
        { sessionId: session.sessionId, sessionToken: session.sessionToken, bindingId },
        ENTRY_SECONDS,
      );
      return { challenge: options.publicKey.challenge as string, rpId, state };
    },
    () => ({ challenge: randomBytes(32).toString("base64url"), rpId, state: sealState({}, ENTRY_SECONDS) }),
    { ms: START_MS, always: true },
  );
}

/** Second step: the signed challenge. Only now the sign-in exists for the browser. */
export async function finishPasskeyEntry(command: { state: string; assertion: JsonObject; requestId?: string }) {
  const t = await getTranslations("loginname");
  const { serviceConfig } = getServiceConfig(await headers());

  return uniformAnswer(
    "finishPasskeyEntry",
    async () => {
      const { sessionId, sessionToken, bindingId } = openState(command.state) ?? {};
      if (!sessionId || !sessionToken || !bindingId || bindingId !== (await getBindingIdCookie())?.value) {
        return undefined;
      }

      // the lifetime comes from the policy of the user's organization, as for a passkey after the login name
      const started = await getSession({ serviceConfig, sessionId, sessionToken });
      const organization = started.session?.factors?.user?.organizationId;
      const lifetime = (await getLoginSettings({ serviceConfig, organization }))?.multiFactorCheckLifetime;

      const updated = await setSession({
        serviceConfig,
        sessionId,
        sessionToken,
        challenges: undefined,
        checks: create(ChecksSchema, { webAuthN: { credentialAssertionData: command.assertion } }),
        lifetime: lifetime?.seconds ? lifetime : ({ seconds: BigInt(24 * 60 * 60), nanos: 0 } as Duration),
      }).catch(async (error) => {
        // one attempt per challenge
        await deleteSession({ serviceConfig, sessionId, sessionToken }).catch(() => undefined);
        throw error;
      });

      const { session } = await getSession({ serviceConfig, sessionId, sessionToken: updated.sessionToken });
      const user = session?.factors?.user;
      if (!session?.factors?.webAuthN?.verifiedAt || !session.factors.webAuthN.userVerified || !user?.loginName) {
        await deleteSession({ serviceConfig, sessionId, sessionToken: updated.sessionToken });
        return undefined;
      }

      const securitySettings = await getSecuritySettings({ serviceConfig });
      await addSessionToCookie({
        session: {
          id: session.id,
          token: updated.sessionToken,
          loginName: user.loginName,
          organization: user.organizationId,
          creationTs: session.creationDate ? `${timestampMs(session.creationDate)}` : "",
          expirationTs: session.expirationDate ? `${timestampMs(session.expirationDate)}` : "",
          changeTs: session.changeDate ? `${timestampMs(session.changeDate)}` : "",
          ...(command.requestId ? { requestId: command.requestId } : {}),
        },
        iFrameEnabled: !!securitySettings?.embeddedIframe?.enabled,
      });

      return completePasskeyLogin(session, user.organizationId, command.requestId);
    },
    () => ({ error: t("passkeyEntry.failed") }),
  );
}
