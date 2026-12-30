import assert from "node:assert/strict";
for (const route of [
  "login",
  "forgot-password",
  "reset-password",
  "profile",
  "dashboard",
]) {
  const res = await fetch("http://localhost:3000/" + route, {
    redirect: "manual",
  });
  console.log(route, res.status);
  if (["dashboard", "profile"].includes(route)) {
    assert.equal(res.status, 307);
    assert.equal(
      new URL(res.headers.get("location"), res.url).pathname,
      "/login",
    );
    continue;
  }
  assert.equal(res.status, 200);
  const page = (await res.text()).replace(
    /<script\b[^>]*>[\s\S]*?<\/script>/g,
    "",
  );
  assert.match(page, /width=device-width/);
  assert.match(page, /<button[^>]*type="submit"/);
  assert(
    page.includes(
      {
        login: "Welcome back",
        "forgot-password": "Send reset link",
        "reset-password": "New password",
      }[route],
    ),
  );
  assert(!page.includes("Preview dashboard"));
}
