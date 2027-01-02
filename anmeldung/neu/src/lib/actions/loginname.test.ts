import { describe, expect, test } from "vitest";
import { sendLoginname } from "./loginname";

describe("sendLoginname", () => {
  test("goes to the password step for every login name, without looking anybody up", async () => {
    for (const loginName of ["anna@schule.example", "zora@schule.example", "abc", ""]) {
      const { redirect } = await sendLoginname({ loginName, requestId: "oidc_1", defaultOrganization: "default" });
      const url = new URL(redirect, "http://x");
      expect(url.pathname).toBe("/password");
      expect(Object.fromEntries(url.searchParams)).toEqual({ loginName, requestId: "oidc_1" });
    }
  });

  test("keeps the organization and suffix of the request", async () => {
    const { redirect } = await sendLoginname({ loginName: "anna", suffix: "schule.example", organization: "org" });
    expect(redirect).toBe("/password?loginName=anna%40schule.example&organization=org");
  });
});
