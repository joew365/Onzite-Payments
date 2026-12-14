# Task 17f · Checkout hints and checkbox

14 December 2026 · Local checkout slice on `ecce819` plus workspace changes · [Original review](QA-17a-ui.md)

Both [approved checkout fixes](superpowers/plans/2026-12-14-17d-restore-and-checkout.md) passed focused checks. Email and comment placeholders now use the existing subtle text colour (#66716a). Edge measured 5.08:1 against white, up from 1.75:1. The resting field border stayed #BDC6BF.

The native checkbox remains 18 × 18 CSS pixels at the fixture font size. Its enclosing label supplies a 44 × 44 target. The translated wording still names the input through `aria-labelledby`. Keeping the wording outside the label leaves embedded links independent. No consent rules or scripts changed.

## Evidence and reproduction

Use the [17a setup](QA-17a-ui.md) with active synthetic sandbox views. The isolated workspace copy included untracked tests. WordPress HTTP and mail were intercepted. MariaDB used 127.0.0.1 port 34992. Headless Edge 159 used fresh profiles and intercepted requests. Both services were stopped.

1. Before editing, the new label assertion failed in `CheckoutDisclosureTest`. Edge flagged 18 low-contrast placeholder measurements and six 18 × 18 targets. After editing, the same browser checks passed and the focused PHP suite passed 9 tests with 55 assertions. Both changed PHP files passed lint.
2. At 320 × 568, 390 × 844 and 1440 × 900, render Required, Optional and Hidden in en, sv, es, fr and de. No page overflow occurred in 45 views. For the remaining checks use German with inline terms and separate cancellation and privacy links, all using synthetic local overlays.
3. Check both computed placeholder colours at full opacity against the white fields. Tab from email through comment to the visible checkbox. Space twice checks and clears it. Required alone gates Pay on the checkbox. Optional keeps Pay enabled. Hidden omits the checkbox and retains all three links.
4. Click one pixel inside each label corner, clearing via the centre after each click. Emulate touch four pixels inside the upper left corner to check and clear. Tab to each link, open with Enter and close with Escape. Repeat with touch activation. All 27 keyboard and 27 touch openings left consent unchecked or absent and preserved Pay state.

Ignored local evidence in `.test-runtime/task-17f/` includes `checkout.php`, `qa.mjs`, `touch.mjs`, `red.txt`, `green.txt`, `touch.txt` and screenshots. Edge used desktop layout at narrow widths. Physical devices, assistive technology and the deployed theme remain [staging checks](STAGING-CHECKS.md). Combined regression and independent review remain with the PM.
