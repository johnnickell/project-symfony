#!/usr/bin/env bash
# TASK-00040 / PR #95 only. No local entry point or unattended failure cleanup.
set -Eeuo pipefail
shopt -s inherit_errexit
umask 077

remote_before=4eac2a188c68a4a77ce25d9a9c9aea08460ba756
baseline_tree=47c0a4cef2e16e35c5a70dc51c7432a68db87496
supplier_oid=10ede6027cb8bc6f8816d93cf6d2260b0e846b46
kit_pair=372fa65551101730e98f1c11ec1f09d3b1d80a628029cffe8363cb62e3df3169
provider_sha=2fc1af216a2a715b5c6152ff02faf74a0835630d456fdd970194269ad124b65a
cli_archive_sha=4ca44366c128abdde7a1ce8f26dfcde0f6d26e7c1a6f224f02c01dbdc0eeb35f
cli_sha=068e7e9ff91bc26ae1d9f1c37f751e5b27a510e5008f51d9896fa3f52521c03b
pack_oid=c312cac79f8872d5166f18c97ddb1b32ed904557
pack_sha=9ee539b749f173dc03b7551a4d77688f92003aad6f587a546d0cd923b599f975
node_image=node@sha256:55fb5f5a527ea2c5c4a95f963e48ef90aa38c7b346054fdc8ee9957a2b55d205
asset_image=node:24.23.0-bookworm@sha256:9a870218441ce75f25e49dff2ab2a8eefd47004b77da810b4b51986adf4cffcc
caps=runtime,runtime-workflow,ingress,ingress-workflow,retirement,consumer-recheck,configured-mounts,protected-files
zone=local.symfony-pr95.invalid
phase='runner and event admission'
exec 3>&2
hold() { printf 'HOLD [%s]: %s\n' "$phase" "$1" >&3; exit 1; }
trap 'printf "HOLD [%s]: assertion or command failed at line %s (exit %s); no automatic effect replay\n" "$phase" "$LINENO" "$?" >&3' ERR
[[ $# == 1 && ( $1 == preflight || $1 == qualify ) ]] || hold 'expected preflight or qualify'
require_kit() {
    jq -e 'type == "object" and . == {
      tag:"tooling-pilot-0a78c36", commit:"0a78c365db470680716159f25593467c8f371110",
      manifest_sha256:"6ae95a47eca8b21f71d01bc9884d261e887672124f7e98df7c5c5b0f8a25e74e"}' >/dev/null
}
[[ ${GITHUB_ACTIONS:-}:${RUNNER_ENVIRONMENT:-}:${RUNNER_ARCH:-}:${RUNNER_OS:-}:${ImageOS:-} == true:github-hosted:X64:Linux:ubuntu24 && $(uname -m) == x86_64 && ${GITHUB_RUN_ATTEMPT:-} == 1 ]] || hold 'first attempt on the standard GitHub-hosted Ubuntu 24.04 x64 VM required'
if systemd-detect-virt --container --quiet || [[ -e /.dockerenv ]] || ! systemctl is-active --quiet docker; then
    hold 'host VM with its own system Docker service required'
fi
[[ ${GITHUB_EVENT_NAME:-}:${GITHUB_REPOSITORY:-} == pull_request:johnnickell/project-symfony && ${SUBJECT:-} =~ ^[a-f0-9]{40}$ ]] || hold 'exact same-repository PR event required'
jq -e --arg oid "$SUBJECT" --arg before "$remote_before" '
  .action == "synchronize" and .before == $before and .after == $oid and .number == 95
  and .pull_request.state == "open" and .pull_request.draft == true
  and .pull_request.base.ref == "develop" and .pull_request.base.repo.full_name == "johnnickell/project-symfony"
  and .pull_request.head.repo.full_name == "johnnickell/project-symfony"
  and .pull_request.head.ref == "feature/task-00040-shared-php-tooling" and .pull_request.head.sha == $oid' "$GITHUB_EVENT_PATH" >/dev/null 2>&1 || hold 'wrong draft, source, target or literal synchronize event'
clean=$(git status --porcelain)
[[ $SUBJECT != "$remote_before" && $(git rev-parse HEAD) == "$SUBJECT" &&
   $(git show -s --format=%P HEAD) == "$remote_before" && -z $clean ]] || hold 'expected clean literal head directly after the exact event-before commit'
[[ $(git rev-parse "$remote_before^{tree}") == "$baseline_tree" &&
   $(git diff --name-status --no-renames "$remote_before" "$SUBJECT") == $'A\t.github/fixtures/task-00040-hosted-ingress.sh\nA\t.github/workflows/task-00040-hosted-ingress.yml' ]] || hold 'expected only the two temporary paths added to the exact baseline tree'

if [[ $1 == preflight ]]; then
    require_kit 2>/dev/null <<< "${KIT:-}" || hold 'FIGHT_TOOLING_KIT must be the verified exact pilot override'
    printf 'PR #95 draft, exact subject %s, disposable Ubuntu 24.04 x64\n' "$SUBJECT"
    exit 0
fi
phase='private proof directory'
root=$(mktemp -d "${RUNNER_TEMP:?}/symfony-pr95.XXXXXXXX")
[[ $(realpath -e "$root") == "$root" && -O $root && $(stat -c %a "$root") == 700 ]]
mkdir "$root"/{home,config,docker,ca,proof}
p=$root/proof
exec 2> "$p/private-stderr"

phase='verified native tooling pair'
jq -e '.source == "override" and .supplier_revision == null' <<< "$TOOLING_SELECTION" >/dev/null
jq -ec '.kit' <<< "$TOOLING_SELECTION" | require_kit
[[ $TOOLING_LAUNCHER:$TOOLING_PAIR == "$FIGHT_TOOLING_LAUNCHER:$FIGHT_TOOLING_PAIR" && -x $TOOLING_LAUNCHER && $TOOLING_PAIR == "$kit_pair" ]] || hold 'installed pair does not match the exact Linux x86-64 release'
export FIGHT_TOOLING_STORE=${TOOLING_LAUNCHER%/fight-tooling}
[[ $(realpath -e "$FIGHT_TOOLING_STORE") == "$FIGHT_TOOLING_STORE" && -O $FIGHT_TOOLING_STORE ]]
identity=$("$TOOLING_LAUNCHER" discover "$TOOLING_PAIR" 1 "$caps")
[[ $(jq -cS . <<< "$identity") == "$(jq -cS . <<< "$TOOLING_IDENTITY")" ]]
jq -e --arg pair "$kit_pair" --arg provider "$provider_sha" --arg cli_archive "$cli_archive_sha" --arg cli "$cli_sha" '
    .pair == $pair and .api == 1 and .platform == "linux-x86_64" and .php == "8.5.13"
    and .provider_sha256 == $provider and .cli_archive_sha256 == $cli_archive and .cli_sha256 == $cli
' <<< "$identity" >/dev/null || hold 'native provider or CLI identity differs from the release proof'
printf 'Verified native identity: API=1 Linux x86-64 PHP=8.5.13 pair=%s provider=%s CLI archive=%s binary=%s\n' \
    "$kit_pair" "$provider_sha" "$cli_archive_sha" "$cli_sha"

phase='exclusive VM Docker socket and free 80/443'
export HOME=$root/home XDG_CONFIG_HOME=$root/config DOCKER_CONFIG=$root/docker CAROOT=$root/ca
APP_UID=$(id -u); APP_GID=$(id -g)
[[ $APP_UID -gt 0 && $APP_GID -gt 0 ]] || hold 'stock application image needs a non-root fixture writer'
export APP_UID APP_GID
unset DOCKER_CONTEXT DOCKER_TLS_VERIFY DOCKER_CERT_PATH COMPOSE_PROJECT_NAME COMPOSE_FILE
unset FIGHT_INGRESS_SUPPLIER CURL_CA_BUNDLE SSL_CERT_FILE SSL_CERT_DIR
sock=$(realpath -e /var/run/docker.sock)
[[ $sock == /run/docker.sock && -S $sock && $(stat -c %u "$sock") == 0 && -r $sock && -w $sock ]] || hold 'same operator must have access to the root-owned local Docker Unix socket'
socket_gid=$(stat -c %g "$sock")
supplement='[]'
if [[ $socket_gid != "$APP_GID" && " $(id -G) " == *" $socket_gid "* ]]; then
    supplement=$(jq -cn --arg gid "$socket_gid" '[$gid]')
fi
# Match the stock provider's actual context readback, not just docker info.
export DOCKER_HOST=unix:///var/run/docker.sock
endpoint=$(docker context inspect --format '{{.Endpoints.docker.Host}}')
[[ $endpoint == "$DOCKER_HOST" && $(realpath -e "${endpoint#unix://}") == "$sock" ]] || hold 'stock context and local Unix socket disagree'
engine=$(docker info --format '{{.ID}}')
[[ $engine =~ ^[A-Za-z0-9:-]+$ && $(docker info --format '{{.Name}}') == "$(hostname)" && $(docker info --format '{{.OSType}}') == linux ]] || hold 'Docker server is not the host VM daemon'
assert_empty() {
    local ids
    ids=$(docker ps -aq); [[ -z $ids ]] || hold 'foreign Docker containers exist (including stopped)'
    ids=$(docker volume ls -q); [[ -z $ids ]] || hold 'foreign Docker volumes exist'
    ids=$(docker network ls --format '{{.Name}}' | sort)
    [[ $ids == $'bridge\nhost\nnone' ]] || hold 'foreign Docker networks exist (including reserved ingress namespace)'
}
assert_free() {
    local listeners
    listeners=$(ss -H -ltn '( sport = :80 or sport = :443 )')
    [[ -z $listeners ]] || hold 'a TCP listener already owns port 80 or 443'
}
assert_empty
assert_free
printf 'Private local Docker server %s; no containers, volumes, custom networks or 80/443 listeners\n' "$engine"

phase='disposable source, supplier and Git worktree identities'
project=$root/consumer
supplier=$root/supplier
pack=$root/pack
fetch_exact() (
    # Public checkout bytes must be readable by Nginx workers; root remains mode 0700.
    umask 022
    local repo=$1 url=$2 oid=$3
    git init -q "$repo"
    git -C "$repo" fetch -q --no-tags --depth=1 "$url" "$oid"
    git -C "$repo" checkout -q --detach "$oid"
    [[ $(git -C "$repo" rev-parse HEAD) == "$oid" && -z $(git -C "$repo" remote) && ! -e $repo/.git/objects/info/alternates ]]
    [[ $(git -C "$repo" rev-parse --path-format=absolute --git-common-dir) == "$repo/.git" && -z $(git -C "$repo" status --porcelain) ]]
)
fetch_exact "$project" https://github.com/johnnickell/project-symfony.git "$SUBJECT"
fetch_exact "$supplier" https://github.com/johnnickell/fight-agent-os.git "$supplier_oid"
selected=$root/.worktrees/consumer/source/qa-task-00040-$SUBJECT
peer=$root/.worktrees/consumer/source/peer-task-00040
ref=qa/task-00040/$SUBJECT
(umask 022; git -C "$project" worktree add -qb "$ref" "$selected" "$SUBJECT")
(umask 022; git -C "$project" worktree add -qb feature/task-00040-hosted-peer "$peer" "$SUBJECT")
for tree in "$selected" "$peer"; do
    [[ $(git -C "$tree" rev-parse HEAD) == "$SUBJECT" && $(git -C "$tree" rev-parse --path-format=absolute --git-common-dir) == "$project/.git" ]]
    [[ -z $(git -C "$tree" status --porcelain) && $(realpath -e "$tree") == "$tree" ]]
    grep -qx 'id: TASK-00040' "$tree/planning/tasks/00040-TASK.md"
    cp "$tree/.env.example" "$tree/.env"
    mkdir -m 755 "$tree/public/dist"
    FIGHT_INGRESS_SUPPLIER="$supplier" "$project/bin/runtime" selection --worktree "$tree" |
        jq -e --arg tree "$tree" --arg main "$project" '.main == $main and .checkout == $tree' >/dev/null
done

phase='supplier separate CLI and ordinary v1 registry'
(cd "$supplier" && sh scripts/runtime-php --version) > "$p/supplier-php.log" 2>&1 || hold 'exact supplier could not bootstrap its separate stock Linux x64 CLI'
grep -q '^PHP 8\.5\.13 (cli)' "$p/supplier-php.log"
[[ -z $(git -C "$supplier" symbolic-ref -q HEAD || :) && $(git -C "$supplier" rev-parse HEAD) == "$supplier_oid" ]]
supplier_cli=$supplier/.git/fight-runtime-php/$cli_archive_sha
[[ -x $supplier_cli && -O $supplier_cli && ! -L $supplier_cli ]]
printf '%s  %s\n' "$cli_sha" "$supplier_cli" | sha256sum -c --status || hold 'supplier stock Linux CLI hash differs from its pinned artifact'
printf 'Ingress supplier=%s stock CLI=8.5.13 digest=%s\n' "$supplier_oid" "$cli_sha"
export FIGHT_RUNTIME_PHP_PREPARED_ONLY=1
ld=$supplier/bin/local-domain
ingress=$supplier/bin/ingress
ld_help=$("$ld" --help); ingress_help=$("$ingress" --help)
for verb in lookup retirement with-retirement; do [[ $ld_help == *"$verb"* ]] || hold "supplier missing $verb"; done
[[ $ingress_help == *--expect-binding* && $ingress_help == *--bind-ports* ]] || hold 'supplier ingress capability missing'
[[ ! -e $supplier/var/local-ingress && ! -e $XDG_CONFIG_HOME/fight/local-ingress.json ]]
"$ld" initialize > "$p/initialize"
status=$("$ld" status)
registry=$(jq -er 'select(.version == 1 and .availability == "available" and .projects == {}) | .registry_id | select(test("^[0-9a-f-]{36}$"))' <<< "$status")
stats=$supplier/var/local-ingress/hosts.json
[[ -f $stats && -O $stats && ! -L $stats ]]
lookup() { "$ld" lookup --project-root "$project" --worktree "$1" --expect-registry "$registry"; }
read_plan() {
    local plan
    plan=$(jq -er '.plan' "$1")
    [[ $(dirname "$plan") == "$supplier/var/local-ingress/domains/plans" && -f $plan && -O $plan && ! -L $plan ]]
    jq -e --arg p "$project" --arg t "$2" --arg o "$SUBJECT" --arg s "$supplier" --arg z "$zone" \
        '.version == 1 and .owner == $s and .root == $p and .checkout == $t and .head == $o and .namespace == $z' "$plan" >/dev/null
    printf '%s\n' "$plan"
}
"$ld" plan --namespace "$zone" --primary --project-root "$project" > "$p/primary-plan"
jq -e --arg z "$zone" '.previous_host == null and .next_host == $z and .mailpit_enabled == false and .next_tool_urls == []' "$p/primary-plan" >/dev/null
plan=$(read_plan "$p/primary-plan" "$project")
"$ld" apply "$plan" > "$p/primary-apply"
[[ ! -e $plan ]]
declare -A path=([selected]="$selected" [peer]="$peer") host binding compose
for n in selected peer; do
    tree=${path[$n]}
    lookup "$tree" | jq -e '.state == "unbound" and .binding == null' >/dev/null
    "$ld" plan --project-root "$project" --worktree "$tree" --task TASK-00040 > "$p/$n-plan"
    plan=$(read_plan "$p/$n-plan" "$tree")
    binding[$n]=$(jq -er '.desired.id | select(test("^[0-9a-f-]{36}$"))' "$plan")
    digest=$(printf '%s' "${binding[$n]}" | sha256sum)
    host[$n]=task-00040-${digest:0:10}.$zone
    digest=$(printf '%s\0%s' "$project" "$tree" | sha256sum)
    compose[$n]=fight-wt-${digest:0:12}
    jq -e --arg h "${host[$n]}" '.previous_host == null and .next_host == $h and .mailpit_enabled == false and .next_tool_urls == []' "$p/$n-plan" >/dev/null
    "$ld" apply "$plan" > "$p/$n-apply"
    [[ ! -e $plan ]]
    lookup "$tree" > "$p/$n-binding"
    jq -e --arg r "$registry" --arg h "${host[$n]}" --arg i "${binding[$n]}" --arg c "${compose[$n]}" \
        '.registry_id == $r and .state == "bound" and .binding == {id:$i,host:$h,task:"TASK-00040",compose_project:$c,named_app:null,mailpit:null,tools:[]}' "$p/$n-binding" >/dev/null
    printf '%s binding=%s host=%s project=%s\n' "$n" "${binding[$n]}" "${host[$n]}" "${compose[$n]}"
done
[[ ${host[selected]} != "${host[peer]}" && ${compose[selected]} != "${compose[peer]}" ]]
"$ld" status --expect-registry "$registry" | jq -e --arg p "$project" --arg z "$zone" \
    '.version == 1 and (.projects|keys) == [$p] and .projects[$p].namespace == $z and (.projects[$p].bindings|length) == 3' >/dev/null
printf 'Isolated ordinary registry v1 UUID=%s\n' "$registry"

phase='private default trust and exact loopback resolution'
command -v mkcert >/dev/null || {
    sudo -n apt-get -qq update > "$p/apt.log" 2>&1 && sudo -n apt-get -qq install --no-install-recommends -y mkcert >> "$p/apt.log" 2>&1
} || hold 'VM cannot install mkcert from Ubuntu packages'
[[ $(mkcert -CAROOT) == "$CAROOT" ]]
# Create the new CA in private CAROOT; add only its public certificate to this VM.
mkcert -cert-file "$root/bootstrap.pem" -key-file "$root/bootstrap.key" "$zone" > "$p/ca-init.log" 2>&1
trust=/usr/local/share/ca-certificates/symfony-pr95-fixture.crt
[[ ! -e $trust && ! -L $trust && -f $CAROOT/rootCA.pem && -f $CAROOT/rootCA-key.pem ]]
sudo -n install -m 644 "$CAROOT/rootCA.pem" "$trust"
sudo -n update-ca-certificates > "$p/trust.log" 2>&1
openssl verify "$trust" >/dev/null || hold 'stock default trust did not load the fixture CA'
unknown=unknown.$zone
for h in "$zone" "${host[selected]}" "${host[peer]}" "$unknown"; do
    status=0
    getent ahosts "$h" > "$p/dns-existing" || status=$?
    [[ $status == 2 && ! -s $p/dns-existing ]] || hold "fixture name already resolves or resolver is unavailable: $h"
done
cp /etc/hosts "$p/hosts-before"
printf '127.0.0.1 %s %s %s %s # TASK-00040 PR95 isolated fixture\n' "$zone" "${host[selected]}" "${host[peer]}" "$unknown" > "$p/hosts-entry"
cp "$p/hosts-before" "$p/hosts-expected"
tee -a "$p/hosts-expected" < "$p/hosts-entry" >/dev/null
cmp -s /etc/hosts "$p/hosts-before" || hold 'hosts changed before fixture enrollment'
sudo -n tee -a /etc/hosts < "$p/hosts-entry" >/dev/null
cmp -s /etc/hosts "$p/hosts-expected" || hold 'fixture hosts write did not match the expected bytes'
for h in "$zone" "${host[selected]}" "${host[peer]}" "$unknown"; do
    [[ $(getent ahosts "$h" | cut -d ' ' -f1 | sort -u) == 127.0.0.1 ]] || hold "stock resolver did not return only loopback for $h"
done

phase='owned independent front door configured for loopback only'
[[ $(docker info --format '{{.ID}}') == "$engine" ]]
assert_empty
assert_free
"$ingress" setup --front-door independent > "$p/ingress-setup" 2>&1 || hold 'stock independent ingress setup refused'
model=$supplier/var/local-ingress/compose.json
state=$supplier/var/local-ingress
jq -e --arg s "$supplier" --arg d "$state" --arg uidgid "$APP_UID:$APP_GID" \
    --arg socket "${endpoint#unix://}" --argjson groups "$supplement" '
    def mount($src; $dest; $ro): {type:"bind", source:$src, target:$dest, read_only:$ro, bind:{create_host_path:false}};
    ."x-fight-owner" == $s and ."x-fight-front-door" == "independent" and ."x-fight-https-port" == 443
    and .networks == {ingress:{external:true,name:"fight-local-ingress"}}
    and (.services | keys) == ["docker-gen","nginx"]
    and all(.services[]; .user == $uidgid and .read_only and .cap_drop == ["ALL"]
      and ((has("cap_add") or .privileged) | not) and .security_opt == ["no-new-privileges:true"]
      and .labels == {"io.fight.ingress.owner":$s} and (.image | test("@sha256:[a-f0-9]{64}$")))
    and (.services.nginx | (has("group_add") | not) and .sysctls == {"net.ipv4.ip_unprivileged_port_start":80}
      and .ports == ["127.0.0.1:80:80","127.0.0.1:443:443"] and .networks == ["ingress"]
      and .volumes == [mount($d+"/nginx.conf"; "/etc/nginx/nginx.conf"; true), mount($d+"/routes"; "/etc/nginx/routes"; true),
        mount($d+"/certs"; "/etc/nginx/certs"; true), mount($d+"/proxy-headers.conf"; "/etc/nginx/proxy-headers.conf"; true)])
    and (.services["docker-gen"] | (.group_add // []) == $groups and .network_mode == "none" and (has("ports") | not)
      and .volumes == [mount($socket; "/tmp/docker.sock"; true), mount($d+"/routes.tmpl"; "/etc/docker-gen/routes.tmpl"; true),
        mount($d; "/run/fight-ingress"; true), mount($d+"/routes"; "/etc/nginx/routes"; false),
        mount($d+"/certs"; "/etc/nginx/certs"; true)])
' "$model" >/dev/null || hold 'stock model violates loopback, private mount or generator-only socket admission'
bridge=$(docker network inspect fight-local-ingress --format '{{.ID}} {{index .Labels "io.fight.ingress.owner"}}')
[[ ${bridge#* } == "$supplier" && -z $(docker ps -aq) ]]
"$ingress" certificate --certificate-action setup --consumer-root "$project" > "$p/leaf-setup" 2>&1 || hold 'stock leaf setup refused'
leaf=$supplier/var/local-ingress/certs/$zone/localhost.pem
cmp -s "$CAROOT/rootCA.pem" "$supplier/var/local-ingress/certs/rootCA.pem"
for h in "$zone" "${host[selected]}" "${host[peer]}" "$unknown"; do
    openssl verify -verify_hostname "$h" "$leaf" >/dev/null || hold "fixture leaf not trusted for $h"
done
leaf_digest=$(sha256sum < "$leaf")
leaf_der_digest=$(openssl x509 -in "$leaf" -outform DER | sha256sum)
phase='stock non-root access to private supplier mounts before startup'
for file in "$state/"{compose.json,nginx.conf,proxy-headers.conf,routes.tmpl,routes/routes.conf} "${leaf%/*}/localhost-key.pem"; do
    [[ -f $file && ! -L $file && -O $file && $(stat -c %a "$file") == 600 ]] || hold 'supplier private file is not a regular owner-only file'
done
# Use the generated model without publishing ports or starting dependencies. These
# short reads do not start the front door, run the generator, or send a Docker command.
probe_mounts() {
    local service=$1
    shift
    (cd "$supplier" && docker compose --project-directory "$state" --project-name fight-local-ingress \
        --env-file /dev/null --file "$model" run --no-deps --rm -T --entrypoint /bin/sh "$service" "$@")
}
status=0
probe_mounts nginx -ec '
    test "$(id -u):$(id -g)" = "$1" && test ! -e /tmp/docker.sock && test ! -e /var/run/docker.sock || exit 40
    for file in /etc/nginx/nginx.conf /etc/nginx/proxy-headers.conf /etc/nginx/routes/routes.conf; do
        (: < "$file") || exit 41
    done
    (: < "$2/localhost.pem") && (: < "$2/localhost-key.pem") || exit 42
    nginx -t || exit 43
' sh "$APP_UID:$APP_GID" "/etc/nginx/certs/$zone" > "$p/nginx-access" 2>&1 || status=$?
case $status in
    0) ;;
    40) hold 'stock Nginx has the wrong operator identity or an unexpected Docker socket';;
    41) hold 'stock Nginx cannot open the private config and route binds';;
    42) hold 'stock Nginx cannot open the actual fixture leaf and key';;
    43) hold 'stock Nginx rejected the mounted configuration in its pre-start syntax test';;
    *) hold "stock Nginx no-listener read probe could not run (exit $status)";;
esac
status=0
probe_mounts docker-gen -ec '
    test "$(id -u):$(id -g)" = "$1" || exit 40
    (: < /etc/docker-gen/routes.tmpl) && (: < /run/fight-ingress/hosts.json) &&
        (: < "$2/localhost.pem") && test -w /etc/nginx/routes || exit 41
    test -S /tmp/docker.sock && test -r /tmp/docker.sock && test -w /tmp/docker.sock || exit 42
' sh "$APP_UID:$APP_GID" "/etc/nginx/certs/$zone" > "$p/generator-access" 2>&1 || status=$?
case $status in
    0) ;;
    40) hold 'stock generator does not run as the regular operator';;
    41) hold 'stock generator cannot read its private fixture inputs or write its route directory';;
    42) hold 'stock generator cannot access its local socket with the modeled group';;
    *) hold "stock generator no-listener access probe could not run (exit $status)";;
esac
[[ -z $(docker ps -aq) && $(docker info --format '{{.ID}}') == "$engine" ]] || hold 'unexpected resource after no-listener probes'
assert_free
printf 'Stock non-root Nginx and generator qualified private binds, generator-only socket group and no new listeners\n'
phase='stock finish-qa prerequisites'
if compgen -e | grep '^GIT_' > "$p/finish-git-environment"; then
    hold 'stock finish-qa forbids inherited Git overrides; no variables changed'
fi
command -v lsof >/dev/null || hold 'stock source consumer guard requires lsof'
mkdir "$root/bin"
wt_archive=worktrunk-x86_64-unknown-linux-musl.tar.xz
curl --disable --fail --silent --show-error --location --proto '=https' --proto-redir '=https' --max-time 60 \
    "https://github.com/max-sixty/worktrunk/releases/download/v0.85.1/$wt_archive" -o "$root/$wt_archive" || hold 'pinned Worktrunk release asset unavailable'
printf '%s  %s\n' abda9cc2e5f1193d3634def3c4da0bddcfe00c5c223bd79824f3b4122c9b8122 "$root/$wt_archive" | sha256sum -c --status
# Only extract the checked binary, into this VM's fixture PATH.
tar -xOJf "$root/$wt_archive" worktrunk-x86_64-unknown-linux-musl/wt > "$root/bin/wt"
chmod 700 "$root/bin/wt"
export PATH="$root/bin:$PATH"
[[ $(wt --version) == 'wt v0.85.1' ]]
for tree in "$project" "$selected"; do
    (cd "$tree" && wt hook show pre-remove --format=json) | jq -e 'length == 1 and
        all(.[]; .type == "pre-remove" and .source == "project" and .name == "runtime" and
        .template == "{{ primary_worktree_path }}/bin/down --worktree {{ worktree_path }}")' >/dev/null
    (cd "$tree" && wt hook show post-remove --format=json) | jq -e '. == []' >/dev/null
done

phase='exact approved React archive, before any ingress or app startup'
# Only the approved byte digest may enter Symfony. A mismatch is a prerequisite hold.
fetch_exact "$pack" https://github.com/johnnickell/fight-agent-os.git "$pack_oid"
mkdir "$pack/pack-input" "$pack/out"
# The retained supplier tar entries are mode 0600. Reproduce the supplier's
# git-archive metadata and private build/staging modes, not the checkout modes.
git -C "$pack" -c tar.umask=0077 archive "$pack_oid" packages/react/{package.json,LICENSE,README.md} |
    tar -xf - -C "$pack/pack-input" --strip-components=2
pack_status=0
docker run --rm --platform linux/amd64 --user "$APP_UID:$APP_GID" --cap-drop ALL --security-opt no-new-privileges:true \
    --env HOME=/tmp --env CI=1 --env TZ=UTC --env npm_config_update_notifier=false \
    --mount "type=bind,src=$pack,dst=/src" --workdir /src/client "$node_image" sh -eu -c '
        umask 077
        test "$(node --version):$(npm --version)" = v24.22.1:11.19.1 || exit 40
        npm ci --no-audit --no-fund || exit 41
        npm run package-build || exit 42
        cp -R ../packages/react/dist ../pack-input/dist
        npm pack ../pack-input --offline --ignore-scripts --pack-destination ../out || exit 43
    ' > "$p/pack.log" 2>&1 || pack_status=$?
case $pack_status in
    0) ;;
    40) hold 'pinned React build image did not supply Node 24.22.1 and npm 11.19.1';;
    41) hold 'public locked React build dependencies unavailable; need the exact retained React archive';;
    42|43) hold "owning React build or pack failed (exit $pack_status); need the exact retained React archive";;
    *) hold "pinned React build container did not complete (exit $pack_status)";;
esac
artifact=$pack/out/fight-react-0.1.0.tgz
[[ -f $artifact && ! -L $artifact ]] || hold 'owning packaging did not produce the expected archive'
actual=$(sha256sum < "$artifact"); actual=${actual%% *}
[[ $actual == "$pack_sha" ]] || hold "React archive SHA-256 $actual differs from the approved $pack_sha; supply the exact retained bytes"
for tree in "$selected" "$peer"; do
    install -D -m 600 "$artifact" "$tree/var/cache/account-pack/fight-react-0.1.0.tgz"
done
printf 'Approved React archive: source=%s sha256=%s\n' "$pack_oid" "$pack_sha"

phase='verify stock assets image and locked public esbuild postinstall provenance'
grep -Fxq "    image: $asset_image" "$selected/compose.yaml"
printf 'Stock Compose assets image: %s\n' "$asset_image"
esbuild_version=0.28.2
for package in esbuild @esbuild/linux-x64; do
    case $package in
        esbuild) sri=HKVLS8dvII+xoKW9kmqxbRKrnWEXfJJr/FZhhJmiqIB0e053QNYFqOBouTMO/k5sID4MvCiUCvv8b9M4h32wIA==; member=install.js ;;
        *) sri=4xTZr1FUmSoQW4XIWmit3tzQrUTZM+N3P0XV8xROKYF50XfI7xeO90+1bZvNwxIufQ9hDQVRJH5YhgPVF8A/HQ==; member=bin/esbuild ;;
    esac
    url="https://registry.npmjs.org/$package/-/${package##*/}-$esbuild_version.tgz"
    jq -e --arg key "node_modules/$package" --arg version "$esbuild_version" --arg url "$url" --arg sri "sha512-$sri" '
        .packages[$key] | .version == $version and .resolved == $url and .integrity == $sri
    ' "$selected/client/package-lock.json" >/dev/null
    curl --disable -fsSL --proto '=https' --proto-redir '=https' --max-time 60 "$url" -o "$p/${package##*/}.tgz"
    [[ $(openssl dgst -sha512 -binary "$p/${package##*/}.tgz" | openssl base64 -A) == "$sri" ]]
    tar -xOzf "$p/${package##*/}.tgz" "package/$member" > "$p/${package##*/}.verified"
done
install_sha=$(sha256sum < "$p/esbuild.verified"); install_sha=${install_sha%% *}
binary_sha=$(sha256sum < "$p/linux-x64.verified"); binary_sha=${binary_sha%% *}
[[ $install_sha == 612294e278914443bdcf81cb17f54afec34dbdd2ebd999a6ee187912320cc315 ]]
printf '%s\n' "Lock-integrity verified esbuild and @esbuild/linux-x64 $esbuild_version: install.js=$install_sha binary=$binary_sha" \
    'Verified install.js: checkAndPreparePackage resolves @esbuild/linux-x64/bin/esbuild on Linux x64; maybeOptimizePackage calls fs2.linkSync(binPath, tempPath), where tempPath is esbuild/bin-esbuild, then renameSync(tempPath, toPath), where toPath is esbuild/bin/esbuild.' \
    'Installer source plus observed filesystem transition can establish consistent provenance, not a measured syscall/PID.'

# The observer only reads the selected disposable tree. The unchanged managed guard
# still decides qualification, independently of the evidence about link topology.
cat > "$p/source-readback.php" <<'PHP'
<?php
use SymfonyStarter\Runtime\{Checkout, Native, SourceProtection};

[, $main, $source, $stage, $version, $installHash, $binaryHash] = $argv;
foreach (['Checkout', 'Native', 'SourceProtection'] as $class) {
    require $main.'/scripts/Runtime/'.$class.'.php';
}
function metadata(string $path): ?array {
    clearstatcache(true, $path);
    $stat = @lstat($path);
    if ($stat === false) {
        return null;
    }
    $type = match ($stat['mode'] & 0170000) {
        0040000 => 'directory', 0100000 => 'regular', 0120000 => 'symlink', default => 'special',
    };
    return ['type' => $type] + array_intersect_key($stat, array_flip(['dev', 'ino', 'nlink', 'uid', 'gid', 'ctime']));
}
function physicalEntry(string $root, string $relative, int $device): array {
    if ($relative === '.') {
        $info = metadata($root);
        return $info === null ? ['presence' => 'unknown'] : ['presence' => 'present'] + $info;
    }
    $directory = $root;
    $parts = explode('/', $relative);
    foreach ($parts as $index => $part) {
        $entry = $directory.'/'.$part;
        $info = metadata($entry);
        if ($info === null) {
            $names = @scandir($directory, SCANDIR_SORT_NONE);
            return ['presence' => is_array($names) && !in_array($part, $names, true) ? 'absent' : 'unknown'];
        }
        if ($index === count($parts) - 1) {
            return ['presence' => 'present'] + $info;
        }
        if ($info['type'] !== 'directory' || $info['dev'] !== $device) {
            break;
        }
        $directory = $entry;
    }
    return ['presence' => 'unknown'];
}
function inodeKey(array $info): ?string {
    return isset($info['ino']) && $info['type'] !== 'directory' ? $info['dev'].':'.$info['ino'] : null;
}

$targets = ['client/node_modules/esbuild/bin/esbuild', 'client/node_modules/@esbuild/linux-x64/bin/esbuild'];
$classes = [
    'Mounted path retained' => 'mounted-path',
    'Unqualified source directory' => 'source-directory',
    'Nested Git work retained' => 'nested-git',
    'Source entry changed or has a foreign owner or filesystem' => 'entry-identity',
    'Special or hard-linked source entry retained' => 'entry-kind-or-links',
    'Cannot inspect source directory' => 'directory-read',
    'Mount inventory unavailable' => 'mount-inventory',
    'Unqualified mount inventory' => 'mount-inventory',
];
$guard = $stage === 'before-start' || $stage === 'before-finish';
$result = ['stage' => $stage, 'guard' => $guard ? 'qualified' : 'not-run'];
$root = null;
$physical = false;
try {
    $root = SourceProtection::deliveryRoot($source) ?? throw new RuntimeException('Source missing');
    SourceProtection::deliveryMounts($source, $main, dirname(Checkout::siblingRoot($main)));
    $physical = true;
    if ($guard) {
        SourceProtection::deliveryTree($source, $root['device']);
    }
} catch (RuntimeException $error) {
    [$message, $entry] = array_pad(explode(': ', $error->getMessage(), 2), 2, '');
    $result['guard'] = $classes[$message] ?? 'unclassified';
    if (isset($classes[$message]) && ($entry === $source || str_starts_with($entry, $source.'/'))) {
        $result['rejected'] = $entry === $source ? '.' : substr($entry, strlen($source) + 1);
        $targets[] = $result['rejected'];
    }
}
if ($stage !== 'before-start' || isset($result['rejected'])) {
    $device = $root['device'] ?? -1;
    $read = static fn (string $path): array => $physical ? physicalEntry($source, $path, $device) : ['presence' => 'unknown'];
    $wanted = [];
    foreach (array_unique($targets) as $path) {
        $info = $result['entries'][$path] = $read($path);
        if (($key = inodeKey($info)) !== null && $info['dev'] === $device) {
            $wanted[$key] = [];
        }
    }
    $walk = static function (string $dir) use (&$walk, &$wanted, $source, $device): bool {
        $names = @scandir($source.'/'.$dir, SCANDIR_SORT_NONE);
        if ($names === false) {
            return false;
        }
        $complete = true;
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir === '' ? $name : $dir.'/'.$name;
            $info = metadata($source.'/'.$path);
            if ($info === null) {
                $complete = false;
            } elseif ($info['dev'] === $device) {
                if ($info['type'] === 'directory') {
                    $complete = $walk($path) && $complete;
                } elseif (isset($wanted[$key = inodeKey($info)])) {
                    $wanted[$key][$path] = $info;
                }
            }
        }
        return $complete;
    };
    $complete = $physical && ($wanted === [] || $walk(''));
    $rootAfter = $physical ? metadata($source) : null;
    $complete = $complete && ($rootAfter['dev'] ?? null) === $device && ($rootAfter['ino'] ?? null) === $root['inode'];
    foreach ($result['entries'] as $path => &$info) {
        $key = inodeKey($info);
        $matches = $key === null ? [] : ($wanted[$key] ?? []);
        ksort($matches);
        $stable = $info === $read($path) && isset($matches[$path]);
        foreach ($matches as $name => $seen) {
            $stable = $seen === array_diff_key($info, ['presence' => true]) && $seen === metadata($source.'/'.$name) && $stable;
        }
        $info['inTreeNames'] = count($matches);
        $info['inTreeEntries'] = $matches;
        $info['linkAccounting'] = $key === null && $info['presence'] !== 'unknown' ? 'not-applicable'
            : ($complete && $stable && count($matches) === $info['nlink'] ? 'all-links-in-tree' : 'uncertain');
    }
    unset($info);
    $left = inodeKey($result['entries'][$targets[0]]);
    $right = inodeKey($result['entries'][$targets[1]]);
    $result['pairedIdentity'] = $left === null || $right === null ? 'unavailable' : ($left === $right ? 'same' : 'different');
    $result['scan'] = !$complete ? 'incomplete' : ($wanted === [] ? 'no-same-device-target-inodes' : 'complete');
    if ($stage !== 'before-install' && $stage !== 'before-start') {
        $matchesHash = static fn (string $path, string $hash): bool => ($read($path)['type'] ?? '') === 'regular'
            && ($read($path)['dev'] ?? null) === $device && @hash_file('sha256', $source.'/'.$path) === $hash;
        foreach (['esbuild', '@esbuild/linux-x64'] as $package) {
            $file = 'client/node_modules/'.$package.'/package.json';
            $info = $read($file);
            $data = ($info['type'] ?? '') === 'regular' && $info['dev'] === $device
                ? json_decode((string) @file_get_contents($source.'/'.$file), true) : [];
            $result['provenance'][$package.' lock version'] = ($data['version'] ?? null) === $version;
            if ($package === 'esbuild') {
                $result['provenance']['postinstall node install.js'] = ($data['scripts']['postinstall'] ?? null) === 'node install.js';
            }
        }
        $result['provenance']['install.js matches verified archive'] = $matchesHash('client/node_modules/esbuild/install.js', $installHash);
        $result['provenance']['platform binary matches verified archive'] = $matchesHash($targets[1], $binaryHash);
    }
}
echo json_encode($result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES), "\n";
PHP

# Observe only the exact two Compose calls made inside the selected stock up.
# The real CLI receives its original argv, PATH and env; no changes to Compose,
# the asset container, npm scripts, dependency files or owning checkout source.
phase='selected checkout stock startup observation admission'
mkdir "$p/observe"
real_docker=$(type -P docker)
[[ $real_docker == /* && -x $real_docker && -x /usr/bin/perl ]]
selected_state=$root/.worktrees/consumer/runtime/${compose[selected]}
jq -n --args '$ARGS.positional' "$real_docker" "$PATH" "$selected" "${compose[selected]}" \
    "$TOOLING_LAUNCHER" run "$TOOLING_PAIR" 1 "$caps" "$p/source-readback.php" "$project" "$selected" \
    "$esbuild_version" "$install_sha" "$binary_sha" "$selected_state/override.yaml" > "$p/observe/config.json"
cat > "$p/observe/docker" <<'PERL'
#!/usr/bin/perl
use strict;
use warnings;
use Cwd qw(getcwd);
use FindBin qw($Bin);
use JSON::PP qw(decode_json encode_json);
use POSIX qw(_exit);
open my $config, '<', "$Bin/config.json" or die 'observer configuration unavailable';
my ($docker, $path, $source, $project, $launcher, @config) = @{decode_json(do { local $/; <$config> })};
close $config;
my $override = pop @config;
my @proof = splice @config, -3;
my $original_path = $ENV{PATH} =~ s/^\Q$Bin\E://r;
$ENV{PATH} = $original_path;
my @prefix = ('compose', '--project-directory', $source, '--project-name', $project,
    '--env-file', "$source/.env", '--file', "$source/compose.yaml", '--file', $override, 'run', '--rm', '--no-deps', '-T', 'assets');
my @install = (@prefix, 'sh', '-ec', 'node verify-pack.mjs && npm ci --cache ../var/cache/npm');
my @build = (@prefix, 'npm', 'run', 'build');
my $install = encode_json(\@ARGV) eq encode_json(\@install);
my $build = encode_json(\@ARGV) eq encode_json(\@build);
unless (($install || $build) && $original_path eq $path && getcwd() eq $source
    && ($ENV{FIGHT_CHECKOUT} // '') eq $source && ($ENV{FIGHT_PROJECT} // '') eq $project) {
    exec {$docker} 'docker', @ARGV or exit 127;
}

sub snapshot {
    my ($stage) = @_;
    my $pid = fork();
    return unless defined $pid;
    if ($pid == 0) {
        open STDOUT, '>', "$Bin/$stage.json" or _exit(1);
        open STDERR, '>', '/dev/null' or _exit(1);
        exec {$launcher} $launcher, @config, $stage, @proof or _exit(1);
    }
    waitpid($pid, 0);
}
snapshot('before-install') if $install;
my $status = system {$docker} 'docker', @ARGV;
snapshot($install ? 'after-install' : 'after-build') if $status == 0;
exit($status == -1 ? 127 : ($status & 127) ? 128 + ($status & 127) : $status >> 8);
PERL
chmod 700 "$p/observe/docker"
report_source() {
    local stage=$1 file=$2
    jq -ce --arg stage "$stage" 'select(.stage == $stage and (.guard | type) == "string")' "$file" ||
        hold "no qualified $stage observation; no finish or automatic replay"
}
read_source() {
    "$TOOLING_LAUNCHER" run "$TOOLING_PAIR" 1 "$caps" "$p/source-readback.php" "$project" "$selected" \
        "$1" "$esbuild_version" "$install_sha" "$binary_sha" > "$p/$1.json" 2>/dev/null || hold 'managed source readback failed'
    report_source "$1" "$p/$1.json"
}
phase='selected source filesystem before stock startup'
read_source before-start
jq -e '.guard == "qualified"' "$p/before-start.json" >/dev/null || hold 'fresh source filesystem does not qualify; no startup or finish'

phase='start only the admitted stock front door'
assert_free
"$ingress" up --bind-ports > "$p/ingress-up" 2>&1 || hold 'stock independent ingress failed to start on exact loopback listeners'
mapfile -t ingress_ids < <(docker ps -aq --filter label=com.docker.compose.project=fight-local-ingress)
[[ ${#ingress_ids[@]} == 2 ]]
docker inspect "${ingress_ids[@]}" | jq -e --arg s "$supplier" --arg uidgid "$APP_UID:$APP_GID" '
    all(.[]; .Config.Labels["io.fight.ingress.owner"] == $s and .State.Running and .Config.User == $uidgid)
    and (map(.Config.Labels["com.docker.compose.service"]) | sort) == ["docker-gen","nginx"]
    and ([.[] | .NetworkSettings.Ports // {} | to_entries[] | .value[]? | [.HostIp,.HostPort]] | sort)
      == [["127.0.0.1","443"],["127.0.0.1","80"]]' >/dev/null || hold 'live supplier services do not match the admitted non-root model and exact loopback listeners'

app() {
    local dir=$1; shift
    (cd "$dir" && umask 022 && FIGHT_INGRESS_SUPPLIER="$supplier" "$@")
}
curl_local() { curl --disable --noproxy '*' --silent --show-error --max-time 5 "$@"; }
start() {
    local n=$1 log=$p/$1-start tree=${path[$1]} started=$SECONDS stage
    [[ $(docker info --format '{{.ID}}') == "$engine" ]]
    lookup "$tree" | cmp -s - "$p/$n-binding"
    local status=0
    if [[ $n == selected ]]; then
        PATH="$p/observe:$PATH" app "$tree" ./bin/up --worktree "$tree" --task TASK-00040 > "$log" 2>&1 || status=$?
        for stage in before-install after-install after-build; do
            if [[ -s $p/observe/$stage.json ]]; then
                report_source "$stage" "$p/observe/$stage.json"
            elif (( status == 0 )); then
                hold "missing $stage snapshot on successful stock up; no retirement"
            fi
        done
        if (( status == 0 )); then
            [[ $(grep -Fxc 'Startup phase: npm lock install' "$log") == 1 && $(grep -Fxc 'Startup phase: frontend build' "$log") == 1 ]] ||
                hold 'stock startup did not run exactly one install and one frontend build'
        fi
    else
        app "$tree" ./bin/up --worktree "$tree" --task TASK-00040 > "$log" 2>&1 || status=$?
    fi
    (( status == 0 )) || hold "$n stock startup exited $status; private output withheld; no replay"
    grep -Fxq 'Startup phase: verified HTTPS application readiness' "$log"
    grep -Fxq "Compose ready: ${compose[$n]} at https://${host[$n]}" "$log"
    [[ $(< "$tree/var/account/verified-origin") == "https://${host[$n]}" ]]
    printf '%s stock readiness: %s at https://%s (elapsed=%ss)\n' "$n" "${compose[$n]}" "${host[$n]}" "$((SECONDS-started))"
}
redis_key() { printf 'symfony-pr95:%s:%s' "$SUBJECT" "${host[$1]}"; }
redis_id() {
    local n=$1 tree=${path[$1]} project_id=${compose[$1]} volume=${compose[$1]}_redis-data id
    [[ $(docker info --format '{{.ID}}' 2> "$p/$n-redis-admission-error") == "$engine" ]] || hold 'fixture Docker server changed'
    lookup "$tree" 2> "$p/$n-redis-admission-error" | cmp -s - "$p/$n-binding" || hold "$n Redis binding changed or is unreadable"
    id=$(docker ps -aq --no-trunc --filter "label=com.docker.compose.project=$project_id" \
        --filter 'label=com.docker.compose.service=redis' 2> "$p/$n-redis-admission-error") || hold "$n Redis inventory failed"
    [[ $id =~ ^[a-f0-9]{64}$ ]] || hold "$n expected exactly one Redis container, including stopped containers"
    docker inspect --type container "$id" 2> "$p/$n-redis-admission-error" | jq -e \
        --arg id "$id" --arg t "$tree" --arg c "$project_id" --arg v "$volume" '
        length == 1 and (.[0] | .Id == $id and .State.Running and .State.Health.Status == "healthy"
          and .Config.Labels["io.fight.checkout"] == $t and .Config.Labels["com.docker.compose.project"] == $c
          and .Config.Labels["com.docker.compose.service"] == "redis"
          and ([.Mounts[] | select(.Destination == "/data") | [.Type,.Name,.RW]] == [["volume",$v,true]]))
    ' >/dev/null || hold "$n Redis container failed ID, ownership, health or data mount admission"
    docker volume inspect "$volume" 2> "$p/$n-redis-admission-error" | jq -ceS \
        --arg t "$tree" --arg c "$project_id" --arg v "$volume" '
        select(length == 1) | .[0] | select(.Name == $v and .Driver == "local" and .Scope == "local"
          and (.Options // {}) == {} and .Labels["io.fight.checkout"] == $t
          and .Labels["com.docker.compose.project"] == $c and .Labels["com.docker.compose.volume"] == "redis-data"
          and (.CreatedAt | type == "string" and length > 0)) | {Name,CreatedAt,Mountpoint}
    ' > "$p/$n-volume-current" || hold "$n Redis volume failed local ownership admission"
    if [[ -e $p/$n-volume-original ]]; then
        cmp -s "$p/$n-volume-original" "$p/$n-volume-current" || hold "$n original Redis volume identity changed"
    else
        cp "$p/$n-volume-current" "$p/$n-volume-original" || hold "$n could not retain original Redis volume identity"
    fi
    printf '%s\n' "$id"
}
redis_fixture() {
    local n=$1 verb=$2 id status=0
    shift 2
    id=$(redis_id "$n") || exit 1
    docker exec "$id" sh -ec '
        REDISCLI_AUTH=$(cat /run/secrets/redis_password) && test -n "$REDISCLI_AUTH" || exit 40
        export REDISCLI_AUTH
        exec redis-cli --raw "$@"
    ' sh "$verb" "$@" 2> "$p/$n-redis-error" || status=$?
    case $status in
        0) ;;
        40) hold "$n Redis $verb could not load its mounted secret";;
        *) hold "$n Redis $verb command failed (exit $status); private output withheld";;
    esac
}
read_witness() {
    local n=$1 dest=$2
    redis_fixture "$n" GET "$(redis_key "$n")" > "$dest"
    cmp -s "$dest" "$p/$n-witness" || hold "$n Redis GET did not return the exact witness"
}
seed() {
    local n=$1 id result status=0
    result=$(redis_fixture "$n" SET "$(redis_key "$n")" "$(< "$p/$n-witness")" NX)
    [[ $result == OK ]] || hold "$n Redis SET NX did not acknowledge a fresh key"
    printf '%s Redis SET NX acknowledged\n' "$n"
    read_witness "$n" "$p/$n-seed-readback"
    printf '%s Redis GET matched the synthetic witness\n' "$n"
    id=$(redis_id "$n")
    docker exec "$id" sh -ec '
        cd /data/appendonlydir || exit 41
        set -- "$(printf "%s\r" "$1")" ./*.incr.aof
        test -f "$2" || exit 42
        grep -aFx -- "$@"
    ' sh "$(< "$p/$n-witness")" > "$p/$n-aof-match" 2> "$p/$n-aof-error" || status=$?
    case $status in
        0) ;;
        1) hold "$n Redis incremental AOF did not contain the exact synthetic bytes";;
        41|42) hold "$n Redis incremental AOF directory or file is unavailable (exit $status)";;
        *) hold "$n Redis incremental AOF probe failed (exit $status); private output withheld";;
    esac
    printf '%s Redis incremental AOF contains the exact synthetic witness\n' "$n"
}
probe() {
    local n=$1 h=${host[$1]} origin=https://${host[$1]}
    timeout 10s openssl s_client -connect "$h:443" -servername "$h" -verify_hostname "$h" -verify_return_error \
        < /dev/null > "$p/$n-served-leaf" 2> "$p/$n-tls-error" || hold "$n failed the stock trust or hostname check"
    [[ $(openssl x509 -in "$p/$n-served-leaf" -outform DER | sha256sum) == "$leaf_der_digest" ]] || hold "$n served a different leaf"
    curl_local --fail "$origin/" > "$p/$n-root"
    curl_local --fail "$origin/api/v1/auth/csrf" | jq -e '.data.proof | type == "string" and length > 0' >/dev/null
    curl_local --fail "$origin/dist/hosted-fixture.txt" | cmp -s - "$p/$n-witness"
    printf '%s exact default-trust HTTPS, CSRF and payload OK\n' "$n"
}
snapshot() {
    local n=$1 dest=$2 redis
    redis=$(redis_id "$n")
    lookup "${path[$n]}" | cmp -s - "$p/$n-binding"
    snapshot_services "$n" "$dest.services" "$redis"
    snapshot_volumes "$n" "$dest.volumes"
    read_witness "$n" "$dest.redis"
}
snapshot_volumes() {
    local n=$1 dest=$2 tree=${path[$1]} project_id=${compose[$1]} names
    names=$(docker volume ls -q --filter "label=com.docker.compose.project=$project_id" | sort)
    [[ $names == "${project_id}_account-database"$'\n'"${project_id}_hub-data"$'\n'"${project_id}_redis-data" ]] ||
        hold "$n expected exactly the three active fixture volumes and no mail-data"
    xargs docker volume inspect <<< "$names" | jq -ceS --arg t "$tree" --arg c "$project_id" '
      select(length == 3 and all(.[]; .Driver == "local" and .Scope == "local" and (.Options // {}) == {}
        and .Labels["io.fight.checkout"] == $t and .Labels["com.docker.compose.project"] == $c
        and .Name == ($c + "_" + .Labels["com.docker.compose.volume"])
        and all(.CreatedAt,.Mountpoint; type == "string" and length > 0))) | sort_by(.Name)' > "$dest"
}
assert_same_snapshot() {
    local n=$1 after=$2 part
    snapshot "$n" "$p/$n-$after"
    for part in services volumes redis; do
        cmp -s "$p/$n-before.$part" "$p/$n-$after.$part" || hold "$n $part changed at $after"
    done
    probe "$n"
    printf '%s binding, healthy services, volume identities and Redis witness unchanged (%s)\n' "$n" "$after"
}
snapshot_services() {
    local n=$1 dest=$2 redis=$3 ids tree=${path[$1]} project_id=${compose[$1]}
    ids=$(docker ps -aq --no-trunc --filter "label=com.docker.compose.project=$project_id")
    [[ -n $ids ]] || return 1
    # Docker-generated hexadecimal identifiers only; do not log inspect bodies.
    xargs docker inspect --type container <<< "$ids" | jq -ceS --arg t "$tree" --arg c "$project_id" --arg redis "$redis" '
      select(all(.[]; .Config.Labels["io.fight.checkout"] == $t and .Config.Labels["com.docker.compose.project"] == $c and .State.Running and
        (if .Config.Labels["com.docker.compose.service"] == "server" then .State.Health == null else .State.Health.Status == "healthy" end)))
      | select([.[] | select(.Config.Labels["com.docker.compose.service"] == "redis") | .Id] == [$redis])
      | map({id:.Id, service:.Config.Labels["com.docker.compose.service"], image:.Image, since:.State.StartedAt,
             volume:[.Mounts[] | select(.Type == "volume") | .Name]}) | sort_by(.service)
      | select(map(.service) == ["api","database","https","mercure","redis","server"])' > "$dest"
}
wait_withdrawal() {
    local n=$1 status code
    for _ in {1..20}; do
        status=0
        code=$(curl_local --output "$p/withdraw-body" --write-out '%{http_code}' "https://${host[$n]}/dist/hosted-fixture.txt" 2> "$p/tls-error") || status=$?
        if [[ $status == 35 && $code == 000 ]]; then
            printf '%s withdrawn: TLS handshake rejected; no HTTP response\n' "$n"
            return
        fi
        sleep 2
    done
    hold "selected route did not withdraw: curl=$status HTTP=$code"
}
no_containers() {
    local current
    current=$(docker ps -aq --filter "label=com.docker.compose.project=${compose[$1]}")
    [[ -z $current ]] || hold "$1 still has containers (including stopped)"
}

verify_stock_bake_images() {
    local project_id digest alternate state label ids networks volumes images repos docker_versions compose_version buildx_version version
    local bake in_build line override locator file service tag build_labels id record image_id image_labels
    phase='selected preflight: Compose 2.38.2 and no prior resources'
    project_id=${compose[selected]}
    digest=$(printf '%s' "$selected" | sha256sum)
    alternate=symfony-${digest:0:12}
    state=$root/.worktrees/consumer/runtime/$project_id
    [[ $(id -u):$(id -g) == "$APP_UID:$APP_GID" && $(docker info --format '{{.ID}}') == "$engine" ]]
    [[ $(git -C "$selected" rev-parse HEAD) == "$SUBJECT" && $(git -C "$selected" symbolic-ref --short HEAD) == "$ref" ]]
    lookup "$selected" | cmp -s - "$p/selected-binding"
    [[ ! -e $state && ! -L $state && ! -e $selected/var/local-runtime/project ]] || hold 'selected runtime path or locator already exists'
    for label in "com.docker.compose.project=$project_id" "com.docker.compose.project=$alternate" "io.fight.checkout=$selected"; do
        ids=$(docker ps -aq --filter "label=$label")
        networks=$(docker network ls -q --filter "label=$label")
        volumes=$(docker volume ls -q --filter "label=$label")
        images=$(docker image ls -q --filter "label=$label")
        [[ -z $ids$networks$volumes$images ]] || hold 'selected or alternate Docker resources already exist'
    done
    repos=$(docker image ls --format '{{.Repository}}')
    if grep -Eq "^($project_id|$alternate)-" <<< "$repos"; then hold 'selected or alternate image tags already exist'; fi
    docker_versions=$(docker version --format '{{.Client.Version}} {{.Server.Version}}')
    compose_version=$(docker compose version --short)
    buildx_version=$(docker buildx version)
    version='[0-9]+\.[0-9]+\.[0-9]+([+.-][A-Za-z0-9.]+)*'
    [[ $docker_versions =~ ^$version\ $version$ && $compose_version =~ ^v?$version$ &&
       $buildx_version =~ ^github\.com/docker/buildx\ (v?$version)(\ |$) ]] || hold 'Docker, Compose or Buildx version not in expected format'
    printf 'Docker client/server=%s Compose=%s Buildx=%s\n' "$docker_versions" "$compose_version" "${BASH_REMATCH[1]}"
    [[ $compose_version == 2.38.2 || $compose_version == v2.38.2 ]] || hold 'affected Compose 2.38.2 runner is required; do not install or switch Compose'
    cmp -s "$selected/.env" "$selected/.env.example"
    if grep -Eq '^[[:space:]]*(export[[:space:]]+)?COMPOSE_BAKE[[:space:]]*[:=]' "$selected/.env"; then
        hold 'fixture dotenv changes the default Compose build route'
    fi
    printf 'Before stock up: project=%s alternate=%s, no selected tags or runtime; COMPOSE_BAKE not supplied by the stock child environment or fixture dotenv\n' "$project_id" "$alternate"

    phase='selected stock enrolled up and actual Bake route'
    start selected
    # A BuildKit "building with" banner alone cannot distinguish Compose's two routes.
    bake=false
    in_build=false
    while IFS= read -r line; do
        case "$line" in
            'Startup phase: pinned PHP and Nginx image preparation') in_build=true ;;
            'Startup phase: '*) in_build=false ;;
        esac
        if $in_build && [[ $line =~ ^#[0-9]+[[:space:]]+\[internal\][[:space:]]+load[[:space:]]+local[[:space:]]+bake[[:space:]]+definitions([[:space:]]|$) ]]; then
            bake=true
            break
        fi
    done < "$p/selected-start"
    $bake || hold 'stock image-build log did not prove actual default Bake; no down attempted'
    printf 'Default stock Compose Bake observed: [internal] load local bake definitions\n'
    phase='generated and stored labels on both selected running image IDs'
    [[ $(docker info --format '{{.ID}}') == "$engine" && $(realpath -e "$state") == "$state" ]]
    lookup "$selected" | cmp -s - "$p/selected-binding"
    override=$state/override.yaml
    locator=$state/locator.json
    for file in "$override" "$locator"; do [[ -f $file && -O $file && ! -L $file ]]; done
    jq -e --arg p "$project_id" --arg t "$selected" --arg m "$project" --arg r "$state" '
        .project == $p and .path == $t and .main == $m and .runtime == $r and .enrolled == true
    ' "$locator" >/dev/null || hold 'generated runtime locator is not the selected enrollment'

    for service in api server; do
        tag=$project_id-$service:latest
        # Checkout::compose writes each build object as inline JSON in the checked override.
        build_labels=$(jq -Rsec --arg s "$service" --arg t "$selected" --arg p "$project_id" '
            def label_subset: {"com.docker.compose.project", "io.fight.checkout"};
            split("\n") | index("  " + $s + ":") as $start | select($start != null)
            | .[$start+1:] | (map(startswith("    ")) | index(false)) as $end
            | .[:$end] | map(select(startswith("    build: "))) | select(length == 1)
            | .[0] | ltrimstr("    build: ") | fromjson | .labels
            | select(."io.fight.checkout" == $t and ."com.docker.compose.project" == $p) | label_subset
        ' "$override") || hold "$service generated build labels do not match exact project and checkout"
        id=$(docker ps -aq --no-trunc --filter "label=com.docker.compose.project=$project_id" --filter "label=com.docker.compose.service=$service")
        [[ $id =~ ^[a-f0-9]{64}$ ]] || hold 'expected exactly one container for the selected service'
        record=$(docker container inspect "$id" | jq -ec --arg id "$id" --arg p "$project_id" --arg t "$selected" --arg s "$service" '
            select(length == 1) | .[0]
            | select(.Id == $id and .State.Running and (.State.Restarting | not) and .Config.Labels["com.docker.compose.project"] == $p
                and .Config.Labels["com.docker.compose.service"] == $s and .Config.Labels["io.fight.checkout"] == $t
                and .Config.Labels["com.docker.compose.project.working_dir"] == $t and .Config.Labels["com.docker.compose.oneoff"] == "False"
                and (.Image | test("^sha256:[a-f0-9]{64}$")))
            | {container:.Id, image:.Image}
        ') || hold 'running service does not belong to this exact selected checkout'
        image_id=$(jq -er '.image' <<< "$record")
        [[ $(docker image inspect --format '{{.Id}}' "$tag") == "$image_id" ]] || hold 'repo tag is not the immutable image used by the running service'
        image_labels=$(docker image inspect "$image_id" | jq -ec --arg id "$image_id" --arg tag "$tag" \
            --argjson expected "$build_labels" '
            select(length == 1) | .[0] | select(.Id == $id and (.RepoTags | index($tag) != null))
            | .Config.Labels | {"com.docker.compose.project", "io.fight.checkout"} | select(. == $expected)
        ') || hold "$service stored image labels do not match the generated project and checkout"
        printf '%s tag=%s running=%s override.build.labels=%s image.Config.Labels=%s\n' \
            "$service" "$tag" "$record" "$build_labels" "$image_labels"
        printf '%s\n' "$image_id" > "$p/selected-$service-image-id"
    done
}
verify_stock_bake_images

phase='selected checkout-qualified HTTPS origin'
registry_sha=$(sha256sum < "$stats")
lookup "$selected" | cmp -s - "$p/selected-binding"
printf 'symfony-pr95-selected-%s\n' "$SUBJECT" > "$p/selected-witness"
install -m 644 "$p/selected-witness" "$selected/public/dist/hosted-fixture.txt"
probe selected
snapshot_volumes selected "$p/selected-before.volumes"
[[ $(sha256sum < "$stats") == "$registry_sha" ]]

# Only whole allowlisted messages may leave the private VM proof directory.
report_native() {
    local log=$1 project_id=${compose[$2]} tree=${path[$2]} line body matched=0 unknown=0
    local resource="$project_id[-_][a-zA-Z0-9][a-zA-Z0-9_.-]*"
    local compose_log='^time="[0-9T:+Z.-]+" level=(error|warning) msg="(.*)"$'
    local upgrade=". Before removing or replacing containers, run: COMPOSE_PROJECT_NAME=$project_id '$tree/bin/up' '--worktree' '$tree' '--build-only'"
    while IFS= read -r line || [[ -n $line ]]; do
        [[ -n $line ]] || continue
        body=$line
        if [[ $line == "Runtime incomplete: QA retirement incomplete at $tree: "* ]]; then
            body="Runtime incomplete: ${line#"Runtime incomplete: QA retirement incomplete at $tree: "}"
        elif [[ $line =~ $compose_log ]]; then
            body=${BASH_REMATCH[2]}
        fi
        case "$body" in
            'Runtime incomplete: Unknown/foreign project container; retain it'|\
            'Runtime incomplete: Project container mounts another checkout'|\
            'Runtime incomplete: Unknown/foreign project volumes; retain it'|\
            'Runtime incomplete: Unknown/foreign project networks; retain it'|\
            'Runtime incomplete: Volume has a foreign/stopped consumer'|\
            'Runtime incomplete: Network has a foreign/stopped consumer'|\
            'Runtime incomplete: Docker container inventory unavailable'|\
            'Runtime incomplete: Docker container inventory changed repeatedly; retry after concurrent jobs finish'|\
            'Runtime incomplete: Docker image tags changed during inspection; retain them'|\
            'Runtime incomplete: Runtime resources remain; inspect and explicitly retire the named worktree before finish'|\
            'Runtime incomplete: Runtime storage remains; inspect and explicitly retire the named worktree before finish'|\
            'Runtime incomplete: Docker endpoint or selected resources changed; original teardown intent cannot authorize them'|\
            'no services defined'|'no service selected'|'empty compose file'|'project name must not be empty'|\
            'no project name specified'|'services must be a mapping'|'no configuration file provided: not found'|\
            "No resource found to remove for project \"$project_id\"."|"Warning: No resource found to remove for project \"$project_id\"."|\
            "Runtime incomplete: Legacy project image needs its existing container for ownership: ${project_id}-api:latest$upgrade"|\
            "Runtime incomplete: Legacy project image needs its existing container for ownership: ${project_id}-server:latest$upgrade") ;;
            *)
                local native='^Runtime incomplete: (Remaining project resources: (containers|networks|volumes)|Command failed \(exit [0-9]+\): docker (compose --project-directory|(container|network|volume|image) (inspect|ls|stop|rm)|inspect [a-f0-9]{12,64}|ps -aq)|Native command timed out: docker compose --project-directory)$'
                local owned="^Runtime incomplete: (Unknown/foreign project (volume|network|image); retain it: $resource(:latest)?|Persistent project storage remains; retain it and ask the runtime owner: $resource(, $resource)*)$"
                local compose_error="^(validating (stdin|<stdin>|/dev/stdin|-): (services must be a mapping|services is required|additional properties 'name' not allowed)|[[:blank:]]*(Container|Network|Volume) $resource[[:blank:]]+(Stopping|Stopped|Removing|Removed|Error|Resource is still in use)|Error response from daemon: (No such (container|network|volume): $resource|error while removing network: network $resource (id [a-f0-9]{12,64} )?has active endpoints))$"
                if [[ ! $body =~ $native && ! $body =~ $owned && ! $body =~ $compose_error ]]; then
                    ((unknown+=1))
                    continue
                fi
                ;;
        esac
        printf '  %s\n' "$body"
        ((matched+=1))
    done < "$log"
    printf '  allowlisted lines=%s; unknown lines withheld=%s\n' "$matched" "$unknown"
    if (( matched == 0 )); then printf '  Exact reason not established by allowlisted output\n'; fi
}

selected_inventory() {
    local when=$1 kind rows filter="label=com.docker.compose.project=${compose[selected]}"
    for kind in containers running networks volumes; do
        case $kind in
            containers) rows=$(docker ps -aq --no-trunc --filter "$filter") ;;
            running) rows=$(docker ps -q --no-trunc --filter "$filter") ;;
            networks) rows=$(docker network ls -q --no-trunc --filter "$filter") ;;
            volumes) rows=$(docker volume ls -q --filter "$filter") ;;
        esac 2> "$p/selected-inventory-error" || {
            printf 'Selected %s %s: unavailable\n' "$when" "$kind"
            continue
        }
        # Inventory rows are not the JSON inspect snapshots used for storage checks.
        printf '%s' "$rows" | sort > "$p/selected-inventory-$when.$kind"
        printf 'Selected %s %s=%s\n' "$when" "$kind" "$(grep -c . "$p/selected-inventory-$when.$kind" || :)"
        if [[ $when == after && -f $p/selected-inventory-before.$kind ]]; then
            compare_evidence "Selected $kind identities" "$p/selected-inventory-before.$kind" "$p/selected-inventory-after.$kind"
        fi
    done
}
compare_evidence() {
    local label=$1 status=0
    cmp -s "$2" "$3" || status=$?
    case $status in
        0) printf '%s: equal\n' "$label" ;;
        1) printf '%s: changed\n' "$label" ;;
        *) printf '%s: unavailable\n' "$label" ;;
    esac
}
phase='stock scoped down and selected route withdrawal'
compose_version=$(docker compose version --short) || hold 'Docker Compose version unavailable'
[[ $compose_version == 2.38.2 || $compose_version == v2.38.2 ]] || hold 'Compose 2.38.2 identity changed before down'
[[ $(git -C "$selected" rev-parse HEAD) == "$SUBJECT" && $(realpath -e "$selected") == "$selected" &&
   $(docker info --format '{{.ID}}') == "$engine" ]] || hold 'selected checkout, revision or Docker server changed before down'
printf 'Stock bin/down checkout=%s revision=%s project=%s Compose=%s\n' "$selected" "$SUBJECT" "${compose[selected]}" "$compose_version"
selected_inventory before
[[ -s $p/selected-inventory-before.containers && -s $p/selected-inventory-before.running && -s $p/selected-inventory-before.networks &&
   -s $p/selected-inventory-before.volumes ]] || hold 'selected pre-down inventory unavailable'
status=0
started=$SECONDS
app "$selected" ./bin/down --worktree "$selected" > "$p/selected-down" 2>&1 || status=$?
printf 'Stock selected bin/down exit=%s elapsed=%ss\n' "$status" "$((SECONDS-started))"
if [[ $(docker info --format '{{.ID}}' 2> "$p/post-down-daemon-error") != "$engine" ]]; then
    report_native "$p/selected-down" selected
    hold 'cannot qualify post-down Docker state: daemon identity changed or unreadable; no replay'
fi
selected_inventory after
if (( status != 0 )); then
    report_native "$p/selected-down" selected
    hold "selected stock down exited $status; only inventory readback attempted; no replay or cleanup"
fi
no_containers selected
networks=$(docker network ls -q --filter "label=com.docker.compose.project=${compose[selected]}")
[[ -z $networks ]] || hold 'selected networks remain after ordinary down'
snapshot_volumes selected "$p/selected-after-down.volumes"
cmp -s "$p/selected-before.volumes" "$p/selected-after-down.volumes" || hold 'selected durable volume identities changed during ordinary down'
for service in api server; do
    image_id=$(docker image inspect --format '{{.Id}}' "${compose[selected]}-$service:latest")
    [[ $image_id == "$(< "$p/selected-$service-image-id")" ]] || hold "$service image changed during ordinary down"
done
wait_withdrawal selected
lookup "$selected" | cmp -s - "$p/selected-binding"
[[ $(sha256sum < "$stats") == "$registry_sha" && $(sha256sum < "$leaf") == "$leaf_digest" ]]
printf 'Ordinary down removed selected containers and networks; selected binding, images and durable volume identities retained\n'

retire_binding() {
    local n=$1 tree=${path[$1]} plan saved
    lookup "$tree" | cmp -s - "$p/$n-binding"
    "$ld" plan --project-root "$project" --worktree "$tree" --remove > "$p/$n-remove"
    plan=$(read_plan "$p/$n-remove" "$tree")
    jq -ce --arg r "$project" --arg h "${host[$n]}" --arg id "${binding[$n]}" \
        'select(.previous_host == $h and .next_host == null and .previous_named_app_host == null
          and .previous_tool_urls == [] and .mailpit_previously_enabled == false)
          | .retirement | select(.root == $r and .host == $h and .checkout_id == $id)' "$p/$n-remove" > "$p/$n-retirement-proof"
    saved=$(< "$p/$n-retirement-proof")
    "$ld" retirement "$saved" | jq -e '.state == "uncommitted"' >/dev/null
    "$ld" apply "$plan" > "$p/$n-retire-apply" || hold 'apply failed; read original proof, do not recreate registry or retry blindly'
    [[ ! -e $plan ]]
    "$ld" retirement "$saved" | jq -e '.state == "retired" and .cleanup == "registered"' >/dev/null
    lookup "$tree" | jq -e '.state == "unbound" and .binding == null' >/dev/null
    printf '%s binding retired: original supplier proof, registered phase\n' "$n"
}

# Match stock diagnostics but emit only fixed classifications, never a captured line or suffix.
report_finish() {
    local line body kind unknown=0
    while IFS= read -r line || [[ -n $line ]]; do
        [[ -n $line ]] || continue
        case $line in
            'Explicit retirement: deleting named volumes for '*) kind=selected-teardown-entered ;;
            'Runtime retired; shared images and build caches retained') kind=selected-teardown-returned ;;
            "${compose[selected]}"_*) kind=selected-volume-output ;;
            'Untagged: '*|'Deleted: '*) kind=image-removal-output ;;
            'Runtime incomplete: '*)
                body=${line#Runtime incomplete: }
                body=${body#"QA retirement incomplete at $selected: "}
                body=${body#"Runtime retired; no source or Git changes in this attempt. No further changes to generated config at $selected_state: "}
                body=${body#"Runtime, source and registration absent. No further changes to generated config at $selected_state: "}
                case $body in
                    'Unset GIT_'*' before finish-qa; Git must select the exact repository and index') kind=git-environment ;;
                    'Expected an exact qa-task-'*|'Run finish-qa from canonical main'*|'Exact eligible published branch or purpose-created QA ref required'|'QA ref has an upstream;'*|'Exact Git registration changed,'*|'Exact local ref changed:'*|'Foreign or aliased linked Git administration:'*|'Source/ref/registration mismatch;'*|'Linked Git administration changed'*|'Source is absent; inspect exact Git registration,'*) kind=git-identity-or-registration ;;
                    'Worktrunk hook inventory unavailable'|'Unqualified Worktrunk '*|'Command failed (exit '*'): wt hook show') kind=worktrunk-hooks ;;
                    'Retirement recovery '*|'Finish requires a verified managed tooling pair'|'Unqualified retirement evidence;'*|'Invalid retirement recovery:'*|'Finish arguments, source identity or installed pair '*|'Required outcome, storage rules or generated config identity changed;'*) kind=original-intent-or-pair ;;
                    'Runtime project locator identity mismatch:'*|'Checkout-local runtime state belongs to an unknown or different project'|'QA locator does not identify '*|'Unlocated QA runtime state;'*|'Unqualified generated config retained:'*|'Unexpected contents in generated QA down configuration;'*) kind=selected-runtime-config ;;
                    'Unknown or durable QA storage retained:'*|'Persistent project storage remains;'*|'Runtime storage remains;'*|'Unknown/foreign project '*|'Docker endpoint or selected resources changed;'*|'Checkout or alternate runtime image remains;'*|'Alternate runtime state remains;'*|'Command failed (exit '*'): docker '*) kind=docker-identity-storage-or-command ;;
                    'Fight binding remains;'*|'Cannot qualify Fight project enrollment for QA retirement'|'Cannot qualify the original Fight checkout marker'|'Enrolled QA project missing '*|'Fight supplier required '*|'Invalid Fight enrollment inventory'|'Configured local ingress supplier unavailable;'*|'Fight local-domain status failed (exit '*) kind=supplier-binding ;;
                    'Source consumer visibility unavailable'|'Source has active/unknown cwd, writer or reader; retain source'|'Source reader is not qualified Docker file sharing') kind=host-consumer-visibility ;;
                    'Docker mount overlaps a protected directory:'*|'Missing Docker bind overlaps a protected directory:'*|'Parent Docker mount visibility unavailable without executing in a peer:'*|'Docker bind aliases the protected directory contents:'*) kind=configured-mount-overlap-or-parent ;;
                    'Docker bind '*|'Unresolved running Docker mount source:'*|'Protected bind target changed'|'Docker mount inventory or protected paths changed during qualification'|'Unknown Docker mount storage ownership:'*|'Unknown Docker volume storage ownership:'*) kind=configured-mount-unresolved-or-changed ;;
                    'Mounted path retained:'*) kind=source-mounted-path ;;
                    'Mount inventory unavailable:'*|'Unqualified mount inventory:'*|'Cannot read /proc/self/mountinfo') kind=source-mount-inventory ;;
                    'Unqualified source directory:'*) kind=source-directory ;;
                    'Nested Git work retained:'*) kind=source-nested-git ;;
                    'Source entry changed or has a foreign owner or filesystem:'*) kind=source-entry-identity ;;
                    'Special or hard-linked source entry retained:'*) kind=source-entry-kind-or-links ;;
                    'Cannot inspect source directory:'*) kind=source-directory-read ;;
                    'Cannot qualify QA source (Git diff-index --cached,'*) kind=qa-index-diff-or-read ;;
                    'Cannot qualify QA source (Git diff-files --quiet,'*) kind=qa-working-tree-diff-or-read ;;
                    'QA index hides source changes;'*|'Untracked QA output remains;'*|'Unknown ignored QA output remains;'*|'Unknown QA output remains after partial removal;'*) kind=qa-output-or-index-flags ;;
                    'Runtime retired; native removal may be partial'*) kind=native-source-removal ;;
                    *) kind=unclassified-stock-refusal ;;
                esac ;;
            *) ((unknown+=1)); continue ;;
        esac
        printf '  stock finish: %s\n' "$kind"
    done < "$1"
    printf '  finish lines withheld=%s\n' "$unknown"
}

failure_snapshot() {
    local oid rows result phase_read entry field alternate scope label kind
    local -a args counts
    for field in source admin config locator; do
        case $field in
            source) entry=$selected ;;
            admin) entry=$selected_admin ;;
            config) entry=$selected_state ;;
            locator) entry=$selected_state/locator.json ;;
        esac
        result=unavailable
        if [[ -L $entry ]]; then result=changed
        elif [[ -e $entry ]]; then result=present
        elif [[ -r ${entry%/*} && -x ${entry%/*} ]]; then result=absent
        fi
        printf '  %s=%s\n' "$field" "$result"
    done
    result=unavailable
    if rows=$(git -C "$project" worktree list --porcelain 2>/dev/null); then
        result=absent
        if grep -Fxq -- "worktree $selected" <<< "$rows"; then result=present; fi
    fi
    printf '  exact worktree registration=%s\n' "$result"
    result=unavailable
    if oid=$(git -C "$project" for-each-ref --format='%(objectname) %(refname)' -- "refs/heads/$ref" 2>/dev/null); then
        case $oid in
            "$SUBJECT refs/heads/$ref") result=exact ;;
            '') result=absent ;;
            *) result=changed ;;
        esac
    fi
    printf '  exact QA ref=%s\n' "$result"
    if [[ ! -e $journal && ! -L $journal && -r $project && -x $project ]] &&
       { [[ ! -e ${journal%/*} && ! -L ${journal%/*} ]] || [[ -r ${journal%/*} && -x ${journal%/*} ]]; }; then
        phase_read=not-observed
    else
        phase_read=unverified
        if [[ -f $journal && ! -L $journal ]]; then
            phase_read=$(jq -er --arg path "$selected" --arg main "$project" --arg pair "$TOOLING_PAIR" --arg oid "$SUBJECT" \
                --arg c "${compose[selected]}" --arg engine "$engine" '
                select(.schema == 1 and .mode == "qa" and .main == $main and .path == $path and .pair == $pair
                    and .oid == $oid and .project == $c and .runtime.daemon == $engine)
                | .phase | select(. == "down" or . == "source" or . == "complete")' "$journal" 2>/dev/null) || phase_read=unverified
        fi
    fi
    printf '  original journal phase=%s\n' "$phase_read"
    if (
        same_engine() {
            [[ $(docker context inspect --format '{{.Endpoints.docker.Host}}') == "$endpoint" &&
               $(docker info --format '{{.ID}}') == "$engine" ]]
        }
        same_engine || exit 1
        alternate=$(printf '%s' "$selected" | sha256sum)
        for scope in selected alternate checkout-label; do
            case $scope in
                selected) label="com.docker.compose.project=${compose[selected]}" ;;
                alternate) label="com.docker.compose.project=symfony-${alternate:0:12}" ;;
                checkout-label) label="io.fight.checkout=$selected" ;;
            esac
            counts=()
            for kind in 'ps -aq' 'network ls -q' 'volume ls -q' 'image ls -q'; do
                read -ra args <<< "$kind"
                rows=$(docker "${args[@]}" --filter "label=$label") || exit 1
                counts+=("$(grep -c . <<< "$rows" || :)")
            done
            printf '  %s containers/networks/volumes/images=%s/%s/%s/%s\n' "$scope" "${counts[@]}"
        done
        rows=$(docker image ls --format '{{.Repository}}') || exit 1
        printf '  selected/alternate repo tags=%s\n' "$(grep -Ec "^(${compose[selected]}|symfony-${alternate:0:12})-" <<< "$rows" || :)"
        same_engine || exit 1
    ) > "$p/finish-docker-readback" 2> "$p/finish-docker-error"; then
        printf '  Docker engine=original %s\n' "$engine"
        # Only fixture-generated counts and fixed labels, never raw inventory.
        while IFS= read -r rows; do printf '%s\n' "$rows"; done < "$p/finish-docker-readback"
    else
        printf '  Docker snapshot=unavailable, endpoint changed or engine changed\n'
    fi
}

phase='selected binding retirement and pre-finish source readback'
selected_admin=$(git -C "$selected" rev-parse --absolute-git-dir)
hash=$(printf '%s' "$selected" | sha256sum)
journal=$project/.runs/handoffs/runtime-retirement/${hash:0:64}.json
[[ $(dirname "$selected_admin") == "$project/.git/worktrees" && $(realpath -e "$selected_admin") == "$selected_admin" &&
   -z $(git -C "$project" remote) && -z $(git -C "$project" for-each-ref --format='%(upstream)' "refs/heads/$ref") &&
   ! -e $journal && ! -L $journal && ! -e $journal.lock && ! -L $journal.lock ]]
retire_binding selected
# Stock Symfony checks the retired binding via read-only status. No supplier wrapper or injected state.
[[ $(app "$project" ./bin/runtime image-name api --worktree "$selected" 2> "$p/post-unbind-selection-error") == "${compose[selected]}-api" &&
   $(docker info --format '{{.ID}}') == "$engine" ]] || hold 'original enrolled locator or Docker engine did not qualify after unbind'
read_source before-finish
if ! jq -e '.guard == "qualified" and .scan != "incomplete" and all(.entries[]; .linkAccounting != "uncertain")' "$p/before-finish.json" >/dev/null; then
    failure_snapshot
    hold 'source or link accounting did not qualify; no finish, peer startup, or automatic cleanup'
fi

# Only start the existing disposable peer if a normal stock finish can actually be attempted.
phase='peer witness for conditional stock finish-qa'
start peer
printf 'symfony-pr95-peer-%s\n' "$SUBJECT" > "$p/peer-witness"
install -m 644 "$p/peer-witness" "$peer/public/dist/hosted-fixture.txt"
probe peer
seed peer
snapshot peer "$p/peer-before"
phase='independent stock finish-qa'
started=$SECONDS
app "$project" ./bin/runtime finish-qa --worktree "$selected" --oid "$SUBJECT" > "$p/selected-finish" 2>&1 || {
    status=$?
    report_finish "$p/selected-finish"
    failure_snapshot
    hold "stock finish-qa exited $status after $((SECONDS-started))s; preserve original locator and journal, do not force cleanup"
}
[[ ! -e $selected && ! -L $selected && ! -e $selected_state && ! -L $selected_state &&
   ! -e $selected_admin && ! -L $selected_admin ]]
registrations=$(git -C "$project" worktree list --porcelain)
[[ $registrations != *"worktree $selected"* && $(git -C "$project" rev-parse "refs/heads/$ref") == "$SUBJECT" ]]
no_containers selected
selected_volumes=$(docker volume ls -q --filter "label=com.docker.compose.project=${compose[selected]}")
selected_networks=$(docker network ls -q --filter "label=com.docker.compose.project=${compose[selected]}")
images=$(docker image ls --format '{{.Repository}}')
[[ -z $selected_volumes && -z $selected_networks ]]
if grep -Exq "${compose[selected]}-(api|server)" <<< "$images"; then hold 'selected image tag remains'; fi
jq -e --arg path "$selected" --arg pair "$TOOLING_PAIR" --arg oid "$SUBJECT" --arg c "${compose[selected]}" --arg engine "$engine" \
    '.phase == "complete" and .mode == "qa" and .path == $path and .pair == $pair and .oid == $oid and .project == $c and .runtime.daemon == $engine' "$journal" >/dev/null
[[ $(docker info --format '{{.ID}}') == "$engine" ]]
"$ld" retirement "$(< "$p/selected-retirement-proof")" | jq -e '.state == "retired" and .cleanup == "removed"' >/dev/null
printf 'Stock finish-qa completed (elapsed-to-readback=%ss): selected source, registration/admin, runtime, config and owned storage absent; exact QA ref and original pair journal retained\n' "$((SECONDS-started))"
assert_same_snapshot peer after-finish
[[ $(sha256sum < "$leaf") == "$leaf_digest" ]]

phase='peer withdrawal and fixture-only supplier teardown'
app "$peer" ./bin/down --worktree "$peer" > "$p/peer-down" 2>&1 || {
    status=$?
    report_native "$p/peer-down" peer
    hold "peer stock down exited $status; no replay"
}
no_containers peer
wait_withdrawal peer
snapshot_volumes peer "$p/peer-retained.volumes"
cmp -s "$p/peer-before.volumes" "$p/peer-retained.volumes"
retire_binding peer
# Peer is the ordinary registered disposable worktree, not a second QA ref for the same OID.
# Its source and durable volumes stay held until the disposable VM is reclaimed.
"$ld" status --expect-registry "$registry" | jq -e --arg p "$project" \
    '.version == 1 and (.projects|keys) == [$p] and (.projects[$p].bindings|keys) == ["."]' >/dev/null
attachments=$(docker network inspect fight-local-ingress --format '{{.ID}} {{index .Labels "io.fight.ingress.owner"}} {{len .Containers}}')
[[ $attachments == "$bridge 1" && $(docker info --format '{{.ID}}') == "$engine" ]]
"$ingress" remove > "$p/ingress-remove" 2>&1 || hold 'stock supplier unload/remove refused'
[[ -z $(docker ps -aq) && -z $(docker network ls -q --filter name='^fight-local-ingress$') ]]
assert_free
"$ingress" certificate --certificate-action remove --consumer-root "$project" > "$p/leaf-remove" 2>&1 || hold 'stock fixture project leaf removal refused'
[[ ! -e $leaf && ! -e ${leaf%/*}/localhost-key.pem ]]
cmp -s /etc/hosts "$p/hosts-expected" || hold 'hosts changed since enrollment; retain rather than overwrite unrelated entries'
[[ -f $trust && ! -L $trust ]]
cmp -s "$CAROOT/rootCA.pem" "$trust"
sudo -n rm -- "$trust"
sudo -n update-ca-certificates > "$p/trust-remove.log" 2>&1
cmp -s /etc/hosts "$p/hosts-expected" || hold 'hosts changed during trust removal; retain rather than overwrite unrelated entries'
sudo -n tee /etc/hosts < "$p/hosts-before" >/dev/null
cmp -s /etc/hosts "$p/hosts-before"
printf 'Qualified live enrolled HTTPS and scoped withdrawal/finish on PR #95 only. Fixture VM retains private journal/registry and peer data until reclaim; no raw evidence uploaded.\n'
