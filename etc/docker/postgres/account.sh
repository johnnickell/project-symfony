# Sourced once by the PostgreSQL image, only while its data directory is empty.
psql --username "$POSTGRES_USER" --dbname postgres --no-psqlrc --set ON_ERROR_STOP=1 <<'SQL'
\getenv account_password ACCOUNT_PASSWORD
CREATE ROLE symfony_app LOGIN PASSWORD :'account_password';
CREATE DATABASE symfony_account OWNER symfony_app;
SQL
unset ACCOUNT_PASSWORD
