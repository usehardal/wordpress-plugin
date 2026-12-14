#!/usr/bin/env node
// Pull request head branches follow the Hardal Harness rule: feature/dev-1234
// or bug/dev-1234. Dependabot may keep its own branch name. A run that is not
// a pull request has no head ref and passes, including a push to main.

const branch = process.env.HEAD_REF ?? process.env.GITHUB_HEAD_REF ?? "";
const author = process.env.ACTOR ?? process.env.GITHUB_ACTOR ?? "";

if (!branch) {
  process.exit(0);
}

const allowed =
  /^(feature|bug)\/dev-\d+$/.test(branch) ||
  (branch.startsWith("dependabot/") && author === "dependabot[bot]");

if (!allowed) {
  console.log(
    `::error title=Branch name::Branch ${branch} should be named after its Linear issue: feature/dev-1234 or bug/dev-1234.`
  );
  process.exit(1);
}
