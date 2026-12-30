import fs from "node:fs";
import assert from "node:assert/strict";
import os from "node:os";
const read = (p) => fs.readFileSync(p, "utf8").replaceAll("\r", "");
const dir = "backend/database/migrations/";
const files = fs
  .readdirSync(dir)
  .filter(
    (x) => x.endsWith(".php") && !x.endsWith("_link_school_identities.php") && !x.endsWith("_create_student_subject_groups_table.php"),
  )
  .sort();
assert.equal(files.length, 12);
const ddl = files
  .slice(4)
  .flatMap((f) =>
    [...read(dir + f).matchAll(/<<<'SQL'\n([\s\S]*?)\nSQL\);/g)].map(
      (m) => m[1],
    ),
  );
const framework = [
  "users",
  "password_reset_tokens",
  "sessions",
  "cache",
  "cache_locks",
  "jobs",
  "job_batches",
  "failed_jobs",
  "personal_access_tokens",
];
const name = (s) => s.match(/table `(\w+)`/i)[1];
const creates = ddl.slice(0, 196),
  fks = ddl.slice(196);
assert.equal(fks.length, 232);
const names = [...framework, "migrations", ...creates.map(name)];
assert.equal(new Set(names.map((n) => n.toLowerCase())).size, 206);
const normalize = (s) => s.trim().replace(/\s+/g, " ");
if (process.argv[2] === "preview") {
  const out = read(os.tmpdir() + "/smart_school_preview.sql");
  const sql = out
    .split("⇂ ")
    .slice(1)
    .map((s) => normalize(s.split(/\n  \d{4}_/)[0]));
  assert.equal(sql.length, 447);
  assert.deepEqual(
    sql
      .slice(0, 19)
      .filter((s) => /^create table/i.test(s))
      .map(name),
    framework,
  );
  for (const s of sql.slice(0, 19))
    assert(
      /^(create table|alter table `\w+` add (unique|index)) /i.test(s) &&
        framework.includes(name(s)) &&
        !s.includes(";"),
    );
  ddl.forEach((s, i) => {
    if (normalize(s) !== sql[i + 19])
      throw Error("preview mismatch " + i + " " + name(s));
  });
  console.log(
    "Preview matches all 428 legacy statements and 19 framework operations",
  );
}
if (process.argv[2] === "schema") {
  const actual = JSON.parse(
    read(os.tmpdir() + "/smart_school_modern_ddl.json"),
  );
  if(actual.student_subject_groups){
    names.push("student_subject_groups");
    assert.match(actual.student_subject_groups,/UNIQUE KEY .unique_student_group./)
    assert.equal(actual.student_subject_groups.match(/ON DELETE RESTRICT/g)?.length,2)
  }
  assert.deepEqual(Object.keys(actual).sort(), names.sort());
  const diff = [];
  const counts = {
    tables: names.length,
    legacy: 0,
    columns: 0,
    missing: 0,
    pk: 0,
    unique: 0,
    indexes: 0,
    foreign: 0,
    auto: 0,
  };
  function parts(s) {
    const lines = s
      .replace(
        "int UNSIGNED NOT NULL AUTO_INCREMENT",
        "int unsigned NOT NULL AUTO_INCREMENT",
      )
      .replace("VARCHAR(255) NULL DEFAULT NULL", "varchar(255) DEFAULT NULL")
      .split("\n")
      .slice(1)
      .map((x) => normalize(x).replace(/,$/, ""));
    const options = lines.pop().split(" ").sort().join(" ");
    return {
      cols: lines.filter((x) => x.startsWith("`")),
      keys: lines.filter((x) => !x.startsWith("`")).sort(),
      options,
    };
  }
  for (const sql of creates) {
    const n = name(sql),
      expected = parts(sql),
      live = parts(actual[n]);
    // A seeded database may advance a counter. Never accept a lower start.
    if (process.argv.includes("--seeded")) {
      const counter = (o) => Number(o.match(/AUTO_INCREMENT=(\d+)/)?.[1] ?? 1);
      if (counter(live.options) > counter(expected.options)) {
        console.log(n, "next ID", counter(live.options));
        for (const obj of [live, expected])
          obj.options = obj.options.replace(/AUTO_INCREMENT=\d+ /, "");
      }
    }
    counts.legacy++;
    counts.columns += live.cols.length;
    counts.auto += live.cols.filter((x) => x.includes("AUTO_INCREMENT")).length;
    for (const k of live.keys)
      counts[
        k.startsWith("PRIMARY")
          ? "pk"
          : k.startsWith("UNIQUE")
            ? "unique"
            : k.startsWith("CONSTRAINT")
              ? "foreign"
              : "indexes"
      ]++;
    expected.keys.push(
      ...fks.filter((f) => name(f) === n).map((f) => f.split(" ADD ")[1]),
    );
    expected.keys.sort();
    for (const col of expected.cols)
      if (!live.cols.some((c) => c.split(" ")[0] === col.split(" ")[0]))
        counts.missing++;
    for (const key of ["cols", "keys", "options"]) {
      const a = [].concat(expected[key]),
        b = [].concat(live[key]);
      for (let i = 0; i < Math.max(a.length, b.length); i++)
        if (a[i] !== b[i]) diff.push([n, a[i], b[i]]);
    }
  }
  console.log(counts, "Differences", diff.length, diff.slice(0, 5));
  if (diff.length) process.exitCode = 1;
}
