// Execute the real production config (including its refusal renderer) in an
// isolated PHP runtime. All credentials are synthetic; no live DB is contacted.
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { loadNodeRuntime } from '@php-wasm/node';
import { PHP } from '@php-wasm/universal';

const key = 'e'.repeat(64);
const auth = 'a'.repeat(64);
const valid = `CI_ENV=production
VP_BASE_URL=https://panel.example.test/
VP_DB_HOST=localhost
VP_DB_NAME=account_panel
VP_DB_USER=account_panel
VP_DB_PASS='synthetic;+password;N'
VP_ENCRYPTION_KEY=${key}
VP_AUTH_SECRET=${auth}
`;
const cases = [
  { name: 'supplied portable configuration shape', env: valid, ok: true },
  { name: 'blank hosting secret does not hide file', env: valid, injected: ' \t ', ok: true },
  { name: 'missing file stays refused', env: null, status: 'missing' },
  { name: 'empty key stays refused', env: 'VP_ENCRYPTION_KEY=\n', status: 'readable' },
  { name: 'blank process key without a file stays refused', env: null, injected: ' \t ', status: 'missing' },
  { name: 'short key stays refused', env: 'VP_ENCRYPTION_KEY=short-test-key\n', status: 'readable' },
  { name: 'placeholder stays refused', env: 'VP_ENCRYPTION_KEY=change-me-32-byte-key-replace!!\n', status: 'readable' },
  { name: 'escaped setting name stays refused', env: 'VP\\_ENCRYPTION\\_KEY='+key, status: 'readable', escaped: true },
];

for (const scenario of cases) {
  const php = new PHP(await loadNodeRuntime('8.2', { emscriptenOptions: { processId: 1700+cases.indexOf(scenario) } }));
  try {
    php.mkdir('/site');
    for (const dir of ['application', 'application/core', 'application/libraries', 'application/helpers', 'application/config']) {
      php.mkdir('/site/'+dir);
    }
    for (const rel of ['application/core/Env.php', 'application/libraries/EncryptionService.php',
      'application/helpers/marvy_helper.php', 'application/config/config.php']) {
      php.writeFile('/site/'+rel, fs.readFileSync(new URL('../../'+rel, import.meta.url)));
    }
    if (scenario.env !== null) php.writeFile('/site/.env', scenario.env);
    php.writeFile('/site/probe.php', `<?php
      define('BASEPATH', '/site/system/');
      define('APPPATH', '/site/application/');
      define('ENVIRONMENT', 'production');
      $_SERVER['HTTP_HOST'] = 'panel.example.test';
      $_SERVER['HTTPS'] = 'on';
      foreach (array('VP_ENCRYPTION_KEY','ENCRYPTION_KEY','APP_KEY','VP_AUTH_SECRET') as $name) {
        putenv($name); unset($_ENV[$name], $_SERVER[$name]);
      }
      $injected = json_decode('${JSON.stringify(scenario.injected ?? null)}', true);
      if ($injected !== null) putenv('VP_ENCRYPTION_KEY='.$injected);
      require APPPATH.'core/Env.php';
      Env::bootstrap('/site');
      require APPPATH.'config/config.php';
      // A passing config must preserve values exactly, not generate new keys.
      if ($config['encryption_key'] !== '${key}' || getenv('APP_KEY') !== '${auth}'
          || getenv('DB_PASSWORD') !== 'synthetic;+password;N') {
        http_response_code(500); exit('Configuration values changed');
      }
      echo 'PRODUCTION_CONFIG_OK';
    `);
    let response;
    try {
      response = await php.run({ scriptPath: '/site/probe.php' });
    } catch (error) {
      // Production refusals intentionally exit(1) after emitting the 503.
      if (scenario.ok || !error.response) throw error;
      response = error.response;
    }
    if (scenario.ok) {
      assert.equal(response.httpStatusCode, 200, scenario.name);
      assert.equal(response.text, 'PRODUCTION_CONFIG_OK', scenario.name);
    } else {
      assert.equal(response.httpStatusCode, 503, scenario.name);
      assert.match(response.text, /The panel is not configured yet/);
      const match = response.text.match(/<pre id="env-loading-status">([\s\S]*?)<\/pre>/);
      assert.ok(match, 'Status is included on the failing request');
      const status = JSON.parse(match[1].replaceAll('&quot;', '"'));
      assert.equal(status.loader_revision, 'env-loader-2');
      assert.equal(status.env_file, scenario.status);
      if (scenario.escaped) assert.equal(status.escaped_setting_names, true);
      assert.ok(Object.entries(response.headers).some(([name, values]) =>
        name.toLowerCase() === 'cache-control' && String(values).includes('no-store')));
      for (const secret of [key, auth, 'synthetic;+password;N', '/site/', 'Stack trace']) {
        assert.ok(!response.text.includes(secret), 'Response must not leak '+secret.slice(0, 8));
      }
    }
    console.log('PASS: '+scenario.name);
  } finally {
    php.exit();
  }
}
console.log(`${cases.length} production config integration scenarios passed.`);
