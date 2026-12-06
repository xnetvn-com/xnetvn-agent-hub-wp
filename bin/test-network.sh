#!/usr/bin/env bash
# Run the multisite network checks inside the shared Remote Test Lab.
#
# The lab toolbox owns Docker and WordPress; this wrapper only forwards the
# caller's arguments to infra/remote/run-network.sh.
set -euo pipefail
exec python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" exec toolbox -- bash /work/infra/remote/run-network.sh "$@"
