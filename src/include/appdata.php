<?php
/*
 * Unraid Swiss Manager - appdata cleanup: orphaned appdata folders (quarantine first), and saved templates of deleted containers.
 * Never deletes anything it was not asked to: every action is checked again against a fresh scan, paths come from the scan and never from
 * the browser, and a folder that any container (even a stopped one) still maps is never touched. When Docker cannot be asked, nothing is offered.
 */

define('DAU_QDIR_NAME', '.unraid-autoupdater-quarantine');
define('DAU_QUARANTINE_DB', DAU_DIR . '/quarantine.json');
define('DAU_TPL_BACKUPS', DAU_DIR . '/template-backups');

function dau_appdata_roots(?array $cfg = null) {
  $cfg = $cfg ?: dau_load_config();
  $roots = $cfg['appdata']['roots'] ?? ['/mnt/user/appdata'];
  $out = [];
  foreach ($roots as $r) {
    if (!dau_valid_dest($r)) continue;
    $rp = @realpath($r);
    if ($rp === false || !is_dir($rp) || is_link($r)) continue;
    if (count(array_filter(explode('/', trim($rp, '/')))) < 2) continue;   // never a share root's parent like /mnt/user
    $out[] = rtrim($r, '/');
  }
  return array_values(array_unique($out));
}

/** The part of a /mnt path after the disk / pool / "user" name, so /mnt/user/appdata/x and /mnt/cache/appdata/x compare equal. */
function dau_path_tail($p) {
  $p = '/' . trim((string)$p, '/');
  if (preg_match('#^/mnt/[^/]+/(.+)$#', $p, $m)) return $m[1];
  return ltrim($p, '/');
}

function dau_path_in($child, $parent) { return $child === $parent || strpos($child, rtrim($parent, '/') . '/') === 0; }

/** Every container (running or not) with the host folders it maps. null = Docker not available. */
function dau_appdata_mounts() {
  $data = dau_inspect_all();
  if ($data === null) return null;
  $out = [];
  foreach ($data as $c) {
    $src = [];
    foreach ($c['Mounts'] ?? [] as $m) if (($m['Type'] ?? 'bind') === 'bind' && !empty($m['Source'])) $src[] = (string)$m['Source'];
    foreach ($c['HostConfig']['Binds'] ?? [] as $b) { $p = explode(':', (string)$b); if (isset($p[0]) && $p[0] !== '' && $p[0][0] === '/') $src[] = $p[0]; }
    $out[] = ['name' => ltrim((string)($c['Name'] ?? ''), '/'), 'id' => (string)($c['Id'] ?? ''), 'net' => (string)($c['HostConfig']['NetworkMode'] ?? ''), 'state' => (string)($c['State']['Status'] ?? ''), 'sources' => array_values(array_unique($src))];
  }
  return $out;
}

/** Saved templates (Unraid keeps one per container, also after the container was removed): name => ['file','repo','paths'=>[...]] */
function dau_templates_read() {
  $out = [];
  foreach (glob(DAU_TEMPLATES . '/my-*.xml') ?: [] as $f) {
    $n = substr(basename($f), 3, -4);
    if (!dau_valid_name($n)) continue;
    $x = @simplexml_load_string((string)@file_get_contents($f), 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);   // read as text: works even while the entity loader is off
    if (!$x) continue;
    $paths = [];
    foreach ($x->Config ?? [] as $c) if (strtolower((string)$c['Type']) === 'path') { $v = trim((string)$c); if ($v !== '' && $v[0] === '/') $paths[] = $v; }
    $out[$n] = ['file' => $f, 'name' => (string)($x->Name ?? $n), 'repo' => (string)($x->Repository ?? ''), 'paths' => $paths, 'size' => (int)@filesize($f), 'mtime' => (int)@filemtime($f)];
  }
  return $out;
}

function dau_dir_size($p) {
  $r = dau_run([dau_bin('du'), '-sb', '--', $p], 120);
  return preg_match('/^(\d+)\s/', $r['out'], $m) ? (int)$m[1] : 0;
}

/** du with a time limit: the size, or null when du did not finish in time (it is stopped then). */
function dau_dir_size_within($p, $secs) {
  $r = dau_run([dau_bin('du'), '-sb', '--', $p], max(1, (int)ceil($secs)));
  if (!empty($r['timeout'])) return null;
  return preg_match('/^(\d+)\s/', $r['out'], $m) ? (int)$m[1] : null;
}

/**
 * Sizes of several folders, remembered between scans: du over a big folder can take a minute. A folder never measured is
 * measured now. A folder that changed (its own time or inode) or whose size is older than 6 hours keeps its last size and is
 * measured again only while this scan has time left (changed ones first, then the oldest; at most $budget seconds, and du is
 * stopped when the time is up, so one big folder cannot hold the page). A folder that was too big for that is left alone by
 * the page for an hour. The daily scheduled run has time for all of them and always tries.
 * The list is kept in RAM, so a reboot measures everything once.
 */
function dau_sizes_measure(array $paths, $budget = 4) {
  $cache = dau_read_json(DAU_SIZES, []); if (!is_array($cache)) $cache = [];
  $now = time(); $out = []; $redo = []; $keep = [];
  $fp = function ($p) { $st = @stat($p); return $st ? $st['mtime'] . ':' . $st['ino'] : ''; };
  foreach ($paths as $p) {
    $c = $cache[$p] ?? null; $f = $fp($p);
    if (is_array($c) && isset($c['s'])) {
      $out[$p] = (int)$c['s']; $keep[$p] = $c;
      if ($budget < 60 && $now - (int)($c['cut'] ?? 0) < 3600) continue;              // du was stopped here less than an hour ago
      if (($c['f'] ?? '') !== $f || $f === '') $redo[$p] = -1;                       // changed: first in line
      elseif ($now - (int)($c['at'] ?? 0) > 6 * 3600) $redo[$p] = (int)($c['at'] ?? 0);
      continue;
    }
    $out[$p] = dau_dir_size($p); $keep[$p] = ['f' => $f, 's' => $out[$p], 'at' => $now];
  }
  asort($redo); $t0 = microtime(true);
  foreach (array_keys($redo) as $p) {
    $left = $budget - (microtime(true) - $t0); if ($left <= 0) break;
    $f = $fp($p); $s = dau_dir_size_within($p, $left);
    if ($s === null) { if ($left >= $budget / 2) $keep[$p]['cut'] = time(); break; }   // out of time: the old size stays (not held against a folder that only got the rest of the time)
    $out[$p] = $s; $keep[$p] = ['f' => $f, 's' => $s, 'at' => time()];
  }
  if ($keep !== $cache) dau_write_json(DAU_SIZES, $keep);
  return $out;
}

/**
 * What outside Docker can use an appdata folder: User Scripts, cron, the go file and Compose projects.
 * Returns [label => text]; each file is read up to 512 KB. Read once per scan.
 */
function dau_folder_users() {
  $files = [];
  foreach (glob(DAU_PLUGBOOT . '/user.scripts/scripts/*/script') ?: [] as $f) {
    $n = trim((string)@file_get_contents(dirname($f) . '/name', false, null, 0, 200)) ?: basename(dirname($f));
    $files['the User Script ' . $n] = $f;
  }
  foreach (glob(DAU_PLUGBOOT . '/compose.manager/projects/*', GLOB_ONLYDIR) ?: [] as $d) {
    $n = trim((string)@file_get_contents($d . '/name', false, null, 0, 200)) ?: basename($d);
    $dir = is_file($d . '/indirect') ? trim((string)@file_get_contents($d . '/indirect', false, null, 0, 1024)) : $d;     // a project kept somewhere else
    foreach (['docker-compose.yml', 'docker-compose.yaml', 'compose.yml', 'compose.yaml', 'docker-compose.override.yml', '.env'] as $b) if ($dir !== '' && is_file($dir . '/' . $b)) $files['the Compose project ' . $n . ($b === 'docker-compose.override.yml' || $b === '.env' ? ' (' . $b . ')' : '')] = $dir . '/' . $b;
  }
  foreach (array_merge(glob(DAU_ETC . '/cron.d/*') ?: [], [DAU_CRONTAB_ROOT]) as $f) $files['a cron job (' . basename($f) . ')'] = $f;
  $files['the go file'] = dirname(DAU_PLUGBOOT) . '/go';
  $out = [];
  foreach ($files as $label => $f) if (is_file($f) && !is_link($f)) { $t = (string)@file_get_contents($f, false, null, 0, 512 * 1024); if ($t !== '') $out[$label] = $t; }
  return $out;
}

/** Which of those texts name this folder: ".../appdata/<name>" followed by the end of the path or a "/". */
function dau_folder_used_by(array $users, $name) {
  $re = '#appdata/' . preg_quote($name, '#') . '(?![A-Za-z0-9._-])#';
  $by = []; foreach ($users as $label => $t) if (preg_match($re, $t)) $by[] = $label;
  return $by;
}

/** The container a folder is probably part of by its name: "app-src" or "app_backups" next to a container called "app". '' if none. */
function dau_folder_owner_guess($name, array $containers) {
  $best = '';
  foreach ($containers as $cn) {
    $l = strlen($cn);
    if ($l < 3 || strlen($name) <= $l + 1 || strncasecmp($name, $cn, $l) !== 0 || strpos('-_.', $name[$l]) === false) continue;
    if ($l > strlen($best)) $best = $cn;
  }
  return $best;
}

/**
 * A copy by its name: a version, backup or date suffix ("app.v1.2", "app.bak-0.9", "app-old", "app_20261001", "app~").
 * Returns [base name, version or ''] or null.
 */
function dau_folder_copy_parts($name) {
  if (preg_match('/^(.+?)[._-](?:bak|backup|old|orig|copy|prev|previous)(?:[._-](.*))?$/i', $name, $m)) return [$m[1], $m[2] ?? ''];     // first: "app.bak-0.9" is a backup of "app"
  if (preg_match('/^(.+?)[._-](v?\d+(?:\.\d+)+)$/', $name, $m) || preg_match('/^(.+?)\.(v\d+)$/', $name, $m)) return [$m[1], ltrim($m[2], 'v')];
  if (preg_match('/^(.+?)[._-]((?:19|20)\d{6}(?:[-_T]?\d{4,6})?)$/', $name, $m)) return [$m[1], $m[2]];
  if (preg_match('/^(.+?)~$/', $name, $m)) return [$m[1], ''];
  return null;
}

/** The folder this one is a copy of, when that folder is still there next to it; '' otherwise. */
function dau_folder_copy_of($name, $root) {
  $p = dau_folder_copy_parts($name);
  if (!$p || $p[0] === '' || $p[0] === $name) return '';
  $base = $root . '/' . $p[0];
  return (is_dir($base) && !is_link($base)) ? $p[0] : '';
}

/**
 * Copies whose original is gone: of several versions of one folder ("app.v1", "app.v2", "app.v3") the newest stays "review",
 * the older ones are Safe. Folders a saved template points to are never marked.
 */
function dau_mark_older_folder_copies(array &$orph) {
  $by = [];
  foreach ($orph as $k => $o) { if ($o['copy_of'] !== '' || $o['tpl'] || $o['empty'] || ($o['owner_guess'] ?? '') !== '') continue; $p = dau_folder_copy_parts($o['name']); if ($p) $by[$o['root'] . '|' . $p[0]][] = [$k, $p[1]]; }
  foreach ($by as $key => $list) {
    if (count($list) < 2) continue;
    usort($list, function ($a, $b) use ($orph) {      // newest first: by version when both have one, else by the time they last changed
      if ($a[1] !== '' && $b[1] !== '' && preg_match('/^[\d.]+$/', $a[1] . $b[1])) return version_compare($b[1], $a[1]);
      return $orph[$a[0]]['age'] <=> $orph[$b[0]]['age'];
    });
    $base = explode('|', $key, 2)[1]; $newest = $orph[$list[0][0]]['name'];
    foreach ($list as $i => $x) {
      $orph[$x[0]]['copy_of'] = $base;
      if ($i === 0) continue;
      $orph[$x[0]]['status'] = 'eligible';
      $orph[$x[0]]['reason'] = 'An older copy of ' . $base . ': the newer ' . $newest . ' is kept, and no container uses this one.';
    }
  }
}

/** True only for a real directory that could be read and holds no entry at all. A size of 0 is not enough: du also says 0 when it fails. */
function dau_dir_empty($p) {
  if (!is_dir($p) || is_link($p)) return false;
  $h = @opendir($p); if (!$h) return false;
  while (($e = readdir($h)) !== false) if ($e !== '.' && $e !== '..') { closedir($h); return false; }
  closedir($h); return true;
}

/**
 * Orphaned appdata folders. A folder is an orphan when no container (any state) maps it or something inside it.
 * Mounts that cover the whole appdata share (e.g. /mnt/user) are shown but never count as ownership.
 */
function dau_appdata_scan(?array $cfg = null, $budget = 4) {
  $cfg = $cfg ?: dau_load_config();
  $roots = dau_appdata_roots($cfg);
  if (!$roots) return ['ok' => false, 'error' => 'No appdata folder is set up, or it does not exist. Add it under Settings > Cleanup.'];
  $mounts = dau_appdata_mounts();
  if ($mounts === null) return ['ok' => false, 'error' => 'The Docker service is not running, so it cannot be checked which folders are still in use. Nothing is offered for cleanup.'];
  $tpls = dau_templates_read(); $users = dau_folder_users(); $cnames = array_column($mounts, 'name');
  $now = dau_now(); $orph = []; $busy = []; $prot = []; $broad = []; $ignored = [];
  $ign = array_flip($cfg['appdata']['ignore'] ?? []);
  $qroots = [];
  foreach ($mounts as $i => $c) foreach ($c['sources'] as $s) { $sr = @realpath($s) ?: $s; $mounts[$i]['paths'][] = [$s, $sr, dau_path_tail($sr)]; }      // once, not per folder
  foreach ($roots as $ri => $root) {
    $rreal = realpath($root); $rdev = @stat($rreal)['dev'] ?? 0; $rtail = dau_path_tail($rreal);
    $qroots[] = $root . '/' . DAU_QDIR_NAME;
    $entries = @scandir($root) ?: [];
    foreach ($entries as $e) {
      if ($e === '.' || $e === '..' || $e[0] === '.') continue;
      if (preg_match('/[\x00-\x1F\x7F]/', $e)) continue;
      if (isset($ign[$e])) { $ignored[] = $e; continue; }
      $path = $root . '/' . $e;
      $row = ['id' => $ri . ':' . $e, 'root' => $ri, 'name' => $e, 'path' => $path, 'size' => 0, 'age' => 0, 'by' => [], 'tpl' => [], 'why' => ''];
      if (is_link($path)) { $row['why'] = 'symbolic link'; $row['status'] = 'protected'; $row['reason'] = 'It is a symbolic link, so removing it could affect another location.'; $prot[] = $row; continue; }
      if (!is_dir($path)) continue;
      $st = @stat($path);
      if ($st && $rdev && $st['dev'] !== $rdev) { $row['why'] = 'separate mount point'; $row['status'] = 'protected'; $row['reason'] = 'It is a separate mount point (another disk or share).'; $prot[] = $row; continue; }
      $real = realpath($path); $tail = dau_path_tail($real ?: $path);
      foreach ($mounts as $c) foreach ($c['paths'] ?? [] as list($s, $sreal, $stail)) {
        $covers = dau_path_in($sreal, $real) || dau_path_in($stail, $tail) || dau_path_in($s, $path);   // maps this folder or something in it
        if ($covers) { $row['by'][] = $c['name'] . ($c['state'] !== 'running' ? ' (' . $c['state'] . ')' : ''); break; }
        if (dau_path_in($real, $sreal) || dau_path_in($tail, $stail)) $broad[$c['name']] = true;     // maps a parent (like /mnt/user): shown, never ownership
      }
      foreach ($tpls as $tn => $t) foreach ($t['paths'] as $p) if (dau_path_in(dau_path_tail($p), $tail) || dau_path_in($p, $path)) { $row['tpl'][] = $tn; break; }
      $row['recent'] = false;
      $row['by'] = array_values(array_unique($row['by'])); $row['tpl'] = array_values(array_unique($row['tpl']));
      $row['age'] = $st ? max(0, $now - (int)$st['mtime']) : 0;
      if (!$row['by']) foreach (dau_folder_used_by($users, $e) as $u) $row['by'][] = $u;     // a script or Compose project that names it owns it too
      if ($row['by']) { $busy[] = ['name' => $e, 'by' => $row['by']]; continue; }
      $row['recent'] = $row['age'] < 30 * 86400;
      $row['empty'] = dau_dir_empty($path);
      $why = ['No container (running or stopped) uses this folder.']; if ($row['recent']) $why[] = 'It changed in the last 30 days, so something may still write to it.'; if ($row['tpl']) $why[] = 'A saved template (' . implode(', ', $row['tpl']) . ') still points here.';
      if ($row['empty']) $why = ['No container (running or stopped) uses this folder, and it is empty.'];     // nothing in it can be lost
      $row['copy_of'] = $row['tpl'] ? '' : dau_folder_copy_of($e, $root);      // "app.v1.2", "app.bak-3", "app-old" next to "app"
      if ($row['copy_of'] !== '' && !$row['empty']) $why = ['A copy of ' . $row['copy_of'] . ', which is still there next to it, and no container uses this copy.'];
      $row['owner_guess'] = ($row['copy_of'] === '' && !$row['empty']) ? dau_folder_owner_guess($e, $cnames) : '';
      if ($row['owner_guess'] !== '') $why = ['Its name starts with that of the container ' . $row['owner_guess'] . ', so it probably belongs to it (build files or backups, for example). No container maps it, so check before removing it.'];
      $row['status'] = ($row['owner_guess'] === '' && ($row['empty'] || $row['copy_of'] !== '' || (!$row['recent'] && !$row['tpl']))) ? 'eligible' : 'review'; $row['reason'] = implode(' ', $why);
      $orph[] = $row;
    }
  }
  $sizes = dau_sizes_measure(array_column($orph, 'path'), $budget);
  foreach ($orph as $k => $o) $orph[$k]['size'] = (int)($sizes[$o['path']] ?? 0);
  dau_mark_older_folder_copies($orph);
  usort($orph, function ($a, $b) { return $b['size'] <=> $a['size']; });
  $total = 0; foreach ($orph as $o) $total += $o['size'];
  return ['ok' => true, 'roots' => $roots, 'orphans' => $orph, 'in_use' => count($busy), 'in_use_rows' => array_slice($busy, 0, 300), 'protected' => $prot, 'broad' => array_keys($broad), 'ignored' => array_values(array_unique($ignored)),
          'total' => $total, 'total_text' => dau_bytes_text($total), 'safe_mode' => !empty($cfg['appdata']['safe_mode'])];
}

function dau_quarantine_load() { $q = dau_read_json(DAU_QUARANTINE_DB, []); return is_array($q) ? $q : []; }
function dau_quarantine_save(array $q) { dau_write_json(DAU_QUARANTINE_DB, array_slice(array_values($q), -500)); }

/**
 * Move the chosen orphans to quarantine (default) or delete them for good. $ids come from the browser and are only used to pick
 * rows from a fresh scan. $dry = preview only. Deleting needs Safe Mode off AND $confirmDelete.
 */
function dau_appdata_run(array $ids, $mode, $dry, $confirmDelete) {
  $cfg = dau_load_config();
  $scan = dau_appdata_scan($cfg);
  if (!$scan['ok']) return $scan;
  $mode = $mode === 'delete' ? 'delete' : 'quarantine';
  if ($mode === 'delete' && (!empty($cfg['appdata']['safe_mode']) || !$confirmDelete)) return ['ok' => false, 'error' => 'Permanent delete needs Safe mode to be turned off and an explicit confirmation. Use quarantine instead.'];
  $by = []; foreach ($scan['orphans'] as $o) $by[$o['id']] = $o;
  $plan = []; $skipped = [];
  foreach ($ids as $id) {
    if (!is_string($id) || !isset($by[$id])) { $skipped[] = ['what' => (string)$id, 'why' => 'no longer an unused folder']; continue; }
    $plan[] = $by[$id];
  }
  $out = ['ok' => true, 'dry' => (bool)$dry, 'mode' => $mode, 'done' => [], 'failed' => [], 'skipped' => $skipped, 'freed' => 0, 'would' => []];
  $q = dau_quarantine_load(); $roots = $scan['roots'];
  foreach ($plan as $o) {
    $root = $roots[$o['root']];
    $real = @realpath($o['path']);
    $rroot = @realpath($root);
    if ($real === false || $rroot === false || dirname($real) !== $rroot || is_link($o['path'])) { $out['failed'][] = ['what' => $o['name'], 'why' => 'the folder is not directly inside the appdata folder any more']; continue; }
    if ($mode === 'quarantine') {
      $qd = $root . '/' . DAU_QDIR_NAME; $stamp = gmdate('Ymd-His', dau_now());
      $dest = $qd . '/' . $o['name'] . '__' . $stamp;
      if ($dry) { $out['would'][] = ['name' => $o['name'], 'to' => $dest, 'size' => $o['size']]; continue; }
      if (!is_dir($qd) && !@mkdir($qd, 0700, true)) { $out['failed'][] = ['what' => $o['name'], 'why' => 'the quarantine folder could not be created']; continue; }
      if (file_exists($dest)) { $out['failed'][] = ['what' => $o['name'], 'why' => 'quarantine name already exists']; continue; }
      if (@rename($o['path'], $dest)) {
        $q[] = ['id' => substr(hash('sha256', $dest . $stamp), 0, 12), 'name' => $o['name'], 'original' => $o['path'], 'path' => $dest, 'root' => $root, 'size' => $o['size'], 'at' => dau_now()];
        $out['done'][] = $o['name']; 
      } else $out['failed'][] = ['what' => $o['name'], 'why' => 'could not be moved'];
    } else {
      if ($dry) { $out['would'][] = ['name' => $o['name'], 'to' => null, 'size' => $o['size']]; continue; }
      $r = dau_run([dau_bin('rm'), '-rf', '--one-file-system', '--', $real], 600);
      if ($r['code'] === 0 && !file_exists($real)) { $out['done'][] = $o['name']; $out['freed'] += $o['size']; } else $out['failed'][] = ['what' => $o['name'], 'why' => dau_clip(dau_redact(trim($r['err'])), 150) ?: 'could not be removed'];
    }
  }
  if (!$dry) dau_quarantine_save($q);
  $out['freed_text'] = dau_bytes_text($out['freed']);
  return $out;
}

/** Quarantined folders, with whether they still exist and whether the original place is free. */
function dau_quarantine_list() {
  $q = dau_quarantine_load(); $roots = dau_appdata_roots(); $now = dau_now(); $rows = [];
  foreach ($q as $e) {
    $exists = is_dir($e['path']) && !is_link($e['path']);
    $img = ($e['type'] ?? '') === 'image';
    if ($img) $exists = is_file($e['path']) && !is_link($e['path']);
    $rows[] = $e + ['type' => 'folder', 'exists' => $exists, 'free' => $img ? true : !file_exists($e['original']), 'age' => max(0, $now - (int)$e['at']), 'known_root' => in_array($e['root'], $roots, true)];
  }
  return ['ok' => true, 'rows' => array_reverse($rows)];
}

function dau_quarantine_act($id, $act, $suffix = false) {
  $q = dau_quarantine_load(); $i = null;
  foreach ($q as $k => $e) if (($e['id'] ?? '') === $id) $i = $k;
  if ($i === null) return ['ok' => false, 'error' => 'That entry is not in quarantine any more.'];
  $e = $q[$i]; $roots = dau_appdata_roots();
  if (!in_array($e['root'], $roots, true)) return ['ok' => false, 'error' => 'Its appdata folder is not set up any more.'];
  if (($e['type'] ?? '') === 'image') {      // a copy of a removed image, saved by "docker image save"
    $qd = realpath($e['root'] . '/' . DAU_QDIR_NAME . '/images'); $real = @realpath($e['path']);
    if (!$real) { unset($q[$i]); dau_quarantine_save($q); return ['ok' => true, 'note' => 'The copy was already gone; the entry was removed.']; }
    if (!$qd || dirname($real) !== $qd || is_link($e['path']) || !is_file($real)) return ['ok' => false, 'error' => 'The copy is not where it was put.'];
    if ($act === 'restore') {
      $r = dau_docker(['image', 'load', '-i', $real], 1800);
      if ($r['code'] !== 0) return ['ok' => false, 'error' => dau_clip(dau_redact(trim($r['err'])), 150) ?: 'Docker could not load it'];
    } elseif ($act !== 'purge') return ['ok' => false, 'error' => 'Unknown action'];
    if (!@unlink($real)) return ['ok' => false, 'error' => 'could not be removed'];
    unset($q[$i]); dau_quarantine_save($q); return $act === 'restore' ? ['ok' => true, 'to' => 'Docker'] : ['ok' => true, 'freed' => (int)$e['size']];
  }
  $qd = realpath($e['root'] . '/' . DAU_QDIR_NAME);
  $real = @realpath($e['path']);
  if (!$qd || !$real || dirname($real) !== $qd || is_link($e['path'])) { 
    if (!$real) { unset($q[$i]); dau_quarantine_save($q); return ['ok' => true, 'note' => 'The folder was already gone; the entry was removed.']; }
    return ['ok' => false, 'error' => 'The folder is not where it was put.'];
  }
  if ($act === 'purge') {
    $r = dau_run([dau_bin('rm'), '-rf', '--one-file-system', '--', $real], 600);
    if ($r['code'] !== 0 || file_exists($real)) return ['ok' => false, 'error' => dau_clip(dau_redact(trim($r['err'])), 150) ?: 'could not be removed'];
    unset($q[$i]); dau_quarantine_save($q); return ['ok' => true, 'freed' => (int)$e['size']];
  }
  if ($act === 'restore') {
    $dest = $e['original'];
    if (dirname($dest) !== $e['root'] || !dau_valid_dest($dest)) return ['ok' => false, 'error' => 'The original place is not valid.'];
    if (file_exists($dest) || is_link($dest)) {
      if (!$suffix) return ['ok' => false, 'conflict' => true, 'error' => 'There is already something at the original place. Nothing was overwritten.'];
      for ($n = 1; $n < 100 && (file_exists($dest . '-restored' . ($n > 1 ? $n : '')) || is_link($dest . '-restored' . ($n > 1 ? $n : ''))); $n++);
      $dest .= '-restored' . ($n > 1 ? $n : '');
    }
    if (!@rename($real, $dest)) return ['ok' => false, 'error' => 'could not be moved back'];
    unset($q[$i]); dau_quarantine_save($q); return ['ok' => true, 'to' => $dest];
  }
  return ['ok' => false, 'error' => 'Unknown action'];
}

/** Keep a copy before an image is removed: only when switched on, and only for an image built here that is not an older copy (those have a newer copy anyway). */
function dau_image_keep_wanted(array $img) {
  return !empty(dau_load_config()['appdata']['keep_images']) && !empty($img['local']) && empty($img['older']) && !empty($img['tags']);
}

/** "docker image save" into the quarantine of the first appdata folder; it appears in the Quarantine list and can be loaded back. */
function dau_image_keep(array $img) {
  $roots = dau_appdata_roots(); if (!$roots) return ['ok' => false, 'error' => 'no appdata folder is set up'];
  $root = $roots[0]; $qd = $root . '/' . DAU_QDIR_NAME . '/images';
  if (!is_dir($qd) && !@mkdir($qd, 0700, true)) return ['ok' => false, 'error' => 'the quarantine folder could not be created'];
  $stamp = gmdate('Ymd-His', dau_now());
  $file = $qd . '/' . trim(preg_replace('/[^A-Za-z0-9._-]+/', '_', $img['tags'][0]), '._') . '__' . $stamp . '.tar';
  if (file_exists($file)) return ['ok' => false, 'error' => 'a copy with this name already exists'];
  $r = dau_docker(array_merge(['image', 'save', '-o', $file], $img['tags']), 1800);
  if ($r['code'] !== 0 || !is_file($file)) { @unlink($file); return ['ok' => false, 'error' => dau_clip(dau_redact(trim($r['err'])), 150) ?: 'docker image save failed']; }
  $q = dau_quarantine_load();
  $q[] = ['id' => substr(hash('sha256', $file . $stamp), 0, 12), 'type' => 'image', 'name' => implode(', ', $img['tags']), 'original' => '', 'path' => $file, 'root' => $root, 'size' => (int)filesize($file), 'at' => dau_now()];
  dau_quarantine_save($q);
  return ['ok' => true, 'file' => $file];
}

/* ---------------- saved templates of containers that no longer exist ---------------- */

function dau_tpl_scan() {
  $cs = dau_containers();
  if ($cs === null) return ['ok' => false, 'error' => 'The Docker service is not running.'];
  $have = []; foreach ($cs as $c) $have[$c['name']] = true;
  $rows = [];
  foreach (dau_templates_read() as $n => $t) if (!isset($have[$n]) && !isset($have[$t['name']])) $rows[] = ['name' => $n, 'repo' => $t['repo'], 'mtime' => $t['mtime'], 'size' => $t['size']];
  $bk = [];
  foreach (glob(DAU_TPL_BACKUPS . '/*.xml') ?: [] as $f) if (preg_match('/^([A-Za-z0-9][A-Za-z0-9_.-]{0,127})__(\d{8}-\d{6})\.xml$/', basename($f), $m)) $bk[] = ['file' => basename($f), 'name' => $m[1], 'at' => (int)@filemtime($f), 'size' => (int)@filesize($f), 'free' => !is_file(DAU_TEMPLATES . '/my-' . $m[1] . '.xml')];
  usort($bk, function ($a, $b) { return $b['at'] <=> $a['at']; });
  return ['ok' => true, 'templates' => $rows, 'backups' => $bk];
}

/** archive = verified copy to the plugin's own folder, then the template is removed; restore = copy back if the name is free; drop = delete a backup. */
function dau_tpl_act($act, $name, $file = '') {
  if ($act === 'archive') {
    $scan = dau_tpl_scan(); if (!$scan['ok']) return $scan;
    $ok = false; foreach ($scan['templates'] as $t) if ($t['name'] === $name) $ok = true;
    if (!$ok) return ['ok' => false, 'error' => 'That template belongs to an installed container, or is gone.'];
    $src = DAU_TEMPLATES . "/my-$name.xml";
    if (!is_dir(DAU_TPL_BACKUPS) && !@mkdir(DAU_TPL_BACKUPS, 0700, true)) return ['ok' => false, 'error' => 'The backup folder could not be created.'];
    $dst = DAU_TPL_BACKUPS . '/' . $name . '__' . gmdate('Ymd-His', dau_now()) . '.xml';
    if (!@copy($src, $dst) || hash_file('sha256', $src) !== hash_file('sha256', $dst)) { @unlink($dst); return ['ok' => false, 'error' => 'The backup could not be verified, so the template was kept.']; }
    @chmod($dst, 0600);
    if (!@unlink($src)) return ['ok' => false, 'error' => 'Backed up, but the template could not be removed.'];
    return ['ok' => true, 'backup' => basename($dst)];
  }
  if (!is_string($file) || !preg_match('/^([A-Za-z0-9][A-Za-z0-9_.-]{0,127})__\d{8}-\d{6}\.xml$/', $file, $m)) return ['ok' => false, 'error' => 'Not a backup file.'];
  $bf = DAU_TPL_BACKUPS . '/' . $file;
  if (!is_file($bf) || is_link($bf)) return ['ok' => false, 'error' => 'That backup is gone.'];
  if ($act === 'restore') {
    $dst = DAU_TEMPLATES . '/my-' . $m[1] . '.xml';
    if (file_exists($dst)) return ['ok' => false, 'error' => 'A template with that name exists already. Nothing was overwritten.'];
    if (!@copy($bf, $dst)) return ['ok' => false, 'error' => 'could not be restored'];
    return ['ok' => true];
  }
  if ($act === 'drop') { @unlink($bf); return ['ok' => !is_file($bf)]; }
  return ['ok' => false, 'error' => 'Unknown action'];
}


/* ---------------- look inside a folder, ignore list, scheduled report, quarantine expiry ---------------- */

/** The biggest things directly inside an unused folder, so you can see what you are about to remove. */
function dau_appdata_peek($id) {
  if (!is_string($id) || !preg_match('/^(\d):([^\/\x00-\x1F\x7F]{1,255})$/', $id, $m) || $m[2] === '.' || $m[2] === '..') return ['ok' => false, 'error' => 'Bad folder'];
  $roots = dau_appdata_roots(); $root = $roots[(int)$m[1]] ?? null;
  if ($root === null) return ['ok' => false, 'error' => 'Unknown appdata folder'];
  $path = $root . '/' . $m[2]; $real = @realpath($path); $rr = @realpath($root);
  if ($real === false || $rr === false || dirname($real) !== $rr || is_link($path) || !is_dir($real)) return ['ok' => false, 'error' => 'The folder is not directly inside the appdata folder'];
  $items = []; $n = 0;
  foreach (@scandir($real) ?: [] as $e) {
    if ($e === '.' || $e === '..') continue;
    $n++; if (count($items) >= 200) continue;
    $p = $real . '/' . $e; $link = is_link($p); $dir = !$link && is_dir($p);
    $items[] = ['name' => $e, 'dir' => $dir, 'link' => $link, 'size' => $link ? 0 : ($dir ? 0 : (int)@filesize($p))];
  }
  /* folder sizes only for the biggest-looking dozen, to keep this quick */
  foreach ($items as $i => $it) if ($it['dir'] && $i < 25) $items[$i]['size'] = dau_dir_size($real . '/' . $it['name']);
  usort($items, function ($a, $b) { return $b['size'] <=> $a['size']; });
  return ['ok' => true, 'name' => $m[2], 'count' => $n, 'items' => array_slice($items, 0, 15), 'more' => max(0, $n - 15)];
}

/** Never offer this folder again (or offer it again). Only the folder's name is stored. */
function dau_appdata_ignore($name, $add) {
  if (!is_string($name) || !preg_match('#^[^/\x00-\x1F\x7F.][^/\x00-\x1F\x7F]{0,254}$#', $name)) return ['ok' => false, 'error' => 'Bad folder name'];
  $cfg = dau_load_config(); $l = $cfg['appdata']['ignore'] ?? [];
  $l = array_values(array_diff($l, [$name])); if ($add) $l[] = $name;
  if (count($l) > 100) return ['ok' => false, 'error' => 'The ignore list is full (100).'];
  $cfg['appdata']['ignore'] = $l; dau_save_config($cfg);
  return ['ok' => true];
}

/** Quarantined folders older than appdata.purge_days are deleted (only when the person set that). Returns how many were removed. */
function dau_quarantine_expire(array $cfg) {
  $days = (int)($cfg['appdata']['purge_days'] ?? 0); if ($days < 1) return 0;
  $n = 0;
  foreach (dau_quarantine_load() as $e) {
    if (dau_now() - (int)($e['at'] ?? 0) < $days * 86400) continue;
    $r = dau_quarantine_act((string)($e['id'] ?? ''), 'purge');
    if (!empty($r['ok'])) { $n++; dau_log('info', 'cleanup', $e['name'] ?? '-', 'quarantine expired', 'ok', "older than $days days"); }
  }
  return $n;
}

/**
 * Counts for the tab badge and the report. Looks only (never removes). Returns the summary stored in state.
 * The scan is not repeated on every page view: the tab badge reads what the last scan stored.
 */
function dau_cleanup_summary($a = null, $d = null) {
  $cfg = dau_load_config(); $z = ['n' => 0, 'size' => 0];
  $sum = ['at' => dau_now(), 'appdata' => $z, 'images' => $z, 'volumes' => $z, 'containers' => $z, 'cache' => $z, 'safe' => $z, 'freeable' => null, 'quarantine' => count(dau_quarantine_load())];
  $safe = function (array $rows) use (&$sum) { foreach ($rows as $r) if (($r['status'] ?? '') === 'eligible') { $sum['safe']['n']++; $sum['safe']['size'] += (int)($r['size'] ?? 0); } };
  $a = $a ?: dau_appdata_scan($cfg);
  if (!empty($a['ok'])) { $sum['appdata'] = ['n' => count($a['orphans']), 'size' => $a['total']]; $safe($a['orphans']); }
  $d = $d ?: dau_cleanup_scan(true);
  if (!empty($d['ok'])) {
    $sum['images'] = ['n' => count($d['images']), 'size' => array_sum(array_column($d['images'], 'size'))];
    $sum['containers'] = ['n' => count($d['containers']), 'size' => array_sum(array_column($d['containers'], 'size'))];
    $sum['volumes'] = ['n' => count($d['volumes'] ?? []), 'size' => array_sum(array_column($d['volumes'] ?? [], 'size'))];
    $safe($d['images']); $safe($d['containers']); $safe($d['volumes'] ?? []);
    if (!empty($d['cache'])) { $sum['cache'] = ['n' => 1, 'size' => (int)$d['cache']['size']]; $safe([$d['cache']]); }
    /* space a full cleanup would really free: images as Docker counts them (shared layers once), the rest as measured */
    if (isset($d['reclaim']['images'])) $sum['freeable'] = (int)$d['reclaim']['images'] + $sum['cache']['size'] + $sum['appdata']['size'] + $sum['volumes']['size'] + $sum['containers']['size'];
  }
  return $sum;
}
