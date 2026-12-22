#!/usr/bin/env bash
set -eo pipefail

fixture=$(mktemp -d "$RUNNER_TEMP/symfony-file-guard.XXXXXXXX")
image=
cleanup() {
    if [[ -n "$image" ]]; then docker image rm "$image"; fi
    rmdir -- "$fixture"
}
trap cleanup EXIT
# A unique empty image is sufficient: the guard inspects mounts, never starts containers.
image=$(tar -cf - -T /dev/null | docker import --change 'CMD ["/unused"]' \
    --change "LABEL symfony.file-guard=${fixture##*/}" -)
"$FIGHT_TOOLING_LAUNCHER" run "$FIGHT_TOOLING_PAIR" 1 retirement,consumer-recheck,configured-mounts,protected-files \
    "$PWD/scripts/check-host-file-guard.php" "$fixture" "$image"
