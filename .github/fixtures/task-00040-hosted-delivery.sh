#!/usr/bin/env bash
# TASK-00040 / PR #95 only. No local entry point, retries, or failure cleanup.
set -Eeuo pipefail
shopt -s inherit_errexit
umask 077
export LC_ALL=C
phase='runner and draft admission'
trap 'printf "HOLD [%s]: command or assertion failed at line %s (exit %s); no automatic retry\n" "$phase" "$LINENO" "$?" >&2' ERR
hold() { printf 'HOLD [%s]: %s\n' "$phase" "$1" >&2; exit 1; }
absent() { [[ ! -e $1 && ! -L $1 ]]; }
sha() { sha256sum < "$1" | cut -d ' ' -f1; }
require_kit() {
    jq -e '. == {tag:"tooling-pilot-a62291d",commit:"a62291dbb24c05e3872fabe30a2364dfaa091096",
      manifest_sha256:"08619fd8e25147dbfa8a1dd6ed2c940096e350bacf1073b9b35f3675b808fcf6"}' >/dev/null
}

repo=johnnickell/project-symfony
url=https://github.com/$repo.git
before=860f09cc76040688d1ad4d103ba960988b396501
subject=${SUBJECT:-}
[[ $# == 1 && ( $1 == preflight || $1 == qualify ) ]] || hold 'expected preflight or qualify'
[[ ${GITHUB_ACTIONS:-}:${RUNNER_ENVIRONMENT:-}:${RUNNER_ARCH:-}:${RUNNER_OS:-}:${ImageOS:-} == true:github-hosted:X64:Linux:ubuntu24 &&
   $(uname -m) == x86_64 && ${GITHUB_RUN_ATTEMPT:-} == 1 ]] || hold 'first attempt on a GitHub-hosted Ubuntu 24.04 x64 VM required'
if systemd-detect-virt --container --quiet || [[ -e /.dockerenv ]] || ! systemctl is-active --quiet docker; then
    hold 'host VM with its own system Docker service required'
fi
[[ ${GITHUB_EVENT_NAME:-}:${GITHUB_REPOSITORY:-} == "pull_request:$repo" && $subject =~ ^[a-f0-9]{40}$ ]] || hold 'exact same-repository PR event required'
jq -e --arg oid "$subject" --arg before "$before" --arg repo "$repo" '
    .action == "synchronize" and .number == 95 and .before == $before and .after == $oid and
    .pull_request.state == "open" and .pull_request.draft == true and
    .pull_request.base.ref == "develop" and .pull_request.base.repo.full_name == $repo and
    .pull_request.head.ref == "feature/task-00040-shared-php-tooling" and
    .pull_request.head.repo.full_name == $repo and .pull_request.head.sha == $oid
' "$GITHUB_EVENT_PATH" >/dev/null 2>&1 || hold 'wrong draft, source, target or literal synchronize event'
clean=$(git status --porcelain)
parents=$(git show -s --format=%P HEAD)
[[ -z $clean && $(git rev-parse HEAD) == "$subject" && $parents == "$before" ]]
changed=$(git diff --no-renames --name-status "$before" "$subject")
[[ $changed == $'M\t.github/fixtures/task-00040-hosted-delivery.sh\nM\t.github/workflows/task-00040-hosted-delivery.yml' ]] ||
    hold 'expected changes only to the two temporary delivery paths'
if [[ $1 == preflight ]]; then
    require_kit 2>/dev/null <<< "${KIT:-}" || hold 'FIGHT_TOOLING_KIT is not the verified exact pilot override'
    printf 'PR #95 first draft synchronize: parent=%s subject=%s, two temporary paths only\n' "$before" "$subject"
    exit 0
fi

# Export the job token only to the real GitHub reads and to the stock command that rechecks them.
token=${GH_TOKEN:?read-only GitHub token required for publication proof}
unset GH_TOKEN
phase='verified native tooling pair'
kit_pair=424595540210daec824d0939d3c287f54387f42fb4bf9dbd0039de304c83e012
provider=cb22cb9120733445cb2a74749ef4a8a067a809d7fd71d92712335420519ef783
archive=4ca44366c128abdde7a1ce8f26dfcde0f6d26e7c1a6f224f02c01dbdc0eeb35f
cli=068e7e9ff91bc26ae1d9f1c37f751e5b27a510e5008f51d9896fa3f52521c03b
caps=runtime,runtime-workflow,ingress,ingress-workflow,retirement,consumer-recheck,configured-mounts,protected-files,dependency-hard-links
jq -e '.source == "override" and .supplier_revision == null' <<< "$TOOLING_SELECTION" >/dev/null
jq -ec '.kit' <<< "$TOOLING_SELECTION" | require_kit
[[ $TOOLING_LAUNCHER:$TOOLING_PAIR == "$FIGHT_TOOLING_LAUNCHER:$FIGHT_TOOLING_PAIR" && -x $TOOLING_LAUNCHER && $TOOLING_PAIR == "$kit_pair" ]]
export FIGHT_TOOLING_STORE=${TOOLING_LAUNCHER%/fight-tooling}
[[ $(realpath -e "$FIGHT_TOOLING_STORE") == "$FIGHT_TOOLING_STORE" && -O $FIGHT_TOOLING_STORE ]]
identity=$("$TOOLING_LAUNCHER" discover "$kit_pair" 1 "$caps")
[[ $(jq -cS . <<< "$identity") == "$(jq -cS . <<< "$TOOLING_IDENTITY")" ]]
jq -e --arg pair "$kit_pair" --arg provider "$provider" --arg archive "$archive" --arg cli "$cli" '
    .pair == $pair and .api == 1 and .platform == "linux-x86_64" and .php == "8.5.13" and
    .provider_sha256 == $provider and .cli_archive_sha256 == $archive and .cli_sha256 == $cli
' <<< "$identity" >/dev/null
printf 'Qualified API 1 Linux x86-64 PHP 8.5.13: pair=%s provider=%s CLI archive=%s binary=%s\n' "$kit_pair" "$provider" "$archive" "$cli"

phase='private VM environment and Docker baseline'
root=$(mktemp -d "${RUNNER_TEMP:?}/symfony-delivery.XXXXXXXX")
[[ $(realpath -e "$root") == "$root" && -O $root && $(stat -c %a "$root") == 700 ]]
mkdir "$root"/{home,config,docker,gh,bin}
export HOME=$root/home XDG_CONFIG_HOME=$root/config DOCKER_CONFIG=$root/docker GH_CONFIG_DIR=$root/gh
export GH_PROMPT_DISABLED=1 GIT_TERMINAL_PROMPT=0
unset DOCKER_CONTEXT DOCKER_TLS_VERIFY DOCKER_CERT_PATH COMPOSE_PROJECT_NAME COMPOSE_FILE FIGHT_INGRESS_SUPPLIER
export DOCKER_HOST=unix:///var/run/docker.sock
sock=$(realpath -e /var/run/docker.sock)
[[ $sock == /run/docker.sock && -S $sock && $(stat -c %u "$sock") == 0 && -r $sock && -w $sock ]]
[[ $(docker context inspect --format '{{.Endpoints.docker.Host}}') == "$DOCKER_HOST" ]]
engine=$(docker info --format '{{.ID}}')
[[ $engine =~ ^[a-zA-Z0-9:-]+$ && $(docker info --format '{{.Name}}') == "$(hostname)" && $(docker info --format '{{.OSType}}') == linux ]]
empty_docker() {
    local containers volumes networks
    containers=$(docker ps -aq)
    volumes=$(docker volume ls -q)
    networks=$(docker network ls --format '{{.Name}}' | sort)
    [[ -z $containers && -z $volumes && $networks == $'bridge\nhost\nnone' ]] || hold 'expected no containers (including stopped), volumes or custom networks'
}
image_inventory() { docker image ls --all --no-trunc --digests --format '{{.ID}} {{.Repository}} {{.Tag}} {{.Digest}}' | sort; }
empty_docker
images_before=$(image_inventory)
printf 'VM Docker baseline: no containers, volumes or custom networks; retain all existing images\n'

phase='pinned Worktrunk hook inspector'
command -v lsof >/dev/null || hold 'stock source consumer guard requires lsof'
wt=worktrunk-x86_64-unknown-linux-musl
curl --disable --fail --silent --show-error --location --proto '=https' --proto-redir '=https' --max-time 60 \
    "https://github.com/max-sixty/worktrunk/releases/download/v0.85.1/$wt.tar.xz" -o "$root/$wt.tar.xz"
[[ $(sha "$root/$wt.tar.xz") == abda9cc2e5f1193d3634def3c4da0bddcfe00c5c223bd79824f3b4122c9b8122 ]]
tar -xOJf "$root/$wt.tar.xz" "$wt/wt" > "$root/bin/wt"
chmod 700 "$root/bin/wt"
export PATH="$root/bin:$PATH"
[[ $(wt --version) == 'wt v0.85.1' ]]

phase='exact disposable primary and historical publication'
published=36f1cb60dd7d58c8267acdcba4b4f38eed8b456b
merge=1e179fb3600c5e106883ffdee4e1be95a1451275
branch=feature/task-00041-php-8514
ref=refs/heads/$branch
pr=https://github.com/$repo/pull/89
main=$root/project-symfony
registry=$root/.worktrees/project-symfony
selected=$registry/source/historical-89
outcome=$root/ordinary-delivery-fixture-outcome.md
live_publication() {
    local proof refs tip
    proof=$(GH_TOKEN="$token" gh pr view "$pr" --json url,state,isDraft,headRefName,headRefOid,baseRefName,mergedAt,mergeCommit,isCrossRepository 2>/dev/null) ||
        hold 'live GitHub PR #89 read failed; no publication authority inferred'
    jq -e --arg pr "$pr" --arg oid "$published" --arg branch "$branch" --arg merge "$merge" '
        .url == $pr and .state == "MERGED" and .isDraft == false and .isCrossRepository == false and
        .headRefName == $branch and .headRefOid == $oid and .baseRefName == "develop" and
        (.mergedAt | type == "string" and length > 0) and .mergeCommit.oid == $merge
    ' <<< "$proof" >/dev/null || hold 'live PR #89 no longer matches the known historical delivery'
    refs=$(git ls-remote --symref origin HEAD refs/heads/develop "$ref")
    tip=$(git rev-parse refs/remotes/origin/develop)
    [[ $refs == "$(printf 'ref: refs/heads/develop\tHEAD\n%s\tHEAD\n%s\trefs/heads/develop' "$tip" "$tip")" ]] ||
        hold 'default develop is not the fetched live tip or the historical remote branch is not absent'
    git merge-base --is-ancestor "$merge" "$tip"
    printf 'Live publication: merged #89 head=%s merge=%s, default develop=%s, exact remote branch absent\n' "$published" "$merge" "$tip"
}

git init -q "$main"
cd "$main"
git remote add origin "$url"
git fetch -q --no-tags origin "$subject" "$published" refs/heads/develop:refs/remotes/origin/develop
git checkout -q --detach "$subject"
[[ $(git rev-parse HEAD) == "$subject" && $(git rev-parse --absolute-git-dir) == "$main/.git" && $(git remote get-url origin) == "$url" ]]
[[ -z $(git status --porcelain) && -z $(git for-each-ref "$ref") ]]
absent "$registry"
live_publication
mkdir -p "$registry/source"
git worktree add -q -b "$branch" "$selected" "$published"
admin=$(git -C "$selected" rev-parse --absolute-git-dir)
[[ $admin == "$main/.git/worktrees/historical-89" && $(git -C "$selected" rev-parse HEAD) == "$published" &&
   $(git -C "$selected" symbolic-ref HEAD) == "$ref" && $(git rev-parse "$ref") == "$published" &&
   -z $(git -C "$selected" status --porcelain --untracked-files=all --ignored) ]]
for tree in "$main" "$selected"; do
    (cd "$tree"; wt hook show pre-remove --format=json) | jq -e 'type == "array" and length == 1 and
        all(.[]; .type == "pre-remove" and .source == "project" and .name == "runtime" and
        .template == "{{ primary_worktree_path }}/bin/down --worktree {{ worktree_path }}")' >/dev/null
    (cd "$tree"; wt hook show post-remove --format=json) | jq -e '. == []' >/dev/null
done

phase='stock configuration of unstarted, unenrolled scope'
./bin/runtime selection --worktree "$selected" | jq -e --arg m "$main" --arg w "$selected" '.main == $m and .checkout == $w' >/dev/null
image=$(./bin/runtime image-name --worktree "$selected" api)
[[ $image =~ ^symfony-[a-f0-9]{12}-api$ ]]
project=${image%-api}
altdigest=$(printf '%s\0%s' "$main" "$selected" | sha256sum)
alternate=fight-wt-${altdigest:0:12}
state=$registry/runtime/$project
altstate=$registry/runtime/$alternate
digest=$(printf '%s' "$selected" | sha256sum)
journal=$main/.runs/handoffs/runtime-retirement/${digest%% *}.json
absent "$state"
absent "$altstate"
absent "$journal"
no_selected_images() {
    local name matching
    for name in "$project" "$alternate"; do
        matching=$(docker image ls --all -q --filter "reference=$name-*")
        [[ -z $matching ]] || hold 'a selected image exists; nothing will be deleted by the fixture'
        matching=$(docker image ls --all -q --filter "label=com.docker.compose.project=$name")
        [[ -z $matching ]] || hold 'an image with selected project ownership exists'
    done
    matching=$(docker image ls --all -q --filter "label=io.fight.checkout=$selected")
    [[ -z $matching ]] || hold 'an image with selected checkout ownership exists'
}
no_selected_images
./bin/runtime docker --worktree "$selected" compose config >/dev/null
jq -e --arg p "$project" --arg w "$selected" --arg b "$branch" --arg s "$state" '
    .project == $p and .path == $w and .branch == $b and .state == $s and (.enrolled != true)
' "$state/locator.json" >/dev/null
[[ -f $state/override.yaml ]]
absent "$altstate"
absent "$journal"
empty_docker
no_selected_images
[[ $(image_inventory) == "$images_before" ]]
printf 'Stock config registered project=%s; alternate=%s unallocated; no application start, storage, or enrollment\n' "$project" "$alternate"
printf '# Ordinary delivery qualification fixture\n\nVerified historical publication: %s\nHistorical head: %s\nHistorical merge: %s\nSymfony candidate: %s\nThe disposable worktree was configured by the stock wrapper without starting services or allocating storage. This record is not acceptance or a new publication.\n' \
    "$pr" "$published" "$merge" "$subject" > "$outcome"
outcome_sha=$(sha "$outcome")

phase='stock ordinary delivery finish'
live_publication
start=$SECONDS
if GH_TOKEN="$token" ./bin/runtime finish --worktree "$selected" --outcome "$outcome" --published-oid "$published" --pr "$pr" > "$root/finish-result"; then
    printf 'Stock delivery finish exit=0 elapsed=%ss\n' "$((SECONDS-start))"
else
    status=$?
    printf 'Stock delivery finish exit=%s elapsed=%ss; stopping at the diagnostic above\n' "$status" "$((SECONDS-start))" >&2
    exit "$status"
fi

phase='exact post-finish outcome and surviving evidence'
# An empty runtime emits one stock progress line before the single terminal JSON object.
jq -eRs --arg p "$project" --arg r "$ref" '
    split("\n") as $lines |
    ($lines | length) == 3 and $lines[2] == "" and
    $lines[0] == "No runtime resources for project \($p); shared images and caches retained" and
    ($lines[1] | fromjson |
        type == "object" and .project == $p and .ref == $r and
        .eligible_closeout == true and .already_absent == false and
        .source_absent == true and .registration_absent == true and .runtime_absent == true and
        .config_absent == true and .branch_outcome == "deleted")
' "$root/finish-result" >/dev/null
for path in "$selected" "$admin" "$state" "$altstate"; do absent "$path"; done
[[ $(git worktree list --porcelain | awk '/^worktree / {print substr($0,10)}') == "$main" ]]
[[ -z $(git for-each-ref "$ref") && $(git rev-parse HEAD) == "$subject" ]]
empty_docker
no_selected_images
[[ $(docker info --format '{{.ID}}') == "$engine" && $(image_inventory) == "$images_before" ]]
[[ -f $journal && ! -L $journal && -O $journal && $(stat -c %a "$journal") == 600 ]]
jq -e --arg pair "$kit_pair" --arg path "$selected" --arg main "$main" --arg oid "$published" \
    --arg ref "$ref" --arg project "$project" --arg state "$state" --arg admin "$admin" --arg pr "$pr" --arg outcome "$outcome" '
    .schema == 1 and .phase == "complete" and .mode == "delivery" and .pair == $pair and .path == $path and
    .main == $main and .oid == $oid and .ref == $ref and .project == $project and .state == $state and
    .admin == $admin and .pr == $pr and .outcome == $outcome and .volumes == []
' "$journal" >/dev/null
[[ -f $outcome && ! -L $outcome && $(sha "$outcome") == "$outcome_sha" ]]
live_publication
printf 'Verified selected Docker, source, registration, Git admin, local ref and runtime/config absent; image inventory unchanged.\n'
printf 'Original complete delivery journal SHA-256=%s; surviving outcome SHA-256=%s\n' "$(sha "$journal")" "$outcome_sha"
printf 'outcome=%s\n' "$outcome" >> "${GITHUB_OUTPUT:?}"
