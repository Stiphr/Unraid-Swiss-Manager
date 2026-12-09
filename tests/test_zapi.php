<?php
/* API tests: api.php is run as a real subprocess (no docker/unraid present, so Docker reads are "not running"). */

function api_call($action, array $post = [], $method = 'POST', $csrf = 'tok') {
  @mkdir('/usr/local/emhttp/plugins', 0755, true);
  if (!is_link('/usr/local/emhttp/plugins/unraid-swiss-manager')) @symlink(realpath(__DIR__ . '/../src'), '/usr/local/emhttp/plugins/unraid-swiss-manager');
  file_put_contents(DAU_VARINI, "NAME=\"Tower\"\ncsrf_token=\"tok\"\n");
  $pre = sys_get_temp_dir() . '/dau-api-pre.php';
  file_put_contents($pre, '<?php $_SERVER["REQUEST_METHOD"]=' . var_export($method, true) . '; $_POST=' . var_export(['action' => $action] + ($csrf !== null ? ['csrf_token' => $csrf] : []) + $post, true) . ';');
  $out = shell_exec('php -d auto_prepend_file=' . escapeshellarg($pre) . ' ' . escapeshellarg(__DIR__ . '/../src/include/api.php') . ' 2>/dev/null');
  return json_decode((string)$out, true) ?: ['_raw' => $out];
}

t('api: changes need POST', function () {
  has(api_call('save_config', ['config' => '{}'], 'GET')['error'] ?? '', 'POST');
  ok(isset(api_call('stop', [], 'POST', 'tok')['ok']));
  /* the token itself is validated by Unraid's auto-prepended local_prepend.php (it also strips it), not by this API */
});

t('api: save_config validates and never returns the webhook; secrets are separate', function () {
  $url = 'https://discord.com/api/webhooks/123456789012345678/abcdefghijklmnopqrstuvwxyzABCDEF0123456789';
  $r = api_call('save_config', ['config' => json_encode(['global' => ['enabled' => true, 'update_delay_hours' => 99999, 'retry' => ['max' => 50]], 'discord' => ['enabled' => true, 'webhook_url' => $url]])]);
  ok(!empty($r['ok']), json_encode($r));
  $cfg = dau_load_config();
  eq($cfg['global']['update_delay_hours'], 720, 'clamped'); eq($cfg['global']['retry']['max'], 5);
  lacks(file_get_contents(DAU_CFG), 'abcdefghijkl', 'webhook not in config.json'); has(file_get_contents(DAU_SECRETS), 'abcdefghijkl');
  $ov = api_call('overview'); lacks(json_encode($ov), 'abcdefghijkl'); eq($ov['config']['discord']['webhook_set'], true);
  eq(api_call('export')['config']['global']['enabled'] ?? null, true);
  lacks(json_encode(api_call('export')), 'abcdefghijkl');
  has(api_call('save_config', ['config' => json_encode(['discord' => ['webhook_url' => 'https://evil.example.com/x']])])['error'] ?? '', 'valid Discord');
  ok(is_file(DAU_CRON), 'dispatcher scheduled');
});

t('api: container and plugin settings are sanitised', function () {
  api_call('set_container', ['names' => json_encode(['web', '../etc', 'x y']), 'data' => json_encode(['policy' => 'auto', 'delay_hours' => -5, 'schedule' => ['frequency' => 'hourly']])]);
  $c = dau_load_config(); ok(isset($c['containers']['web'])); eq(count($c['containers']), 1);
  eq($c['containers']['web']['policy'], 'auto'); ok($c['containers']['web']['delay_hours'] === null || $c['containers']['web']['delay_hours'] >= 0);
  api_call('set_plugin', ['files' => json_encode(['a.plg', 'unraid-swiss-manager.plg', '../x.plg']), 'data' => json_encode(['policy' => 'auto'])]);
  $c = dau_load_config(); eq(array_keys($c['plugins']['items']), ['a.plg']);
  has(api_call('run', ['what' => 'docker', 'names' => json_encode([])])['error'] ?? '', 'Nothing');
  has(api_call('run', ['what' => 'rm -rf'])['error'] ?? '', 'Unknown');
  has(api_call('nope')['error'] ?? '', 'Unknown action');      // a non-empty needle: PHP 7.4 strpos() never matches ''
});

t('api: a malformed settings payload is refused or ignored, never a crash', function () {
  $r = api_call('save_config', ['config' => json_encode(['appdata' => 'not an object', 'global' => ['skip_stopped' => false]])]);
  ok(!empty($r['ok']), json_encode($r)); eq(dau_load_config()['global']['skip_stopped'], false); eq(dau_load_config()['appdata']['roots'], ['/mnt/user/appdata'], 'appdata settings untouched');
  has(api_call('save_config', ['config' => '[1,2'])['error'] ?? '', 'Invalid');
});

t('api: the overview carries the rows of the tab being opened', function () {
  $o = api_call('overview', ['tab' => 'docker']); ok(array_key_exists('docker_rows', $o), 'docker rows present'); eq($o['docker_rows'], []); eq($o['docker_up'], false);
  ok(!isset($o['plugin_rows']));
  $o = api_call('overview', ['tab' => 'plugins']); ok(isset($o['plugin_rows'])); ok(!isset($o['docker_rows']));
  $o = api_call('overview'); ok(!isset($o['docker_rows']) && !isset($o['plugin_rows']), 'nothing extra by default');
});

t('api: import accepts an export file and keeps a copy of the old settings', function () {
  api_call('save_config', ['config' => json_encode(['global' => ['skip_stopped' => true]])]);
  $exp = api_call('export');
  $r = api_call('import', ['config' => json_encode($exp)]); ok(!empty($r['ok']));
  ok(is_file(DAU_DIR . '/config.before-import.json'));
  has(api_call('import', ['config' => 'not json'])['error'] ?? '', 'Invalid');
});

t('cleanup api test helper files', function () { @unlink('/usr/local/emhttp/plugins/unraid-swiss-manager'); @unlink(sys_get_temp_dir() . '/dau-api-pre.php'); ok(true); });

t('api: history comes in pages, optionally of one type', function () {
  for ($i = 0; $i < 7; $i++) dau_history_add(['type' => $i % 2 ? 'cleanup' : 'docker', 'name' => "e$i", 'action' => 'update', 'result' => 'updated', 'started' => dau_now(), 'finished' => dau_now() + $i], 200);
  $a = api_call('history', ['limit' => '3']); eq(count($a['rows']), 3); eq($a['total'], 7); eq($a['more'], true);
  $b = api_call('history', ['limit' => '3', 'offset' => '6']); eq(count($b['rows']), 1); eq($b['more'], false);
  $c = api_call('history', ['type' => 'cleanup', 'limit' => '10']); eq($c['total'], 3); eq(array_unique(array_column($c['rows'], 'type')), ['cleanup']);
  eq(count(api_call('history')['rows']), 7, 'without a limit: as before');
});

t('api: the overview carries the defaults, so Settings can mark what was changed', function () {
  $o = api_call('overview'); eq($o['defaults']['appdata']['auto_tidy'], true); ok(!isset($o['defaults']['discord']['webhook_url']), 'never a secret');
});
