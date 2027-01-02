"use client";

import { coerceToArrayBuffer, coerceToBase64Url } from "@/helpers/base64";
import { PasskeyEntry as Entry, finishPasskeyEntry, startPasskeyEntry } from "@/lib/actions/passkey-entry";
import { handleServerActionResponse } from "@/lib/client-utils";
import { useSettledAction } from "@/lib/settled-action";
import { JsonObject } from "@zitadel/client";
import { useTranslations } from "next-intl";
import { useRouter } from "next/navigation";
import { useEffect, useRef, useState } from "react";
import { Alert, AlertType } from "./alert";
import { Button, ButtonVariants } from "./button";
import { Spinner } from "./spinner";

const base64 = (value: ArrayBuffer | null) => coerceToBase64Url(new Uint8Array(value ?? new ArrayBuffer(0)), "passkey");

type Pending = { entry: Entry; id: ArrayBuffer };

/**
 * Sign-in with a passkey and no login name. The first prompt lets the person choose a passkey of this
 * device, the second one signs the challenge for it.
 */
export function PasskeyEntry({ requestId }: { requestId?: string }) {
  const t = useTranslations("loginname.passkeyEntry");
  const router = useRouter();
  const runAction = useSettledAction();
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");
  // the second prompt did not open by itself: some browsers want a click for each prompt
  const [pending, setPending] = useState<Pending>();
  const abort = useRef<AbortController | undefined>(undefined);

  useEffect(() => () => abort.current?.abort(), []);

  async function getPasskey(challenge: BufferSource, rpId: string, id?: ArrayBuffer): Promise<any> {
    return navigator.credentials.get({
      publicKey: {
        challenge,
        rpId,
        userVerification: "required",
        allowCredentials: id ? [{ type: "public-key", id }] : [],
      },
      signal: abort.current?.signal,
    });
  }

  async function choose(): Promise<Pending> {
    // not the challenge of the sign-in, and the signature stays here
    const chosen = await getPasskey(crypto.getRandomValues(new Uint8Array(32)), window.location.hostname);
    const entry = await startPasskeyEntry({
      credentialId: base64(chosen.rawId),
      userHandle: base64(chosen.response.userHandle),
    });
    return { entry, id: chosen.rawId };
  }

  async function signIn() {
    setError("");
    if (!window.PublicKeyCredential) {
      setError(t("unsupported"));
      return;
    }

    abort.current = new AbortController();
    setLoading(true);
    let current = pending;
    try {
      const second = !!current;
      current ??= await choose();
      const { entry, id } = current;

      let credential: any;
      try {
        credential = await getPasskey(coerceToArrayBuffer(entry.challenge, "challenge"), entry.rpId, id);
      } catch (error: any) {
        if (!second && error?.name === "NotAllowedError") {
          setPending(current);
          return;
        }
        throw error;
      }

      setPending(undefined);
      const assertion: JsonObject = {
        id: credential.id,
        rawId: base64(credential.rawId),
        type: credential.type,
        response: {
          authenticatorData: base64(credential.response.authenticatorData),
          clientDataJSON: base64(credential.response.clientDataJSON),
          signature: base64(credential.response.signature),
          userHandle: base64(credential.response.userHandle),
        },
      };
      const response = await runAction(() => finishPasskeyEntry({ state: entry.state, assertion, requestId }));
      if (!handleServerActionResponse(response, router, setError)) {
        setError(t("failed"));
      }
    } catch (error: any) {
      setPending(undefined);
      setError(t(error?.name === "NotAllowedError" || error?.name === "AbortError" ? "cancelled" : "failed"));
    } finally {
      setLoading(false);
    }
  }

  return (
    <section className="w-full">
      <p className="ztdl-p mb-4 block">{t("description")}</p>
      {pending && (
        <div className="pb-4" role="status">
          <Alert type={AlertType.INFO}>{t("confirmDescription")}</Alert>
        </div>
      )}
      {error && (
        <div className="pb-4" role="alert" data-testid="passkey-error">
          <Alert>{error}</Alert>
        </div>
      )}
      <Button
        type="button"
        className="w-full justify-center"
        variant={ButtonVariants.Primary}
        disabled={loading}
        onClick={signIn}
        data-testid="passkey-entry-button"
      >
        {loading && <Spinner className="mr-2 h-5 w-5" />}
        {t(pending ? "confirm" : "submit")}
      </Button>
    </section>
  );
}
