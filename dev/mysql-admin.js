'use strict';
/**
 * Local/CI MySQL administrator helper for disposable test schemas.
 * Tries, in order: RB_MYSQL_ADMIN, TCP root/env credentials, socket mysql, sudo mysql.
 * Never points at a production host.
 */
const { execFileSync } = require('child_process');

const DISPOSABLE_HOSTS = ['127.0.0.1', 'localhost', '%'];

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

function adminSql(sql) {
  if (process.env.RB_MYSQL_ADMIN) {
    execFileSync(process.env.RB_MYSQL_ADMIN, ['-e', sql], { stdio: 'pipe', shell: true });
    return;
  }
  const env = Object.assign({}, process.env);
  if (process.env.RB_MYSQL_ADMIN_PASS) env.MYSQL_PWD = process.env.RB_MYSQL_ADMIN_PASS;
  else if (process.env.MYSQL_PWD) env.MYSQL_PWD = process.env.MYSQL_PWD;
  const user = process.env.RB_MYSQL_ADMIN_USER || 'root';
  const attempts = [
    ['mysql', ['--protocol=tcp', '-h', '127.0.0.1', '-u', user, '--batch', '--skip-column-names', '-e', sql]],
    ['mysql', ['--protocol=socket', '--batch', '--skip-column-names', '-e', sql]],
    ['sudo', ['-n', 'mysql', '--protocol=socket', '--batch', '--skip-column-names', '-e', sql]]
  ];
  let lastError = null;
  for (const [command, args] of attempts) {
    try {
      execFileSync(command, args, { stdio: 'pipe', env });
      return;
    } catch (err) {
      lastError = err;
    }
  }
  throw lastError || new Error('MySQL administrator command failed');
}

module.exports = { adminSql, createDisposableUser, dropDisposableUser };
