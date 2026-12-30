#!/usr/bin/env bash
# Sourced by the lab runners that restore a site in an EXIT trap.
#
# Bash runs the EXIT trap at once when a signal ends the runner, but it does
# not stop the driver. A driver that is still alive could then write its test
# settings over the restored ones. The driver therefore gets its own process
# group; the trap calls stop_driver before it restores anything.

driver_pid=''

# Print the processes of one group that still run; zombies do not count.
driver_group_members() {
  local group="$1" stat='' rest='' state='' member_group=''
  for stat in /proc/[0-9]*/stat; do
    rest="$(cat "$stat" 2>/dev/null)" || continue
    # The command name may hold spaces and brackets, so cut after the last one.
    read -r state _ member_group _ <<<"${rest##*) }"
    if [[ "$member_group" == "$group" && "$state" != 'Z' && "$state" != 'X' ]]; then
      stat="${stat#/proc/}"
      printf '%s\n' "${stat%/stat}"
    fi
  done
}

# Run one driver in its own process group and return its exit code.
run_driver() {
  local code=0
  setsid -- "$@" &
  driver_pid=$!
  wait "$driver_pid" || code=$?
  driver_pid=''
  return "$code"
}

# End the driver group. Returns 1 when a process survives, so that the caller
# reports the failure. A nested runner gets time to restore its own fixture.
stop_driver() {
  local group="$driver_pid" step=0
  trap '' INT TERM HUP
  [[ -n "$group" ]] || return 0
  driver_pid=''
  kill -TERM -- "-$group" 2>/dev/null || true
  for ((step = 0; step < 300; step++)); do
    [[ -n "$(driver_group_members "$group")" ]] || break
    sleep 0.2
  done
  if [[ -n "$(driver_group_members "$group")" ]]; then
    kill -KILL -- "-$group" 2>/dev/null || true
    sleep 1
  fi
  wait "$group" 2>/dev/null || true
  [[ -z "$(driver_group_members "$group")" ]] || return 1
  # A request that the driver already sent may still be running on the server.
  sleep 1
}

# A foreground step finishes first; then the runner exits through its trap.
trap 'exit 130' INT
trap 'exit 143' TERM
trap 'exit 129' HUP
