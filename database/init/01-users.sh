#!/bin/sh
# Runs on first container boot. Creates the migrator (DDL) user and trims the
# app user to DML only, matching the design's two-database-user model.
set -e

BIN="$(command -v mariadb || command -v mysql)"

"$BIN" -u root -p"${MYSQL_ROOT_PASSWORD:-root}" <<SQL
CREATE USER IF NOT EXISTS '${MIGRATOR_USER}'@'%' IDENTIFIED BY '${MIGRATOR_PASSWORD}';
GRANT ALL PRIVILEGES ON ${MYSQL_DATABASE}.* TO '${MIGRATOR_USER}'@'%';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM '${MYSQL_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON ${MYSQL_DATABASE}.* TO '${MYSQL_USER}'@'%';
FLUSH PRIVILEGES;
SQL
