<?php
/*
 * Unraid Swiss Manager - job orchestration. One lock, one dispatcher (the "tick"), events collected during a run and
 * announced once at the end (Unraid notifications + one combined Discord summary).
 */

function dau_ev($type, $name, $kind, array $x = []) { return ['type' => $type, 'name' => $name, 'kind' => $kind, 'ts' => dau_now()] + $x; }

function dau_sum_empty() {
  $z = ['updated' => 0, 'failed' => 0, 'skipped' => 0, 'available' => 0];
  return ['docker' => $z, 'plugins' => $z, 'os' => ['available' => null, 'version' => '', 'installed' => false]];
}

function dau_job_new($trigger, array $cfg, array $st) {
  return ['cfg' => $cfg, 'st' => $st, 'trigger' => $trigger, 'events' => [], 'sum' => dau_sum_empty(), 'ran' => [], 'reboot' => false];
}

/* progress for the web UI. "Sticky" fields (job, started, the steps of a longer flow) stay on every phase until they are replaced. */
function dau_sticky(array $x) { $GLOBALS['DAU_STICKY'] = $x + ($GLOBALS['DAU_STICKY'] ?? []); }
function dau_phase($txt, array $x = []) { $GLOBALS['DAU_PROG'] = ['running' => true, 'phase' => $txt, 'ts' => dau_now()] + $x + ($GLOBALS['DAU_STICKY'] ?? []); dau_progress($GLOBALS['DAU_PROG']); }
/** Move to the next step of what the current phase is doing. */
function dau_stage($stage) { if (empty($GLOBALS['DAU_PROG'])) return; $GLOBALS['DAU_PROG']['stage'] = $stage; $GLOBALS['DAU_PROG']['ts'] = dau_now(); dau_progress($GLOBALS['DAU_PROG']); }

function dau_hist(array &$J, $type, $name, $action, $res, $msgTrigger = '') {
  $h = $J['cfg']['history']['max_entries'];
  dau_history_add([
    'type' => $type, 'name' => $name, 'action' => $action, 'result' => $res['result'], 'started' => $res['started'], 'finished' => $res['finished'] ?: dau_now(),
    'prev' => $res['prev'] ?? null, 'new' => $res['new'] ?? null, 'verification' => $res['verification'] ?? null,
    'attempts' => $res['attempts'] ?? 1, 'error' => $res['error'] ?? '', 'trigger' => $J['trigger'],
    'message' => trim(($res['next'] ?? '') . (!empty($res['warnings']) ? ' Warnings: ' . implode(' ', $res['warnings']) : '')),      // low disk space or a failed optional backup must be visible in Activity, not only in the log
    'backup' => isset($res['backup']['kinds']) ? $res['backup']['kinds'] : null,
  ], $h);
}

/* ---------------- Docker ---------------- */

/**
 * opts: names (null = every container), update (bool, apply updates), manual (bool: user asked, policy/delay/window ignored),
 *       refresh (bool, default true).
 */
function dau_job_docker(array &$J, array $opts) {
  $cfg = $J['cfg']; $g = $cfg['global'];
  $manual = !empty($opts['manual']); $names = $opts['names'] ?? null;
  dau_phase('Checking Docker images');
  if (($opts['refresh'] ?? true) && !dau_docker_refresh()) dau_log('warn', 'docker', '-', 'check', 'warn', 'Could not refresh update status with Unraid; using the last known status.');
  $cs = dau_containers();
  if ($cs === null) { dau_log('warn', 'docker', '-', 'check', 'skip', 'The Docker service is not running.'); return; }
  $now = dau_now();
  dau_docker_track($J['st'], $cs, $now);
  $J['st']['summary']['containers'] = count($cs); $J['st']['summary']['docker_updates'] = count(array_filter($cs, function ($x) { return $x['update'] === true; })); $J['st']['summary']['at'] = $now;
  $todo = [];
  foreach ($cs as $c) {
    $n = $c['name'];
    if ($names !== null && !in_array($n, $names, true)) continue;
    $cc = dau_container_cfg($cfg, $n);
    $silent = empty($g['notify']) || empty($cc['notify']);
    $ev = dau_docker_eval($cfg, $J['st'], $c, $now, $manual);
    if ($c['update'] === true && $c['managed'] && ($cc['policy'] !== 'ignore' || $manual)) {
      $J['sum']['docker']['available']++;
      if (($J['st']['docker']['notified'][$n] ?? '') !== (string)$c['remote']) {
        $J['st']['docker']['notified'][$n] = (string)$c['remote'];
        $J['events'][] = dau_ev('docker', $n, 'available', ['installed' => dau_short_digest($c['local']), 'available' => dau_short_digest($c['remote']),
          'reason' => $ev['state'] === 'ready' ? '' : $ev['reason'], 'silent' => $silent]);
      }
    }
    if (empty($opts['update'])) continue;
    if ($ev['state'] === 'ready') { $todo[] = [$c, $ev, $silent]; continue; }
    if ($manual && $c['update'] !== false) { $J['sum']['docker']['skipped']++; $J['events'][] = dau_ev('docker', $n, 'skipped', ['reason' => $ev['reason'], 'silent' => $silent]); }
    elseif (in_array($ev['state'], ['waiting_delay', 'window_closed', 'retry_wait'], true)) {
      $at = $ev['state'] === 'window_closed' ? dau_window_next_open($g['window'], $now) : $ev['eta'];
      if ($at) $J['st']['docker']['deferred'][$n] = ['at' => (int)$at];
    } elseif ($ev['state'] === 'approval' || $ev['state'] === 'retry_exhausted') { $J['sum']['docker']['skipped']++; }
  }
  $i = 0; $total = count($todo);
  $todo = dau_docker_order($todo, $cfg);          // "update after" dependencies first
  if ($todo && !dau_bk_before_update($J, 'Docker')) { $J['sum']['docker']['skipped'] += count($todo); $todo = []; }      // a required backup failed: install nothing
  $failedNow = []; $todo = array_values($todo); $ahead = [];
  foreach ($todo as $pos => list($c, $ev, $silent)) {
    if (dau_stop_requested()) { dau_log('warn', 'job', '-', 'stop', 'info', 'Stopped on request; remaining containers were not updated.'); break; }
    $n = $c['name'];
    $bad = array_values(array_filter((array)dau_container_cfg($cfg, $n)['after'], function ($d) use ($failedNow) { return !empty($failedNow[$d]); }));
    if ($bad) {      // a container this one depends on did not update: leave this one alone for now
      $J['sum']['docker']['skipped']++; $J['events'][] = dau_ev('docker', $n, 'skipped', ['reason' => 'It should update after ' . implode(', ', $bad) . ', which did not update successfully.', 'silent' => $silent]);
      dau_log('warn', 'docker', $n, 'update', 'skip', 'dependency failed: ' . implode(', ', $bad));
      continue;
    }
    dau_docker_pull_ahead($cfg, $todo, $pos, $ahead);
    if ($i++ > 0 && !$manual && (int)$g['delay'] > 0) dau_sleep((int)$g['delay']);      // the pause is for scheduled runs; not when you clicked Update
    $c['allow_major'] = in_array($n, (array)($opts['allow_major'] ?? []), true);
    dau_phase("Updating $n", ['done' => $i - 1, 'total' => $total, 'current' => $n, 'steps' => dau_docker_steps($cfg, $n), 'stage' => '']);
    dau_mark_current($J['st'], 'docker', $n, dau_now(), ['was_running' => $c['state'] === 'running']);
    $res = dau_docker_update($cfg, $n, $c);
    dau_clear_current($J['st']);
    unset($J['st']['docker']['deferred'][$n]);
    $J['ran'][] = $n;
    $x = ['installed' => dau_short_digest($res['prev']['digest']) ?: $res['prev']['id'], 'available' => dau_short_digest($res['new']['digest']) ?: $res['new']['id'],
          'duration' => $res['finished'] - $res['started'], 'verification' => $res['verification']['detail'] ?? null, 'stage' => $res['stage'], 'error' => $res['error'], 'next' => $res['next'], 'silent' => $silent];
    if ($res['result'] === 'updated') {
      dau_stats_record($J['st'], 'docker', true, $x['duration'], $n); unset($J['st']['docker']['retry'][$n], $J['st']['docker']['notified'][$n], $J['st']['docker']['major'][$n]);
      if (!empty($res['rollback'])) $J['st']['docker']['rollback'][$n] = $res['rollback'];
      if (!empty($res['versions']['from']) || !empty($res['versions']['to'])) $x['versions'] = ($res['versions']['from'] ?: '?') . ' -> ' . ($res['versions']['to'] ?: '?');
      unset($J['st']['docker']['skipped'][$n]);
      $J['sum']['docker']['updated']++; $J['events'][] = dau_ev('docker', $n, 'updated', $x);
      $J['st']['summary']['docker_updates'] = max(0, (int)$J['st']['summary']['docker_updates'] - 1);
      dau_hist($J, 'docker', $n, 'update', $res); dau_log('info', 'docker', $n, 'update', 'ok', ($res['verification']['result'] ?? '') . ' ' . implode(' | ', $res['warnings']));
    } elseif ($res['result'] === 'unchanged') {
      unset($J['st']['docker']['retry'][$n]); dau_log('info', 'docker', $n, 'update', 'skip', 'Already running the newest image.');
    } elseif ($res['result'] === 'blocked') {
      $failedNow[$n] = true;
      $J['sum']['docker']['skipped']++;
      if (($res['stage'] ?? '') === 'impact') $J['st']['docker']['major'][$n] = ['from' => $res['major']['from'], 'to' => $res['major']['to'], 'remote' => (string)$c['remote']];
      $J['events'][] = dau_ev('docker', $n, ($res['stage'] ?? '') === 'impact' ? 'major_jump' : 'blocked', ['reason' => $res['error']] + $x);
      dau_hist($J, 'docker', $n, 'update', $res); dau_log('warn', 'docker', $n, 'update', 'blocked', $res['error']);
    } else {
      $kind = 'failed'; $rn = 0;
      if (!$manual) {
        $r = dau_docker_retry_after_failure($cfg, $J['st'], $n, $c, $res, dau_now());
        $rn = (int)($J['st']['docker']['retry'][$n]['attempts'] ?? 0);
        if ($r === 'scheduled') { $kind = 'retrying'; $x['retry'] = $rn . '/' . (int)$g['retry']['max']; $x['next'] = 'Next attempt in ' . (int)$g['retry']['interval_min'] . ' min. ' . $res['next']; $J['st']['docker']['deferred'][$n] = ['at' => (int)$J['st']['docker']['retry'][$n]['next_at']]; }
        elseif ($r === 'exhausted') { $kind = 'retry_exhausted'; $x['retry'] = ($rn - 1) . ' retries used'; }
      }
      $res['attempts'] = max(1, $rn);
      dau_stats_record($J['st'], 'docker', false, 0, $n); $failedNow[$n] = true;
      $J['sum']['docker']['failed']++; $J['events'][] = dau_ev('docker', $n, $kind, $x);
      dau_hist($J, 'docker', $n, 'update', $res); dau_log('error', 'docker', $n, 'update', 'fail', $res['stage'] . ': ' . $res['error'], $rn);
    }
    dau_state_save($J['st']);
  }
}

/** Go back to the image a container used before its last update (see dau_docker_rollback). */
function dau_job_rollback(array &$J, $name) {
  dau_phase("Rolling back $name", ['current' => $name]);
  dau_mark_current($J['st'], 'docker', $name, dau_now());
  $res = dau_docker_rollback($J['cfg'], $J['st'], $name);
  dau_clear_current($J['st']);
  $x = ['installed' => $res['prev']['digest'] ?? '', 'available' => $res['new']['digest'] ?? '', 'duration' => $res['finished'] - $res['started'], 'verification' => $res['verification']['detail'] ?? null, 'stage' => $res['stage'], 'error' => $res['error'], 'next' => $res['next']];
  $J['events'][] = dau_ev('docker', $name, $res['result'] === 'rolled_back' ? 'rolled_back' : 'rollback_failed', $x);
  if ($res['result'] === 'rolled_back') $J['sum']['docker']['updated']++; else $J['sum']['docker']['failed']++;
  dau_hist($J, 'docker', $name, 'rollback', $res);
  dau_log($res['result'] === 'rolled_back' ? 'info' : 'error', 'docker', $name, 'rollback', $res['result'], $res['error']);
  dau_state_save($J['st']);
}

/* ---------------- Plugins ---------------- */

function dau_job_plugins(array &$J, array $opts) {
  $cfg = $J['cfg']; $pc = $cfg['plugins']; $now = dau_now();
  $pre = $opts['pre'] ?? null;      // pre-OS workflow: 'auto' = only plugins whose policy is auto, 'all' = every plugin that is not ignored; delay/window/master switch are bypassed
  $manual = !empty($opts['manual']) || $pre !== null; $names = $opts['names'] ?? null;
  dau_phase('Checking plugins');
  $inst = dau_plugins_installed();
  $scope = $names === null ? $inst : array_intersect_key($inst, array_flip($names));      // updating chosen plugins asks only about those; what is known about the others stays
  $chk = dau_plugins_check_all($cfg, $scope);
  if ($names === null) {
    $J['st']['plugins']['last_check'] = $now;
    if (count($chk['errors']) < count($inst) || !$inst) $J['st']['plugins']['last_check_ok'] = $now;
    $J['st']['plugins']['last_error'] = $chk['errors'] ? count($chk['errors']) . ' plugin(s) could not be checked' : '';
  } else $chk['avail'] += array_intersect_key(array_diff_key($J['st']['plugins']['available'], $scope), $inst);
  foreach ($chk['errors'] as $f => $e) dau_log('warn', 'plugin', $f, 'check', 'fail', $e);
  dau_plugins_track($J['st'], $chk['avail'], $now);
  $J['st']['plugins']['available'] = $chk['avail'];
  $J['st']['summary']['plugin_updates'] = count($chk['avail']);
  foreach ($chk['avail'] as $f => $latest) { if (isset($scope[$f])) { $nt = dau_plugin_notes($f, $inst[$f]['version']); if ($nt !== '') $J['st']['plugins']['notes'][$f] = $nt; } }
  $next = 0; $todo = [];
  foreach ($chk['avail'] as $f => $latest) {
    if ($names !== null && !in_array($f, $names, true)) continue;
    $p = $inst[$f]; $policy = dau_plugin_policy($cfg, $f);
    if ($pre !== null && ($p['self'] || $policy === 'ignore' || ($pre === 'auto' && $policy !== 'auto') || ($J['st']['plugins']['skipped'][$f] ?? '') === $latest)) continue;
    $ev = dau_plugin_eval($cfg, $J['st'], $p, $latest, $now, $manual);
    if ($policy !== 'ignore' || $manual) {
      $J['sum']['plugins']['available']++;
      if (($J['st']['plugins']['notified'][$f] ?? '') !== $latest) {
        $J['st']['plugins']['notified'][$f] = $latest;
        $J['events'][] = dau_ev('plugin', $p['name'], 'available', ['installed' => $p['version'], 'available' => $latest, 'notes' => dau_clip($J['st']['plugins']['notes'][$f] ?? '', 600), 'reason' => in_array($ev['state'], ['ready', 'notify_only', 'self'], true) ? '' : $ev['reason']]);
      }
    }
    if (empty($opts['update'])) continue;
    if ($ev['state'] === 'ready') $todo[] = [$p, $latest];
    elseif ($manual) { $J['sum']['plugins']['skipped']++; $J['events'][] = dau_ev('plugin', $p['name'], 'skipped', ['reason' => $ev['reason']]); }
    elseif (in_array($ev['state'], ['waiting_delay', 'window_closed'], true)) {
      $at = $ev['state'] === 'window_closed' ? dau_window_next_open($pc['window'], $now) : $ev['eta'];
      if ($at && (!$next || $at < $next)) $next = (int)$at;
    }
  }
  $J['st']['plugins']['deferred_at'] = $next;
  if ($todo && !dau_bk_before_update($J, 'plugin')) { $J['sum']['plugins']['skipped'] += count($todo); $todo = []; }
  $i = 0;
  foreach ($todo as list($p, $latest)) {
    if (dau_stop_requested()) break;
    if ($i++ > 0 && !$manual && (int)$pc['delay'] > 0) dau_sleep((int)$pc['delay']);      // scheduled runs only
    dau_phase('Updating plugin ' . $p['name'], ['current' => $p['name']]);
    dau_mark_current($J['st'], 'plugin', $p['name'], dau_now());
    $res = dau_plugin_update($cfg, $p, $latest);
    dau_clear_current($J['st']);
    $x = ['installed' => $p['version'], 'available' => $latest, 'duration' => $res['finished'] - $res['started'], 'verification' => $res['verification']['detail'] ?? null, 'stage' => $res['stage'], 'error' => $res['error'], 'next' => $res['next']];
    if ($res['result'] === 'updated') { dau_stats_record($J['st'], 'plugin', true, $x['duration'], $p['name']); $J['sum']['plugins']['updated']++; $J['events'][] = dau_ev('plugin', $p['name'], 'updated', $x); unset($J['st']['plugins']['notified'][$p['file']], $J['st']['plugins']['available'][$p['file']]); $J['st']['summary']['plugin_updates'] = count($J['st']['plugins']['available']); }
    elseif ($res['result'] === 'blocked') {
      $J['sum']['plugins']['skipped']++; $J['st']['plugins']['blocked'][$p['file']] = ['version' => $latest, 'reason' => $res['error']];
      $J['events'][] = dau_ev('plugin', $p['name'], 'blocked', ['reason' => $res['error']] + $x);
    } else { dau_stats_record($J['st'], 'plugin', false, 0, $p['name']); $J['sum']['plugins']['failed']++; $J['events'][] = dau_ev('plugin', $p['name'], 'failed', $x); }
    dau_hist($J, 'plugin', $p['name'], 'update', $res);
    dau_log($res['result'] === 'updated' ? 'info' : 'error', 'plugin', $p['name'], 'update', $res['result'], $res['error']);
    dau_state_save($J['st']);
  }
}

/* ---------------- OS ---------------- */

function dau_job_os(array &$J, array $opts = []) {
  $cfg = $J['cfg']; $now = dau_now(); $manual = !empty($opts['manual']);
  dau_phase('Checking for an Unraid OS update');
  $chk = dau_os_check();
  $ev = dau_os_process($J['st'], $chk, $now);
  foreach ($ev as $e) $J['events'][] = dau_ev('os', 'Unraid OS', $e['kind'], $e);
  $os = $J['st']['os'];
  $J['sum']['os'] = ['available' => $chk['ok'] ? ($os['available'] !== null) : null, 'version' => (string)$os['available'], 'installed' => false];
  dau_log($chk['ok'] ? 'info' : 'warn', 'os', '-', 'check', $chk['ok'] ? 'ok' : 'fail', $chk['ok'] ? ('latest ' . $chk['latest']) : $chk['error']);
  $J['st']['os']['deferred_at'] = 0;
  if (empty($opts['install']) || !$chk['ok']) return;
  $reboot = $manual ? !empty($opts['reboot']) : ($cfg['os']['mode'] === 'install_reboot');
  if (!empty($opts['skip_pre']) && is_array($J['st']['os']['workflow'] ?? null)) $reboot = !empty($J['st']['os']['workflow']['reboot']);
  $e = dau_os_eval($cfg, $J['st'], $now, $manual);
  $latest = (string)$J['st']['os']['available'];
  if (!empty($opts['skip_pre']) && $e['state'] === 'awaiting_confirmation') $e['state'] = 'ready';
  if ($e['state'] === 'ready') {
    $why = dau_os_feed_block($latest);       // before the pre-OS maintenance, which would otherwise update plugins for an install that cannot happen
    if ($why !== '') {
      if (!$manual) $J['st']['os']['attempted'] = ['version' => $latest, 'result' => 'blocked', 'reason' => dau_clip($why, 200), 'at' => dau_now()];
      $J['events'][] = dau_ev('os', 'Unraid OS', 'os_install_failed', ['installed' => dau_os_version(), 'available' => $latest, 'stage' => 'check', 'error' => $why, 'next' => 'Install it from Tools > Update OS.']);
      dau_log('warn', 'os', 'Unraid OS', 'install', 'blocked', $why);
      return;
    }
    $w = dau_os_workflow($J, $latest, ['manual' => $manual, 'reboot' => $reboot, 'plugins' => $opts['pre_plugins'] ?? null, 'docker' => $opts['pre_docker'] ?? null, 'skip_pre' => !empty($opts['skip_pre'])]);
    if ($w !== 'proceed') return;
    dau_phase('Installing Unraid ' . $latest, ['current' => 'Unraid OS', 'stage' => 'install']);
    dau_mark_current($J['st'], 'os', 'Unraid OS', dau_now());
    $res = dau_os_install($cfg, $latest);
    dau_clear_current($J['st']);
    $x = ['installed' => $res['prev']['version'], 'available' => $latest, 'duration' => $res['finished'] - $res['started'], 'verification' => $res['verification']['detail'] ?? null, 'stage' => $res['stage'], 'error' => $res['error'], 'next' => $res['next']];
    if ($res['result'] === 'staged') {
      $J['st']['os']['pending'] = ['from' => $res['prev']['version'], 'to' => $latest, 'at' => dau_now(), 'reboot' => false];
      $J['sum']['os']['installed'] = true;
      $J['events'][] = dau_ev('os', 'Unraid OS', 'os_staged', $x);
    } else {
      $J['st']['os']['attempted'] = ['version' => $latest, 'result' => $res['result'], 'reason' => dau_clip($res['error'], 200), 'at' => dau_now()];
      dau_stats_record($J['st'], 'os', false, 0, 'Unraid OS');
      $J['events'][] = dau_ev('os', 'Unraid OS', 'os_install_failed', $x);
    }
    dau_hist($J, 'os', 'Unraid OS', 'update', $res);
    dau_log($res['result'] === 'staged' ? 'info' : 'error', 'os', 'Unraid OS', 'install', $res['result'], $res['error']);
    dau_state_save($J['st']);
    if ($res['result'] !== 'staged') return;
    $e['state'] = 'staged';
  } elseif ($e['state'] === 'waiting_delay' && !$manual) {
    $J['st']['os']['deferred_at'] = (int)$e['eta'];
  } elseif ($e['state'] === 'window_closed' && !$manual) {
    $J['st']['os']['deferred_at'] = (int)dau_window_next_open($cfg['os']['window'], $now);
  }
  if ($e['state'] !== 'staged' || !$reboot) return;
  /* reboot step: only for a release that is installed and waiting; at most once per version when automatic */
  $os =& $J['st']['os'];
  if (!$manual) {
    if ($os['rebooted_for'] === $latest) return;
    if (!dau_window_open($cfg['os']['window'], $now)) { $os['deferred_at'] = (int)dau_window_next_open($cfg['os']['window'], $now); return; }
  }
  $safe = dau_os_reboot_safe();
  if (!$safe['ok']) {
    if (!$manual) $os['deferred_at'] = $now + 1800;
    if ($os['reboot_notified'] !== $latest . '|' . $safe['reason']) {
      $os['reboot_notified'] = $latest . '|' . $safe['reason'];
      $J['events'][] = dau_ev('os', 'Unraid OS', 'os_reboot_blocked', ['installed' => $os['installed'], 'available' => $latest, 'reason' => $safe['reason'], 'next' => $manual ? 'Reboot when it is safe, from the Unraid main menu.' : 'Will try again in 30 minutes (inside the maintenance window).']);
    }
    dau_log('warn', 'os', 'Unraid OS', 'reboot', 'postponed', $safe['reason']);
    return;
  }
  $os['rebooted_for'] = $latest;
  if (is_array($os['pending'])) $os['pending']['reboot'] = true;
  $J['reboot'] = true;
  $J['events'][] = dau_ev('os', 'Unraid OS', 'os_rebooting', ['installed' => $os['installed'], 'available' => $latest, 'next' => 'The server restarts now. After it is back, the new version is checked and reported.']);
  dau_log('info', 'os', 'Unraid OS', 'reboot', 'requested', 'rebooting to finish ' . $latest);
}

/* ---------------- notifications ---------------- */

function dau_job_finish(array &$J) {
  $cfg = $J['cfg']; $sum = $J['sum'];
  /* quiet hours: everything that is not urgent waits in a queue and goes out after the quiet period */
  list($ev, $hold) = dau_quiet_split($cfg, $J['events'], dau_now());
  if ($hold) {
    foreach ($hold as $h) $J['st']['queue'][] = $h;
    $sumSend = dau_sum_empty();
    dau_log('info', 'notify', '-', 'quiet', 'hold', count($hold) . ' notification(s) held until quiet hours end');
  } else $sumSend = $sum;
  $failed = $sum['docker']['failed'] + $sum['plugins']['failed'];
  foreach ($ev as $e) if ($e['type'] === 'backup' && $e['kind'] === 'backup_failed') $failed++;
  foreach ($ev as $e) if ($e['type'] === 'os' && in_array($e['kind'], ['os_install_failed', 'os_unverified', 'os_prereq_failed'], true)) $failed++;
  $sum['status'] = $failed ? 'failed' : (($sum['docker']['skipped'] + $sum['plugins']['skipped']) ? 'warnings' : 'ok');
  $sum['trigger'] = $J['trigger'];
  /* Unraid's own notification center */
  $nu = $cfg['notify_unraid']; $sent = 0; $more = 0;
  foreach ($ev as $e) {
    $important = $e['type'] === 'os' && in_array($e['kind'], ['os_staged', 'os_rebooting', 'os_reboot_blocked', 'os_install_failed', 'os_verified', 'os_unverified', 'os_awaiting', 'os_prereq_failed', 'os_aborted'], true);   // reboots and failed installs are never silent
    if (!empty($e['silent']) || !empty($e['silent_native']) || (!$important && empty($nu[['docker' => 'docker', 'plugin' => 'plugins', 'os' => 'os', 'cleanup' => 'docker', 'backup' => 'docker'][$e['type']]]))) continue;
    if ($sent >= 8) { $more++; continue; }
    $label = dau_type_label($e['type']) . ' ' . $e['name'];
    $map = ['available' => ['update available', 'normal'], 'updated' => ['updated', 'normal'], 'failed' => ['update FAILED', 'alert'], 'retrying' => ['update failed, will retry', 'warning'],
            'retry_exhausted' => ['update failed, retries used up', 'alert'], 'blocked' => ['update not applied', 'warning'], 'skipped' => ['update skipped', 'normal'],
            'os_withdrawn' => ['update withdrawn', 'normal'], 'os_check_failed' => ['update check failed', 'warning'], 'os_installed' => ['now installed', 'normal'],
            'os_staged' => ['update installed, reboot needed', 'warning'], 'os_rebooting' => ['rebooting to finish the update', 'warning'], 'os_reboot_blocked' => ['reboot postponed', 'warning'],
            'os_install_failed' => ['update FAILED, nothing was rebooted', 'alert'], 'os_workflow_started' => ['pre-update maintenance started', 'normal'], 'os_workflow_done' => ['pre-update checks passed', 'normal'],
            'os_awaiting' => ['waiting for your confirmation', 'warning'], 'os_prereq_failed' => ['update STOPPED, a prerequisite failed', 'alert'], 'os_aborted' => ['update aborted', 'warning'], 'rolled_back' => ['rolled back to the earlier image', 'warning'], 'removed' => ['removed', 'normal'], 'remove_failed' => ['removal FAILED', 'alert'], 'recovered' => ['interrupted job recovered', 'alert'], 'backup_done' => ['backup completed', 'normal'], 'backup_failed' => ['backup FAILED', 'alert'], 'restore_done' => ['restored', 'normal'], 'restore_failed' => ['restore FAILED', 'alert'], 'rollback_failed' => ['rollback FAILED', 'alert'], 'major_jump' => ['major version update held back', 'warning'], 'cleanup_report' => ['space you can free', 'normal'], 'cleanup_auto' => ['Smart cleanup (safe) done', 'normal'], 'cleanup_auto_failed' => ['Smart cleanup (safe) had problems', 'warning'], 'os_verified' => ['update verified after reboot', 'normal'], 'os_unverified' => ['update is NOT active after reboot', 'alert']];
    list($t, $imp) = $map[$e['kind']] ?? [$e['kind'], 'normal'];
    $d = trim(($e['installed'] ?? '') && ($e['available'] ?? '') ? $e['installed'] . ' -> ' . $e['available'] : '');
    $d .= ' ' . (($e['error'] ?? '') ?: ($e['reason'] ?? '')) . ($e['type'] === 'cleanup' ? ' ' . ($e['detail'] ?? '') : '') . (!empty($e['next']) && $e['type'] === 'os' ? ' ' . $e['next'] : '');
    dau_unraid_notify("$label: $t", trim($d), $imp, $e['type'] === 'os' ? '/Tools' : ($e['type'] === 'plugin' ? '/Plugins' : (in_array($e['type'], ['cleanup', 'backup'], true) ? '/Settings/UnraidSwissManager' : '/Docker')));
    $sent++;
  }
  if ($more) dau_unraid_notify("Unraid Swiss Manager: $more more notification(s)", 'See the plugin\'s Activity tab.', 'normal', '/Settings/UnraidSwissManager');
  /* Discord (never fails the job) */
  $sumSend['status'] = $sum['status']; $sumSend['trigger'] = $sum['trigger'];
  try { $d = dau_discord_dispatch($cfg, $J['st'], array_values($ev), $sumSend); }
  catch (Throwable $e) { dau_log('warn', 'discord', '-', 'send', 'fail', $e->getMessage()); }
  $J['st']['last_run'] = dau_now(); $J['st']['last_trigger'] = $J['trigger'];
  $J['st']['last_result'] = ['docker' => $sum['docker'], 'plugins' => $sum['plugins'], 'status' => $sum['status'], 'ts' => dau_now()];
  dau_state_save($J['st']);
}

/* ---------------- cleanup report (looks only; deletes nothing except quarantine that outlived its time, if you set one) ---------------- */

function dau_cleanup_due(array $cfg, array $st, $now) {
  if (empty($cfg['appdata']['report']) && empty($cfg['appdata']['auto_clean']) && empty($cfg['appdata']['auto_tidy']) && (int)($cfg['appdata']['purge_days'] ?? 0) < 1) return false;
  return $now - (int)($st['cleanup']['at'] ?? 0) >= 86400;
}

/** Smart cleanup (safe) without a person: every item marked Safe, folders always to quarantine. Never "Check first" items. */
function dau_cleanup_auto(array $cfg) {
  $res = ['done' => [], 'failed' => [], 'size' => 0];
  $a = dau_appdata_scan($cfg);
  if (!empty($a['ok'])) {
    $ids = []; $size = []; foreach ($a['orphans'] as $o) if ($o['status'] === 'eligible') { $ids[] = $o['id']; $size[$o['name']] = $o['size']; }
    if ($ids) {
      $r = dau_appdata_run($ids, 'quarantine', false, false);
      foreach ($r['done'] ?? [] as $n) { $res['done'][] = 'Folder ' . $n . ' (to quarantine)'; }
      foreach (array_merge($r['failed'] ?? [], empty($r['ok']) ? [['what' => 'appdata folders', 'why' => $r['error'] ?? 'failed']] : []) as $f) $res['failed'][] = $f;
    }
  }
  $d = dau_cleanup_scan(true);
  if (!empty($d['ok'])) {
    $imgs = []; $vols = [];
    foreach ($d['images'] as $i) if ($i['status'] === 'eligible') $imgs[] = $i['id'];
    foreach ($d['volumes'] ?? [] as $v) if ($v['status'] === 'eligible') $vols[] = $v['name'];
    $cache = !empty($d['cache']);
    if ($imgs || $vols || $cache) {
      $r = dau_cleanup_run($imgs, [], $vols, false, $cache);
      foreach ($r['removed'] ?? [] as $n) $res['done'][] = ucfirst($n);
      foreach ($r['failed'] ?? [] as $f) $res['failed'][] = $f;
      $res['size'] += (int)($r['size_removed'] ?? 0);
    }
  }
  return $res;
}

/**
 * Tidy-up after app builds, every day: nameless images and older copies of images built here (never a downloaded image) that no container uses
 * (at least an hour old, so a build that is still running keeps its image; the newest copy of each app is kept for a rollback),
 * empty volumes, and build cache not used for a week. Never folders, never an image that can only be told apart by a person.
 */
function dau_cleanup_tidy() {
  $d = dau_cleanup_scan();
  if (empty($d['ok'])) return ['done' => [], 'failed' => [], 'size' => 0];
  $cut = time() - 3600; $imgs = []; $vols = [];
  foreach ($d['images'] as $i) if ($i['status'] === 'eligible' && (!empty($i['dangling']) || (!empty($i['older']) && !empty($i['local']))) && (int)($i['ts'] ?? 0) > 0 && (int)$i['ts'] < $cut) $imgs[] = $i['id'];
  foreach ($d['volumes'] ?? [] as $v) if ($v['status'] === 'eligible' && !empty($v['empty'])) $vols[] = $v['name'];
  $r = dau_cleanup_run($imgs, [], $vols, false, 'old');
  return ['done' => array_map('ucfirst', $r['removed'] ?? []), 'failed' => $r['failed'] ?? [], 'size' => (int)($r['size_removed'] ?? 0)];
}

function dau_job_cleanup(array &$J) {
  $cfg = $J['cfg']; $prev = $J['st']['cleanup']; $now = dau_now();
  try {
    dau_quarantine_expire($cfg);
    if (!empty($cfg['appdata']['auto_tidy'])) {
      $t = dau_cleanup_tidy();
      if ($t['done'] || $t['failed']) {
        dau_history_add(['type' => 'cleanup', 'name' => 'Automatic tidy-up after builds', 'action' => 'cleanup', 'result' => $t['failed'] ? 'failed' : 'cleaned', 'started' => $now, 'finished' => dau_now(), 'trigger' => 'scheduled',
          'message' => implode(', ', array_slice($t['done'], 0, 8)) . (count($t['done']) > 8 ? ' and ' . (count($t['done']) - 8) . ' more' : '') . ($t['size'] ? ' (about ' . dau_bytes_text($t['size']) . ')' : ''),
          'error' => $t['failed'] ? $t['failed'][0]['what'] . ': ' . $t['failed'][0]['why'] : ''], $cfg['history']['max_entries']);
        dau_log($t['failed'] ? 'warn' : 'info', 'cleanup', '-', 'tidy', $t['failed'] ? 'fail' : 'ok', count($t['done']) . ' removed, ' . count($t['failed']) . ' failed');
      }
    }
    $sum = dau_cleanup_summary(dau_appdata_scan($cfg, 600));
    $sum['reported'] = $prev['reported'] ?? ''; $sum['reported_at'] = (int)($prev['reported_at'] ?? 0); $sum['auto_at'] = (int)($prev['auto_at'] ?? 0);
    /* Smart cleanup (safe) on schedule: once a week, only items marked Safe, folders to quarantine. Then the numbers are read again. */
    if (!empty($cfg['appdata']['auto_clean']) && $now - $sum['auto_at'] >= 7 * 86400) {
      $sum['auto_at'] = $now;
      $res = dau_cleanup_auto($cfg);
      if ($res['done'] || $res['failed']) {
        $detail = implode("\n", array_slice(array_merge($res['done'], array_map(function ($f) { return 'Failed: ' . $f['what'] . ' (' . $f['why'] . ')'; }, $res['failed'])), 0, 25));
        $J['events'][] = dau_ev('cleanup', 'Smart cleanup (safe)', $res['failed'] ? 'cleanup_auto_failed' : 'cleanup_auto', ['detail' => $detail, 'error' => $res['failed'] ? count($res['failed']) . ' item(s) could not be cleaned.' : '', 'reason' => count($res['done']) . ' item(s) cleaned, about ' . dau_bytes_text($res['size']) . '. Folders went to quarantine and can be restored.']);
        dau_history_add(['type' => 'cleanup', 'name' => 'Scheduled Smart cleanup (safe)', 'action' => 'cleanup', 'result' => $res['failed'] ? 'failed' : 'cleaned', 'started' => $now, 'finished' => dau_now(), 'trigger' => 'scheduled',
          'message' => count($res['done']) . ' cleaned (about ' . dau_bytes_text($res['size']) . '), ' . count($res['failed']) . ' failed.', 'error' => $res['failed'] ? $res['failed'][0]['what'] . ': ' . $res['failed'][0]['why'] : ''], $cfg['history']['max_entries']);
        $keep = ['reported' => $sum['reported'], 'reported_at' => $sum['reported_at'], 'auto_at' => $sum['auto_at']];
        $sum = array_merge(dau_cleanup_summary(), $keep);
      }
    }
    $items = $sum['appdata']['n'] + $sum['images']['n'] + $sum['volumes']['n'] + $sum['containers']['n'];
    $sig = md5(json_encode([$sum['appdata']['n'], $sum['images']['n'], $sum['volumes']['n'], $sum['containers']['n']]));
    if (!empty($cfg['appdata']['report']) && $items > 0 && $sig !== $sum['reported'] && $now - $sum['reported_at'] >= 7 * 86400) {
      $line = function ($t, $x) { return !empty($x['n']) ? "$t: " . $x['n'] . ' (' . dau_bytes_text($x['size']) . ')' : null; };
      $detail = implode("\n", array_filter([$line('Unused appdata folders', $sum['appdata']), $line('Unused images', $sum['images']), $line('Unused volumes', $sum['volumes']), $line('Leftover containers', $sum['containers']), $line('Docker build cache', $sum['cache'] ?? []), $line('Marked Safe', $sum['safe'] ?? [])]));
      $J['events'][] = dau_ev('cleanup', 'Appdata, images and volumes', 'cleanup_report', ['detail' => $detail, 'error' => '', 'reason' => 'Nothing was removed. Open the Cleanup tab to review.']);
      $sum['reported'] = $sig; $sum['reported_at'] = $now;
    }
    $J['st']['cleanup'] = $sum;
  } catch (Throwable $e) { dau_log('warn', 'cleanup', '-', 'report', 'fail', $e->getMessage()); $J['st']['cleanup']['at'] = $now; }
}

/* ---------------- entry points ---------------- */

/** After a job that died: containers it had stopped come back. The update itself is never repeated. Returns true when there is something to announce. */
function dau_recover_containers(array &$J, $rec) {
  $any = dau_bk_recover($J);
  if (!is_array($rec) || ($rec['type'] ?? '') !== 'docker' || empty($rec['was_running']) || !dau_valid_name($rec['name'])) return $any;
  $s = dau_docker_restore($rec['name']);
  if ($s !== 'started' && $s !== 'failed') return $any;
  $msg = $s === 'started' ? 'It stopped during an update that was interrupted and was started again.' : 'It stopped during an update that was interrupted and did not start again. Check it on the Docker tab.';
  $J['events'][] = dau_ev('docker', $rec['name'], 'recovered', ['error' => $s === 'failed' ? $msg : '', 'reason' => $s === 'started' ? $msg : '']);
  dau_log($s === 'started' ? 'warn' : 'error', 'docker', $rec['name'], 'recover', $s, $msg);
  return true;
}

/**
 * action: tick | check | docker | plugins | os
 * Returns exit code: 0 ok, 3 another job is running.
 */
function dau_job_main($action, array $o = []) {
  $lock = $action === 'tick' ? dau_lock_try() : dau_lock_wait();
  if (!$lock) { if ($action !== 'tick') dau_log('info', 'job', '-', $action, 'skip', 'Another job is running.'); return 3; }
  try {
    $GLOBALS['DAU_STICKY'] = ['job' => $action, 'started' => dau_now()]; unset($GLOBALS['DAU_PROG']);
    $status = 'ok';
    $cfg = dau_load_config($status);
    $st = dau_state_load();
    $max = $cfg['history']['max_entries'];
    $rec = dau_recover_interrupted($st, $max);
    $now = dau_now();
    /* a pre-OS workflow whose job died (power loss, kill) is recorded as interrupted; a paused one expires */
    $wf = $st['os']['workflow'] ?? null;
    if (is_array($wf) && (($wf['state'] ?? '') === 'running' || $now - (int)($wf['started'] ?? 0) > DAU_WORKFLOW_TTL)) {
      dau_history_add(['type' => 'os', 'name' => 'Unraid OS', 'action' => 'prerequisites', 'result' => ($wf['state'] ?? '') === 'running' ? 'interrupted' : 'aborted', 'started' => (int)$wf['started'], 'finished' => $now, 'trigger' => 'recovery',
        'error' => ($wf['state'] ?? '') === 'running' ? 'The pre-OS workflow was interrupted. Nothing was installed; the next run starts from a fresh check.' : 'The confirmation for the OS update was not given within 24 hours.'], $max);
      $st['os']['workflow'] = null; dau_state_save($st);
    }
    $J = dau_job_new($action === 'tick' ? 'scheduled' : 'manual', $cfg, $st);
    /* result of an OS update that was waiting for a reboot (verified at boot, announced here once the network is up) */
    $announced = dau_recover_containers($J, $rec);
    $br = $J['st']['os']['boot_result'] ?? null;
    if (is_array($br)) {
      $J['events'][] = dau_ev('os', 'Unraid OS', $br['kind'], ['installed' => $br['installed'], 'available' => $br['available'], 'silent_native' => true,
        'error' => $br['kind'] === 'os_unverified' ? 'Unraid is running ' . ($br['running'] ?: 'an unknown version') . ' instead of ' . $br['available'] . '.' : '',
        'next' => $br['kind'] === 'os_unverified' ? 'Open Tools > Update OS to check the state; the previous release can be restored there.' : '']);
      $J['st']['os']['boot_result'] = null; $announced = true;
    }

    if (!empty($J['st']['queue']) && !dau_quiet_now($cfg, $now)) {          // notifications held back by quiet hours
      $J['events'] = array_merge($J['st']['queue'], $J['events']); $J['st']['queue'] = []; $announced = true;
    }

    if ($action === 'tick') {
      $slots = []; $names = [];
      foreach (dau_docker_slots($cfg) as $k => $s) $slots['d:' . $k] = $s;
      foreach (dau_plugin_slots($cfg) as $k => $s) $slots['p:' . $k] = $s;
      foreach (dau_os_slots($cfg) as $k => $s) $slots['o:' . $k] = $s;
      foreach (dau_bk_slots($cfg) as $k => $s) $slots['b:' . $k] = $s;
      dau_slots_register($J['st'], array_keys($slots), $now);
      $doDocker = []; $doPlug = false; $doOs = false; $doBk = []; $osInstall = $cfg['os']['mode'] !== 'notify';
      foreach ($slots as $k => $s) {
        if (!dau_slot_due($s['sched'], dau_slot_rec($J['st'], $k), $now)) continue;
        $J['st']['slots'][$k]['last'] = $now;
        if ($k[0] === 'd') $doDocker = array_merge($doDocker, $s['names']); elseif ($k[0] === 'p') $doPlug = true; elseif ($k[0] === 'b') $doBk[] = substr($k, 2); else $doOs = true;
      }
      foreach ($J['st']['docker']['deferred'] as $n => $d) if ((int)($d['at'] ?? 0) <= $now) { $doDocker[] = $n; unset($J['st']['docker']['deferred'][$n]); }
      if (!$doPlug && (int)$J['st']['plugins']['deferred_at'] > 0 && (int)$J['st']['plugins']['deferred_at'] <= $now) $doPlug = true;
      $doDocker = array_values(array_unique($doDocker));
      if (!$doOs && (int)$J['st']['os']['deferred_at'] > 0 && (int)$J['st']['os']['deferred_at'] <= $now) $doOs = true;
      $doClean = dau_cleanup_due($cfg, $J['st'], $now);
      foreach ($doBk as $bk) dau_job_backup($J, $bk, 'scheduled');      // backups first: a backup that runs together with updates comes before them
      if ($doDocker) dau_job_docker($J, ['names' => $doDocker, 'update' => true, 'manual' => false]);
      if ($doPlug) dau_job_plugins($J, ['update' => true]);
      if ($doOs) dau_job_os($J, ['install' => $osInstall]);
      if ($doClean) dau_job_cleanup($J);
      if (!$doDocker && !$doPlug && !$doOs && !$doClean && !$doBk && !$announced) { dau_state_save($J['st']); dau_lock_release($lock); return 0; }
    } elseif ($action === 'check') {
      dau_job_docker($J, ['update' => false]); dau_job_plugins($J, ['update' => false]); dau_job_os($J, ['manual' => true]);
    } elseif ($action === 'docker') {
      dau_job_docker($J, ['names' => $o['names'] ?? [], 'update' => true, 'manual' => true, 'allow_major' => $o['allow_major'] ?? [], 'refresh' => !dau_docker_status_fresh()]);
    } elseif ($action === 'backup') {
      foreach ((array)($o['kinds'] ?? []) as $bk) if (in_array($bk, DAU_BK_KINDS, true)) dau_job_backup($J, $bk, 'manual');
    } elseif ($action === 'restore') {
      if (preg_match('/^appdata-\d{8}-\d{6}\.tar\.gz$/', (string)($o['name'] ?? ''))) dau_job_restore($J, (string)$o['name']);
    } elseif ($action === 'remove_docker') {
      dau_job_remove($J, 'docker', array_values(array_filter((array)($o['names'] ?? []), 'dau_valid_name')), ['image' => !empty($o['image']), 'template' => !empty($o['template'])]);
    } elseif ($action === 'remove_plugins') {
      dau_job_remove($J, 'plugins', array_values(array_filter((array)($o['names'] ?? []), 'dau_valid_plg')), []);
    } elseif ($action === 'rollback') {
      dau_job_rollback($J, (string)($o['name'] ?? ''));
    } elseif ($action === 'plugins') {
      dau_job_plugins($J, ['names' => $o['names'] ?? [], 'update' => true, 'manual' => true]);
    } elseif ($action === 'os') {
      dau_job_os($J, ['manual' => true]);
    } elseif ($action === 'os_install') {
      dau_job_os($J, ['manual' => true, 'install' => true, 'reboot' => !empty($o['reboot']), 'pre_plugins' => $o['pre_plugins'] ?? null, 'pre_docker' => $o['pre_docker'] ?? null]);
    } elseif ($action === 'os_confirm') {
      dau_job_os($J, ['manual' => true, 'install' => true, 'skip_pre' => true]);
    }
    dau_job_finish($J);
    dau_progress(['running' => false, 'ts' => dau_now(), 'phase' => !empty($J['reboot']) ? 'Rebooting' : 'Done']);
    dau_log('info', 'job', '-', $action, 'done', json_encode($J['sum']['docker']) . ' ' . json_encode($J['sum']['plugins']));
    if (!empty($J['reboot'])) dau_os_reboot();
    return 0;
  } catch (Throwable $e) {
    dau_log('error', 'job', '-', $action, 'crash', $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    dau_progress(['running' => false, 'ts' => dau_now(), 'phase' => 'Failed']);
    return 1;
  } finally {
    dau_lock_release($lock);
    @unlink(DAU_STOPFLAG);
  }
}

/* ---------------- cron / install ---------------- */

/** One line, every 5 minutes, only when something is scheduled (the cleanup report and the quarantine expiry run from it too). */
function dau_cron_apply(array $cfg) {
  $any = dau_docker_slots($cfg) || dau_plugin_slots($cfg) || dau_os_slots($cfg) || dau_bk_slots($cfg) || !empty($cfg['appdata']['report']) || (int)($cfg['appdata']['purge_days'] ?? 0) > 0;
  if ($any) {
    $line = "# Unraid Swiss Manager dispatcher (generated; do not edit)\n*/" . DAU_TICK_MIN . ' * * * * ' . DAU_PHP . ' ' . DAU_ROOT . "/scripts/run.php --tick > /dev/null 2>&1\n";
    if (!is_dir(DAU_DIR)) @mkdir(DAU_DIR, 0755, true);
    if (@file_get_contents(DAU_CRON) !== $line) file_put_contents(DAU_CRON, $line);
  } elseif (is_file(DAU_CRON)) @unlink(DAU_CRON);
  if (is_executable('/usr/local/sbin/update_cron')) dau_run(['/usr/local/sbin/update_cron'], 30);
  return true;
}

/** Runs at every boot (install script): migrate config, rebuild cron, tidy leftovers. */
function dau_install() {
  if (!is_dir(DAU_DIR)) @mkdir(DAU_DIR, 0755, true);
  $status = 'ok'; $cfg = dau_load_config($status);
  if ($status !== 'ok' || !is_file(DAU_CFG)) dau_save_config($cfg);
  dau_cron_apply($cfg);
  /* an OS update that was waiting for this reboot: record whether the new release is now running */
  $st = dau_state_load();
  $r = dau_os_boot_verify($st);
  if ($r) {
    $ok = $r['kind'] === 'os_verified';
    dau_history_add(['type' => 'os', 'name' => 'Unraid OS', 'action' => 'update', 'result' => $ok ? 'updated' : 'failed', 'started' => (int)$r['at'], 'finished' => (int)$r['at'], 'trigger' => 'boot',
      'prev' => ['version' => $r['installed']], 'new' => ['version' => $r['running']], 'verification' => ['result' => $ok ? 'version_matches' : 'version_differs', 'ok' => $ok, 'detail' => 'After the reboot Unraid reports ' . ($r['running'] ?: 'unknown') . ' (expected ' . $r['available'] . ').'],
      'error' => $ok ? '' : 'The new release is not running after the reboot.'], $cfg['history']['max_entries']);
    dau_stats_record($st, 'os', $ok, 0, 'Unraid OS');
    dau_unraid_notify(DAU_NAME . ': Unraid OS ' . ($ok ? 'update verified' : 'update NOT active'), 'Expected ' . $r['available'] . ', running ' . ($r['running'] ?: 'unknown') . '.', $ok ? 'normal' : 'alert', '/Tools');
    dau_log($ok ? 'info' : 'error', 'os', 'Unraid OS', 'boot-verify', $ok ? 'ok' : 'fail', 'expected ' . $r['available'] . ', running ' . $r['running']);
  }
  dau_state_save($st);
  @unlink(DAU_STOPFLAG); @unlink(DAU_PROGRESS);
  dau_log('info', 'job', '-', 'install', $status, 'Config ' . $status . '; version ' . DAU_VERSION);
  return $status;
}

function dau_uninstall() {
  if (is_file(DAU_CRON)) @unlink(DAU_CRON);
  if (is_executable('/usr/local/sbin/update_cron')) dau_run(['/usr/local/sbin/update_cron'], 30);
}
