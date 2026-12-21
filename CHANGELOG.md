# Changelog

## 2026.12.20.1
Soft memory limit per app: above it the app is slowed down and its memory reclaimed before it reaches its hard limit (memory.high, which Docker on Unraid cannot set). Settings page field next to the memory limit, and control.php set-soft-limit.

## 2026.11.24.1
Per-app CPU priority, read-only CPU pinning, per-app swap allowance and a command-line interface. CPU priority (Gets more CPU, Normal, Gives way, Gives way to everything) is saved as Docker's own --cpu-shares in the app's Unraid template (one copy, your other options and any custom number kept) and applied live with no restart; the live value is shown. Each app's CPU pinning is shown with a link to Unraid's own CPU Pinning page. The swap allowance (Unlimited, None or up to a size) is stored in Headroom's settings and written to the app's own control group, re-applied by the monitor whenever the app starts or the value drifts, read back, and any refusal is shown in the app's row. New /usr/local/emhttp/plugins/headroom/control.php (run as root, JSON in and out) lists containers with live read-backs (including reserved RAM and stop options) and sets memory limit, memory priority, CPU priority and swap limit with the same checks as the Settings page; its version command reports what it supports. See docs/HeadroomControl.md. Removing Headroom restores the original --cpu-shares and lifts swap limits. Settings gain an additive swap_limits entry; remove it before going back to an older version.

## 2026.11.21.1
Container memory limits now use Unraid's own Memory limit field on Unraid 7.4 and later. Headroom reads and writes the limit there and removes any older --memory option from Extra Parameters, so there is a single place to look. Existing limits are moved across automatically on update and whenever Headroom starts. Live limits are unchanged and no app restarts. Templates are backed up first, and any template that is ambiguous (for example a Memory field that disagrees with its --memory option) is left alone and reported. Unraid 7.3 and earlier keep saving limits as a --memory option.

## 2026.10.02.3
Full compressed swap no longer raises a warning on its own: with zram it is normal for swap to fill with rarely-used data while RAM is free, so the badge, dashboard and notification now need low available RAM (or real waiting-for-RAM pressure) as well, and a plain note explains the healthy case. The warning has a clear-down margin so it does not flap. Protection levels are renamed to match the plan card: Always protected, Keep running, Normal, Gives way first and Gives way before all. Saved settings are unchanged.

## 2026.10.02.2
Native Unraid memory controls with a compact, theme-aware interface. New RAM, compressed-memory and pressure gauges, focused app rows, expandable advanced controls and a lighter dashboard with top apps. Docker priority now lives in the saved Unraid template's --oom-score-adj flag; current priorities migrate automatically and apply live without restarting apps. The watcher repairs only genuine differences. Settings, memory limits, swap, core protections and opt-in safeguards are preserved. Phone layouts, reduced-motion support and visibility-aware polling keep the interface responsive. Original compressed swap is adopted without interruption; early stopping remains off by default.

## 2026.10.02.1
- First public Headroom release: native Settings page and Dashboard tile, with readable phone layouts.
- Automatic memory protection after container start, restart and recreation, VM start and core-service restart.
- Per-app whole-container stops are off by default; existing preferences and active compressed swap migrate safely.
- Live memory limits persist in Unraid templates, including verified clearing without a restart.
- ZFS ARC controls, RAM-disk awareness, bounded history, pressure warnings and kernel memory-kill reporting.
- Safe compressed/disk swap controls, owned next-boot PSI setting, backup and uninstall restoration.
- Optional early action is off, explicitly eligible only and SIGTERM-only without forced kills.
- Credit: based on / inspired by John White's unraid-plg-zram, used with permission.

