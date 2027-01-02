"use server";

export type SendLoginnameCommand = {
  loginName: string;
  requestId?: string;
  organization?: string;
  defaultOrganization?: string;
  suffix?: string;
};

/**
 * The step after the login name. It follows from the request alone: nobody is looked up, and no
 * organization is derived from what was entered. Passkeys and identity providers have their own
 * buttons on the page.
 */
export async function sendLoginname(command: SendLoginnameCommand): Promise<{ redirect: string }> {
  const params = new URLSearchParams({
    loginName: command.suffix ? `${command.loginName}@${command.suffix}` : command.loginName,
  });

  if (command.requestId) {
    params.append("requestId", command.requestId);
  }
  if (command.organization) {
    params.append("organization", command.organization);
  }

  return { redirect: "/password?" + params };
}
