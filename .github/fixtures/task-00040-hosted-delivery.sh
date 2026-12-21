#!/usr/bin/env bash
# TASK-00040 / PR #95 only. One expected hold, one stock recovery and one completed repeat.
set -Eeuo pipefail
shopt -s inherit_errexit
umask 077
export LC_ALL=C
phase='runner and draft admission'
# Keep stock output and command failures off the job log. Only explicit witness and diagnostic records use fd 3.
exec 3>&1
trap 'printf "HOLD [%s]: command or assertion failed (exit %s); no automatic retry\n" "$phase" "$?" >&3' ERR
hold() { printf 'HOLD [%s]: %s\n' "$phase" "$1" >&3; exit 1; }
absent() { [[ ! -e $1 && ! -L $1 ]]; }
sha() { sha256sum < "$1" | cut -d ' ' -f1; }
require_kit() {
    jq -e '. == {tag:"tooling-pilot-acccd92",commit:"acccd921c871eff302fa0afadd72c5264aee2aa4",
      manifest_sha256:"079a88d487d5f493a2ad16797104335e4b316207d99ec35201c60568c52525dc"}' >/dev/null
}

repo=johnnickell/project-symfony
url=https://github.com/$repo.git
before=cf4dcfe784cba600181cc4c597616281e6894134
before_tree=dc26237116c30c39152c5ceac84099984c326afa
base=4d15f3fd49b730c485a6f0161f0ac5373995ad0c
subject=${SUBJECT:-}
[[ $# == 1 && ( $1 == preflight || $1 == qualify ) ]] || hold 'expected preflight or qualify'
[[ ${GITHUB_ACTIONS:-}:${RUNNER_ENVIRONMENT:-}:${RUNNER_ARCH:-}:${RUNNER_OS:-}:${ImageOS:-} == true:github-hosted:X64:Linux:ubuntu24 &&
   $(uname -m) == x86_64 && ${GITHUB_RUN_ATTEMPT:-} == 1 ]] || hold 'first attempt on a GitHub-hosted Ubuntu 24.04 x64 VM required'
if systemd-detect-virt --container --quiet || [[ -e /.dockerenv ]] || ! systemctl is-active --quiet docker; then
    hold 'host VM with its own system Docker service required'
fi
[[ ${GITHUB_EVENT_NAME:-}:${GITHUB_REPOSITORY:-} == "pull_request:$repo" && $subject =~ ^[a-f0-9]{40}$ ]] || hold 'exact same-repository PR event required'
jq -e --arg oid "$subject" --arg before "$before" --arg repo "$repo" --arg base "$base" '
    .action == "synchronize" and .number == 95 and .before == $before and .after == $oid and
    .pull_request.state == "open" and .pull_request.draft == true and
    .pull_request.base.ref == "develop" and .pull_request.base.sha == $base and .pull_request.base.repo.full_name == $repo and
    .pull_request.head.ref == "feature/task-00040-shared-php-tooling" and
    .pull_request.head.repo.full_name == $repo and .pull_request.head.sha == $oid
' "$GITHUB_EVENT_PATH" >/dev/null 2>&1 || hold 'wrong draft, source, target or literal synchronize event'
clean=$(git status --porcelain)
parents=$(git show -s --format=%P HEAD)
[[ -z $clean && $(git rev-parse HEAD) == "$subject" && $parents == "$before" &&
   $(git rev-parse "$before^{tree}") == "$before_tree" ]] ||
    hold 'expected the clean literal subject, sole approved parent and exact parent tree'
changed=$(git diff --no-renames --name-status "$before" "$subject")
[[ $changed == $'A\t.github/fixtures/task-00040-hosted-delivery.sh\nA\t.github/workflows/task-00040-hosted-delivery.yml' ]] ||
    hold 'expected changes only to the two temporary delivery paths'
if [[ $1 == preflight ]]; then
    require_kit 2>/dev/null <<< "${KIT:-}" || hold 'job kit is not the verified exact pilot offer'
    printf 'PR #95 first draft synchronize: parent=%s subject=%s, two temporary delivery paths only\n' "$before" "$subject"
    exit 0
fi
exec >/dev/null 2>&1

# Export the job token only to the real GitHub reads and to the stock command that rechecks them.
token=${GH_TOKEN:?read-only GitHub token required for publication proof}
unset GH_TOKEN
phase='verified native tooling pair'
kit_pair=4f4603416e7a7720e17a685ea3a3d71624bb40f80203580312f97ae824c84c14
provider=a937d53b4103bacf0f8e248eb7871f86be55860aa76f6dd659c014924a1075c0
archive=4ca44366c128abdde7a1ce8f26dfcde0f6d26e7c1a6f224f02c01dbdc0eeb35f
cli=068e7e9ff91bc26ae1d9f1c37f751e5b27a510e5008f51d9896fa3f52521c03b
caps=runtime,runtime-workflow,ingress,ingress-workflow,retirement,consumer-recheck,configured-mounts,protected-files,dependency-hard-links,host-readers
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
printf 'Qualified API 1 Linux x86-64 PHP 8.5.13: pair=%s provider=%s CLI archive=%s binary=%s\n' "$kit_pair" "$provider" "$archive" "$cli" >&3

phase='private VM environment and Docker baseline'
root=$(mktemp -d "${RUNNER_TEMP:?}/symfony-delivery.XXXXXXXX")
[[ $(id -u) != 0 && $(realpath -e "$root") == "$root" && -O $root && $(stat -c %a "$root") == 700 ]]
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
printf 'VM Docker baseline: no containers, volumes or custom networks; retain all existing images\n' >&3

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
outcome=$root/stock-settings-recovery-outcome.md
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
    printf 'Live publication: merged #89 head=%s merge=%s, default develop=%s, exact remote branch absent\n' "$published" "$merge" "$tip" >&3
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
printf 'Stock config registered; alternate unallocated; no application start, selected storage, or enrollment\n' >&3
printf '# Stock settings recovery fixture\n\nVerified historical publication: %s\nHistorical head: %s\nHistorical merge: %s\nSymfony candidate: %s\nThe selected checkout was configured without starting services, allocating selected storage, or enrolling. A separate durable Redis witness is not selected. This outcome is not acceptance, a new publication, or enrolled QA.\n' \
    "$pr" "$published" "$merge" "$subject" > "$outcome"
outcome_sha=$(sha "$outcome")

phase='separately owned Redis peer and durable witness'
peer_image=redis:8.2.12-bookworm@sha256:b5f8ef9acac81e0c2fde20f83f69e9c7dc6491f9a8e21c1f7e2cad20605edfa3
peer_name=symfony-sp-e02-${subject:0:12}
peer_volume=$peer_name-data
peer_owner=io.fight.fixture=$peer_name
peer_key=symfony-sp-e02
peer_value=symfony-sp-e02-$subject
docker pull --quiet "$peer_image" > "$root/redis-pull"
peer_image_id=$(docker image inspect --format '{{.Id}}' "$peer_image")
[[ $peer_image_id =~ ^sha256:[a-f0-9]{64}$ && -z $(comm -23 <(printf '%s\n' "$images_before") <(image_inventory)) ]]
[[ $(docker volume create --driver local --label "$peer_owner" "$peer_volume") == "$peer_volume" ]]
peer_id=$(docker run --detach --pull=never --name "$peer_name" --label "$peer_owner" --network none \
    --mount "type=volume,source=$peer_volume,target=/data" \
    --health-cmd 'redis-cli ping' --health-interval 1s --health-timeout 2s --health-retries 5 \
    "$peer_image" redis-server --appendonly yes --appendfsync always --auto-aof-rewrite-percentage 0 --save '')
[[ $peer_id =~ ^[a-f0-9]{64}$ ]]
for ((attempt=0; attempt<20; attempt++)); do
    health=$(docker inspect --type container --format '{{.State.Health.Status}}' "$peer_id")
    [[ $health != unhealthy ]] || hold 'owned Redis became unhealthy'
    if [[ $health == healthy ]]; then break; fi
    sleep 1
done
peer_identity() {
    [[ $(docker info --format '{{.ID}}') == "$engine" && $(docker ps -aq --no-trunc) == "$peer_id" &&
       $(docker volume ls -q) == "$peer_volume" && $(docker network ls --format '{{.Name}}' | sort) == $'bridge\nhost\nnone' ]] ||
        hold 'Docker inventory is not exactly the admitted isolated peer and default networks'
    no_selected_images
    docker inspect --type container "$peer_id" | jq -ceS --arg id "$peer_id" --arg owner "$peer_name" \
        --arg v "$peer_volume" --arg image "$peer_image_id" '
        select(length == 1) | .[0] | select(.Id == $id and .Image == $image and .Name == ("/" + $owner)
          and .Config.Labels["io.fight.fixture"] == $owner and .State.Running and .State.Health.Status == "healthy"
          and .HostConfig.NetworkMode == "none" and (.HostConfig.PortBindings // {}) == {}
          and ([.Mounts[] | [.Type,.Name,.Destination,.RW]] == [["volume",$v,"/data",true]]))
        | {Id,Image,RestartCount,StartedAt:.State.StartedAt,Health:.State.Health.Status,Mounts}'
    docker volume inspect "$peer_volume" | jq -ceS --arg v "$peer_volume" --arg owner "$peer_name" '
        select(length == 1) | .[0] | select(.Name == $v and .Driver == "local" and .Scope == "local"
          and (.Options // {}) == {} and .Labels["io.fight.fixture"] == $owner
          and (.CreatedAt | type == "string" and length > 0)) | {Name,CreatedAt,Mountpoint}'
}
peer_identity > "$root/peer-admitted"
[[ $(docker exec "$peer_id" redis-cli --raw SET "$peer_key" "$peer_value" NX) == OK ]]
[[ $(docker exec "$peer_id" redis-cli --raw WAITAOF 1 0 5000) == $'1\n0' ]]
peer_images=$(image_inventory)
peer_witness() {
    peer_identity > "$root/peer-current"
    cmp -s "$root/peer-admitted" "$root/peer-current"
    [[ $(image_inventory) == "$peer_images" && $(docker exec "$peer_id" redis-cli --raw GET "$peer_key") == "$peer_value" ]]
    docker exec "$peer_id" sh -ec 'cd /data/appendonlydir; grep -aFx -- "$(printf "%s\r" "$1")" ./*.incr.aof' \
        sh "$peer_value" > "$root/peer-aof"
    [[ $(< "$root/peer-aof") == "$peer_value"$'\r' ]]
    printf 'Redis witness unchanged (%s): healthy original container, image, named volume, GET and exact durable AOF value\n' "$1" >&3
}

phase='admit only the selected generated settings directory'
[[ $(realpath -e "$state") == "$state" && -d $state && ! -L $state && -O $state && -r $state && -x $state && -w $state ]]
baseline_mode=$(stat -c %a "$state")
[[ $baseline_mode == 700 ]]
physical_id() { stat -c '%d:%i:%u' -- "$1"; }
state_id=$(physical_id "$state")
source_id=$(physical_id "$selected")
admin_id=$(physical_id "$admin")
registration=$(git worktree list --porcelain)
config_witness() (
    local file digest metadata
    shopt -s dotglob nullglob
    local files=("$state"/*)
    [[ $(realpath -e "$state") == "$state" && ! -L $state && $(physical_id "$state") == "$state_id" &&
       ${#files[@]} == 2 && ${files[0]} == "$state/locator.json" && ${files[1]} == "$state/override.yaml" ]] ||
        hold 'unexpected settings root or files'
    for file in "${files[@]}"; do
        [[ -f $file && ! -L $file && -O $file ]] || hold 'settings file is not an owned ordinary file'
        metadata=$(stat -c '%d:%i:%u:%a:%h' "$file") || exit 1
        digest=$(sha "$file") || exit 1
        printf '%s %s\n' "$metadata" "$digest"
    done
)
config_before=$(config_witness)
check_outcome() { [[ -f $outcome && ! -L $outcome && $(sha "$outcome") == "$outcome_sha" ]]; }
check_journal() {
    [[ -f $journal && ! -L $journal && -O $journal && $(stat -c %a "$journal") == 600 ]]
    jq -e --arg phase "$1" --arg pair "$kit_pair" --arg path "$selected" --arg main "$main" --arg oid "$published" \
        --arg branch "$branch" --arg ref "$ref" --arg project "$project" --arg state "$state" --arg admin "$admin" \
        --arg pr "$pr" --arg outcome "$outcome" --arg engine "$engine" --arg sid "$source_id" --arg cid "$state_id" \
        --slurpfile locator "$root/original-locator" '
        def id: split(":") | {device:(.[0]|tonumber),inode:(.[1]|tonumber)};
        .schema == 1 and .phase == $phase and .mode == "delivery" and .pair == $pair and .path == $path and
        .main == $main and .oid == $oid and .branch == $branch and .ref == $ref and .project == $project and .state == $state and
        .admin == $admin and .pr == $pr and .outcome == $outcome and .volumes == [] and .locator == $locator[0] and
        .source == ($sid|id) and .config == ($cid|id) and .runtime.daemon == $engine and .runtime.resources == []
    ' "$journal" >/dev/null
}
cp "$state/locator.json" "$root/original-locator"
finish_args=(finish --worktree "$selected" --outcome "$outcome" --published-oid "$published" --pr "$pr")

publish_result() {
    local record=$1
    (set -o noclobber; printf '%s\n' "$record" > "${RUNNER_TEMP:?}/stock-reader-reason.txt") || return
    printf 'diagnostic=true\n' >> "${GITHUB_OUTPUT:?}" || return
    printf '%s\n' "$record" >&3
}

reader_result() {
    local file=$1 status=$2 call=$3 line prefix site class target body reason observation remedy
    local fallback="phase=$call site=unrecognized state=unrecognized reason=unrecognized-diagnostic exit=$status"
    local scan_exit='^scan did not establish target visibility \(exit (-1|0|[1-9][0-9]{0,2})\)$'
    # Require one exact line, not a substring, another diagnostic, NUL bytes, or extra output.
    if [[ $status != 1 ]] || ! IFS= read -r -n 4097 line < "$file" ||
       ! cmp -s "$file" <(printf '%s\n' "$line"); then
        printf '%s\n' "$fallback"
        return
    fi
    prefix="Runtime incomplete: Finish incomplete at $selected: "
    case $line in
        "$prefix""Runtime retired; no source or Git changes in this attempt. No further changes to generated config at $state: "*)
            prefix+="Runtime retired; no source or Git changes in this attempt. No further changes to generated config at $state: "
            site=config-before-source class=generated-config target=$state ;;
        "$prefix""Runtime, source and registration absent. No further changes to generated config at $state: "*)
            prefix+="Runtime, source and registration absent. No further changes to generated config at $state: "
            site=config-removal class=generated-config target=$state ;;
        "$prefix""finish retained generated-config "*)
            site=source-boundary-config class=generated-config target=$state ;;
        "$prefix""finish retained source "*)
            site=source-boundary class=source target=$selected ;;
        *) printf '%s\n' "$fallback"; return ;;
    esac
    # Immutable pilot MountGuard::requireIdleHost and Native::process; emit codes, never captured text.
    prefix+="finish retained $class \"$target\" (host readers: "
    if [[ $line == "$prefix"'open; native scan found an active reader, writer or working directory). Clear the reader and retry the same operation.' ]]; then
        observation=open reason=active-reader-writer-or-cwd
    else
        prefix+='unknown; '
        remedy='). Restore target visibility and retry the same operation.'
        if [[ $line != "$prefix"*"$remedy" ]]; then
            printf '%s\n' "$fallback"
            return
        fi
        body=${line#"$prefix"}
        body=${body%"$remedy"}
        observation=unknown
        case $body in
            'cannot inspect the target') reason=target-stat ;;
            'target is not a visible canonical file or directory') reason=target-not-visible-canonical ;;
            'cannot open the target for a visibility check') reason=target-open ;;
            'target identity changed during the scan') reason=target-identity-changed ;;
            'native scan could not confirm the exact target name') reason=scan-target-name ;;
            'native diagnostics could affect target visibility') reason=scan-diagnostics-visibility ;;
            'Incomplete native reader records') reason=scan-incomplete-records ;;
            'Invalid native reader field') reason=scan-invalid-field ;;
            'Invalid native reader process') reason=scan-invalid-process-record ;;
            'Invalid native reader record') reason=scan-invalid-record ;;
            'Cannot start native command: env') reason=scan-launch ;;
            'Native command timed out: env LC_ALL=C lsof') reason=scan-timeout ;;
            'Cannot read captured command output') reason=scan-output-unreadable ;;
            *)
                if [[ $body =~ $scan_exit ]] && (( BASH_REMATCH[1] <= 255 )); then
                    reason=scan-target-visibility-unproved
                else
                    printf '%s\n' "$fallback"
                    return
                fi ;;
        esac
    fi
    printf 'phase=%s site=%s state=%s reason=%s exit=%s\n' "$call" "$site" "$observation" "$reason" "$status"
}

phase='expected stock refusal for unwritable generated settings'
live_publication
peer_witness before-hold
absent "$journal"
chmod -- u-w "$state"
[[ $(stat -c %a "$state") == 500 && -O $state && -r $state && -x $state && ! -w $state ]]
start=$SECONDS
status=0
GH_TOKEN="$token" ./bin/runtime "${finish_args[@]}" > "$root/hold-stdout" 2> "$root/hold-stderr" || status=$?
printf 'Stock settings hold exit=%s elapsed=%ss\n' "$status" "$((SECONDS-start))" >&3
if [[ $status != 1 || $(< "$root/hold-stderr") != "Runtime incomplete: Finish incomplete at $selected: Selected Docker teardown completed; generated config is not writable. Source and Git registration retained: $state" ]]; then
    publish_result "$(reader_result "$root/hold-stderr" "$status" mode-hold)"
    hold 'stock did not report the exact expected settings refusal; no mode restoration or retry'
fi
[[ $(< "$root/hold-stdout") == "No runtime resources for project $project; shared images and caches retained" ]]
check_journal down
cp "$journal" "$root/original-down-journal"
[[ $(git worktree list --porcelain) == "$registration" && $(git rev-parse "$ref") == "$published" &&
   $(git -C "$selected" rev-parse --absolute-git-dir) == "$admin" && $(git -C "$selected" rev-parse HEAD) == "$published" &&
   $(git -C "$selected" symbolic-ref HEAD) == "$ref" && -z $(git -C "$selected" status --porcelain --untracked-files=all --ignored) &&
   $(realpath -e "$selected") == "$selected" && $(physical_id "$selected") == "$source_id" && $(physical_id "$admin") == "$admin_id" ]]
[[ $(config_witness) == "$config_before" && $(stat -c %a "$state") == 500 ]]
absent "$altstate"
check_outcome
peer_witness after-hold
printf 'Expected generated-settings refusal: retained original down intent (%s), source, registration, ref and exact config; selected Docker inventory was already empty\n' "$(sha "$journal")" >&3

phase='restore only the original settings mode and retry without a pair override'
live_publication
[[ $(physical_id "$state") == "$state_id" && $(stat -c %a "$state") == 500 && ! -w $state ]]
chmod -- "$baseline_mode" "$state"
[[ $(stat -c %a "$state") == "$baseline_mode" && -w $state && $(config_witness) == "$config_before" ]]
cmp -s "$journal" "$root/original-down-journal"
unset FIGHT_TOOLING_PAIR
run_finish() {
    local result=$1 call=$2 start=$SECONDS status=0
    GH_TOKEN="$token" ./bin/runtime "${finish_args[@]}" > "$result" 2> "$result.stderr" || status=$?
    printf 'Stock %s exit=%s elapsed=%ss\n' "$call" "$status" "$((SECONDS-start))" >&3
    if [[ $status != 0 || -s $result.stderr ]]; then
        publish_result "$(reader_result "$result.stderr" "$status" "$call")"
        hold 'stock did not finish cleanly; no additional attempt'
    fi
}
run_finish "$root/finish-result" fresh-retry

phase='exact post-recovery outcome and surviving evidence'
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
check_absence() {
    local path
    for path in "$selected" "$admin" "$state" "$altstate"; do absent "$path"; done
    [[ $(git worktree list --porcelain | awk '/^worktree / {print substr($0,10)}') == "$main" ]]
    [[ -z $(git for-each-ref "$ref") && $(git rev-parse HEAD) == "$subject" ]]
    check_outcome
}
check_absence
check_journal complete
jq -e --slurpfile original "$root/original-down-journal" '. == ($original[0] | .phase = "complete")' "$journal" >/dev/null
cp "$journal" "$root/complete-journal"
peer_witness after-retry
live_publication
printf 'Fresh retry: exact source, registration, Git admin, local ref and config absent; saved intent unchanged except phase=complete.\n' >&3

phase='fresh stock repeat from the completed original intent'
run_finish "$root/repeat-result" completed-repeat
jq -es --arg p "$project" --arg r "$ref" 'length == 1 and .[0] == {
    project:$p, ref:$r, eligible_closeout:true, already_absent:true, source_absent:true,
    registration_absent:true, runtime_absent:true, config_absent:true, branch_outcome:"already_absent"
}' "$root/repeat-result" >/dev/null
check_absence
check_journal complete
cmp -s "$journal" "$root/complete-journal"
peer_witness after-repeat
live_publication
printf 'Repeat preserved complete original journal SHA-256=%s and surviving outcome SHA-256=%s; no live selected Docker teardown or enrolled QA.\n' "$(sha "$journal")" "$outcome_sha" >&3
publish_result 'phase=readback site=none state=complete reason=verified exit=0'
