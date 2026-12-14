#!/bin/bash
# Runs once when the MySQL data volume is first created. Adds a second
# database for TypeRocket's "alt" connection (TYPEROCKET_ALT_DATABASE_*).
# The framework test suite expects the alt database to contain `some_table`,
# so it is created here too, matching the framework's CI setup.
set -e

mysql -uroot -p"$MYSQL_ROOT_PASSWORD" <<-EOSQL
    CREATE DATABASE IF NOT EXISTS \`${MYSQL_DATABASE}_alt\`;
    GRANT ALL PRIVILEGES ON \`${MYSQL_DATABASE}_alt\`.* TO '${MYSQL_USER}'@'%';
    FLUSH PRIVILEGES;
    CREATE TABLE IF NOT EXISTS \`${MYSQL_DATABASE}_alt\`.some_table (id INT, text_field VARCHAR(255));
EOSQL
