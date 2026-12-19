#!/usr/bin/env bash
# TASK-00040 / PR #95 only. No local entry point or unattended failure cleanup.
set -Eeuo pipefail
shopt -s inherit_errexit
umask 077

base=82c8fb6a5165a8f206fc8609df4a3d2540112067
supplier_oid=b0894b3549a7ffb12238ecb785b5943ace813843
pack_oid=c312cac79f8872d5166f18c97ddb1b32ed904557
pack_sha=9ee539b749f173dc03b7551a4d77688f92003aad6f587a546d0cd923b599f975
node_image=node@sha256:55fb5f5a527ea2c5c4a95f963e48ef90aa38c7b346054fdc8ee9957a2b55d205
caps=runtime,runtime-workflow,ingress,ingress-workflow,retirement,consumer-recheck,configured-mounts,protected-files
zone=local.symfony-pr95.invalid
phase='runner and event admission'
hold() { printf 'HOLD [%s]: %s\n' "$phase" "$1" >&2; exit 1; }
trap 'printf "HOLD [%s]: assertion or command failed at line %s (exit %s); no automatic effect replay\n" "$phase" "$LINENO" "$?" >&2' ERR
require_kit() {
    jq -e 'type == "object" and . == {
      tag:"tooling-pilot-8ef3cbd", commit:"8ef3cbda3ba4a5e2d529721d8dc9594ab10c9957",
      manifest_sha256:"e5d5c66ec722796b72a34993ab1613ebd23d93fdbc2c918dcecfde1652f30f6b"}' >/dev/null
}
[[ ${GITHUB_ACTIONS:-}:${RUNNER_ENVIRONMENT:-}:${RUNNER_ARCH:-}:${RUNNER_OS:-}:${ImageOS:-} == true:github-hosted:X64:Linux:ubuntu24 && $(uname -m) == x86_64 ]] || hold 'standard GitHub-hosted Ubuntu 24.04 VM required'
if systemd-detect-virt --container --quiet || [[ -e /.dockerenv ]] || ! systemctl is-active --quiet docker; then
    hold 'host VM with its own system Docker service required'
fi
[[ ${GITHUB_EVENT_NAME:-}:${GITHUB_REPOSITORY:-} == pull_request:johnnickell/project-symfony && ${SUBJECT:-} =~ ^[a-f0-9]{40}$ ]] || hold 'exact same-repository PR event required'
jq -e --arg oid "$SUBJECT" '.action == "synchronize" and .number == 95 and .pull_request.draft
  and .pull_request.base.ref == "develop" and .pull_request.base.repo.full_name == "johnnickell/project-symfony"
  and .pull_request.head.repo.full_name == "johnnickell/project-symfony"
  and .pull_request.head.ref == "feature/task-00040-shared-php-tooling" and .pull_request.head.sha == $oid' "$GITHUB_EVENT_PATH" >/dev/null
[[ $(git rev-parse HEAD) == "$SUBJECT" && $(git rev-parse HEAD^) == "$base" && -z $(git status --porcelain) ]] || hold 'expected clean literal head directly atop the authorized base'
[[ $(git diff --name-only "$base" "$SUBJECT") == $'.github/fixtures/task-00040-hosted-ingress.sh\n.github/workflows/task-00040-hosted-ingress.yml' ]] || hold 'qualification commit contains unrelated paths'

if [[ $1 == preflight ]]; then
    require_kit <<< "${KIT:-}" || hold 'FIGHT_TOOLING_KIT must be the verified exact pilot override'
    printf 'PR #95 draft, exact subject %s, disposable Ubuntu 24.04 x64\n' "$SUBJECT"
    exit 0
fi
[[ $1 == qualify ]]
phase='verified native tooling pair'
jq -e '.source == "override" and .supplier_revision == null' <<< "$TOOLING_SELECTION" >/dev/null
jq -ec '.kit' <<< "$TOOLING_SELECTION" | require_kit
[[ $TOOLING_LAUNCHER:$TOOLING_PAIR == "$FIGHT_TOOLING_LAUNCHER:$FIGHT_TOOLING_PAIR" && -x $TOOLING_LAUNCHER && $TOOLING_PAIR =~ ^[a-f0-9]{64}$ ]]
export FIGHT_TOOLING_STORE=${TOOLING_LAUNCHER%/fight-tooling}
[[ $(realpath -e "$FIGHT_TOOLING_STORE") == "$FIGHT_TOOLING_STORE" && -O $FIGHT_TOOLING_STORE ]]
identity=$("$TOOLING_LAUNCHER" discover "$TOOLING_PAIR" 1 "$caps")
[[ $(jq -cS . <<< "$identity") == "$(jq -cS . <<< "$TOOLING_IDENTITY")" ]]
printf 'Verified native pair=%s identity=%s\n' "$TOOLING_PAIR" "$(jq -c . <<< "$identity")"

phase='exclusive VM Docker socket and free 80/443'
root=$(mktemp -d "${RUNNER_TEMP:?}/symfony-pr95.XXXXXXXX")
[[ $(realpath -e "$root") == "$root" && -O $root && $(stat -c %a "$root") == 700 ]]
mkdir "$root"/{home,config,docker,ca,proof}
p=$root/proof
export HOME=$root/home XDG_CONFIG_HOME=$root/config DOCKER_CONFIG=$root/docker CAROOT=$root/ca
APP_UID=$(id -u); APP_GID=$(id -g)
[[ $APP_UID -gt 0 && $APP_GID -gt 0 ]] || hold 'stock application image needs a non-root fixture writer'
export APP_UID APP_GID
unset DOCKER_CONTEXT DOCKER_TLS_VERIFY DOCKER_CERT_PATH COMPOSE_PROJECT_NAME COMPOSE_FILE
unset FIGHT_INGRESS_SUPPLIER CURL_CA_BUNDLE SSL_CERT_FILE SSL_CERT_DIR
sock=$(realpath -e /var/run/docker.sock)
[[ $sock == /run/docker.sock && -S $sock && $(stat -c %u "$sock") == 0 ]] || hold 'expected root-owned local Docker Unix socket'
# Match the stock provider's actual context readback, not just docker info.
export DOCKER_HOST=unix:///var/run/docker.sock
endpoint=$(docker context inspect --format '{{.Endpoints.docker.Host}}')
[[ $endpoint == "$DOCKER_HOST" && $(realpath -e "${endpoint#unix://}") == "$sock" ]] || hold 'stock context and local Unix socket disagree'
engine=$(docker info --format '{{.ID}}')
[[ -n $engine && $(docker info --format '{{.Name}}') == "$(hostname)" && $(docker info --format '{{.OSType}}') == linux ]] || hold 'Docker server is not the host VM daemon'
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
supplier_cli=$supplier/.git/fight-runtime-php/4ca44366c128abdde7a1ce8f26dfcde0f6d26e7c1a6f224f02c01dbdc0eeb35f
[[ -x $supplier_cli && -O $supplier_cli && ! -L $supplier_cli ]]
printf 'Ingress supplier=%s stock CLI=8.5.13 digest=%s\n' "$supplier_oid" "$(sha256sum < "$supplier_cli" | cut -d ' ' -f1)"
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
printf '127.0.0.1 %s %s %s %s # TASK-00040 PR95 isolated fixture\n' "$zone" "${host[selected]}" "${host[peer]}" "$unknown" | sudo -n tee -a /etc/hosts >/dev/null
for h in "$zone" "${host[selected]}" "${host[peer]}" "$unknown"; do
    [[ $(getent ahosts "$h" | cut -d ' ' -f1 | sort -u) == 127.0.0.1 ]] || hold "stock resolver did not return only loopback for $h"
done

phase='owned independent front door configured for loopback only'
[[ $(docker info --format '{{.ID}}') == "$engine" ]]
assert_empty
assert_free
"$ingress" setup --front-door independent > "$p/ingress-setup" 2>&1 || hold 'stock independent ingress setup refused'
model=$supplier/var/local-ingress/compose.json
jq -e --arg s "$supplier" '."x-fight-owner" == $s and ."x-fight-front-door" == "independent" and ."x-fight-https-port" == 443
    and .services.nginx.ports == ["127.0.0.1:80:80","127.0.0.1:443:443"]' "$model" >/dev/null
bridge=$(docker network inspect fight-local-ingress --format '{{.ID}} {{index .Labels "io.fight.ingress.owner"}}')
[[ ${bridge#* } == "$supplier" && -z $(docker ps -aq) ]]
"$ingress" certificate --certificate-action setup --consumer-root "$project" > "$p/leaf-setup" 2>&1 || hold 'stock leaf setup refused'
leaf=$supplier/var/local-ingress/certs/$zone/localhost.pem
cmp -s "$CAROOT/rootCA.pem" "$supplier/var/local-ingress/certs/rootCA.pem"
for h in "$zone" "${host[selected]}" "${host[peer]}" "$unknown"; do
    openssl verify -verify_hostname "$h" "$leaf" >/dev/null || hold "fixture leaf not trusted for $h"
done
leaf_digest=$(sha256sum < "$leaf")
# Native Linux does not translate runner-owned private binds to container root.
# Check the stock image under its actual capability set without opening listeners,
# starting an alternative gateway, or changing file modes to force admission.
phase='stock Nginx access to private supplier mounts on native Linux'
nginx_image=$(jq -er '.services.nginx | select(.user == "0:0" and .cap_drop == ["ALL"] and .cap_add == ["CHOWN","SETUID","SETGID"]) | .image | select(test("@sha256:[a-f0-9]{64}$"))' "$model")
if ! docker pull "$nginx_image" > "$p/nginx-image" 2>&1; then hold 'stock pinned supplier Nginx image unavailable'; fi
status=0
docker run --rm --network none --read-only --user 0:0 --cap-drop ALL --cap-add CHOWN --cap-add SETUID --cap-add SETGID \
    --mount "type=bind,src=$supplier/var/local-ingress/nginx.conf,dst=/etc/nginx/nginx.conf,readonly" \
    --mount "type=bind,src=$supplier/var/local-ingress/certs,dst=/etc/nginx/certs,readonly" \
    --entrypoint /bin/sh "$nginx_image" -c '(: < /etc/nginx/nginx.conf) || exit 41; (: < "$1") || exit 42' sh "/etc/nginx/certs/$zone/localhost-key.pem" \
    > "$p/nginx-access" 2>&1 || status=$?
case $status in
    0) ;;
    41) hold 'stock Nginx uid/capabilities cannot read nginx.conf on this native Linux bind; supplier must qualify its Linux mount access';;
    42) hold 'stock Nginx uid/capabilities cannot read the private project leaf key on this native Linux bind';;
    *) hold "stock Nginx no-listener mount access probe could not run (exit $status)";;
esac
phase='stock finish-qa prerequisites'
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
mkdir "$pack/out"
if ! docker run --rm --user "$APP_UID:$APP_GID" --env HOME=/tmp --mount "type=bind,src=$pack,dst=/src" \
    --workdir /src/client "$node_image" sh -eu -c '
        test "$(node --version):$(npm --version)" = v24.22.1:11.19.1
        npm ci --no-audit --no-fund
        npm run package-build
        npm pack ../packages/react --ignore-scripts --pack-destination ../out
    ' > "$p/pack.log" 2>&1; then
    hold 'pinned Node/npm, lock install or owning build/pack unavailable; supply the verified retained React archive'
fi
artifact=$pack/out/fight-react-0.1.0.tgz
[[ -f $artifact && ! -L $artifact ]] || hold 'owning packaging did not produce the expected archive'
actual=$(sha256sum < "$artifact"); actual=${actual%% *}
[[ $actual == "$pack_sha" ]] || hold "React archive SHA-256 $actual differs from the approved $pack_sha; supply the exact retained bytes"
for tree in "$selected" "$peer"; do
    install -D -m 600 "$artifact" "$tree/var/cache/account-pack/fight-react-0.1.0.tgz"
done
printf 'Approved React archive: source=%s sha256=%s\n' "$pack_oid" "$pack_sha"

phase='start only the admitted stock front door'
assert_free
"$ingress" up --bind-ports > "$p/ingress-up" 2>&1 || hold 'stock independent ingress failed to start on exact loopback listeners'
mapfile -t ingress_ids < <(docker ps -aq --filter label=com.docker.compose.project=fight-local-ingress)
[[ ${#ingress_ids[@]} == 2 ]]
docker inspect "${ingress_ids[@]}" | jq -e --arg s "$supplier" '
    all(.[]; .Config.Labels["io.fight.ingress.owner"] == $s and .State.Running) and
    ([.[] | select(.Config.Labels["com.docker.compose.service"] == "nginx") | .NetworkSettings.Ports | to_entries[]
        | .value[]? | [.HostIp,.HostPort]] | sort) == [["127.0.0.1","443"],["127.0.0.1","80"]]' >/dev/null

app() {
    local dir=$1; shift
    (cd "$dir" && umask 022 && FIGHT_INGRESS_SUPPLIER="$supplier" "$@")
}
curl_local() { curl --disable --noproxy '*' --silent --show-error --max-time 5 "$@"; }
start() {
    local n=$1 log=$p/$1-start tree=${path[$1]}
    if ! app "$tree" ./bin/up --worktree "$tree" --task TASK-00040 > "$log" 2>&1; then
        grep -E '^(Startup phase:|HTTPS readiness failed;|HTTPS asset readiness failed for |Installed Fight ingress|Cannot verify Symfony Console|Port [0-9]+ unavailable)' "$log" || :
        hold 'stock app startup failed; private output withheld; no replay'
    fi
    grep -Fx 'Startup phase: verified HTTPS application readiness' "$log"
    grep -Fx "Compose ready: ${compose[$n]} at https://${host[$n]}" "$log"
    [[ $(< "$tree/var/account/verified-origin") == "https://${host[$n]}" ]]
}
seed() {
    local n=$1 tree=${path[$1]}
    # A synthetic static payload in the existing served output directory, not a source change.
    printf 'symfony-pr95-%s-%s\n' "$n" "$SUBJECT" > "$p/$n-witness"
    install -m 644 "$p/$n-witness" "$tree/public/dist/hosted-fixture.txt"
    (umask 077; printf 'pr95-%s@example.invalid\n' "$n" > "$tree/var/account/first-admin")
    app "$tree" ./bin/console --env=local app:account:bootstrap --confirm --no-interaction > "$p/$n-bootstrap" 2>&1 || hold 'synthetic first-admin reservation failed; no delivery or retry'
    [[ $(< "$tree/var/account/first-admin") == "pr95-$n@example.invalid" ]]
    rm -- "$tree/var/account/first-admin"
}
probe() {
    local n=$1 origin=https://${host[$1]}
    curl_local --fail "$origin/" > "$p/$n-root"
    curl_local --fail "$origin/api/v1/auth/csrf" | jq -e '.data.proof | type == "string" and length > 0' >/dev/null
    curl_local --fail "$origin/dist/hosted-fixture.txt" | cmp -s - "$p/$n-witness"
    printf '%s exact default-trust HTTPS, CSRF and payload OK\n' "$n"
}
snapshot() {
    local n=$1 dest=$2 ids tree=${path[$1]} project_id=${compose[$1]}
    lookup "$tree" | cmp -s - "$p/$n-binding"
    ids=$(docker ps -aq --filter "label=com.docker.compose.project=$project_id")
    [[ -n $ids ]]
    # Docker-generated hexadecimal identifiers only; do not log inspect bodies.
    xargs docker inspect <<< "$ids" | jq -ceS --arg t "$tree" '
      select(all(.[]; .Config.Labels["io.fight.checkout"] == $t and .State.Running and
        (if .Config.Labels["com.docker.compose.service"] == "server" then .State.Health == null else .State.Health.Status == "healthy" end)))
      | map({id:.Id, service:.Config.Labels["com.docker.compose.service"], image:.Image, since:.State.StartedAt,
             volume:[.Mounts[] | select(.Type == "volume") | .Name]}) | sort_by(.service)
      | select(map(.service) == ["api","database","https","mercure","redis","server"])' > "$dest.services"
    app "$tree" ./bin/runtime docker compose exec -T database sh -ec '
        MYSQL_PWD=$(cat "$MYSQL_PASSWORD_FILE") mysql --protocol=TCP --host=127.0.0.1 \
            --user="$MYSQL_USER" --database="$MYSQL_DATABASE" --batch --skip-column-names \
            --execute="SELECT @@server_uuid, email, user_id, completed FROM account_first_admin WHERE id=1"
    ' > "$dest.db" 2> "$p/db-error"
    grep -Eq "^[a-f0-9-]{36}[[:space:]]pr95-$n@example\.invalid[[:space:]][a-f0-9-]{36}[[:space:]]1$" "$dest.db"
}
reject_tls() {
    local who=$1 status=0 code
    code=$(curl_local --output "$p/reject-body" --write-out '%{http_code}' "https://$who/dist/hosted-fixture.txt" 2> "$p/tls-error") || status=$?
    [[ $status == 35 && $code == 000 ]] || hold "expected TLS handshake rejection for $who, curl=$status HTTP=$code"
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

phase='two checkout-qualified HTTPS starts'
registry_sha=$(sha256sum < "$stats")
for n in selected peer; do
    lookup "${path[$n]}" | cmp -s - "$p/$n-binding"
    start "$n"
    seed "$n"
    probe "$n"
    snapshot "$n" "$p/$n-before"
done
[[ $(sha256sum < "$stats") == "$registry_sha" ]]

phase='TLS and mismatched binding refusals without fallback'
reject_tls "$unknown"
printf 'Unknown single-level name: TLS handshake rejected before HTTP\n'
code=$(curl_local --header "Host: ${host[peer]}" --output "$p/mismatch-body" --write-out '%{http_code}' "https://${host[selected]}/dist/hosted-fixture.txt")
[[ $code == 421 ]] || hold "expected HTTP 421 for verified SNI with mismatched peer Host, got $code"
if grep -Fq 'symfony-pr95-' "$p/mismatch-body"; then hold 'mismatched binding returned an app payload'; fi
status=0
app "$selected" ./bin/up --worktree "$selected" --task TASK-00038 > "$p/wrong-task" 2>&1 || status=$?
[[ $status == 1 ]] || hold "wrong TASK did not exit with expected refusal (exit $status)"
grep -Fq 'Fight returned an invalid binding for the selected checkout and TASK' "$p/wrong-task"
if "$ld" lookup --project-root "$project" --worktree "$selected" --expect-registry 00000000-0000-4000-8000-000000000000 > "$p/wrong-registry" 2>&1; then
    hold 'supplier accepted a different registry identity'
fi
[[ $(sha256sum < "$stats") == "$registry_sha" ]]
printf 'Verified TLS with mismatched HTTP authority: HTTP 421; wrong TASK and wrong registry refused without changing enrollment\n'

phase='stock scoped down, route withdrawal and peer preservation'
app "$selected" ./bin/down --worktree "$selected" > "$p/selected-down" 2>&1 || hold 'selected stock down refused'
no_containers selected
wait_withdrawal selected
lookup "$selected" | cmp -s - "$p/selected-binding"
probe peer
snapshot peer "$p/peer-after-down"
cmp -s "$p/peer-before.services" "$p/peer-after-down.services"
cmp -s "$p/peer-before.db" "$p/peer-after-down.db"
[[ $(sha256sum < "$stats") == "$registry_sha" && $(sha256sum < "$leaf") == "$leaf_digest" ]]

phase='stock restart with same binding, pair and durable database'
start selected
# Startup rebuilds dist. Reinstall the same synthetic probe output if it was cleared.
install -m 644 "$p/selected-witness" "$selected/public/dist/hosted-fixture.txt"
probe selected
snapshot selected "$p/selected-restarted"
cmp -s "$p/selected-before.db" "$p/selected-restarted.db"
[[ $(sha256sum < "$stats") == "$registry_sha" ]]
printf 'Exact stock restart recovered serving and original database UUID, synthetic admin row and binding; not an interrupted retirement test\n'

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

phase='selected binding retirement and independent stock finish-qa'
app "$selected" ./bin/down --worktree "$selected" > "$p/selected-final-down" 2>&1 || hold 'selected stock down refused after recovery'
no_containers selected
wait_withdrawal selected
retire_binding selected
# No supplier with-retirement injection: Symfony owns its finish guards and verifies absence itself.
app "$project" ./bin/runtime finish-qa --worktree "$selected" --oid "$SUBJECT" > "$p/selected-finish" 2>&1 || hold 'stock finish-qa held; preserve original locator and journal, do not force cleanup'
[[ ! -e $selected && ! -L $selected && ! -e $root/.worktrees/consumer/runtime/${compose[selected]} ]]
registrations=$(git -C "$project" worktree list --porcelain)
[[ $registrations != *"worktree $selected"* && $(git -C "$project" rev-parse "refs/heads/$ref") == "$SUBJECT" ]]
no_containers selected
selected_volumes=$(docker volume ls -q --filter "label=com.docker.compose.project=${compose[selected]}")
selected_networks=$(docker network ls -q --filter "label=com.docker.compose.project=${compose[selected]}")
images=$(docker image ls --format '{{.Repository}}')
[[ -z $selected_volumes && -z $selected_networks ]]
if grep -Exq "${compose[selected]}-(api|server)" <<< "$images"; then hold 'selected image tag remains'; fi
hash=$(printf '%s' "$selected" | sha256sum)
journal=$project/.runs/handoffs/runtime-retirement/${hash:0:64}.json
jq -e --arg path "$selected" --arg pair "$TOOLING_PAIR" --arg oid "$SUBJECT" --arg c "${compose[selected]}" \
    '.phase == "complete" and .mode == "qa" and .path == $path and .pair == $pair and .oid == $oid and .project == $c' "$journal" >/dev/null
"$ld" retirement "$(< "$p/selected-retirement-proof")" | jq -e '.state == "retired" and .cleanup == "removed"' >/dev/null
printf 'Selected checkout finished: source, registration, runtime, config and owned storage absent; exact QA ref and original pair journal retained\n'
probe peer
snapshot peer "$p/peer-after-finish"
cmp -s "$p/peer-before.services" "$p/peer-after-finish.services"
cmp -s "$p/peer-before.db" "$p/peer-after-finish.db"
[[ $(sha256sum < "$leaf") == "$leaf_digest" ]]
printf 'Peer binding, healthy container IDs/start times, volume identities and durable synthetic data unchanged\n'

phase='peer withdrawal and fixture-only supplier teardown'
app "$peer" ./bin/down --worktree "$peer" > "$p/peer-down" 2>&1 || hold 'peer stock down refused'
no_containers peer
wait_withdrawal peer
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
cmp -s "$CAROOT/rootCA.pem" "$trust"
sudo -n rm -- "$trust"
sudo -n update-ca-certificates > "$p/trust-remove.log" 2>&1
printf 'Qualified live enrolled HTTPS and scoped withdrawal/finish on PR #95 only. Fixture VM retains private journal/registry and peer data until reclaim; no raw evidence uploaded.\n'
