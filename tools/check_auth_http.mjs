import assert from "node:assert/strict";
const base = "http://localhost:8000";
const origin = "http://localhost:3000";
const jar = new Map();
async function check(path, status, body, xsrf = true) {
  const headers = {
    Accept: "application/json",
    Origin: origin,
    Cookie: [...jar].map(([k, v]) => k + "=" + v).join("; "),
  };
  if (body) headers["Content-Type"] = "application/json";
  if (xsrf && jar.has("XSRF-TOKEN"))
    headers["X-XSRF-TOKEN"] = decodeURIComponent(jar.get("XSRF-TOKEN"));
  const res = await fetch(base + path, {
    method: body ? "POST" : "GET",
    headers,
    body: body ? JSON.stringify(body) : undefined,
  });
  console.log(path, res.status);
  assert.equal(res.status, status);
  assert.equal(res.headers.get("access-control-allow-origin"), origin);
  assert.equal(res.headers.get("access-control-allow-credentials"), "true");
  for (const cookie of res.headers.getSetCookie()) {
    const [key, ...values] = cookie.split(";")[0].split("=");
    jar.set(key, values.join("="));
  }
  await res.text();
}
await check("/sanctum/csrf-cookie", 204);
assert(jar.has("XSRF-TOKEN") && jar.has("school_session"));
await check("/api/login-challenge?portal=staff", 200);
await check("/api/user", 401);
await check("/api/login", 419, {}, false);
await check("/api/login", 422, {});
await check("/api/roles", 401);

const preflight=await fetch(base+'/api/login',{method:'OPTIONS',headers:{Origin:origin,'Access-Control-Request-Method':'POST','Access-Control-Request-Headers':'Content-Type,X-XSRF-TOKEN,X-Requested-With'}})
assert.equal(preflight.status,204)
assert.equal(preflight.headers.get('access-control-allow-origin'),origin)
const redirect=await fetch(origin+'/dashboard',{redirect:'manual',headers:{Cookie:'school_session='+jar.get('school_session')}})
console.log('CORS preflight',preflight.status,'Anonymous cookie dashboard',redirect.status)
assert.equal(redirect.status,307)