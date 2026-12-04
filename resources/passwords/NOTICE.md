# Offline common-password data

This is the unmodified `common.sha256` dataset from Fight Agent OS
[`cdee9f7d88058e05f97fb9714ea439ba99604869`](https://github.com/johnnickell/fight-agent-os/blob/cdee9f7d88058e05f97fb9714ea439ba99604869/resources/passwords/NOTICE.md).
Its source is **Probable-Wordlists** by **berzerk0**, specifically
[Top12Thousand-probable-v2.txt](https://github.com/berzerk0/Probable-Wordlists/blob/2df55facf06c7742f2038a8f6607ea9071596128/Real-Passwords/Top12Thousand-probable-v2.txt).
Fight Agent OS contributors (2026) folded ASCII case, hashed lines with SHA-256, deduplicated and sorted the results.
The [original manifest](manifest.json) pins that transformation and the retained bytes. Its script path refers to the
supplier checkout, not to a Symfony tool.

The adapted dataset is licensed under [CC BY-SA 4.0](https://creativecommons.org/licenses/by-sa/4.0/), not this
repository's code license. Retain this attribution, modification history and the [full license](CC-BY-SA-4.0.txt)
when redistributing it or an adaptation. No endorsement is implied. The file has no account identifiers or plaintext
passwords. This is a bounded local password-rejection check, not a comprehensive exposure check or independently
verified provenance for every historical source.
