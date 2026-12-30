import fs from "node:fs";
import assert from "node:assert/strict";
const sql = fs
  .readFileSync(
    "smart_school_src/application/controllers/install/database.sql",
    "utf8",
  )
  .replaceAll("\r", "");
const seed = {};
for (const table of [
  "roles",
  "permission_group",
  "permission_category",
  "roles_permissions",
  "permission_student",
  "languages",
  "currencies",
  "sessions",
  "captcha",
]) {
  const chunk = sql.split("INSERT INTO `" + table + "` ");
  assert.equal(chunk.length, 2);
  const [header, rows] = chunk[1].split(/;\n/)[0].split(" VALUES\n");
  const keys = [...header.matchAll(/`(\w+)`/g)].map((m) => m[1]);
  const data = rows.split(",\n").map((line) => {
    const fields = line
      .slice(1, -1)
      .match(/'(?:[^'\\]|\\.|'')*'|NULL|-?\d+(?:\.\d+)?/g);
    assert.equal(fields.length, keys.length, table);
    return Object.fromEntries(
      keys
        .map((key, i) => {
          const v = fields[i];
          return [
            key,
            v === "NULL"
              ? null
              : v.startsWith("'")
                ? v.slice(1, -1).replaceAll("\\'", "'").replaceAll("''", "'")
                : Number(v),
          ];
        })
        .filter(([key]) => !["created_at", "updated_at"].includes(key)),
    );
  });
  assert.equal(new Set(data.map((x) => x.id)).size, data.length);
  console.log(table, data.length);
  seed[table === "sessions" ? "academic_sessions" : table] = data;
}
for (const [t, k, r] of [
  ["roles_permissions", "role_id", "roles"],
  ["roles_permissions", "perm_cat_id", "permission_category"],
  ["permission_category", "perm_group_id", "permission_group"],
  ["permission_student", "group_id", "permission_group"],
]) {
  for (const row of seed[t])
    if (row[k] != null)
      assert(
        seed[r].some((x) => x.id === row[k]),
        t + " " + row.id,
      );
}
console.log(
  seed.permission_category
    .filter((x) =>
      /role|user_log|student_admission|permission/.test(x.short_code),
    )
    .map((x) => x.short_code),
);
fs.writeFileSync(
  "backend/database/seeders/reference.json",
  JSON.stringify(seed, null, 2) + "\n",
);
