// Not a server action module: the caller has verified the passkey on the session.
import "server-only";

import { completeFlowOrGetUrl } from "@/lib/actions/flow";
import { createLogger } from "@/lib/server/logger";
import { getServiceConfig } from "@/lib/server/service-url";
import { checkEmailVerification } from "@/lib/server/verify-helper";
import { getLoginSettings, getUserByID } from "@/lib/server/zitadel";
import { Session } from "@zitadel/proto/zitadel/session/v2/session_pb";
import { getTranslations } from "next-intl/server";
import { headers } from "next/headers";

const logger = createLogger("passkeys");

/** Where the sign-in goes on after the passkey was verified. */
export async function completePasskeyLogin(
  session: { id: string; factors?: Session["factors"] },
  organization?: string,
  requestId?: string,
) {
  const t = await getTranslations("passkey");
  const _headers = await headers();
  const { serviceConfig } = getServiceConfig(_headers);
  const loginSettings = await getLoginSettings({ serviceConfig, organization });

  const userId = session?.factors?.user?.id;
  if (!userId) {
    return { error: t("verify.errors.couldNotFindSession") };
  }

  let userResponse;
  try {
    userResponse = await getUserByID({ serviceConfig, userId });
  } catch (error) {
    logger.error("Error fetching user by ID:", { error });
    return { error: t("verify.errors.couldNotGetUser") };
  }

  if (!userResponse.user) {
    return { error: t("verify.errors.userNotFound") };
  }

  const humanUser = userResponse.user.type.case === "human" ? userResponse.user.type.value : undefined;

  const emailVerificationCheck = await checkEmailVerification(session as any, humanUser, organization, requestId);

  if (emailVerificationCheck?.redirect) {
    return emailVerificationCheck;
  }

  let redirectResult;
  if (requestId && session.id) {
    redirectResult = await completeFlowOrGetUrl(
      {
        sessionId: session.id,
        requestId: requestId,
        organization: organization,
      },
      loginSettings?.defaultRedirectUri,
    );
  } else if (session?.factors?.user?.loginName) {
    redirectResult = await completeFlowOrGetUrl(
      {
        loginName: session.factors.user.loginName,
        organization: organization,
      },
      loginSettings?.defaultRedirectUri,
    );
  }

  // Check if we got a valid redirect result
  if (redirectResult && typeof redirectResult === "object") {
    return redirectResult;
  }

  // Fallback error if we couldn't determine where to redirect
  return { error: t("verify.errors.couldNotDetermineRedirect") };
}
