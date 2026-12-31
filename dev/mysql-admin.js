'use strict';
/**
 * Local/CI MySQL administrator helper for disposable test schemas.
 * Tries, in order: RB_MYSQL_ADMIN, TCP root/env credentials, socket mysql, sudo mysql.
 * Never points at a production host. Commands run as argument arrays with no shell.
 */
const { execFileSync } = require('child_process');

const DISPOSABLE_HOSTS = ['127.0.0.1', 'localhost', '%'];
const SHELL_OPERATORS = /[|&;<>()$`\\\n]/;

function createDisposableUser(user, pass, database, grants) {
  for (const host of DISPOSABLE_HOSTS) {
    adminSql("CREATE USER '" + user + "'@'" + host + "' IDENTIFIED BY '" + pass + "'");
    adminSql('GRANT ' + grants + ' ON `' + database + "`.* TO '" + user + "'@'" + host + "'");
  }
}

function dropDisposableUser(user) {
  for (const host of DISPOSABLE_HOSTS) {
    adminSql("DROP USER IF EXISTS '" + user + "'@'" + host + "'");
  }
}

function parseAdminArgv(raw) {
  const trimmed = String(raw || '').trim();
  if (!trimmed) {
    throw new Error('RB_MYSQL_ADMIN is empty');
  }
  if (trimmed.startsWith('[')) {
    let parsed;
    try {
      parsed = JSON.parse(trimmed);
    } catch (err) {
      throw new Error('RB_MYSQL_ADMIN JSON array could not be parsed');
    }
    if (!Array.isArray(parsed) || parsed.length === 0 || parsed.some((part) => typeof part !== 'string' || part === '')) {
      throw new Error('RB_MYSQL_ADMIN must be a JSON array of non-empty strings');
    }
    return parsed;
  }
  if (SHELL_OPERATORS.test(trimmed)) {
    throw new Error('RB_MYSQL_ADMIN must not contain shell operators');
  }
  const parts = [];
  const pattern = /"([^"]*)"|'([^']*)'|(\S+)/g;
  let match;
  while ((match = pattern.exec(trimmed)) !== null) {
    parts.push(match[1] !== undefined ? match[1] : (match[2] !== undefined ? match[2] : match[3]));
  }
  if (parts.length === 0) {
    throw new Error('RB_MYSQL_ADMIN did not contain a command');
  }
  return parts;
}

function mysqlEnv() {
  const env = Object.assign({}, process.env);
  if (process.env.RB_MYSQL_ADMIN_PASS) env.MYSQL_PWD = process.env.RB_MYSQL_ADMIN_PASS;
  else if (process.env.MYSQL_PWD) env.MYSQL_PWD = process.env.MYSQL_PWD;
  return env;
}

function runArgv(argv, env) {
  execFileSync(argv[0], argv.slice(1), { stdio: 'pipe', env: env || mysqlEnv() });
}

function adminSql(sql) {
  if (process.env.RB_MYSQL_ADMIN) {
    const argv = parseAdminArgv(process.env.RB_MYSQL_ADMIN).concat(['-e', sql]);
    runArgv(argv);
    return;
  }
  const env = mysqlEnv();
  const user = process.env.RB_MYSQL_ADMIN_USER || 'root';
  const attempts = [
    ['mysql', '--protocol=tcp', '-h', '127.0.0.1', '-u', user, '--batch', '--skip-column-names', '-e', sql],
    ['mysql', '--protocol=socket', '--batch', '--skip-column-names', '-e', sql],
    ['sudo', '-n', 'mysql', '--protocol=socket', '--batch', '--skip-column-names', '-e', sql]
  ];
  let lastError = null;
  for (const argv of attempts) {
    try {
      runArgv(argv, env);
      return;
    } catch (err) {
      lastError = err;
    }
  }
  throw lastError || new Error('MySQL administrator command failed');
}

module.exports = { adminSql, createDisposableUser, dropDisposableUser, parseAdminArgv };
